<?php
/**
 * Who may post to service/nodereport.php (#2974, ADR 0059).
 *
 * Runs the real FOG\Net\NodeReportEndpoint::handle() with real keys, against
 * a scratch database. A request is a JSON body with one `stats` operation,
 * signed as a node signs it. The test checks that:
 *  - a good request is accepted, and its operation runs;
 *  - a body that changed after signing is refused;
 *  - a signed time too old, or too far ahead, is refused;
 *  - a nonce used before is refused (a replay), and a refused request does not
 *    use the nonce of a good one;
 *  - a key the master has never seen is refused;
 *  - a pending key is refused, and the approved key of the record still works;
 *  - the key of node A on a row of node B is refused, whether the request
 *    names B in nodeIDs (the whole request is refused) or B only in an
 *    operation (that operation is refused and nothing is written);
 *  - a signature for another path, a bad signature, a bad header, a GET and an
 *    oversize body are refused.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_auth_<pid>.
 *
 * Usage: php tests/node-report-auth.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node report auth: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;

$pdo = nodeReportRigOpen('auth');
$t = new FogChecks();

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-nodereport-auth-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

const PATH = '/fog/service/nodereport.php';
$now = 1800000000;

// Node 1 and node 2 are two machines, each with its own key.
nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 2, 1, false, '10.0.0.2');
list($fileA, $pemA, $fpA) = nodeReportRigKey($dir, 'a.key');
list($fileB, $pemB, $fpB) = nodeReportRigKey($dir, 'b.key');
list($fileX, $pemX, $fpX) = nodeReportRigKey($dir, 'x.key');
NodeIdentity::enroll([1], $pemA);
NodeIdentity::enroll([2], $pemB);

/**
 * The stats operation for some nodes.
 */
function authStats(array $nodeIDs, int $chunks = 7): array
{
    return [
        'op' => 'stats', 'nodeIDs' => $nodeIDs, 'chunks' => $chunks, 'bytes' => 100,
        'logical' => 200, 'at' => 5
    ];
}

/**
 * Does one request, and returns [code, payload].
 */
function authCall(array $headers, string $body, int $now, string $path = PATH, string $method = 'POST'): array
{
    return NodeReportEndpoint::handle($headers, $method, $path, $body, $now);
}

/**
 * The stored chunk count of a node, or null.
 */
function authChunks(\PDO $pdo, int $node)
{
    $v = $pdo->query('SELECT `iasChunks` FROM `imageArchiveStats` WHERE `iasNodeID` = ' . $node)->fetchColumn();
    return false === $v ? null : (int)$v;
}

// A good request.
list($h, $b) = nodeReportRigRequest($fileA, $fpA, PATH, ['nodeIDs' => [1], 'ops' => [authStats([1], 7)]], $now);
list($code, $out) = authCall($h, $b, $now);
$t->check('a good request is accepted', 200 === $code && true === ($out['results'][0]['ok'] ?? null));
$t->check('and its operation ran', 7 === authChunks($pdo, 1));

// The same request again: a replay.
list($code) = authCall($h, $b, $now);
$t->check('the same request again is refused (replayed nonce)', 401 === $code);
$t->check('the replay changed nothing', 7 === authChunks($pdo, 1));

// A body that changed after it was signed.
list($h, $b) = nodeReportRigRequest($fileA, $fpA, PATH, ['nodeIDs' => [1], 'ops' => [authStats([1], 8)]], $now);
$tampered = str_replace('"chunks":8', '"chunks":9', $b);
$t->check('the tamper is a real change of the body', $tampered !== $b);
list($code) = authCall($h, $tampered, $now);
$t->check('a body that changed is refused', 401 === $code);
$t->check('nothing was written for it', 7 === authChunks($pdo, 1));
// The refused request did not use the nonce: the true body still goes through.
list($code) = authCall($h, $b, $now);
$t->check('a refused request does not use its nonce', 200 === $code && 8 === authChunks($pdo, 1));

// Time.
list($h, $b) = nodeReportRigRequest($fileA, $fpA, PATH, ['ops' => [authStats([1], 20)]], $now - 301);
list($code) = authCall($h, $b, $now);
$t->check('a time 301 seconds old is refused', 401 === $code);
list($h, $b) = nodeReportRigRequest($fileA, $fpA, PATH, ['ops' => [authStats([1], 20)]], $now + 301);
list($code) = authCall($h, $b, $now);
$t->check('a time 301 seconds ahead is refused', 401 === $code);
list($h, $b) = nodeReportRigRequest($fileA, $fpA, PATH, ['ops' => [authStats([1], 21)]], $now - 300);
list($code) = authCall($h, $b, $now);
$t->check('a time 300 seconds old is accepted', 200 === $code && 21 === authChunks($pdo, 1));

// A nonce stays until its request cannot pass the time check: a replay at the
// last second of the window is still refused.
list($code) = authCall($h, $b, $now);
$t->check('a replay at the edge of the window is refused', 401 === $code);
$later = $now + 299;
list($code) = authCall($h, $b, $later);
$t->check('and a replay 299 seconds later is refused', 401 === $code);
$rows = (int)$pdo->query('SELECT COUNT(*) FROM `nodeReportNonces`')->fetchColumn();
list($h2, $b2) = nodeReportRigRequest($fileA, $fpA, PATH, ['ops' => [authStats([1], 22)]], $now + 600);
list($code) = authCall($h2, $b2, $now + 600);
$t->check(
    'a request 600 seconds on is accepted and purges the old nonces',
    $rows > 1 && 200 === $code
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `nodeReportNonces`')->fetchColumn()
);
$now = $now + 600;

// A key the master has never seen.
list($h, $b) = nodeReportRigRequest($fileX, $fpX, PATH, ['ops' => [authStats([1], 30)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('an unknown key is refused', 401 === $code && 22 === authChunks($pdo, 1));
// A known fingerprint with another key's signature.
list($h, $b) = nodeReportRigRequest($fileX, $fpA, PATH, ['ops' => [authStats([1], 30)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('the fingerprint of a known key with the signature of another is refused', 401 === $code);

// A pending key signs nothing; the approved key still does.
NodeIdentity::enroll([1], $pemX);
$t->check('the key is pending', 'pending' === NodeIdentity::stateOf(1)['state']);
list($h, $b) = nodeReportRigRequest($fileX, $fpX, PATH, ['ops' => [authStats([1], 31)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('a pending key is refused', 401 === $code && 22 === authChunks($pdo, 1));
list($h, $b) = nodeReportRigRequest($fileA, $fpA, PATH, ['ops' => [authStats([1], 32)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('the approved key of that record still works', 200 === $code && 32 === authChunks($pdo, 1));
NodeIdentity::approvePending(1, $fpX);
list($h, $b) = nodeReportRigRequest($fileX, $fpX, PATH, ['ops' => [authStats([1], 33)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('an approved key works', 200 === $code && 33 === authChunks($pdo, 1));
list($h, $b) = nodeReportRigRequest($fileA, $fpA, PATH, ['ops' => [authStats([1], 34)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('the replaced key no longer works', 401 === $code && 33 === authChunks($pdo, 1));

// The key of node 2 (B) on node 1's row.
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['nodeIDs' => [1], 'ops' => [authStats([1], 40)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('a key that names only node records it is not bound to is refused (403)', 403 === $code && 33 === authChunks($pdo, 1));
// One unbound record beside a bound one: the request is accepted, the acting
// set is the bound record, and an operation on the other row is refused.
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['nodeIDs' => [1, 2], 'ops' => [authStats([1], 40), authStats([2], 41)]], $now);
list($code, $out) = authCall($h, $b, $now);
$t->check(
    'one unbound node record in nodeIDs beside a bound one is accepted',
    200 === $code && false === $out['results'][0]['ok'] && true === $out['results'][1]['ok']
);
$t->check('the operation on the unbound record is refused, the one on its own runs', 33 === authChunks($pdo, 1) && 41 === authChunks($pdo, 2));
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['ops' => [authStats([1], 42), authStats([2], 43)]], $now);
list($code, $out) = authCall($h, $b, $now);
$t->check(
    'an operation on a node record of another key is refused, its neighbor runs',
    200 === $code && false === $out['results'][0]['ok'] && true === $out['results'][1]['ok']
    && 33 === authChunks($pdo, 1) && 43 === authChunks($pdo, 2)
);

// The rest of the envelope.
list($h, $b) = nodeReportRigRequest($fileB, $fpB, '/fog/service/other.php', ['ops' => [authStats([2], 50)]], $now);
list($code) = authCall($h, $b, $now);
$t->check('a signature for another path is refused', 401 === $code && 43 === authChunks($pdo, 2));
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['ops' => [authStats([2], 51)]], $now);
$h['x-fog-node-sig'] = substr($h['x-fog-node-sig'], 0, -4) . 'AAAA';
list($code) = authCall($h, $b, $now);
$t->check('a bad signature is refused', 401 === $code);
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['ops' => [authStats([2], 52)]], $now);
unset($h['x-fog-node-nonce']);
list($code) = authCall($h, $b, $now);
$t->check('a missing nonce header is refused', 401 === $code);
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['ops' => [authStats([2], 53)]], $now, 'short');
list($code) = authCall($h, $b, $now);
$t->check('a nonce that is not 64 hex characters is refused', 401 === $code);
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['ops' => [authStats([2], 54)]], $now);
list($code) = authCall($h, $b, $now, PATH, 'GET');
$t->check('a GET is refused', 405 === $code);
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['ops' => [authStats([2], 55)]], $now);
list($code) = authCall($h, str_repeat('x', NodeReportEndpoint::MAX_BODY + 1), $now);
$t->check('an oversize body is refused', 413 === $code);
list($h, $b) = nodeReportRigRequest($fileB, $fpB, PATH, ['ops' => 'nope'], $now);
list($code) = authCall($h, $b, $now);
$t->check('a body with no operation list is refused (400)', 400 === $code);
$t->check('nothing of these was written', 43 === authChunks($pdo, 2));

$t->finish();
