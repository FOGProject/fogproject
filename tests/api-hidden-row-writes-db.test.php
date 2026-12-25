<?php
/**
 * A write to a row the caller may not see answers as a missing row does, and
 * shows nothing (#3427). On both URL prefixes:
 *
 *   - PATCH, PUT and DELETE of a row on another site's host or group are the
 *     404 of a missing id, with an empty body, a field, an If-Match, and
 *     while another connection holds the lock of the row;
 *   - a cancel and a task start on such a row are the same 404;
 *   - a bulk update leaves such a row out, as it does a missing one;
 *   - the row is unchanged;
 *   - the caller's own membership of another site's user group can be read,
 *     and a write of it is that same 404 (#3414);
 *   - a row on the caller's host that names a task of another site, or a task
 *     that is gone, is that same 404 for a write, on API v2 too;
 *   - the answer of an update lists the related rows that a GET lists;
 *   - a row of the caller's site and a caller with full access work as before.
 *
 * Drives the real router against a real per-run database.
 *
 * FOG_TEST_SERIAL: holds a server-wide GET_LOCK
 *
 * Usage: FOG_TEST_DSN=... php tests/api-hidden-row-writes-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hidden row writes: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the rules read.
$pdo->exec("SET SESSION sql_mode = ''");
// Hosts 901 and 903 and group 901 are on the caller's site. 902 are not.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (901, 'in-site'), (902, 'off-site'), (903, 'in-site-2')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (901, 'in'), (902, 'off')");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 901), (901, 903)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (901, 901)');
$pdo->exec("INSERT INTO `inventory` (`iID`, `iHostID`, `iPrimaryUser`) VALUES (901, 901, 'canary-in'), (902, 902, 'canary-off')");
// 912 is on the caller's host, in a group of another site.
$pdo->exec('INSERT INTO `groupMembers` (`gmID`, `gmHostID`, `gmGroupID`) VALUES (911, 901, 901), (912, 901, 902)');
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy')");
// 921 and 924 are of the caller's host. 922 is of a group of another site that
// has the caller's host in it.
$pdo->exec(
    'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stMinute`, `stGroupHostID`, `stIsGroup`, `stTaskTypeID`, `stActive`) '
    . "VALUES (921, 'own', 'C', '5', 901, '0', 1, '1'), (922, 'off', 'C', '5', 902, '1', 1, '1'), (924, 'own2', 'C', '5', 901, '0', 1, '1')"
);
// User 2 is on the caller's site too. 931 is the caller's own membership of a
// user group of no site, which grants nothing.
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 2)');
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (902, 'off')");
$pdo->exec('INSERT INTO `userGroupMembers` (`ugmID`, `ugmGroupID`, `ugmUserID`) VALUES (931, 902, 1)');
// On the caller's host: 941 names a task of another site, 942 a task that is
// gone, 943 a task of the site.
$pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (901, 'in', 901, 1, 1), (902, 'off', 902, 1, 1)");
$pdo->exec(
    'INSERT INTO `nfsFailures` (`nfID`, `nfNodeID`, `nfTaskID`, `nfHostID`, `nfGroupID`, `nfDateTime`) '
    . "VALUES (941, 1, 902, 901, 1, '2026-01-01 00:00:00'), (942, 1, 999, 901, 1, '2026-01-01 00:00:00'), (943, 1, 901, 901, 1, '2026-01-01 00:00:00')"
);

$perms = [];
foreach (['host', 'group', 'inventory', 'groupassociation', 'task', 'scheduledtask', 'usergroup', 'usergroupmember'] as $class) {
    foreach (['view', 'create', 'edit', 'delete'] as $verb) {
        $perms[] = "$class.$verb";
    }
}
$scoped = ['SNAP_PERMS' => implode(',', $perms) . ',task.task,task.cancel,tasktype.1'];
$rows = static function () use ($pdo) {
    return json_encode([
        $pdo->query('SELECT * FROM `inventory` ORDER BY `iID`')->fetchAll(\PDO::FETCH_NUM),
        $pdo->query('SELECT * FROM `groupMembers` ORDER BY `gmID`')->fetchAll(\PDO::FETCH_NUM),
        $pdo->query('SELECT * FROM `scheduledTasks` WHERE `stID` = 922')->fetchAll(\PDO::FETCH_NUM),
    ]);
};
$before = $rows();
$hidden = [
    ['/inventory/', 902, 'inventory', ['other1' => 'x']],
    ['/groupassociation/', 912, 'groupMembers', ['hostID' => 901]],
];
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $call = static function ($method, $path, $body = null, array $env = []) use ($db, $prefix) {
        return wsafeRequest(__FILE__, $db, $method, $prefix . $path, null === $body ? '' : json_encode($body), $env);
    };
    // The body names a request id of its own on v1.
    $plain = static function (array $r) {
        return $r['status'] . ' ' . preg_replace('/"(requestId|instance|request_id)":"[^"]*",?/', '', (string)$r['body']);
    };
    foreach ($hidden as list($path, $id, $table, $change)) {
        $t->check("$prefix GET $path$id is hidden", 404 === $call('GET', $path . $id, null, $scoped)['status']);
        foreach (
            [
                ['PATCH', new \stdClass()], ['PUT', new \stdClass()], ['PATCH', $change], ['DELETE', null]
            ] as list($verb, $body)
        ) {
            foreach ([[], ['HTTP_IF_MATCH' => '"x"']] as $match) {
                $what = "$prefix $verb $path$id " . json_encode($body) . ($match ? ' with If-Match' : '');
                $lock = 'fog_etag_' . md5("$db.$table.$id");
                $pdo->query("SELECT GET_LOCK('$lock', 5)")->fetchAll();
                $r = $call($verb, $path . $id, $body, $scoped + $match);
                $pdo->query("SELECT RELEASE_LOCK('$lock')")->fetchAll();
                $gone = $call($verb, $path . '99999', $body, $scoped + $match);
                $t->check("$what is the 404 of a missing row: " . $r['status'] . ' ' . $r['body'], 404 === $r['status'] && $plain($r) === $plain($gone));
            }
        }
    }
    foreach ([['DELETE', '/scheduledtask/%d/cancel', null], ['POST', '/scheduledtask/%d/task', ['taskTypeID' => 1]]] as list($verb, $path, $body)) {
        $r = $call($verb, sprintf($path, 922), $body, $scoped);
        $gone = $call($verb, sprintf($path, 99999), $body, $scoped);
        $t->check("$prefix $verb $path of a hidden row is the 404 of a missing row: " . $r['status'] . ' ' . $r['body'], 404 === $r['status'] && $plain($r) === $plain($gone));
    }
    foreach (
        [
            ['/groupassociation/join', ['ids' => [912], 'hostID' => 903]],
            ['/inventory/join', ['ids' => [902], 'other1' => 'x']],
            ['/scheduledtask/join', ['ids' => [922], 'name' => 'x']]
        ] as list($path, $body)
    ) {
        $r = $call('PUT', $path, $body, $scoped);
        $gone = $call('PUT', $path, ['ids' => [99999]] + $body, $scoped);
        $t->check("$prefix PUT $path with a hidden row is the answer of a missing row: " . $r['status'] . ' ' . $r['body'], $r['status'] === $gone['status'] && $plain($r) === $plain($gone));
    }
    $t->check("$prefix no refusal changed a row", $before === $rows());
    // The caller's own row: a read shows it, a write is judged by its group.
    $member = static function () use ($pdo) {
        return json_encode($pdo->query('SELECT `ugmGroupID`, `ugmUserID` FROM `userGroupMembers` WHERE `ugmID` = 931')->fetchAll(\PDO::FETCH_NUM));
    };
    $r = $call('GET', '/usergroup/902', null, $scoped);
    $t->check("$prefix the user group of another site is not open: " . $r['status'], in_array($r['status'], [403, 404], true));
    $r = $call('GET', '/usergroupmember/931', null, $scoped);
    $t->check("$prefix GET shows the caller's own membership: " . $r['status'] . ' ' . $r['body'], 200 === $r['status'] && 931 === (int)(json_decode((string)$r['body'], true)['id'] ?? 0));
    foreach ([['PUT', ['userID' => 2]], ['PATCH', ['userID' => 2]], ['DELETE', null]] as list($verb, $body)) {
        $r = $call($verb, '/usergroupmember/931', $body, $scoped);
        $gone = $call($verb, '/usergroupmember/99999', $body, $scoped);
        $t->check("$prefix $verb of the caller's own membership is the 404 of a missing row: " . $r['status'] . ' ' . $r['body'], 404 === $r['status'] && $plain($r) === $plain($gone));
        $t->check("$prefix $verb leaves the membership unchanged, got " . $member(), '[[902,1]]' === str_replace('"', '', $member()));
    }
    $r = $call('PUT', '/usergroupmember/join', ['ids' => [931], 'userID' => 2], $scoped);
    $gone = $call('PUT', '/usergroupmember/join', ['ids' => [99999], 'userID' => 2], $scoped);
    $t->check("$prefix the bulk PUT of it is the answer of a missing row: " . $r['status'], $plain($r) === $plain($gone));
    $t->check("$prefix the bulk PUT leaves the membership unchanged, got " . $member(), '[[902,1]]' === str_replace('"', '', $member()));
    // A row that stores a host and a task: a write is judged by both.
    $failures = static function () use ($pdo) {
        return implode(',', $pdo->query('SELECT CONCAT(`nfID`, ":", `nfNodeID`) FROM `nfsFailures` WHERE `nfID` < 943 ORDER BY `nfID`')->fetchAll(\PDO::FETCH_COLUMN));
    };
    foreach ([941 => 'a task of another site', 942 => 'a task that is gone'] as $id => $what) {
        foreach ([['PATCH', ['storagenodeID' => 7]], ['DELETE', null]] as list($verb, $body)) {
            $r = $call($verb, "/nodefailure/$id", $body, $scoped);
            $gone = $call($verb, '/nodefailure/99999', $body, $scoped);
            $t->check("$prefix $verb of a row that names $what is the 404 of a missing row: " . $r['status'] . ' ' . $r['body'], 404 === $r['status'] && $plain($r) === $plain($gone));
        }
    }
    $r = $call('PUT', '/nodefailure/join', ['ids' => [941, 942, 943], 'storagenodeID' => 7], $scoped);
    $t->check("$prefix no write changed those rows, got " . $failures(), '941:1,942:1' === $failures());
    $t->check("$prefix the bulk PUT writes the row of the site's task: " . $r['status'], 7 === (int)$pdo->query('SELECT `nfNodeID` FROM `nfsFailures` WHERE `nfID` = 943')->fetchColumn());
    $pdo->exec('UPDATE `nfsFailures` SET `nfNodeID` = 1');
    // A bulk update of both kinds writes the row of the site only.
    $r = $call('PUT', '/inventory/join', ['ids' => [901, 902], 'other2' => 'b' . $prefix], $scoped);
    $t->check("$prefix a bulk update writes the row of the site only: " . $r['status'], ['b' . $prefix, ''] === $pdo->query('SELECT `iOtherTag1` FROM `inventory` ORDER BY `iID`')->fetchAll(\PDO::FETCH_COLUMN));
    $own = '/fog' === $prefix ? 921 : 924;
    $r = $call('PUT', '/scheduledtask/join', ['ids' => [$own, 922], 'name' => 'both'], $scoped);
    $t->check("$prefix ... and so for a scheduled task: " . $r['status'], ['both', 'off'] === $pdo->query("SELECT `stName` FROM `scheduledTasks` WHERE `stID` IN ($own, 922) ORDER BY `stID` = 922")->fetchAll(\PDO::FETCH_COLUMN));
    $r = $call('DELETE', "/scheduledtask/$own/cancel", null, $scoped);
    $t->check("$prefix a site user can cancel a task of the site: " . $r['status'] . ' ' . $r['body'], $r['status'] < 300 && 0 === (int)$pdo->query("SELECT COUNT(*) FROM `scheduledTasks` WHERE `stID` = $own")->fetchColumn());

    // The answer of an update.
    foreach ([$scoped, []] as $env) {
        $read = $call('GET', '/host/901?expand=groups', null, $env);
        $write = $call('PATCH', '/host/901?expand=groups', new \stdClass(), $env);
        $who = $env ? 'a site user' : 'an administrator';
        $groups = static function (array $r) {
            $body = json_decode((string)$r['body'], true);

            return json_encode([$body['groups'] ?? null, $body['groups_total'] ?? null]);
        };
        $t->check(
            "$prefix an update shows $who the groups a GET shows: " . $write['status'],
            200 === $write['status'] && $groups($read) === $groups($write)
        );
        $t->check("$prefix and the group of the other site only to an administrator", (bool)$env === (false === strpos($groups($write), '902')));
    }

    // What the caller may see, and full access.
    $r = $call('PATCH', '/inventory/901', ['other1' => 'n' . $prefix], $scoped);
    $t->check("$prefix a row of the site can change: " . $r['status'], 200 === $r['status'] && false !== strpos((string)$r['body'], 'canary-in'));
    $r = $call('PATCH', '/inventory/902', new \stdClass());
    $t->check("$prefix an administrator can write each row: " . $r['status'], 200 === $r['status'] && false !== strpos((string)$r['body'], 'canary-off'));
    $before = $rows();
}
// API v2 reads with the rule of a read, and writes with the rule of a write.
foreach ([941 => 'a task of another site', 942 => 'a task that is gone'] as $id => $what) {
    foreach (['GET' => 200, 'PATCH' => 404, 'DELETE' => 404] as $verb => $status) {
        $r = wsafeRequest(__FILE__, $db, $verb, "/fog/api/v2/node-failures/$id", 'PATCH' === $verb ? '{}' : '', $scoped + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
        $t->check("API v2 $verb of a row that names $what is $status: " . $r['status'] . ' ' . $r['body'], $status === $r['status']);
    }
}
$left = (int)$pdo->query('SELECT COUNT(*) FROM `nfsFailures` WHERE `nfID` IN (941, 942)')->fetchColumn();
$t->check("API v2 left both rows, got $left", 2 === $left);
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/api/v1/groupassociation/911', '', $scoped);
$t->check('a site user can delete a row of the site: ' . $r['status'], $r['status'] < 300 && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `groupMembers` WHERE `gmID` = 911')->fetchColumn());

$t->finish();
