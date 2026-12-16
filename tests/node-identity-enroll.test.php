<?php
/**
 * The enrollment of a storage node's report key (#2974, ADR 0059).
 *
 * Runs the real FOG\Net\NodeIdentity against a scratch database:
 *  - the first key of a node record is stored and approved at once (trust on
 *    first use), and every record at the address gets it;
 *  - the same key again changes nothing;
 *  - a different key is stored as pending, signs nothing, and the approved key
 *    stays in use;
 *  - an approve for another fingerprint changes nothing, and an approve for
 *    the pending one makes it the key and clears the pending slot;
 *  - a key that is not an EC P-256 public key is refused;
 *  - a key made on the node (ensureKey()) is mode 0600 and is kept on a second
 *    call.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_enroll_<pid>.
 *
 * Usage: php tests/node-identity-enroll.test.php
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
    echo "SKIP node identity enroll: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;

$pdo = nodeReportRigOpen('enroll');
$t = new FogChecks();

$dir = sys_get_temp_dir() . '/fog-nodeid-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($dir, 0700, true);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

nodeReportRigNode($pdo, 1, 1, true);
nodeReportRigNode($pdo, 2, 1, false);

list($fileA, $pemA, $fpA) = nodeReportRigKey($dir, 'a.key');
list($fileB, $pemB, $fpB) = nodeReportRigKey($dir, 'b.key');
$t->check('ensureKey makes a key file with mode 0600', 0600 === (fileperms($fileA) & 0777));
$t->check('the fingerprint is 64 hex characters', 1 === preg_match('/^[0-9a-f]{64}$/', $fpA));
$before = file_get_contents($fileA);
NodeIdentity::ensureKey($fileA);
$t->check('ensureKey keeps a key that exists', $before === file_get_contents($fileA));

// The first key: approved at once, for every record at the address.
$t->check('the first key is approved', 'approved' === NodeIdentity::enroll([1, 2], $pemA));
$t->check('record 1 is enrolled', 'enrolled' === NodeIdentity::stateOf(1)['state']);
$t->check('record 2 is enrolled', 'enrolled' === NodeIdentity::stateOf(2)['state']);
$found = NodeIdentity::lookup($fpA);
$t->check('the approved key is found, bound to both records', null !== $found && [1, 2] === $found['nodeIDs']);

// The same key again: nothing changes.
$stamp = $pdo->query('SELECT `niEnrolledAt`, `niApprovedAt` FROM `nodeIdentities` WHERE `niNodeID` = 1')
    ->fetch(\PDO::FETCH_ASSOC);
$t->check('the same key again is approved', 'approved' === NodeIdentity::enroll([1, 2], $pemA));
$t->check(
    'the same key again changes no row',
    $stamp === $pdo->query('SELECT `niEnrolledAt`, `niApprovedAt` FROM `nodeIdentities` WHERE `niNodeID` = 1')
        ->fetch(\PDO::FETCH_ASSOC)
        && 2 === (int)$pdo->query('SELECT COUNT(*) FROM `nodeIdentities`')->fetchColumn()
);

// A different key: pending, and it signs nothing.
$t->check('a different key is pending', 'pending' === NodeIdentity::enroll([1, 2], $pemB));
$st = NodeIdentity::stateOf(1);
$t->check(
    'the record shows pending, with both fingerprints',
    'pending' === $st['state'] && $fpA === $st['fingerprint'] && $fpB === $st['pending']
);
$t->check('the pending key is not found as a key', null === NodeIdentity::lookup($fpB));
$t->check('the approved key is still found', null !== NodeIdentity::lookup($fpA));
$t->check('the pending key again is still pending', 'pending' === NodeIdentity::enroll([1, 2], $pemB));

// Approve.
$t->check(
    'approve for another fingerprint changes nothing',
    false === NodeIdentity::approvePending(1, $fpA)
    && false === NodeIdentity::approvePending(1, str_repeat('0', 64))
    && 'pending' === NodeIdentity::stateOf(1)['state']
);
$t->check('approve for the pending fingerprint works', true === NodeIdentity::approvePending(1, $fpB));
$st = NodeIdentity::stateOf(1);
$t->check(
    'record 1 is enrolled with the new key, nothing pending',
    'enrolled' === $st['state'] && $fpB === $st['fingerprint'] && '' === $st['pending']
);
$new = NodeIdentity::lookup($fpB);
$t->check('the new key is found, bound to record 1 only', null !== $new && [1] === $new['nodeIDs']);
$old = NodeIdentity::lookup($fpA);
$t->check('the old key is found for record 2 only', null !== $old && [2] === $old['nodeIDs']);
$t->check('approving again changes nothing', false === NodeIdentity::approvePending(1, $fpB));

// A key that is not a P-256 public key.
$rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$rsaPem = openssl_pkey_get_details($rsa)['key'];
$t->check('an RSA key is refused', '' === NodeIdentity::enroll([2], $rsaPem));
$t->check('garbage is refused', '' === NodeIdentity::enroll([2], 'not a key'));
$t->check('no node record is refused', '' === NodeIdentity::enroll([], $pemA));
$p384 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
$t->check('a P-384 key is refused', '' === NodeIdentity::enroll([2], openssl_pkey_get_details($p384)['key']));
$st2 = NodeIdentity::stateOf(2);
$t->check(
    'a refused key leaves the record alone',
    'pending' === $st2['state'] && $fpA === $st2['fingerprint'] && $fpB === $st2['pending']
);

// A record with no key.
$t->check('a record with no key reads none', 'none' === NodeIdentity::stateOf(77)['state']);

$t->finish();
