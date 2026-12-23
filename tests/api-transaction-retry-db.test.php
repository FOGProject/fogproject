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
$one = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};

/**
 * Makes the first $losses writes of $what to $table fail with $errno.
 */
$lose = static function ($what, $table, $errno, $losses) use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS `lose`');
    $pdo->exec('DELETE FROM `runs`');
    $pdo->exec(
        "CREATE TRIGGER `lose` BEFORE $what ON `$table` FOR EACH ROW BEGIN "
        . 'INSERT INTO `runs` VALUES (1); '
        . "IF (SELECT COUNT(*) FROM `runs`) <= $losses THEN "
        . "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = $errno, MESSAGE_TEXT = 'try restarting transaction'; "
        . 'END IF; END'
    );
};
$seed = static function () use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS `lose`');
    foreach (['webhookEvents', 'tasks', 'hostMAC', 'groupMembers', 'groups', 'hosts', 'history'] as $table) {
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

$t->finish();
