<?php
/**
 * The webhook REST routes (ADR 0051 section 6, plan slice D).
 *
 * WHAT IS PINNED, through the REAL router in a php-cgi child on a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes:
 *
 *  - The permission matrix. A caller with no webhook permission is refused on
 *    every route. A caller with webhook.view only reads, and cannot create,
 *    edit, rotate, test, redeliver or delete. Nothing is written by a refusal.
 *  - Visibility. A caller sees and acts on only the endpoints it owns; another
 *    owner's endpoint answers 404 with the body of a real miss, on every
 *    route, and nothing changes. A holder of `*` sees all.
 *  - Create returns the plaintext secret once, and no GET, list, edit or
 *    delivery answer carries it, its hash or its ciphertext. It is in no
 *    audit row and no idempotency row. The stored hash and ciphertext match.
 *  - v1 create is 201 with Location. Unversioned create is 200.
 *  - Rotate keeps the old secret as the previous one for 24 hours.
 *  - A missing key file answers 503 webhook.key_unavailable on create and on
 *    rotate, and nothing is saved or changed.
 *  - A URL the guard refuses is 400 unversioned and 422 v1, with the field
 *    and the guard's reason.
 *  - Edit: only the allowed fields; paused false resumes and resets the dead
 *    count; paused true and a secret field are refused.
 *  - Test send queues exactly one delivery for that endpoint and fans out to
 *    no other endpoint.
 *  - Redeliver puts a dead delivery back to pending; a pending one is 409.
 *  - The delivery list is newest first, and the response snippet is in a row
 *    only for a caller that holds webhook.edit.
 *  - Delete removes the endpoint, its deliveries and its attempts.
 *  - Both OpenAPI documents describe every route and verb, and name no stored
 *    secret field.
 *
 * FOG_TEST_SERIAL: forces a race on a server-wide GET_LOCK
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: forces a race on a server-wide GET_LOCK
 *
 * Usage: FOG_TEST_DSN=... php tests/api-webhook-routes.test.php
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

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    // The key directory this request reads. Before boot, so init.php's own
    // default does not take the name.
    if ('' !== (string)getenv('WH_PKI')) {
        define('FOG_PKI_DIR', (string)getenv('WH_PKI'));
    }
    // An empty base directory this run owns, so the guard reads no real
    // /opt/fog/.fognetwork (a box with one could refuse a test URL as self).
    if ('' !== (string)getenv('WH_BASE')) {
        define('FOG_BASE_DIR', (string)getenv('WH_BASE'));
    }
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api webhook routes: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the webhook route cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

// A key directory this run owns, one with a key and one without.
$pkiOk = (string)tempnam(sys_get_temp_dir(), 'fog-wh-routes-');
unlink($pkiOk);
mkdir($pkiOk . '/secrets', 0700, true);
file_put_contents($pkiOk . '/secrets/webhook.key', str_repeat('ab', 32));
$pkiNone = $pkiOk . '-none';
mkdir($pkiNone . '/secrets', 0700, true);
register_shutdown_function(function () use ($pkiOk, $pkiNone) {
    @unlink($pkiOk . '/secrets/webhook.key');
    @rmdir($pkiOk . '/secrets');
    @rmdir($pkiOk);
    @rmdir($pkiNone . '/secrets');
    @rmdir($pkiNone);
});
define('FOG_PKI_DIR', $pkiOk);
// The child's FOG_BASE_DIR: an empty directory, so no .fognetwork is read.
$baseDir = (string)tempnam(sys_get_temp_dir(), 'fog-wh-base-');
unlink($baseDir);
mkdir($baseDir, 0700, true);
register_shutdown_function(function () use ($baseDir) {
    // The child makes sessions/ under its base directory: empty it first.
    foreach ((array)glob($baseDir . '/sessions/*') as $f) {
        @unlink($f);
    }
    @rmdir($baseDir . '/sessions');
    @rmdir($baseDir);
});
// The parent decrypts with the real SecretBox, to prove what is stored.
FogTestHarness::boot('api-webhook-routes');
FogTestHarness::fakeDb();

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$row = static function ($sql) use ($pdo) {
    $r = $pdo->query($sql)->fetch(\PDO::FETCH_ASSOC);

    return false === $r ? [] : $r;
};

// ---- the request helpers. $who 1 is the user of the legacy token pair, whose
// permissions SNAP_PERMS sets (all of them when unset). $who 2 is a holder of
// `*`.
$req = static function ($method, $uri, $body = null, $who = 1, $perms = null, $pki = null) use ($db, $pkiOk, $baseDir) {
    $headers = [
        'WH_PKI' => null === $pki ? $pkiOk : $pki,
        'WH_BASE' => $baseDir,
        'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
        'HTTP_FOG_USER_TOKEN' => base64_encode(1 === $who ? 'usertoken' : 'usertoken2'),
    ];
    if (null !== $perms) {
        $headers['SNAP_PERMS'] = $perms;
    }

    return wsafeRequest(__FILE__, $db, $method, $uri, null === $body ? '' : json_encode($body), $headers, false);
};
$json = static function ($r) {
    $b = json_decode($r['body'], true);

    return is_array($b) ? $b : [];
};
$code = static function ($r) use ($json) {
    return (string)($json($r)['code'] ?? '');
};
$ownerOf = static function ($id) use ($count) {
    return $count('SELECT `wepOwnerID` FROM `webhookEndpoints` WHERE `wepID` = ' . (int)$id);
};
$all = 'webhook.view,webhook.create,webhook.edit,webhook.delete';
$endpointUrl = 'https://192.0.2.50/hook';

// ---- create: both prefixes, the secret once.
$r = $req('POST', '/fog/api/v1/webhook', ['url' => $endpointUrl, 'name' => 'ci', 'events' => ['task.failed', 'task.failed']]);
$b = $json($r);
$id1 = (int)($b['id'] ?? 0);
$t->check("v1 create is 201 (got {$r['status']} {$r['body']})", 201 === $r['status'] && $id1 > 0);
$t->check('v1 create sends Location', "/fog/api/v1/webhook/$id1" === ($r['headers']['location'] ?? ''));
$secret1 = (string)($b['secret'] ?? '');
$t->check('the answer carries a 64 hex secret', 1 === preg_match('/^[0-9a-f]{64}$/', $secret1));
$t->check('the answer carries no hash or ciphertext', !array_intersect(['secretHash', 'secretEnc', 'prevSecretEnc'], array_keys($b)));
$t->check('events are stored once each', ['task.failed'] === ($b['events'] ?? null));
$t->check('v1 shapes the booleans and the date', true === ($b['enabled'] ?? null) && false === ($b['paused'] ?? null) && 1 === preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string)($b['createdTime'] ?? '')));
$stored = $row("SELECT * FROM `webhookEndpoints` WHERE `wepID` = $id1");
$t->check('the owner is the caller', 1 === (int)($stored['wepOwnerID'] ?? 0));
$t->check('the stored hash is the sha256 of the secret', hash('sha256', $secret1) === ($stored['wepSecretHash'] ?? ''));
$t->check('the stored ciphertext is not the secret, and decrypts to it', $secret1 !== ($stored['wepSecretEnc'] ?? '') && $secret1 === \FOG\Webhook\SecretBox::decrypt($stored['wepSecretEnc'] ?? ''));

$r = $req('POST', '/fog/webhook', ['url' => $endpointUrl]);
$b = $json($r);
$id2 = (int)($b['id'] ?? 0);
$t->check("unversioned create is 200 with no Location (got {$r['status']} {$r['body']})", 200 === $r['status'] && $id2 > 0 && !isset($r['headers']['location']));
$t->check('unversioned create has the secret and the stored integers', 1 === preg_match('/^[0-9a-f]{64}$/', (string)($b['secret'] ?? '')) && 1 === ($b['enabled'] ?? null) && [] === ($b['events'] ?? null));
$secret2 = (string)($b['secret'] ?? '');

// ---- no other answer carries a secret.
$needles = [$secret1, $secret2, (string)$stored['wepSecretHash'], (string)$stored['wepSecretEnc']];
$leak = static function ($r) use ($needles) {
    foreach ($needles as $n) {
        if ('' !== $n && false !== strpos($r['body'], $n)) {
            return true;
        }
    }

    return false;
};
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    $g = $req('GET', $prefix . "webhook/$id1");
    $gb = $json($g);
    $t->check("{$prefix} GET one is 200 and has no secret key", 200 === $g['status'] && !array_key_exists('secret', $gb) && !$leak($g));
    $l = $req('GET', $prefix . 'webhook');
    $t->check("{$prefix} GET list is 200 and leaks nothing", 200 === $l['status'] && !$leak($l) && false === strpos($l['body'], 'secretHash') && false === strpos($l['body'], 'secretEnc'));
}
$l = $json($req('GET', '/fog/api/v1/webhook'));
$t->check('the v1 list is the {data, page, links} envelope with both rows', 2 === count($l['data'] ?? []) && isset($l['page'], $l['links']) && 2 === ($l['page']['returned'] ?? 0));
$l = $json($req('GET', '/fog/webhook'));
$t->check('the unversioned list keeps recordsTotal and the page URLs', 2 === ($l['recordsTotal'] ?? 0) && array_key_exists('nextUrl', $l));
$t->check('a missing endpoint is 404 with the webhook code on both prefixes', 'webhook.not_found' === $code($req('GET', '/fog/api/v1/webhook/9999')) && 404 === $req('GET', '/fog/webhook/9999')['status']);

// ---- not in the audit trail, the idempotency store or the log.
$leaked = [];
foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
    if ('webhookEndpoints' === $table) {
        continue;
    }
    foreach ($pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC) as $cells) {
        foreach ($cells as $cell) {
            foreach ([$secret1, $secret2] as $n) {
                if (is_string($cell) && false !== strpos($cell, $n)) {
                    $leaked[$table] = true;
                }
            }
        }
    }
}
$t->check('no other table holds a plaintext secret (' . implode(',', array_keys($leaked)) . ')', [] === $leaked);
$t->check('the create left an audit row to carry (so the scan above looked at something)', $count('SELECT COUNT(*) FROM `auditLog`') + $count('SELECT COUNT(*) FROM `auditChange`') > 0);
$t->check('no idempotency row was kept for a create', 0 === $count('SELECT COUNT(*) FROM `apiIdempotencyKeys`'));
// An Idempotency-Key is not read here: the replay store would keep the body,
// and the body holds the secret. The same key twice makes two endpoints.
$keyed = static function () use ($db, $pkiOk, $baseDir, $endpointUrl) {
    return wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/api/v1/webhook',
        json_encode(['url' => $endpointUrl]),
        [
            'WH_PKI' => $pkiOk,
            'WH_BASE' => $baseDir,
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken'),
            'HTTP_IDEMPOTENCY_KEY' => 'wh-key-1',
        ],
        false
    );
};
$k1 = $json($keyed());
$k2 = $json($keyed());
$t->check('the same Idempotency-Key twice makes two endpoints, and no replay', ($k1['id'] ?? 0) > 0 && ($k2['id'] ?? 0) > 0 && $k1['id'] !== $k2['id'] && $k1['secret'] !== $k2['secret'] && 0 === $count('SELECT COUNT(*) FROM `apiIdempotencyKeys`'));
$pdo->exec('DELETE FROM `webhookEndpoints` WHERE `wepID` > ' . $id2);

// ---- rotate.
$before = $row("SELECT * FROM `webhookEndpoints` WHERE `wepID` = $id1");
$r = $req('POST', "/fog/api/v1/webhook/$id1/rotate");
$b = $json($r);
$secret1b = (string)($b['secret'] ?? '');
$after = $row("SELECT * FROM `webhookEndpoints` WHERE `wepID` = $id1");
$t->check("rotate is 200 with a new secret (got {$r['status']} {$r['body']})", 200 === $r['status'] && 1 === preg_match('/^[0-9a-f]{64}$/', $secret1b) && $secret1b !== $secret1);
$t->check('the new hash and ciphertext are stored', hash('sha256', $secret1b) === $after['wepSecretHash'] && $secret1b === \FOG\Webhook\SecretBox::decrypt($after['wepSecretEnc']));
$t->check('the old ciphertext is the previous secret, and still decrypts to the old secret', $before['wepSecretEnc'] === $after['wepPrevSecretEnc'] && $secret1 === \FOG\Webhook\SecretBox::decrypt($after['wepPrevSecretEnc']));
$expires = strtotime((string)($b['prevSecretExpires'] ?? ''));
$t->check('the previous secret expires in 24 hours (got ' . ($b['prevSecretExpires'] ?? 'none') . ')', false !== $expires && abs(($expires - time()) - 86400) < 600);
$g = $json($req('GET', "/fog/api/v1/webhook/$id1"));
$t->check('a GET after the rotation shows the expiry and no secret', !array_key_exists('secret', $g) && (string)($b['prevSecretExpires'] ?? '') === (string)($g['prevSecretExpires'] ?? 'x'));
$t->check('a second rotation sets the first rotation\'s current secret as previous', 200 === $req('POST', "/fog/webhook/$id1/rotate")['status'] && $after['wepSecretEnc'] === $row("SELECT * FROM `webhookEndpoints` WHERE `wepID` = $id1")['wepPrevSecretEnc']);

// ---- two rotations at once (#3415). The other one has the lock, saves its
// secret and lets go. This one waits, then keeps the secret of the other one.
$other = proc_open(
    [PHP_BINARY, '-r', <<<'PHP'
$p = new PDO(getenv('RT_DSN'), getenv('RT_USER'), (string)getenv('RT_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = 'fog_etag_' . md5(getenv('RT_DB') . '.webhookEndpoints.' . getenv('RT_ID'));
$p->query("SELECT GET_LOCK('$name', 5)")->fetchAll();
echo "ready\n";
sleep(1);
$p->exec("UPDATE `webhookEndpoints` SET `wepSecretEnc` = 'other' WHERE `wepID` = " . (int)getenv('RT_ID'));
$p->query("SELECT RELEASE_LOCK('$name')")->fetchAll();
PHP
    ],
    [1 => ['pipe', 'w']],
    $pipes,
    null,
    [
        'RT_DSN' => preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')) . ';dbname=' . $db,
        'RT_USER' => false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
        'RT_PASS' => (string)getenv('FOG_TEST_PASS'),
        'RT_ID' => (string)$id1,
        'RT_DB' => $db
    ]
);
$t->check('the other rotation has the lock', "ready\n" === fgets($pipes[1]));
$r = $req('POST', "/fog/api/v1/webhook/$id1/rotate");
fclose($pipes[1]);
proc_close($other);
$after = $row("SELECT * FROM `webhookEndpoints` WHERE `wepID` = $id1");
$t->check("the second rotation keeps the secret of the first (got {$r['status']}, {$after['wepPrevSecretEnc']})", 200 === $r['status'] && 'other' === $after['wepPrevSecretEnc']);

// ---- a missing key file: nothing saved, nothing changed.
$n = $count('SELECT COUNT(*) FROM `webhookEndpoints`');
foreach (['/fog/' => 400, '/fog/api/v1/' => 503] as $prefix => $unused) {
    $r = $req('POST', $prefix . 'webhook', ['url' => $endpointUrl], 1, null, $pkiNone);
    $t->check("{$prefix} create with no key file is 503 webhook.key_unavailable (got {$r['status']} {$r['body']})", 503 === $r['status'] && 'webhook.key_unavailable' === $code($r));
}
$t->check('and saved nothing', $n === $count('SELECT COUNT(*) FROM `webhookEndpoints`'));
$hashNow = $row("SELECT `wepSecretHash`, `wepSecretEnc` FROM `webhookEndpoints` WHERE `wepID` = $id1");
$r = $req('POST', "/fog/api/v1/webhook/$id1/rotate", null, 1, null, $pkiNone);
$t->check("rotate with no key file is 503 webhook.key_unavailable (got {$r['status']})", 503 === $r['status'] && 'webhook.key_unavailable' === $code($r));
$t->check('and the secret did not change', $hashNow === $row("SELECT `wepSecretHash`, `wepSecretEnc` FROM `webhookEndpoints` WHERE `wepID` = $id1"));

// ---- the URL guard.
foreach (['/fog/' => 400, '/fog/api/v1/' => 422] as $prefix => $status) {
    $r = $req('POST', $prefix . 'webhook', ['url' => 'http://127.0.0.1/hook']);
    $b = $json($r);
    $t->check("{$prefix} a loopback URL is $status (got {$r['status']} {$r['body']})", $status === $r['status'] && 'validation.invalid' === ($b['code'] ?? ''));
    $t->check("{$prefix} the refusal names the url field and the guard's reason", 'url' === ($b['errors'][0]['field'] ?? '') && '' !== (string)($b['errors'][0]['message'] ?? '') && false !== stripos((string)$b['errors'][0]['message'], '127.0.0.1'));
    $r = $req('POST', $prefix . 'webhook', ['url' => 'ftp://192.0.2.50/x']);
    $t->check("{$prefix} a URL that is not http or https is $status", $status === $r['status']);
}
$t->check('a refused create saved nothing', $n === $count('SELECT COUNT(*) FROM `webhookEndpoints`'));
$r = $req('PATCH', "/fog/api/v1/webhook/$id1", ['url' => 'http://127.0.0.1/hook']);
$t->check("an edit to a refused URL is 422 and the URL is kept (got {$r['status']})", 422 === $r['status'] && $endpointUrl === $row("SELECT `wepURL` FROM `webhookEndpoints` WHERE `wepID` = $id1")['wepURL']);

// ---- the other validation.
foreach (['/fog/' => 400, '/fog/api/v1/' => 422] as $prefix => $status) {
    foreach (
        [
            'an unknown field' => [['url' => $endpointUrl, 'bogus' => 1], 'validation.unknown_field', 'bogus'],
            'a client-chosen secret' => [['url' => $endpointUrl, 'secret' => 'abc'], 'validation.unknown_field', 'secret'],
            'a client-set owner' => [['url' => $endpointUrl, 'ownerID' => 2], 'validation.unknown_field', 'ownerID'],
            'a paused create' => [['url' => $endpointUrl, 'paused' => true], 'validation.unknown_field', 'paused'],
            'a missing url' => [['name' => 'x'], 'validation.required', 'url'],
            'an event that is not offered' => [['url' => $endpointUrl, 'events' => ['host.rebooted']], 'validation.invalid', 'events'],
            'events that are not a list' => [['url' => $endpointUrl, 'events' => 'task.failed'], 'validation.invalid', 'events'],
            'enabled that is not a boolean' => [['url' => $endpointUrl, 'enabled' => 'yes'], 'validation.invalid', 'enabled'],
        ] as $name => $case
    ) {
        $r = $req('POST', $prefix . 'webhook', $case[0]);
        $b = $json($r);
        $t->check("{$prefix} $name is $status {$case[1]} on {$case[2]} (got {$r['status']} {$r['body']})", $status === $r['status'] && $case[1] === ($b['code'] ?? '') && $case[2] === ($b['errors'][0]['field'] ?? ''));
    }
}
$r = $req('POST', '/fog/webhook', null);
$t->check('a create with no body is 400 request.body_not_object', 400 === $r['status'] && 'request.body_not_object' === $code($r));
$t->check('every refusal above saved nothing', $n === $count('SELECT COUNT(*) FROM `webhookEndpoints`'));

// ---- edit and resume.
foreach (['PATCH', 'PUT'] as $verb) {
    $r = $req($verb, "/fog/api/v1/webhook/$id1", ['name' => "by $verb", 'events' => ['task.*'], 'enabled' => false]);
    $b = $json($r);
    $t->check("$verb edit is 200 (got {$r['status']} {$r['body']})", 200 === $r['status'] && "by $verb" === ($b['name'] ?? '') && ['task.*'] === ($b['events'] ?? null) && false === ($b['enabled'] ?? null));
}
$r = $req('PATCH', '/fog/webhook/' . $id1, ['enabled' => true, 'events' => []]);
$t->check('an unversioned edit is 200 and an empty list is all events', 200 === $r['status'] && [] === ($json($r)['events'] ?? null) && 1 === $json($r)['enabled']);
$t->check('an empty edit changes nothing and is 200', 200 === $req('PATCH', "/fog/api/v1/webhook/$id1", new \stdClass())['status']);
// The body version (ADR 0051) is a field of v2 and of the page. These two
// APIs make a v1 webhook, and neither show the field, nor take it, nor
// change it.
$version = static function () use ($row, $id1) {
    return $row("SELECT `wepApiVersion` FROM `webhookEndpoints` WHERE `wepID` = $id1")['wepApiVersion'];
};
$t->check('a webhook made here is v1', 'v1' === $version());
$pdo->exec("UPDATE `webhookEndpoints` SET `wepApiVersion` = 'v2' WHERE `wepID` = $id1");
foreach (['/fog/' => 400, '/fog/api/v1/' => 422] as $prefix => $status) {
    foreach (['POST' => 'webhook', 'PUT' => "webhook/$id1", 'PATCH' => "webhook/$id1"] as $verb => $path) {
        $r = $req($verb, $prefix . $path, ['url' => $endpointUrl, 'apiVersion' => 'v1']);
        $b = $json($r);
        $t->check("{$prefix} $verb with apiVersion is $status validation.unknown_field (got {$r['status']} {$r['body']})", $status === $r['status'] && 'validation.unknown_field' === ($b['code'] ?? '') && 'apiVersion' === ($b['errors'][0]['field'] ?? ''));
    }
    $r = $req('PUT', $prefix . "webhook/$id1", ['name' => 'kept']);
    $t->check("{$prefix} PUT keeps the version and does not show it", 200 === $r['status'] && 'v2' === $version() && false === strpos($r['body'], 'apiVersion'));
    $t->check("{$prefix} no GET shows it", false === strpos($req('GET', $prefix . "webhook/$id1")['body'] . $req('GET', $prefix . 'webhook')['body'], 'apiVersion'));
}
$pdo->exec("UPDATE `webhookEndpoints` SET `wepPaused` = 1, `wepDeadCount` = 50 WHERE `wepID` = $id1");
$r = $req('PATCH', "/fog/api/v1/webhook/$id1", ['paused' => true]);
$t->check('paused true is refused: only the sender pauses', 422 === $r['status'] && 'paused' === ($json($r)['errors'][0]['field'] ?? ''));
$t->check('and the endpoint is still paused', 1 === $count("SELECT `wepPaused` FROM `webhookEndpoints` WHERE `wepID` = $id1") && 50 === $count("SELECT `wepDeadCount` FROM `webhookEndpoints` WHERE `wepID` = $id1"));
$r = $req('PATCH', "/fog/api/v1/webhook/$id1", ['paused' => false]);
$b = $json($r);
$t->check('paused false resumes and resets the dead count', 200 === $r['status'] && false === ($b['paused'] ?? null) && 0 === ($b['deadCount'] ?? -1) && 0 === $count("SELECT `wepPaused` + `wepDeadCount` FROM `webhookEndpoints` WHERE `wepID` = $id1"));
$pdo->exec("UPDATE `webhookEndpoints` SET `wepDeadCount` = 7 WHERE `wepID` = $id1");
$req('PATCH', "/fog/api/v1/webhook/$id1", ['paused' => false]);
$t->check('paused false on an endpoint that is not paused leaves the dead count', 7 === $count("SELECT `wepDeadCount` FROM `webhookEndpoints` WHERE `wepID` = $id1"));
$pdo->exec("UPDATE `webhookEndpoints` SET `wepDeadCount` = 0 WHERE `wepID` = $id1");

// ---- test send: one delivery, this endpoint only, no fan-out.
$events0 = $count('SELECT COUNT(*) FROM `webhookEvents`');
$r = $req('POST', "/fog/api/v1/webhook/$id1/test");
$b = $json($r);
$t->check("test send is 202 with the delivery id (got {$r['status']} {$r['body']})", 202 === $r['status'] && ($b['id'] ?? 0) > 0 && 'pending' === ($b['state'] ?? ''));
$t->check('it made one event and one delivery', $events0 + 1 === $count('SELECT COUNT(*) FROM `webhookEvents`') && 1 === $count('SELECT COUNT(*) FROM `webhookDeliveries`'));
$d = $row('SELECT * FROM `webhookDeliveries`');
$e = $row('SELECT * FROM `webhookEvents` WHERE `wevID` = ' . (int)$d['wdlEventID']);
$payload = json_decode((string)$e['wevPayload'], true);
$t->check('the delivery is pending, due, for this endpoint only', $id1 === (int)$d['wdlEndpointID'] && 'pending' === $d['wdlState'] && 0 === (int)$d['wdlAttempts'] && null !== $d['wdlNextAttempt'] && (int)($b['id'] ?? 0) === (int)$d['wdlID']);
$t->check('the event is webhook.test, fanned out, with the endpoint id in data', 'webhook.test' === $e['wevWireName'] && 1 === (int)$e['wevFannedOut'] && ['endpoint' => $id1] === ($payload['data'] ?? null) && 'webhook.test' === ($payload['type'] ?? '') && $e['wevUuid'] === ($payload['id'] ?? ''));
$t->check('the payload is the outbox envelope: id, type, occurredAt Z, data', ['id', 'type', 'occurredAt', 'data'] === array_keys($payload) && 1 === preg_match('/Z$/', (string)$payload['occurredAt']));
$t->check('a second endpoint got no delivery', 0 === $count("SELECT COUNT(*) FROM `webhookDeliveries` WHERE `wdlEndpointID` = $id2"));
$req('POST', "/fog/webhook/$id1/test");
$t->check('a second send makes a second event and delivery (the unique key holds)', 2 === $count('SELECT COUNT(*) FROM `webhookDeliveries`') && 2 === $count("SELECT COUNT(*) FROM `webhookEvents` WHERE `wevWireName` = 'webhook.test'"));

// ---- redeliver and the delivery list.
$pdo->exec('DELETE FROM `webhookDeliveries`');
$pdo->exec('DELETE FROM `webhookEvents`');
$ev = $pdo->prepare("INSERT INTO `webhookEvents` (`wevUuid`, `wevTaskID`, `wevWireName`, `wevPayload`, `wevOccurredAt`, `wevFannedOut`) VALUES (?, ?, 'task.failed', '{}', NOW(), 1)");
$dl = $pdo->prepare('INSERT INTO `webhookDeliveries` (`wdlEventID`, `wdlEndpointID`, `wdlState`, `wdlAttempts`, `wdlNextAttempt`) VALUES (?, ?, ?, ?, NULL)');
$at = $pdo->prepare('INSERT INTO `webhookAttempts` (`watDeliveryID`, `watTime`, `watStatus`, `watDurationMs`, `watResponse`, `watError`) VALUES (?, NOW(), ?, ?, ?, ?)');
$delivery = [];
foreach ([['dead', 6], ['delivered', 1], ['pending', 0]] as $i => $s) {
    $ev->execute(['00000000-0000-4000-8000-00000000000' . $i, 100 + $i]);
    $dl->execute([(int)$pdo->lastInsertId(), $id1, $s[0], $s[1]]);
    $delivery[$s[0]] = (int)$pdo->lastInsertId();
}
$at->execute([$delivery['dead'], 500, 120, 'first answer', '']);
$at->execute([$delivery['dead'], 503, 250, 'upstream said: <b>down</b>', 'late failure']);
$at->execute([$delivery['delivered'], 200, 30, null, '']);
// A pending delivery waits for its next attempt: a stored, zone-less value.
$pdo->exec("UPDATE `webhookDeliveries` SET `wdlNextAttempt` = '2026-03-04 05:06:07' WHERE `wdlID` = " . $delivery['pending']);
foreach (['/fog/' => false, '/fog/api/v1/' => true] as $prefix => $v1) {
    $r = $req('GET', $prefix . "webhook/$id1/deliveries");
    $b = $json($r);
    $rows = $b['data'] ?? [];
    $t->check("{$prefix} deliveries is 200 with three rows, newest first (got {$r['status']})", 200 === $r['status'] && [$delivery['pending'], $delivery['delivered'], $delivery['dead']] === array_column($rows, 'id'));
    $deadRow = $rows[2] ?? [];
    $t->check("{$prefix} a row has the delivery id, event id, type, state, attempts, next attempt, last status and duration", ['id', 'eventId', 'type', 'state', 'attemptCount', 'nextAttempt', 'lastStatus', 'lastDurationMs', 'attempts'] === array_slice(array_keys($deadRow), 0, 9) && 'dead' === $deadRow['state'] && 2 === $deadRow['attemptCount'] && 'task.failed' === $deadRow['type'] && 503 === $deadRow['lastStatus'] && 250 === $deadRow['lastDurationMs'] && null === $deadRow['nextAttempt']);
    $t->check("{$prefix} the caller with edit sees the last response snippet", 'upstream said: <b>down</b>' === ($deadRow['lastResponse'] ?? null));
    $list = $deadRow['attempts'] ?? [];
    $t->check("{$prefix} attempts lists every attempt, newest first, with time, status, duration, error and response", 2 === count($list) && [503, 500] === array_column($list, 'status') && [250, 120] === array_column($list, 'durationMs') && ['late failure', ''] === array_column($list, 'error') && 'upstream said: <b>down</b>' === ($list[0]['response'] ?? null) && 'first answer' === ($list[1]['response'] ?? null));
    // #2818: v1 sends the two times as zoned RFC 3339 (like every v1
    // date-time); the unversioned wire (ADR 0050) keeps the stored string.
    $wire = $v1 ? '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/' : '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/';
    $t->check("{$prefix} attempts[].time is " . ($v1 ? 'zoned ISO-8601 (...Z)' : 'the stored string'), 1 === preg_match($wire, (string)($list[0]['time'] ?? '')) && 1 === preg_match($wire, (string)($list[1]['time'] ?? '')));
    if ($v1) {
        $t->check("{$prefix} nextAttempt is zoned ISO-8601 (...Z) for a pending delivery", 1 === preg_match($wire, (string)($rows[0]['nextAttempt'] ?? '')));
    } else {
        $t->check("{$prefix} nextAttempt is the stored string for a pending delivery", '2026-03-04 05:06:07' === ($rows[0]['nextAttempt'] ?? null));
    }
    $t->check("{$prefix} a delivery with no attempt has an empty attempts list", [] === ($rows[0]['attempts'] ?? null));
    $t->check("{$prefix} a delivery with no attempt has null last status and duration", array_key_exists('lastStatus', $rows[0] ?? []) && null === $rows[0]['lastStatus'] && null === $rows[0]['lastDurationMs']);
}
$b = $json($req('GET', "/fog/api/v1/webhook/$id1/deliveries?start=1&length=1"));
$t->check('the page parameters page the list', 1 === count($b['data'] ?? []) && $delivery['delivered'] === ($b['data'][0]['id'] ?? 0) && 1 === ($b['page']['start'] ?? -1) && is_string($b['links']['next'] ?? null));
$view = $json($req('GET', "/fog/api/v1/webhook/$id1/deliveries", null, 1, 'webhook.view'));
$t->check('a caller with view only has neither the response nor the error key in any attempt, and the error text is nowhere in the answer', 2 === count($view['data'][2]['attempts'] ?? []) && !array_key_exists('response', $view['data'][2]['attempts'][0] ?? ['response' => 1]) && !array_key_exists('response', $view['data'][2]['attempts'][1] ?? ['response' => 1]) && !array_key_exists('error', $view['data'][2]['attempts'][0] ?? ['error' => 1]) && !array_key_exists('error', $view['data'][2]['attempts'][1] ?? ['error' => 1]) && false === strpos(json_encode($view), 'late failure'));
$t->check('a caller with view only has no lastResponse key at all', 3 === count($view['data'] ?? []) && !array_key_exists('lastResponse', $view['data'][2] ?? ['lastResponse' => 1]) && false === strpos(json_encode($view), 'upstream said'));
$edit = $json($req('GET', "/fog/webhook/$id1/deliveries", null, 1, 'webhook.view,webhook.edit'));
$t->check('and one that holds edit has it', 'upstream said: <b>down</b>' === ($edit['data'][2]['lastResponse'] ?? null));

$r = $req('POST', '/fog/api/v1/webhook/delivery/' . $delivery['pending'] . '/redeliver');
$t->check("redeliver of a pending delivery is 409 request.conflict (got {$r['status']})", 409 === $r['status'] && 'request.conflict' === $code($r));
foreach (['dead' => '/fog/', 'delivered' => '/fog/api/v1/'] as $state => $prefix) {
    $r = $req('POST', $prefix . 'webhook/delivery/' . $delivery[$state] . '/redeliver');
    $d = $row('SELECT * FROM `webhookDeliveries` WHERE `wdlID` = ' . $delivery[$state]);
    $t->check("redeliver of a $state delivery is 202 and pending again with 0 attempts, due now (got {$r['status']} {$r['body']})", 202 === $r['status'] && 'pending' === $d['wdlState'] && 0 === (int)$d['wdlAttempts'] && null !== $d['wdlNextAttempt'] && $delivery[$state] === ($json($r)['id'] ?? 0));
}
// A redeliver sets wdlAttempts to 0 (the retry schedule restarts), but the two
// attempts already made stay in the history: attemptCount counts the rows.
$after = $json($req('GET', "/fog/api/v1/webhook/$id1/deliveries"));
$deadAfter = [];
foreach ($after['data'] ?? [] as $candidate) {
    if ($delivery['dead'] === ($candidate['id'] ?? 0)) {
        $deadAfter = $candidate;
    }
}
$t->check('after a redeliver (wdlAttempts 0) the delivery with 2 attempt rows reports attemptCount 2', 'pending' === ($deadAfter['state'] ?? '') && 2 === count($deadAfter['attempts'] ?? []) && 2 === ($deadAfter['attemptCount'] ?? -1));
$t->check('redeliver of an unknown delivery is 404', 404 === $req('POST', '/fog/api/v1/webhook/delivery/99999/redeliver')['status']);

// ---- delete takes the deliveries and the attempts with it.
$r = $req('DELETE', "/fog/api/v1/webhook/$id1");
$t->check("delete is 200 (got {$r['status']} {$r['body']})", 200 === $r['status']);
$t->check('the endpoint, its deliveries and its attempts are gone', 0 === $count("SELECT COUNT(*) FROM `webhookEndpoints` WHERE `wepID` = $id1") && 0 === $count('SELECT COUNT(*) FROM `webhookDeliveries`') && 0 === $count('SELECT COUNT(*) FROM `webhookAttempts`'));
$t->check('another endpoint is untouched', 1 === $count("SELECT COUNT(*) FROM `webhookEndpoints` WHERE `wepID` = $id2"));

// ---- the permission matrix, and visibility. A fresh pair of endpoints:
// $mine is owned by user 1, $theirs by user 2.
$pdo->exec('DELETE FROM `webhookEndpoints`');
$pdo->exec('DELETE FROM `webhookEvents`');
$mine = (int)($json($req('POST', '/fog/webhook', ['url' => $endpointUrl, 'name' => 'mine'], 1))['id'] ?? 0);
$theirs = (int)($json($req('POST', '/fog/webhook', ['url' => $endpointUrl, 'name' => 'theirs'], 2))['id'] ?? 0);
$t->check('the owners are the callers', $mine > 0 && $theirs > 0 && 1 === $ownerOf($mine) && 2 === $ownerOf($theirs));
$ev->execute(['11111111-1111-4111-8111-111111111111', 900]);
$theirEvent = (int)$pdo->lastInsertId();
$dl->execute([$theirEvent, $theirs, 'dead', 6]);
$theirDelivery = (int)$pdo->lastInsertId();
$dl->execute([$theirEvent, $mine, 'dead', 6]);
$myDelivery = (int)$pdo->lastInsertId();
$snapshot = static function () use ($pdo) {
    return json_encode([
        $pdo->query('SELECT * FROM `webhookEndpoints` ORDER BY `wepID`')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM `webhookDeliveries` ORDER BY `wdlID`')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT COUNT(*) FROM `webhookEvents`')->fetchColumn(),
    ]);
};
$routes = [
    'list' => ['GET', 'webhook', null, 'view'],
    'get' => ['GET', "webhook/$mine", null, 'view'],
    'deliveries' => ['GET', "webhook/$mine/deliveries", null, 'view'],
    'create' => ['POST', 'webhook', ['url' => $endpointUrl], 'create'],
    'update' => ['PATCH', "webhook/$mine", ['name' => 'changed'], 'edit'],
    'put' => ['PUT', "webhook/$mine", ['name' => 'changed'], 'edit'],
    'rotate' => ['POST', "webhook/$mine/rotate", null, 'edit'],
    'test' => ['POST', "webhook/$mine/test", null, 'edit'],
    'redeliver' => ['POST', "webhook/delivery/$myDelivery/redeliver", null, 'edit'],
    'delete' => ['DELETE', "webhook/$mine", null, 'delete'],
];
// While a rotation holds the lock, a hidden webhook answers as a missing one
// does, and does not wait.
foreach ([$mine, $theirs, 99999] as $id) {
    $lock = 'fog_etag_' . md5("$db.webhookEndpoints.$id");
    $pdo->query("SELECT GET_LOCK('$lock', 5)")->fetchAll();
    $start = microtime(true);
    $r = $req('POST', "/fog/api/v1/webhook/$id/rotate", null, 1, 'webhook.view,webhook.edit');
    $waited = microtime(true) - $start > 4;
    $pdo->query("SELECT RELEASE_LOCK('$lock')")->fetchAll();
    $what = $id === $mine ? 'own' : ($id === $theirs ? 'hidden' : 'missing');
    $expected = $id === $mine ? 503 : 404;
    $t->check("rotate of the $what webhook under a held lock is $expected (got {$r['status']})", $expected === $r['status'] && ($id === $mine) === $waited);
}
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    // No webhook permission: every route is 403 and nothing is written.
    $snap = $snapshot();
    foreach ($routes as $name => $route) {
        $r = $req($route[0], $prefix . $route[1], $route[2], 1, 'host.view');
        $t->check("{$prefix} $name with no webhook permission is 403 (got {$r['status']})", 403 === $r['status'] && 'auth.forbidden' === $code($r));
    }
    $t->check("{$prefix} and the refusals wrote nothing", $snap === $snapshot());
    // View only: the reads work, every write is 403 and writes nothing.
    foreach ($routes as $name => $route) {
        $r = $req($route[0], $prefix . $route[1], $route[2], 1, 'webhook.view');
        if ('view' === $route[3]) {
            $t->check("{$prefix} $name with view only is 200 (got {$r['status']})", 200 === $r['status']);
        } else {
            $t->check("{$prefix} $name with view only is 403 (got {$r['status']})", 403 === $r['status'] && 'auth.forbidden' === $code($r));
        }
    }
    $t->check("{$prefix} and the view-only writes wrote nothing", $snap === $snapshot());
    // Each single permission opens exactly its own routes.
    foreach (['create', 'edit', 'delete'] as $perm) {
        foreach (['update', 'rotate', 'test', 'redeliver', 'create', 'delete'] as $name) {
            $route = $routes[$name];
            if ('delete' === $name) {
                continue;
            }
            $r = $req($route[0], $prefix . $route[1], $route[2], 1, 'webhook.' . $perm);
            $allowed = $perm === $route[3];
            $t->check("{$prefix} $name with only webhook.$perm is " . ($allowed ? 'not 403' : '403'), $allowed ? 403 !== $r['status'] : 403 === $r['status']);
        }
    }
}
// The delete permission alone deletes (last, it removes the row).
$r = $req('DELETE', "/fog/api/v1/webhook/$mine", null, 1, 'webhook.delete');
$t->check('delete with only webhook.delete is 200', 200 === $r['status'] && 0 === $count("SELECT COUNT(*) FROM `webhookEndpoints` WHERE `wepID` = $mine"));
// The single-permission cases above made rows (an allowed create, an allowed
// test). Start the visibility cases from a known state.
$pdo->exec('DELETE FROM `webhookDeliveries`');
$pdo->exec('DELETE FROM `webhookEvents`');
$pdo->exec('DELETE FROM `webhookEndpoints`');
$mine = (int)($json($req('POST', '/fog/webhook', ['url' => $endpointUrl, 'name' => 'mine'], 1))['id'] ?? 0);
$theirs = (int)($json($req('POST', '/fog/webhook', ['url' => $endpointUrl, 'name' => 'theirs'], 2))['id'] ?? 0);
$ev->execute(['22222222-2222-4222-8222-222222222222', 901]);
$theirEvent = (int)$pdo->lastInsertId();
$dl->execute([$theirEvent, $theirs, 'dead', 6]);
$theirDelivery = (int)$pdo->lastInsertId();
$dl->execute([$theirEvent, $mine, 'dead', 6]);
$myDelivery = (int)$pdo->lastInsertId();

// A rotation while another request has the lock. The lock is held through each
// request, so a hidden id that waited for it would answer 503, not 404.
$busy = [];
foreach ([1, 2] as $owner) {
    $busy[$owner] = 1000000 + 10 * getmypid() + $owner;
    $pdo->exec("INSERT INTO `webhookEndpoints` (`wepID`, `wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretHash`, `wepSecretEnc`) VALUES ({$busy[$owner]}, $owner, 'busy', '$endpointUrl', '[]', 'h', 'e')");
    $lock = 'fog_etag_' . md5("$db.webhookEndpoints.{$busy[$owner]}");
    $pdo->query("SELECT GET_LOCK('$lock', 5)")->fetchAll();
}
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    $r = $req('POST', $prefix . "webhook/{$busy[2]}/rotate", null, 1, $all);
    $miss = $req('POST', $prefix . 'webhook/987654/rotate', null, 1, $all);
    $t->check("{$prefix} rotate of a hidden endpoint does not wait for its lock (got {$r['status']} {$r['body']})", 404 === $r['status'] && 'webhook.not_found' === $code($r));
    $t->check("{$prefix} and reads as a real miss", 404 === $miss['status'] && array_keys($json($r)) === array_keys($json($miss)) && ($json($r)['detail'] ?? 1) === ($json($miss)['detail'] ?? 2));
    $r = $req('POST', $prefix . "webhook/{$busy[1]}/rotate", null, 1, $all);
    $t->check("{$prefix} rotate of a busy endpoint is 503 server.busy (got {$r['status']} {$r['body']})", 503 === $r['status'] && 'server.busy' === $code($r) && '1' === ($r['headers']['retry-after'] ?? ''));
}
$t->check('and no secret changed', 2 === $count("SELECT COUNT(*) FROM `webhookEndpoints` WHERE `wepName` = 'busy' AND `wepSecretEnc` = 'e'"));
foreach ($busy as $id) {
    $lock = 'fog_etag_' . md5("$db.webhookEndpoints.$id");
    $pdo->query("SELECT RELEASE_LOCK('$lock')")->fetchAll();
}
$pdo->exec("DELETE FROM `webhookEndpoints` WHERE `wepName` = 'busy'");

// Visibility: user 1 holds all four permissions and owns $mine, not $theirs.
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    $snap = $snapshot();
    $foreign = [
        'get' => ['GET', "webhook/$theirs", null],
        'update' => ['PATCH', "webhook/$theirs", ['name' => 'taken']],
        'put' => ['PUT', "webhook/$theirs", ['name' => 'taken']],
        'rotate' => ['POST', "webhook/$theirs/rotate", null],
        'test' => ['POST', "webhook/$theirs/test", null],
        'deliveries' => ['GET', "webhook/$theirs/deliveries", null],
        'redeliver' => ['POST', "webhook/delivery/$theirDelivery/redeliver", null],
        'delete' => ['DELETE', "webhook/$theirs", null],
    ];
    foreach ($foreign as $name => $route) {
        $r = $req($route[0], $prefix . $route[1], $route[2], 1, $all);
        $miss = $req('GET', $prefix . 'webhook/987654', null, 1, $all);
        $t->check("{$prefix} $name of another owner's endpoint is 404 (got {$r['status']} {$r['body']})", 404 === $r['status'] && 'webhook.not_found' === $code($r));
        $t->check("{$prefix} $name of another owner's endpoint reads as a real miss, member for member", 404 === $miss['status'] && array_keys($json($r)) === array_keys($json($miss)) && ($json($r)['detail'] ?? 1) === ($json($miss)['detail'] ?? 2));
    }
    $t->check("{$prefix} the refusals changed nothing", $snap === $snapshot());
    $l = $json($req('GET', $prefix . 'webhook', null, 1, $all));
    $names = array_column($l['data'] ?? [], 'name');
    $t->check("{$prefix} the owner's list holds only its own endpoint (got " . implode(',', $names) . ')', ['mine'] === $names);
}
$l = $json($req('GET', '/fog/api/v1/webhook', null, 2));
$t->check('a holder of * lists every endpoint', 2 === count($l['data'] ?? []) && ['mine', 'theirs'] === array_column($l['data'], 'name'));
$t->check('and reads, edits and tests another owner\'s endpoint', 200 === $req('GET', "/fog/api/v1/webhook/$mine", null, 2)['status'] && 200 === $req('PATCH', "/fog/api/v1/webhook/$mine", ['name' => 'by admin'], 2)['status'] && 202 === $req('POST', "/fog/api/v1/webhook/$mine/test", null, 2)['status'] && 202 === $req('POST', "/fog/api/v1/webhook/delivery/$myDelivery/redeliver", null, 2)['status']);
$t->check('the endpoint stays owned by its owner', 1 === $ownerOf($mine));

// ---- both OpenAPI documents describe every route and verb.
$expected = [
    '/webhook' => ['get', 'post'],
    '/webhook/{id}' => ['get', 'put', 'patch', 'delete'],
    '/webhook/{id}/rotate' => ['post'],
    '/webhook/{id}/test' => ['post'],
    '/webhook/{id}/deliveries' => ['get'],
    '/webhook/delivery/{id}/redeliver' => ['post'],
];
$permissionOf = ['get' => 'webhook.view', 'post' => 'webhook.create', 'put' => 'webhook.edit', 'patch' => 'webhook.edit', 'delete' => 'webhook.delete'];
foreach (['/fog/system/openapi' => false, '/fog/api/v1/system/openapi' => true] as $uri => $v1) {
    $r = $req('GET', $uri, null, 2);
    $doc = $json($r);
    $label = $v1 ? 'v1' : 'unversioned';
    $t->check("the $label document is served (got {$r['status']})", 200 === $r['status'] && isset($doc['paths']));
    foreach ($expected as $path => $verbs) {
        foreach ($verbs as $verb) {
            $op = $doc['paths'][$path][$verb] ?? null;
            $t->check("the $label document has $verb $path", is_array($op));
            if ('post' === $verb && '/webhook' === $path) {
                $t->check("the $label create documents " . ($v1 ? '201 with Location' : '200'), $v1 ? isset($op['responses']['201']['headers']['Location']) && !isset($op['responses']['200']) : isset($op['responses']['200']) && !isset($op['responses']['201']));
            }
            if (is_array($op) && 'post' === $verb && '/webhook' !== $path && 'rotate' !== substr($path, -6)) {
                $t->check("the $label $path answers 202", isset($op['responses']['202']));
            }
        }
    }
    $t->check("the $label document names the webhook permission of each verb", 'webhook.view' === ($doc['paths']['/webhook']['get']['x-fog-permission'] ?? '') && 'webhook.create' === ($doc['paths']['/webhook']['post']['x-fog-permission'] ?? '') && 'webhook.edit' === ($doc['paths']['/webhook/{id}/rotate']['post']['x-fog-permission'] ?? '') && 'webhook.delete' === ($doc['paths']['/webhook/{id}']['delete']['x-fog-permission'] ?? ''));
    $t->check("the $label create and rotate say the secret is shown once", false !== strpos((string)($doc['paths']['/webhook']['post']['description'] ?? ''), 'once') && false !== strpos((string)($doc['paths']['/webhook/{id}/rotate']['post']['description'] ?? ''), 'once'));
    $schemas = $doc['components']['schemas'] ?? [];
    $t->check("the $label document has the webhook schemas", isset($schemas['Webhook'], $schemas['WebhookCreated'], $schemas['WebhookDelivery'], $schemas['WebhookQueued'], $schemas['WebhookPage'], $schemas['WebhookDeliveryPage']));
    $attemptProps = $schemas['WebhookDelivery']['properties']['attempts']['items']['properties'] ?? [];
    $t->check("the $label WebhookDelivery schema has attemptCount and an attempts array of time, status, durationMs, error and response", 'integer' === ($schemas['WebhookDelivery']['properties']['attemptCount']['type'] ?? '') && 'array' === ($schemas['WebhookDelivery']['properties']['attempts']['type'] ?? '') && ['time', 'status', 'durationMs', 'error', 'response'] === array_keys($attemptProps));
    $t->check("the $label Webhook schema has no stored secret field and only WebhookCreated has `secret`", !isset($schemas['Webhook']['properties']['secret'], $schemas['Webhook']['properties']['secretHash'], $schemas['Webhook']['properties']['secretEnc'], $schemas['Webhook']['properties']['prevSecretEnc']) && isset($schemas['WebhookCreated']['properties']['secret']));
    $t->check("the $label document types the flags for its prefix", ($v1 ? 'boolean' : 'integer') === ($schemas['Webhook']['properties']['enabled']['type'] ?? ''));
}
$doc = $json($req('GET', '/fog/api/v1/system/openapi', null, 2));
$ids = [];
foreach ($expected as $path => $verbs) {
    foreach ($verbs as $verb) {
        $ids[] = (string)($doc['paths'][$path][$verb]['operationId'] ?? '');
    }
}
$t->check('every operation id is Webhook_<Action>, and each is unique (got ' . implode(',', $ids) . ')', 10 === count(array_unique($ids)) && 10 === count(preg_grep('/^Webhook_[A-Za-z]+$/', $ids)));

$t->finish();
