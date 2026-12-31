<?php
/**
 * On API v2 a malformed request does not tell an object the caller may not see
 * from one that does not exist (#3769), through the REAL router on a REAL
 * database.
 *
 * The operations come from V2Routes::all(), so a new route is covered. Each
 * one with an id in its path is asked for a hidden object and for a missing
 * one. The query, the body, the If-Match and the Idempotency-Key are all bad,
 * so a check that reads one of them before the object answers 400 or 422.
 *
 * An object is hidden in one of two ways, and both are asked:
 *
 * - the boundary of its class: a plugin hides the object itself;
 * - the boundary of what it belongs to: a row on a host of another site, a
 *   webhook of another user, a generation of a hidden image. The rows are the
 *   ones an administrator lists and the limited user does not.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-hidden-is-missing-db.test.php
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

use FOG\Auth\Authorization;
use FOG\Router\V2Entity;
use FOG\Router\V2Name;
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
    echo "SKIP api v2 hidden is missing: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('a hidden object was not compared with a missing one');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-hidden-is-missing');
$t = new FogChecks();
// The work directory of the children, removed at the end.
$iso = cfwIsolate();
mkdir($iso['pki'] . '/secrets', 0700, true);
file_put_contents($iso['pki'] . '/secrets/webhook.key', str_repeat('ab', 32));
$db = cfxBuild();
$pdo = wsafePdo($db);
$one = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};
/** An id no table has. */
const HIM_MISSING = 999999;

// ---- the rows. User 1 is in site 901 with host 1 and group 1.
v2fSeed($pdo);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
$pdo->exec('UPDATE `images` SET `imageOSID` = (SELECT MIN(`osID`) FROM `os`)');
$pdo->exec('DELETE FROM `siteHostMembers`');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'v2 site'), (902, 'other site')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 1), (902, 2)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (901, 1)');
$pdo->exec('UPDATE `webhookEndpoints` SET `wepOwnerID` = IF(`wepID` = 1, 1, 3)');
$pdo->exec("INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpCreatedBy`, `bpExpires`) VALUES (1, 'h1', 'image', 1, 1, '2099-01-01 00:00:00'), (2, 'h2', 'image', 2, 1, '2099-01-01 00:00:00')");
// The list has the pending enrollments only. These two are decided.
$pdo->exec("INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeState`) VALUES (701, 1, 'f1', 'c', 'denied'), (702, 2, 'f2', 'c', 'denied')");
// A host that exists for one maintenance task is in no answer of v2.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostMaintenanceOnly`) VALUES (930, 'temporary', 1)");
// The key of another request. A request with it is a 422 when it is compared.
$pdo->exec("INSERT INTO `apiIdempotencyKeys` (`ikUserID`, `ikKey`, `ikRequestHash`, `ikStatus`, `ikContentType`, `ikBody`, `ikCreated`) VALUES (1, 'him-used', '" . str_repeat('0', 64) . "', 200, 'application/json', '{}', NOW())");
$profileModel = (int)$one('SELECT MIN(`hwmID`) FROM `hardwareModels`');
$profileID = 901;
$revisionID = 902;
$profileContent = json_encode([
    'target' => ['vendor' => 'Fixture', 'model' => 'Model', 'variant' => 'A', 'provider' => 'thinklmi'],
    'desired' => (object)[],
]);
$pdo->prepare('INSERT INTO `hardwareModelBiosProfiles` (`hbpID`, `hbpModelID`, `hbpName`) VALUES (?, ?, ?)')
    ->execute([$profileID, $profileModel, 'Scope profile']);
$pdo->prepare('INSERT INTO `hardwareModelBiosProfileRevisions` (`hbrID`, `hbrProfileID`, `hbrBody`) VALUES (?, ?, ?)')
    ->execute([$revisionID, $profileID, $profileContent]);

// ---- the operations.
$operations = array_filter(V2Routes::all(), static function ($route) {
    return false !== strpos($route['path'], '{id}');
});
$t->check('the operations with an id were found', count($operations) > 200);
$nodes = [];
foreach ($operations as $route) {
    $permission = (string)Authorization::resolveApiPermission($route['route'], $route['class']);
    $nodes[strtok($permission, '.') . '.*'] = true;
}
// A write of a task type needs this too (#4216).
$nodes['tasktype.*'] = true;
$nodes['biosprofile.*'] = true;
// Every permission and no `*`: the site limits this user.
$limited = ['SNAP_PERMS' => implode(',', array_keys($nodes))];

/** A request for $run. A string body goes as it is. */
$ask = static function ($method, $path, $body = null, array $env = []) use ($db, $iso) {
    return [
        'method' => $method,
        'script' => __FILE__,
        'work' => $iso['work'],
        'uri' => '/fog/api/v2' . $path,
        'body' => null === $body || is_string($body) ? (string)$body : json_encode($body),
        'env' => wsafeEnv($db, $env + [
            'CFW_PKI' => $iso['pki'],
            'CFW_BASE' => $iso['base'],
            'FOG_TEST_DSN' => $iso['dsn'],
            'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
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
        $answers[$key]['json'] = json_decode($r['body'], true);
        $answers[$key]['code'] = (string)($answers[$key]['json']['code'] ?? '');
    }

    return $answers;
};
/** What the caller can see of an answer, without the id of the request. */
$seen = static function (array $r) {
    $headers = $r['headers'];
    unset($headers['fog-request-id']);
    foreach (array_keys($headers) as $name) {
        if (false !== strpos($name, 'ratelimit')) {
            $headers[$name] = '';
        }
    }
    ksort($headers);

    return $r['status'] . ' ' . preg_replace('/urn:fog:request:[0-9a-f]{32}/', 'urn:fog:request:ID', $r['body']) . ' ' . json_encode($headers);
};
$path = static function ($route, $id) use ($profileID, $revisionID) {
    return strtr($route['path'], [
        '{id}' => (string)$id,
        '{profileId}' => (string)$profileID,
        '{revisionId}' => (string)$revisionID,
    ]);
};
/** A request with all of it bad. A GET takes no body, so it has none. */
$bad = static function ($route, $id, array $env) use ($ask, $path) {
    return $ask($route['method'], $path($route, $id) . '?x=1', 'GET' === $route['method'] ? null : 'not json', $env + [
        'HTTP_IF_MATCH' => 'no tag',
        'HTTP_IDEMPOTENCY_KEY' => "bad\tkey",
    ]);
};

// ---- the rows the limited user does not see.
$requests = [];
foreach (V2Routes::all() as $route) {
    if ('list' === $route['op']) {
        $requests['all ' . $route['class']] = $ask('GET', $route['path'] . '?limit=100');
        $requests['own ' . $route['class']] = $ask('GET', $route['path'] . '?limit=100', null, $limited + ['SNAP_HIDE' => 'image:1']);
    }
}
// The first use of a hook event writes its name. Two lists that do so at once
// can refuse each other on MariaDB 11.6.2 and later, so these two run alone.
foreach (['all image', 'own image'] as $key) {
    $run([$requests[$key]]);
}
$lists = $run($requests);
$ids = static function ($r) {
    return array_map('intval', array_column((array)($r['json']['data'] ?? []), 'id'));
};
$exists = ['bootpin' => 1, 'agentenrollment' => 1, 'hardwaremodel' => $profileModel];
$hidden = ['bootpin' => [1], 'agentenrollment' => [702]];
foreach ($lists as $key => $r) {
    list($who, $class) = explode(' ', $key);
    $t->check("$key: the list answers: " . $r['body'], 200 === $r['status']);
    if ('all' !== $who) {
        continue;
    }
    $all = $ids($r);
    $exists[$class] = $exists[$class] ?? ($all[0] ?? 0);
    $gone = array_values(array_diff($all, $ids($lists['own ' . $class])));
    if (count($gone) && 'image' !== $class) {
        $hidden[$class][] = $gone[0];
    }
}
// A class whose boundary is one of its owner, and not of the class.
foreach (
    [
        'inventory', 'macaddressassociation', 'printerassociation', 'scheduledtask', 'task', 'multicastsession',
        'history', 'site', 'webhookendpoint', 'webhookdelivery', 'webhookattempt', 'webhookevent',
        'imagearchive', 'imagerestore', 'imageverification', 'agentenrollment',
    ] as $class
) {
    $t->check("a row of $class is hidden from the limited user", count($hidden[$class] ?? []) > ('agentenrollment' === $class ? 1 : 0));
}

// ---- every operation: hidden and missing are one answer.
$requests = [];
foreach ($operations as $i => $route) {
    $class = $route['class'];
    $label = $route['method'] . ' ' . $route['path'];
    $t->check("$label: a row of $class exists", ($exists[$class] ?? 0) > 0);
    $requests["$i missing"] = $bad($route, HIM_MISSING, $limited);
    $requests["$i hidden"] = $bad($route, $exists[$class], $limited + ['SNAP_HIDE' => $class . ':' . $exists[$class]]);
    // The key is well formed, and in use by another request. The body is JSON
    // with a field nobody knows.
    $requests["$i administrator"] = $ask(
        $route['method'],
        $path($route, HIM_MISSING),
        'GET' === $route['method'] ? null : ['noSuchField' => 1],
        ['HTTP_IDEMPOTENCY_KEY' => 'him-used']
    );
    foreach ($hidden[$class] ?? [] as $id) {
        $requests["$i row $id"] = $bad($route, $id, $limited + ['SNAP_HIDE' => 'image:1']);
    }
}
$answers = $run($requests);
foreach ($answers as $key => $r) {
    list($i, $who) = explode(' ', $key, 2);
    $label = $operations[$i]['method'] . ' ' . $operations[$i]['path'];
    $missing = $answers["$i missing"];
    if ('missing' === $who) {
        $t->check("$label: a missing one is a 404: " . $r['status'] . ' ' . $r['body'], 404 === $r['status'] && '.not_found' === substr($r['code'], -10) && 'route.not_found' !== $r['code']);
        continue;
    }
    $t->check("$label: $who answers as a missing one: " . $seen($r) . ' is not ' . $seen($missing), $seen($r) === $seen($missing));
}

// Model profiles are shared across sites. The same site-scoped principal can
// read the revision but cannot modify the shared profile even with its edit grant.
$resource = "/hardware-models/$profileModel/bios-profiles/$profileID";
$scopeAnswers = $run([
    'read' => $ask('GET', "$resource/revisions/$revisionID", null, $limited),
    'rename' => $ask('PATCH', $resource, ['name' => 'Cross-site rename'], $limited),
    'revision' => $ask('POST', "$resource/revisions", [
        'name' => 'Scope profile', 'expectedRevision' => $revisionID, 'provider' => 'thinklmi',
        'observation' => 1, 'default' => false, 'desired' => [],
    ], $limited),
    'delete' => $ask('DELETE', $resource, null, $limited),
]);
$t->check('the visible BIOS revision reads through its real resource path',
    200 === $scopeAnswers['read']['status'] && $revisionID === ($scopeAnswers['read']['json']['revision'] ?? null));
foreach (['rename', 'revision', 'delete'] as $operation) {
    $t->check("a site-scoped editor cannot $operation a shared BIOS profile", 403 === $scopeAnswers[$operation]['status']);
}

// ---- the document says so.
$doc = $run([$ask('GET', '/openapi')])[0]['json'];
foreach ($operations as $route) {
    $t->check(
        $route['method'] . ' ' . $route['path'] . ': the document lists the 404',
        isset($doc['paths'][$route['path']][strtolower($route['method'])]['responses']['404'])
    );
}

// ---- one bad thing at a time. Image 2 is there, image 1 is hidden.
$preview = '/images/{id}/actions/preview-engine';
$hide = $limited + ['SNAP_HIDE' => 'image:1'];
$cases = [
    'a field for preview-engine' => ['POST', $preview, ['x' => 1], [], 422, 'validation.unknown_field'],
    'a list for preview-engine' => ['POST', $preview, [1], [], 400, 'request.body_not_object'],
    'a field for read-wim' => ['POST', '/images/{id}/actions/read-wim', ['x' => 1], [], 422, 'validation.unknown_field'],
    'an unknown parameter' => ['GET', '/images/{id}?x=1', null, [], 422, 'validation.unknown_field'],
    'a body that is not JSON' => ['PUT', '/images/{id}', '{', [], 400, 'request.body_not_object'],
    'an unknown field' => ['PATCH', '/images/{id}', ['x' => 1], [], 422, 'validation.unknown_field'],
    'a malformed If-Match' => ['PATCH', '/images/{id}', ['name' => 'x'], ['HTTP_IF_MATCH' => 'no tag'], 412, 'request.precondition_failed'],
    'a malformed Idempotency-Key' => ['POST', $preview, null, ['HTTP_IDEMPOTENCY_KEY' => "bad\tkey"], 400, 'idempotency.key_invalid'],
    'the key of another request' => ['POST', $preview, null, ['HTTP_IDEMPOTENCY_KEY' => 'him-used'], 422, 'idempotency.key_reused'],
];
$requests = [];
foreach ($cases as $what => list($method, $uri, $body, $env)) {
    foreach (['hidden' => 1, 'missing' => HIM_MISSING, 'there' => 2] as $which => $id) {
        $requests["$which $what"] = $ask($method, str_replace('{id}', (string)$id, $uri), $body, $env + $hide);
    }
}
$answers = $run($requests);
foreach ($cases as $what => list(, , , , $status, $code)) {
    $r = $answers["missing $what"];
    $t->check("$what, missing: " . $r['body'], 404 === $r['status'] && 'image.not_found' === $r['code']);
    $t->check("$what, hidden: " . $answers["hidden $what"]['body'], $seen($answers["hidden $what"]) === $seen($r));
    $r = $answers["there $what"];
    $t->check("$what, on an image that is there, is still $status $code: " . $r['status'] . ' ' . $r['body'], $status === $r['status'] && $code === $r['code']);
}

// ---- who asks, and the rows with a rule of their own.
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)')
    ->execute(['narrow', hash('sha256', 'fog_him_narrow'), '["host.view"]']);
$narrow = ['HTTP_AUTHORIZATION' => 'Bearer fog_him_narrow'];
$noImage = ['SNAP_PERMS' => 'host.view'];
$deny = '/agent-enrollments/%d/actions/deny';
$r = $run([
    'id 0' => $ask('GET', '/images/0?x=1'),
    'id 0 of an action' => $ask('POST', '/images/0/actions/preview-engine', ['x' => 1]),
    'token hidden' => $ask('POST', '/images/1/actions/preview-engine', ['x' => 1], $narrow + ['SNAP_HIDE' => 'image:1']),
    'token missing' => $ask('POST', '/images/999999/actions/preview-engine', ['x' => 1], $narrow),
    'user hidden' => $ask('GET', '/images/1?x=1', null, $noImage + ['SNAP_HIDE' => 'image:1']),
    'user missing' => $ask('GET', '/images/999999?x=1', null, $noImage),
    'temporary' => $ask('PATCH', '/hosts/930', ['x' => 1]),
    'no host' => $ask('PATCH', '/hosts/999999', ['x' => 1]),
    'decided' => $ask('POST', sprintf($deny, 701), null, $limited),
    'decided and bad' => $ask('POST', sprintf($deny, 701), ['x' => 1], $limited),
    'decided and hidden' => $ask('POST', sprintf($deny, 702), null, $limited),
    'no enrollment' => $ask('POST', sprintf($deny, HIM_MISSING), null, $limited),
]);
foreach (['id 0', 'id 0 of an action'] as $what) {
    $t->check("$what is no path: " . $r[$what]['body'], 404 === $r[$what]['status'] && 'route.not_found' === $r[$what]['code']);
}
foreach (['token', 'user'] as $who) {
    $t->check("a $who without the permission is a 403: " . $r["$who missing"]['body'], 403 === $r["$who missing"]['status'] && 'auth.forbidden' === $r["$who missing"]['code']);
    $t->check("and the same 403 for a hidden one: " . $r["$who hidden"]['body'], $seen($r["$who hidden"]) === $seen($r["$who missing"]));
}
$t->check('a temporary maintenance host reads as a missing one: ' . $r['temporary']['body'], 404 === $r['temporary']['status'] && $seen($r['temporary']) === $seen($r['no host']));
$t->check('a decided enrollment is still a 409: ' . $r['decided']['body'], 409 === $r['decided']['status']);
$t->check('and a bad request for it a 422: ' . $r['decided and bad']['body'], 422 === $r['decided and bad']['status']);
$t->check('one of a hidden host is a missing one: ' . $r['decided and hidden']['body'], 404 === $r['decided and hidden']['status'] && $seen($r['decided and hidden']) === $seen($r['no enrollment']));

// ---- a field or a list that names an object: hidden and missing are one
// answer, also for a plugin that answers OBJECT_SCOPE_CHECK only (#4165). For
// such a plugin, that covers some classes only: v2 is frozen.
$requests = [];
$fieldsSeen = [];
$classOf = static function (array $parent) {
    return FogTestHarness::callStatic('V2Entity', '_classOf', [$parent[0]]);
};
foreach (V2Routes::all() as $route) {
    $class = $route['class'];
    $names = [];
    if (in_array($route['op'], ['create', 'patch'], true)) {
        foreach (V2Entity::fields($class) as $name => $field) {
            if (null !== $field['parent'] && V2Entity::READ_ONLY !== $field['mode']
                && !('patch' === $route['op'] && V2Entity::CREATE_ONLY === $field['mode'])
            ) {
                $names[$name] = [$classOf($field['parent']), false];
            }
        }
        foreach (V2Entity::relations($class) as $name => $relation) {
            $value = V2Entity::fields($relation['class'])[V2Name::field($relation['value'])];
            if (null !== $value['parent'] && V2Entity::READ_ONLY !== ($relation['mode'] ?? '')) {
                $names[$name] = [$classOf($value['parent']), true];
            }
        }
    } elseif ('startTask' === $route['op']) {
        $names = ['taskTypeId' => ['tasktype', false]] + ('group' === $class ? ['imageId' => ['image', false]] : []);
    }
    $row = (array)($lists["own $class"]['json']['data'][0] ?? []);
    foreach ($names as $name => list($parent, $isList)) {
        // Not the one that the object has: that is no change. Nor the object.
        $had = array_map('intval', (array)($row[$name] ?? []));
        if ($parent === $class) {
            $had[] = (int)($row['id'] ?? 0);
        }
        // v2 accepted a hidden one of every other class before it was frozen.
        $isRefused = in_array($parent, ['host', 'group', 'user', 'usergroup', 'task', 'image'], true)
            || ('storageGroupIds' === $name && in_array($class, ['image', 'snapin'], true));
        // One that the sites of the user hide is refused anyway.
        $id = array_values(array_diff($ids($lists[($isRefused ? 'all ' : 'own ') . $parent] ?? []), $had))[0] ?? 0;
        if ($id < 1 || (false !== strpos($route['path'], '{id}') && !isset($row['id']))) {
            continue;
        }
        $key = $route['method'] . ' ' . $route['path'] . ' ' . $name;
        $fieldsSeen[$key] = [$id, $isRefused];
        foreach (['hidden' => $id, 'missing' => HIM_MISSING] as $which => $sent) {
            $requests["$which $key"] = $ask(
                $route['method'],
                $path($route, $row['id'] ?? 0),
                [$name => $isList ? [$sent] : $sent],
                $limited + ['SNAP_HIDE_OBJECT' => "$parent:$id"]
            );
        }
    }
}
$t->check('the fields that name an object were found: ' . count($fieldsSeen), count($fieldsSeen) > 40);
$t->check('a storage group of an image is one of them', isset($fieldsSeen['PATCH /images/{id} storageGroupIds']));
$t->check('fields that keep a hidden object are there too', isset($fieldsSeen['PATCH /storage-nodes/{id} storageGroupId'], $fieldsSeen['POST /hosts snapinIds']));
$answers = $run($requests);
foreach ($fieldsSeen as $key => list($id, $isRefused)) {
    $name = substr($key, strrpos($key, ' ') + 1);
    $errors = [];
    foreach (['hidden' => $id, 'missing' => HIM_MISSING] as $which => $sent) {
        foreach ((array)($answers["$which $key"]['json']['errors'] ?? []) as $error) {
            if ($name === $error['field']) {
                $errors[$which] = str_replace('id ' . $sent . '.', 'id N.', json_encode($error));
            }
        }
    }
    $t->check("$key: a missing one is refused: " . $answers["missing $key"]['body'], 422 === $answers["missing $key"]['status'] && isset($errors['missing']));
    if (!$isRefused) {
        $t->check("$key: a hidden one ($id) is still accepted: " . substr($answers["hidden $key"]['body'], 0, 300), !isset($errors['hidden']));
        continue;
    }
    $t->check("$key: a hidden one ($id) answers as a missing one: " . substr($answers["hidden $key"]['body'], 0, 300), 422 === $answers["hidden $key"]['status'] && ($errors['hidden'] ?? '') === ($errors['missing'] ?? null));
}

// ---- a repeat, when the object is gone since.
$send = static function ($request) use ($run) {
    return $run([$request])[0];
};
$again = $ask('POST', '/webhooks/1/actions/test', null, $limited + ['HTTP_IDEMPOTENCY_KEY' => 'him-test']);
$first = $send($again);
$t->check('a test is accepted: ' . $first['body'], 202 === $first['status']);
$pdo->exec('DELETE FROM `webhookDeliveries` WHERE `wdlEndpointID` = 1');
$pdo->exec('DELETE FROM `webhookEndpoints` WHERE `wepID` = 1');
$r = $send($again);
$t->check('a repeat still gets its answer: ' . $r['body'], 202 === $r['status'] && $first['body'] === $r['body'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''));
$r = $send($ask('POST', '/webhooks/1/actions/test', null, $limited + ['HTTP_IDEMPOTENCY_KEY' => 'him-other']));
$t->check('another key does not: ' . $r['body'], 404 === $r['status'] && 'webhook.not_found' === $r['code']);
$t->check('and the 404 took no key', '0' === (string)$one("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = 'him-other'"));
$pdo->exec("UPDATE `apiIdempotencyKeys` SET `ikCreated` = NOW() - INTERVAL 25 HOUR WHERE `ikKey` = 'him-test'");
$r = $send($again);
$t->check('nor does the key after its 24 hours: ' . $r['body'], 404 === $r['status'] && 'webhook.not_found' === $r['code']);

// ---- two at once: the object goes away between the check and the work. The
// check reads the row two times, so the third read is the one of the work.
foreach (['GET' => null, 'PATCH' => ['manufacturer' => 'x']] as $method => $body) {
    $pdo->exec("INSERT IGNORE INTO `oui` (`ouiID`, `ouiMACPrefix`, `ouiMan`) VALUES (940, '00:00:94', 'raced')");
    $r = $send($ask($method, '/ouis/940', $body, [
        'SNAP_RACE_OWN_CONN' => '1',
        'SNAP_RACE_SQL' => 'DELETE FROM `oui` WHERE `ouiID` = 940',
        'SNAP_RACE_MATCH' => '/FROM\s+`oui`/i',
        'SNAP_RACE_SKIP' => '2',
    ]));
    $t->check("$method of an object that goes away is a 404: " . $r['body'], 404 === $r['status'] && 'oui.not_found' === $r['code']);
    $t->check('and it went away', '0' === (string)$one('SELECT COUNT(*) FROM `oui` WHERE `ouiID` = 940'));
}

// ---- a read that fails says nothing about the object.
$pdo->exec('RENAME TABLE `images` TO `himAway`');
$r = $run([
    'an administrator' => $ask('GET', '/images/1?x=1'),
    'an administrator, for a missing one' => $ask('POST', '/images/999999/actions/preview-engine', ['x' => 1]),
    'the limited user' => $ask('GET', '/images/1?x=1', null, $limited),
    'narrow' => $ask('GET', '/images/1?x=1', null, $narrow),
]);
$pdo->exec('RENAME TABLE `himAway` TO `images`');
$t->check('the permission is checked before the object is read: ' . $r['narrow']['body'], 403 === $r['narrow']['status']);
unset($r['narrow']);
// The second read of the row fails, which is the one of the object. An object
// that was not read names no host, so no check could refuse it.
$own = (int)$one('SELECT MIN(`hmID`) FROM `hostMAC` WHERE `hmHostID` = 1');
$r['the limited user, for a row on an own host'] = $send($ask('GET', "/mac-address-associations/$own?x=1", null, $limited + [
    'SNAP_RACE_SQL' => 'SELECT `himNoColumn` FROM `hostMAC`',
    'SNAP_RACE_MATCH' => '/FROM\s+`hostMAC`/i',
    'SNAP_RACE_SKIP' => '1',
]));
foreach ($r as $who => $answer) {
    $t->check("$who gets a 500 when the read fails: " . $answer['status'] . ' ' . $answer['body'], 500 === $answer['status'] && 'server.database' === $answer['code']);
}
// Nor does a boundary that cannot be read: hidden and missing are still one.
$r = $send($ask('GET', "/mac-address-associations/$own?x=1", null, $limited));
$t->check('a bad request for a row on an own host is a 422: ' . $r['body'], 422 === $r['status']);
foreach (
    [
        'siteHostMembers' => ['macaddressassociation', 'inventory', 'multicastsession', 'history'],
        'tasks' => ['multicastsession', 'nodefailure'],
        'snapinJobs' => ['snapintask'],
        'webhookDeliveries' => ['webhookattempt', 'webhookevent'],
    ] as $table => $classes
) {
    $requests = [];
    foreach ($operations as $i => $route) {
        if ('get' === $route['op'] && in_array($route['class'], $classes, true)) {
            $requests[$route['class'] . ' hidden'] = $bad($route, $hidden[$route['class']][0] ?? 0, $limited);
            $requests[$route['class'] . ' missing'] = $bad($route, HIM_MISSING, $limited);
        }
    }
    $t->check("the requests for $table were made", 2 * count($classes) === count($requests));
    $pdo->exec("RENAME TABLE `$table` TO `himAway`");
    $r = $run($requests);
    $pdo->exec("RENAME TABLE `himAway` TO `$table`");
    foreach ($classes as $class) {
        $t->check(
            "a hidden $class is a missing one when $table cannot be read: " . $r["$class hidden"]['body'],
            $r["$class hidden"]['status'] >= 404 && $seen($r["$class hidden"]) === $seen($r["$class missing"])
        );
    }
}
$t->finish(' in ' . $timing['n'] . ' requests');
