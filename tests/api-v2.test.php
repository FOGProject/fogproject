<?php
/**
 * What /api/v2 refuses, narrows and converts, through the REAL router on a
 * REAL database (ADR 0050). tests/openapi-contract-v2.test.php checks the
 * shape of every answer; this checks the rules around it.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v2 rules were not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
$one = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)')
    ->execute(['view', hash('sha256', 'fog_v2_view'), '["host.view"]']);

/** One v2 request. The Bearer token of user 1 goes with it unless $env says. */
$call = static function ($method, $path, $body = null, array $env = []) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/api/v2' . $path,
        null === $body ? '' : (is_string($body) ? $body : json_encode($body)),
        $env + ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER],
        false
    );
    $r['json'] = json_decode($r['body'], true);
    $r['code'] = (string)($r['json']['code'] ?? '');

    return $r;
};
/** Checks a refusal: the status, the code and the v2 body. */
$refused = static function ($label, $r, $status, $code) use ($t) {
    $t->check(
        "$label: $status $code, got " . $r['status'] . ' ' . $r['code'],
        $status === $r['status'] && $code === $r['code']
        && 'application/problem+json' === $r['type']
        && !isset($r['json']['error'])
        && 'stable' === ($r['headers']['fog-api-stability'] ?? '')
        && isset($r['headers']['fog-request-id'])
    );
};

// The fixture has sites. A token with no `*` is held to its owner's site.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'v2 site')");
$pdo->exec("INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)");
$pdo->exec("INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 1)");
$pdo->exec("INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (901, 1)");
$pdo->exec('DELETE FROM `siteHostMembers` WHERE `shmSiteID` <> 901');

// ---- who may call.
$none = ['HTTP_AUTHORIZATION' => ''];
$legacy = [
    'HTTP_AUTHORIZATION' => '',
    'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
    'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken'),
    'HTTPS' => 'on',
];
$refused('no credential', $call('GET', '/hosts', null, $none), 401, 'auth.unauthenticated');
$refused('the legacy token pair', $call('GET', '/hosts', null, $legacy), 401, 'auth.bearer_required');
$refused(
    'a password',
    $call('GET', '/hosts', null, ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('snapshot:x'), 'HTTPS' => 'on']),
    401,
    'auth.bearer_required'
);
$refused('a bad token', $call('GET', '/hosts', null, ['HTTP_AUTHORIZATION' => 'Bearer nope']), 401, 'auth.token_invalid');
$refused('plain HTTP', $call('GET', '/hosts', null, ['HTTPS' => '']), 403, 'auth.tls_required');
$refused('a session and no token', $call('GET', '/hosts', null, $none + ['SNAP_SESSION' => '1']), 401, 'auth.unauthenticated');
$refused('an unknown path with no credential', $call('GET', '/nope', null, $none), 401, 'auth.unauthenticated');
$narrow = ['HTTP_AUTHORIZATION' => 'Bearer fog_v2_view'];
$t->check('a narrow token reads a host', 200 === $call('GET', '/hosts/1', null, $narrow)['status']);
$refused('a narrow token deletes a host', $call('DELETE', '/hosts/1', null, $narrow), 403, 'auth.forbidden');
$refused(
    'a narrow token with the session of an administrator',
    $call('DELETE', '/hosts/1', null, $narrow + ['SNAP_SESSION' => '1']),
    403,
    'auth.forbidden'
);
$refused('a wrong method on a class the token may not view', $call('DELETE', '/images', null, $narrow), 403, 'auth.forbidden');
$r = $call('DELETE', '/images');
$refused('a wrong method', $r, 405, 'request.method_not_allowed');
$t->check('Allow names the methods', 'GET, POST, HEAD' === ($r['headers']['allow'] ?? ''));
$refused('the v1 spelling of a path', $call('GET', '/host/1'), 404, 'route.not_found');
$refused('an agent path', $call('POST', '/agent/v1/poll', '{}'), 404, 'route.not_found');
$refused('a token endpoint', $call('POST', '/oauth/token', null, $none), 401, 'auth.unauthenticated');
$t->check('no v2 answer is marked deprecated', !isset($call('GET', '/hosts/1')['headers']['deprecation']));

$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '0' WHERE `settingKey` = 'FOG_API_ENABLED'");
$refused('the API is off', $call('GET', '/hosts'), 503, 'server.unavailable');
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '1' WHERE `settingKey` = 'FOG_API_ENABLED'");
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '203.0.113.0/24' WHERE `rName` = 'CFX Administrator'");
$refused('a role that does not allow the network', $call('GET', '/hosts'), 403, 'auth.network_denied');
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '' WHERE `rName` = 'CFX Administrator'");
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '1' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
// The window is one minute. Do not start in the last seconds of one.
$left = 60 - time() % 60;
if ($left < 10) {
    sleep($left + 1);
}
$call('GET', '/hosts/1');
$refused('too many requests', $call('GET', '/hosts/1'), 429, 'rate_limit.exceeded');
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");

$r = $call('GET', '/hosts/1', null, ['HTTP_TRACEPARENT' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']);
$t->check('a traceparent is echoed', false !== strpos(json_encode($r['headers']), '4bf92f3577b34da6a3ce929d0e0e4736'));

// ---- the site boundary, on every read and write by id.
$pdo->exec('INSERT IGNORE INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (2, 1), (1, 2)');
$scoped = ['SNAP_PERMS' => 'host.view,host.edit,host.delete,group.view,group.edit,task.view,snapin.view,snapin.edit,snapin.create,snapin.delete,host.task,task.create,task.edit'];
$r = $call('GET', '/hosts', null, $scoped);
$t->check('a site caller lists its hosts only: ' . json_encode(array_column((array)$r['json']['data'], 'id')), [1] === array_column((array)$r['json']['data'], 'id'));
$t->check('and the total counts them only', 1 === ($r['json']['page']['total'] ?? null));
foreach (
    [
        ['GET', '/hosts/2', null], ['PATCH', '/hosts/2', ['description' => 'x']], ['PUT', '/hosts/2', ['description' => 'x']],
        ['DELETE', '/hosts/2', null], ['POST', '/hosts/2/tasks', ['taskTypeId' => 1]], ['POST', '/hosts/2/actions/cancel-task', null]
    ] as $case
) {
    $refused($case[0] . ' ' . $case[1] . ' on another site', $call($case[0], $case[1], $case[2], $scoped), 404, 'host.not_found');
}
$row = (int)$one('SELECT `saID` FROM `snapinAssoc` WHERE `saHostID` = 2 LIMIT 1');
foreach ([['GET', null], ['PATCH', ['sequence' => 1]]] as $case) {
    $r = $call($case[0], '/snapin-associations/' . $row, $case[1], $scoped);
    $t->check($case[0] . ' of a row on another site\'s host is 404, got ' . $r['status'], 404 === $r['status']);
}
$r = $call('GET', '/snapin-associations', null, $scoped);
$t->check('a list holds no row on another site\'s host', [1] === array_values(array_unique(array_column((array)$r['json']['data'], 'hostId'))));
$t->check('a group shows only the hosts the caller may see', [1] === $call('GET', '/groups/1', null, $scoped)['json']['hostIds']);
$t->check('a host shows only the groups the caller may see', [1] === $call('GET', '/hosts/1', null, $scoped)['json']['groupIds']);
$r = $call('PATCH', '/groups/1', ['hostIds' => []], $scoped);
$t->check(
    'a replace of the hosts keeps the hidden one: ' . $r['status'],
    200 === $r['status'] && [] === $r['json']['hostIds']
    && 1 === (int)$one('SELECT COUNT(*) FROM `groupMembers` WHERE `gmGroupID` = 1 AND `gmHostID` = 2')
    && 0 === (int)$one('SELECT COUNT(*) FROM `groupMembers` WHERE `gmGroupID` = 1 AND `gmHostID` = 1')
);

// A row whose host is one hop away: the job of a host on another site.
$job = (int)$one('SELECT `sjID` FROM `snapinJobs` WHERE `sjHostID` <> 1 LIMIT 1');
$before = (int)$one('SELECT COUNT(*) FROM `snapinTasks`');
$r = $call('POST', '/snapin-tasks', ['jobId' => $job, 'snapinId' => 5, 'stateId' => 1], $scoped);
$refused('a snapin task on a job of another site', $r, 422, 'validation.invalid');
$t->check('names the job', 'jobId' === $r['json']['errors'][0]['field']);
$t->check('and writes nothing', $before === (int)$one('SELECT COUNT(*) FROM `snapinTasks`'));
$r = $call('PATCH', '/snapin-tasks/' . (int)$one('SELECT `stID` FROM `snapinTasks` JOIN `snapinJobs` ON `sjID` = `stJobID` WHERE `sjHostID` = 1 LIMIT 1'), ['jobId' => $job], $scoped);
$refused('a move of a snapin task to such a job', $r, 422, 'validation.invalid');

// 9002 holds a task of host 2, 9003 no task, 9001 a task of host 1.
$group = (int)$one('SELECT MIN(`ngID`) FROM `nfsGroups`');
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`) VALUES (9001, 'a', $group), (9002, 'b', $group), (9003, 'c', $group)");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`) VALUES '
    . "(9001, 'a', 1, 1, 1, 9001), (9002, 'b', 2, 1, 1, 9002), (9004, 'd', 1, 1, 1, NULL)");
foreach ([9002, 9003] as $session) {
    $r = $call('PATCH', '/tasks/9004', ['multicastSessionId' => $session], $scoped);
    $refused("session $session through the task", $r, 422, 'validation.invalid');
}
$pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msaID`, `msID`, `tID`) VALUES (9050, 9001, 9001), (9051, 9001, 9002)');
$r = $call('GET', '/multicast-sessions/9001', null, $scoped);
$t->check('a session with a host of another site is hidden, as in v1 (#3414): ' . $r['body'], 404 === $r['status']);
$t->check('an administrator sees all of them', [9001, 9002] === ($call('GET', '/multicast-sessions/9001')['json']['taskIds'] ?? null));
$refused('a write of the tasks', $call('PATCH', '/multicast-sessions/9001', ['taskIds' => []]), 422, 'validation.invalid');
$tasker = ['SNAP_PERMS' => $scoped['SNAP_PERMS'] . ',tasktype.1,tasktype.8'];
// A deploy that FOG_FIRMWARE_WITH_DEPLOY flagged (#3147). It reads as true, so a
// true is no change of the value, but from a PATCH it is a person's request.
$flags = static function () use ($pdo) {
    return $pdo->query('SELECT CONCAT(`taskFirmwareFirst`, `taskFirmwareBySetting`) FROM `tasks` WHERE `taskID` = 9004')->fetchColumn();
};
$saved = $pdo->query('SELECT `taskTypeID`, `taskFirmwareFirst`, `taskFirmwareBySetting` FROM `tasks` WHERE `taskID` = 9004')->fetch(\PDO::FETCH_NUM);
$flag = "UPDATE `tasks` SET `taskTypeID` = 1, `taskFirmwareFirst` = '1', `taskFirmwareBySetting` = 1 WHERE `taskID` = 9004";
// tasktype.30 exists only with the task type.
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (30, 'Firmware Update', 'x', 'fog')");
$pdo->exec($flag);
$r = $call('PATCH', '/tasks/9004', ['name' => 'renamed']);
$t->check('a flag of the setting stays when a PATCH does not name it: ' . $r['status'] . ' ' . $flags(), 200 === $r['status'] && '11' === $flags());
$r = $call('PATCH', '/tasks/9004', ['firmwareFirst' => true]);
$t->check('a PATCH of firmwareFirst true makes it a request: ' . $r['status'] . ' ' . $flags(), 200 === $r['status'] && '10' === $flags());
$pdo->exec($flag);
$r = $call('PATCH', '/tasks/9004', ['firmwareFirst' => true], $tasker);
$t->check('not from a user without tasktype.30: ' . $r['status'] . ' ' . $flags(), 200 === $r['status'] && '11' === $flags());
$read = $call('GET', '/tasks/9004')['json'];
$r = $call('PUT', '/tasks/9004', $read);
$t->check('nor from a PUT of what a GET gave: ' . $r['status'] . ' ' . $r['code'] . ' ' . $flags(), 200 === $r['status'] && '11' === $flags());
$pdo->prepare('UPDATE `tasks` SET `taskTypeID` = ?, `taskFirmwareFirst` = ?, `taskFirmwareBySetting` = ? WHERE `taskID` = 9004')->execute($saved);
$r = $call('PATCH', '/tasks/9001', ['multicastSessionId' => null], $tasker);
$t->check(
    'null takes a task out of its session: ' . $r['status'],
    200 === $r['status'] && !$one('SELECT `taskMulticastSessionID` FROM `tasks` WHERE `taskID` = 9001')
);

$site = (int)$one('SELECT `shmSiteID` FROM `siteHostMembers` WHERE `shmHostID` = 1 LIMIT 1');
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES (8, 'Multi-Cast', 'x', 'type=down mc=yes', 'fog', 'both')");
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (2, 'Capture', 'x', 'fog'), (12, 'Snapins', 'x', 'fog'), (13, 'Snapin', 'x', 'fog'), (14, 'Wake', 'x', 'fog')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES (950, 'im', 'im', 1, 1, 1, '1')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
    . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')"
);
$pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 960, '1')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (911, 'own-a', 950)");
$pdo->exec("INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES ($site, 911)");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (911, '00:11:22:33:44:01', '1')");
$pdo->exec(
    'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msClients`, `msInterface`, `msState`, `msNFSGroupID`) '
    . "VALUES (920, 'theirs', 51000, 950, 2, 'lo', 1, 960), (921, 'ours', 51002, 950, 2, 'lo', 1, 960)"
);
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`) VALUES '
    . "(9030, 'e', 2, 8, 1, 920), (9031, 'f', 1, 8, 1, 921)");
foreach ([['theirs', $tasker, 404, 0], ['ours', $tasker, 201, 921], ['theirs', [], 201, 920]] as $case) {
    $pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');
    $r = $call('POST', '/hosts/911/tasks', ['taskTypeId' => 8, 'taskName' => $case[0], 'sessionJoin' => true], $case[1]);
    $got = [$r['status'], (int)$one('SELECT MAX(`taskMulticastSessionID`) FROM `tasks` WHERE `taskHostID` = 911')];
    $t->check("a join of '{$case[0]}': " . json_encode($got) . ' ' . $r['body'], [$case[2], $case[3]] === $got);
}
// With no session named: it joins the one of its own sites, else makes one.
foreach (['its site waits' => [1, 921], 'only another site waits' => [5, 0]] as $what => list($state, $joins)) {
    foreach (['a site user' => $tasker, 'an administrator' => []] as $who => $env) {
        $pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');
        $pdo->exec("UPDATE `multicastSessions` SET `msState` = $state WHERE `msID` = 921");
        $last = (int)$one('SELECT MAX(`msID`) FROM `multicastSessions`');
        $r = $call('POST', '/hosts/911/tasks', ['taskTypeId' => 8, 'taskName' => 'auto'], $env);
        $got = (int)$one('SELECT MAX(`taskMulticastSessionID`) FROM `tasks` WHERE `taskHostID` = 911');
        $t->check(
            "$who, no session named, $what: $got " . $r['body'],
            201 === $r['status'] && ($joins ? $joins === $got : $got > $last)
        );
        $pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');
        $pdo->exec("DELETE FROM `multicastSessions` WHERE `msID` > $last");
    }
}
$pdo->exec('UPDATE `multicastSessions` SET `msState` = 1 WHERE `msID` = 921');

// ---- the classes that name no host in a column.
$pdo->exec('DELETE FROM `tasks` WHERE `taskHostID` = 911');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (902, 'other site')");
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`) VALUES (922, 'mixed', 960), (923, 'empty', 960)");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`) VALUES '
    . "(9034, 'g', 1, 8, 1), (9035, 'h', 2, 8, 1)");
$pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (922, 9034), (922, 9035)');
// A session of the caller's site shows with no host and with a host of no
// site, and hides with a host of another site (#3535). A session of no site
// with no host is open to every site (#3414).
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (919, 'v2-other-site')");
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (902, 919)');
$pdo->exec('INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`, `msSiteID`) VALUES '
    . "(924, 'own empty', 960, 901), (925, 'other empty', 960, 902), (926, 'own no site', 960, 901), (927, 'own moved', 960, 901)");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`) VALUES '
    . "(9036, 'i', 2, 8, 1, 926), (9037, 'j', 919, 8, 1, 927)");
$pdo->exec('INSERT INTO `history` (`hID`, `hText`, `hUser`, `hTime`, `hSubjectType`, `hSubjectID`) VALUES '
    . "(9501, 'a', 'u', '2026-01-01 00:00:01', 'host', 1), (9502, 'b', 'u', '2026-01-01 00:00:02', 'host', 2),"
    . " (9503, 'c', 'u', '2026-01-01 00:00:03', 'site', 901), (9504, 'd', 'u', '2026-01-01 00:00:04', 'site', 902),"
    . " (9505, 'e', 'u', '2026-01-01 00:00:05', 'task', 9034), (9506, 'f', 'u', '2026-01-01 00:00:06', 'task', 9035),"
    . " (9507, 'g', 'u', '2026-01-01 00:00:07', 'image', 1), (9508, 'h', 'u', '2026-01-01 00:00:08', '', NULL)");
$reader = ['SNAP_PERMS' => $scoped['SNAP_PERMS'] . ',site.view,site.edit,site.delete,site.create,report.view,report.delete,task.delete,tasktype.8'];
foreach (
    [
        '/sites' => [[901], [902], 900],
        '/multicast-sessions' => [[921, 923, 924, 926], [920, 922, 925, 927], 919],
        '/history-entries' => [[9501, 9503, 9505], [9502, 9504, 9506, 9507, 9508], 9500]
    ] as $path => $rows
) {
    list($shown, $hidden, $after) = $rows;
    $filter = $path . '?filter[id][gt]=' . $after . '&filter[id][lt]=9600&sort=id&limit=1';
    $seen = [];
    $totals = [];
    for ($next = $filter; null !== $next && count($seen) < 20;) {
        $page = $call('GET', $next, null, $reader)['json'];
        $seen = array_merge($seen, array_column((array)($page['data'] ?? []), 'id'));
        $totals[] = $page['page']['total'] ?? null;
        $cursor = $page['page']['nextCursor'] ?? null;
        $next = null === $cursor ? null : $filter . '&cursor=' . urlencode($cursor);
    }
    $got = array_values(array_intersect($seen, array_merge($shown, $hidden)));
    $t->check("$path of a site caller, page by page: " . json_encode($seen), $shown === $got);
    $t->check("$path counts what it shows: " . json_encode($totals), [count($seen)] === array_values(array_unique($totals)));
    $every = array_column((array)$call('GET', $path . '?filter[id][gt]=' . $after . '&limit=1000')['json']['data'], 'id');
    $t->check("$path of an administrator holds every row", [] === array_diff(array_merge($shown, $hidden), $every));
    foreach ($shown as $id) {
        $t->check("$path/$id is readable", 200 === $call('GET', "$path/$id", null, $reader)['status']);
    }
    foreach ($hidden as $id) {
        $tag = $call('GET', "$path/$id")['headers']['etag'] ?? '';
        $r = $call('GET', "$path/$id", null, $reader + ['HTTP_IF_NONE_MATCH' => $tag]);
        $t->check("$path/$id is 404, with its tag too: " . $r['status'], '' !== $tag && 404 === $r['status'] && !isset($r['headers']['etag']));
    }
}
$missing = $call('GET', '/sites/99999', null, $reader)['body'];
$t->check('a hidden site reads as a missing one', $missing === $call('GET', '/sites/902', null, $reader)['body']);
$t->check('a hidden site takes no change', 404 === $call('PATCH', '/sites/902', ['name' => 'x'], $reader)['status']);
$t->check('a hidden site is not deleted', 404 === $call('DELETE', '/sites/902', null, $reader)['status'] && 1 === (int)$one('SELECT COUNT(*) FROM `sites` WHERE `siteID` = 902'));
$t->check('a mixed session is not deleted', 404 === $call('DELETE', '/multicast-sessions/922', null, $reader)['status'] && 1 === (int)$one('SELECT COUNT(*) FROM `multicastSessions` WHERE `msID` = 922'));
$status = [];
foreach ([924, 926, 925, 927] as $id) {
    $status[$id] = $call('DELETE', "/multicast-sessions/$id", null, $reader)['status'];
}
$t->check(
    'a site caller deletes a session of the own site, and no other: ' . json_encode($status),
    [924 => 204, 926 => 204, 925 => 404, 927 => 404] === $status
);
$pdo->exec('DELETE FROM `multicastSessions` WHERE `msID` IN (924, 925, 926, 927)');
$pdo->exec('DELETE FROM `tasks` WHERE `taskID` IN (9036, 9037)');
$pdo->exec('DELETE FROM `siteHostMembers` WHERE `shmHostID` = 919');
$pdo->exec('DELETE FROM `hosts` WHERE `hostID` = 919');

// ---- the key of the entity tags.
$call('GET', '/hosts/1');
$key = static function () use ($one) {
    return $one("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
};
$made = $key();
$path = '/settings/' . (int)$one("SELECT `settingID` FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
$refused('a value for the tag key', $call('PATCH', $path, ['value' => 'x']), 422, 'validation.invalid');
$t->check('which stays', '' !== (string)$made && $made === $key());
$t->check('its description can change', 200 === $call('PATCH', $path, ['description' => 'x'])['status']);
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
$r = $call('POST', '/settings', ['name' => 'fog_api_etag_key', 'description' => 'd', 'category' => 'c', 'value' => 'x']);
$refused('a create of the tag key', $r, 422, 'validation.invalid');
// The one DELETE that a rule of the server refuses with a 400.
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES ('FOG_WEB_LOGO', 'd', 'x', 'c')");
$logo = '/settings/' . (int)$pdo->lastInsertId();
$refused('a delete of the logo setting', $call('DELETE', $logo), 400, 'request.invalid');
$refused('a DELETE with a list as its body', $call('DELETE', '/hosts/1', [1]), 400, 'request.body_not_object');
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_WEB_LOGO'");

// ---- lists.
foreach (['limit=0', 'limit=1001', 'limit=x', 'limit[]=5', 'length=5', 'start=0', 'expand=image', 'cursor[]=x'] as $query) {
    $t->check("$query is a 422", 422 === $call('GET', '/hosts?' . $query)['status']);
}
$t->check('the default limit is 100', 100 === $call('GET', '/hosts')['json']['page']['limit']);
$t->check('the largest limit is 1000', 1000 === $call('GET', '/hosts?limit=1000')['json']['page']['limit']);
$refused('a sort by a field that can be null', $call('GET', '/hosts?sort=lastPing'), 422, 'validation.unknown_field');
$refused('a filter on a secret', $call('GET', '/hosts?filter[adPass]=x'), 422, 'validation.unknown_field');
$refused('a sort by a masked value', $call('GET', '/settings?sort=value'), 422, 'validation.unknown_field');
$refused('a v1 field name', $call('GET', '/hosts?filter[ADDomain]=x'), 422, 'validation.unknown_field');
$pdo->exec("INSERT INTO `hosts` (`hostName`, `hostPending`, `hostCreateDate`) VALUES ('v2_a%b', '1', '2026-11-01 10:00:00'), ('v2xa1b', '0', '2026-11-02 10:00:00')");
$names = static function ($query) use ($call) {
    return array_column((array)($call('GET', '/hosts?sort=name&fields=name&' . $query)['json']['data'] ?? []), 'name');
};
$t->check('an equal test takes % as text', ['v2_a%b'] === $names('filter[name]=v2_a%25b'));
$t->check('an equal test with * finds nothing', [] === $names('filter[name]=v2*'));
$t->check('like takes * only', ['v2_a%b'] === $names('filter[name][like]=v2_*'));
$t->check('a boolean filter', ['v2_a%b'] === $names('filter[name][like]=v2*&filter[pending]=true'));
$t->check('a date filter with a zone', ['v2xa1b'] === $names('filter[name][like]=v2*&filter[createdTime][gte]=2026-11-02T05:00:00-05:00'));
foreach (['filter[name]=a&filter[name][ne]=b', 'filter[name][ne]=b&filter[name]=a', 'filter[id][gt]=1&filter[id][gt]=2', 'limit=5&limit=6', 'filter[createdTime]=2026-11-02', 'filter[pending]=1', 'filter[id]=1x', 'filter[id][like]=1', 'filter[name][in]=x', 'filter=x'] as $query) {
    $t->check("$query is a 422", 422 === $call('GET', '/hosts?' . $query)['status']);
}
$secret = $call('GET', '/settings?filter[name]=FOG_API_TOKEN')['json']['data'][0] ?? [];
$t->check('a secret setting shows no value', array_key_exists('value', $secret) && null === $secret['value']);
$t->check(
    'a filter on the value of a secret setting finds nothing',
    [] === $call('GET', '/settings?filter[value][like]=' . rawurlencode('sha256:*'))['json']['data']
);

// ---- bodies.
$refused('a body that is no object', $call('POST', '/hosts', '[1]'), 400, 'request.body_not_object');
$refused('no body', $call('POST', '/hosts'), 400, 'request.body_not_object');
$r = $call('PATCH', '/hosts/1', ['ADDomain' => 'x', 'pending' => 'yes', 'id' => 9, 'name' => null, 'building' => '1']);
$refused('many bad fields', $r, 422, 'validation.failed');
$t->check('each one is named', ['ADDomain', 'pending', 'id', 'name', 'building'] === array_column((array)$r['json']['errors'], 'field'));
$r = $call('PATCH', '/hosts/1', ['name' => 'a name that is too long']);
$t->check('a rule of the model names the v2 field', 422 === $r['status'] && 'name' === ($r['json']['errors'][0]['field'] ?? 'name'));
$r = $call('POST', '/storage-nodes', ['name' => 'n']);
$t->check('a create names each required field, a reference included: ' . json_encode($r['json']['errors'] ?? null), 422 === $r['status'] && ['ip', 'storageGroupId'] === array_values(array_intersect(['ip', 'storageGroupId'], array_column((array)$r['json']['errors'], 'field'))));
$pdo->exec("UPDATE `hosts` SET `hostKernel` = 'k', `hostInit` = 'i' WHERE `hostID` = 1");
$r = $call('PATCH', '/hosts/1', ['init' => null]);
$t->check('null clears a nullable field and leaves the rest', 200 === $r['status'] && null === $r['json']['init'] && 'k' === $r['json']['kernel']);
$t->check('null in a secret is refused', 422 === $call('PATCH', '/users/2', ['password' => null])['status']);
$r = $call('POST', '/snapin-tasks', ['jobId' => 1, 'snapinId' => 2, 'stateId' => 1, 'complete' => '2026-05-20T16:00:00Z']);
$t->check('an instant from before the move to UTC reads back as sent', '2026-05-20T16:00:00Z' === ($r['json']['complete'] ?? $r['body']));
$pdo->exec("UPDATE `taskLog` SET `ip` = '198.51.100.7' WHERE `id` = 1");
$t->check('a task log shows the stored address', '198.51.100.7' === $call('GET', '/task-logs/1')['json']['ip']);

foreach (
    [
        ['POST', '/software-associations', ['hostId' => 99999, 'softwareId' => 1], 'hostId'],
        ['PATCH', '/hosts/1', ['imageId' => 99999], 'imageId'],
        ['PATCH', '/hosts/1', ['snapinIds' => [1, 99999]], 'snapinIds'],
        ['POST', '/software-associations', ['hostId' => 0, 'softwareId' => 1], 'hostId'],
        ['PATCH', '/snapin-associations/1', ['hostId' => 0], 'hostId'],
        ['PATCH', '/hosts/1', ['groupIds' => [99999]], 'groupIds'],
        ['PATCH', '/hosts/1', ['moduleIds' => [99999]], 'moduleIds'],
        ['PATCH', '/roles/2', ['userIds' => [99999]], 'userIds'],
        ['PATCH', '/hosts/1', ['imageId' => 0], 'imageId'],
        ['PATCH', '/bundle-items/1', ['itemId' => 99999], 'itemId'],
        ['PATCH', '/scheduled-tasks/1', ['hostId' => 99999], 'hostId'],
        ['POST', '/hosts/1/tasks', ['taskTypeId' => 99999], 'taskTypeId'],
        ['POST', '/groups/1/tasks', ['taskTypeId' => 1, 'imageId' => 99999], 'imageId'],
        ['POST', '/groups/1/tasks', ['taskTypeId' => 1, 'conflicts' => 'x'], 'conflicts']
    ] as $case
) {
    $r = $call($case[0], $case[1], $case[2]);
    $refused($case[0] . ' ' . $case[1] . ' with a value that names nothing', $r, 422, 'validation.invalid');
    $t->check('names ' . $case[3], $case[3] === ($r['json']['errors'][0]['field'] ?? ''));
}
$granter = ['SNAP_PERMS' => $scoped['SNAP_PERMS'] . ',software.create'];
$absent = $call('POST', '/software-associations', ['hostId' => 99999, 'softwareId' => 1], $granter);
foreach ([['/images/2', 'osId', null], ['/storage-nodes/1', 'path', ''], ['/hosts/1', 'name', '']] as $case) {
    $r = $call('PATCH', $case[0], [$case[1] => $case[2]]);
    $t->check(
        $case[0] . ' keeps its ' . $case[1] . ': ' . $r['status'],
        422 === $r['status'] && 'validation.required' === $r['json']['errors'][0]['code'] && $case[1] === $r['json']['errors'][0]['field']
    );
}
$name = (string)$one('SELECT `settingKey` FROM `globalSettings` WHERE `settingID` = 1');
$r = $call('PATCH', '/settings/1', ['name' => 'OTHER']);
$refused('a new name for a setting', $r, 422, 'validation.invalid');
$t->check('leaves the setting', $name === (string)$one('SELECT `settingKey` FROM `globalSettings` WHERE `settingID` = 1'));
$hidden = $call('POST', '/software-associations', ['hostId' => 2, 'softwareId' => 1], $granter);
$t->check(
    'a host of another site reads like one that does not exist: ' . $hidden['status'],
    422 === $hidden['status'] && $hidden['status'] === $absent['status']
    && str_replace('99999', '2', (string)$absent['json']['errors'][0]['message']) === ($hidden['json']['errors'][0]['message'] ?? '')
);

// ---- two at once: a second connection writes between two statements.
$rival = static function ($sql, $match, $skip) {
    return ['SNAP_RACE_OWN_CONN' => '1', 'SNAP_RACE_SQL' => $sql, 'SNAP_RACE_MATCH' => $match, 'SNAP_RACE_SKIP' => (string)$skip];
};
// This host has an id of this run only.
$pdo->exec('ALTER TABLE `hosts` AUTO_INCREMENT = ' . (100000 + getmypid()));
$raced = (int)($call('POST', '/hosts', ['name' => 'v2-race', 'macs' => ['00:00:5e:00:53:21']])['json']['id'] ?? 0);
$t->check("the raced host has an id of this run: $raced", $raced >= 100000);
$old = "UPDATE `hosts` SET `hostKernel` = 'OLDK', `hostInit` = 'OLDI', `hostDesc` = 'OLDD' WHERE `hostID` = $raced";
$mixed = $stale = $failed = [];
$pdo->exec($old);
// With no etag: a tag in the body is an If-Match, and this PUT has none.
$put = ['kernel' => 'NEWK'] + array_diff_key((array)$call('GET', "/hosts/$raced")['json'], ['etag' => 1]);
for ($skip = 0; $skip < 6; $skip++) {
    $pdo->exec($old);
    $r = $call('PUT', "/hosts/$raced", $put, $rival("UPDATE `hosts` SET `hostInit` = `hostKernel`, `hostDesc` = 'RIVAL' WHERE `hostID` = $raced", '/FROM\s+`hosts`/i', $skip));
    $row = $pdo->query("SELECT `hostKernel`, `hostInit`, `hostDesc` FROM `hosts` WHERE `hostID` = $raced")->fetch(\PDO::FETCH_NUM);
    // A refused request proves nothing about a mixed write. Report it as itself.
    if (200 !== $r['status']) {
        $failed[] = "$skip: PUT " . $r['status'] . ' ' . $r['code'];
    } elseif (['NEWK', 'OLDI', 'OLDD'] !== $row && ['NEWK', 'NEWK', 'RIVAL'] !== $row) {
        // The PUT whole, or a rival that came after it. Never some of each.
        $mixed[] = "$skip: " . implode(',', $row);
    }
    $pdo->exec($old);
    $r = $call('GET', "/hosts/$raced", null, $rival("UPDATE `hosts` SET `hostDesc` = 'RIVAL' WHERE `hostID` = $raced", '/FROM\s+`hosts`/i', $skip));
    $w = $call('PATCH', "/hosts/$raced", ['kernel' => 'X'], ['HTTP_IF_MATCH' => $r['headers']['etag'] ?? '']);
    if (200 !== $r['status'] || !in_array($w['status'], [200, 412], true)) {
        $failed[] = "$skip: GET " . $r['status'] . ' ' . $r['code'] . ', PATCH ' . $w['status'] . ' ' . $w['code'];
    } elseif ('OLDD' === ($r['json']['description'] ?? '') && 412 !== $w['status'] && 'RIVAL' === $one("SELECT `hostDesc` FROM `hosts` WHERE `hostID` = $raced")) {
        $stale[] = $skip;
    }
}
$t->check('each raced request is answered: ' . implode('; ', $failed), !$failed);
$t->check('a PUT is whole when another writer comes between: ' . implode('; ', $mixed), !$mixed);
$t->check('an old body never carries a new tag: ' . implode(',', $stale), !$stale);

// ---- the MAC list: the first is the primary, and the list is the whole set.
$r = $call('POST', '/hosts', ['name' => 'v2-macs', 'macs' => ['00:00:5E:00:53:01', '00:00:5e:00:53:02'], 'snapinIds' => [1]]);
$t->check('a create stores the MACs in lowercase', 201 === $r['status'] && ['00:00:5e:00:53:01', '00:00:5e:00:53:02'] === $r['json']['macs'] && [1] === $r['json']['snapinIds']);
$host = '/hosts/' . (int)($r['json']['id'] ?? 0);
$r = $call('PATCH', $host, ['macs' => ['00:00:5E:00:53:02', '00:00:5e:00:53:01']]);
$t->check('an order change makes the other one primary: ' . $r['body'], ['00:00:5e:00:53:02', '00:00:5e:00:53:01'] === ($r['json']['macs'] ?? null));
$r = $call('PATCH', $host, ['macs' => ['00:00:5e:00:53:03']]);
$t->check('a MAC the list leaves out is gone, the old primary included', ['00:00:5e:00:53:03'] === ($r['json']['macs'] ?? null));
$t->check('the answer of the write is what a read gives', $r['json'] === $call('GET', $host)['json']);
$t->check('and so is the tag', ($r['headers']['etag'] ?? 'a') === ($call('GET', $host)['headers']['etag'] ?? 'b'));
$refused('a host keeps one MAC', $call('PATCH', $host, ['macs' => []]), 422, 'validation.invalid');
$mine = $r['headers']['etag'] ?? '';
$call('PATCH', $host, ['snapinIds' => []]);
$refused('and the old tag in the body answers the same', $call('PATCH', $host, ['description' => 'x', 'etag' => $mine]), 412, 'request.precondition_failed');
$refused('in a PUT too', $call('PUT', $host, ['etag' => $mine] + $call('GET', $host)['json']), 412, 'request.precondition_failed');
$now = $call('GET', $host)['json']['etag'];
$listed = $call('GET', '/hosts?filter[id]=' . basename($host))['json']['data'][0]['etag'] ?? '';
$t->check('a list row has the same tag', '' !== $now && $now === $listed);
$some = $call('GET', '/hosts?fields=name,etag&filter[id]=' . basename($host))['json']['data'][0] ?? [];
$t->check('fields can name it', ['id', 'name', 'etag'] === array_keys($some) && $now === $some['etag']);
$refused('no weak tag matches', $call('PATCH', $host, ['description' => 'x'], ['HTTP_IF_MATCH' => 'W/' . $now]), 412, 'request.precondition_failed');
$t->check('nor for a delete', 412 === $call('DELETE', $host, null, ['HTTP_IF_MATCH' => 'W/' . $now])['status']);
$r = $call('PATCH', $host, ['description' => 'by the body', 'etag' => $now]);
$t->check('the current tag in the body writes: ' . $r['body'], 200 === $r['status'] && 'by the body' === $r['json']['description'] && $now !== $r['json']['etag']);
$refused('a tag that is not text is refused', $call('PATCH', $host, ['etag' => 5]), 422, 'validation.invalid');
$refused('a create takes no tag', $call('POST', '/hosts', ['name' => 'v2-tagged', 'macs' => ['00:00:5e:00:53:7f'], 'etag' => $now]), 422, 'validation.invalid');
$weak = 'W/' . $call('GET', $host)['json']['etag'];
$t->check('If-None-Match still takes a weak tag', 304 === $call('GET', $host, null, ['HTTP_IF_NONE_MATCH' => $weak])['status']);
$v1 = static function ($tag) use ($db, $host) {
    return wsafeRequest(__FILE__, $db, 'PUT', '/fog/api/v1/host/' . basename($host), '{"description":"v1"}', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'HTTP_IF_MATCH' => $tag], false);
};
$tagOfV1 = wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/host/' . basename($host), '', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
$t->check('v1 has no etag field', !isset(json_decode($tagOfV1['body'], true)['etag']));
$t->check('and v1 still matches a weak tag', 200 === $v1('W/' . $tagOfV1['headers']['etag'])['status']);
$refused('a changed list changes the tag', $call('PATCH', $host, ['description' => 'x'], ['HTTP_IF_MATCH' => $mine]), 412, 'request.precondition_failed');
$taken = (string)$one('SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = 1 LIMIT 1');
$r = $call('PATCH', $host, ['macs' => ['00:00:5e:00:53:03', $taken]]);
$t->check('a MAC of another host is a 409 on macs', 409 === $r['status'] && 'macs' === ($r['json']['errors'][0]['field'] ?? ''));

// ---- the member lists: the permissions and the guards of the v1 join rows.
$members = static function ($sql) use ($pdo) {
    return array_map('intval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
$ofRole = 'SELECT `ruaUserID` FROM `roleUserAssoc` WHERE `ruaRoleID` = 2 ORDER BY `ruaUserID`';
$pdo->exec('DELETE FROM `roleUserAssoc` WHERE `ruaRoleID` = 2');
// A caller with no `*` sees the users of its site.
$pdo->exec('INSERT IGNORE INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 3), (901, 4)');
$perms = static function ($list) {
    return ['SNAP_PERMS' => $list];
};
$roles = 'role.view,role.edit,user.view';
$refused('role.edit adds no user', $call('PATCH', '/roles/2', ['userIds' => [3], 'description' => 'half'], $perms($roles)), 403, 'auth.forbidden');
$t->check('and writes nothing', [] === $members($ofRole) && 'half' !== $one('SELECT `rDesc` FROM `roles` WHERE `rID` = 2'));
$refused('nor a role that grants more than the caller holds', $call('PATCH', '/roles/2', ['userIds' => [3]], $perms($roles . ',role.create')), 403, 'auth.forbidden');
$ofRoleHeld = ',' . $one("SELECT GROUP_CONCAT(`rpName`) FROM `rolePermissions` WHERE `rpRoleID` = 2");
$r = $call('PATCH', '/roles/2', ['userIds' => [3, 4, 3]], $perms($roles . ',role.create' . $ofRoleHeld));
$t->check('role.create adds: ' . $r['body'], 200 === $r['status'] && [3, 4] === $r['json']['userIds'] && [3, 4] === $members($ofRole));
$refused('role.create removes no user', $call('PATCH', '/roles/2', ['userIds' => [3]], $perms($roles . ',role.create')), 403, 'auth.forbidden');
$t->check('and keeps both', [3, 4] === $members($ofRole));
$kept = (int)$one('SELECT `ruaID` FROM `roleUserAssoc` WHERE `ruaRoleID` = 2 AND `ruaUserID` = 3');
$refused('role.delete takes away no role that grants more than the caller holds (#3767)', $call('PATCH', '/roles/2', ['userIds' => [3]], $perms($roles . ',role.delete')), 403, 'auth.forbidden');
$t->check('and keeps both users', [3, 4] === $members($ofRole));
$r = $call('PATCH', '/roles/2', ['userIds' => [3]], $perms($roles . ',role.delete' . $ofRoleHeld));
$t->check('role.delete removes', 200 === $r['status'] && [3] === $r['json']['userIds'] && [3] === $members($ofRole));
$t->check('and leaves the row that stays', $kept === (int)$one('SELECT `ruaID` FROM `roleUserAssoc` WHERE `ruaRoleID` = 2'));
$t->check('v1 still refuses users on a role', 422 === wsafeRequest(__FILE__, $db, 'PUT', '/fog/api/v1/role/2', '{"users":[4]}', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false)['status']);
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 6)');
$r = $call('PATCH', '/roles/2', ['userIds' => []], $perms($roles . ',role.delete' . $ofRoleHeld));
$t->check('a user of another site is not shown, and stays: ' . $r['status'], 200 === $r['status'] && [] === $r['json']['userIds'] && [6] === $members($ofRole));
$refused('a permission is not a list of a role', $call('PATCH', '/roles/2', ['permissions' => ['*']]), 422, 'validation.unknown_field');

// The last administrator. One can replace another, and none is refused whole.
$admin = 'SELECT `ruaUserID` FROM `roleUserAssoc` WHERE `ruaRoleID` = 1 ORDER BY `ruaUserID`';
$start = $members($admin);
$r = $call('PATCH', '/roles/1', ['userIds' => [], 'description' => 'none left']);
$t->check('the last administrator stays: ' . $r['status'] . ' ' . $r['body'], 422 === $r['status'] && $start === $members($admin));
$t->check('and the rest of the write is undone', 'none left' !== $one('SELECT `rDesc` FROM `roles` WHERE `rID` = 1'));
$t->check('the refusal is in the audit log', 0 < (int)$one("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'guard.lastadmin'"));
// The fixture disables user 4 and not user 5.
$refused('a disabled account is no administrator', $call('PATCH', '/roles/1', ['userIds' => [4]]), 422, 'request.refused');
$t->check('and the first one is still there', $start === $members($admin));
// The fixture gives user 5 the type 3, which no password sign-in accepts (#3791).
$refused('an account whose type cannot sign in is no administrator', $call('PATCH', '/roles/1', ['userIds' => [5]]), 422, 'request.refused');
$pdo->exec('UPDATE `users` SET `uType` = 0 WHERE `uId` = 5');
$r = $call('PATCH', '/roles/1', ['userIds' => [5]]);
$t->check('one administrator replaces another: ' . $r['status'], 200 === $r['status'] && [5] === $members($admin));
$r = $call('PATCH', '/roles/1', ['userIds' => $start]);
$t->check('and back', 200 === $r['status'] && $start === $members($admin));

// A user group has two lists. A create writes them, and a site hides members.
$r = $call('POST', '/user-groups', ['name' => 'v2 team', 'userIds' => [3], 'roleIds' => [2]]);
$t->check('a create writes both lists: ' . $r['body'], 201 === $r['status'] && [3] === $r['json']['userIds'] && [2] === $r['json']['roleIds']);
$team = '/user-groups/' . (int)($r['json']['id'] ?? 0);
$t->check('a read gives the same', $r['json'] === $call('GET', $team)['json']);
$mine = $call('GET', $team)['headers']['etag'] ?? '';
$call('PATCH', $team, ['roleIds' => [3]]);
$refused('a changed member list changes the tag', $call('PATCH', $team, ['description' => 'x'], ['HTTP_IF_MATCH' => $mine]), 412, 'request.precondition_failed');
// If-Match names the parent, for each row that goes with the write too.
foreach ([['PATCH', $team, 'roleIds'], ['PATCH', $team, 'userIds']] as list($method, $path, $list)) {
    $now = $call('GET', $path)['headers']['etag'] ?? '';
    $refused("a stale tag keeps $list", $call($method, $path, [$list => []], ['HTTP_IF_MATCH' => $mine]), 412, 'request.precondition_failed');
    $r = $call($method, $path, [$list => []], ['HTTP_IF_MATCH' => $now]);
    $t->check("a current tag removes $list: " . $r['status'], 200 === $r['status'] && [] === $r['json'][$list]);
}
$call('PATCH', '/roles/2', ['userIds' => [3, 4]]);
$r = $call('GET', '/roles/2');
$r = $call('PUT', '/roles/2', ['userIds' => [3]] + $r['json'], ['HTTP_IF_MATCH' => $r['headers']['etag'] ?? '']);
$t->check('a PUT with a current tag removes a member: ' . $r['body'], 200 === $r['status'] && [3] === $r['json']['userIds']);

// What a group grants.
// The modules are a fixed list in the code of FOG (#4044).
$module = (int)$one('SELECT MIN(`id`) FROM `modules`');
$was = $call('GET', "/modules/$module")['json'];
$count = $one('SELECT COUNT(*) FROM `modules`');
$t->check('no module is made', 405 === $call('POST', '/modules', ['name' => 'X', 'shortName' => 'x'])['status']);
$t->check('or deleted', 405 === $call('DELETE', "/modules/$module")['status'] && $count === $one('SELECT COUNT(*) FROM `modules`'));
foreach (['name', 'shortName', 'description'] as $field) {
    $r = $call('PATCH', "/modules/$module", [$field => 'renamed']);
    $t->check("$field of a module is read-only: " . $r['body'], 422 === $r['status'] && [$field] === array_column($r['json']['errors'], 'field'));
}
$r = $call('PUT', "/modules/$module", ['isDefault' => !$was['isDefault']]);
$t->check('its default changes: ' . $r['body'], 200 === $r['status'] && $was['isDefault'] !== $r['json']['isDefault'] && $was['name'] === $r['json']['name']);
$t->check('and back', 200 === $call('PATCH', "/modules/$module", ['isDefault' => $was['isDefault']])['status']);
$grants = ['snapinIds' => [1, 2], 'printerIds' => [1], 'moduleIds' => [1]];
$r = $call('PATCH', '/groups/1', $grants);
$t->check('a group carries its grants: ' . $r['body'], 200 === $r['status'] && $grants === array_intersect_key($r['json'], $grants));
$r = $call('PATCH', '/groups/1', ['snapinIds' => [2]], ['HTTP_IF_MATCH' => $r['headers']['etag'] ?? '']);
$t->check('and loses one', 200 === $r['status'] && [2] === $r['json']['snapinIds'] && [1] === $r['json']['printerIds']);
$r = $call('POST', '/groups', ['name' => 'v2 grants', 'snapinIds' => [1]]);
$t->check('a create writes them: ' . $r['body'], 201 === $r['status'] && [1] === $r['json']['snapinIds']);

// One primary and one default for each parent.
foreach (
    [
        ['/image-associations', 'imageGroupAssoc', 'igaID', 'igaPrimary', '(`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (2, 1, 1), (2, 2, 0)', '`igaImageID` = 2', 'primary'],
        ['/snapin-group-associations', 'snapinGroupAssoc', 'sgaID', 'sgaPrimary', '(`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (2, 1, 1), (2, 2, 0)', '`sgaSnapinID` = 2', 'primary'],
        ['/printer-associations', 'printerAssoc', 'paID', 'paIsDefault', '(`paHostID`, `paPrinterID`, `paIsDefault`) VALUES (2, 1, 1), (2, 2, 0)', '`paHostID` = 2', 'isDefault'],
    ] as list($path, $table, $column, $flag, $rows, $of, $field)
) {
    $pdo->exec("DELETE FROM `$table` WHERE $of");
    $pdo->exec("INSERT INTO `$table` $rows");
    $last = (int)$one("SELECT MAX(`$column`) FROM `$table` WHERE $of");
    $r = $call('PATCH', "$path/$last", [$field => true]);
    $t->check("$path has one $field: " . $r['body'], 200 === $r['status'] && true === $r['json'][$field]
        && [$last] === array_map('intval', $pdo->query("SELECT `$column` FROM `$table` WHERE $of AND `$flag` = 1")->fetchAll(\PDO::FETCH_COLUMN)));
}
$mac = $call('GET', '/mac-address-associations?filter[primary]=true&limit=1')['json']['data'][0];
$refused('the list of the host says which MAC is the primary', $call('PATCH', '/mac-address-associations/' . $mac['id'], ['primary' => false]), 422, 'validation.invalid');
$refused('a missing object is a 404 for any tag', $call('GET', '/webhooks/999999', null, ['HTTP_IF_NONE_MATCH' => '*']), 404, 'webhook.not_found');

// ---- the classes v1 serves by fixed routes.
v2fSeed($pdo);
// Webhook 1 is the caller's. The others belong to someone else. Delivery 1 is
// of webhook 1, delivery 2 is not.
$pdo->exec('UPDATE `webhookEndpoints` SET `wepOwnerID` = IF(`wepID` = 1, 1, 3), `wepPaused` = 0, `wepDeadCount` = 0');
$pdo->exec('UPDATE `webhookDeliveries` SET `wdlEndpointID` = IF(`wdlID` = 1, 1, 2)');
$pdo->exec('UPDATE `webhookEvents` SET `wevTaskID` = -5 WHERE `wevID` = (SELECT `wdlEventID` FROM `webhookDeliveries` WHERE `wdlID` = 1)');
$pdo->exec('DELETE FROM `webhookAttempts`');
$pdo->exec("INSERT INTO `webhookAttempts` (`watID`, `watDeliveryID`, `watTime`, `watStatus`, `watResponse`, `watError`) VALUES"
    . " (1, 1, '2026-10-01 12:00:00', 500, 'inside text', 'inside error'), (2, 2, '2026-10-01 12:00:00', 500, 'x', 'y')");
$own = $perms('webhook.view');
$mayEdit = $perms('webhook.view,webhook.edit,webhook.delete');
$event = (int)$one('SELECT `wdlEventID` FROM `webhookDeliveries` WHERE `wdlID` = 1');
$other = (int)$one('SELECT `wdlEventID` FROM `webhookDeliveries` WHERE `wdlID` = 2');
foreach (['/webhooks' => [1, 2], '/webhook-deliveries' => [1, 2], '/webhook-attempts' => [1, 2], '/webhook-events' => [$event, $other]] as $path => list($mine, $theirs)) {
    $r = $call('GET', $path, null, $own);
    $t->check("$path of an owner: " . $r['body'], [$mine] === array_column((array)($r['json']['data'] ?? []), 'id') && 1 === ($r['json']['page']['total'] ?? null));
    $t->check("$path/$mine is readable", 200 === $call('GET', "$path/$mine", null, $own)['status']);
    $r = $call('GET', "$path/$theirs", null, $own);
    $t->check("$path/$theirs of another owner is a missing one", 404 === $r['status'] && $r['json']['code'] === $call('GET', "$path/999999", null, $own)['json']['code']);
    $t->check("$path of an administrator holds both", 1 < ($call('GET', $path)['json']['page']['total'] ?? 0));
    $refused("$path without webhook.view", $call('GET', $path, null, $perms('host.view')), 403, 'auth.forbidden');
}
$t->check('a test event names no task', null === $call('GET', '/webhook-events/' . $event)['json']['taskId']);
$refused('no change of another owner\'s webhook', $call('PATCH', '/webhooks/2', ['name' => 'x'], $mayEdit), 404, 'webhook.not_found');
$refused('no delete of it', $call('DELETE', '/webhooks/2', null, $mayEdit), 404, 'webhook.not_found');
$refused('no test of it', $call('POST', '/webhooks/2/actions/test', null, $mayEdit), 404, 'webhook.not_found');
$refused('no redelivery of it', $call('POST', '/webhook-deliveries/2/actions/redeliver', null, $mayEdit), 404, 'webhook_delivery.not_found');
$refused('webhook.view changes nothing', $call('PATCH', '/webhooks/1', ['name' => 'x'], $own), 403, 'auth.forbidden');
$refused('and tests nothing', $call('POST', '/webhooks/1/actions/test', null, $own), 403, 'auth.forbidden');
// tests/api-v2-secrets.test.php makes one.
$refused('webhook.view makes no webhook', $call('POST', '/webhooks', ['url' => 'https://example.com/'], $own), 403, 'auth.forbidden');
$refused('nor does a caller without it', $call('POST', '/webhooks', ['url' => 'https://example.com/'], $perms('host.view')), 403, 'auth.forbidden');
// The text a webhook answered.
$r = $call('GET', '/webhook-attempts/1', null, $own)['json'];
$t->check('the answer of a webhook needs webhook.edit: ' . json_encode($r), null === $r['response'] && null === $r['error'] && 500 === $r['status']);
$r = $call('GET', '/webhook-attempts/1', null, $mayEdit)['json'];
$t->check('and is there with it', 'inside text' === $r['response'] && 'inside error' === $r['error']);
foreach (
    [
        '/webhook-attempts?filter[error][like]=in*', '/webhook-attempts?filter[response][like]=in*', '/webhook-attempts?sort=error',
        '/webhook-events?filter[taskId][lt]=0', '/webhook-events?sort=taskId',
        '/webhooks?filter[secretHash]=x', '/webhooks?filter[events][like]=*', '/webhook-events?filter[payload][like]=*',
        '/image-verifications?filter[state]=verified', '/image-verifications?sort=state', '/image-generations?filter[pendingPath][like]=*'
    ] as $path
) {
    $refused($path, $call('GET', $path, null, $path[1] === 'w' ? $own : []), 422, 'validation.unknown_field');
}
// The writes of a webhook.
$r = $call('GET', '/webhooks/1', null, $mayEdit);
$t->check('a webhook shows no secret: ' . $r['body'], !array_filter(array_keys($r['json']), static function ($name) {
    return false !== stripos($name, 'secret') && 'prevSecretExpires' !== $name;
}));
$tag = $r['headers']['etag'] ?? '';
$r = $call('PATCH', '/webhooks/1', ['name' => 'v2 hook', 'events' => ['task.completed'], 'enabled' => false], $mayEdit + ['HTTP_IF_MATCH' => $tag]);
$t->check('a change is stored: ' . $r['body'], 200 === $r['status'] && 'v2 hook' === $r['json']['name'] && ['task.completed'] === $r['json']['events'] && false === $r['json']['enabled']);
$refused('the old tag does not match', $call('PATCH', '/webhooks/1', ['name' => 'late'], $mayEdit + ['HTTP_IF_MATCH' => $tag]), 412, 'request.precondition_failed');
$refused('nor for a delete', $call('DELETE', '/webhooks/1', null, $mayEdit + ['HTTP_IF_MATCH' => $tag]), 412, 'request.precondition_failed');
foreach (['paused' => true, 'events' => ['no.such'], 'url' => 'http://127.0.0.1/', 'ownerId' => 3] as $field => $value) {
    $r = $call('PATCH', '/webhooks/1', [$field => $value], $mayEdit);
    $t->check("$field is refused by name: " . $r['body'], 422 === $r['status'] && [$field] === array_column((array)$r['json']['errors'], 'field'));
}
// The version of the body it gets (ADR 0051). The fixture filled the column.
$pdo->exec('UPDATE `webhookEndpoints` SET `wepApiVersion` = DEFAULT WHERE `wepID` = 1');
$r = $call('GET', '/webhooks/1', null, $mayEdit);
$t->check('a webhook with the default is v1: ' . $r['body'], 'v1' === ($r['json']['apiVersion'] ?? null));
$whole = array_diff_key($r['json'], ['etag' => 1]);
$r = $call('PATCH', '/webhooks/1', ['apiVersion' => 'v2'], $mayEdit);
$t->check('a PATCH sets v2: ' . $r['body'], 200 === $r['status'] && 'v2' === ($r['json']['apiVersion'] ?? null) && 'v2' === $one('SELECT `wepApiVersion` FROM `webhookEndpoints` WHERE `wepID` = 1'));
$t->check('a PATCH of another field keeps it', 'v2' === ($call('PATCH', '/webhooks/1', ['name' => 'v2 hook 2'], $mayEdit)['json']['apiVersion'] ?? null));
$t->check('and a list shows it', ['v2'] === array_column((array)($call('GET', '/webhooks?filter[apiVersion]=v2', null, $mayEdit)['json']['data'] ?? []), 'apiVersion'));
foreach (['PATCH' => [], 'PUT' => $whole] as $method => $rest) {
    foreach (['v3', '', null, 2] as $value) {
        $r = $call($method, '/webhooks/1', ['apiVersion' => $value] + $rest, $mayEdit);
        $t->check(
            "$method apiVersion " . json_encode($value) . ' is a 422 on the field: ' . $r['body'],
            422 === $r['status'] && [['apiVersion', 'validation.invalid']] === array_map(static function ($e) {
                return [$e['field'], $e['code']];
            }, (array)($r['json']['errors'] ?? []))
        );
    }
}
$r = $call('PUT', '/webhooks/1', array_diff_key($whole, ['apiVersion' => 1]), $mayEdit);
$t->check('a PUT without it is a 422, as for any other field: ' . $r['body'], 422 === $r['status'] && [['apiVersion', 'validation.required']] === array_map(static function ($e) {
    return [$e['field'], $e['code']];
}, (array)($r['json']['errors'] ?? [])));
$r = $call('PUT', '/webhooks/1', $whole, $mayEdit);
$t->check('a PUT sets v1: ' . $r['body'], 200 === $r['status'] && 'v1' === ($r['json']['apiVersion'] ?? null));
$pdo->exec('UPDATE `webhookEndpoints` SET `wepPaused` = 1, `wepDeadCount` = 5 WHERE `wepID` = 1');
$r = $call('PATCH', '/webhooks/1', ['paused' => false], $mayEdit);
$t->check('a paused webhook starts again', 200 === $r['status'] && false === $r['json']['paused'] && 0 === $r['json']['deadCount']);
$pdo->exec("UPDATE `webhookEndpoints` SET `wepPrevSecretEnc` = 'x', `wepPrevSecretExpires` = '2026-01-01 00:00:00' WHERE `wepID` = 1");
$t->check('an overlap that ended is not shown', null === $call('GET', '/webhooks/1')['json']['prevSecretExpires']);
$key = $mayEdit + ['HTTP_IDEMPOTENCY_KEY' => 'v2-hook-test'];
$first = $call('POST', '/webhooks/1/actions/test', null, $key);
$again = $call('POST', '/webhooks/1/actions/test', null, $key);
$t->check('one key sends one test: ' . $first['body'], 202 === $first['status'] && $first['body'] === $again['body']);
$t->check('a delete removes it', 204 === $call('DELETE', '/webhooks/1', null, $mayEdit)['status'] && 404 === $call('GET', '/webhooks/1')['status']);

// The generations of an image.
$r = $call('GET', '/image-generations/1');
$t->check('a generation shows no internal column: ' . $r['body'], 200 === $r['status'] && false === strpos($r['body'], 'v2-hidden'));
$r = $call('PATCH', '/image-generations/1', ['protected' => true, 'label' => 'keep']);
$t->check('a generation is protected: ' . $r['body'], 200 === $r['status'] && true === $r['json']['protected'] && 'keep' === $r['json']['label']);
$refused('a protected one is not deleted', $call('DELETE', '/image-generations/1'), 409, 'request.conflict');
$r = $call('PATCH', '/image-generations/1', ['label' => "a\tb"]);
$t->check('a bad label is refused by name', 422 === $r['status'] && 'label' === ($r['json']['errors'][0]['field'] ?? ''));
$refused('image.view protects nothing', $call('PATCH', '/image-generations/2', ['protected' => true], $perms('image.view')), 403, 'auth.forbidden');
$t->check('a delete says so', 'deleting' === $call('DELETE', '/image-generations/4')['json']['state']);
$refused('image.edit deletes nothing', $call('DELETE', '/image-generations/2', null, $perms('image.view,image.edit')), 403, 'auth.forbidden');
$t->check('each change is in the audit log', 0 < (int)$one("SELECT COUNT(*) FROM `auditLog` WHERE `alSubjectType` = 'image' AND `alText` = 'generation 1'"));
$refused('a restore needs image.create', $call('POST', '/image-restores', ['sourceImageId' => 1, 'generation' => 2], $perms('image.view,image.edit')), 403, 'auth.forbidden');
foreach (['sourceImageId' => ['sourceImageId' => 99999, 'generation' => 2], 'generation' => ['sourceImageId' => 1, 'generation' => 99]] as $field => $body) {
    $r = $call('POST', '/image-restores', $body);
    $t->check("a restore of no such $field names it: " . $r['body'], 422 === $r['status'] && [$field] === array_column((array)$r['json']['errors'], 'field'));
}
$r = $call('POST', '/image-restores', new \stdClass());
$t->check('a restore needs both', 422 === $r['status'] && ['sourceImageId', 'generation'] === array_column((array)$r['json']['errors'], 'field'));

// A generation, a restore and a verification are as visible as their image.
$blind = ['SNAP_HIDE' => 'image:1'] + $perms('image.view,image.create,image.edit,image.delete');
foreach (['/image-generations', '/image-restores', '/image-verifications'] as $path) {
    $t->check("$path has rows of image 1", 200 === $call('GET', "$path/2")['status']);
    $r = $call('GET', $path, null, $blind);
    $t->check("$path hides those of a hidden image: " . $r['body'], 200 === $r['status'] && [] === $r['json']['data'] && 0 === $r['json']['page']['total']);
    $r = $call('GET', "$path/2", null, $blind);
    $t->check("$path/2 reads as a missing one", 404 === $r['status'] && $r['json']['code'] === $call('GET', "$path/999999", null, $blind)['json']['code']);
}
$refused('no change of a hidden generation', $call('PATCH', '/image-generations/2', ['label' => 'x'], $blind), 404, 'image_generation.not_found');
$refused('no delete of it', $call('DELETE', '/image-generations/2', null, $blind), 404, 'image_generation.not_found');
$refused('no verify of the image', $call('POST', '/images/1/actions/verify', null, $blind), 404, 'image.not_found');
$r = $call('POST', '/image-restores', ['sourceImageId' => 1, 'generation' => 2], $blind);
$absent = $call('POST', '/image-restores', ['sourceImageId' => 99999, 'generation' => 2], $blind);
$t->check(
    'a restore of a hidden image reads like one of a missing image: ' . $r['body'],
    422 === $r['status'] && str_replace('99999', '1', (string)$absent['json']['errors'][0]['message']) === $r['json']['errors'][0]['message']
);

// The same boundary on a list of a parent: a hidden member is not shown, and a
// write of the list keeps it.
$pdo->exec('DELETE FROM `snapinAssoc` WHERE `saHostID` = 1');
$pdo->exec('INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`) VALUES (1, 1), (1, 2)');
$blind = ['SNAP_HIDE' => 'snapin:1'] + $scoped;
$t->check('a hidden snapin is not in the list of its host', [2] === $call('GET', '/hosts/1', null, $blind)['json']['snapinIds']);
$refused('a list that names the hidden one', $call('PATCH', '/hosts/1', ['snapinIds' => [1, 2]], $blind), 422, 'validation.invalid');
$r = $call('PATCH', '/hosts/1', ['snapinIds' => []], $blind);
$t->check('and an edit keeps it: ' . $r['status'], 200 === $r['status'] && [] === $r['json']['snapinIds']
    && [1] === array_map('intval', $pdo->query('SELECT `saSnapinID` FROM `snapinAssoc` WHERE `saHostID` = 1')->fetchAll(\PDO::FETCH_COLUMN)));

// The computed state of a verification, and its tag.
$states = array_column((array)$call('GET', '/image-verifications')['json']['data'], null, 'id');
$t->check('a copy checked before the last capture is stale', 'stale' === $states[1]['state']);
$t->check('a failed file is an object: ' . json_encode($states[4]['failures']), ['count' => 1, 'items' => [['path' => 'd1p1.img', 'problem' => 'checksum']]] === $states[4]['failures']);
$pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'pending' WHERE `ivID` = 4");
$r = $call('GET', '/image-verifications/4')['json'];
$t->check(
    'the problems of the check before do not show under Pending: ' . json_encode($r['failures'] ?? null),
    'pending' === ($r['state'] ?? '') && ['count' => 0, 'items' => []] === $r['failures']
);
$pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'failed' WHERE `ivID` = 4");
$tag = $call('GET', '/image-verifications/2')['headers']['etag'] ?? '';
$pdo->exec('UPDATE `images` SET `imageGeneration` = 6 WHERE `imageID` = 1');
$r = $call('GET', '/image-verifications/2', null, ['HTTP_IF_NONE_MATCH' => $tag]);
$t->check('a new capture changes the state and the tag: ' . $r['status'], 200 === $r['status'] && 'stale' === ($r['json']['state'] ?? ''));

$refused('the install needs plugin.install', $call('POST', '/plugins/1/actions/install', null, $perms('plugin.view,plugin.edit')), 403, 'auth.forbidden');
$refused('the server information needs a token', $call('GET', '/server-information', null, $none), 401, 'auth.unauthenticated');
$t->check('and no permission', 200 === $call('GET', '/server-information', null, $perms('host.view'))['status']);

// ---- Idempotency-Key.
$key = ['HTTP_IDEMPOTENCY_KEY' => 'v2-key-1'];
$first = $call('POST', '/groups', ['name' => 'v2 idempotent'], $key);
$again = $call('POST', '/groups', ['name' => 'v2 idempotent'], $key);
$t->check(
    'the same key answers the first answer again',
    201 === $first['status'] && 201 === $again['status'] && $first['body'] === $again['body']
    && 'true' === ($again['headers']['idempotent-replayed'] ?? '')
    && ($first['headers']['location'] ?? 'a') === ($again['headers']['location'] ?? 'b')
    && 1 === (int)$one("SELECT COUNT(*) FROM `groups` WHERE `groupName` = 'v2 idempotent'")
);
$t->check(
    'the stored hash names version 2, and the access: no scope list, full access',
    hash('sha256', hash('sha256', "v2\nPOST\n/fog/api/v2/groups\n" . json_encode(['name' => 'v2 idempotent'])) . "\n" . '[null,false,["*"],null]')
        === $pdo->query("SELECT `ikRequestHash` FROM `apiIdempotencyKeys` WHERE `ikKey` = 'v2-key-1'")->fetchColumn()
);
$refused('the same key for another body', $call('POST', '/groups', ['name' => 'other'], $key), 422, 'idempotency.key_reused');
$refused('the same key on v2 and another path', $call('POST', '/printers', ['name' => 'v2 idempotent'], $key), 422, 'idempotency.key_reused');

// ---- tasks.
$pdo->exec('UPDATE `images` SET `imageEnabled` = 0');
$r = $call('POST', '/hosts/1/tasks', ['taskTypeId' => 1], ['HTTP_IDEMPOTENCY_KEY' => 'v2-task']);
$refused('a host with an image that cannot be used', $r, 422, 'validation.failed');
$refused('a group with one', $call('POST', '/groups/1/tasks', ['taskTypeId' => 1]), 422, 'validation.failed');
$refused('a task with no type', $call('POST', '/hosts/1/tasks', new \stdClass()), 422, 'validation.required');
$refused('a group field on a host', $call('POST', '/hosts/1/tasks', ['taskTypeId' => 1, 'imageId' => 1]), 422, 'validation.unknown_field');
$refused('a text where a boolean goes', $call('POST', '/hosts/1/tasks', ['taskTypeId' => 1, 'wol' => '0']), 422, 'validation.invalid');

// ---- the values v2 names for itself (ADR 0050). One row for each stored
// spelling: '' is what a default leaves, '0' and '1' what the web form stores.
$vars = static function ($class) {
    return \FOG\Base\FOGCore::getClass($class, '', true);
};
/** The ids a filter finds, of the ones in $of, or the status of a refusal. */
$ids = static function ($path, $query, array $of) use ($call) {
    $r = $call('GET', $path . '?limit=1000&fields=id&' . $query);

    return 200 === $r['status']
        ? array_values(array_intersect(array_column((array)$r['json']['data'], 'id'), $of))
        : $r['status'];
};
foreach (
    [
        'host' => ['/hosts', ['useAD' => 'useAd']],
        'plugin' => ['/plugins', ['state' => 'state', 'installed' => 'installed']],
        'image' => ['/images', ['protected' => 'protected']],
        'ipxe' => ['/ipxe-entries', ['success' => 'success', 'failure' => 'failure']],
        'module' => ['/modules', ['isDefault' => 'isDefault']],
        'pxemenuoptions' => ['/pxe-menu-options', ['default' => 'default']],
        'snapin' => ['/snapins', ['reboot' => 'reboot', 'protected' => 'protected']],
        'storagenode' => ['/storage-nodes', ['isMaster' => 'isMaster', 'isEnabled' => 'isEnabled']],
        'task' => ['/tasks', ['isForced' => 'isForced', 'shutdown' => 'shutdown', 'isDebug' => 'isDebug']],
        'scheduledtask' => ['/scheduled-tasks', ['isGroupTask' => 'isGroupTask', 'isActive' => 'isActive', 'shutdown' => 'shutdown']],
    ] as $class => list($path, $flags)
) {
    $table = $vars($class)['databaseTable'];
    $columns = $vars($class)['databaseFields'];
    foreach ($flags as $key => $flag) {
        $rows = $members("SELECT `$columns[id]` FROM `$table` ORDER BY `$columns[id]` LIMIT 3");
        list($empty, $zero, $set) = $rows;
        // An integer column has no empty text.
        $blank = in_array("$class.$key", ['image.protected', 'module.isDefault', 'pxemenuoptions.default', 'snapin.protected', 'task.isDebug'], true) ? '0' : '';
        foreach ([$blank, '0', '1'] as $i => $value) {
            $pdo->exec("UPDATE `$table` SET `$columns[$key]` = '$value' WHERE `$columns[id]` = $rows[$i]");
        }
        $got = [];
        foreach ($rows as $id) {
            $got[] = $call('GET', "$path/$id")['json'][$flag] ?? null;
        }
        $t->check("$class.$flag answers a boolean: " . json_encode($got), [false, false, true] === $got);
        $got = [];
        foreach (['=false', '=true', '[ne]=false', '[ne]=true'] as $test) {
            $got[] = $ids($path, "filter[$flag]$test", $rows);
        }
        $t->check("$class.$flag filters every spelling: " . json_encode($got), [[$empty, $zero], [$set], [$set], [$empty, $zero]] === $got);
        $got = [];
        foreach (['=1', '[gt]=false', '[gte]=false', '[lt]=true', '[lte]=true', '[like]=1', '[in]=1', '[notIn]=1'] as $test) {
            $got[] = $call('GET', "$path?filter[$flag]$test")['status'];
        }
        $t->check("$class.$flag takes equal and ne only: " . json_encode($got), array_fill(0, 8, 422) === $got);
        if ('installed' === $key) {
            continue;
        }
        $stored = static function ($id) use ($one, $columns, $key, $table) {
            $value = $one("SELECT `$columns[$key]` FROM `$table` WHERE `$columns[id]` = $id");

            return is_int($value) ? (string)$value : $value;
        };
        $t->check("$class.$flag refuses a text", 422 === $call('PATCH', "$path/$empty", [$flag => '1'])['status'] && $blank === $stored($empty));
        $r = $call('PATCH', "$path/$empty", [$flag => false]);
        $t->check("$class.$flag: off on a row that is off writes nothing: " . $r['status'], 200 === $r['status'] && $blank === $stored($empty));
        // The code of a plugin has to be on disk before it can be turned on.
        $id = 'plugin' === $class ? $set : $empty;
        if ('plugin' !== $class) {
            $r = $call('PATCH', "$path/$id", [$flag => true]);
            $t->check("$class.$flag: on is stored as 1: " . $r['body'], 200 === $r['status'] && true === $r['json'][$flag] && '1' === $stored($id));
        }
        $r = $call('PATCH', "$path/$id", [$flag => false]);
        $t->check("$class.$flag: off is stored as 0: " . $r['body'], 200 === $r['status'] && false === $r['json'][$flag] && '0' === $stored($id));
    }
}
$v1 = wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/host/2', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
$t->check('v1 still answers the stored text', '0' === (json_decode($v1['body'], true)['useAD'] ?? null));
// The flag says which table hostId names.
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (9700, 'v2 only a group')");
$r = $call('PATCH', '/scheduled-tasks/2', ['hostId' => 9700, 'isGroupTask' => false]);
$t->check('hostId of a host task is a host: ' . $r['status'], 422 === $r['status'] && ['hostId'] === array_column((array)($r['json']['errors'] ?? []), 'field'));
$r = $call('PATCH', '/scheduled-tasks/2', ['hostId' => 9700, 'isGroupTask' => true]);
$t->check('hostId of a group task is a group: ' . $r['body'], 200 === $r['status'] && 9700 === $r['json']['hostId']);

// Image.format: a name for each number. NULL and '' are format 0.
$formats = [
    9710 => ['NULL', 'partclone-gzip'], 9711 => ["''", 'partclone-gzip'], 9712 => ["'0'", 'partclone-gzip'],
    9713 => ["'1'", 'partimage'], 9714 => ["'2'", 'partclone-gzip-split'], 9715 => ["'3'", 'partclone-uncompressed'],
    9716 => ["'4'", 'partclone-uncompressed-split'], 9717 => ["'5'", 'partclone-zstd'], 9718 => ["'6'", 'partclone-zstd-split'],
];
foreach ($formats as $id => list($value)) {
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageFormat`) VALUES ($id, 'f$id', 'f$id', 1, 1, 1, $value)");
}
$got = array_column((array)$call('GET', '/images?filter[id][gte]=9710&filter[id][lte]=9718&fields=format')['json']['data'], 'format', 'id');
$t->check('an image format is a name: ' . json_encode($got), array_map(static function ($format) {
    return $format[1];
}, $formats) === $got);
$got = [
    $ids('/images', 'filter[format]=partclone-gzip', array_keys($formats)),
    $ids('/images', 'filter[format][ne]=partimage', array_keys($formats)),
    $ids('/images', 'filter[format]=partclone-zstd', array_keys($formats)),
    $ids('/images', 'filter[format]=5', array_keys($formats)),
    $ids('/images', 'filter[format][like]=part*', array_keys($formats)),
];
$t->check(
    'and its filter takes the names: ' . json_encode($got),
    [[9710, 9711, 9712], [9710, 9711, 9712, 9714, 9715, 9716, 9717, 9718], [9717], 422, 422] === $got
);
$format = static function ($id) use ($one) {
    return $one("SELECT `imageFormat` FROM `images` WHERE `imageID` = $id");
};
$r = $call('PATCH', '/images/9713', ['format' => 'partclone-zstd']);
$t->check('a write stores the number: ' . $r['body'], 200 === $r['status'] && 'partclone-zstd' === $r['json']['format'] && '5' === $format(9713));
$r = $call('PATCH', '/images/9713', ['format' => 'partclone-gzip']);
$t->check('0 too', 200 === $r['status'] && '0' === $format(9713));
foreach (['5', '', 'zstd', null, 5] as $value) {
    $r = $call('PATCH', '/images/9713', ['format' => $value]);
    $refused('the format ' . json_encode($value), $r, 422, 'validation.invalid');
    $t->check('names format', 'format' === ($r['json']['errors'][0]['field'] ?? ''));
}
$r = $call('PUT', '/images/9710', $call('GET', '/images/9710')['json']);
$t->check('a PUT of what was read leaves the empty column: ' . $r['status'], 200 === $r['status'] && null === $format(9710));

// Image.cleanBootEntries is 0, 1 or 2 (#3989).
$clean = static function () use ($one) {
    return (string)$one('SELECT `imageCleanBootEntries` FROM `images` WHERE `imageID` = 9713');
};
foreach ([1, 2, 0, 2] as $value) {
    $r = $call('PATCH', '/images/9713', ['cleanBootEntries' => $value]);
    $t->check("the cleanup $value is stored and answered: " . $r['status'], 200 === $r['status'] && $value === $r['json']['cleanBootEntries'] && (string)$value === $clean());
}
foreach ([3, -1, '2', true, null] as $value) {
    $r = $call('PATCH', '/images/9713', ['cleanBootEntries' => $value]);
    $refused('the cleanup ' . json_encode($value), $r, 422, 'validation.invalid');
    $t->check('names cleanBootEntries', 'cleanBootEntries' === ($r['json']['errors'][0]['field'] ?? '') && '2' === $clean());
}
$t->check('its filter takes the number', [9713] === $ids('/images', 'filter[cleanBootEntries]=2', array_keys($formats)));

// Task.diskSelect and Image.dataState are 0, 1 or 2 in a column that was made for on and off (#4049).
$choice = static function () use ($one) {
    return (string)$one('SELECT `taskDiskSelect` FROM `tasks` WHERE `taskID` = 9004');
};
foreach ([1, 2, 0, 2] as $value) {
    $r = $call('PATCH', '/tasks/9004', ['diskSelect' => $value]);
    $t->check("the disk choice $value is stored and answered: " . $r['body'], 200 === $r['status'] && $value === $r['json']['diskSelect'] && (string)$value === $choice());
}
foreach ([3, -1, '2', true, null] as $value) {
    $r = $call('PATCH', '/tasks/9004', ['diskSelect' => $value]);
    $refused('the disk choice ' . json_encode($value), $r, 422, 'validation.invalid');
    $t->check('names diskSelect', 'diskSelect' === ($r['json']['errors'][0]['field'] ?? '') && '2' === $choice());
}
$t->check('its filter takes the number', [9004] === $ids('/tasks', 'filter[diskSelect]=2', [9004, 9001]));
$t->check('and not a boolean', 422 === $call('GET', '/tasks?filter[diskSelect]=true')['status']);
foreach ([1, 2, 0] as $value) {
    $pdo->exec("UPDATE `images` SET `imageDataState` = $value WHERE `imageID` = 9713");
    $got = $call('GET', '/images/9713')['json']['dataState'] ?? null;
    $t->check("the data state $value is answered: " . json_encode($got), $value === $got);
    $t->check('and its filter takes it', [9713] === $ids('/images', "filter[dataState]=$value", [9713]));
}
$r = $call('PATCH', '/images/9713', ['dataState' => 1]);
$refused('a write of the data state', $r, 422, 'validation.invalid');
// ImageAssociation.newest: 1 and 2 both hold the newest copy.
$link = (int)$one('SELECT MIN(`igaID`) FROM `imageGroupAssoc`');
foreach ([[0, false], [1, true], [2, true], [0, false]] as list($value, $want)) {
    $pdo->exec("UPDATE `imageGroupAssoc` SET `igaNewest` = $value WHERE `igaID` = $link");
    $got = $call('GET', "/image-associations/$link")['json']['newest'] ?? null;
    $t->check("newest $value answers " . json_encode($want) . ': ' . json_encode($got), $want === $got);
    $t->check('and its filter agrees', [$link] === $ids('/image-associations', 'filter[newest]=' . json_encode($want), [$link]));
}

// HardwareModel.firmwarePolicy: '' is inherit.
$policy = static function () use ($one) {
    return $one('SELECT `hwmFirmwarePolicy` FROM `hardwareModels` WHERE `hwmID` = 1');
};
$pdo->exec("UPDATE `hardwareModels` SET `hwmFirmwarePolicy` = '' WHERE `hwmID` = 1");
$pdo->exec("UPDATE `hardwareModels` SET `hwmFirmwarePolicy` = 'none' WHERE `hwmID` = 2");
$t->check('an empty policy answers inherit', 'inherit' === ($call('GET', '/hardware-models/1')['json']['firmwarePolicy'] ?? null));
$got = [$ids('/hardware-models', 'filter[firmwarePolicy]=inherit', [1, 2]), $ids('/hardware-models', 'filter[firmwarePolicy][ne]=inherit', [1, 2])];
$t->check('and the filter takes it: ' . json_encode($got), [[1], [2]] === $got);
$r = $call('PATCH', '/hardware-models/1', ['firmwarePolicy' => 'required']);
$t->check('a policy is stored as its word: ' . $r['body'], 200 === $r['status'] && 'required' === $policy());
$refused('inherit needs firmware.approve too', $call('PATCH', '/hardware-models/1', ['firmwarePolicy' => 'inherit'], $perms('hardwaremodel.view,hardwaremodel.edit')), 403, 'auth.forbidden');
$r = $call('PATCH', '/hardware-models/1', ['firmwarePolicy' => 'inherit']);
$t->check('inherit is stored as the empty text: ' . $r['body'], 200 === $r['status'] && 'inherit' === $r['json']['firmwarePolicy'] && '' === $policy());
foreach (['', 'loud'] as $value) {
    $refused('the policy ' . json_encode($value), $call('PATCH', '/hardware-models/2', ['firmwarePolicy' => $value]), 422, 'validation.invalid');
}

// Two columns that nothing reads.
foreach (['/plugins' => 'pAnon5', '/tasks' => 'nfsFailures'] as $path => $name) {
    $t->check("$path has no $name", !array_key_exists($name, $call('GET', $path . '/1')['json']));
    $refused("a write of $name", $call('PATCH', $path . '/1', [$name => 'x']), 422, 'validation.unknown_field');
    $refused("a filter on $name", $call('GET', "$path?filter[$name]=x"), 422, 'validation.unknown_field');
}

// Plugin::getPlugins() stores the icon as the HTML of the plugin page. v2
// answers what the plugin declares, and v1 the stored text.
$icons = [
    // What a plugin can write that is no icon.
    '<i class="fas <script>alert(1)</script> fa-2x" width="66" height="66"></i>' => null,
    '<img src="javascript:alert(1)" width="66" height="66"/>' => null,
    '<img src="javascript&#58;alert(1)" width="66" height="66"/>' => null,
    '<img src="data:image/svg+xml;base64,AAAA" width="66" height="66"/>' => null,
    '<img src="//other.example.test/x.png" width="66" height="66"/>' => null,
    '<img src="x.png&quot;onerror=y" width="66" height="66"/>' => null,
    '<img src="https://example.test/x.png?a=1&b=2" width="66" height="66"/>' => 'https://example.test/x.png?a=1&b=2',
    '<i class="fas fa-flask fa-fw fa-2x" width="66" height="66"></i>' => 'fas fa-flask fa-fw',
    '<img src="https://example.com/a&b.png" width="66" height="66"/>' => 'https://example.com/a&b.png',
    '<img src="" width="66" height="66"/>' => null,
    '' => null,
    'fas fa-plug' => 'fas fa-plug',
    '<b>x</b>' => null,
];
$store = $pdo->prepare('UPDATE `plugins` SET `pIcon` = ? WHERE `pID` = 1');
foreach ($icons as $html => $icon) {
    $store->execute([$html]);
    $r = $call('GET', '/plugins/1');
    $t->check("the plugin icon of $html: " . json_encode($r['json']['icon'] ?? 'absent'), array_key_exists('icon', $r['json']) && $icon === $r['json']['icon']);
    $list = array_column((array)$call('GET', '/plugins?fields=icon,id')['json']['data'], 'icon', 'id');
    $t->check("the list has the same icon for $html", $icon === ($list[1] ?? null));
    $old = wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/plugin/1', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
    $t->check("v1 answers the stored icon $html", $html === (json_decode($old['body'], true)['icon'] ?? null));
    $r = $call('PUT', '/plugins/1', $r['json']);
    $t->check("a PUT of what was read keeps the stored icon $html: " . $r['status'], 200 === $r['status'] && $html === $one('SELECT `pIcon` FROM `plugins` WHERE `pID` = 1'));
}
$refused('a write of the icon, which the server sets', $call('PATCH', '/plugins/1', ['icon' => 'fas fa-x']), 422, 'validation.invalid');
$refused('a filter on the icon', $call('GET', '/plugins?filter[icon]=x'), 422, 'validation.unknown_field');

// Every boolean, not the flags only.
foreach (['gt', 'gte', 'lt', 'lte', 'like', 'in'] as $operator) {
    $refused("a boolean with $operator", $call('GET', "/hosts?filter[pending][$operator]=true"), 422, 'validation.invalid');
}
$t->check('ne on a boolean', 200 === $call('GET', '/hosts?filter[pending][ne]=true')['status']);

// A value set refuses what is not in it, on each write.
$doc = $call('GET', '/openapi')['json'];
$t->check('the group task request says that a generation needs the image',
    1 === substr_count((string)json_encode($doc), '`imageId` must name that image.'));
$schemas = $doc['components']['schemas'];
$component = static function (array $holder) {
    return (string)substr((string)($holder['$ref'] ?? $holder['anyOf'][0]['$ref'] ?? ''), strlen('#/components/schemas/'));
};
$tried = 0;
$taken = [];
foreach ($doc['paths'] as $path => $item) {
    $base = '/{id}' === substr($path, -5) ? substr($path, 0, -5) : $path;
    if (false !== strpos($base, '{')) {
        continue;
    }
    $row = null;
    foreach (array_intersect_key($item, ['post' => 1, 'patch' => 1, 'put' => 1]) as $verb => $operation) {
        $properties = $schemas[$component($operation['requestBody']['content']['application/json']['schema'] ?? [])]['properties'] ?? [];
        foreach ($properties as $field => $property) {
            if (!empty($property['readOnly']) || !isset($schemas[$component($property)]['enum'])) {
                continue;
            }
            $row = $row ?? $call('GET', $base . '?limit=1')['json']['data'][0];
            $body = [$field => 'no-such-value'] + ('patch' === $verb ? [] : array_intersect_key($row, $properties));
            $r = $call(strtoupper($verb), str_replace('{id}', (string)$row['id'], $path), $body);
            $tried++;
            $errors = array_map(static function ($error) {
                return [$error['field'], $error['code']];
            }, (array)($r['json']['errors'] ?? []));
            if (422 !== $r['status'] || [[$field, 'validation.invalid']] !== $errors) {
                $taken[] = "$verb $path $field: $r[status] " . substr($r['body'], 0, 200);
            }
        }
    }
}
$t->check("$tried writes of a value outside its set, taken: " . count($taken) . ' ' . implode('; ', $taken), 60 < $tried && [] === $taken);
$pdo->exec("UPDATE `hosts` SET `hostSoftwareLevel` = 'an-old-word' WHERE `hostID` = $raced");
$row = $call('GET', "/hosts/$raced")['json'];
$r = $call('PUT', "/hosts/$raced", ['description' => 'v2 kept'] + $row);
$t->check('a stored value outside the set can be sent back: ' . $r['body'], 'an-old-word' === $row['softwareLevel'] && 200 === $r['status']
    && 'an-old-word' === $r['json']['softwareLevel'] && 'v2 kept' === $r['json']['description']);
// save() of this model writes the type with a capital, so the row changes
// between the two checks of a PUT.
$pdo->exec("UPDATE `fileDeleteQueue` SET `fdqPathType` = 'image' WHERE `fdqID` = 1");
$row = $call('GET', '/file-deletions/1')['json'];
$r = $call('PUT', '/file-deletions/1', $row);
$t->check('a value that the save rewrites can be sent back: ' . $r['body'], 'image' === $row['pathType'] && 200 === $r['status']
    && 'Image' === $r['json']['pathType']);
$t->check('and one inside it replaces it', 200 === $call('PATCH', "/hosts/$raced", ['softwareLevel' => 'exclusive'])['status']);

// A day.
$pdo->exec("UPDATE `hostSoftware` SET `hsInstallDate` = IF(`hsID` = 1, '2026-12-11', '2026-12-13')");
$pdo->exec("UPDATE `userTracking` SET `utDate` = IF(`utID` = 1, '2026-12-11', '2026-12-13')");
foreach (['/host-software' => 'installDate', '/user-tracking-entries' => 'date'] as $path => $day) {
    $t->check("$path answers a day", '2026-12-11' === ($call('GET', "$path/1")['json'][$day] ?? null));
    $t->check("$path filters by a day", [1] === $ids($path, "filter[$day]=2026-12-11", [1, 2, 3]) && [1] === $ids($path, "filter[$day][lt]=2026-12-12", [1, 2, 3]));
    foreach (['=2026-12-11T00:00:00Z', '[gte]=2026-12-11T00:00:00Z', '=2026-02-30', '=11.12.2026', '[like]=2026*'] as $test) {
        $refused("$path $day$test", $call('GET', "$path?filter[$day]$test"), 422, 'validation.invalid');
    }
    $t->check("$path says what it takes", false !== strpos((string)($call('GET', "$path?filter[$day]=x")['json']['detail'] ?? ''), 'YYYY-MM-DD'));
}

// Archive selection belongs to host task admission, separate from the task row.
$hostID = (int)basename($host);
$pdo->exec("UPDATE images SET imageEnabled = 1, imageOSID = 1, imageEngine = 'partclone' WHERE imageID = 1");
$pdo->exec("UPDATE hosts SET hostImage = 1, hostPending = 0 WHERE hostID = $hostID");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (980, 'archive API fixture')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmMaxClients, ngmRootPath, ngmFTPPath, ngmHostname, ngmUser, ngmPass)
    VALUES (980, 'archive API node', 980, '1', '1', 10, '/images', '/images', '127.0.0.1', 'fixture', 'fixture')");
$pdo->exec('DELETE FROM imageGroupAssoc WHERE igaImageID = 1');
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID) VALUES (1, 980)');
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState) VALUES (1, 0, 980, 'archived')");
$archiveRequest = ['taskTypeId' => 1, 'generation' => 0, 'wol' => false];
$refused('a view-only token cannot create archived tasks', $call('POST', "$host/tasks", $archiveRequest, $narrow), 403, 'auth.forbidden');
$r = $call('POST', '/groups/1/tasks', $archiveRequest);
$t->check('an archived generation cannot be used for a group unicast task, got ' . $r['status'] . ' ' . $r['body'],
    400 === $r['status'] && false !== strpos($r['body'], 'group multicast deploy'));
$refused('the task binding cannot select a generation', $call('POST', "$host/tasks", ['taskTypeId' => 1, 'archiveGeneration' => 0]), 422, 'validation.unknown_field');
foreach ([-1, 2147483648, 77] as $invalidGeneration) {
    $r = $call('POST', "$host/tasks", ['generation' => $invalidGeneration] + $archiveRequest);
    $t->check('invalid or unavailable generation leaves no task', 400 === $r['status']
        && 0 === (int)$one("SELECT COUNT(*) FROM tasks WHERE taskHostID = $hostID"));
}
// A generation sent as a string ("1") is refused, never cast to an integer,
// on v2 (422, the schema) and on the unversioned and v1 task routes (400) (RouteTasking).
$r = $call('POST', "$host/tasks", ['generation' => '1'] + $archiveRequest);
$t->check('v2: a string generation is 422 and leaves no task, got ' . $r['status'], 422 === $r['status']
    && 0 === (int)$one("SELECT COUNT(*) FROM tasks WHERE taskHostID = $hostID"));
foreach (['unversioned' => '/fog', 'v1' => '/fog/api/v1'] as $label => $prefix) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        "$prefix/host/$hostID/task",
        json_encode(['taskTypeID' => 1, 'generation' => '1']),
        ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER],
        false
    );
    $t->check("$label: a string generation is 400 and leaves no task, got " . $r['status'] . ' ' . $r['body'],
        400 === $r['status'] && 0 === (int)$one("SELECT COUNT(*) FROM tasks WHERE taskHostID = $hostID"));
}
$r = $call('POST', "$host/tasks", $archiveRequest);
$taskID =(int)($r['json']['tasks'][0]['id'] ?? 0);
$t->check('the native route admits generation zero with its exact source: ' . $r['body'],
    201 === $r['status'] && $taskID > 0 && 1 === (int)$one(
        "SELECT COUNT(*) FROM tasks t JOIN imageDeploySources s ON s.idsOwnerType = 'task' AND s.idsOwnerID = t.taskID
         JOIN imageArchive a ON a.iaID = s.idsArchiveID WHERE t.taskID = $taskID AND t.taskHostID = $hostID
         AND t.taskArchiveGeneration = 0 AND t.taskNFSMemberID = 980 AND a.iaGeneration = 0
         AND a.iaImageID = 1 AND s.idsState = 'preparing'"
    ));
if ($taskID > 0) {
    $refused('generic task writes cannot change the archive binding', $call('PATCH', "/tasks/$taskID", ['archiveGeneration' => 1]), 422, 'validation.unknown_field');
    $call('POST', "$host/actions/cancel-task");
    $t->check('native cancellation closes the source owner', 5 === (int)$one("SELECT taskStateID FROM tasks WHERE taskID = $taskID")
        || 0 === (int)$one("SELECT COUNT(*) FROM tasks WHERE taskID = $taskID"));
}

// The same field starts an archived multicast, for a host and for a group,
// on every version of the API. Image 1 is WIM now; its generation 0 is not.
$pdo->exec("INSERT IGNORE INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs, ttType, ttIsAccess) VALUES (8, 'Multi-Cast', 'x', 'type=down mc=yes', 'fog', 'both')");
$pdo->exec("UPDATE images SET imageEngine = 'wim' WHERE imageID = 1");
$pdo->exec("UPDATE imageArchive SET iaCaptureSettings = '{\"engine\":\"partclone\",\"imageTypeID\":1,\"imagePartitionTypeID\":1,\"format\":5}' WHERE iaImageID = 1 AND iaGeneration = 0");
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings)
    VALUES (1, 41, 980, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1}')");
$pdo->exec("REPLACE INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)
    VALUES (1, 0, 'd1.partitions', 1, REPEAT('a', 64), NOW())");
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (981, 'mc-api-a', 1), (982, 'mc-api-b', 1)");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (981, '00:11:22:33:55:01', '1'), (982, '00:11:22:33:55:02', '1')");
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (983, 'mc-api')");
$pdo->exec('INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES (981, 983), (982, 983)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (901, 981), (901, 982)');
$pdo->exec('INSERT INTO siteGroupMembers (sgmSiteID, sgmGroupID) VALUES (901, 983)');
$mcRows = static function () use ($pdo): array {
    return array_map('intval', $pdo->query("SELECT (SELECT COUNT(*) FROM tasks WHERE taskHostID IN (981, 982)),
        (SELECT COUNT(*) FROM multicastSessions WHERE msArchiveGeneration IS NOT NULL),
        (SELECT COUNT(*) FROM imageDeploySources WHERE idsOwnerType = 'session')")->fetch(\PDO::FETCH_NUM));
};
$mcClear = static function () use ($pdo): void {
    $pdo->exec("DELETE FROM imageDeploySources WHERE idsOwnerType = 'session'");
    $pdo->exec('DELETE FROM multicastSessionsAssoc WHERE tID IN (SELECT taskID FROM tasks WHERE taskHostID IN (981, 982))');
    $pdo->exec('DELETE FROM tasks WHERE taskHostID IN (981, 982)');
    $pdo->exec('DELETE FROM multicastSessions WHERE msArchiveGeneration IS NOT NULL');
};
$mcClear();
$mcV1 = static function (string $prefix) use ($db): callable {
    return static function (string $target, array $body, array $env = []) use ($db, $prefix): array {
        $r = wsafeRequest(__FILE__, $db, 'POST', $prefix . '/' . $target . '/task', json_encode($body),
            $env + ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
        return $r + ['json' => json_decode($r['body'], true)];
    };
};
$mcRoutes = [
    'v2' => [201, 'taskTypeId', 'imageId', static function (string $target, array $body, array $env = []) use ($call): array {
        return $call('POST', '/' . str_replace(['host/', 'group/'], ['hosts/', 'groups/'], $target) . '/tasks', $body, $env);
    }],
    'v1' => [201, 'taskTypeID', 'imageID', $mcV1('/fog/api/v1')],
    'unversioned' => [200, 'taskTypeID', 'imageID', $mcV1('/fog')],
];
$tasker8 = ['SNAP_PERMS' => 'host.view,host.task,group.view,group.task,image.view,image.task,task.view,task.create,tasktype.8'];
foreach ($mcRoutes as $label => list($created, $typeKey, $imageKey, $start)) {
    foreach (['host/981' => 1, 'group/983' => 2] as $target => $count) {
        $request = [$typeKey => 8, 'generation' => 0, 'wol' => false] + (2 === $count ? [$imageKey => 1] : []);
        $r = $start($target, $request);
        $t->check("$label $target: an archived multicast starts, got " . $r['status'] . ' ' . $r['body'] . json_encode($mcRows()),
            $created === $r['status'] && [$count, 1, 1] === $mcRows()
            && $count === (int)$one("SELECT COUNT(*) FROM tasks JOIN multicastSessions ON msID = taskMulticastSessionID
                JOIN imageDeploySources ON idsOwnerType = 'session' AND idsOwnerID = msID JOIN imageArchive ON iaID = idsArchiveID
                WHERE taskHostID IN (981, 982) AND taskTypeID = 8 AND taskImageID = 1 AND taskArchiveGeneration IS NULL
                AND msArchiveGeneration = 0 AND msNodeID = 980 AND iaGeneration = 0 AND idsState = 'preparing'"));
        $t->check("$label $target: the answer names each task, got " . $r['body'],
            'unversioned' === $label || $count === count((array)($r['json']['tasks'] ?? [])));
        $mcClear();
        foreach ([-1 => 'negative', 2147483648 => 'too large', 77 => 'not archived', 41 => 'without a manifest'] as $generation => $what) {
            $r = $start($target, ['generation' => $generation] + $request);
            $t->check("$label $target: a generation that is $what is 400 and writes nothing, got " . $r['status'] . ' ' . $r['body'],
                400 === $r['status'] && [0, 0, 0] === $mcRows());
            $mcClear();
        }
        $r = $start($target, ['generation' => '0'] + $request);
        $t->check("$label $target: a string generation is refused, got " . $r['status'],
            ('v2' === $label ? 422 : 400) === $r['status'] && [0, 0, 0] === $mcRows());
        $r = $start($target, $request, ['SNAP_PERMS' => str_replace('tasktype.8', 'tasktype.1', $tasker8['SNAP_PERMS'])]);
        $t->check("$label $target: without tasktype.8 it is 403, got " . $r['status'], 403 === $r['status'] && [0, 0, 0] === $mcRows());
        $r = $start($target, $request, $tasker8);
        $t->check("$label $target: a site user with tasktype.8 starts it, got " . $r['status'] . ' ' . $r['body'],
            $created === $r['status'] && [$count, 1, 1] === $mcRows());
        $mcClear();
        foreach (['image:1', str_replace('/', ':', $target)] as $hidden) {
            $r = $start($target, $request, $tasker8 + ['SNAP_HIDE' => $hidden]);
            $t->check("$label $target: a caller who may not see $hidden is refused, got " . $r['status'] . ' ' . $r['body'],
                // The v2 body check answers 422 for an image it does not show.
                in_array($r['status'], 'image:1' === $hidden && isset($request[$imageKey]) && 'v2' === $label ? [422] : [403, 404], true)
                && [0, 0, 0] === $mcRows());
        }
        $r = $start($target, [$typeKey => 8, 'wol' => false]);
        $t->check("$label $target: Current is still judged by its own engine, got " . $r['status'] . ' ' . $r['body'],
            400 <= $r['status'] && [0, 0, 0] === $mcRows());
    }
    // A group deploys one image, and the generation is that image's.
    $r = $start('group/983', [$typeKey => 8, 'generation' => 0, 'wol' => false, $imageKey => 950]);
    $t->check("$label: the generation is looked up on the image the body names, got " . $r['status'] . ' ' . $r['body'],
        400 === $r['status'] && [0, 0, 0] === $mcRows());
    // The body must name it. The busy member has the image of generation 0,
    // and the member that gets the task has another one: a guess from the
    // members would write the wrong image to its disk.
    $pdo->exec('UPDATE hosts SET hostImage = 950 WHERE hostID = 982');
    $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskTypeID, taskStateID) VALUES (984, 'busy', 981, 1, 1)");
    $r = $start('group/983', [$typeKey => 8, 'generation' => 0, 'wol' => false]);
    $t->check("$label: a group generation with no image is refused and makes no task, got " . $r['status'] . ' ' . $r['body'],
        400 === $r['status'] && false !== strpos($r['body'], 'must name the image') && [1, 0, 0] === $mcRows());
    $mcClear();
    $pdo->exec('UPDATE hosts SET hostImage = 1 WHERE hostID = 982');
}
// Another site's archived session, joined by name. The Current image cannot
// be multicast (WIM), or has no verified copy under Require Verified: neither
// may skip the scope check.
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (985, 'mc-api-other', 1)");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (985, '00:11:22:33:55:05', '1')");
$r = $call('POST', '/hosts/985/tasks', ['taskTypeId' => 8, 'taskName' => 'other site', 'generation' => 0, 'wol' => false]);
$otherSession = (int)$one('SELECT MAX(taskMulticastSessionID) FROM tasks WHERE taskHostID = 985');
$t->check('another site starts an archived session, got ' . $r['status'] . ' ' . $r['body'], 201 === $r['status'] && $otherSession > 0);
foreach (['Current is WIM' => ['wim', 'off'], 'Require Verified is on' => ['partclone', 'require']] as $what => list($engine, $policy)) {
    $pdo->exec("UPDATE images SET imageEngine = '$engine' WHERE imageID = 1");
    $pdo->exec("DELETE FROM globalSettings WHERE settingKey = 'IMAGEVERIFYDEPLOYPOLICY'");
    $pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('IMAGEVERIFYDEPLOYPOLICY', '$policy')");
    // The server adds the host and the time to the name it was given.
    $joinOther = ['taskTypeId' => 8, 'sessionJoin' => true, 'wol' => false,
        'taskName' => (string)$one("SELECT msName FROM multicastSessions WHERE msID = $otherSession")];
    $r = $call('POST', '/hosts/981/tasks', $joinOther, $tasker8);
    $t->check("$what: a site user may not join another site's archived session by name, got " . $r['status'] . ' ' . $r['body'],
        404 === $r['status'] && 0 === (int)$one('SELECT COUNT(*) FROM tasks WHERE taskHostID = 981'));
    $r = $call('POST', '/hosts/981/tasks', $joinOther);
    $t->check("$what: an administrator joins it by name, got " . $r['status'] . ' ' . $r['body'],
        201 === $r['status'] && $otherSession === (int)$one('SELECT MAX(taskMulticastSessionID) FROM tasks WHERE taskHostID = 981'));
    $pdo->exec('DELETE FROM multicastSessionsAssoc WHERE tID IN (SELECT taskID FROM tasks WHERE taskHostID = 981)');
    $pdo->exec('DELETE FROM tasks WHERE taskHostID = 981');
}
$pdo->exec("DELETE FROM globalSettings WHERE settingKey = 'IMAGEVERIFYDEPLOYPOLICY'");
// The same session in another storage group than the hosts': still found by
// name, so still refused to the site user. A group cannot join it at all.
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (986, 'archive API holder')");
$pdo->exec("UPDATE multicastSessions SET msNFSGroupID = 986 WHERE msID = $otherSession");
$r = $call('POST', '/hosts/981/tasks', $joinOther, $tasker8);
$t->check("a site user may not join another site's archived session in another group, got " . $r['status'] . ' ' . $r['body'],
    404 === $r['status'] && [0, 1, 1] === $mcRows());
foreach ([404 => $tasker8, 422 => []] as $status => $env) {
    $r = $call('POST', '/groups/983/tasks', $joinOther, $env);
    $t->check("a group that names an archived session to join is refused with $status, got " . $r['status'] . ' ' . $r['body'],
        in_array($r['status'], 404 === $status ? [404] : [400, 422], true) && [0, 1, 1] === $mcRows());
}
$r = $call('POST', '/hosts/981/tasks', $joinOther);
$t->check('an administrator joins it from the other group, got ' . $r['status'] . ' ' . $r['body'],
    201 === $r['status'] && $otherSession === (int)$one('SELECT MAX(taskMulticastSessionID) FROM tasks WHERE taskHostID = 981'));
$mcDrop = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM multicastSessionsAssoc WHERE tID IN (SELECT taskID FROM tasks WHERE taskHostID IN (981, 982))');
    $pdo->exec('DELETE FROM tasks WHERE taskHostID IN (981, 982)');
};
$mcDrop();
// The session's image is not one this group deploys, so its name blocks nothing.
$pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageOSID, imageTypeID, imagePartitionTypeID, imageEnabled)
    VALUES (951, 'mc-other', 'mc-other', 1, 1, 1, '1')");
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (951, 980, 1)');
$pdo->exec('UPDATE hosts SET hostImage = 951 WHERE hostID IN (981, 982)');
foreach (['imageId names it' => ['imageId' => 951], 'the hosts have it' => []] as $what => $image) {
    $r = $call('POST', '/groups/983/tasks', $image + $joinOther);
    $t->check("a group starts Current of another image beside that name ($what), got " . $r['status'] . ' ' . $r['body'],
        201 === $r['status'] && 2 === $mcRows()[0]
        && $otherSession !== (int)$one('SELECT MAX(taskMulticastSessionID) FROM tasks WHERE taskHostID = 981'));
    $mcDrop();
}
$r = $call('POST', '/groups/983/tasks', ['imageId' => 1] + $joinOther);
$t->check('a group that names the image of the session is refused, whatever its hosts have, got ' . $r['status'] . ' ' . $r['body'],
    400 === $r['status'] && false !== strpos($r['body'], 'cannot join an archived multicast session') && 0 === $mcRows()[0]);
$pdo->exec('UPDATE hosts SET hostImage = 1 WHERE hostID IN (981, 982)');
// The site's own Current session of that name is the one its user joins.
$pdo->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 1");
$pdo->exec("INSERT INTO multicastSessions (msName, msState, msImage, msNFSGroupID, msBasePort, msStartDateTime)
    SELECT msName, 1, 1, (SELECT ngmGroupID FROM nfsGroupMembers WHERE ngmID = 980), 63200, NOW() FROM multicastSessions WHERE msID = $otherSession");
$ownSession = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO tasks (taskName, taskHostID, taskTypeID, taskStateID, taskImageID, taskMulticastSessionID) VALUES ('own', 982, 8, 1, 1, $ownSession)");
$r = $call('POST', '/hosts/981/tasks', $joinOther, $tasker8);
$t->check("a site user joins the Current session of their own site beside another site's archived one, got " . $r['status'] . ' ' . $r['body'],
    201 === $r['status'] && $ownSession === (int)$one('SELECT MAX(taskMulticastSessionID) FROM tasks WHERE taskHostID = 981'));
$mcDrop();
$pdo->exec("DELETE FROM multicastSessions WHERE msID = $ownSession");
$texts = $call('GET', '/openapi')['json'];
$joinText = [];
array_walk_recursive($texts, static function ($text) use (&$joinText): void {
    if (is_string($text) && 1 === preg_match('/^Multicast only(\. A group never joins a|: join the unfinished) session/', $text)) {
        $joinText[] = substr($text, 0, 24);
    }
});
sort($joinText);
$t->check('the document tells a host and a group apart for sessionJoin, got ' . json_encode($joinText),
    ['Multicast only. A group ', 'Multicast only: join the'] === array_values(array_unique($joinText)));
$pdo->exec('DELETE FROM multicastSessionsAssoc WHERE msID = ' . $otherSession);
$pdo->exec('DELETE FROM tasks WHERE taskHostID = 985');
$mcClear();
$r = $call('POST', '/hosts/981/tasks', ['taskTypeId' => 8, 'taskName' => 'x', 'sessionJoin' => true, 'generation' => 0, 'wol' => false]);
$t->check('a join by name takes no generation, got ' . $r['status'] . ' ' . $r['body'], 400 === $r['status'] && [0, 0, 0] === $mcRows());
$pdo->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 1");
$t->finish();
