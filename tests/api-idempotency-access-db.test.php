<?php
/**
 * A stored Idempotency-Key answer goes only to a caller with the access of the
 * one that made it (#4143). The router and the database are the REAL ones.
 *
 * begin() runs before the handler, so a check inside the handler does not
 * guard a replay. The table $routes has each route with such a check. One is
 * not there: storagepoolcreate makes its check before the key is read.
 * tests/api-storage-pools-db.test.php asks that one. Each route is asked on
 * the unversioned API, on v1 and on v2:
 *
 *  1. The request with a key, by a user with full access to it. A marker then
 *     replaces its stored answer. So an answer with the marker is the stored
 *     one. This also works for a route whose work needs more than this rig.
 *  2. The same request again: the marker.
 *  3. The same request after a loss. That is a permission, a scope of the
 *     token, the site of the user, the object, the owner or the host. The
 *     answer never has the marker. The stored row stays as it was.
 *  4. The access is back: the marker again.
 *
 * The other parts ask about:
 *  - the creates of v2 that name their object only in the body;
 *  - an answer that is not stored;
 *  - a row whose hash has no access;
 *  - an access that cannot be read;
 *  - the Location of a replay;
 *  - the storage group of an upload.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-idempotency-access-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Router\V2Routes;

require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    define('FOG_PKI_DIR', (string)getenv('CFW_PKI'));
    define('FOG_BASE_DIR', (string)getenv('CFW_BASE'));
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api idempotency access: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('a stored answer was not asked for again');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-idempotency-access');
$t = new FogChecks();
$iso = cfwIsolate();
mkdir($iso['pki'] . '/secrets', 0700, true);
file_put_contents($iso['pki'] . '/secrets/webhook.key', str_repeat('ab', 32));
$db = cfxBuild();
$pdo = wsafePdo($db);
$one = static function ($sql) use ($pdo) {
    return (string)$pdo->query($sql)->fetchColumn();
};

// ---- the rows. User 1 is in site 901 with host 1 and group 1.
v2fSeed($pdo);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
$pdo->exec('DELETE FROM `siteHostMembers`');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'own site'), (902, 'other site')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 1), (902, 2)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (901, 1)');
$pdo->exec('UPDATE `webhookEndpoints` SET `wepOwnerID` = 1');
$pdo->exec("INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeState`) VALUES (701, 1, 'f1', 'c', 'pending')");
$pdo->exec('DELETE FROM `hostAgents` WHERE `haHostID` = 1');
$delivery = (int)$one('SELECT MIN(`wdlID`) FROM `webhookDeliveries`');
$endpoint = (int)$one("SELECT `wdlEndpointID` FROM `webhookDeliveries` WHERE `wdlID` = $delivery");

// ---- who asks.
$held = ['agent.approve', 'agent.revoke', 'filter.global', 'plugin.install','tasktype.1', 'tasktype.4', 'tasktype.8', 'setting.view', 'setting.edit'];
foreach (['image', 'host', 'group', 'webhook', 'storagegroup', 'storagenode', 'snapin', 'task', 'os'] as $node) {
    foreach (['view', 'create', 'edit', 'delete', 'task'] as $verb) {
        $held[] = "$node.$verb";
    }
}
$without = static function ($lost) use ($held) {
    return array_values(array_diff($held, [$lost]));
};

/*
 * name => a list with these values:
 *  - the class of v2, the unversioned path and the body;
 *  - a permission that the handler asks and the route does not;
 *  - the object of the path for a plugin, null when the path names none;
 *  - the statements that take the object away and give it back.
 */
$moved = [
    'UPDATE `siteHostMembers` SET `shmSiteID` = 902 WHERE `shmHostID` = 1',
    'UPDATE `siteHostMembers` SET `shmSiteID` = 901 WHERE `shmHostID` = 1',
];
$owned = ['UPDATE `webhookEndpoints` SET `wepOwnerID` = 3', 'UPDATE `webhookEndpoints` SET `wepOwnerID` = 1'];
$routes = [
    'imageenginechange' => ['image', '/image/1/engine', '{"engine":"x"}', 'image.delete', 'image:1', null],
    'imageengineretry' => ['image', '/image/1/engine/retry', '', 'image.edit', 'image:1', null],
    'imageenginecancel' => ['image', '/image/1/engine/cancel', '', 'image.delete', 'image:1', null],
    'imagewimedition' => ['image', '/image/1/wim/editions', '{"index":2}', 'image.edit', 'image:1', null],
    'imagewimimport' => ['image', '/image/1/wim', '{"index":2}', 'image.create', 'image:1', null],
    'imagerestore' => ['image', '/image/1/generations/1/restore', '{"x":1}', 'image.edit', 'image:1', null],
    'imageverify' => ['image', '/image/1/verify', '', 'image.view', 'image:1', null],
    'webhooktest' => ['webhookendpoint', "/webhook/$endpoint/test", '', 'webhook.view', "webhookendpoint:$endpoint", $owned],
    'webhookredeliver' => ['webhookdelivery', "/webhook/delivery/$delivery/redeliver", '', 'webhook.view', "webhookdelivery:$delivery", $owned],
    'agentenrollmentdecide' => ['agentenrollment', '/agent/enrollment/701/deny', '', 'host.view', null, $moved],
    'agentseatremove' => ['host', '/host/1/seat/remove', '{"os":"linux"}', 'host.view', 'host:1', $moved],
    'uploadSnapinFiles' => ['storagegroup', '/storagegroup/1/uploadsnapinfiles', '', 'snapin.edit', 'storagegroup:1', null],
    'join' => ['group', '/group/join', '{"x":1}', 'host.edit', null, null],
    'classimport' => ['host', '/host/import', '{"x":1}', 'image.view', null, null],
    'savedfilters' => ['', '/system/savedfilters', '{"x":1}', 'filter.global', null, null],
    'create' => ['host', '/host', '{"x":1}', 'image.view', null, null],
    'task' => ['host', '/host/1/task', '{"taskTypeID":4}', 'image.view', 'host:1', $moved],
    // The handler asks no plugin for its object, so there is none to hide.
    'pluginInstall' => ['plugin', '/plugin/1/install', '', 'image.view', null, null],
];
// The path of each on v2, from the route list.
$v2 = [];
foreach (V2Routes::all() as $route) {
    if ('POST' !== $route['method'] || !isset($routes[$route['route']]) || $routes[$route['route']][0] !== $route['class']) {
        continue;
    }
    // One route name can be more than one action. The deny is the one asked.
    if ('agentenrollmentdecide' === $route['route'] && false === strpos($route['path'], 'deny')) {
        continue;
    }
    $id = 1;
    if (preg_match('~/(\d+)/~', $routes[$route['route']][1], $m)) {
        $id = $m[1];
    }
    $v2[$route['route']] = $v2[$route['route']] ?? str_replace(['{id}', '{gen}'], [$id, '1'], $route['path']);
}

// ---- the tokens: one with every scope, and for each route one without the
// lost permission. A bare user has the WSAFE_BEARER token, with no scopes.
$token = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
$mint = static function ($name, array $scopes) use ($token) {
    $token->execute([$name, hash('sha256', "fog_iac_$name"), json_encode($scopes)]);

    return "Bearer fog_iac_$name";
};
$wide = $mint('wide', $held);

/** A request for $run. */
$ask = static function ($uri, $body, $key, array $env = []) use ($db, $iso, $held) {
    return [
        'method' => 'POST',
        'script' => __FILE__,
        'work' => $iso['work'],
        'uri' => $uri,
        'body' => $body,
        'env' => wsafeEnv($db, $env + [
            'CFW_PKI' => $iso['pki'],
            'CFW_BASE' => $iso['base'],
            'FOG_TEST_DSN' => $iso['dsn'],
            'SNAP_PERMS' => implode(',', $held),
            'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
            'HTTP_IDEMPOTENCY_KEY' => $key,
            'HTTPS' => 'on',
        ]),
    ];
};
$timing = ['n' => 0, 'ms' => 0.0];
/** Sends requests side by side. The answers have the keys of the requests. */
$run = static function (array $requests) use (&$timing) {
    $answers = [];
    $jobs = [];
    foreach ($requests as $key => $request) {
        $jobs[] = (static function () use ($key, $request, &$answers) {
            $answers[$key] = yield $request;
        })();
    }
    cfwRun($jobs, max(2, (int)getenv('CFW_JOBS') ?: 6), $timing);
    foreach ($answers as $key => $r) {
        $answers[$key]['code'] = (string)(json_decode($r['body'], true)['code'] ?? '');
    }

    return $answers;
};
$send = static function (...$request) use ($run, $ask) {
    return $run([$ask(...$request)])[0];
};
const IAC_MARKER = '{"stored":"only for the first caller"}';
$isStored = static function ($r) {
    return 202 === $r['status'] && IAC_MARKER === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? '');
};
$isKept = static function ($key) use ($pdo) {
    $row = $pdo->prepare('SELECT `ikStatus`, `ikBody` FROM `apiIdempotencyKeys` WHERE `ikUserID` = 1 AND `ikKey` = ?');
    $row->execute([$key]);
    $row = $row->fetch(\PDO::FETCH_NUM);

    return $row && 202 === (int)$row[0] && IAC_MARKER === $row[1];
};

// ---- each route on each API.
$cases = [];
foreach ($routes as $name => list(, $path, $body, $lost, $object, $sql)) {
    $narrow = $mint("no-$lost-$name", $without($lost));
    foreach (['unversioned' => '/fog', 'v1' => '/fog/api/v1', 'v2' => '/fog/api/v2'] as $api => $base) {
        // v1 has no /agent/ path: the agent itself owns that prefix.
        if (('v2' === $api && !isset($v2[$name])) || ('v1' === $api && 'agentenrollmentdecide' === $name)) {
            continue;
        }
        $uri = $base . ('v2' === $api ? $v2[$name] : $path);
        $cases["$name $api"] = [$uri, $body, "iac-$name-$api", $lost, $narrow, $object, $sql];
    }
}
$t->check('v2 has the actions of the table: ' . implode(' ', array_keys($v2)), count($v2) >= 13);
/** Sends one request for each case that $env gives an environment for. */
$each = static function (callable $env) use ($cases, $ask, $run) {
    $requests = [];
    foreach ($cases as $label => $case) {
        $more = $env($case);
        if (null !== $more) {
            $requests[$label] = $ask($case[0], $case[1], $case[2] . ($more['suffix'] ?? ''), $more);
        }
    }

    return $run($requests);
};
$plain = static function () {
    return [];
};
$mark = static function () use ($pdo) {
    $pdo->prepare('UPDATE `apiIdempotencyKeys` SET `ikStatus` = 202, `ikContentType` = ?, `ikBody` = ?')
        ->execute(['application/json', IAC_MARKER]);
};
/** Checks the answers after a loss. */
$refused = static function ($what, array $answers, array $allowed) use ($t, $cases, $isKept, $isStored) {
    foreach ($answers as $label => $r) {
        $t->check(
            "$label: $what gives no stored answer: " . $r['status'] . ' ' . $r['body'],
            !$isStored($r) && false === strpos($r['body'], 'only for the first caller') && in_array($r['status'], $allowed, true)
        );
        $t->check("$label: $what ran nothing and kept the row", $isKept($cases[$label][2]));
    }
};
$back = static function ($what) use ($t, $each, $plain, $isStored) {
    foreach ($each($plain) as $label => $r) {
        $t->check("$label: $what is back, and so is the answer: " . $r['status'] . ' ' . $r['body'], $isStored($r));
    }
};

// The first use of a hook event writes its name: one request alone first.
foreach ($cases as $label => $case) {
    // The request takes the seat away, so each API has its own.
    $pdo->exec("INSERT IGNORE INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES (1, 'linux', 'iac-seat')");
    $r = $send($case[0], $case[1], $case[2]);
    $t->check(
        "$label: the first request has an answer that is stored: " . $r['status'] . ' ' . $r['body'],
        '1' === $one("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = '" . $case[2] . "' AND `ikStatus` IS NOT NULL")
    );
}
$mark();
$back('nothing was lost: the access');

// The 422 of a changed access, or the refusal of the route itself.
$refused('a lost permission', $each(static function ($case) use ($without) {
    return ['SNAP_PERMS' => implode(',', $without($case[3]))];
}), [403, 422]);
$refused('a narrower token', $each(static function ($case) {
    return ['HTTP_AUTHORIZATION' => $case[4]];
}), [403, 422]);
$back('the permission');

$pdo->exec('UPDATE `siteUserMembers` SET `sumSiteID` = 902 WHERE `sumUserID` = 1');
$refused('a lost site', $each($plain), [403, 404, 422]);
$pdo->exec('UPDATE `siteUserMembers` SET `sumSiteID` = 901 WHERE `sumUserID` = 1');
$back('the site');

// A plugin that hides the object changes nothing in the rights of the caller.
$hide = static function ($case) {
    return null === $case[5] ? null : ['SNAP_HIDE' => $case[5]];
};
$refused('an object that a plugin hides', $each($hide), [403, 404]);
$fresh = $each(static function ($case) use ($hide) {
    $env = $hide($case);

    return null === $env ? null : $env + ['suffix' => '-new'];
});
$old = $each($hide);
foreach ($fresh as $label => $r) {
    if (0 === strpos($label, 'webhook') && ' v2' !== substr($label, -3)) {
        // These handlers ask for the owner only, and no plugin.
        $t->check("$label: the replay is a missing webhook: " . $old[$label]['code'], 'webhook.not_found' === $old[$label]['code']);
        continue;
    }
    $t->check(
        "$label: the refusal is the one of a new request: " . $r['status'] . ' ' . $r['code'] . ' and ' . $old[$label]['status'] . ' ' . $old[$label]['code'],
        [$r['status'], $r['code']] === [$old[$label]['status'], $old[$label]['code']]
    );
    $t->check(
        "$label: and a new request leaves no row",
        '0' === $one("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = '" . $cases[$label][2] . "-new'")
    );
}
foreach ([$moved, $owned] as $sql) {
    $pdo->exec($sql[0]);
    $gone = static function ($suffix) use ($sql) {
        return static function ($case) use ($sql, $suffix) {
            return $sql === $case[6] ? ['suffix' => $suffix] : null;
        };
    };
    $old = $each($gone(''));
    $refused('an object that went to somebody else', $old, [403, 404]);
    foreach ($each($gone('-moved')) as $label => $r) {
        $t->check(
            "$label: after the move the refusal is the one of a new request: " . $r['status'] . ' ' . $r['code'] . ' and ' . $old[$label]['status'] . ' ' . $old[$label]['code'],
            [$r['status'], $r['code']] === [$old[$label]['status'], $old[$label]['code']]
        );
    }
    $pdo->exec($sql[1]);
}
$back('the object');

// Full access has one mark: a change under it is no change.
$t->check('a row made with limited access answers 422 to full access',422 === $send($cases['create v1'][0], $cases['create v1'][1], $cases['create v1'][2], ['SNAP_PERMS' => '*'])['status']);
$all = ['SNAP_PERMS' => '*'];
$send('/fog/os', '{"name":"iac-full"}', 'iac-full', $all);
$pdo->exec('DELETE FROM `siteUserMembers` WHERE `sumUserID` = 1');
$r = $send('/fog/os', '{"name":"iac-full"}', 'iac-full', $all);
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$t->check('full access without the site gets the answer: ' . $r['body'], 'true' === ($r['headers']['idempotent-replayed'] ?? ''));

// ---- a token with the same scopes, and a real create on each API.
foreach (['/fog/host' => 200, '/fog/api/v1/host' => 201, '/fog/api/v2/hosts' => 201] as $uri => $status) {
    $name = 'iac' . strlen($uri);
    $body = '{"name":"' . $name . '"}';
    $by = ['HTTP_AUTHORIZATION' => $wide];
    // The host is new, so it is in no site yet: the creator still reads it.
    $made = $send($uri, $body, $name, $by + $all);
    $again = $send($uri, $body, $name, $by + $all);
    $less = $send($uri, $body, $name, ['HTTP_AUTHORIZATION' => 'Bearer fog_iac_no-image.view-create'] + $all);
    $t->check("$uri makes a host: " . $made['status'] . ' ' . $made['body'], $status === $made['status']);
    $t->check("$uri: the repeat is the same answer", $made['body'] === $again['body'] && 'true' === ($again['headers']['idempotent-replayed'] ?? ''));
    $t->check(
        "$uri: the repeat has the same Location: " . ($again['headers']['location'] ?? 'none'),
        ($made['headers']['location'] ?? '') === ($again['headers']['location'] ?? '') && (201 === $status) === isset($again['headers']['location'])
    );
    $t->check("$uri: a narrower token gets a 422: " . $less['body'], 422 === $less['status'] && 'idempotency.key_reused' === $less['code']);
    $t->check("$uri: there is one host", '1' === $one("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = '$name'"));
}

// ---- three creates of v2 name their object only in the body. The replay asks
// for the object that they made. The first two answer as a new request does.
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (8, 'Multi-Cast', 'x', 'fog')");
$pdo->exec("UPDATE `images` SET `imageEnabled` = '1' WHERE `imageID` = 1");
$pdo->exec(
    'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msClients`, `msInterface`, `msState`, `msNFSGroupID`) '
    . "SELECT 921, 'ours', 51002, 1, 2, 'lo', 1, MIN(`ngID`) FROM `nfsGroups`"
);
$pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`) VALUES (9031, 'f', 1, 8, 1, 921)");
$pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msaID`, `msID`, `tID`) VALUES (9061, 921, 9031)');
foreach (
    [
        'a session PIN' => ['/boot-pins', '{"multicastSessionId":921}', $moved, [], 'multicastSessionId', 'bootPins'],
        'an image PIN' => ['/boot-pins', '{"imageId":1}', null, ['SNAP_HIDE' => 'image:1'], 'imageId', 'bootPins'],
        'a restore' => ['/image-restores', '{"sourceImageId":1,"generation":2}', null, ['SNAP_HIDE' => 'image:1'], 'sourceImageId', 'imageRestore'],
        'a webhook' => [
            '/webhooks', '{"url":"https://192.0.2.50/iac"}',
            ["UPDATE `webhookEndpoints` SET `wepOwnerID` = 3 WHERE `wepURL` LIKE '%/iac'", "UPDATE `webhookEndpoints` SET `wepOwnerID` = 1 WHERE `wepURL` LIKE '%/iac'"],
            [], null, 'webhookEndpoints',
        ],
    ] as $what => list($path, $body, $sql, $env, $field, $table)
) {
    $uri = '/fog/api/v2' . $path;
    $key = "iac-made-$what";
    $made = $send($uri, $body, $key);
    $t->check("$what is made: " . $made['status'], 201 === $made['status']);
    $t->check("$what: the repeat is the same answer", $made['body'] === $send($uri, $body, $key)['body']);
    $rows = $one("SELECT COUNT(*) FROM `$table`");
    $pdo->exec($sql[0] ?? 'DO 1');
    $lost = $send($uri, $body, $key, $env);
    $t->check("$what: a lost object gives no stored answer: " . $lost['status'] . ' ' . $lost['code'], 422 === $lost['status'] && !isset($lost['headers']['idempotent-replayed']));
    if (null === $field) {
        $t->check("$what: the refusal is the one of a changed access", 'idempotency.key_reused' === $lost['code']);
    } else {
        $new = $send($uri, $body, "$key-new", $env);
        $t->check(
            "$what: the refusal is the one of a new request, and names $field: " . $lost['body'] . ' and ' . $new['body'],
            [$field] === array_column((array)(json_decode($lost['body'], true)['errors'] ?? []), 'field')
            && (json_decode($lost['body'], true)['errors'] ?? 1) === (json_decode($new['body'], true)['errors'] ?? 2)
        );
    }
    $pdo->exec($sql[1] ?? 'DO 1');
    $t->check("$what: nothing ran", $rows === $one("SELECT COUNT(*) FROM `$table`"));
    $r = $send($uri, $body, $key);
    $t->check("$what: the object is back, and so is the answer: " . $r['status'], $made['body'] === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''));
    // One read of the replay fails: each in turn. A failed read does not say
    // that the object is hidden, so the answer is never the 422.
    $broken = [];
    for ($skip = 0; $skip < 60; $skip++) {
        $broken[$skip] = $ask($uri, $body, $key, ['SNAP_RACE_MATCH' => '/^\s*SELECT/i', 'SNAP_RACE_SQL' => 'iac broken statement', 'SNAP_RACE_SKIP' => (string)$skip]);
    }
    $unread = 0;
    $answers = $run($broken);
    // The last try breaks nothing, so the loop covered every read.
    $t->check("$what: a replay makes fewer than 60 reads", 201 === $answers[59]['status']);
    foreach ($answers as $skip => $r) {
        $unread += 503 === $r['status'] && 'server.unavailable' === $r['code'] ? 1 : 0;
        $t->check(
            "$what: failed read $skip is not a hidden object: " . $r['status'] . ' ' . $r['body'],
            $r['status'] >= 500 || 401 === $r['status'] || 403 === $r['status']
            || (201 === $r['status'] && $made['body'] === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''))
        );
    }
    $t->check("$what: a failed read is a 503 in $unread cases", $unread > 0);
    $r = $send($uri, $body, $key);
    $t->check("$what: a later repeat gets the stored answer: " . $r['status'], $made['body'] === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''));
    $t->check("$what: the failed reads made nothing", $rows === $one("SELECT COUNT(*) FROM `$table`"));
    $column = ['bootPins' => 'bpID', 'imageRestore' => 'irID', 'webhookEndpoints' => 'wepID'][$table];
    $pdo->exec("DELETE FROM `$table` WHERE `$column` = " . (int)(json_decode($made['body'], true)['id'] ?? 0));
    $r = $send($uri, $body, $key);
    // The body names an image or a session that is still there, so the answer
    // does not say that it is missing.
    $t->check(
        "$what: a deleted object gives no stored answer, and names no other one: " . $r['status'] . ' ' . $r['body'],
        422 === $r['status'] && 'idempotency.key_reused' === $r['code'] && !isset($r['headers']['idempotent-replayed'])
    );
}
// The new host is in no site, so its creator does not see it. The retry of the
// create is honest, and it gets its answer.
$made = $send('/fog/api/v2/hosts', '{"name":"iac-nosite"}', 'iac-nosite');
$id = (int)(json_decode($made['body'], true)['id'] ?? 0);
$t->check('a caller with a site makes a host: ' . $made['status'] . ' ' . $made['body'], 201 === $made['status'] && $id > 0);
$pdo->exec("DELETE FROM `siteHostMembers` WHERE `shmHostID` = $id");
$r = $send('/fog/api/v2/hosts', '{"name":"iac-nosite"}', 'iac-nosite');
$t->check('its repeat is the stored answer: ' . $r['status'] . ' ' . $r['body'], $made['body'] === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''));

// ---- a refusal that changed nothing is not stored: with the access, the same
// key runs.
foreach (['/fog/image/1/verify' => 403, '/fog/api/v1/image/1/verify' => 404] as $uri => $status) {
    $r = $send($uri, '', "iac-later-$status", ['SNAP_HIDE' => 'image:1']);
    $t->check("$uri: a hidden image is a $status: " . $r['body'], $status === $r['status']);
    $r = $send($uri, '', "iac-later-$status");
    $t->check("$uri: later the same key runs: " . $r['status'] . ' ' . $r['body'], $status !== $r['status'] && !isset($r['headers']['idempotent-replayed']));
}
// Another request deletes the new object before the create reads it. The create
// answers 404, but it did change something. The key keeps the 404.
$race = [
    'SNAP_RACE_OWN_CONN' => '1',
    'SNAP_RACE_SQL' => "DELETE FROM `os` WHERE `osName` = 'iac-raced'",
    'SNAP_RACE_MATCH' => '/^SELECT.*`os`.*WHERE.*`osID`/is',
    'SNAP_PERMS' => '*',
];
$raced = null;
for ($skip = 0; $skip < 8 && (null === $raced || 404 !== $raced['status']); $skip++) {
    $pdo->exec("DELETE FROM `apiIdempotencyKeys` WHERE `ikKey` = 'iac-raced'");
    $pdo->exec("DELETE FROM `os` WHERE `osName` = 'iac-raced'");
    $raced = $send('/fog/os', '{"name":"iac-raced"}', 'iac-raced', $race + ['SNAP_RACE_SKIP' => (string)$skip]);
}
$t->check('a create whose object went away is a 404: ' . $raced['status'] . ' ' . $raced['body'], 404 === $raced['status']);
$r = $send('/fog/os', '{"name":"iac-raced"}', 'iac-raced', $all);
$t->check('its repeat is that 404: ' . $r['body'], 404 === $r['status'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''));
$t->check('and it made no second object', '0' === $one("SELECT COUNT(*) FROM `os` WHERE `osName` = 'iac-raced'"));

// ---- a create that fails at each of its statements in turn, or that ends
// there without an answer (#4158). Whatever the first request did, the repeat
// makes no second object. A failure after the commit is what the repeat gets.
// tests/api-idempotency-change-db.test.php asks other routes, at each write.
foreach (['/fog/scheduledtask' => 'hostID', '/fog/api/v2/scheduled-tasks' => 'hostId'] as $uri => $host) {
    foreach (['a failed statement' => 'iac broken statement', 'an end' => 'EXIT'] as $what => $sql) {
        $tries = [];
        for ($skip = 0; $skip < 60; $skip++) {
            $name = "iac-$what-$skip-" . strlen($uri);
            $body = 'hostID' === $host
                ? ['hostID' => 1, 'name' => $name, 'type' => 'S', 'taskTypeID' => 1]
                : ['hostId' => 1, 'name' => $name, 'type' => 'S', 'taskTypeId' => 1];
            $tries[$name] = [$uri, json_encode($body), $name];
        }
        $rows = static function () use ($pdo) {
            return $pdo->query('SELECT `stName`, COUNT(*) FROM `scheduledTasks` GROUP BY `stName`')->fetchAll(\PDO::FETCH_KEY_PAIR);
        };
        $firsts = [];
        foreach ($tries as $name => $try) {
            $env = ['SNAP_RACE_MATCH' => '/./', 'SNAP_RACE_SQL' => $sql, 'SNAP_RACE_SKIP' => (string)count($firsts)];
            $firsts[$name] = $ask($try[0], $try[1], $try[2], $all + $env);
        }
        $firsts = $run($firsts);
        $made = $rows();
        $repeats = [];
        foreach ($tries as $name => $try) {
            $repeats[$name] = $ask($try[0], $try[1], $try[2], $all);
        }
        $repeats = $run($repeats);
        $after = $rows();
        $late = 0;
        foreach ($tries as $name => $try) {
            $first = $firsts[$name];
            $r = $repeats[$name];
            $t->check("$uri: $name makes at most one object: " . $first['status'] . ', then ' . $r['status'] . ' ' . $r['body'], ($after[$name] ?? 0) <= 1);
            $failed = 'EXIT' === $sql ? '' === $first['body'] : $first['status'] >= 500;
            if ($failed && 1 === (int)($made[$name] ?? 0)) {
                $late++;
                $t->check(
                    "$uri: $name gets the failure again, or a 409: " . $r['status'] . ' ' . $r['body'],
                    409 === $r['status'] || ($first['body'] === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''))
                );
            }
        }
        // v2 reads the new object back before its commit, so a failed
        // statement rolls the create back.
        $t->check("$uri: $what came after the commit in $late cases", $late > 0 || ('hostId' === $host && 'EXIT' !== $sql));
    }
}

// ---- a row whose hash has no access answers 422.
$legacy = $pdo->prepare('INSERT INTO `apiIdempotencyKeys` (`ikUserID`, `ikKey`, `ikRequestHash`, `ikStatus`, `ikContentType`, `ikBody`) VALUES (1, ?, ?, 202, ?, ?)');
foreach (
    [
        '/fog/os' => hash('sha256', "POST\n/fog/os\n" . '{"name":"iac-legacy"}'),
        '/fog/api/v1/os' => hash('sha256', "v1\nPOST\n/fog/os\n" . '{"name":"iac-legacy"}'),
    ] as $uri => $hash
) {
    $legacy->execute(["iac-legacy$uri", $hash, 'application/json', IAC_MARKER]);
    $r = $send($uri, '{"name":"iac-legacy"}', "iac-legacy$uri", $all);
    $t->check("$uri: a row whose hash has no access answers 422:" . $r['body'], 422 === $r['status'] && 'idempotency.key_reused' === $r['code']);
    $t->check("$uri: and nothing runs", '0' === $one("SELECT COUNT(*) FROM `os` WHERE `osName` = 'iac-legacy'"));
}

// ---- the Location of a replay on v2. The new image of create-wim-edition is
// not under the path of the action.
$pdo->exec("UPDATE `apiIdempotencyKeys` SET `ikStatus` = 201, `ikBody` = '{\"id\":5}' WHERE `ikKey` IN ('iac-imagewimedition-v2', 'iac-create-v2')");
$r = $send($cases['imagewimedition v2'][0], $cases['imagewimedition v2'][1], 'iac-imagewimedition-v2');
$t->check('a replay of create-wim-edition is a 201: ' . $r['body'], 201 === $r['status'] && '{"id":5}' === $r['body']);
$t->check('and has no Location: ' . ($r['headers']['location'] ?? 'none'), !isset($r['headers']['location']));
$r = $send($cases['create v2'][0], $cases['create v2'][1], 'iac-create-v2');
$t->check('the one of a create has it: ' . ($r['headers']['location'] ?? 'none'), '/fog/api/v2/hosts/5' === ($r['headers']['location'] ?? ''));

// ---- an upload to a storage group that the caller may not see. No key.
foreach (['/fog/storagegroup/%d/uploadsnapinfiles' => 403, '/fog/api/v1/storagegroup/%d/uploadsnapinfiles' => 404] as $uri => $status) {
    $noKey = $ask(sprintf($uri, 1), '', '', ['SNAP_HIDE' => 'storagegroup:1']);
    unset($noKey['env']['HTTP_IDEMPOTENCY_KEY']);
    $r = $run([$noKey])[0];
    $t->check("$uri: a hidden storage group is a $status: " . $r['status'] . ' ' . $r['body'], $status === $r['status']);
    unset($noKey['env']['SNAP_HIDE']);
    $r = $run([$noKey])[0];
    $t->check("$uri: one that is seen is asked for its files: " . $r['status'] . ' ' . $r['body'], 400 === $r['status']);
}

// ---- an access that cannot be read is a 503, and not another access. Each
// setup is one where a failed read gives a wrong answer. The last one deletes
// the sites, so this part is the last.
$pdo->exec('DELETE FROM `sites` WHERE `siteCatchAll` IS NOT NULL');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (903, 'all sites', 1)");
foreach (
    [
        'the catch-all site' => ['INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (903, 1)', '/COUNT.*siteCatchAll` IS NOT NULL.*siteID` IN/s'],
        'the use of sites' => ['DELETE FROM `sites` WHERE `siteCatchAll` IS NULL', '/COUNT.*siteCatchAll` IS NULL/s'],
    ] as $what => list($sql, $match)
) {
    if ('the use of sites' === $what) {
        $pdo->exec('DELETE FROM `siteUserMembers`');
        $pdo->exec('DELETE FROM `siteHostMembers`');
        $pdo->exec('DELETE FROM `siteGroupMembers`');
    }
    $pdo->exec($sql);
    // The name of an os has 30 characters at most.
    $key = "iac $what";
    $body = json_encode(['name' => $key]);
    $made = $send('/fog/os', $body, $key);
    $r = $send('/fog/os', $body, $key, ['SNAP_RACE_MATCH' => $match, 'SNAP_RACE_SQL' => 'iac broken statement']);
    $t->check("$what cannot be read: " . $r['status'] . ' ' . $r['body'], 503 === $r['status'] && 'server.unavailable' === $r['code']);
    $r = $send('/fog/os', $body, $key);
    $t->check("$what is read, and the answer is there: " . $r['body'], $made['body'] === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''));
    $t->check("$what: there is one object", '1' === $one('SELECT COUNT(*) FROM `os` WHERE `osName` = ' . $pdo->quote($key)));
}
$t->finish(' in ' . $timing['n'] . ' requests');
