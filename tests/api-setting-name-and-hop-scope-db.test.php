<?php
/**
 * Rules of the generic write routes, on both URL prefixes:
 *
 *   - a setting keeps its name, on an edit and on a bulk edit;
 *   - the server alone sets the key of the entity tags;
 *   - a task joins a multicast session only when every host of the session is
 *     in the caller's sites;
 *   - a snapin task and a multicast session association follow the site of the
 *     host behind their job or task, on a create as on an edit (#2708).
 *
 * Drives the real router against a real per-run database.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-setting-name-and-hop-scope-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP setting name and hop scope: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the rules read.
$pdo->exec("SET SESSION sql_mode = ''");
$one = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
    . "(90001, 'FOG_TEST_KEEPS_NAME', '', 'one', 'Test')"
);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (901, 'in-site'), (902, 'off-site')");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 901)');
// tasktype.1 is a permission only when the type exists.
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy')");
// 9009 and 9010 are a pair: "9009.9" is 9009 to PHP and 9010 to the column.
$pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (9009, 901, 1), (9010, 902, 1)');
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`) VALUES (901, 'one')");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`) VALUES '
    . "(9009, 'a', 901, 1, 1), (9010, 'b', 902, 1, 1)");
// 901 holds the task of host 901, 902 the task of host 902, 903 none.
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`) VALUES (901, 'one'), (902, 'two'), (903, 'three')");
$pdo->exec('UPDATE `tasks` SET `taskMulticastSessionID` = `taskID` - 8108 WHERE `taskID` IN (9009, 9010)');
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`) VALUES '
    . "(9011, 'c', 901, 1, 1)");
// 904 holds tasks of both hosts.
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`) VALUES (904, 'both')");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`) VALUES '
    . "(9020, 'd', 902, 1, 1, 904)");
// Two hosts of the site and an image a multicast can send.
$pdo->exec("INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'one')");
$pdo->exec("INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')");
$pdo->exec("INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES (950, 'im', 'im', 1, 1, 1, '1')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
    . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')"
);
$pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 960, '1')");
$pdo->exec("INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3), (4, 'Complete', 4), (5, 'Canceled', 5)");
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES (8, 'Multi-Cast', 'share-alt', 'type=down mc=yes', 'fog', 'both')");
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (2, 'Capture', 'x', 'fog'), (12, 'Snapins', 'x', 'fog'), (13, 'Snapin', 'x', 'fog'), (14, 'Wake', 'x', 'fog')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (911, 'own-a', 950), (912, 'own-b', 950)");
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 911), (901, 912)');
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (911, '00:11:22:33:44:01', '1'), (912, '00:11:22:33:44:02', '1')");
$pdo->exec(
    'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msClients`, `msInterface`, `msState`, `msNFSGroupID`) '
    . "VALUES (920, 'theirs', 51000, 950, 2, 'lo', 1, 960), (921, 'ours', 51002, 950, 2, 'lo', 1, 960),"
    . " (922, 'mixed', 51004, 950, 2, 'lo', 1, 960), (923, 'empty', 51006, 950, 2, 'lo', 1, 960)"
);
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`) VALUES '
    . "(9030, 'e', 902, 8, 1, 920), (9031, 'f', 901, 8, 1, 921), (9032, 'g', 901, 8, 1, 922), (9033, 'h', 902, 8, 1, 922)");
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
    . "(90002, 'FOG_API_ETAG_KEY', '', 'made-here', 'API System')"
);

$scoped = ['SNAP_PERMS' => 'host.view,host.task,tasktype.1,tasktype.8,task.view,task.create,task.edit,snapin.view,image.view'];
$hops = [
    'snapintask' => ['jobID', ['snapinID' => 901, 'stateID' => 1], 'snapinTasks', 'stJobID', 'stID'],
    'multicastsessionassociation' => ['taskID', ['msID' => 901], 'multicastSessionsAssoc', 'tID', 'msaID'],
];
// The status of a refused field value on each prefix.
foreach (['/fog' => 400, '/fog/api/v1' => 422] as $prefix => $invalid) {
    $call = static function ($method, $path, array $body, array $env = []) use ($db, $prefix) {
        return wsafeRequest(__FILE__, $db, $method, $prefix . $path, json_encode($body), $env);
    };
    $name = static function () use ($one) {
        return $one('SELECT `settingKey` FROM `globalSettings` WHERE `settingID` = 90001');
    };

    foreach (['FOG_TEST_NEW_NAME', 'fog_test_keeps_name'] as $new) {
        $r = $call('PUT', '/setting/90001', ['name' => $new]);
        $t->check("$prefix a new name $new is a $invalid: " . $r['status'], $invalid === $r['status']);
        $t->check("$prefix and the stored one stays", 'FOG_TEST_KEEPS_NAME' === $name());
    }
    $r = $call('PUT', '/setting/join', ['ids' => [90001], 'name' => 'FOG_TEST_NEW_NAME']);
    $t->check("$prefix a bulk edit too: " . $r['status'], $invalid === $r['status'] && 'FOG_TEST_KEEPS_NAME' === $name());
    $r = $call('PUT', '/setting/90001', ['name' => 'FOG_TEST_KEEPS_NAME', 'value' => 'two' . $prefix]);
    $t->check(
        "$prefix the stored name is accepted: " . $r['status'],
        200 === $r['status'] && 'two' . $prefix === $one('SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = 90001')
    );

    $key = static function () use ($one) {
        return $one("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
    };
    foreach (['x', '', 0] as $value) {
        $r = $call('PUT', '/setting/90002', ['value' => $value]);
        $t->check("$prefix the tag key takes no value " . json_encode($value) . ': ' . $r['status'], $invalid === $r['status']);
    }
    $r = $call('PUT', '/setting/join', ['ids' => [90002], 'value' => 'x']);
    $t->check("$prefix nor by a bulk edit: " . $r['status'], $invalid === $r['status'] && 'made-here' === $key());
    $r = $call('PUT', '/setting/90002', ['description' => 'd' . $prefix]);
    $t->check("$prefix its other fields can change: " . $r['status'], 200 === $r['status'] && 'made-here' === $key());
    $pdo->exec('DELETE FROM `globalSettings` WHERE `settingID` = 90002');
    foreach (['FOG_API_ETAG_KEY', ' fog_api_etag_key '] as $new) {
        $r = $call('POST', '/setting', ['name' => $new, 'description' => 'd', 'category' => 'c', 'value' => 'x']);
        $t->check("$prefix nor by a create of '$new': " . $r['status'], $invalid === $r['status'] && 'x' !== $key());
    }
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
    $pdo->exec(
        "INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
        . "(90002, 'FOG_API_ETAG_KEY', '', 'made-here', 'API System')"
    );

    $pdo->exec('DELETE FROM `multicastSessionsAssoc`');
    $pdo->exec('UPDATE `tasks` SET `taskMulticastSessionID` = NULL WHERE `taskID` = 9011');
    $rows = static function () use ($one) {
        return (int)$one('SELECT COUNT(*) FROM `multicastSessionsAssoc`');
    };
    $session = static function () use ($one) {
        return $one('SELECT `taskMulticastSessionID` FROM `tasks` WHERE `taskID` = 9011');
    };
    foreach ([902 => 404, 903 => 404, 99999 => 404, '901.9' => 400] as $id => $status) {
        $r = $call('POST', '/multicastsessionassociation', ['msID' => $id, 'taskID' => 9011], $scoped);
        $t->check("$prefix session $id takes no task: " . $r['status'], $status === $r['status'] && 0 === $rows());
        $r = $call('PUT', '/task/9011', ['multicastSessionID' => $id], $scoped);
        $t->check("$prefix nor through the task: " . $r['status'], $status === $r['status'] && null === $session());
    }
    $r = $call('POST', '/multicastsessionassociation', ['msID' => 901, 'taskID' => 9011], $scoped);
    $t->check("$prefix a session of the site does: " . $r['status'], 1 === $rows());
    $row = (int)$one('SELECT MAX(`msaID`) FROM `multicastSessionsAssoc`');
    $r = $call('PUT', "/multicastsessionassociation/$row", ['msID' => 902], $scoped);
    $t->check(
        "$prefix a move to another session: " . $r['status'],
        404 === $r['status'] && 901 === (int)$one("SELECT `msID` FROM `multicastSessionsAssoc` WHERE `msaID` = $row")
    );
    $r = $call('PUT', "/multicastsessionassociation/$row", ['msID' => 902]);
    $t->check("$prefix an administrator can: " . $r['status'], 902 === (int)$one("SELECT `msID` FROM `multicastSessionsAssoc` WHERE `msaID` = $row"));

    // Another task in a session the caller does not hold alone.
    $pdo->exec('DELETE FROM `multicastSessionsAssoc`');
    $pdo->exec('UPDATE `tasks` SET `taskMulticastSessionID` = 904 WHERE `taskID` = 9009');
    $pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msaID`, `msID`, `tID`) VALUES (904, 904, 9009)');
    $pdo->exec('UPDATE `tasks` SET `taskMulticastSessionID` = NULL WHERE `taskID` = 9011');
    $r = $call('PUT', '/multicastsessionassociation/904', ['taskID' => 9011], $scoped);
    $t->check(
        "$prefix another task in a mixed session: " . $r['status'],
        404 === $r['status'] && 9009 === (int)$one('SELECT `tID` FROM `multicastSessionsAssoc` WHERE `msaID` = 904')
    );
    foreach ([0, ''] as $none) {
        $pdo->exec('UPDATE `tasks` SET `taskMulticastSessionID` = 904 WHERE `taskID` = 9009');
        $r = $call('PUT', '/task/9009', ['multicastSessionID' => $none], $scoped);
        $t->check(
            "$prefix " . json_encode($none) . ' takes a task out: ' . $r['status'],
            200 === $r['status'] && !(int)$one('SELECT `taskMulticastSessionID` FROM `tasks` WHERE `taskID` = 9009')
        );
    }
    $pdo->exec('UPDATE `tasks` SET `taskMulticastSessionID` = 901 WHERE `taskID` = 9009');
    $pdo->exec('DELETE FROM `multicastSessionsAssoc`');

    // A join by name.
    $join = static function ($name, array $env) use ($call, $pdo, $one) {
        $pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');
        $body = ['taskTypeID' => 8, 'wol' => 0, 'taskName' => $name, 'sessionjoin' => true];
        $status = $call('POST', '/host/911/task', $body, $env)['status'];

        return [$status, (int)$one('SELECT MAX(`taskMulticastSessionID`) FROM `tasks` WHERE `taskHostID` = 911')];
    };
    $created = 400 === $invalid ? 200 : 201;
    foreach ([['theirs', $scoped, 404, 0], ['ours', $scoped, $created, 921], ['theirs', [], $created, 920]] as $case) {
        $got = $join($case[0], $case[1]);
        $t->check("$prefix a join of '{$case[0]}': " . json_encode($got), [$case[2], $case[3]] === $got);
    }
    $pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');

    // A PIN: 922 holds a task of each host, 923 none.
    $pin = ['SNAP_PERMS' => $scoped['SNAP_PERMS'] . ',task.task'];
    foreach ([[920, $pin, 404], [922, $pin, 404], [921, $pin, 201], [923, $pin, 201], [922, [], 201]] as $case) {
        $pdo->exec('DELETE FROM `bootPins`');
        $r = $call('POST', "/multicastsession/{$case[0]}/pin", [], $case[1]);
        $t->check(
            "$prefix a PIN of session {$case[0]}: " . $r['status'],
            $case[2] === $r['status'] && (201 === $case[2] ? 1 : 0) === (int)$one('SELECT COUNT(*) FROM `bootPins`')
        );
    }

    // A multicast task that names no session: which waiting one it joins.
    // $only is the one session that waits; 0 means it makes its own.
    $reuse = static function ($only, array $env) use ($call, $pdo, $one) {
        $pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');
        $pdo->exec('DELETE FROM `multicastSessions` WHERE `msID` > 930');
        $pdo->exec("UPDATE `multicastSessions` SET `msState` = IF(`msID` = $only, 1, 5) WHERE `msID` BETWEEN 920 AND 923");
        $r = $call('POST', '/host/911/task', ['taskTypeID' => 8, 'wol' => 0, 'taskName' => 'auto'], $env);
        $got = (int)$one('SELECT MAX(`taskMulticastSessionID`) FROM `tasks` WHERE `taskHostID` = 911');

        return $got > 930 ? 0 : ($got ?: $r['status'] . ' ' . $r['body']);
    };
    $pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msState`) VALUES (930, 'last', 5)");
    foreach (['a site user' => $scoped, 'an administrator' => []] as $who => $env) {
        foreach ([921 => 921, 920 => 0, 922 => 0, 923 => 0] as $only => $joins) {
            $got = $reuse($only, $env);
            $t->check("$prefix $who, session $only waits: " . json_encode($got), $joins === $got);
        }
    }
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (905, 'second')");
    $pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (905, 911)');
    $t->check("$prefix a host in one more site makes its own", 0 === $reuse(921, []));
    $pdo->exec('UPDATE `sites` SET `siteCatchAll` = 1 WHERE `siteID` = 905');
    $t->check("$prefix the catch-all sets no host apart", 921 === $reuse(921, []));
    $pdo->exec('DELETE FROM `siteHostMembers` WHERE `shmSiteID` = 905');
    $pdo->exec('DELETE FROM `sites` WHERE `siteID` = 905');
    $pdo->exec('UPDATE `sites` SET `siteCatchAll` = 1 WHERE `siteID` = 901');
    $t->check("$prefix with no site in use, any session serves", 922 === $reuse(922, []));
    $pdo->exec('UPDATE `sites` SET `siteCatchAll` = NULL WHERE `siteID` = 901');
    $pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');
    $pdo->exec('DELETE FROM `multicastSessions` WHERE `msID` >= 930');
    $pdo->exec('UPDATE `multicastSessions` SET `msState` = 1 WHERE `msID` BETWEEN 920 AND 923');

    foreach ($hops as $class => $spec) {
        list($field, $rest, $table, $column, $idColumn) = $spec;
        $count = static function () use ($one, $table) {
            return (int)$one("SELECT COUNT(*) FROM `$table`");
        };
        // The other prefix wrote the same rows.
        $pdo->exec("DELETE FROM `$table`");
        $before = 0;
        foreach ([[9010, 404], [99999, 404], ['9009.9', 400], [[9010], 400]] as $case) {
            list($id, $status) = $case;
            $r = $call('POST', "/$class", [$field => $id] + $rest, $scoped);
            $t->check(
                "$prefix POST $class $field " . json_encode($id) . " is a $status: " . $r['status'],
                $status === $r['status'] && $before === $count()
            );
        }
        $r = $call('POST', "/$class", [$field => 9009] + $rest, $scoped);
        $t->check("$prefix POST $class in the site is written: " . $r['status'] . ' ' . substr($r['body'], 0, 200), $before + 1 === $count());
        $row = (int)$one("SELECT MAX(`$idColumn`) FROM `$table`");
        $r = $call('PUT', "/$class/$row", [$field => '9009.9'], $scoped);
        $t->check(
            "$prefix PUT $class with a fraction is a 400: " . $r['status'],
            400 === $r['status'] && 9009 === (int)$one("SELECT `$column` FROM `$table` WHERE `$idColumn` = $row")
        );
        $r = $call('POST', "/$class", [$field => 9010] + $rest);
        $t->check("$prefix an administrator is not refused: " . $r['status'], $before + 2 === $count());
    }
}
$t->finish();
