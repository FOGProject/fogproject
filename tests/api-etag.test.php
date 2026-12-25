<?php
/**
 * ETag, If-None-Match and If-Match on a single REST object (phase 4, item A).
 *
 * THE RISK. FOGController::save() writes every field from the row the request
 * loaded first. Two PUTs to different fields: the second writes the first
 * one's field back from a stale snapshot, and nobody is told. If-Match lets a
 * client say "only if nobody changed it", and the object lock makes the
 * compare and the write one step, so two requests with the same tag cannot
 * both pass.
 *
 * Every case builds the REAL router in a php-cgi child against a real scratch
 * database (tests/lib/api-write-safety-db.php), with real authentication, and
 * the parent reads the status, the headers and the body the client would see.
 * The concurrency case starts two children behind a barrier so their requests
 * overlap, and widens the window between read and write with a slow INSERT
 * (SNAP_SLOW_SQL): without the lock both pass the compare and both answer 200.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: holds the object lock of os 1 and asserts a wall-clock wait window; CPU load from tests running beside it pushes the wait past the window.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-etag.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api etag: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$name = static function () use ($pdo) {
    return (string)$pdo->query('SELECT `osName` FROM `os` WHERE `osID` = 1')->fetchColumn();
};
$get = static function (array $headers = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'GET', '/fog/os/1', '', $headers);
};

// GET sends the tag.
$r = $get();
$tag = (string)($r['headers']['etag'] ?? '');
$t->check('GET /os/1 answers 200', 200 === $r['status']);
$t->check('GET sends an ETag of 32 hex characters in quotes', 1 === preg_match('/^"[0-9a-f]{32}"$/', $tag));
$t->check('the tag is stable for an unchanged object', $tag === ($get()['headers']['etag'] ?? ''));
$t->check('the same tag on the v1 spelling', $tag === (wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/os/1')['headers']['etag'] ?? ''));

// If-None-Match.
$r = $get(['HTTP_IF_NONE_MATCH' => $tag]);
$t->check('If-None-Match with the tag answers 304', 304 === $r['status']);
$t->check('the 304 has no body', '' === $r['body']);
$t->check('the 304 carries the ETag', $tag === ($r['headers']['etag'] ?? ''));
$t->check('If-None-Match * answers 304', 304 === $get(['HTTP_IF_NONE_MATCH' => '*'])['status']);
$t->check('If-None-Match with a weak copy of the tag answers 304', 304 === $get(['HTTP_IF_NONE_MATCH' => 'W/' . $tag])['status']);
$t->check('If-None-Match in a list answers 304', 304 === $get(['HTTP_IF_NONE_MATCH' => '"nope", ' . $tag])['status']);
$r = $get(['HTTP_IF_NONE_MATCH' => '"0123456789abcdef0123456789abcdef"']);
$t->check('If-None-Match with another tag answers 200 with the body', 200 === $r['status'] && false !== strpos($r['body'], '"name":"before"'));

// If-Match mismatch: 412, a problem body, nothing changed.
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"A"}', ['HTTP_IF_MATCH' => '"0123456789abcdef0123456789abcdef"']);
$body = json_decode($r['body'], true);
$t->check('PUT with a wrong If-Match answers 412', 412 === $r['status']);
$t->check('the 412 code is request.precondition_failed', 'request.precondition_failed' === ($body['code'] ?? ''));
$t->check('the 412 body is a problem document with the legacy error key', isset($body['type'], $body['title'], $body['error']) && 412 === $body['status']);
$t->check('the 412 carries the current ETag', $tag === ($r['headers']['etag'] ?? ''));
$t->check('the 412 changed nothing', 'before' === $name());
$t->check('the 412 on the v1 prefix is a problem+json', 'application/problem+json' === wsafeRequest(__FILE__, $db, 'PUT', '/fog/api/v1/os/1', '{"name":"A"}', ['HTTP_IF_MATCH' => '"x"'])['type']);
$t->check('a weak copy of another tag answers 412', 412 === wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"A"}', ['HTTP_IF_MATCH' => 'W/"0123456789abcdef0123456789abcdef"'])['status'] && 'before' === $name());

// If-Match match: 200 and the new tag.
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"A"}', ['HTTP_IF_MATCH' => $tag]);
$newTag = (string)($r['headers']['etag'] ?? '');
$t->check('PUT with the matching If-Match answers 200', 200 === $r['status']);
$t->check('the change was made', 'A' === $name());
$t->check('the answer carries a new ETag', 1 === preg_match('/^"[0-9a-f]{32}"$/', $newTag) && $newTag !== $tag);
$t->check('the new tag is what a GET now sends', $newTag === ($get()['headers']['etag'] ?? ''));
$t->check('the old tag no longer matches', 412 === wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"B"}', ['HTTP_IF_MATCH' => $tag])['status'] && 'A' === $name());

// A web server that compresses the answer alters the tag (#3238): nginx
// weakens it to W/"x", mod_deflate appends -gzip, mod_brotli appends -br. The
// tag comes from the stored row, so each copy still names this version. Each
// PUT writes the name the row already holds, so the tag does not move.
$suffixed = function ($tag, $suffix) {
    return substr($tag, 0, -1) . $suffix . '"';
};
foreach (['W/' . $newTag, $suffixed($newTag, '-gzip'), $suffixed($newTag, '-br'), 'W/' . $suffixed($newTag, '-gzip')] as $altered) {
    $t->check("If-Match $altered (a compressed copy of the tag) answers 200", 200 === wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"A"}', ['HTTP_IF_MATCH' => $altered])['status']);
}
$t->check('a compressed copy of the old tag still answers 412', 412 === wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"B"}', ['HTTP_IF_MATCH' => $suffixed($tag, '-gzip')])['status'] && 'A' === $name());
$t->check('If-None-Match with a -gzip copy of the tag answers 304', 304 === $get(['HTTP_IF_NONE_MATCH' => $suffixed($newTag, '-gzip')])['status']);

// PATCH is the same handler as PUT (ADR 0050 section 9): the same If-Match rule,
// on both prefixes and every spelling.
$patchFrom = (string)($get()['headers']['etag'] ?? '');
$patchBefore = $name();
foreach (['/fog/os/1', '/fog/os/1/update', '/fog/os/1/edit', '/fog/api/v1/os/1'] as $uri) {
    $r = wsafeRequest(__FILE__, $db, 'PATCH', $uri, '{"name":"P"}', ['HTTP_IF_MATCH' => '"0123456789abcdef0123456789abcdef"']);
    $body = json_decode($r['body'], true);
    $t->check("PATCH $uri with a wrong If-Match answers 412", 412 === $r['status'] && 'request.precondition_failed' === ($body['code'] ?? ''));
    $t->check("PATCH $uri 412 carries the current ETag and changed nothing", $patchFrom === ($r['headers']['etag'] ?? '') && $patchBefore === $name());
}
$r = wsafeRequest(__FILE__, $db, 'PATCH', '/fog/os/1', '{"name":"P"}', ['HTTP_IF_MATCH' => $patchFrom]);
$patchTag = (string)($r['headers']['etag'] ?? '');
$t->check('PATCH with the matching If-Match answers 200 and makes the change', 200 === $r['status'] && 'P' === $name());
$t->check('PATCH answers a new ETag', 1 === preg_match('/^"[0-9a-f]{32}"$/', $patchTag) && $patchTag !== $patchFrom);
$t->check('the old tag no longer matches on PATCH', 412 === wsafeRequest(__FILE__, $db, 'PATCH', '/fog/os/1', '{"name":"Q"}', ['HTTP_IF_MATCH' => $patchFrom])['status'] && 'P' === $name());
$t->check('PATCH with no If-Match is unconditional', 200 === wsafeRequest(__FILE__, $db, 'PATCH', '/fog/os/1', '{"name":"A"}')['status'] && 'A' === $name());

// A list, and `*`.
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"C"}', ['HTTP_IF_MATCH' => $tag . ', ' . $newTag]);
$t->check('If-Match with a list that holds the tag answers 200', 200 === $r['status'] && 'C' === $name());
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"D"}', ['HTTP_IF_MATCH' => '*']);
$t->check('If-Match * answers 200 for an object that exists', 200 === $r['status'] && 'D' === $name());

// No If-Match: today's behavior, no lock.
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"E"}');
$t->check('PUT with no If-Match is unconditional', 200 === $r['status'] && 'E' === $name());
$t->check('a blank If-Match is no precondition', 200 === wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"F"}', ['HTTP_IF_MATCH' => ' '])['status'] && 'F' === $name());

// Only the single GET and the PUT carry the tag.
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/os', '{"name":"made"}');
$t->check('a create sends no ETag', 200 === $r['status'] && !isset($r['headers']['etag']));
$t->check('a list sends no ETag', !isset(wsafeRequest(__FILE__, $db, 'GET', '/fog/os')['headers']['etag']));

// DELETE.
$pdo->exec("INSERT INTO `os` (`osID`, `osName`, `osDescription`) VALUES (7, 'doomed', 'd')");
$seven = (string)(wsafeRequest(__FILE__, $db, 'GET', '/fog/os/7')['headers']['etag'] ?? '');
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/os/7', '', ['HTTP_IF_MATCH' => '"0123456789abcdef0123456789abcdef"']);
$t->check('DELETE with a wrong If-Match answers 412', 412 === $r['status'] && 'request.precondition_failed' === (json_decode($r['body'], true)['code'] ?? ''));
$t->check('the refused DELETE removed nothing', 1 === (int)$pdo->query('SELECT COUNT(*) FROM `os` WHERE `osID` = 7')->fetchColumn());
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/os/7', '', ['HTTP_IF_MATCH' => $seven]);
$t->check('DELETE with the matching If-Match answers 200', 200 === $r['status']);
$t->check('the object is gone', 0 === (int)$pdo->query('SELECT COUNT(*) FROM `os` WHERE `osID` = 7')->fetchColumn());
$t->check('DELETE of a missing object with If-Match is still 404', 404 === wsafeRequest(__FILE__, $db, 'DELETE', '/fog/os/7', '', ['HTTP_IF_MATCH' => $seven])['status']);

// The tag is keyed (see tests/api-etag-key.test.php for the formula). Through
// the router: a change to a field the response strips still changes the tag, so
// If-Match still catches it, and neither the stripped value nor the key is in
// any answer.
$made = wsafeRequest(__FILE__, $db, 'POST', '/fog/host', '{"name":"hiddenfield"}');
$hostId = (int)(json_decode($made['body'], true)['id'] ?? 0);
$pdo->exec("UPDATE `hosts` SET `hostADPass` = 'secret-one-pw' WHERE `hostID` = $hostId");
$h1 = wsafeRequest(__FILE__, $db, 'GET', "/fog/host/$hostId");
$pdo->exec("UPDATE `hosts` SET `hostADPass` = 'secret-two-pw' WHERE `hostID` = $hostId");
$h2 = wsafeRequest(__FILE__, $db, 'GET', "/fog/host/$hostId");
$t->check('the host exists for the hidden-field case', $hostId > 0 && 200 === $h1['status']);
$t->check('a change to a field the response strips changes the tag', '' !== ($h1['headers']['etag'] ?? '') && ($h1['headers']['etag'] ?? '') !== ($h2['headers']['etag'] ?? ''));
$t->check('the answer carries no stripped value', false === strpos($h1['body'] . $h2['body'], 'secret-one-pw') && false === strpos($h1['body'] . $h2['body'], 'secret-two-pw'));
$r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/host/$hostId", '{"description":"x"}', ['HTTP_IF_MATCH' => (string)$h1['headers']['etag']]);
$t->check('If-Match with the tag from before the hidden change answers 412', 412 === $r['status']);
$keyRow = $pdo->query("SELECT `settingID`, `settingValue`, `settingCategory` FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'")->fetch(\PDO::FETCH_ASSOC);
$t->check('the first tag created FOG_API_ETAG_KEY, 64 hex, in API System', is_array($keyRow) && 1 === preg_match('/^[0-9a-f]{64}$/', (string)$keyRow['settingValue']) && 'API System' === $keyRow['settingCategory']);
$t->check('tags from separate requests agree, so one key serves them all', ($h2['headers']['etag'] ?? '') === (wsafeRequest(__FILE__, $db, 'GET', "/fog/host/$hostId")['headers']['etag'] ?? ''));
$one = wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/' . (int)$keyRow['settingID']);
$t->check('GET /setting/<id> of the key answers its name and not its value', 200 === $one['status'] && false !== strpos($one['body'], 'FOG_API_ETAG_KEY') && false === strpos($one['body'], (string)$keyRow['settingValue']));
$listed = wsafeRequest(__FILE__, $db, 'GET', '/fog/setting?length=500');
$t->check('GET /setting never lists the key value', 200 === $listed['status'] && false === strpos($listed['body'], (string)$keyRow['settingValue']));
$docs = wsafeRequest(__FILE__, $db, 'GET', '/fog/system/openapi');
$t->check('the OpenAPI document never holds the key value', 200 === $docs['status'] && false === strpos($docs['body'], (string)$keyRow['settingValue']));

// The lock: a lock another connection holds, longer than 5 seconds, answers
// 503 server.busy with Retry-After. A request with no If-Match takes no lock
// and is not held up.
$pdo->exec("UPDATE `os` SET `osName` = 'before' WHERE `osID` = 1");
$tag = (string)($get()['headers']['etag'] ?? '');
$holder = wsafePdo($db);
$lockName = 'fog_etag_' . md5($db . '.os.1');
// The same row of another FOG database on this server. Its lock must not hold
// this one up: a lock name is for the whole server.
$otherName = 'fog_etag_' . md5('other_fog.os.1');
$holder->query("SELECT GET_LOCK('$otherName', 5), GET_LOCK('fog_etag_os_1', 5)")->fetchAll();
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"before"}', ['HTTP_IF_MATCH' => $tag]);
$t->check('a lock of another FOG database does not hold up this one', 200 === $r['status']);
$holder->query("SELECT RELEASE_LOCK('$otherName'), RELEASE_LOCK('fog_etag_os_1')")->fetchAll();
$tag = (string)($get()['headers']['etag'] ?? '');
$t->check('the test holds the object lock', '1' === (string)$holder->query("SELECT GET_LOCK('$lockName', 30)")->fetchColumn());
$start = microtime(true);
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"blocked"}', ['HTTP_IF_MATCH' => $tag]);
$waited = microtime(true) - $start;
$t->check('a busy lock answers 503', 503 === $r['status']);
$t->check('the 503 code is server.busy', 'server.busy' === (json_decode($r['body'], true)['code'] ?? ''));
$t->check('the 503 carries Retry-After: 1', '1' === ($r['headers']['retry-after'] ?? ''));
$t->check('the request waited about 5 seconds for the lock', $waited >= 4.5 && $waited < 9);
$t->check('the busy request changed nothing', 'before' === $name());
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/os/1', '{"name":"free"}');
$t->check('a PUT with no If-Match is not held up by the lock', 200 === $r['status'] && 'free' === $name());
$holder->query("SELECT RELEASE_LOCK('$lockName')")->fetchColumn();

// Concurrency: two PUTs with the same If-Match, started together, 20 times.
// Exactly one wins; the loser sees 412; the row holds the winner's value.
$slow = ['SNAP_SLOW_SQL' => '/^INSERT INTO .os. /', 'SNAP_SLOW_MS' => '250'];
$bad = [];
for ($round = 1; $round <= 20; $round++) {
    $pdo->exec("UPDATE `os` SET `osName` = 'before' WHERE `osID` = 1");
    $tag = (string)($get()['headers']['etag'] ?? '');
    $res = wsafeConcurrent(
        __FILE__,
        $db,
        [
            ['PUT', '/fog/os/1', '{"name":"A"}', ['HTTP_IF_MATCH' => $tag]],
            ['PUT', '/fog/os/1', '{"name":"B"}', ['HTTP_IF_MATCH' => $tag]],
        ],
        $slow
    );
    $statuses = [$res[0]['status'], $res[1]['status']];
    sort($statuses);
    $winner = 200 === $res[0]['status'] ? 'A' : 'B';
    if ([200, 412] !== $statuses || $winner !== $name()) {
        $bad[] = "round $round: " . implode('/', [$res[0]['status'], $res[1]['status']]) . ' stored=' . $name();
    }
}
$t->check('20 rounds of two overlapping PUTs: one 200, one 412, the row is the winner\'s (' . implode('; ', $bad) . ')', [] === $bad);

$t->finish();
