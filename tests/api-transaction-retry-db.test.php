<?php
/**
 * An API write that loses to another request runs again (#3437).
 *
 * InnoDB ends one side of a deadlock (1213), and MariaDB 11.6.2 and later
 * refuse a row that changed since the transaction began (1020). The API
 * answered 500 for both. It now runs the transaction again, three times at
 * the most.
 *
 * A trigger raises the error, so the test needs no rival and gives the same
 * result on every server. A MyISAM table counts the runs, because a rollback
 * does not touch it.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-transaction-retry-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api transaction retry: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec('CREATE TABLE `runs` (`at` INT) ENGINE=MyISAM');
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy')");
$pdo->exec("INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`) VALUES (3, 'In-Progress'), (4, 'Complete')");
$one = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};

/**
 * Makes the first $losses writes of $what to $table fail with $errno. Only
 * the rows that match $when count.
 */
$lose = static function ($what, $table, $errno, $losses, $when = 'TRUE') use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS `lose`');
    $pdo->exec('DELETE FROM `runs`');
    $pdo->exec(
        "CREATE TRIGGER `lose` BEFORE $what ON `$table` FOR EACH ROW BEGIN "
        . "IF $when THEN "
        . 'INSERT INTO `runs` VALUES (1); '
        . "IF (SELECT COUNT(*) FROM `runs`) <= $losses THEN "
        . "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = $errno, MESSAGE_TEXT = 'try restarting transaction'; "
        . 'END IF; END IF; END'
    );
};
$seed = static function () use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS `lose`');
    foreach (['storageNodePaths', 'nfsGroupMembers', 'nfsGroups', 'webhookEvents', 'tasks', 'hostMAC', 'groupMembers', 'groups', 'hosts', 'history'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'one'), (2, 'two')");
};

foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $send = static function ($method, $path, array $body) use ($db, $prefix) {
        return wsafeRequest(__FILE__, $db, $method, $prefix . $path, json_encode($body));
    };
    $new = ['name' => 'new', 'primac' => '00:11:22:33:44:01', 'macs' => ['00:11:22:33:44:02', '00:11:22:33:44:03']];
    foreach ([1213, 1020] as $errno) {
        $what = "$prefix $errno";

        $seed();
        $lose('INSERT', 'hosts', $errno, 1);
        $r = $send('POST', '/host', $new);
        $t->check("$what create a host: answers 2xx (got {$r['status']} {$r['body']})", 2 === intdiv($r['status'], 100));
        $t->check("$what create a host: one row", 1 === (int)$one("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'new'"));
        $macs = $pdo->query('SELECT `hmMAC`, `hmPrimary` FROM `hostMAC` ORDER BY `hmMAC`')->fetchAll(\PDO::FETCH_NUM);
        $t->check(
            "$what create a host: every MAC once, and the primary is the one named (got " . json_encode($macs) . ')',
            ['00:11:22:33:44:01', '00:11:22:33:44:02', '00:11:22:33:44:03'] === array_column($macs, 0)
            && ['1', '0', '0'] === array_map('strval', array_column($macs, 1))
        );
        $losses = (int)$one('SELECT COUNT(*) FROM `runs`');
        $t->check("$what create a host: two runs (got $losses)", 2 === $losses);

        $seed();
        $lose('UPDATE', 'hosts', $errno, 1);
        $r = $send('PUT', '/host/1', ['description' => 'edited']);
        $t->check("$what edit a host (got {$r['status']} {$r['body']})", 2 === intdiv($r['status'], 100) && 'edited' === $one('SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1'));

        // An edit that drops a link deletes a row.
        foreach ([['/host/1', 'groups'], ['/group/1', 'hosts']] as list($path, $list)) {
            $seed();
            $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g')");
            $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1)');
            $lose('DELETE', 'groupMembers', $errno, 1);
            $r = $send('PUT', $path, [$list => []]);
            $t->check("$what PUT $path drops the link (got {$r['status']} {$r['body']})", 2 === intdiv($r['status'], 100) && 0 === (int)$one('SELECT COUNT(*) FROM `groupMembers`'));
        }

        $seed();
        $lose('UPDATE', 'hosts', $errno, 1);
        $r = $send('PUT', '/host/join', ['ids' => [1, 2], 'description' => 'joined']);
        $t->check("$what bulk edit writes both rows (got {$r['status']} {$r['body']})", 202 === $r['status'] && 2 === (int)$one("SELECT COUNT(*) FROM `hosts` WHERE `hostDesc` = 'joined'"));

        // An edit that ends a task writes its webhook event with the save.
        foreach (["/task/1", '/task/join'] as $path) {
            $seed();
            $pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (1, 't', 1, 3, 1)");
            $lose('UPDATE', 'tasks', $errno, 1);
            $r = $send('PUT', $path, ['stateID' => 4] + ('/task/join' === $path ? ['ids' => [1]] : []));
            $t->check(
                "$what PUT $path ends the task with one event (got {$r['status']} {$r['body']})",
                2 === intdiv($r['status'], 100)
                && 4 === (int)$one('SELECT `taskStateID` FROM `tasks`')
                && 1 === (int)$one('SELECT COUNT(*) FROM `webhookEvents`')
            );
        }

        // A path change has a transaction of its own, for the node's pool row.
        foreach (['/storagenode/1', '/storagenode/join'] as $path) {
            $seed();
            $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g')");
            $pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmIsEnabled`) VALUES (1, 'n', 1, '/images', '/images', 'h', 'u', 'p', 1)");
            $lose('UPDATE', 'nfsGroupMembers', $errno, 1);
            $r = $send('PUT', $path, ['path' => '/images2'] + ('/storagenode/join' === $path ? ['ids' => [1]] : []));
            $t->check(
                "$what PUT $path changes the path (got {$r['status']} {$r['body']})",
                2 === intdiv($r['status'], 100) && '/images2' === $one('SELECT `ngmRootPath` FROM `nfsGroupMembers`')
            );
        }

        $seed();
        $lose('INSERT', 'groups', $errno, 1);
        $r = $send('POST', '/group/join', ['names' => ['a', 'b'], 'hosts' => [1]]);
        $t->check("$what create groups by name (got {$r['status']} {$r['body']})", 201 === $r['status'] && 2 === (int)$one('SELECT COUNT(*) FROM `groups`'));
    }

    $seed();
    $lose('INSERT', 'hosts', 1213, 99);
    $r = $send('POST', '/host', $new);
    $runs = (int)$one('SELECT COUNT(*) FROM `runs`');
    $t->check("$prefix it stops after three runs (got {$r['status']}, $runs runs)", 500 === $r['status'] && 3 === $runs);
    $t->check("$prefix ... and stores nothing", 2 === (int)$one('SELECT COUNT(*) FROM `hosts`') && 0 === (int)$one('SELECT COUNT(*) FROM `hostMAC`'));

    // Any other error is not run again.
    $seed();
    $lose('INSERT', 'hosts', 1644, 99);
    $r = $send('POST', '/host', $new);
    $runs = (int)$one('SELECT COUNT(*) FROM `runs`');
    $t->check("$prefix another error runs once (got {$r['status']}, $runs runs)", 500 === $r['status'] && 1 === $runs);
}

// v2 writes reach the same services. A write with member rows (userIds of a
// user group) has a transaction of its own around them, in V2Handler, and
// that one runs again.
$v2 = static function ($method, $path, array $body) use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/api/v2' . $path,
        json_encode((object)$body),
        ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'HTTPS' => 'on'],
        false
    );
};
$members = static function () use ($pdo) {
    return array_map(
        'intval',
        $pdo->query('SELECT `ugmUserID` FROM `userGroupMembers` ORDER BY `ugmUserID`')->fetchAll(\PDO::FETCH_COLUMN)
    );
};
$seedGroup = static function () use ($pdo, $seed) {
    $seed();
    $pdo->exec('DELETE FROM `userGroupMembers`');
    $pdo->exec('DELETE FROM `userGroups`');
};
// An account that can administer, so a member can leave a group.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'admin')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)');
foreach ([1213, 1020] as $errno) {
    $what = "v2 $errno";

    $seed();
    $lose('INSERT', 'hosts', $errno, 1);
    $r = $v2('POST', '/hosts', ['name' => 'new', 'macs' => ['00:11:22:33:44:01', '00:11:22:33:44:02']]);
    $t->check(
        "$what POST /hosts with macs (got {$r['status']} {$r['body']})",
        201 === $r['status']
        && 1 === (int)$one("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'new'")
        && 2 === (int)$one('SELECT COUNT(*) FROM `hostMAC`')
    );

    $seed();
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:01', '1')");
    $lose('UPDATE', 'hosts', $errno, 1);
    $r = $v2('PATCH', '/hosts/1', ['description' => 'edited', 'macs' => ['00:11:22:33:44:01', '00:11:22:33:44:02']]);
    $t->check(
        "$what PATCH /hosts/1 with a list (got {$r['status']} {$r['body']})",
        200 === $r['status']
        && 'edited' === $one('SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1')
        && 2 === (int)$one('SELECT COUNT(*) FROM `hostMAC`')
    );

    $seedGroup();
    $lose('INSERT', 'userGroupMembers', $errno, 1);
    $r = $v2('POST', '/user-groups', ['name' => 'team', 'userIds' => [1, 2]]);
    $t->check(
        "$what POST /user-groups with members (got {$r['status']} {$r['body']})",
        201 === $r['status']
        && 1 === (int)$one("SELECT COUNT(*) FROM `userGroups` WHERE `ugName` = 'team'")
        && [1, 2] === $members()
    );

    $seedGroup();
    $pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (1, 'team')");
    $pdo->exec('INSERT INTO `userGroupMembers` (`ugmGroupID`, `ugmUserID`) VALUES (1, 2)');
    $lose('DELETE', 'userGroupMembers', $errno, 1);
    $r = $v2('PATCH', '/user-groups/1', ['description' => 'edited', 'userIds' => [1]]);
    $t->check(
        "$what PATCH /user-groups/1 with members (got {$r['status']} {$r['body']})",
        200 === $r['status']
        && 'edited' === $one('SELECT `ugDesc` FROM `userGroups` WHERE `ugID` = 1')
        && [1] === $members()
    );

    $seed();
    $pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (1, 't', 1, 3, 1)");
    $lose('UPDATE', 'tasks', $errno, 1);
    $r = $v2('PATCH', '/tasks/1', ['stateId' => 4]);
    $t->check(
        "$what PATCH /tasks/1 ends the task with one event (got {$r['status']} {$r['body']})",
        200 === $r['status']
        && 4 === (int)$one('SELECT `taskStateID` FROM `tasks`')
        && 1 === (int)$one('SELECT COUNT(*) FROM `webhookEvents`')
    );
}
$seedGroup();
$lose('INSERT', 'userGroupMembers', 1213, 99);
$r = $v2('POST', '/user-groups', ['name' => 'team', 'userIds' => [1]]);
$runs = (int)$one('SELECT COUNT(*) FROM `runs`');
$t->check("v2 members: it stops after three runs (got {$r['status']}, $runs runs)", 500 === $r['status'] && 3 === $runs);
$t->check('v2 members: ... and stores nothing', 0 === (int)$one('SELECT COUNT(*) FROM `userGroups`'));

// A parent has one primary storage group, one default printer and one primary
// MAC. The edit service writes only the named row, so v2 writes the other
// rows after it. The edit and that step commit together, or neither does.
$seedFlags = static function () use ($pdo, $seed) {
    $seed();
    foreach (['imageGroupAssoc', 'snapinGroupAssoc', 'printerAssoc', 'images', 'snapins', 'printers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'a'), (2, 'b')");
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (1, 'i', 'i', 1, 1, 1)");
    $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 's', 's')");
    $pdo->exec("INSERT INTO `printers` (`pID`, `pAlias`) VALUES (1, 'a'), (2, 'b')");
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaID`, `igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1, 1), (2, 1, 2, 0)');
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaID`, `sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (1, 1, 1, 1), (2, 1, 2, 0)');
    $pdo->exec('INSERT INTO `printerAssoc` (`paID`, `paHostID`, `paPrinterID`, `paIsDefault`) VALUES (1, 1, 1, 1), (2, 1, 2, 0)');
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:01', 1)");
};
// What each step writes, and never the edit before it: the other row loses
// its flag, the named one gets it back while no row has it, and the old
// primary MAC goes once the new one is primary.
$steps = [
    'the other image group' => [
        '/image-associations/2', ['primary' => true], 'imageGroupAssoc', 'UPDATE',
        'OLD.`igaPrimary` = 1 AND NEW.`igaPrimary` = 0 AND OLD.`igaID` = 1',
        'SELECT `igaID`, `igaPrimary` FROM `imageGroupAssoc` ORDER BY `igaID`', [[1, 0], [2, 1]],
    ],
    'the named image group' => [
        '/image-associations/2', ['primary' => true], 'imageGroupAssoc', 'UPDATE',
        'NEW.`igaPrimary` = 1 AND NOT EXISTS (SELECT 1 FROM `imageGroupAssoc` WHERE `igaPrimary` = 1)',
        'SELECT `igaID`, `igaPrimary` FROM `imageGroupAssoc` ORDER BY `igaID`', [[1, 0], [2, 1]],
    ],
    'the other snapin group' => [
        '/snapin-group-associations/2', ['primary' => true], 'snapinGroupAssoc', 'UPDATE',
        'OLD.`sgaPrimary` = 1 AND NEW.`sgaPrimary` = 0 AND OLD.`sgaID` = 1',
        'SELECT `sgaID`, `sgaPrimary` FROM `snapinGroupAssoc` ORDER BY `sgaID`', [[1, 0], [2, 1]],
    ],
    'the named snapin group' => [
        '/snapin-group-associations/2', ['primary' => true], 'snapinGroupAssoc', 'UPDATE',
        'NEW.`sgaPrimary` = 1 AND NOT EXISTS (SELECT 1 FROM `snapinGroupAssoc` WHERE `sgaPrimary` = 1)',
        'SELECT `sgaID`, `sgaPrimary` FROM `snapinGroupAssoc` ORDER BY `sgaID`', [[1, 0], [2, 1]],
    ],
    'the other printer' => [
        '/printer-associations/2', ['isDefault' => true], 'printerAssoc', 'UPDATE',
        'OLD.`paIsDefault` = 1 AND NEW.`paIsDefault` = 0',
        'SELECT `paID`, `paIsDefault` FROM `printerAssoc` ORDER BY `paID`', [[1, 0], [2, 1]],
    ],
    'the old primary MAC' => [
        '/hosts/1', ['description' => 'edited', 'macs' => ['00:11:22:33:44:02']], 'hostMAC', 'DELETE',
        "OLD.`hmMAC` = '00:11:22:33:44:01' AND EXISTS (SELECT 1 FROM `hostMAC` WHERE `hmMAC` = '00:11:22:33:44:02' AND `hmPrimary` = 1)",
        'SELECT `hmMAC`, `hmPrimary`, `hostDesc` FROM `hostMAC` INNER JOIN `hosts` ON `hostID` = `hmHostID` ORDER BY `hmMAC`',
        [['00:11:22:33:44:02', 1, 'edited']],
    ],
];
foreach ($steps as $step => list($path, $body, $table, $event, $when, $sql, $after)) {
    $rows = static function () use ($pdo, $sql) {
        return array_map(
            static function (array $row) {
                return array_map('strval', $row);
            },
            $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM)
        );
    };
    $wanted = array_map(static function (array $row) {
        return array_map('strval', $row);
    }, $after);
    // 1644 is any other error: it does not run again.
    foreach ([1213 => 3, 1020 => 3, 1644 => 1] as $errno => $most) {
        $what = "v2 $errno on $step";
        if (3 === $most) {
            $seedFlags();
            $lose($event, $table, $errno, 1, $when);
            $r = $v2('PATCH', $path, $body);
            $losses = (int)$one('SELECT COUNT(*) FROM `runs`');
            $got = $rows();
            $t->check(
                "$what: one loss runs again (got {$r['status']}, $losses runs, " . json_encode($got) . ')',
                200 === $r['status'] && 2 === $losses && $wanted === $got
            );
        }
        $seedFlags();
        $before = $rows();
        $lose($event, $table, $errno, 99, $when);
        $r = $v2('PATCH', $path, $body);
        $losses = (int)$one('SELECT COUNT(*) FROM `runs`');
        $got = $rows();
        $t->check(
            "$what: a lasting failure is a 500 and changes nothing (got {$r['status']}, $losses runs, " . json_encode($got) . ')',
            500 === $r['status'] && $most === $losses && $before === $got
        );
    }
}

$t->finish();
