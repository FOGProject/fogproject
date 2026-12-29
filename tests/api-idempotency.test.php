<?php
/**
 * The Idempotency-Key of a REST create and a REST task create (phase 4, item B).
 *
 * THE RISK. A client that times out and retries a create makes a second
 * object, or a second task, because nothing tells the server the two requests
 * are one. The key makes the retry safe: the first request with a key runs,
 * and a repeat gets the stored answer.
 *
 * Every case builds the REAL router in a php-cgi child against a real scratch
 * database (tests/lib/api-write-safety-db.php), with real authentication.
 * The in-flight case starts two identical requests behind a barrier.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: forces concurrent requests to race for one key; CPU load from tests running beside it makes the timing flaky.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-idempotency.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api idempotency: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// Memory Test (4) is a task that needs no image and sends no wake-up packet.
$pdo->exec(
    "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttDescription`, `ttIcon`, `ttKernel`, `ttKernelArgs`, `ttType`, `ttIsAdvanced`, `ttIsAccess`) "
    . "VALUES (4, 'Memory Test', 'm', 'memory', 'memtest', 'mode=memtest', 'fog', 0, 'both')"
);
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$keys = static function () use ($count) {
    return $count('SELECT COUNT(*) FROM `apiIdempotencyKeys`');
};
$user2 = [
    'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
    'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken2'),
];
$post = static function ($uri, $body, $key = null, array $more = [], $authed = true) use ($db) {
    $headers = $more;
    if (null !== $key) {
        $headers['HTTP_IDEMPOTENCY_KEY'] = $key;
    }

    return wsafeRequest(__FILE__, $db, 'POST', $uri, $body, $headers, $authed);
};
$code = static function ($r) {
    return (string)(json_decode($r['body'], true)['code'] ?? '');
};

// No header: nothing happens, nothing is stored.
$r = $post('/fog/os', '{"name":"plain"}');
$t->check('a create with no key runs', 200 === $r['status'] && 1 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'plain'"));
$t->check('a create with no key stores no row', 0 === $keys());
$t->check('a create with no key sends no replay header', !isset($r['headers']['idempotent-replayed']));

// A key that is not valid answers 400 and runs nothing.
foreach (
    [
        // proc_open drops an environment entry whose value is empty, so a
        // blank value stands in for the empty header. The server trims it.
        'only blanks' => '   ',
        '256 characters' => str_repeat('k', 256),
        'a control character' => "ab\x01cd",
        'a high byte' => "caf\xc3\xa9",
    ] as $label => $bad
) {
    $r = $post('/fog/os', '{"name":"never"}', $bad);
    $t->check("a key with $label answers 400 idempotency.key_invalid", 400 === $r['status'] && 'idempotency.key_invalid' === $code($r));
}
$t->check('a bad key created nothing and stored nothing', 0 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'never'") && 0 === $keys());
$r = $post('/fog/os', '{"name":"edge"}', str_repeat('k', 255));
$t->check('a key of 255 characters is accepted', 200 === $r['status']);
$pdo->exec('DELETE FROM `apiIdempotencyKeys`');

// Replay: the same status and body, with the replay header.
$first = $post('/fog/os', '{"name":"idemos"}', 'k-os');
$again = $post('/fog/os', '{"name":"idemos"}', 'k-os');
$t->check('the first create runs', 200 === $first['status'] && !isset($first['headers']['idempotent-replayed']));
$t->check('the repeat answers the same status', $first['status'] === $again['status']);
$t->check('the repeat answers the same body', $first['body'] === $again['body']);
$t->check('the repeat answers the same Content-Type', $first['type'] === $again['type']);
$t->check('the repeat carries Idempotent-Replayed: true', 'true' === ($again['headers']['idempotent-replayed'] ?? ''));
$t->check('the repeat created nothing', 1 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'idemos'"));
// The version is part of the fingerprint: a key used on one prefix and
// reused on the other is a mismatch, never a replay of the other's answer.
$v1 = $post('/fog/api/v1/os', '{"name":"idemos"}', 'k-os');
$t->check('the v1 spelling with an unversioned key answers 422 idempotency.key_reused', 422 === $v1['status'] && 'idempotency.key_reused' === $code($v1) && !isset($v1['headers']['idempotent-replayed']));
$v1a = $post('/fog/api/v1/os', '{"name":"idemv1"}', 'k-v1');
$v1b = $post('/fog/api/v1/os', '{"name":"idemv1"}', 'k-v1');
$v1Id = (int)(json_decode($v1a['body'], true)['id'] ?? 0);
$t->check('a v1 create answers 201 with a Location', 201 === $v1a['status'] && $v1Id > 0 && "/fog/api/v1/os/$v1Id" === ($v1a['headers']['location'] ?? ''));
$t->check('its repeat is replayed with the same status and body', 201 === $v1b['status'] && 'true' === ($v1b['headers']['idempotent-replayed'] ?? '') && $v1a['body'] === $v1b['body']);
$t->check('the replayed 201 carries the rebuilt Location', "/fog/api/v1/os/$v1Id" === ($v1b['headers']['location'] ?? ''));
// /os/create is the same route by an old name, with the same Location.
$old = $post('/fog/api/v1/os/create', '{"name":"idemold"}', 'k-old');
$oldAgain = $post('/fog/api/v1/os/create', '{"name":"idemold"}', 'k-old');
$t->check(
    'the replay of a v1 create at /os/create has the Location of the first answer',
    201 === $old['status'] && 1 === preg_match('#^/fog/api/v1/os/[0-9]+$#D', $old['headers']['location'] ?? '')
        && 'true' === ($oldAgain['headers']['idempotent-replayed'] ?? '') && $old['headers']['location'] === ($oldAgain['headers']['location'] ?? '')
);
$plain = $post('/fog/os', '{"name":"idemv1"}', 'k-v1');
$t->check('an unversioned retry of a v1 key does not replay the v1 body', 422 === $plain['status'] && 'idempotency.key_reused' === $code($plain) && !isset($plain['headers']['idempotent-replayed']) && $v1a['body'] !== $plain['body']);
$t->check('the v1 create ran once', 1 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'idemv1'"));
$t->check('an unversioned replay has no Location', !isset($again['headers']['location']));

// The same key with another request.
$r = $post('/fog/os', '{"name":"other"}', 'k-os');
$t->check('the same key with another body answers 422 idempotency.key_reused', 422 === $r['status'] && 'idempotency.key_reused' === $code($r));
$t->check('the refused repeat created nothing', 0 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'other'"));
$r = $post('/fog/os/create', '{"name":"idemos"}', 'k-os');
$t->check('the same key with another path answers 422', 422 === $r['status'] && 'idempotency.key_reused' === $code($r));

// An error is stored too: the retry of a refused request gets the same refusal.
$r1 = $post('/fog/os', '{"name":"idemos"}', 'k-dup');
$r2 = $post('/fog/os', '{"name":"idemos"}', 'k-dup');
$t->check('a refused create (name taken) answers 409', 409 === $r1['status']);
$t->check('its repeat answers the same 409, replayed', 409 === $r2['status'] && 'true' === ($r2['headers']['idempotent-replayed'] ?? ''));

// Keys never cross users.
$r = $post('/fog/os', '{"name":"user2os"}', 'k-os', $user2, false);
$t->check('user 2 uses user 1\'s key with another body and runs', 200 === $r['status'] && !isset($r['headers']['idempotent-replayed']));
$t->check('user 1 still gets the replay of their own request', 'true' === ($post('/fog/os', '{"name":"idemos"}', 'k-os')['headers']['idempotent-replayed'] ?? ''));
$t->check('there are two rows for the key, one for each user', 2 === $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = 'k-os'"));

// A host create and a task create.
$h1 = $post('/fog/host', '{"name":"idemhost"}', 'k-host');
$h2 = $post('/fog/host', '{"name":"idemhost"}', 'k-host');
$hostId = (int)(json_decode($h1['body'], true)['id'] ?? 0);
$t->check('a host create runs', 200 === $h1['status'] && $hostId > 0);
$t->check('a host create repeat is replayed with the same body', 'true' === ($h2['headers']['idempotent-replayed'] ?? '') && $h1['body'] === $h2['body']);
$t->check('only one host was created', 1 === $count("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'idemhost'"));
$k1 = $post("/fog/host/$hostId/task", '{"taskTypeID":4}', 'k-task');
$k2 = $post("/fog/host/$hostId/task", '{"taskTypeID":4}', 'k-task');
$t->check('a task create runs', 200 === $k1['status'] && 1 === $count('SELECT COUNT(*) FROM `tasks`'));
$t->check('a task create repeat is replayed', 'true' === ($k2['headers']['idempotent-replayed'] ?? '') && $k1['body'] === $k2['body']);
$t->check('only one task was created', 1 === $count('SELECT COUNT(*) FROM `tasks`'));
$r = $post("/fog/host/$hostId/task", '{"taskTypeID":4,"taskName":"x"}', 'k-task');
$t->check('the task key with another body answers 422', 422 === $r['status'] && 'idempotency.key_reused' === $code($r));

// Other POSTs ignore the header.
$before = $keys();
$post('/fog/os/search', '{"name":"idemos"}', 'k-search');
$t->check('a POST that is not a create stores no key', $before === $keys() && 0 === $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = 'k-search'"));
$r = $post('/fog/os', '{"name":"nobody"}', 'k-unauth', [], false);
$t->check('a request with no credential never reaches the store', 401 === $r['status'] && 0 === $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = 'k-unauth'"));

// A request in flight: its row has no status yet.
// The hash covers the access of the caller too (#4143). Here that is no token
// scopes, no client token, full access and no site limit.
$hash = hash('sha256', hash('sha256', "POST\n/fog/os\n" . '{"name":"inflight"}') . "\n" . '[null,false,["*"],null]');
$pdo->prepare('INSERT INTO `apiIdempotencyKeys` (`ikUserID`, `ikKey`, `ikRequestHash`) VALUES (1, ?, ?)')->execute(['k-flight', $hash]);
$r = $post('/fog/os', '{"name":"inflight"}', 'k-flight');
$t->check('a repeat while the first runs answers 409 idempotency.in_progress', 409 === $r['status'] && 'idempotency.in_progress' === $code($r));
$t->check('the 409 carries Retry-After: 1', '1' === ($r['headers']['retry-after'] ?? ''));
$t->check('the in-flight repeat created nothing', 0 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'inflight'"));
$pdo->exec("DELETE FROM `apiIdempotencyKeys` WHERE `ikKey` = 'k-flight'");

// The same, through the real path: two identical requests start together and
// the first one is slow.
$res = wsafeConcurrent(
    __FILE__,
    $db,
    [
        ['POST', '/fog/os', '{"name":"race"}', ['HTTP_IDEMPOTENCY_KEY' => 'k-race']],
        ['POST', '/fog/os', '{"name":"race"}', ['HTTP_IDEMPOTENCY_KEY' => 'k-race']],
    ],
    ['SNAP_SLOW_SQL' => '/^INSERT INTO .os. /', 'SNAP_SLOW_MS' => '500']
);
$statuses = [$res[0]['status'], $res[1]['status']];
sort($statuses);
$t->check('two identical requests together: one 200 and one 409 (' . implode('/', $statuses) . ')', [200, 409] === $statuses);
$t->check('only one object was created', 1 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'race'"));
$r = $post('/fog/os', '{"name":"race"}', 'k-race');
$t->check('after that the repeat is the stored answer', 200 === $r['status'] && 'true' === ($r['headers']['idempotent-replayed'] ?? ''));

// A 5xx of a request that changed nothing is not stored: the row is removed so
// the client may retry. The table
// of the class is renamed away to make the create fail on the server.
$pdo->exec('RENAME TABLE `os` TO `os_hidden`');
$r = $post('/fog/os', '{"name":"after5xx"}', 'k-5xx');
$pdo->exec('RENAME TABLE `os_hidden` TO `os`');
$t->check('the create fails with a 5xx (' . $r['status'] . ')', $r['status'] >= 500);
$t->check('a 5xx removes the row', 0 === $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = 'k-5xx'"));
$r = $post('/fog/os', '{"name":"after5xx"}', 'k-5xx');
$t->check('the retry after a 5xx runs, it is not a replay', 200 === $r['status'] && !isset($r['headers']['idempotent-replayed']));

// The store fails CLOSED: a client that sends the header relies on it, so with
// the table unusable the request is refused and does not run (a retry of an
// unprotected create could make a second object). A request with no header does
// not touch the store and still runs.
$pdo->exec('RENAME TABLE `apiIdempotencyKeys` TO `apiIdempotencyKeys_hidden`');
$r = $post('/fog/os', '{"name":"unprotected"}', 'k-closed');
$plain = $post('/fog/os', '{"name":"noheader"}');
$pdo->exec('RENAME TABLE `apiIdempotencyKeys_hidden` TO `apiIdempotencyKeys`');
$t->check('an unusable store answers 503 server.unavailable', 503 === $r['status'] && 'server.unavailable' === $code($r));
$t->check('the 503 says the registry title, not an internal error', 'Service unavailable' === (json_decode($r['body'], true)['detail'] ?? ''));
$t->check('the request did not run', 0 === $count("SELECT COUNT(*) FROM `os` WHERE `osName` = 'unprotected'"));
$t->check('a request with no header still runs when the store is unusable', 200 === $plain['status']);

// The document says so: the fail-closed 503 is on both operations that read
// the header, and the parameter text says the store fails closed.
$doc = (array)json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/system/openapi')['body'], true);
$create503 = (string)($doc['paths']['/os']['post']['responses']['503']['description'] ?? '');
$task503 = (string)($doc['paths']['/host/{id}/task']['post']['responses']['503']['description'] ?? '');
$t->check('POST /{class} documents the 503 server.unavailable', false !== strpos($create503, 'server.unavailable') && false !== strpos($create503, 'fails closed'));
$t->check('POST /{class}/{id}/task documents the 503 server.unavailable', false !== strpos($task503, 'server.unavailable') && false !== strpos($task503, 'fails closed'));
$t->check('the Idempotency-Key parameter says the store fails closed', false !== strpos((string)($doc['components']['parameters']['IdempotencyKey']['description'] ?? ''), 'fails closed'));

// Retention: 24 hours. A row older than that is removed by the next insert,
// 500 at a time, and an old row the clean-up has not reached never replays.
$old = $pdo->prepare(
    'INSERT INTO `apiIdempotencyKeys` (`ikUserID`, `ikKey`, `ikRequestHash`, `ikStatus`, `ikBody`, `ikCreated`) '
    . 'VALUES (1, ?, ?, 200, ?, NOW() - INTERVAL ? HOUR)'
);
$pdo->exec('DELETE FROM `apiIdempotencyKeys`');
$old->execute(['old-1', str_repeat('a', 64), 'x', 30]);
$old->execute(['old-2', str_repeat('b', 64), 'x', 25]);
$old->execute(['young', str_repeat('c', 64), 'x', 23]);
$post('/fog/os', '{"name":"retain1"}', 'k-retain1');
$t->check('rows older than 24 hours are removed by the next insert', 0 === $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` LIKE 'old-%'"));
$t->check('a row younger than 24 hours is kept', 1 === $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = 'young'"));
$pdo->exec('DELETE FROM `apiIdempotencyKeys`');
$pdo->beginTransaction();
for ($i = 0; $i < 600; $i++) {
    $old->execute(['bulk-' . $i, str_repeat('d', 64), 'x', 40]);
}
$staleBody = '{"name":"stale"}';
// The stale row is the NEWEST of the old ones, so the bounded clean-up of
// 500 does not reach it.
$old->execute(['k-stale', hash('sha256', "POST\n/fog/os\n" . $staleBody), 'STALE', 25]);
$pdo->commit();
$r = $post('/fog/os', $staleBody, 'k-stale');
$bulkLeft = $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` LIKE 'bulk-%'");
$t->check("the clean-up is bounded: it removed some of 600 old rows but at most 500 ($bulkLeft left)", $bulkLeft >= 100 && $bulkLeft < 600);
$t->check('an expired row is not replayed: the request runs', 200 === $r['status'] && 'STALE' !== $r['body'] && !isset($r['headers']['idempotent-replayed']));
$t->check('the expired row was replaced by a new one', 1 === $count("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = 'k-stale' AND `ikCreated` > NOW() - INTERVAL 1 HOUR"));

$t->finish();
