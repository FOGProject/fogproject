<?php
/**
 * The `pin` operation of service/nodereport.php (#2987, ADR 0061).
 *
 * Runs the real FOG\Net\NodeReportEndpoint::handle() against a scratch
 * database. A storage node reports the pin of its web key for a record of its
 * own. The test checks that:
 *  - a pin for a record in the key's set is written to ngmTlsPin only;
 *  - the same pin again answers ok with no change;
 *  - a pin for a record outside the key's set is refused, and the record keeps
 *    its pin, whether the request names that record in nodeIDs or only in the
 *    operation;
 *  - a value that is not the shape of a pin, and an id that is not a number,
 *    are refused;
 *  - the write touches no other column.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_pin_<pid>.
 *
 * Usage: php tests/node-report-pin.test.php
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
    echo "SKIP node report pin: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;

$pdo = nodeReportRigOpen('pin');
$t = new FogChecks();

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-nodereport-pin-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

const PIN_PATH = '/fog/service/nodereport.php';
$now = 1800000000;
$pinA = base64_encode(hash('sha256', 'key a', true));
$pinB = base64_encode(hash('sha256', 'key b', true));

nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 2, 1, false, '10.0.0.2');
list($fileA, $pemA, $fpA) = nodeReportRigKey($dir, 'a.key');
list($fileB, $pemB, $fpB) = nodeReportRigKey($dir, 'b.key');
NodeIdentity::enroll([1], $pemA);
NodeIdentity::enroll([2], $pemB);

/**
 * Sends one pin operation signed with a key, and returns [code, payload].
 */
function pinCall($file, $fp, array $doc, $now)
{
    list($h, $b) = nodeReportRigRequest($file, $fp, PIN_PATH, $doc, $now);
    return NodeReportEndpoint::handle($h, 'POST', PIN_PATH, $b, $now);
}

function pinOf(\PDO $pdo, $id)
{
    return (string)$pdo->query('SELECT `ngmTlsPin` FROM `nfsGroupMembers` WHERE `ngmID` = ' . (int)$id)->fetchColumn();
}

list($code, $out) = pinCall($fileA, $fpA, ['nodeIDs' => [1], 'ops' => [['op' => 'pin', 'id' => 1, 'pin' => $pinA]]], $now);
$t->check(
    'a pin for a record of the key is written',
    200 === $code && true === $out['results'][0]['ok'] && true === $out['results'][0]['changed'] && $pinA === pinOf($pdo, 1)
);
$before = $pdo->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetch(\PDO::FETCH_ASSOC);
list($code, $out) = pinCall($fileA, $fpA, ['nodeIDs' => [1], 'ops' => [['op' => 'pin', 'id' => 1, 'pin' => $pinA]]], $now);
$t->check('the same pin again is ok with no change', true === $out['results'][0]['ok'] && false === $out['results'][0]['changed']);
list($code, $out) = pinCall($fileA, $fpA, ['nodeIDs' => [1], 'ops' => [['op' => 'pin', 'id' => 1, 'pin' => $pinB]]], $now);
$after = $pdo->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetch(\PDO::FETCH_ASSOC);
unset($before['ngmTlsPin'], $after['ngmTlsPin']);
$t->check('a new pin replaces the old one', $pinB === pinOf($pdo, 1));
$t->check('the write touches no other column', $before === $after);

// A record of another key.
list($code, $out) = pinCall($fileA, $fpA, ['nodeIDs' => [1], 'ops' => [['op' => 'pin', 'id' => 2, 'pin' => $pinA]]], $now);
$t->check(
    'a pin for a record outside the key set is refused when only the operation names it',
    200 === $code && false === $out['results'][0]['ok'] && '' === pinOf($pdo, 2)
);
list($code, $out) = pinCall($fileA, $fpA, ['nodeIDs' => [1, 2], 'ops' => [['op' => 'pin', 'id' => 2, 'pin' => $pinA]]], $now);
$t->check(
    'and when nodeIDs names it too',
    200 === $code && false === $out['results'][0]['ok'] && '' === pinOf($pdo, 2)
);
list($code) = pinCall($fileA, $fpA, ['nodeIDs' => [2], 'ops' => [['op' => 'pin', 'id' => 2, 'pin' => $pinA]]], $now);
$t->check('and the whole request is refused when nodeIDs names only that record', 403 === $code && '' === pinOf($pdo, 2));

// The value.
foreach (['', 'not a pin', str_repeat('A', 43), $pinA . 'x', "'; DROP TABLE x; --"] as $bad) {
    list($code, $out) = pinCall($fileA, $fpA, ['nodeIDs' => [1], 'ops' => [['op' => 'pin', 'id' => 1, 'pin' => $bad]]], $now);
    $t->check('a value that is not a pin is refused: ' . substr($bad, 0, 12), false === $out['results'][0]['ok'] && $pinB === pinOf($pdo, 1));
}
list($code, $out) = pinCall($fileA, $fpA, ['nodeIDs' => [1], 'ops' => [['op' => 'pin', 'id' => 'one', 'pin' => $pinA]]], $now);
$t->check('an id that is not a number is refused', false === $out['results'][0]['ok'] && $pinB === pinOf($pdo, 1));

$t->finish();
