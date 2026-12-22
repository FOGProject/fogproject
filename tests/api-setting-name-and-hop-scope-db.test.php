<?php
/**
 * Two rules of the generic write routes, on both URL prefixes:
 *
 *   - a setting keeps its name, on an edit and on a bulk edit;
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
// 9009 and 9010 are a pair: "9009.9" is 9009 to PHP and 9010 to the column.
$pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (9009, 901, 1), (9010, 902, 1)');
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`) VALUES (901, 'one')");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`) VALUES '
    . "(9009, 'a', 901, 1, 1), (9010, 'b', 902, 1, 1)");
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`) VALUES (901, 'one')");

$scoped = ['SNAP_PERMS' => 'host.view,task.view,task.create,task.edit,snapin.view,image.view'];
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
