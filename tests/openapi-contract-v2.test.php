<?php
/**
 * The v2 responses match the v2 OpenAPI document, through the REAL router on
 * a REAL database (ADR 0050).
 *
 * The document is the one the server answers at /api/v2/openapi. Every
 * operation in it is walked to a success, or named in V2W_REFUSED with a
 * reason, so a new route cannot ship without a check. For each class:
 *
 * - the list, its next page and the way back; each row holds every field the
 *   document names, and equals the answer of the single GET;
 * - If-None-Match answers 304;
 * - PUT of the object as it was read changes nothing;
 * - PATCH with a stale If-Match answers 412, and with an unknown field 422;
 * - the `etag` field of the body is the ETag header. A PUT and a PATCH with it
 *   in If-Match pass, and the same tag made weak answers 412;
 * - DELETE, then 404, then POST of the same values.
 *
 * Every operation that can carry a body and has none in the document refuses
 * one, after the check of the permission.
 *
 * A task start and each cancel run on their own with a task type that needs no
 * image.
 *
 * The isolation and the fixture are the ones the v1 walk uses.
 *
 * Needs FOG_TEST_DSN, php-cgi and opis/json-schema in the root vendor/
 * (composer install at the repo root). CI fails, not skips, when the library
 * is missing.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/openapi-contract-v2.test.php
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

require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';
require_once __DIR__ . '/lib/v2-http-stub.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    if ('' !== (string)getenv('CFW_PKI')) {
        define('FOG_PKI_DIR', (string)getenv('CFW_PKI'));
    }
    if ('' !== (string)getenv('CFW_BASE')) {
        define('FOG_BASE_DIR', (string)getenv('CFW_BASE'));
    }
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP openapi contract v2: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v2 contract walk did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}
$validator = openapi_contract_loader();
if (null === $validator) {
    echo (getenv('CI') ? 'FAIL' : 'SKIP') . " openapi contract v2: opis/json-schema is missing (composer install at the repo root)\n";
    exit(getenv('CI') ? 1 : 0);
}

/**
 * Operations that never answer a success in this rig, and why. An entry that
 * does succeed fails, until it is removed.
 */
const V2W_REFUSED = [
    'DELETE /host-directories/{id}' => 'The only rows are the fixture\'s, and each host has a directory operation (409).',
    'POST /storage-groups/{id}/snapin-files' => 'The files go to a storage node over SFTP, and this rig has none. The refusals are walked, and tests/api-duplicate-routes-db.test.php sends a file.',
    'POST /agent-enrollments/{id}/actions/approve' => 'The fixture has no request that an agent signed. The 409 of one with no host is walked, and tests/api-v2-secrets.test.php approves one.',
    'POST /images/{id}/actions/read-wim' => 'The file is on a storage node, and this rig has none. The 409 of a Partclone image is walked, and tests/wim-import-db.test.php reads a file.',
    'POST /images/{id}/actions/import-wim' => 'As read-wim.',
    'POST /images/{id}/actions/create-wim-edition' => 'As read-wim. tests/wim-edition-routes.test.php creates one.',
    'POST /images/{id}/actions/change-engine' => 'No enabled node of this rig can be checked, so the change is a 409.',
    'POST /images/{id}/actions/retry-engine-change' => 'No job is there in this rig, so the answer is a 409.',
    'POST /images/{id}/actions/cancel-engine-change' => 'No job is there in this rig, so the answer is a 409.',
    'POST /images/{id}/actions/move-to-pool' => 'No storage node of this rig has two storage pools. tests/image-move-routes-db.test.php starts a move.',
    'POST /images/{id}/actions/retry-pool-move' => 'No move is there in this rig, so the answer is a 409.',
    'POST /images/{id}/actions/cancel-pool-move' => 'No move is there in this rig, so the answer is a 409.',
    'POST /plugins/{id}/actions/install' =>'A plugin installs its code from disk, and the repo ships no plugin (ADR 0009). The 409 of a plugin with no code is walked.',
];
/**
 * A delete that a service finishes later: the object stays, with this state.
 */
const V2W_LATER = ['/image-generations' => 'deleting'];
/**
 * Fields the model rewrites on a save, so a write does not read back as sent.
 */
const V2W_REWRITES = [
    '/hardware-manufacturer-aliases' => ['alias' => 'Stored in upper case, with its spaces trimmed.'],
];
/**
 * Values for the fields a create needs and no answer holds.
 */
const V2W_WRITE_ONLY = [
    '/storage-nodes' => ['pass' => 'walk-Node-1'],
    // The last setting is a secret one, so its value reads null. The delete
    // keeps the row, so the create needs a name of its own.
    '/settings' => ['name' => 'WALK_SETTING', 'value' => 'walk'],
    '/users' => ['password' => 'walk-User-Password-1'],
    // Not write-only, but the fixture has no value a create takes: a token
    // that ends in the future, and an address.
    '/agent-tokens' => ['expiresTime' => '2099-01-01T00:00:00Z'],
    '/webhooks' => ['url' => 'https://192.0.2.50/hook'],
];

FogTestHarness::boot('openapi-contract-v2');
/**
 * An empty array that closures share.
 *
 * @return \ArrayObject<array-key, mixed>
 */
function v2wShared()
{
    return new \ArrayObject();
}

$t = new FogChecks();
$iso = cfwIsolate();
if (!$iso['isolated'] && getenv('CI')) {
    $t->check('CI isolates the requests: ' . $iso['why'] . '. ' . $iso['fix'], false);
    $t->finish();
}
// The webhook signing key: a key file this run owns.
mkdir($iso['pki'] . '/secrets', 0700, true);
file_put_contents($iso['pki'] . '/secrets/webhook.key', str_repeat('ab', 32));
$db = cfxBuild();
$pdo = wsafePdo($db);
$canaries = cfxCanaries($pdo);
// The first image has no operating system. The edit service reads such an
// image as missing on every version, so give it one.
$pdo->exec('UPDATE `images` SET `imageOSID` = (SELECT MIN(`osID`) FROM `os`) WHERE `imageOSID` IS NULL');
v2fSeed($pdo);
cfxCaptureFacts($pdo);
$biosTarget = ['vendor' => 'Fixture', 'model' => 'Model', 'variant' => 'A', 'firmware' => 'V2', 'provider' => 'thinklmi'];
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 1 WHERE `hostID` = 1');
$pdo->prepare(
    'INSERT INTO `biosProfileObservations` (`bpoTaskID`, `bpoHostID`, `bpoModelID`, `bpoObserved`, `bpoBody`) VALUES (900001, 1, 1, ?, ?)'
)->execute([time(), json_encode(['thinklmi' => ['target' => $biosTarget, 'settings' => [[
    'provider' => 'thinklmi', 'id' => 'Beep', 'label' => 'Beep', 'type' => 'enumeration',
    'access' => 'read-only', 'choices' => ['On', 'Off'], 'current' => 'On',
    'min' => null, 'max' => null, 'step' => null, 'minLength' => null, 'maxLength' => null,
]]]])]);
$biosTaskID = (int)$pdo->query('SELECT MIN(`taskID`) FROM `tasks`')->fetchColumn();
$pdo->prepare('INSERT INTO `biosProfileTasks` (`bptTaskID`, `bptModelID`, `bptResult`) VALUES (?, 1, ?)')
    ->execute([$biosTaskID, json_encode(['revision' => 0, 'status' => 'observed', 'settings' => (object)[], 'observedTargets' => [$biosTarget]])]);
// No class of v1 has the PINs, so the fixture seeds none. $bodyless needs one.
$pdo->exec("INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpCreatedBy`, `bpExpires`) VALUES (1, 'walk', 'image', 1, 1, '2099-01-01 00:00:00')");
$pdo->prepare('INSERT INTO `peerExportIdentity` VALUES (1, ?)')->execute([bin2hex(random_bytes(16))]);
$pdo->exec("UPDATE `hosts` SET `hostExportOrigin` = 'local'");
$pdo->exec("UPDATE `groups` SET `groupExportOrigin` = 'local'");
// GitHub and the storage node of the live lists: a stub, and one whose node
// does not answer.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsExternal` = '0'");
$http = $iso['work'] . '/http.json';
$down = $iso['work'] . '/http-down.json';
$answers = [
    'online' => true,
    'github' => [200, v2fReleases()],
    'node' => [200, json_encode(['/var/log/fog/a.log', '/var/log/fog/b.log', '/var/log/httpd/c.log', '/var/log/nginx/d.log'])],
];
file_put_contents($http, json_encode($answers));
file_put_contents($down, json_encode(['online' => false] + $answers));
$timing = ['n' => 0, 'ms' => 0.0];
$findings = [];
// Objects, so the closures below share them.
$walked = v2wShared();
$doc = v2wShared();
$defsId = '';

/** One request, checked against the document. */
$send = static function ($method, $template, $id = 0, $query = '', $body = null, array $headers = [], array $ids = []) use ($db, $iso, $validator, $canaries, &$findings, $walked, $doc, &$defsId, $http, $down) {
    // Only the live lists get the stub: it answers that every node is online.
    if (1 === preg_match('#^/(available-|storage-nodes/\{id\}/log-files)#', $template)) {
        $headers += ['V2F_HTTP' => $http];
    }
    $r = yield [
        'method' => $method,
        'script' => __FILE__,
        'work' => $iso['work'],
        'uri' => '/fog/api/v2' . strtr($template, $ids + ['{id}' => (string)$id, '{profileId}' => '1', '{revisionId}' => '1']) . $query,
        'body' => null === $body ? '' : json_encode($body),
        'env' => wsafeEnv($db, $headers + [
            'CFW_PKI' => $iso['pki'],
            'CFW_BASE' => $iso['base'],
            'CFW_SYSNET' => $iso['sysnet'],
            'FOG_TEST_DSN' => $iso['dsn'],
            'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
            'HTTPS' => 'on',
        ]),
    ];
    $key = $method . ' ' . $template;
    $status = (string)$r['status'];
    $find = static function ($text) use (&$findings, $key, $status) {
        $findings[$key . ' [' . $status . '] ' . preg_replace('#/data/\d+#', '/data/N', $text)] = true;
    };
    $r['json'] = json_decode($r['body'], false);
    $r['array'] = json_decode($r['body'], true);
    if ('stable' !== ($r['headers']['fog-api-stability'] ?? '')) {
        $find('no FOG-API-Stability header');
    }
    if (1 !== preg_match('/^[0-9a-f]{32}$/', (string)($r['headers']['fog-request-id'] ?? ''))) {
        $find('no FOG-Request-Id header');
    }
    // A node that does not answer is the one 503 the walk asks for.
    if ((int)$status >= 500 && $down !== ($headers['V2F_HTTP'] ?? '')) {
        $find('a server error: ' . substr(preg_replace('/\s+/', ' ', $r['log']), 0, 400));
    }
    if (preg_match_all('/PHP (?:Warning|Notice|Deprecated):[^\n]*/', $r['log'], $logged) > 0) {
        $find('the log has ' . substr($logged[0][0], 0, 200));
    }
    foreach ($canaries as $value => $source) {
        if (false !== strpos($r['body'] . $r['log'], (string)$value)) {
            $find('the answer or the log carries the secret of ' . $source);
        }
    }
    if (!count($doc)) {
        return $r;
    }
    $response = $doc['paths'][$template][strtolower($method)]['responses'][$status] ?? null;
    if (null === $response) {
        $find('the document does not name this status: ' . substr($r['body'], 0, 300));

        return $r;
    }
    $walked[$key] = ($walked[$key] ?? []) + [$status => true];
    $content = $response['content'] ?? [];
    if (!$content) {
        if ('' !== $r['body']) {
            $find('a body where the document names none');
        }

        return $r;
    }
    $type = (string)strtok((string)($r['headers']['content-type'] ?? ''), ';');
    if (!isset($content[$type])) {
        $find('the content type is ' . $type);

        return $r;
    }
    $unused = [];
    $schema = openapi_contract_convert($content[$type]['schema'], false, $unused, false, true);
    foreach (openapi_contract_validate($validator, $r['json'], $schema, $defsId) as $problem) {
        $find($problem);
    }
    if ((int)$status >= 400 && is_object($r['json']) && property_exists($r['json'], 'error')) {
        $find('the problem has the v1 `error` key');
    }

    return $r;
};

// ---- the document, as a client gets it.
$load = (static function () use ($send, $validator, $doc, &$defsId, $t) {
    $r = yield from $send('GET', '/openapi');
    $doc->exchangeArray((array)$r['array']);
    $t->check('the document is served (' . $r['status'] . ')', 200 === $r['status'] && isset($doc['paths']));
    // An answer schema is open to a client, and closed here: a field that the
    // document does not name is a finding.
    $defsId = openapi_contract_register($validator, openapi_contract_defs($doc->getArrayCopy(), true));
    // The first tag of an install makes its key. One request does it here, so
    // the parallel ones below do not each make their own.
    foreach ($doc['paths'] as $template => $item) {
        if ('/{id}' === substr($template, -5)) {
            yield from $send('GET', $template, 1);
            break;
        }
    }
})();
cfwRun([$load], 1, $timing);
if (!isset($doc['paths'])) {
    $t->finish();
}
$t->check('it is OpenAPI 3.1', 0 === strpos((string)$doc['openapi'], '3.1.'));
$t->check('it says stable', 'stable' === ($doc['info']['x-fog-stability'] ?? ''));

/** The names a schema has, sorted. */
$names = static function ($schema) use ($doc) {
    $names = array_keys((array)($doc['components']['schemas'][$schema]['properties'] ?? []));
    sort($names);

    return $names;
};
$note = static function ($text) use (&$findings) {
    $findings[$text] = true;
};
$valid = static function ($value, $schema) use ($validator, &$defsId) {
    return openapi_contract_validate(
        $validator,
        json_decode((string)json_encode($value), false),
        ['$ref' => '#/$defs/' . $schema],
        $defsId
    );
};

/** The reads. They run side by side, so nothing in them may write. */
$reads = static function ($base, $class) use ($send, $names, $note, $doc) {
    $one = $base . '/{id}';
    $page = yield from $send('GET', $base, 0, '?limit=2');
    if (200 !== $page['status']) {
        return;
    }
    $rows = $page['array']['data'];
    if (count($rows) < 2 || $page['array']['page']['total'] < 3) {
        $note("$base: the fixture has too few rows to walk a page");

        return;
    }
    // The next page, then back, by the links a client follows.
    $query = strstr((string)$page['array']['links']['next'], '?');
    $next = yield from $send('GET', $base, 0, (string)$query);
    $back = yield from $send('GET', $base, 0, (string)strstr((string)$next['array']['links']['prev'], '?'));
    if ($next['array']['data'][0]['id'] <= $rows[1]['id'] || $back['array']['data'] !== $rows) {
        $note("$base: the next page and the way back do not meet");
    }
    // v2 answers data. The web page makes the markup.
    foreach (array_merge($rows, $next['array']['data']) as $any) {
        foreach ($any as $field => $value) {
            if (1 === preg_match('/<[a-z!\\/]|&(#\w+|[a-z]+);/i', (string)json_encode($value, JSON_UNESCAPED_SLASHES))) {
                $note("$base: $field is markup: " . json_encode($value, JSON_UNESCAPED_SLASHES));
            }
        }
    }
    $row = $rows[0];
    $have = array_keys($row);
    sort($have);
    if ($have !== $names($class)) {
        $note("$base: a row does not hold every field: " . implode(',', array_merge(array_diff($names($class), $have), array_diff($have, $names($class)))));
    }
    $id = $row['id'];
    yield from $send('GET', $base, 0, '?start=1');
    if (!isset($doc['paths'][$one]['get'])) {
        // v1 has a list only, so v2 has too.
        $some = yield from $send('GET', $base, 0, '?fields=id&limit=1');
        if ([['id' => $id]] !== $some['array']['data']) {
            $note("$base: fields=id answered more");
        }

        return;
    }
    $get = yield from $send('GET', $one, $id);
    if ($get['array'] !== $row) {
        $note("$one: the object is not the row of the list");
    }
    $tag = (string)($get['headers']['etag'] ?? '');
    $same = yield from $send('GET', $one, $id, '', null, ['HTTP_IF_NONE_MATCH' => $tag]);
    if ('' === $tag || 304 !== $same['status']) {
        $note("$one: If-None-Match answered " . $same['status']);
    }
    if ($tag !== ($get['array']['etag'] ?? null)) {
        $note("$one: the etag field is not the ETag header");
    }
    $some = yield from $send('GET', $one, $id, '?fields=id');
    if (['id' => $id] !== $some['array']) {
        $note("$one: fields=id answered more");
    }
    yield from $send('GET', $one, 999999);
};
/** The writes that keep the row. */
$keeps = static function ($base, $class, array $verbs) use ($send, $note, $valid) {
    $one = $base . '/{id}';
    if (in_array('put', $verbs, true)) {
        $page = yield from $send('GET', $base, 0, '?limit=1');
        $id = $page['array']['data'][0]['id'] ?? 0;
        $get = yield from $send('GET', $one, $id);
        $row = $get['array'];
        if (200 !== $get['status'] || !is_array($row)) {
            $note("$one: cannot test the PUT round-trip after GET answered " . $get['status']);
            return;
        }
        $tag = (string)($get['headers']['etag'] ?? '');
        $problems = $valid($row, $class . 'Replace');
        if ($problems) {
            $note("$one: the document refuses the object as a PUT body: " . implode('; ', $problems));
        }
        $put = yield from $send('PUT', $one, $id, '', $row, ['HTTP_IF_MATCH' => $tag]);
        // A rewritten field changes the tag too.
        $rewrites = isset(V2W_REWRITES[$base]) ? V2W_REWRITES[$base] + ['etag' => ''] : [];
        $kept = array_diff_key($row, $rewrites);
        if (200 !== $put['status'] || !is_array($put['array']) || array_diff_key($put['array'], $rewrites) !== $kept) {
            $note("$one: a PUT of what was read is not a no-op: " . $put['status'] . ' '
                . (200 === $put['status'] && is_array($put['array'])
                    ? json_encode(array_diff_assoc(array_map('json_encode', $put['array']), array_map('json_encode', $row)))
                    : $put['body']));
        }
        if (!isset(V2W_REWRITES[$base]) && $tag !== ($put['headers']['etag'] ?? '')) {
            $note("$one: a PUT of what was read changed the tag");
        }
        if (($put['headers']['etag'] ?? '') !== ($put['array']['etag'] ?? null)) {
            $note("$one: the etag field of a PUT is not its ETag header");
        }
        // The strong compare of If-Match, with the tag of the body.
        $current = (string)($put['array']['etag'] ?? '');
        foreach ([[$current, 200], ['W/' . $current, 412], [substr($current, 0, -1) . '-gzip"', 412]] as list($sent, $wanted)) {
            $checked = yield from $send('PATCH', $one, $id, '', new \stdClass(), ['HTTP_IF_MATCH' => $sent]);
            if ($wanted !== $checked['status']) {
                $note("$one: a PATCH with If-Match $sent answered " . $checked['status'] . ", not $wanted");
            }
        }
        yield from $send('PUT', $one, $id, '', new \stdClass());
        yield from $send('PATCH', $one, $id, '', ['noSuchField' => 1]);
        $stale = yield from $send('PATCH', $one, $id, '', new \stdClass(), ['HTTP_IF_MATCH' => '"stale"']);
        if (412 !== $stale['status']) {
            $note("$one: a stale If-Match answered " . $stale['status']);
        }
        yield from $send('PATCH', $one, $id, '', new \stdClass());
    }
};
/** The delete of the last row and the create that brings it back. */
$writes = static function ($base, $class, array $verbs) use ($send, $names, $note, $valid, $doc) {
    $one = $base . '/{id}';
    $page = yield from $send('GET', $base, 0, '?sort=-id&limit=1');
    $row = $page['array']['data'][0] ?? null;
    if (null === $row) {
        $note("$base: no row is left to delete");

        return;
    }
    $create = in_array('post', $verbs, true);
    $delete = in_array('delete', $verbs, true);
    $body = (V2W_WRITE_ONLY[$base] ?? []) + array_intersect_key($row, array_flip($names($class . 'Create')));
    if ($delete) {
        $gone = yield from $send('DELETE', $one, $row['id']);
        if (409 === $gone['status'] && $create && isset($body['name'])) {
            // Something refers to the row, so make one nothing refers to.
            $body['name'] .= 'x';
            if (isset($body['type']) && is_string($body['type'])
                && isset($doc['components']['schemas'][$class . 'Create']['properties']['type']['type'])
            ) {
                $body['type'] = 'walk';
            }
        } elseif (isset(V2W_LATER[$base])) {
            $after = yield from $send('GET', $one, $row['id']);
            if (202 !== $gone['status'] || V2W_LATER[$base] !== $gone['array']['state'] || $after['array'] !== $gone['array']) {
                $note("$one: the delete answered " . $gone['status'] . ' ' . $gone['body']);
            }
            yield from $send('DELETE', $one, 999999);
        } elseif (204 !== $gone['status']) {
            if (!isset(V2W_REFUSED['DELETE ' . $one])) {
                $note("$one: the delete answered " . $gone['status'] . ' ' . $gone['body']);
            }

            return;
        } else {
            yield from $send(isset($doc['paths'][$one]['get']) ? 'GET' : 'DELETE', $one, $row['id']);
        }
    }
    if (!$create) {
        return;
    }
    $problems = $valid($body, $class . 'Create');
    if ($problems) {
        $note("$base: the document refuses its own object as a create body: " . implode('; ', $problems));
    }
    $made = yield from $send('POST', $base, 0, '', $body);
    if (201 !== $made['status']) {
        $note("$base: the create answered " . $made['status'] . ' ' . $made['body']);

        return;
    }
    $location = isset($doc['paths'][$one]['get']) ? '/fog/api/v2' . $base . '/' . $made['array']['id'] : '';
    if ($location !== ($made['headers']['location'] ?? '')) {
        $note("$base: Location is " . ($made['headers']['location'] ?? 'absent'));
    }
    $lost = array_diff_assoc(
        array_map('json_encode', array_diff_key($body, V2W_WRITE_ONLY[$base] ?? [], V2W_REWRITES[$base] ?? [])),
        array_map('json_encode', $made['array'])
    );
    if ($lost) {
        $note("$base: the create did not store " . json_encode($lost));
    }
    if ($delete && 409 === $gone['status']) {
        yield from $send('DELETE', $one, $made['array']['id']);
    }
};

/** The task starts and the cancels that succeed. */
$tasks = static function () use ($send, $note, $pdo, $doc) {
    $start = static function ($template, $id) use ($send, $note, $doc) {
        if (!isset($doc['paths'][$template])) {
            return;
        }
        // Memtest: no image and no disk.
        $made = yield from $send('POST', $template, $id, '', ['taskTypeId' => 4]);
        $url = (string)($made['array']['tasks'][0]['url'] ?? '');
        if (201 !== $made['status'] || '' === $url || $url !== ($made['headers']['location'] ?? '')) {
            $note("$template: the start answered " . $made['status'] . ' ' . $made['body']);
        }
    };
    $cancel = static function ($template, $id) use ($send, $note, $doc) {
        if (!isset($doc['paths'][$template])) {
            return;
        }
        $done = yield from $send('POST', $template, $id);
        if (204 !== $done['status']) {
            $note("$template: the cancel answered " . $done['status'] . ' ' . $done['body']);
        }
    };
    // First: a cancel of the task of a host also cancels its snapin job.
    yield from $cancel('/snapin-jobs/{id}/actions/cancel', 1);
    yield from $cancel('/snapin-tasks/{id}/actions/cancel', 2);
    $pdo->exec('UPDATE `tasks` SET `taskStateID` = 1 WHERE `taskID` = 2');
    yield from $cancel('/tasks/{id}/actions/cancel', 2);
    if (isset($doc['paths']['/tasks/{id}'])) {
        $after = yield from $send('GET', '/tasks/{id}', 2);
        if (200 !== $after['status']) {
            $note('/tasks/{id}: a canceled task is gone');
        }
    }
    yield from $start('/hosts/{id}/tasks', 3);
    yield from $cancel('/hosts/{id}/actions/cancel-task', 3);
    yield from $start('/groups/{id}/tasks', 1);
    yield from $cancel('/groups/{id}/actions/cancel-tasks', 1);
    yield from $cancel('/file-deletions/{id}/actions/cancel', 1);
    $pdo->exec('UPDATE `multicastSessions` SET `msState` = 1 WHERE `msID` = 1');
    yield from $cancel('/multicast-sessions/{id}/actions/cancel', 1);
};
/** The other actions, and the object that is not a class. */
$actions = static function () use ($send, $note) {
    foreach (array_keys(\FOG\Router\V2PeerExport::KEYS) as $class) {
        yield from $send('GET', \FOG\Router\V2PeerExport::pathOf($class));
    }
    $info = yield from $send('GET', '/server-information');
    if (200 !== $info['status'] || !is_string($info['array']['version'] ?? null)) {
        $note('/server-information: ' . $info['status'] . ' ' . $info['body']);
    }
    $sent = yield from $send('POST', '/webhooks/{id}/actions/test', 1);
    $read = yield from $send('GET', '/webhook-deliveries/{id}', (int)($sent['array']['id'] ?? 0));
    if (202 !== $sent['status'] || $read['array'] !== $sent['array'] || 1 !== $sent['array']['endpointId']) {
        $note('the test of a webhook answered ' . $sent['status'] . ' ' . $sent['body']);
    }
    $again = yield from $send('POST', '/webhook-deliveries/{id}/actions/redeliver', 1);
    if (202 !== $again['status'] || 'pending' !== $again['array']['state']) {
        $note('the redelivery answered ' . $again['status'] . ' ' . $again['body']);
    }
    $twice = yield from $send('POST', '/webhook-deliveries/{id}/actions/redeliver', 1);
    if (409 !== $twice['status']) {
        $note('the second redelivery answered ' . $twice['status']);
    }
    $asked = yield from $send('POST', '/images/{id}/actions/verify', 1);
    $pending = yield from $send('GET', '/image-verifications', 0, '?filter[imageId]=1');
    if (202 !== $asked['status'] || !in_array('pending', array_column($pending['array']['data'], 'state'), true)) {
        $note('the verify answered ' . $asked['status'] . ' ' . $asked['body']);
    }
    foreach ([
        'read-wim' => null, 'import-wim' => ['index' => 1],
        'create-wim-edition' => ['name' => 'an edition', 'index' => 1]
    ] as $action => $body) {
        $refused = yield from $send('POST', "/images/{id}/actions/$action", 1, '', $body);
        if (409 !== $refused['status'] || 'request.conflict' !== ($refused['array']['code'] ?? '')) {
            $note("$action of a Partclone image answered " . $refused['status'] . ' ' . $refused['body']);
        }
    }
    foreach (['a text' => '1', 'zero' => 0, 'a fraction' => 1.5] as $what => $index) {
        $refused = yield from $send('POST', '/images/{id}/actions/import-wim', 1, '', ['index' => $index]);
        if (422 !== $refused['status'] || ['index'] !== array_column($refused['array']['errors'] ?? [], 'field')) {
            $note("import-wim with $what as the index answered " . $refused['status'] . ' ' . $refused['body']);
        }
    }
    $refused = yield from $send('POST', '/images/{id}/actions/import-wim', 1, '', ['index' => 1, 'fileId' => 5]);
    if (422 !== $refused['status'] || ['fileId'] !== array_column($refused['array']['errors'] ?? [], 'field')) {
        $note('import-wim with a number as the fileId answered ' . $refused['status'] . ' ' . $refused['body']);
    }
    foreach (['no name' => ['index' => 1], 'a number' => ['name' => 7, 'index' => 1]] as $what => $body) {
        $refused = yield from $send('POST', '/images/{id}/actions/create-wim-edition', 1, '', $body);
        if (422 !== $refused['status'] || ['name'] !== array_column($refused['array']['errors'] ?? [], 'field')) {
            $note("create-wim-edition with $what as the name answered " . $refused['status'] . ' ' . $refused['body']);
        }
    }
    $asked = yield from $send('POST', '/images/{id}/actions/preview-engine', 1);
    if (200 !== $asked['status'] || false !== $asked['array']['allowed'] || [] === $asked['array']['refusals']) {
        $note('preview-engine answered ' . $asked['status'] . ' ' . $asked['body']);
    }
    $refused = yield from $send('POST', '/images/{id}/actions/change-engine', 1, '', ['engine' => 'wim', 'token' => 'x']);
    if (409 !== $refused['status'] || 'request.conflict' !== ($refused['array']['code'] ?? '')) {
        $note('change-engine answered ' . $refused['status'] . ' ' . $refused['body']);
    }
    foreach ([
        'no engine' => ['engine', ['token' => 'x']], 'a number' => ['engine', ['engine' => 7, 'token' => 'x']],
        'upper case' => ['engine', ['engine' => 'WIM', 'token' => 'x']], 'no token' => ['token', ['engine' => 'wim']],
        'an empty token' => ['token', ['engine' => 'wim', 'token' => '']],
        'a text for deleteData' => ['deleteData', ['engine' => 'wim', 'token' => 'x', 'deleteData' => 'true']],
        'an unknown field' => ['confirmName', ['engine' => 'wim', 'token' => 'x', 'confirmName' => 'x']]
    ] as $what => list($field, $body)) {
        $refused = yield from $send('POST', '/images/{id}/actions/change-engine', 1, '', $body);
        if (422 !== $refused['status'] || [$field] !== array_column($refused['array']['errors'] ?? [], 'field')) {
            $note("change-engine with $what answered " . $refused['status'] . ' ' . $refused['body']);
        }
    }
    $asked = yield from $send('GET', '/images/{id}/pools', 1);
    if (200 !== $asked['status'] || [] === $asked['array']['nodes'] || !array_key_exists('job', $asked['array']) || null !== $asked['array']['job']) {
        $note('the pools of an image answered ' . $asked['status'] . ' ' . $asked['body']);
    }
    foreach ([
        'no poolId' => ['poolId', ['nodeId' => 1]], 'a text' => ['nodeId', ['nodeId' => '1', 'poolId' => 1]], 'zero' => ['poolId', ['nodeId' => 1, 'poolId' => 0]],
        'a hidden or missing storage node' => ['nodeId', ['nodeId' => 999999, 'poolId' => 1]], 'an unknown field' => ['nodeID', ['nodeId' => 1, 'poolId' => 1, 'nodeID' => 1]]
    ] as $what => list($field, $body)) {
        $refused = yield from $send('POST', '/images/{id}/actions/move-to-pool', 1, '', $body);
        if (422 !== $refused['status'] || [$field] !== array_column($refused['array']['errors'] ?? [], 'field')) {
            $note("move-to-pool with $what answered " . $refused['status'] . ' ' . $refused['body']);
        }
    }
    $refused = yield from $send('POST', '/images/{id}/actions/move-to-pool', 1, '', ['nodeId' => 1, 'poolId' => 999999]);
    if (409 !== $refused['status'] || 'request.conflict' !== ($refused['array']['code'] ?? '')) {
        $note('move-to-pool with an unknown pool answered ' . $refused['status'] . ' ' . $refused['body']);
    }
    foreach (['retry-engine-change', 'cancel-engine-change', 'retry-pool-move', 'cancel-pool-move'] as $action) {
        $refused = yield from $send('POST', "/images/{id}/actions/$action", 1);
        if (409 !== $refused['status'] || 'request.conflict' !== ($refused['array']['code'] ?? '')) {
            $note("$action of an image with no job answered " . $refused['status'] . ' ' . $refused['body']);
        }
    }
    $made = yield from $send('POST', '/plugins/{id}/actions/install', 1);
    if (409 !== $made['status']) {
        $note('the install of a plugin with no code answered ' . $made['status'] . ' ' . $made['body']);
    }
    $none = yield from $send('POST', '/storage-groups/{id}/snapin-files', 1);
    if (422 !== $none['status']) {
        $note('an upload with no file answered ' . $none['status']);
    }
    yield from $send('POST', '/storage-groups/{id}/snapin-files', 999999);
};
/** The operations that answer a secret and are no create of a list, the agents and the PINs. */
$secrets = static function () use ($send, $note, $pdo) {
    $answered = static function ($what, $r, $status) use ($note) {
        if ($status !== $r['status']) {
            $note("$what answered " . $r['status'] . ' ' . substr($r['body'], 0, 300));
        }
    };
    $rotated = yield from $send('POST', '/webhooks/{id}/actions/rotate-secret', 1);
    $answered('a rotation', $rotated, 200);
    if (64 !== strlen((string)($rotated['array']['secret'] ?? ''))) {
        $note('a rotation answered no secret');
    }
    $keyed = yield from $send('POST', '/webhooks/{id}/actions/rotate-secret', 1, '', null, ['HTTP_IDEMPOTENCY_KEY' => 'walk-key-0001']);
    $answered('a rotation with a key', $keyed, 200);
    $again = yield from $send('POST', '/webhooks/{id}/actions/rotate-secret', 1, '', null, ['HTTP_IDEMPOTENCY_KEY' => 'walk-key-0001']);
    if ($keyed['body'] !== $again['body'] || 'true' !== ($again['headers']['idempotent-replayed'] ?? '')) {
        $note('a rotation with the same key is not a replay');
    }
    $pdo->exec("UPDATE `images` SET `imageEnabled` = '1' WHERE `imageID` = 1");
    $pin = yield from $send('POST', '/boot-pins', 0, '', ['imageId' => 1, 'minutes' => 5]);
    $answered('a boot PIN', $pin, 201);
    $answered('a rotation with a field', yield from $send('POST', '/webhooks/{id}/actions/rotate-secret', 1, '', ['x' => 1]), 422);
    $answered('a rotation with a list', yield from $send('POST', '/webhooks/{id}/actions/rotate-secret', 1, '', [1]), 400);
    $stale = ['HTTP_IF_MATCH' => '"stale"'];
    $answered('a boot PIN with a tag', yield from $send('DELETE', '/boot-pins/{id}', (int)($pin['array']['id'] ?? 0), '', null, $stale), 422);
    $token = (int)$pdo->query('SELECT MIN(`atID`) FROM `agentEnrollToken`')->fetchColumn();
    $answered('a token with a tag', yield from $send('DELETE', '/agent-tokens/{id}', $token, '', null, $stale), 422);
    $gone = yield from $send('DELETE', '/boot-pins/{id}', (int)($pin['array']['id'] ?? 0));
    $answered('the end of a boot PIN', $gone, 204);
    $answered('no boot PIN', yield from $send('DELETE', '/boot-pins/{id}', 999999), 404);
    $answered('a boot PIN for nothing', yield from $send('POST', '/boot-pins', 0, '', new \stdClass()), 422);
    $pdo->exec('UPDATE `agentEnrollment` SET `aeHostID` = NULL WHERE `aeID` = 1');
    $answered('the approval of no host', yield from $send('POST', '/agent-enrollments/{id}/actions/approve', 1), 409);
    $answered('a denial', yield from $send('POST', '/agent-enrollments/{id}/actions/deny', 1), 200);
    $answered('a second denial', yield from $send('POST', '/agent-enrollments/{id}/actions/deny', 1), 409);
    $denied = yield from $send('GET', '/agent-enrollments', 0, '?filter[state]=denied');
    $answered('the denied ones', $denied, 200);
    $version = ['decisionVersion' => (string)(array_column((array)($denied['array']['data'] ?? []), 'decisionVersion', 'id')[1] ?? '')];
    $reopen = '/agent-enrollments/{id}/actions/allow-again';
    $answered('allow again', yield from $send('POST', $reopen, 1, '', $version), 200);
    $answered('a denial once more', yield from $send('POST', '/agent-enrollments/{id}/actions/deny', 1), 200);
    $answered('a stale version', yield from $send('POST', $reopen, 1, '', $version), 409);
    $pdo->prepare('INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES (1, ?, ?)')->execute(['cfwos', str_repeat('c', 64)]);
    $seat = '/hosts/{id}/actions/remove-agent-seat';
    $answered('the end of a seat', yield from $send('POST', $seat, 1, '', ['os' => 'cfwos']), 204);
    $answered('no seat', yield from $send('POST', $seat, 1, '', ['os' => 'cfwos']), 422);
    $answered('a seat with no os', yield from $send('POST', $seat, 1, '', new \stdClass()), 422);
};
/**
 * An operation the document gives no body: a field is a 422 that names it, a
 * body that is no object a 400, and an empty object is no body. A bad body is
 * sent to an object that exists, because a missing one is a 404 before the body
 * is read (#3769). No body is sent to a missing one, so that it does nothing.
 */
$bodyless = static function ($method, $template) use ($send, $note) {
    $problem = static function ($r) {
        return $r['status'] . ' ' . ($r['array']['code'] ?? '') . ' ' . ($r['array']['errors'][0]['field'] ?? '');
    };
    foreach (
        [
            'a field' => [['noSuchField' => 1], [], '422 validation.unknown_field noSuchField'],
            'a list' => [[1], [], '400 request.body_not_object '],
            'an empty list' => [[], [], '400 request.body_not_object '],
            'a field and no permission' => [['noSuchField' => 1], ['SNAP_PERMS' => 'walk.none'], '403 auth.forbidden '],
        ] as $what => list($body, $env, $want)
    ) {
        $got = $problem(yield from $send($method, $template, 1, '', $body, $env));
        if ($want !== $got) {
            $note("$method $template with $what answered $got, not $want");
        }
    }
    foreach (['no body' => null, 'an empty object' => new \stdClass()] as $what => $body) {
        $r = yield from $send($method, $template, 999999, '', $body);
        if (404 !== $r['status']) {
            $note("$method $template with $what answered " . $problem($r) . ', not 404');
        }
    }
};
$bodylessCount = 0;
$readJobs = [];
$firmwareMinimums = (static function () use ($send, $note) {
    $path = '/hardware-models/{id}/firmware-minimums';
    $minimum = [
        'guid' => '01234567-89ab-cdef-0123-456789abcdef',
        'version' => '1.2.3',
        'versionFormat' => 'triplet',
    ];
    $save = yield from $send('POST', $path, 1, '', $minimum);
    $read = yield from $send('GET', $path, 1);
    $remove = yield from $send('POST', $path, 1, '', ['guid' => $minimum['guid'], 'version' => null]);
    $empty = yield from $send('GET', $path, 1);
    if (204 !== $save['status'] || 200 !== $read['status'] || !in_array($minimum, $read['array']['minimums'] ?? [])
        || 204 !== $remove['status'] || 200 !== $empty['status'] || [] !== ($empty['array']['minimums'] ?? null)
    ) {
        $note('firmware minimums did not round-trip through the documented write and read operations');
    }
})();
// The log files of a node are no list of a path with no id, so the generic
// walk does not reach them.
$logs = (static function () use ($send, $names, $note, $down) {
    $path = '/storage-nodes/{id}/log-files';
    $page = yield from $send('GET', $path, 1, '?limit=2');
    if (200 !== $page['status'] || 2 !== count($page['array']['data']) || $page['array']['page']['total'] < 3) {
        $note("$path: no page of at least 3 rows: " . $page['status'] . ' ' . $page['body']);

        return;
    }
    $rows = $page['array']['data'];
    $next = yield from $send('GET', $path, 1, (string)strstr((string)$page['array']['links']['next'], '?'));
    $back = yield from $send('GET', $path, 1, (string)strstr((string)$next['array']['links']['prev'], '?'));
    if (strcmp($next['array']['data'][0]['path'], $rows[1]['path']) <= 0 || $back['array']['data'] !== $rows) {
        $note("$path: the next page and the way back do not meet");
    }
    foreach (array_merge($rows, $next['array']['data']) as $row) {
        $have = array_keys($row);
        sort($have);
        if ($have !== $names('LogFile')) {
            $note("$path: a row does not hold every field: " . implode(',', $have));
        }
    }
    $some = yield from $send('GET', $path, 1, '?fields=path&limit=1');
    if ([['path' => $rows[0]['path']]] !== $some['array']['data']) {
        $note("$path: fields=path answered more");
    }
    $gone = yield from $send('GET', $path, 999999);
    if (404 !== $gone['status']) {
        $note("$path: a missing node answered " . $gone['status']);
    }
    $off = yield from $send('GET', $path, 1, '', null, ['V2F_HTTP' => $down]);
    if (503 !== $off['status'] || 'storagenode.unavailable' !== ($off['array']['code'] ?? '')) {
        $note("$path: a node that does not answer answered " . $off['status'] . ' ' . $off['body']);
    }
})();
$biosProfiles = (static function () use ($send, $note, $biosTaskID) {
    $collection = '/hardware-models/{id}/bios-profiles';
    $profile = $collection . '/{profileId}';
    $revisions = $profile . '/revisions';
    $observations = yield from $send('GET', '/hardware-models/{id}/bios-profile-observations', 1, '?limit=1');
    $result = yield from $send('GET', '/tasks/{id}/bios-profile-result', $biosTaskID);
    $body = [
        'observation' => $observations['array']['data'][0]['id'] ?? 0,
        'provider' => 'thinklmi', 'name' => 'Walk profile', 'expectedRevision' => 0, 'default' => true,
        'desired' => [['id' => 'Beep', 'mode' => 'required', 'textValue' => 'On']],
    ];
    $made = yield from $send('POST', $collection, 1, '', $body);
    $ids = ['{profileId}' => (string)($made['array']['id'] ?? 1)];
    $body['expectedRevision'] = $made['array']['revision'] ?? 0;
    $saved = yield from $send('POST', $revisions, 1, '', $body, [], $ids);
    $ids['{revisionId}'] = (string)($saved['array']['revision'] ?? 1);
    $loaded = yield from $send('GET', $revisions . '/{revisionId}', 1, '', null, [], $ids);
    $renamed = yield from $send('PATCH', $profile, 1, '', ['name' => 'Renamed walk profile'], [], $ids);
    $catalog = yield from $send('GET', $collection, 1);
    $deleted = yield from $send('DELETE', $profile, 1, '', null, [], $ids);
    if ($observations['status'] !== 200 || $result['status'] !== 200 || $made['status'] !== 201
        || $saved['status'] !== 201 || $loaded['status'] !== 200 || $renamed['status'] !== 204
        || $catalog['status'] !== 200 || $deleted['status'] !== 204
        || !in_array('Renamed walk profile', array_column($catalog['array']['profiles'] ?? [], 'name'), true)
    ) {
        $note('BIOS profiles did not round-trip through the documented read and write operations');
    }
})();
// The screen of a task is a read that no list has (#4012). The seed's row is no
// screen, so give task 1 one.
$screen = (static function () use ($send, $pdo, $note) {
    $put = $pdo->prepare('REPLACE INTO `taskScreens` (`tscTaskID`, `tscRows`, `tscCols`, `tscData`, `tscTime`, `tscViewTime`) VALUES (1, 1, 2, ?, ?, 0)');
    $put->bindValue(1, gzencode("o\x07k\x07"), \PDO::PARAM_LOB);
    $put->bindValue(2, time(), \PDO::PARAM_INT);
    $put->execute();
    $r = yield from $send('GET', '/tasks/{id}/screen', 1);
    if (200 !== $r['status'] || [[['ok', 7]]] !== ($r['array']['lines'] ?? null)) {
        $note('the screen of a task answered ' . $r['status'] . ' ' . $r['body']);
    }
    yield from $send('GET', '/tasks/{id}/screen', 999999);
})();
$keepJobs = [$biosProfiles, $tasks(), $actions(), $secrets(), $firmwareMinimums, $logs, $screen];
$writeJobs = [];
foreach ($doc['paths'] as $template => $item) {
    // Before the writes, and beside the reads: none of these changes a row.
    foreach (array_diff(array_keys($item), ['get']) as $verb) {
        if (!isset($item[$verb]['requestBody'])) {
            $readJobs[] = $bodyless(strtoupper($verb), $template);
            $bodylessCount++;
        }
    }
    if ('_List' ===substr((string)($item['get']['operationId'] ?? ''), -5)) {
        $class = substr($item['get']['responses']['200']['content']['application/json']['schema']['$ref'], strlen('#/components/schemas/'), -strlen('List'));
        $verbs = array_merge(array_keys($item), array_keys($doc['paths'][$template . '/{id}'] ?? []));
        $readJobs[] = $reads($template, $class);
        $keepJobs[] = $keeps($template, $class, $verbs);
        $writeJobs[] = $writes($template, $class, $verbs);
        continue;
    }
    foreach ($item as $verb => $operation) {
        $isAction = false !== strpos($template, '/actions/');
        if ('post' === $verb && ($isAction || '/tasks' === substr($template, -6))) {
            $keepJobs[] = (static function () use ($send, $template, $isAction) {
                if ($isAction) {
                    yield from $send('POST', $template, 999999);
                } else {
                    yield from $send('POST', $template, 1, '', ['noSuchField' => 1]);
                }
            })();
        }
    }
}
cfwRun($readJobs, max(2, (int)getenv('CFW_JOBS') ?: 6), $timing);
// One at a time: a write changes the tag of a row that names what it wrote.
$inOrder = (static function () use ($keepJobs, $writeJobs) {
    foreach (array_merge($keepJobs, $writeJobs) as $job) {
        yield from $job;
    }
})();
cfwRun([$inOrder], 1, $timing);

// ---- what the document says of each operation: the 400 names what the
// operation reads, and If-Match is there when a GET gives the tag.
foreach ($doc['paths'] as $template => $item) {
    foreach ($item as $verb => $operation) {
        $key = strtoupper($verb) . ' ' . $template;
        $has = static function ($name) use ($operation) {
            return in_array(['$ref' => '#/components/parameters/' . $name], $operation['parameters'] ?? [], true);
        };
        $text = (string)($operation['responses']['400']['description'] ?? '');
        if (('get' === $verb) !== ('' === $text)) {
            $note("$key: the 400 is " . ('' === $text ? 'missing' : 'there') . ', and a GET alone reads no body and no key');
        }
        if ($has('IdempotencyKey') !== (false !== strpos($text, 'Idempotency-Key'))) {
            $note("$key: the 400 and the parameters differ on Idempotency-Key: $text");
        }
        if ('get' !== $verb && isset($operation['requestBody']) === (false !== strpos($text, 'takes no body'))) {
            $note("$key: the 400 is wrong about the body: $text");
        }
        if (isset($operation['requestBody']['content']['application/json']) && false === strpos($text, 'The body is not a JSON object')) {
            $note("$key: the 400 does not name the body: $text");
        }
        if ($has('IfMatch') !== (isset($item['get']) && in_array($verb, ['put', 'patch', 'delete'], true))
            || $has('IfMatch') !== isset($operation['responses']['412'])
        ) {
            $note("$key: If-Match, its 412 and the GET that gives the tag do not agree");
        }
    }
}
// ---- every text that is a secret says so to a client.
$secretCount = 0;
$issued = [];
foreach (\FOG\Router\V2Service::SECRETS as $class => $member) {
    $issued[\FOG\Router\V2Routes::noun($class) . 'Issued.' . $member] = true;
}
foreach ($doc['components']['schemas'] as $schema => $object) {
    foreach ($object['properties'] ?? [] as $name => $property) {
        $isSecret = isset($issued["$schema.$name"]) || !empty($property['writeOnly']);
        $secretCount += (int)$isSecret;
        if ($isSecret !== ('password' === ($property['format'] ?? ''))) {
            $note("$schema.$name: a secret has the format password, and nothing else has");
        }
    }
}
$t->check("the secrets were found: $secretCount", count($issued) < $secretCount);

// ---- the coverage: every operation of the document, and its success.
foreach ($doc['paths'] as $template => $item) {
    foreach ($item as $verb => $operation) {
        $key = strtoupper($verb) . ' ' . $template;
        $statuses = array_keys($walked[$key] ?? []);
        $success = array_filter($statuses, static function ($status) {
            return $status < 300;
        });
        if (!$statuses && '/openapi' !== $template) {
            $note("$key: not walked");
        } elseif (!$success && !isset(V2W_REFUSED[$key]) && '/openapi' !== $template) {
            $note("$key: no success was walked");
        } elseif ($success && isset(V2W_REFUSED[$key])) {
            $note("$key: a success was walked, so remove it from V2W_REFUSED");
        }
    }
}
foreach (array_keys($findings) as $finding) {
    $t->check($finding, false);
}
$t->check("the operations with no body were found: $bodylessCount", 0 < $bodylessCount);
$t->check('every walked answer matches the document (' . count($walked) . ' operations, ' . $timing['n'] . ' requests)', 0 === count($findings));
$t->finish();
