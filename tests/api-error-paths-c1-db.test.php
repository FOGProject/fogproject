<?php
/**
 * Three API error paths that answered 500 or could never succeed (batch C1).
 *
 * Row 19, an update onto a unique value another row holds. FOGController::save()
 * swallowed MySQL error 1062 on an UPDATE and returned false, so Route::edit()
 * answered 500, and the PDO layer logged and recorded the duplicate VALUE. An
 * update is now refused like a plain INSERT create: DuplicateKey, answered 409
 * resource.duplicate (or 409 request.conflict when the clash is on the name,
 * which _assertEditName() answers first). The body names the field and never
 * the value or the other row. Nothing is logged or recorded with the value.
 * Another database error still answers 500.
 *
 * Row 43, POST /group/join with a `hosts` that is not a list. count() threw a
 * TypeError on PHP 8 after the first group was created. Now 400
 * validation.invalid (422 on v1) before any write.
 *
 * Row 30, POST /api/v1/task. The generic create of a Task never succeeded
 * (Task requires `id`). On v1 it now answers 405 with `Allow: GET, HEAD`. The
 * unversioned route is frozen and keeps its answer.
 *
 * Row 29, POST /api/v1/hostdirectory. The same: hostID is server-owned and
 * required, so a create never succeeded. v1 answers 405, unversioned 400.
 *
 * Every case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php).
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-error-paths-c1-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api error paths c1: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// User 1 is an administrator by role. User 3 holds only host.view.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'c1-admin'), (3, 'c1-viewer')");
$pdo->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*'), (3, 'host.view')"
);
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1), (3, 3)");
$pdo->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`) VALUES (3, 'viewer', 'x', 1, CONCAT('sha256:', SHA2('usertoken3', 256)))"
);

$req = static function ($method, $uri, $body, array $headers = [], $authed = true) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, $headers, $authed);
};
$asViewer = static function ($method, $uri, $body) use ($req) {
    return $req(
        $method,
        $uri,
        $body,
        [
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken3'),
        ],
        false
    );
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};
// The whole history table as one string: a leak anywhere is one strpos().
$history = static function () use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `history`')->fetchAll(\PDO::FETCH_ASSOC));
};

// ---------------------------------------------------------------- row 19
// A random value, as long as imageTypes.imageTypeValue allows (varchar(10)).
$secretA = 'Zq' . bin2hex(random_bytes(4));
$secretB = 'Yq' . bin2hex(random_bytes(4));

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `imageTypes`');
    $pdo->exec('DELETE FROM `history`');
    $a = $req('POST', $prefix . '/imagetype', json_encode(['name' => 'Alpha', 'type' => $secretA]));
    $b = $req('POST', $prefix . '/imagetype', json_encode(['name' => 'Bravo', 'type' => $secretB]));
    $idB = (int)$pdo->query("SELECT `imageTypeID` FROM `imageTypes` WHERE `imageTypeName` = 'Bravo'")->fetchColumn();
    $t->check("$label: two image types exist", $idB > 0 && 2 === $count('imageTypes'));
    $before = $dump('imageTypes');

    // The reported case: update onto a value another row holds.
    foreach (['PUT', 'PATCH'] as $verb) {
        $r = $req($verb, $prefix . '/imagetype/' . $idB, json_encode(['type' => $secretA]));
        $body = json_decode($r['body'], true);
        $t->check("$label $verb: an update onto a taken `type` answers 409", 409 === $r['status']);
        $t->check("$label $verb: the code is resource.duplicate", 'resource.duplicate' === ($body['code'] ?? ''));
        $t->check(
            "$label $verb: errors[] names the field type",
            ['type'] === array_column((array)($body['errors'] ?? []), 'field')
        );
        $t->check("$label $verb: the legacy error key equals detail", isset($body['error']) && $body['error'] === ($body['detail'] ?? null));
        $t->check("$label $verb: the body holds neither value", false === strpos($r['body'], $secretA) && false === strpos($r['body'], $secretB));
        $t->check("$label $verb: the stored rows are unchanged", $before === $dump('imageTypes'));
        $t->check("$label $verb: the server log holds no value", false === strpos($r['log'], $secretA));
        $t->check(
            "$label $verb: no history row holds the value",
            false === strpos($history(), $secretA)
        );
        $t->check("$label $verb: the body names no table or key", !preg_match('/imageTypes|imageTypeValue|for key/i', $r['body']));
    }

    // Case-insensitive collation: the same value in other case clashes.
    $r = $req('PUT', $prefix . '/imagetype/' . $idB, json_encode(['type' => strtoupper($secretA)]));
    $t->check("$label: a clash that differs only in case answers 409", 409 === $r['status']);
    $t->check("$label: that refusal wrote nothing", $before === $dump('imageTypes'));

    // The name clash keeps its own answer.
    $r = $req('PUT', $prefix . '/imagetype/' . $idB, json_encode(['name' => 'Alpha']));
    $body = json_decode($r['body'], true);
    $t->check("$label: a name clash still answers 409 request.conflict", 409 === $r['status'] && 'request.conflict' === ($body['code'] ?? ''));

    // Edge: the row's own current value is not a clash.
    $r = $req('PUT', $prefix . '/imagetype/' . $idB, json_encode(['type' => $secretB]));
    $t->check("$label: an update to the row's own value succeeds", 200 === $r['status']);
    $r = $req('PUT', $prefix . '/imagetype/' . $idB, json_encode(['name' => 'Bravo2', 'type' => $secretB]));
    $t->check("$label: a rename that keeps its own `type` succeeds", 200 === $r['status']);
    // A free value succeeds and is stored.
    $free = 'Xq' . bin2hex(random_bytes(3));
    $r = $req('PUT', $prefix . '/imagetype/' . $idB, json_encode(['type' => $free]));
    $t->check("$label: an update to a free value succeeds", 200 === $r['status']);
    $t->check(
        "$label: the free value is stored",
        $free === $pdo->query('SELECT `imageTypeValue` FROM `imageTypes` WHERE `imageTypeID` = ' . $idB)->fetchColumn()
    );

    // Bulk update (PUT /join) onto a taken unique value.
    $before = $dump('imageTypes');
    $r = $req('PUT', $prefix . '/imagetype/join', json_encode(['ids' => [$idB], 'type' => $secretA]));
    $body = json_decode($r['body'], true);
    $t->check("$label: a bulk update onto a taken `type` answers 409", 409 === $r['status']);
    $t->check("$label: the bulk code is resource.duplicate", 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label: the bulk body holds no value", false === strpos($r['body'], $secretA));
    $t->check("$label: the bulk refusal wrote nothing", $before === $dump('imageTypes'));

    // The bulk update is one transaction (scorecard gap 66). Two ids take one
    // new value: the first saves, the second clashes with it. 409, and the
    // first row is rolled back to what it was.
    $pdo->exec('DELETE FROM `imageTypes`');
    $pdo->exec('DELETE FROM `history`');
    $bulkValue = 'Wq' . bin2hex(random_bytes(3));
    $req('POST', $prefix . '/imagetype', json_encode(['name' => 'BX', 'type' => 'bx1']));
    $req('POST', $prefix . '/imagetype', json_encode(['name' => 'BY', 'type' => 'by1']));
    $pair = array_map('intval', $pdo->query('SELECT `imageTypeID` FROM `imageTypes` ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN));
    $r = $req('PUT', $prefix . '/imagetype/join', json_encode(['ids' => $pair, 'type' => $bulkValue]));
    $body = json_decode($r['body'], true);
    $t->check("$label: a two-id bulk update that clashes on the second answers 409", 409 === $r['status']);
    $t->check("$label: the two-id code is resource.duplicate", 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check(
        "$label: the first object is rolled back",
        'bx1' === $pdo->query('SELECT `imageTypeValue` FROM `imageTypes` WHERE `imageTypeID` = ' . $pair[0])->fetchColumn()
    );
    $t->check(
        "$label: the second object is unchanged",
        'by1' === $pdo->query('SELECT `imageTypeValue` FROM `imageTypes` WHERE `imageTypeID` = ' . $pair[1])->fetchColumn()
    );
    $t->check("$label: the two-id body holds no value", false === strpos($r['body'], $bulkValue));
    $t->check("$label: the two-id server log holds no value", false === strpos($r['log'], $bulkValue));
    $t->check("$label: no history row holds the two-id value", false === strpos($history(), $bulkValue));
}

// Another unique key that is not a name (module short name).
$pdo->exec("DELETE FROM `modules`");
$req('POST', '/fog/module', json_encode(['name' => 'm1', 'shortName' => 'sn1']));
$req('POST', '/fog/module', json_encode(['name' => 'm2', 'shortName' => 'sn2']));
$mid = (int)$pdo->query("SELECT `id` FROM `modules` WHERE `name` = 'm2'")->fetchColumn();
if ($mid < 1) {
    $mid = (int)$pdo->query('SELECT MAX(`id`) FROM `modules`')->fetchColumn();
}
$mods = $dump('modules');
$r = $req('PUT', '/fog/module/' . $mid, json_encode(['shortName' => 'sn1']));
$body = json_decode($r['body'], true);
$t->check('module: an update onto a taken shortName answers 409 resource.duplicate', 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
$t->check('module: the field is the API name shortName', ['shortName'] === array_column((array)($body['errors'] ?? []), 'field'));
$t->check('module: the table is unchanged', $mods === $dump('modules'));

// An error that is not a duplicate still answers 500. A trigger forces one.
$pdo->exec('DELETE FROM `imageTypes`');
$req('POST', '/fog/imagetype', json_encode(['name' => 'T1', 'type' => 'ta1']));
$tid = (int)$pdo->query('SELECT MAX(`imageTypeID`) FROM `imageTypes`')->fetchColumn();
$pdo->exec(
    "CREATE TRIGGER `c1_force_error` BEFORE UPDATE ON `imageTypes` FOR EACH ROW "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'"
);
$r = $req('PUT', '/fog/imagetype/' . $tid, json_encode(['type' => 'tb2']));
$t->check('a non-duplicate database error still answers 500', 500 === $r['status']);
$r = $req('PUT', '/fog/api/v1/imagetype/' . $tid, json_encode(['type' => 'tb3']));
$t->check('a non-duplicate database error still answers 500 on v1', 500 === $r['status']);
$pdo->exec('DROP TRIGGER `c1_force_error`');

// Two at once: two updates race for one free value. The unique index decides.
$pdo->exec('DELETE FROM `imageTypes`');
$req('POST', '/fog/imagetype', json_encode(['name' => 'R1', 'type' => 'r1']));
$req('POST', '/fog/imagetype', json_encode(['name' => 'R2', 'type' => 'r2']));
$ids = array_map('intval', $pdo->query('SELECT `imageTypeID` FROM `imageTypes` ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN));
$race = wsafeConcurrent(
    __FILE__,
    $db,
    [
        ['PUT', '/fog/imagetype/' . $ids[0], json_encode(['type' => 'won']), []],
        ['PUT', '/fog/imagetype/' . $ids[1], json_encode(['type' => 'won']), []],
    ]
);
$statuses = array_column($race, 'status');
sort($statuses);
$t->check('a race for one value gives one 200 and one 409, never a 500', [200, 409] === $statuses);
$t->check(
    'the value is held by exactly one row',
    1 === (int)$pdo->query("SELECT COUNT(*) FROM `imageTypes` WHERE `imageTypeValue` = 'won'")->fetchColumn()
);

// ---------------------------------------------------------------- row 43
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (71, 'c1host71')");
$bad = [
    'a string' => '"abc"',
    'an integer' => '1',
    'true' => 'true',
    'a float' => '1.5',
    'an empty object' => '{}',
    'an object' => '{"a":1}',
];
foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    foreach ($bad as $name => $json) {
        $groups = $count('groups');
        $r = $req('POST', $prefix . '/group/join', '{"names":["c1new"],"hosts":' . $json . '}');
        $body = json_decode($r['body'], true);
        $t->check("$label: hosts as $name answers " . ($v1 ? '422' : '400'), ($v1 ? 422 : 400) === $r['status']);
        $t->check("$label: hosts as $name names the field", ['hosts'] === array_column((array)($body['errors'] ?? []), 'field'));
        $t->check("$label: hosts as $name is validation.invalid", 'validation.invalid' === ($body['code'] ?? ''));
        $t->check("$label: hosts as $name creates no group", $groups === $count('groups'));
    }
    // What stays a no-op (today's behavior).
    foreach (['null' => 'null', 'false' => 'false', 'an empty string' => '""', 'zero' => '0', '"0"' => '"0"', 'an empty list' => '[]'] as $name => $json) {
        $r = $req('POST', $prefix . '/group/join', '{"names":["c1noop' . md5($prefix . $name) . '"],"hosts":' . $json . '}');
        $t->check("$label: hosts as $name stays accepted (201)", 201 === $r['status']);
    }
    $r = $req('POST', $prefix . '/group/join', '{"names":["c1absent' . md5($prefix) . '"]}');
    $t->check("$label: an absent hosts stays accepted (201)", 201 === $r['status']);
    // A real list is still joined.
    $r = $req('POST', $prefix . '/group/join', '{"names":["c1real' . md5($prefix) . '"],"hosts":[71]}');
    $t->check("$label: a list of host ids is still joined (201)", 201 === $r['status']);
    $t->check(
        "$label: the host is a member",
        1 <= (int)$pdo->query("SELECT COUNT(*) FROM `groupMembers` WHERE `gmHostID` = 71")->fetchColumn()
    );
}
// Nested elements are today's behavior and out of scope: record the outcome.
foreach (['[null]' => '[null]', '[[1]]' => '[[1]]'] as $name => $json) {
    $r = $req('POST', '/fog/group/join', '{"names":["c1nest' . md5($name) . '"],"hosts":' . $json . '}');
    echo "info: hosts $name answers " . $r['status'] . "\n";
}
// ---------------------------------------------------------------- row 64
// `names` is a list of strings: anything else is 400 (422 on v1), field
// `names`, before any write.
$badNames = [
    'a string' => '"abc"',
    'an integer' => '1',
    'true' => 'true',
    'a float' => '1.5',
    'an empty object' => '{}',
    'an object' => '{"a":"b"}',
    'a list with an integer' => '["c1n64a",1]',
    'a list with null' => '["c1n64b",null]',
    'a list with a list' => '["c1n64c",["x"]]',
    'a list with an object' => '["c1n64d",{"a":1}]',
];
foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    foreach ($badNames as $name => $json) {
        $groups = $count('groups');
        $r = $req('POST', $prefix . '/group/join', '{"names":' . $json . '}');
        $body = json_decode($r['body'], true);
        $t->check("$label: names as $name answers " . ($v1 ? '422' : '400'), ($v1 ? 422 : 400) === $r['status']);
        $t->check("$label: names as $name names the field", ['names'] === array_column((array)($body['errors'] ?? []), 'field'));
        $t->check("$label: names as $name is validation.invalid", 'validation.invalid' === ($body['code'] ?? ''));
        $t->check("$label: names as $name creates no group", $groups === $count('groups'));
    }
    $r = $req('POST', $prefix . '/group/join', '{"names":[]}');
    $t->check("$label: an empty names list stays accepted (201)", 201 === $r['status']);
    $r = $req('POST', $prefix . '/group/join', '{"names":["c1n64ok' . md5($prefix) . '"]}');
    $t->check("$label: a list of strings is still created (201)", 201 === $r['status']);
    foreach (['null names' => '{"names":null}', 'absent names' => '{}'] as $name => $json) {
        $r = $req('POST', $prefix . '/group/join', $json);
        $t->check("$label: $name is not refused by the names check (got " . $r['status'] . ')', !in_array($r['status'], [400, 422], true));
    }
}
// The check is after the permission gate: a caller without group.create gets 403.
$groups = $count('groups');
$r = $asViewer('POST', '/fog/group/join', '{"names":["c1viewer"],"hosts":"abc"}');
$t->check('an unauthorized caller gets 403 before the hosts check', 403 === $r['status']);
$r = $req('POST', '/fog/group/join', '{"names":["c1anon"],"hosts":"abc"}', [], false);
$t->check('an unauthenticated caller gets 401 before the hosts check', 401 === $r['status']);
$t->check('neither created a group', $groups === $count('groups'));
// PUT /join accepts a scalar today (it is cast) and stays unchanged.
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (91, 'c1put')");
$r = $req('PUT', '/fog/group/join', '{"ids":[91],"hosts":"71"}');
$t->check('PUT /join with a scalar hosts is not refused by the new check', 400 !== $r['status'] && 500 !== $r['status']);

// A scope-bounded caller: user 4 belongs to one site only.
$pdo->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`) VALUES (4, 'scoped', 'x', 1, CONCAT('sha256:', SHA2('usertoken4', 256)))"
);
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (4, 'c1-scoped')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (4, '*')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (4, 4)");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES (2, 'c1site', '', NULL)");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 4)');
$asScoped = static function ($body) use ($req) {
    return $req(
        'POST',
        '/fog/group/join',
        $body,
        [
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken4'),
        ],
        false
    );
};
$groups = $count('groups');
$r = $asScoped('{"names":["c1scoped"],"hosts":"abc"}');
$t->check('a scope-bounded caller with a scalar hosts gets 400', 400 === $r['status']);
$t->check('the scope-bounded refusal created no group', $groups === $count('groups'));
$r = $asScoped('{"names":["c1scopedout"],"hosts":[71]}');
echo 'info: a scope-bounded caller joining an out-of-scope host answers ' . $r['status'] . "\n";

// ---------------------------------------------------------------- row 30
$tasks = $count('tasks');
// A trailing slash is no create route for any class: /task/ answers 404
// like /host/ does, so there is nothing to refuse and nothing is written.
$r = $req('POST', '/fog/api/v1/task/', '{}');
$h = $req('POST', '/fog/api/v1/host/', '{}');
$t->check('v1 POST /task/ answers 404 like every other class', 404 === $r['status'] && 404 === $h['status']);
foreach (['/task', '/task/create', '/task/new'] as $path) {
    $r = $req('POST', '/fog/api/v1' . $path, '{}');
    $body = json_decode($r['body'], true);
    $t->check("v1 POST $path answers 405", 405 === $r['status']);
    $t->check("v1 POST $path: Allow lists GET, HEAD", 'GET, HEAD' === ($r['headers']['allow'] ?? ''));
    $t->check("v1 POST $path: the code is request.method_not_allowed", 'request.method_not_allowed' === ($body['code'] ?? ''));
    $t->check("v1 POST $path: the detail names the host and group routes", false !== strpos((string)($body['detail'] ?? ''), '/api/v1/{host,group}/{id}/task'));
    $r = $req('POST', '/fog/api/v1' . $path, '{}', [], false);
    $t->check("v1 POST $path: an unauthenticated caller gets 401, not 405", 401 === $r['status']);
    $r = $asViewer('POST', '/fog/api/v1' . $path, '{}');
    $t->check("v1 POST $path: a caller without task.create gets 403, not 405", 403 === $r['status']);
    // The unversioned route is frozen: no 405 and no Allow header.
    $r = $req('POST', '/fog' . $path, '{}');
    $t->check("unversioned POST $path is not a 405", 405 !== $r['status'] && !isset($r['headers']['allow']));
}
$t->check('no task row was written', $tasks === $count('tasks'));
// The class keeps its read, update and delete operations on v1.
$r = $req('GET', '/fog/api/v1/task', '');
$t->check('v1 GET /task still answers 200', 200 === $r['status']);

// ---------------------------------------------------------------- row 29
// POST /hostdirectory never succeeded (hostID is server-owned and required).
// v1 answers 405 like POST /task. The unversioned route keeps its 400.
$dirs = $count('hostDirectory');
$idem = $count('apiIdempotencyKeys');
foreach (['/hostdirectory', '/hostdirectory/create', '/hostdirectory/new'] as $path) {
    $r = $req('POST', '/fog/api/v1' . $path, '{}');
    $body = json_decode($r['body'], true);
    $t->check("v1 POST $path answers 405", 405 === $r['status']);
    $t->check("v1 POST $path: Allow lists GET, HEAD", 'GET, HEAD' === ($r['headers']['allow'] ?? ''));
    $t->check("v1 POST $path: the code is request.method_not_allowed", 'request.method_not_allowed' === ($body['code'] ?? ''));
    $t->check("v1 POST $path: the detail names the FOG Client", false !== strpos((string)($body['detail'] ?? ''), 'FOG Client'));
    $r = $req('POST', '/fog/api/v1' . $path, '{"hostID":1}', ['HTTP_IDEMPOTENCY_KEY' => 'c1-hostdir-key']);
    $t->check("v1 POST $path with hostID and a key answers 405", 405 === $r['status']);
    $r = $req('POST', '/fog/api/v1' . $path, '{}', [], false);
    $t->check("v1 POST $path: an unauthenticated caller gets 401, not 405", 401 === $r['status']);
    $r = $asViewer('POST', '/fog/api/v1' . $path, '{}');
    $t->check("v1 POST $path: a caller without host.create gets 403, not 405", 403 === $r['status']);
    // The unversioned route is frozen: still 400, no Allow header.
    $r = $req('POST', '/fog' . $path, '{}');
    $body = json_decode($r['body'], true);
    $t->check("unversioned POST $path still answers 400", 400 === $r['status']);
    $t->check("unversioned POST $path: no Allow header", !isset($r['headers']['allow']));
    $t->check("unversioned POST $path: the code is not the 405 code", 'request.method_not_allowed' !== ($body['code'] ?? ''));
}
$t->check('no hostDirectory row was written', $dirs === $count('hostDirectory'));
$t->check('no idempotency record was written', $idem === $count('apiIdempotencyKeys'));
$r = $req('GET', '/fog/api/v1/hostdirectory', '');
$t->check('v1 GET /hostdirectory still answers 200', 200 === $r['status']);

$t->finish();
