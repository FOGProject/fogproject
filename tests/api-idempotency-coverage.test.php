<?php
/**
 * Idempotency-Key reaches every state-changing POST (#3216).
 *
 * 1. Every core POST route name is in Route::IDEMPOTENT_POST_ROUTES (the
 *    dispatcher reads the key) or Route::IDEMPOTENT_POST_EXCLUDED (with a
 *    reason), never both. A new POST route fails here until it is sorted.
 * 2. A multipart body (php://input is empty) is fingerprinted from its form
 *    fields and files, so one key sent with another file is a mismatch, not
 *    a replay.
 * 3. With FOG_TEST_DSN: POST /{class}/import and /system/savedfilters are
 *    replayed with Idempotent-Replayed, run once, and a reused key with
 *    another body answers 422 idempotency.key_reused.
 *
 * Usage: [FOG_TEST_DSN=...] php tests/api-idempotency-coverage.test.php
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
require_once __DIR__ . '/lib/route-source.php';

use FOG\Router\Route;

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();
FogTestHarness::boot('api-idempotency-coverage');

// 1. Every POST route name is sorted. -------------------------------------
$src = fogRouteSource();
preg_match_all(
    '/_registerRoute\(\s*\$r,\s*\'([A-Z|]+)\',\s*[^;]*?\[__CLASS__,\s*\'\w+\'\],\s*\'(\w+)\'\s*\)/s',
    $src,
    $m,
    PREG_SET_ORDER
);
$posts = [];
foreach ($m as $reg) {
    if (in_array('POST', explode('|', $reg[1]), true)) {
        $posts[$reg[2]] = true;
    }
}
$t->check('the scan finds the POST routes (' . count($posts) . ')', count($posts) >= 30 && isset($posts['create'], $posts['join'], $posts['oauthtoken']));
// Read at run time: the test checks the lists, so it must not let the
// analyzer fold them into constants.
$in = (array)(new \ReflectionClassConstant(Route::class, 'IDEMPOTENT_POST_ROUTES'))->getValue();
$out = (array)(new \ReflectionClassConstant(Route::class, 'IDEMPOTENT_POST_EXCLUDED'))->getValue();
foreach (array_keys($posts) as $name) {
    $t->check("POST route '$name' is sorted exactly once", isset($in[$name]) xor isset($out[$name]));
}
foreach (array_keys($in + $out) as $name) {
    $t->check("listed name '$name' is a POST route", isset($posts[$name]));
}
foreach (['oauthtoken', 'agenttokenmint', 'imagepin', 'multicastsessionpin', 'imagetransfergrant', 'webhookcreate', 'webhookrotate'] as $secret) {
    $t->check("'$secret' answers a secret and is never replayed", isset($out[$secret]) && !isset($in[$secret]));
}
foreach (['join', 'classimport', 'snapinCreateWithFile', 'imagerestore', 'imagewimimport', 'imagewimedition', 'imageenginechange', 'imageengineretry', 'imageenginecancel',
    'imagepoolmove', 'imagepoolretry', 'imagepoolcancel', 'networkleaseimport', 'storagepoolcreate'] as $named) {
    $t->check("the brief's '$named' reads the key", isset($in[$named]));
}
$t->check('the dispatcher reads the list', 1 === preg_match('/IDEMPOTENT_POST_ROUTES\s*\)\s*\)\s*\{\s*(?:self|Route\w*)::_idempotencyBegin\(\);/', $src));

// 2. The multipart fingerprint. --------------------------------------------
$body = new \ReflectionMethod('FOG\Router\RouteEntityWrite', '_idempotencyBody');
$body->setAccessible(true);
$fp = static function (array $post, array $files, $key = 'k') use ($body) {
    $_POST = $post;
    $_FILES = $files;
    if (null === $key) {
        unset($_SERVER['HTTP_IDEMPOTENCY_KEY']);
    } else {
        $_SERVER['HTTP_IDEMPOTENCY_KEY'] = $key;
    }

    return (string)$body->invoke(null);
};
$file = static function ($name, $size) {
    return ['snapin' => ['name' => $name, 'size' => $size, 'tmp_name' => '/nonexistent', 'error' => 0, 'type' => 'application/octet-stream']];
};
$a = $fp(['name' => 'one', 'file' => 'x'], $file('a.exe', 10));
$t->check('a multipart body is not empty', '' !== $a && 0 === strpos($a, "multipart\n"));
$t->check('the same form and file give the same fingerprint body', $a === $fp(['file' => 'x', 'name' => 'one'], $file('a.exe', 10)));
$t->check('another form field gives another body', $a !== $fp(['name' => 'two', 'file' => 'x'], $file('a.exe', 10)));
$t->check('another file name gives another body', $a !== $fp(['name' => 'one', 'file' => 'x'], $file('b.exe', 10)));
$t->check('another file size gives another body', $a !== $fp(['name' => 'one', 'file' => 'x'], $file('a.exe', 11)));
$t->check('no key: no files are read and the body is the raw body', '' === $fp(['name' => 'one'], $file('a.exe', 10), null));
$t->check('a multi-file field is read', $fp([], ['f' => ['name' => ['a', 'b'], 'size' => [1, 2], 'tmp_name' => ['/x', '/y'], 'error' => [0, 0]]]) !== $fp([], ['f' => ['name' => ['a', 'c'], 'size' => [1, 2], 'tmp_name' => ['/x', '/y'], 'error' => [0, 0]]]));
$_POST = $_FILES = [];
unset($_SERVER['HTTP_IDEMPOTENCY_KEY']);

// 2b. The v1 document names the header on each of them. -------------------
FogTestHarness::fakeDb();
$ref = ['$ref' => '#/components/parameters/IdempotencyKey'];
$v1 = \FOG\Router\OpenAPI::document(true);
$plainDoc = \FOG\Router\OpenAPI::document(false);
$t->check('no internal marker reaches either document', false === strpos(json_encode($v1) . json_encode($plainDoc), \FOG\Router\OpenAPI::IDEMPOTENT_MARK));
foreach (
    [
        '/{class}/join' => null, '/{class}/import' => null,
        '/snapin/createwithfile' => null, '/storagegroup/{id}/uploadsnapinfiles' => null,
        '/image/{id}/generations/{gen}/restore' => null, '/image/{id}/verify' => null,
        '/network/leases/import' => null, '/webhook/{id}/test' => null,
        '/webhook/delivery/{id}/redeliver' => null, '/system/savedfilters' => null,
    ] as $want => $unused
) {
    $found = [];
    $re = '#^' . str_replace(['\\{class\\}', '\\{id\\}', '\\{gen\\}'], ['\\w+', '\\{[^}]+\\}', '\\{[^}]+\\}'], preg_quote($want, '#')) . '$#';
    foreach ($v1['paths'] as $path => $item) {
        if (isset($item['post']) && preg_match($re, $path)) {
            $found[] = in_array($ref, $item['post']['parameters'] ?? [], true) && isset($item['post']['responses']['422']);
        }
    }
    $t->check("v1 POST $want documents Idempotency-Key and its 422 (" . count($found) . ' paths)', count($found) > 0 && !in_array(false, $found, true));
}
foreach ($v1['paths'] as $path => $item) {
    if (preg_match('#/join$#', $path) && isset($item['put'])) {
        $t->check("v1 PUT $path does not claim the key", !in_array($ref, $item['put']['parameters'] ?? [], true));
        break;
    }
}
foreach (['/webhook' => 'post', '/webhook/{id}/rotate' => 'post'] as $path => $verb) {
    $t->check("v1 $verb $path (answers a secret) does not document the key", isset($v1['paths'][$path][$verb]) && !in_array($ref, $v1['paths'][$path][$verb]['parameters'] ?? [], true));
}

// 3. Real requests. --------------------------------------------------------
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP the DB half: FOG_TEST_DSN not set\n";
    $t->finish();
}
$db = wsafeSetup();
$pdo = wsafePdo($db);
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$post = static function ($uri, $payload, $key, $type = 'application/json') use ($db) {
    $headers = ['CONTENT_TYPE' => $type];
    if (null !== $key) {
        $headers['HTTP_IDEMPOTENCY_KEY'] = $key;
    }

    return wsafeRequest(__FILE__, $db, 'POST', $uri, $payload, $headers);
};
$reason = static function ($r) {
    return (string)(json_decode($r['body'], true)['code'] ?? '');
};

foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    $name = 'idem-import-' . $label;
    $csv = "name,shortName\n$name,s$label\n";
    $first = $post("$prefix/module/import", $csv, "k-import-$label", 'text/csv');
    $again = $post("$prefix/module/import", $csv, "k-import-$label", 'text/csv');
    $t->check("$label import runs ({$first['status']})", $first['status'] < 300 && !isset($first['headers']['idempotent-replayed']));
    $t->check("$label import repeat is replayed with the same body", 'true' === ($again['headers']['idempotent-replayed'] ?? '') && $first['body'] === $again['body'] && $first['status'] === $again['status']);
    $t->check("$label import ran once", 1 === $count("SELECT COUNT(*) FROM `modules` WHERE `name` = '$name'"));
    $other = $post("$prefix/module/import", "name,shortName\nother-$label,o$label\n", "k-import-$label", 'text/csv');
    $t->check("$label import: the key with another CSV answers 422 idempotency.key_reused", 422 === $other['status'] && 'idempotency.key_reused' === $reason($other));
    $t->check("$label import: the refused CSV imported nothing", 0 === $count("SELECT COUNT(*) FROM `modules` WHERE `name` = 'other-$label'"));

    $filter = json_encode(['table' => 'host', 'name' => "f-$label", 'value' => '{}']);
    $f1 = $post("$prefix/system/savedfilters", $filter, "k-filter-$label");
    $f2 = $post("$prefix/system/savedfilters", $filter, "k-filter-$label");
    $t->check("$label savedfilters repeat is replayed ({$f1['status']})", $f1['status'] < 300 && 'true' === ($f2['headers']['idempotent-replayed'] ?? '') && $f1['body'] === $f2['body']);
}
$rows = $count('SELECT COUNT(*) FROM `apiIdempotencyKeys`');
$plain = $post('/fog/module/import', "name,shortName\nnokey,nk\n", null, 'text/csv');
$t->check('an import with no key runs and stores no key row', $plain['status'] < 300 && $rows === $count('SELECT COUNT(*) FROM `apiIdempotencyKeys`'));

$t->finish();
