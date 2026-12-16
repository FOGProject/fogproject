<?php
/**
 * The nodeCreds operation hands a node only what belongs to it (#2998, ADR 0063).
 *
 * A node gets its own signing key, its own snapin content key, and the FTP
 * login of its push targets. It never gets the key or the content key of any
 * other record, and never the login of a node that is not a push target. The
 * main server makes the key of a record whose column is empty, once.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' FOG_TEST_USER=root \
 *        php tests/node-creds-ownership-db.test.php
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
    echo "SKIP node creds ownership: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Agent\Snapins;
use FOG\Net\NodeCreds;

$pdo = nodeReportRigOpen('creds');
$pdo->exec("SET SESSION sql_mode=''");
$t = new FogChecks();

// g1: node 1 (master), node 2. g2: node 3 (master). g3: node 4 (master).
// Image 10 is in g1 and g2, so g2's master is a push target of g1's.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2'), (3, 'g3')");
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,"
    . " `ngmHostname`, `ngmUser`, `ngmPass`, `ngmKey`) VALUES"
    . " (1, 'n1', 1, '1', '1', '127.0.0.1', 'u1', 'pass-1', 'key-1'),"
    . " (2, 'n2', 1, '0', '1', '127.0.0.2', 'u2', 'pass-2', ''),"
    . " (3, 'n3', 2, '1', '1', '127.0.0.3', 'u3', 'pass-3', 'key-3'),"
    . " (4, 'n4', 3, '1', '1', '127.0.0.4', 'u4', 'pass-4', 'key-4')"
);
nodeReportRigImage($pdo, 10);
$pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1), (10, 2, 0)");
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_AGENT_CONTENT_SECRET', 'content-root')");

$r = NodeCreds::run(['op' => 'nodeCreds'], [1]);
$json = json_encode($r);
$t->check('the operation succeeds for a master node', true === $r['ok']);
$t->check('node 1 gets its own key', 'key-1' === ($r['creds']['nodes']['1']['key'] ?? null));
$t->check('node 1 gets its own content key', '' !== (string)($r['creds']['nodes']['1']['contentKey'] ?? ''));
$t->check('only the asking record is in nodes', [1] === array_keys($r['creds']['nodes']));
$t->check('its group mate is a target', 'u2' === ($r['creds']['targets']['2']['user'] ?? null) && 'pass-2' === ($r['creds']['targets']['2']['pass'] ?? null));
$t->check('the master of a group that shares an image is a target', 'pass-3' === ($r['creds']['targets']['3']['pass'] ?? null));
$t->check('a node of an unrelated group is not a target', !isset($r['creds']['targets']['4']));
$t->check('the asking record is not its own target', !isset($r['creds']['targets']['1']));
$t->check('no other record key is in the reply', false === strpos($json, 'key-3') && false === strpos($json, 'key-4'));
$t->check('no login of an unrelated node is in the reply', false === strpos($json, 'pass-4'));

$a = Snapins::nodeContentKey(1, 'content-root');
$b = Snapins::nodeContentKey(3, 'content-root');
$t->check('the content key differs for each record', $a !== $b && $a === $r['creds']['nodes']['1']['contentKey']);

// A non-master gets no targets.
$r2 = NodeCreds::run(['op' => 'nodeCreds'], [2]);
$t->check('a non-master node has no push target', [] === $r2['creds']['targets']);
$made = $r2['creds']['nodes']['2']['key'] ?? '';
$t->check('an empty key is made once, 64 hex characters', 1 === preg_match('/^[0-9a-f]{64}$/', $made));
$r3 = NodeCreds::run(['op' => 'nodeCreds'], [2]);
$t->check('the made key is stable on the next request', $made === ($r3['creds']['nodes']['2']['key'] ?? ''));
$stored = (string)$pdo->query('SELECT `ngmKey` FROM `nfsGroupMembers` WHERE `ngmID` = 2')->fetchColumn();
$t->check('the made key is stored', $made === $stored);

// Refusals.
$t->check('an extra field is refused', false === NodeCreds::run(['op' => 'nodeCreds', 'node' => 3], [1])['ok']);
$t->check('no record is refused', false === NodeCreds::run(['op' => 'nodeCreds'], [])['ok']);

// A disabled node is not a target.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
$r4 = NodeCreds::run(['op' => 'nodeCreds'], [1]);
$t->check('a disabled node is not a target', !isset($r4['creds']['targets']['2']));

$t->finish();
