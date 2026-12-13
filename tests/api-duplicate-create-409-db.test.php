<?php
/**
 * A duplicate create answers 409 resource.duplicate and never overwrites (#2756).
 *
 * Until #2756 every create was INSERT ... ON DUPLICATE KEY UPDATE. POST
 * /imagetype with a taken `type` replaced the stored row and answered 200 with
 * its id; other keys ended in a bare 500. Route::create() now sets the model
 * to plainInsert(), FOGController::save() throws DuplicateKey on error 1062, and the
 * router answers 409 with the problem code resource.duplicate and the clashing
 * fields in errors[].
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes:
 *
 *  - imagetype by `type`, the reported case: 409, the stored row is
 *    byte-identical, the row count is unchanged, the body names the field and
 *    never the value, and `error` equals `detail` (the legacy key, ADR 0049).
 *  - a unique key that is not the name (module short_name), with an
 *    association in the body: nothing is written to the association table.
 *  - a composite key names every column; a legacy `_2` index resolves to the
 *    same field.
 *  - the name check keeps its own answer (409 request.conflict, F6).
 *  - an Idempotency-Key replay of the 409 carries the same body.
 *  - a successful create still answers 200 (201 on v1).
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-duplicate-create-409-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api duplicate create 409: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body, array $headers = []) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, $headers);
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};

// The value a duplicate sends. It is random on purpose, and as long as the
// column allows (imageTypes.imageTypeValue is varchar(10)): a body, a log line
// or a history row that holds it is found by one strpos(), and no other text
// can hold it by chance.
$secret = 'Zq' . bin2hex(random_bytes(4));

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `imageTypes`');
    $first = $req('POST', $prefix . '/imagetype', json_encode(['name' => 'First', 'type' => $secret]));
    $t->check("$label: a first create answers " . ($v1 ? '201' : '200'), ($v1 ? 201 : 200) === $first['status']);
    $before = $dump('imageTypes');
    $rows = $count('imageTypes');

    $r = $req('POST', $prefix . '/imagetype', json_encode(['name' => 'Second', 'type' => $secret]));
    $body = json_decode($r['body'], true);
    $t->check("$label: a duplicate `type` answers 409", 409 === $r['status']);
    $t->check("$label: the code is resource.duplicate", 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label: status in the body is 409", 409 === ($body['status'] ?? 0));
    $t->check(
        "$label: errors[] names the field",
        [['field' => 'type', 'code' => 'resource.duplicate']] === array_map(
            static function ($e) {
                return ['field' => $e['field'] ?? '', 'code' => $e['code'] ?? ''];
            },
            (array)($body['errors'] ?? [])
        )
    );
    $t->check("$label: the legacy error key equals detail", isset($body['error']) && $body['error'] === ($body['detail'] ?? null));
    $t->check("$label: the body holds no entry value", false === strpos($r['body'], $secret));
    $t->check("$label: the stored row is byte-identical", $before === $dump('imageTypes'));
    $t->check("$label: the row count is unchanged", $rows === $count('imageTypes'));
    $t->check("$label: the server log holds no entry value", false === strpos($r['log'], $secret));
    $t->check(
        "$label: no history row holds the entry value",
        0 === (int)$pdo->query("SELECT COUNT(*) FROM `history` WHERE `hText` LIKE '%" . $secret . "%'")->fetchColumn()
    );
}

// The same duplicate, replayed with an Idempotency-Key, answers the same body.
$pdo->exec('DELETE FROM `imageTypes`');
$req('POST', '/fog/api/v1/imagetype', json_encode(['name' => 'First', 'type' => $secret]));
$key = ['HTTP_IDEMPOTENCY_KEY' => 'dup-409-' . getmypid()];
$a = $req('POST', '/fog/api/v1/imagetype', json_encode(['name' => 'Second', 'type' => $secret]), $key);
$b = $req('POST', '/fog/api/v1/imagetype', json_encode(['name' => 'Second', 'type' => $secret]), $key);
$t->check('an Idempotency-Key 409 is stored and replayed with the same status', 409 === $a['status'] && 409 === $b['status']);
$t->check('the replayed 409 carries the same body', $a['body'] === $b['body'] && '' !== $a['body']);

// A key that is not the name, with an association in the body (F9).
$req('POST', '/fog/module', json_encode(['name' => 'm1', 'shortName' => 'sn1']));
$mods = $dump('modules');
$r = $req('POST', '/fog/module', json_encode(['name' => 'm2', 'shortName' => 'sn1', 'hosts' => [1]]));
$body = json_decode($r['body'], true);
$t->check('a duplicate short_name answers 409 resource.duplicate', 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
$t->check('the field is the API name shortName', 'shortName' === ($body['errors'][0]['field'] ?? ''));
$t->check('the module table is unchanged', $mods === $dump('modules'));
$t->check('no association row was written', 0 === $count('moduleStatusByHost'));

// A composite key names every column; both prefixes.
$req('POST', '/fog/host', json_encode(['name' => 'hosta', 'macs' => ['aa:bb:cc:dd:ee:01']]));
$req('POST', '/fog/group', json_encode(['name' => 'g1']));
$req('POST', '/fog/groupassociation', json_encode(['hostID' => 1, 'groupID' => 1]));
$assoc = $dump('groupMembers');
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $r = $req('POST', $prefix . '/groupassociation', json_encode(['hostID' => 1, 'groupID' => 1]));
    $body = json_decode($r['body'], true);
    $fields = array_column((array)($body['errors'] ?? []), 'field');
    sort($fields);
    $t->check("$prefix: a duplicate member pair answers 409", 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$prefix: both columns of the key are named", ['groupID', 'hostID'] === $fields);
    $t->check("$prefix: the member table is unchanged", $assoc === $dump('groupMembers'));
}

// The legacy index names (hmHostID, hmMAC, hmMAC_2 all cover hmMAC) resolve to
// one field. The first violated index of the table is the one reported.
$macs = $dump('hostMAC');
$r = $req('POST', '/fog/macaddressassociation', json_encode(['hostID' => 1, 'mac' => 'aa:bb:cc:dd:ee:01']));
$body = json_decode($r['body'], true);
$t->check('a duplicate mac answers 409 naming the field mac', 409 === $r['status'] && ['mac'] === array_column((array)($body['errors'] ?? []), 'field'));
$t->check('the mac table is unchanged', $macs === $dump('hostMAC'));

// The name check is unchanged: 409 request.conflict (F6).
$r = $req('POST', '/fog/group', json_encode(['name' => 'g1']));
$body = json_decode($r['body'], true);
$t->check('a duplicate name still answers 409 request.conflict', 409 === $r['status'] && 'request.conflict' === ($body['code'] ?? ''));

// group/join creates a missing group and reuses an existing one: no 409.
$r = $req('POST', '/fog/group/join', json_encode(['names' => ['g1', 'g2'], 'hosts' => []]));
$t->check('group/join with one existing and one new name still answers 201', 201 === $r['status']);
$t->check('group/join created only the new group', 2 === $count('groups'));

$t->finish();
