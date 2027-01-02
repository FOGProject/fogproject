<?php
/**
 * A route with a fixed path asks a plugin whether the caller may see its object.
 *
 * The router asks for the routes with /{class}/{id} in the path. A route with
 * a fixed path must ask for itself. $routes lists them.
 *
 * Each request goes through the real router on a scratch database. A listener
 * on OBJECT_SCOPE_CHECK hides one object (OS_HIDE). For each route:
 *
 *  - The hidden object is refused on both prefixes, and nothing changes in the
 *    database. On /api/v1 the answer is the one for a missing object. On the
 *    unversioned API it is 403, or 404 where the route hides that already.
 *  - The same caller gets past the check when nothing is hidden. This shows
 *    that the refusal comes from the listener and not from a permission.
 *  - A caller with full access gets past the check. The deletes are not in
 *    this case, because one delete removes the row for the next.
 *
 * The lists of webhooks and deliveries leave out what a plugin hides
 * (OS_LIST), and the total agrees. On v2 the attempts and the events of a
 * hidden delivery are hidden too. The Log Viewer page leaves out a hidden
 * node, and a snapin create refuses a hidden storage group (OS_CALL).
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-fixed-route-object-scope-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The router child calls this before the request runs.
 *
 * @param object $db The fake database of the harness.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    // OS_LIST=<class>: a plugin that bounds the list of that class to no row.
    // OS_LIST=<class>:<id> bounds it to one row.
    $list = (string)getenv('OS_LIST');
    if ('' !== $list) {
        list($listed, $only) = explode(':', $list . ':');
        $hooks->register(
            'API_SCOPE_IDS',
            function ($arguments) use ($listed, $only) {
                if ($listed === $arguments['classname']) {
                    $arguments['ids'] = '' === $only ? [] : [(int)$only];
                }
            }
        );
    }
    $hide = (string)getenv('OS_HIDE');
    if ('' !== $hide) {
        $hooks->register(
            'OBJECT_SCOPE_CHECK',
            function ($arguments) use ($hide) {
                if ($hide === $arguments['node'] . ':' . $arguments['id']) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
    // OS_CALL: no request, but the code of a web page, as user 1.
    $call = (string)getenv('OS_CALL');
    if ('' === $call) {
        return;
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', (string)getenv('SNAP_PERMS'))]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
    // The master node lookup asks whether the node answers: yes. The
    // log files come over HTTP.
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
        public function isAvailable($ip, $timeout = 1, $port = -1)
        {
            return [true];
        }
        // The node has no log file.
        public function process($urls, ...$rest)
        {
            return ['[]'];
        }
    });
    if ('logviewer' === $call) {
        (new \FOG\Pages\LogViewerManagement())->index();
        // The groups the page loops over: a loop over none would prove nothing.
        $seen = 0;
        foreach (\FOG\Router\Route::getList('storagegroup') as $group) {
            $seen += (int)(count($group->enablednodes ?: []) > 0 && 7 === (int)($group->masternode->id ?? 0));
        }
        echo "PAGE-END $seen";
        exit(0);
    }
    try {
        \FOG\Items\Snapin::uploadAndCreate(
            ['snapin' => 's', 'snapinfileexist' => 'a.txt', 'storagegroup' => (string)getenv('OS_GROUP')],
            []
        );
        echo 'CREATED';
    } catch (\Throwable $e) {
        echo get_class($e) . ': ' . $e->getMessage();
    }
    exit(0);
}
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api fixed route object scope: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the object scope cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (7, 'group')");
$pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmIsEnabled`, `ngmIsMasterNode`, `ngmMaxClients`) "
    . "VALUES (7, 'node', 7, '127.0.0.1', '/images', '/images', 'u', 'p', '1', '1', 10)");
$pdo->exec("INSERT INTO `plugins` (`pID`, `pName`) VALUES (7, 'nosuchplugin')");
$pdo->exec("INSERT INTO `agentEnrollToken` (`atID`, `atName`, `atHash`) VALUES (7, 'token', 'h')");
$pdo->exec("INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeState`) VALUES (7, 'f', 'c', 'pending')");
$pdo->exec("INSERT INTO `webhookEndpoints` (`wepID`, `wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretHash`, `wepSecretEnc`) "
    . "VALUES (7, 1, 'hook', 'https://192.0.2.50/hook', '[\"task.failed\"]', 'h', 'e')");
$pdo->exec("INSERT INTO `webhookEvents` (`wevID`, `wevUuid`, `wevWireName`) VALUES (7, 'u', 'task.failed')");
$pdo->exec("INSERT INTO `webhookDeliveries` (`wdlID`, `wdlEventID`, `wdlEndpointID`, `wdlState`) VALUES (7, 7, 7, 'dead')");

// The rows are complete. A model with an empty required field counts as
// missing, and then a 404 says nothing about the check.
// [method, path, the hidden object, body]
$routes = [
    'the log files of a node' => ['GET', 'logfiles/7', 'storagenode:7', null],
    'a plugin install' => ['POST', 'plugin/7/install', 'plugin:7', null],
    'an enrollment decision' => ['POST', 'agent/enrollment/7/deny', 'agentenrollment:7', null],
    'a snapin upload' => ['POST', 'storagegroup/7/uploadsnapinfiles', 'storagegroup:7', null],
    'a webhook read' => ['GET', 'webhook/7', 'webhookendpoint:7', null],
    'a webhook edit' => ['PUT', 'webhook/7', 'webhookendpoint:7', ['name' => 'changed']],
    'a webhook secret' => ['POST', 'webhook/7/rotate', 'webhookendpoint:7', null],
    'a webhook test' => ['POST', 'webhook/7/test', 'webhookendpoint:7', null],
    'the webhook deliveries' => ['GET', 'webhook/7/deliveries', 'webhookendpoint:7', null],
    'a redelivery, endpoint hidden' => ['POST', 'webhook/delivery/7/redeliver', 'webhookendpoint:7', null],
    'a redelivery, delivery hidden' => ['POST', 'webhook/delivery/7/redeliver', 'webhookdelivery:7', null],
    // The two deletes are last: the allowed request removes the row.
    'a webhook delete' => ['DELETE', 'webhook/7', 'webhookendpoint:7', null],
    'a token revoke' => ['DELETE', 'agent/token/7', 'agentenrolltoken:7', null],
];
$perms = 'settings.view,plugin.view,plugin.install,plugin.edit,host.view,host.edit,host.delete,'
    . 'snapin.view,snapin.create,snapin.edit,storagegroup.view,storagegroup.edit,storagenode.view,'
    . 'webhook.view,webhook.create,webhook.edit,webhook.delete';
$ask = static function (array $route, $prefix, $hide, $who = 1, $list = '', $call = '', $group = '7') use ($db, $perms) {
    return wsafeRequest(
        __FILE__,
        $db,
        $route[0],
        $prefix . $route[1],
        null === $route[3] ? '' : json_encode($route[3]),
        [
            'OS_HIDE' => $hide,
            'OS_LIST' => $list,
            'OS_CALL' => $call,
            'OS_GROUP' => $group,
            'SNAP_PERMS' => $perms,
        ] + ('/fog/api/v2/' === $prefix ? [
            // v2 takes a personal token only.
            'HTTP_AUTHORIZATION' => 'Bearer ' . (1 === $who ? WSAFE_BEARER : 'token of user 2'),
        ] : [
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode(1 === $who ? 'usertoken' : 'usertoken2'),
        ]),
        false
    );
};
$tables = ['plugins', 'agentEnrollment', 'agentEnrollToken', 'webhookEndpoints', 'webhookDeliveries', 'webhookEvents'];
$state = static function () use ($pdo, $tables) {
    $rows = [];
    foreach ($tables as $table) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC);
    }

    return $rows;
};
// The classes whose hidden object is a missing one on the unversioned API too.
$asMissing = ['webhookendpoint', 'webhookdelivery', 'agentenrolltoken', 'agentenrollment'];
// Every hidden case runs first, so that no allowed request changes a row.
foreach ($routes as $label => $route) {
    foreach (['/fog/' => false, '/fog/api/v1/' => true] as $prefix => $v1) {
        $before = $state();
        $r = $ask($route, $prefix, $route[2]);
        $missing = $v1 || in_array(strstr($route[2], ':', true), $asMissing, true);
        $t->check(
            "$label on $prefix is refused when a plugin hides it (got {$r['status']} {$r['body']})",
            $missing
                ? 404 === $r['status']
                : 403 === $r['status'] && false !== strpos($r['body'], 'auth.out_of_scope')
        );
        if ($missing) {
            $miss = $ask([$route[0], str_replace('/7', '/999', $route[1])] + $route, $prefix, '');
            $t->check(
                "$label: hidden and missing are one answer on $prefix ({$r['body']} and {$miss['body']})",
                $miss['status'] === $r['status'] && $miss['body'] === $r['body']
            );
        }
        $t->check("$label on $prefix changed nothing", $before === $state());
    }
}
// The lists: OS_LIST bounds one to no row.
foreach (['webhookendpoint' => 'webhook', 'webhookdelivery' => 'webhook/7/deliveries'] as $class => $path) {
    foreach (['' => 1, $class => 0] as $list => $expected) {
        $r = $ask(['GET', $path, '', null], '/fog/', '', 1, $list);
        $body = (array)json_decode($r['body'], true);
        $t->check(
            "GET $path with the list bound '$list' has $expected row (got {$r['status']} {$r['body']})",
            200 === $r['status'] && $expected === count($body['data'] ?? [])
                && $expected === ($body['recordsTotal'] ?? null)
        );
    }
}
// v2: what a webhook sent has the boundary of the webhook, and an attempt or an
// event has the one of its delivery. Webhook 7 of the caller has the deliveries
// 7 and 8. Both sent event 9, and each sent one more. Webhook 9 is of user 2.
$pdo->exec("INSERT INTO `webhookEndpoints` (`wepID`, `wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretHash`, `wepSecretEnc`) VALUES "
    . "(8, 1, 'hook8', 'https://192.0.2.50/8', '[\"task.failed\"]', 'h', 'e'), (9, 2, 'hook9', 'https://192.0.2.50/9', '[\"task.failed\"]', 'h', 'e')");
$pdo->exec("INSERT INTO `webhookEvents` (`wevID`, `wevUuid`, `wevTaskID`, `wevWireName`) VALUES (8, 'u8', 8, 'task.failed'), (9, 'u9', 9, 'task.failed')");
$pdo->exec("INSERT INTO `webhookDeliveries` (`wdlID`, `wdlEventID`, `wdlEndpointID`, `wdlState`) VALUES (8, 8, 7, 'dead'), (9, 9, 9, 'dead'), (10, 9, 7, 'dead'), (11, 9, 8, 'dead')");
$pdo->exec('INSERT INTO `webhookAttempts` (`watID`, `watDeliveryID`) VALUES (7, 7), (8, 8), (9, 9), (10, 10), (11, 11)');
$pdo->prepare("INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (2, 'second', ?, 1)")
    ->execute([hash('sha256', 'token of user 2')]);
$sent = ['webhook-deliveries', 'webhook-attempts', 'webhook-events'];
foreach ([
    // who, what the plugin lists => the ids of deliveries, attempts and events
    'the owner, no plugin' => [1, '', [[7, 8, 10, 11], [7, 8, 10, 11], [7, 8, 9]]],
    'the owner, every webhook hidden' => [1, 'webhookendpoint', [[], [], []]],
    'the owner, webhook 7 hidden' => [1, 'webhookendpoint:8', [[11], [11], [9]]],
    'the owner, webhook 8 hidden' => [1, 'webhookendpoint:7', [[7, 8, 10], [7, 8, 10], [7, 8, 9]]],
    'the owner, only delivery 7 shown' => [1, 'webhookdelivery:7', [[7], [7], [7]]],
    // The plugin cannot give a row of another owner.
    'the owner, the plugin lists webhook 9' => [1, 'webhookendpoint:9', [[], [], []]],
    'full access, no plugin' => [2, '', [[7, 8, 9, 10, 11], [7, 8, 9, 10, 11], [7, 8, 9]]],
    'full access, every webhook hidden' => [2, 'webhookendpoint', [[7, 8, 9, 10, 11], [7, 8, 9, 10, 11], [7, 8, 9]]],
] as $label => list($who, $list, $expected)) {
    foreach ($sent as $i => $path) {
        $r = $ask(['GET', $path, '', null], '/fog/api/v2/', '', $who, $list);
        $ids = array_map('intval', array_column((array)(json_decode($r['body'], true)['data'] ?? []), 'id'));
        sort($ids);
        $t->check(
            "v2 $path, $label: " . json_encode($expected[$i]) . " (got {$r['status']} " . json_encode($ids) . ')',
            200 === $r['status'] && $expected[$i] === $ids
        );
        foreach ([7, 8, 9] as $id) {
            $r = $ask(['GET', "$path/$id", '', null], '/fog/api/v2/', '', $who, $list);
            $status = in_array($id, $expected[$i], true) ? 200 : 404;
            $t->check("v2 $path/$id, $label: $status (got {$r['status']})", $status === $r['status']);
        }
    }
}
$pdo->exec('DELETE FROM `webhookAttempts`');
$pdo->exec('DELETE FROM `webhookDeliveries` WHERE `wdlID` > 7');
$pdo->exec('DELETE FROM `webhookEvents` WHERE `wevID` > 7');
$pdo->exec('DELETE FROM `webhookEndpoints` WHERE `wepID` > 7');
// The Log Viewer page reads the log files of each master node. It leaves out a
// hidden node and still ends.
foreach (['' => 'nothing hidden', 'storagenode:7' => 'a hidden node'] as $hide => $label) {
    $r = $ask(['GET', 'os', '', null], '/fog/', $hide, 1, '', 'logviewer');
    $t->check(
        "the Log Viewer page ends with $label (got {$r['status']} " . substr($r['body'], -200) . ')',
        200 === $r['status'] && 'PAGE-END 1' === substr($r['body'], -10)
    );
}
// A snapin create names its storage group in the body.
$r = $ask(['GET', 'os', '', null], '/fog/', 'storagegroup:7', 1, '', 'snapin');
$t->check(
    "a snapin create into a hidden storage group is refused (got {$r['body']})",
    false !== strpos($r['body'], 'InvalidArgumentException: A referenced object does not exist.')
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `snapins`')->fetchColumn()
);
// With no group in the body, the lowest group the caller may see is used.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (8, 'second')");
$pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmIsEnabled`, `ngmIsMasterNode`, `ngmMaxClients`) "
    . "VALUES (8, 'node2', 8, '127.0.0.1', '/images', '/images', 'u', 'p', '1', '1', 10)");
$r = $ask(['GET', 'os', '', null], '/fog/', 'storagegroup:7', 1, '', 'snapin', '');
$t->check(
    "a snapin create with no group skips the hidden one (got {$r['body']})",
    'CREATED' === substr($r['body'], -7)
        && [8] === array_map('intval', $pdo->query('SELECT `sgaStorageGroupID` FROM `snapinGroupAssoc`')->fetchAll(\PDO::FETCH_COLUMN))
);
$pdo->exec('DELETE FROM `snapins`');
$r = $ask(['GET', 'os', '', null], '/fog/', '', 1, '', 'snapin');
$t->check("the same create works when nothing is hidden (got {$r['body']})", 'CREATED' === substr($r['body'], -7));
foreach ($routes as $label => $route) {
    $delete = 'DELETE' === $route[0];
    // Full access, with the listener. A delete is asked once, below.
    if (!$delete) {
        $r = $ask($route, '/fog/', $route[2], 2);
        $t->check(
            "$label is open to full access (got {$r['status']} {$r['body']})",
            !in_array($r['status'], [401, 403, 404], true)
        );
    }
    $r = $ask($route, '/fog/', '');
    $t->check(
        "$label is open to the caller when nothing is hidden (got {$r['status']} {$r['body']})",
        !in_array($r['status'], [401, 403, 404], true)
    );
}
// Two sites, and agent requests with no host (#4519). User 1 is of site 10.
// Request 21 has a MAC of a host there, 22 one of the other site, 23 none.
foreach ([
    'DELETE FROM `agentEnrollment`',
    "INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north'), (11, 'south')",
    'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)',
    "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (21, 'north-1'), (22, 'south-1')",
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 21), (11, 22)',
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (21, '02:45:19:00:00:21', 1), (22, '02:45:19:00:00:22', 1)",
    'INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`) VALUES '
        . "(21, 'f21', 'c', '{\"macs\":[\"02:45:19:00:00:21\"]}', 'pending'), "
        . "(22, 'f22', 'c', '{\"macs\":[\"02:45:19:00:00:22\"]}', 'pending'), (23, 'f23', 'c', '{}', 'pending')",
] as $sql) {
    $pdo->exec($sql);
}
// The same enrollment administration is available on the unversioned and v1 prefixes.
foreach ([1 => [21], 2 => [21, 22, 23]] as $who => $want) {
    foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
        $r = $ask(['GET', 'agent/enrollments', '', null], $prefix, '', $who);
        $ids = array_column((array)(json_decode($r['body'], true)['data'] ?? []), 'id');
        $t->check(
            "user $who lists the agent requests at $prefix: " . json_encode($want) . ", got {$r['status']} " . json_encode($ids),
            $want === array_map('intval', $ids)
        );
    }
}
foreach (['approve', 'deny'] as $what) {
    $before = $state();
    $miss = $ask(['POST', "agent/enrollment/999/$what", '', null], '/fog/', '');
    foreach ([22, 23] as $id) {
        $r = $ask(['POST', "agent/enrollment/$id/$what", '', null], '/fog/', '');
        $t->check(
            "$what of request $id is answered as a missing one (got {$r['status']} {$r['body']})",
            404 === $r['status'] && $miss['body'] === $r['body'] && $before === $state()
        );
    }
}
$r = $ask(['POST', 'agent/enrollment/21/deny', '', null], '/fog/', '');
$t->check(
    "deny of the site's own request works (got {$r['status']} {$r['body']})",
    200 === $r['status'] && 'denied' === $pdo->query('SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = 21')->fetchColumn()
);
// The denied requests follow the same site rule (#4171).
$pdo->exec("UPDATE `agentEnrollment` SET `aeState` = 'denied', `aeDecisionVersion` = REPEAT('a', 32)");
foreach ([1 => [21], 2 => [21, 22, 23]] as $who => $want) {
    foreach (['/fog/api/v1/' => 'agent/enrollments?state=denied', '/fog/api/v2/' => 'agent-enrollments?filter[state]=denied'] as $prefix => $path) {
        $r = $ask(['GET', $path, '', null], $prefix, '', $who);
        $got = (array)json_decode($r['body'], true);
        $ids = array_map('intval', array_column((array)($got['data'] ?? []), 'id'));
        $t->check(
            "user $who lists the denied requests at $prefix: " . json_encode($want) . ", got {$r['status']} " . json_encode($ids),
            $want === $ids && count($want) === (int)($got['page']['total'] ?? count($ids))
        );
    }
}
$version = static fn ($id) => ['decisionVersion' => $id . ':' . str_repeat('a', 32)];
$before = $state();
foreach (['/fog/api/v1/' => 'agent/enrollment/%d/allow-again', '/fog/api/v2/' => 'agent-enrollments/%d/actions/allow-again'] as $prefix => $path) {
    $miss = $ask(['POST', sprintf($path, 999), '', $version(999)], $prefix, '');
    foreach ([22, 23] as $id) {
        $r = $ask(['POST', sprintf($path, $id), '', $version($id)], $prefix, '');
        $t->check(
            "allow-again of request $id at $prefix is answered as a missing one (got {$r['status']} {$r['body']})",
            404 === $r['status'] && str_replace('999', (string)$id, $miss['body']) === $r['body'] && $before === $state()
        );
    }
}
// The unversioned routes do not have the action.
$odd = $ask(['POST', 'agent/enrollment/21/nothing', '', null], '/fog/', '');
$r = $ask(['POST', 'agent/enrollment/21/allow-again', '', $version(21)], '/fog/', '');
$t->check(
    "allow-again is an unknown action without a version (got {$r['status']} {$r['body']})",
    404 === $r['status'] && $odd['body'] === $r['body'] && $before === $state()
);
$r = $ask(['POST', 'agent/enrollment/21/allow-again', '', $version(21)], '/fog/api/v1/', '');
$t->check(
    "allow-again of the site's own request works (got {$r['status']} {$r['body']})",
    200 === $r['status'] && 'pending' === $pdo->query('SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = 21')->fetchColumn()
);
$t->finish();
