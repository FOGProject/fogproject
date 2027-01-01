<?php
/**
 * A request body on /api/v2 has at most 8,388,608 bytes (#4409).
 *
 * Each case is one request through the real router (a php-cgi child) against
 * a scratch database (tests/lib/api-write-safety-db.php):
 *
 *  - a body of the limit is accepted, and one more byte is a 413
 *    request.too_large that writes nothing, on POST, PATCH, PUT and DELETE;
 *  - the Idempotency-Key of a refused POST can be used again;
 *  - the path is checked before the body, but a POST reads its body first;
 *  - a GET does not read its body;
 *  - /api/v1 and the unversioned routes have no such limit;
 *  - an upload of snapin files has the limits of php.ini, and a form over
 *    post_max_size is a 413 that names it;
 *  - a gzip body is still no JSON object.
 *
 * tests/api-v2-body-limit.test.php counts the bytes that the reader takes.
 *
 * Needs FOG_TEST_DSN and php-cgi. Skips without FOG_TEST_DSN. The database
 * name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-v2-body-limit-db.test.php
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
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 body limit: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$limit = 8388608;
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`) VALUES (1, 'one', 'before')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`, `ngDesc`) VALUES (1, 'default', '')");

$req = static function ($method, $uri, $body, array $env = []) use ($db) {
    $v2 = 0 === strpos($uri, '/fog/api/v2/');
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        $uri,
        $body,
        $env + ($v2 ? ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER] : []),
        !$v2
    );
    $r['json'] = json_decode($r['body'], true) ?: [];
    $r['said'] = $r['status'] . ' ' . substr($r['body'], 0, 300);

    return $r;
};
$dump = static function () use ($pdo) {
    $rows = [];
    foreach (['hosts', 'groups', 'tasks', 'snapins'] as $table) {
        $rows[] = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC);
    }

    return json_encode($rows);
};
$pad = static function (array $body, $bytes) {
    return str_pad((string)json_encode($body), $bytes);
};
$tooLarge = static function (array $r, $text) {
    return 413 === $r['status']
        && 'request.too_large' === ($r['json']['code'] ?? '')
        && 0 === strpos($r['type'], 'application/problem+json')
        && false !== strpos((string)($r['json']['detail'] ?? ''), $text);
};
$says = 'at most 8388608 bytes';

// ---- a create.
$r = $req('POST', '/fog/api/v2/groups', $pad(['name' => 'a'], $limit));
$t->check("POST: a body of the limit is accepted: {$r['said']}", 201 === $r['status'] && 'a' === ($r['json']['name'] ?? ''));

$key = ['HTTP_IDEMPOTENCY_KEY' => 'body-limit'];
$before = $dump();
$r = $req('POST', '/fog/api/v2/groups', $pad(['name' => 'b'], $limit + 1), $key);
$t->check("POST: one byte more is a 413: {$r['said']}", $tooLarge($r, $says));
$t->check('POST: no group is made', $before === $dump());
$r = $req('POST', '/fog/api/v2/groups', (string)json_encode(['name' => 'b']), $key);
$t->check("POST: the key of the refused request works: {$r['said']}", 201 === $r['status'] && 'b' === ($r['json']['name'] ?? ''));
$t->check('POST: and it is no stored answer', !isset($r['headers']['idempotent-replayed']));

// ---- a write of one host.
$before = $dump();
foreach (['PATCH', 'PUT', 'DELETE'] as $method) {
    $r = $req($method, '/fog/api/v2/hosts/1', $pad(['description' => 'after'], $limit + 1));
    $t->check("$method: one byte too many is a 413: {$r['said']}", $tooLarge($r, $says));
    $t->check("$method: the host did not change", $before === $dump());
}
$r = $req('PATCH', '/fog/api/v2/hosts/1', $pad(['description' => 'exact'], $limit));
$t->check("PATCH: a body of the limit is accepted: {$r['said']}", 200 === $r['status'] && 'exact' === ($r['json']['description'] ?? ''));

$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (2, 'two')");
$host = $req('GET', '/fog/api/v2/hosts/2', '')['json'];
// A PUT needs every field that the document names as required.
$doc = json_decode((string)file_get_contents(__DIR__ . '/fixtures/openapi-v2.json'), true);
$replace = [];
foreach ($doc['components']['schemas']['HostReplace']['required'] as $name) {
    $replace[$name] = $host[$name] ?? null;
}
$r = $req('PUT', '/fog/api/v2/hosts/2', $pad($replace, $limit));
$t->check("PUT: a body of the limit is accepted: {$r['said']}", 200 === $r['status']);
$r = $req('DELETE', '/fog/api/v2/hosts/2', str_pad('{}', $limit));
$t->check("DELETE: a body of the limit is accepted: {$r['said']}", 204 === $r['status']);

// ---- what is checked first.
$r = $req('PUT', '/fog/api/v2/hosts/999', $pad(['description' => 'x'], $limit + 1));
$t->check("PUT: a missing host is a 404: {$r['said']}", 404 === $r['status']);
$before = $dump();
$answers = [];
foreach ([1, 999] as $id) {
    $r = $req('POST', "/fog/api/v2/hosts/$id/tasks", $pad(['type' => 'x'], $limit + 1));
    $t->check("POST tasks of host $id: a 413: {$r['said']}", $tooLarge($r, $says));
    $answers[] = [$r['json']['title'] ?? '', $r['json']['detail'] ?? ''];
}
$t->check('POST tasks: a missing host has the same answer', $answers[0] === $answers[1]);
$t->check('POST tasks: nothing is written', $before === $dump());
$r = $req('GET', '/fog/api/v2/hosts', $pad(['name' => 'x'], $limit + 1));
$t->check("GET: a large body is not read: {$r['said']}", 200 === $r['status'] && 1 === count($r['json']['data'] ?? []));

// ---- the other routes. These pass before the change too.
foreach (['/fog/api/v1/host/1', '/fog/host/1'] as $path) {
    $r = $req('PUT', $path, $pad(['description' => $path], $limit + 1));
    $stored = $pdo->query('SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1')->fetchColumn();
    $t->check("PUT $path has no such limit: {$r['said']}", 200 === $r['status'] && $path === $stored);
}

// ---- an upload of snapin files.
$upload = static function ($bytes, $post) use ($req) {
    $dir = sys_get_temp_dir() . '/fog-v2-body-ini-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0700);
    register_shutdown_function(static function () use ($dir) {
        @unlink($dir . '/zz-limit.ini');
        @rmdir($dir);
    });
    file_put_contents($dir . '/zz-limit.ini', "post_max_size = $post\nupload_max_filesize = 3000M\n");
    $head = "--x\r\nContent-Disposition: form-data; name=\"snapinFiles[]\"; filename=\"a.bin\"\r\n\r\n";
    $tail = "\r\n--x--\r\n";

    return $req(
        'POST',
        '/fog/api/v2/storage-groups/1/snapin-files',
        $head . str_repeat('a', $bytes - strlen($head . $tail)) . $tail,
        // The leading ':' keeps the default scan folder, so the extensions load.
        ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'PHP_INI_SCAN_DIR' => ':' . $dir]
    );
};
$before = $dump();
foreach ([[8388792, '1K'], [8388792, '8M'], [4096, '1K']] as list($bytes, $post)) {
    $r = $upload($bytes, $post);
    $t->check(
        "a form of $bytes bytes over post_max_size $post is a 413 that names it: {$r['said']}",
        $tooLarge($r, "($post)") && false !== strpos($r['json']['detail'], 'post_max_size')
    );
}
$t->check('the refused forms write nothing', $before === $dump());
$r = $upload(8388792, '3000M');
$t->check(
    "a form over 8 MB and under post_max_size reaches the upload: {$r['said']}",
    422 === $r['status'] && false !== strpos($r['body'], 'No master nodes available')
);

// ---- v2 unpacks no body.
$r = $req('POST', '/fog/api/v2/groups', (string)gzencode('{"name":"c"}'), ['HTTP_CONTENT_ENCODING' => 'gzip']);
$t->check("a gzip body is a 400: {$r['said']}", 400 === $r['status'] && 'request.body_not_object' === ($r['json']['code'] ?? ''));

$t->finish();
