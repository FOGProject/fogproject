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
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
    . "(90002, 'FOG_API_ETAG_KEY', '', 'made-here', 'API System')"
);

$scoped = ['SNAP_PERMS' => 'host.view,tasktype.1,task.view,task.create,task.edit,snapin.view,image.view'];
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
