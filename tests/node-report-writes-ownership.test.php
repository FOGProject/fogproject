<?php
/**
 * What a signed node report may write to the database (#2988, ADR 0061).
 *
 * Runs the real FOG\Net\NodeReportEndpoint::handle() and NodeReportOps against
 * a scratch database, with two keys. Key A is bound to node 1, the master of
 * group 1 (node 3 is a plain member of group 1). Key B is bound to node 2, the
 * master of group 2 (node 4 is a member). Image 10 and sync path 5 belong to
 * group 1; image 11 and sync path 6 belong to group 2. For each operation it
 * checks:
 *  - a row of the key's own node is written;
 *  - a row of a node in a group the key's node masters is written (the target
 *    rule), and a row of the master of a group the item belongs to is written;
 *  - a row of a node outside both is refused and changes nothing;
 *  - an unknown field, or a bad value, is refused.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_wr_<pid>.
 *
 * Usage: php tests/node-report-writes-ownership.test.php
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
    echo "SKIP node report writes ownership: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\NodeWrites;

$pdo = nodeReportRigOpen('wr');
$t = new FogChecks();
// This process is the main server: the endpoint writes directly.
NodeWrites::useForTest(null, false);

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-nodereport-wr-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

const PATH = '/fog/service/nodereport.php';
$GLOBALS['clock'] = 1800000000;

nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 3, 1, false, '10.0.0.3');
nodeReportRigNode($pdo, 2, 2, true, '10.0.0.2');
nodeReportRigNode($pdo, 4, 2, false, '10.0.0.4');
list($fileA, $pemA, $fpA) = nodeReportRigKey($dir, 'a.key');
list($fileB, $pemB, $fpB) = nodeReportRigKey($dir, 'b.key');
NodeIdentity::enroll([1], $pemA);
NodeIdentity::enroll([2], $pemB);

/**
 * Sends one operation as a node; returns its result.
 */
function wrOne(string $who, array $op): array
{
    global $fileA, $fpA, $fileB, $fpB;
    $now = ++$GLOBALS['clock'];
    list($h, $b) = nodeReportRigRequest(
        'A' === $who ? $fileA : $fileB,
        'A' === $who ? $fpA : $fpB,
        PATH,
        ['ops' => [$op]],
        $now
    );
    list($code, $out) = NodeReportEndpoint::handle($h, 'POST', PATH, $b, $now);
    return 200 === $code ? $out['results'][0] : ['ok' => false, 'changed' => false, 'error' => "HTTP $code"];
}

/**
 * One value of one query.
 */
function wrVal(\PDO $pdo, string $sql)
{
    return $pdo->query($sql)->fetchColumn();
}

nodeReportRigImage($pdo, 10, 1, 1);
nodeReportRigImage($pdo, 11, 1, 1);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1), (11, 2, 1)');
$pdo->exec(
    "INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`) VALUES (5, 'five', '/five'), (6, 'six', '/six')"
);
$pdo->exec(
    'INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`, `spgaPrimary`)'
    . ' VALUES (5, 1, 1), (6, 2, 1)'
);

// ---- verify ----------------------------------------------------------------
$iv = static function (int $image, int $node) use ($pdo) {
    return (int)wrVal($pdo, "SELECT COUNT(*) FROM `imageVerifications` WHERE `ivImageID` = $image AND `ivNodeID` = $node");
};
$rec = static function (int $image, int $node, array $values = ['state' => 'verified', 'generation' => 1]) {
    return ['op' => 'verify', 'kind' => 'record', 'image' => $image, 'node' => $node, 'values' => $values, 'unless' => null];
};
$r = wrOne('A', $rec(10, 1));
$t->check('verify record of the own node works', true === $r['ok'] && 1 === $iv(10, 1));
$t->check('and writes the state', 'verified' === wrVal($pdo, 'SELECT `ivState` FROM `imageVerifications` WHERE `ivNodeID` = 1'));
$r = wrOne('A', $rec(10, 3));
$t->check('verify record of a member of a group the node masters works', true === $r['ok'] && 1 === $iv(10, 3));
$r = wrOne('A', $rec(10, 2));
$t->check('verify record of the master of a group the image is not in is refused', false === $r['ok'] && 0 === $iv(10, 2));
$r = wrOne('A', $rec(10, 4));
$t->check('verify record of a node of another group is refused', false === $r['ok'] && 0 === $iv(10, 4));
$r = wrOne('A', $rec(11, 2));
$t->check('verify record of the master of a group the image belongs to works', true === $r['ok'] && 1 === $iv(11, 2));
$r = wrOne('A', $rec(11, 4));
$t->check('but not of a plain member of that group', false === $r['ok'] && 0 === $iv(11, 4));
$r = wrOne('A', $rec(10, 1, ['state' => 'verified', 'bogus' => 1]));
$t->check('verify record with an unknown value is refused', false === $r['ok']);
$r = wrOne('A', $rec(10, 1, ['state' => 'nonsense']));
$t->check('verify record with a bad state is refused', false === $r['ok']);
$r = wrOne('A', $rec(10, 1, ['readAt' => 'yesterday']));
$t->check('verify record with a bad time is refused', false === $r['ok']);
$bad = $rec(10, 1);
$bad['extra'] = 1;
$t->check('verify record with an unknown field is refused', false === wrOne('A', $bad)['ok']);

$r = wrOne('A', ['op' => 'verify', 'kind' => 'due', 'image' => 10, 'node' => 1]);
$t->check('verify due works for the own node', true === $r['ok'] && 2 === (int)wrVal($pdo, 'SELECT `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = 10 AND `ivNodeID` = 1'));
// Key B (node 2) has no claim on node 3: node 3 is a plain member of group 1.
$req3 = static function () use ($pdo) {
    return (int)wrVal($pdo, 'SELECT `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = 10 AND `ivNodeID` = 3');
};
$before = $req3();
$r = wrOne('B', ['op' => 'verify', 'kind' => 'due', 'image' => 10, 'node' => 3]);
$t->check('verify due for a node of another key is refused', false === $r['ok'] && $before === $req3());
$r = wrOne('A', ['op' => 'verify', 'kind' => 'repairing', 'image' => 10, 'node' => 1, 'generation' => 1]);
$t->check('verify repairing answers whether it was a repair', true === $r['ok'] && array_key_exists('repair', $r));
$r = wrOne('B', ['op' => 'verify', 'kind' => 'repairing', 'image' => 10, 'node' => 3, 'generation' => 1]);
$t->check('verify repairing for a node of another key is refused', false === $r['ok'] && $before === $req3());
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 3 WHERE `ivImageID` = 10 AND `ivNodeID` IN (1, 3)');
$r = wrOne('B', ['op' => 'verify', 'kind' => 'demote', 'image' => 10, 'node' => 3]);
$t->check('verify demote for a node of another key is refused', false === $r['ok'] && 3 === $req3());
$r = wrOne('A', ['op' => 'verify', 'kind' => 'demote', 'image' => 10, 'node' => 1]);
$t->check('verify demote of the own node works', true === $r['ok'] && 2 === (int)wrVal($pdo, 'SELECT `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = 10 AND `ivNodeID` = 1'));
$r = wrOne('B', ['op' => 'verify', 'kind' => 'clearRequested', 'image' => 10, 'node' => 3, 'passStart' => '2099-01-01 00:00:00']);
$t->check('verify clearRequested for a node of another key is refused', false === $r['ok'] && 3 === $req3());
$r = wrOne('A', ['op' => 'verify', 'kind' => 'clearRequested', 'image' => 10, 'node' => 1, 'passStart' => '2099-01-01 00:00:00']);
$t->check('verify clearRequested of the own node works', true === $r['ok'] && 0 === (int)wrVal($pdo, 'SELECT `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = 10 AND `ivNodeID` = 1'));
$r = wrOne('A', ['op' => 'verify', 'kind' => 'scheduled', 'nodeIDs' => [1, 3]]);
$t->check('verify scheduled names own nodes only', false === $r['ok']);
$r = wrOne('A', ['op' => 'verify', 'kind' => 'scheduled', 'nodeIDs' => [1]]);
$t->check('verify scheduled of the own node works', true === $r['ok']);
$r = wrOne('A', ['op' => 'verify', 'kind' => 'nonsense', 'image' => 10, 'node' => 1]);
$t->check('verify with an unknown kind is refused', false === $r['ok']);

// ---- hashStore, hashForget -------------------------------------------------
$sha = str_repeat('a', 64);
$row = static function (int $node, string $path = '/images/x') use ($sha) {
    return ['node' => $node, 'path' => $path, 'size' => 1, 'mtime' => 2, 'ctime' => 3, 'sha256' => $sha];
};
$fh = static function (int $node) use ($pdo) {
    return (int)wrVal($pdo, "SELECT COUNT(*) FROM `fileHashes` WHERE `fhNodeID` = $node");
};
$r = wrOne('A', ['op' => 'hashStore', 'rows' => [$row(1, '/images/a'), $row(3, '/images/b')]]);
$t->check('hashStore of the own node and a member of its group works', true === $r['ok'] && 1 === $fh(1) && 1 === $fh(3));
$t->check('and the master computes the path hash', hash('sha256', '/images/a') === wrVal($pdo, 'SELECT `fhPathHash` FROM `fileHashes` WHERE `fhNodeID` = 1'));
$r = wrOne('A', ['op' => 'hashStore', 'rows' => [$row(1, '/images/c'), $row(2, '/images/c')]]);
$t->check('hashStore with one row of another group is refused whole', false === $r['ok'] && 1 === $fh(1) && 0 === $fh(2));
$r = wrOne('A', ['op' => 'hashStore', 'rows' => [$row(4)]]);
$t->check('hashStore of a node of another group is refused', false === $r['ok'] && 0 === $fh(4));
$bad = $row(1);
$bad['sha256'] = 'zz';
$t->check('hashStore with a bad hash is refused', false === wrOne('A', ['op' => 'hashStore', 'rows' => [$bad]])['ok']);
$bad = $row(1);
$bad['extra'] = 1;
$t->check('hashStore with an unknown field is refused', false === wrOne('A', ['op' => 'hashStore', 'rows' => [$bad]])['ok']);
$h = hash('sha256', '/images/a');
$r = wrOne('B', ['op' => 'hashForget', 'node' => 1, 'pathHash' => $h]);
$t->check('hashForget of a node of another key is refused', false === $r['ok'] && 1 === $fh(1));
$r = wrOne('A', ['op' => 'hashForget', 'node' => 1, 'pathHash' => $h]);
$t->check('hashForget of the own node works', true === $r['ok'] && 0 === $fh(1));

// ---- syncState -------------------------------------------------------------
$ss = static function (int $item, int $node) use ($pdo) {
    return (int)wrVal($pdo, "SELECT COUNT(*) FROM `syncStates` WHERE `ssItemID` = $item AND `ssNodeID` = $node");
};
$st = static function (int $item, int $node, string $state = 'insync') {
    return ['op' => 'syncState', 'kind' => 'syncpath', 'item' => $item, 'node' => $node, 'state' => $state, 'message' => 'm'];
};
$r = wrOne('A', $st(5, 3));
$t->check('syncState of a member of the mastered group works', true === $r['ok'] && 1 === $ss(5, 3));
$r = wrOne('A', $st(5, 2));
$t->check('syncState of the master of a group the item is not in is refused', false === $r['ok'] && 0 === $ss(5, 2));
$r = wrOne('A', $st(6, 2));
$t->check('syncState of the master of a group the item belongs to works', true === $r['ok'] && 1 === $ss(6, 2));
$r = wrOne('A', $st(6, 4));
$t->check('syncState of a plain member of another group is refused', false === $r['ok'] && 0 === $ss(6, 4));
$t->check('syncState with a bad state is refused', false === wrOne('A', $st(5, 1, 'bogus'))['ok']);

// ---- cacheNode -------------------------------------------------------------
$scn = static function (int $node) use ($pdo) {
    return (int)wrVal($pdo, "SELECT COUNT(*) FROM `softwareCacheNodes` WHERE `scnNodeID` = $node");
};
$rc = ['op' => 'cacheNode', 'kind' => 'record', 'id' => 7, 'node' => 1, 'sha' => $sha, 'state' => 'held', 'message' => ''];
$t->check('cacheNode record of the own node works', true === wrOne('A', $rc)['ok'] && 1 === $scn(1));
$rc['node'] = 3;
$t->check('cacheNode record of another node, even of its group, is refused', false === wrOne('A', $rc)['ok'] && 0 === $scn(3));
$rc['node'] = 1;
$t->check('cacheNode record of a node of another key is refused', false === wrOne('B', $rc)['ok']);
$rs = ['op' => 'cacheNode', 'kind' => 'restamp', 'id' => 7, 'node' => 1, 'sha' => $sha];
$t->check('cacheNode restamp of the own node works', true === wrOne('A', $rs)['ok']);
$t->check('cacheNode restamp of a node of another key is refused', false === wrOne('B', $rs)['ok']);

// ---- syncCycle -------------------------------------------------------------
$t->check('syncCycle of the own node works', true === wrOne('A', ['op' => 'syncCycle', 'column' => 'ngmSyncCycleStart', 'nodeIDs' => [1]])['ok']
    && null !== wrVal($pdo, 'SELECT `ngmSyncCycleStart` FROM `nfsGroupMembers` WHERE `ngmID` = 1'));
$t->check('syncCycle of another node is refused', false === wrOne('A', ['op' => 'syncCycle', 'column' => 'ngmSyncCycleStart', 'nodeIDs' => [2]])['ok']
    && null === wrVal($pdo, 'SELECT `ngmSyncCycleStart` FROM `nfsGroupMembers` WHERE `ngmID` = 2'));
$t->check('syncCycle of a column that is no stamp is refused', false === wrOne('A', ['op' => 'syncCycle', 'column' => 'ngmPass', 'nodeIDs' => [1]])['ok']);

// ---- multicast -------------------------------------------------------------
$pdo->exec('INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`)'
    . ' VALUES (1, \'one\', 1), (2, \'two\', 1), (3, \'three\', 1)');
$sender = static function (int $id) use ($pdo) {
    return wrVal($pdo, "SELECT `msSenderNode` FROM `multicastSessions` WHERE `msID` = $id");
};
$r = wrOne('A', ['op' => 'mcClaim', 'session' => 1, 'node' => 2]);
$t->check('mcClaim for a node the key is not bound to is refused', false === $r['ok'] && null === $sender(1));
$r = wrOne('A', ['op' => 'mcClaim', 'session' => 1, 'node' => 1]);
$t->check('mcClaim of a free session works', true === $r['ok'] && true === $r['changed'] && 1 === (int)$sender(1));
$r = wrOne('B', ['op' => 'mcClaim', 'session' => 1, 'node' => 2]);
$t->check('mcClaim of a session another node holds does not take it', true === $r['ok'] && false === $r['changed'] && 1 === (int)$sender(1));
$r = wrOne('B', ['op' => 'mcState', 'session' => 1, 'fields' => ['senderpid' => 99]]);
$t->check('mcState on a session another node holds is refused', false === $r['ok']);
$r = wrOne('A', ['op' => 'mcState', 'session' => 1, 'fields' => ['senderpid' => 99, 'sendernode' => 2]]);
$t->check('mcState that names a node of another key is refused', false === $r['ok']);
$r = wrOne('A', ['op' => 'mcState', 'session' => 1, 'fields' => ['senderpid' => 99, 'bogus' => 1]]);
$t->check('mcState with an unknown field is refused', false === $r['ok']);
$r = wrOne('A', ['op' => 'mcState', 'session' => 1, 'fields' => ['senderpid' => 99, 'senderstart' => '2030-01-01 00:00:00']]);
$t->check('mcState on its own session works', true === $r['ok'] && 99 === (int)wrVal($pdo, 'SELECT `msSenderPID` FROM `multicastSessions` WHERE `msID` = 1'));
$r = wrOne('B', ['op' => 'mcStats', 'session' => 1, 'percent' => 50]);
$t->check('mcStats on a session another node holds is refused', false === $r['ok']);
$r = wrOne('A', ['op' => 'mcStats', 'session' => 1, 'percent' => 50]);
$t->check('mcStats on its own session works', true === $r['ok'] && 50 === (int)wrVal($pdo, 'SELECT `msPercent` FROM `multicastSessions` WHERE `msID` = 1'));
$t->check('mcStats over 100 is refused', false === wrOne('A', ['op' => 'mcStats', 'session' => 1, 'percent' => 101])['ok']);
$r = wrOne('B', ['op' => 'mcRelease', 'session' => 1]);
$t->check('mcRelease on a session another node holds is refused', false === $r['ok'] && 1 === (int)$sender(1));
$r = wrOne('B', ['op' => 'mcCancel', 'session' => 1]);
$t->check('mcCancel on a session another node holds is refused', false === $r['ok']);
$r = wrOne('B', ['op' => 'mcComplete', 'session' => 1, 'await' => false]);
$t->check('mcComplete on a session another node holds is refused', false === $r['ok']);
$r = wrOne('A', ['op' => 'mcRelease', 'session' => 1]);
$t->check('mcRelease on its own session works', true === $r['ok'] && null === $sender(1) && 0 === (int)wrVal($pdo, 'SELECT `msSenderPID` FROM `multicastSessions` WHERE `msID` = 1'));

// A session pinned to node 2 is not the key A's, and is key B's.
$pdo->exec('UPDATE `multicastSessions` SET `msNodeID` = 2 WHERE `msID` = 2');
$r = wrOne('A', ['op' => 'mcClaim', 'session' => 2, 'node' => 1]);
$t->check('mcClaim of a session pinned to another node does not take it', true === $r['ok'] && false === $r['changed'] && null === $sender(2));
$t->check('mcState on a session pinned to another node is refused', false === wrOne('A', ['op' => 'mcState', 'session' => 2, 'fields' => ['senderpid' => 5]])['ok']);
$t->check('mcState on a session pinned to the own node works', true === wrOne('B', ['op' => 'mcState', 'session' => 2, 'fields' => ['senderpid' => 5]])['ok']);

// cancel and complete run MulticastSession::cancel() and complete().
$r = wrOne('A', ['op' => 'mcClaim', 'session' => 3, 'node' => 1]);
$r = wrOne('A', ['op' => 'mcCancel', 'session' => 3]);
$t->check('mcCancel on its own session works', true === $r['ok']
    && (int)\FOG\Base\FOGBase::getCancelledState() === (int)wrVal($pdo, 'SELECT `msState` FROM `multicastSessions` WHERE `msID` = 3'));
$r = wrOne('A', ['op' => 'mcComplete', 'session' => 3, 'await' => 'yes']);
$t->check('mcComplete with a bad flag is refused', false === $r['ok']);

// A session with no sender and no pin is nobody's: only mcClaim takes it, so
// no key can cancel, complete or change the main server's own sessions.
$pdo->exec('INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`) VALUES (4, \'four\', 1)');
foreach (['A', 'B'] as $who) {
    $t->check("mcState on a free session is refused for key $who", false === wrOne($who, ['op' => 'mcState', 'session' => 4, 'fields' => ['senderpid' => 7]])['ok']);
    $t->check("mcState that sets a sender on a free session is refused for key $who", false === wrOne($who, ['op' => 'mcState', 'session' => 4, 'fields' => ['sendernode' => 'A' === $who ? 1 : 2]])['ok']);
    $t->check("mcStats on a free session is refused for key $who", false === wrOne($who, ['op' => 'mcStats', 'session' => 4, 'percent' => 9])['ok']);
    $t->check("mcRelease on a free session is refused for key $who", false === wrOne($who, ['op' => 'mcRelease', 'session' => 4])['ok']);
    $t->check("mcCancel on a free session is refused for key $who", false === wrOne($who, ['op' => 'mcCancel', 'session' => 4])['ok']);
    $t->check("mcComplete on a free session is refused for key $who", false === wrOne($who, ['op' => 'mcComplete', 'session' => 4, 'await' => false])['ok']);
}
$t->check(
    'and the free session is unchanged',
    null === $sender(4) && 0 === (int)wrVal($pdo, 'SELECT `msSenderPID` FROM `multicastSessions` WHERE `msID` = 4')
    && 0 === (int)wrVal($pdo, 'SELECT `msPercent` FROM `multicastSessions` WHERE `msID` = 4')
);
$r = wrOne('B', ['op' => 'mcClaim', 'session' => 4, 'node' => 2]);
$t->check('mcClaim takes the free session', true === $r['ok'] && true === $r['changed'] && 2 === (int)$sender(4));
$t->check('and then its holder may write it', true === wrOne('B', ['op' => 'mcStats', 'session' => 4, 'percent' => 9])['ok']);

// A write that fails answers not ok (the endpoint contract), and never ok.
$pdo->exec(
    "CREATE TRIGGER `nodereport_refuse` BEFORE UPDATE ON `multicastSessions` FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'"
);
$r = wrOne('B', ['op' => 'mcStats', 'session' => 4, 'percent' => 10]);
$t->check('mcStats whose write fails answers not ok', false === $r['ok'] && false === $r['changed']);
$r = wrOne('B', ['op' => 'mcState', 'session' => 4, 'fields' => ['senderpid' => 11]]);
$t->check('mcState whose write fails answers not ok', false === $r['ok']);
$r = wrOne('B', ['op' => 'mcRelease', 'session' => 4]);
$t->check('mcRelease whose write fails answers not ok', false === $r['ok']);
$pdo->exec('DROP TRIGGER `nodereport_refuse`');
// The first clear sets the flag to 0, so the second one changes no row.
$clear = ['op' => 'verify', 'kind' => 'clearRequested', 'image' => 10, 'node' => 1, 'passStart' => '2099-01-01 00:00:00'];
wrOne('A', $clear);
$r = wrOne('A', $clear);
$t->check('a write that changes no row answers ok, unchanged', true === $r['ok'] && false === $r['changed']);

// ---- snapinStart, taskBind, bootArm, hostBoot (the web paths of a node) -----
// Host 100 has image 10 (group 1). Task 200 is queued, task 201 is complete.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostArchID`) VALUES (100, 'host100', 10, 0), (101, 'host101', 11, 0)");
$pdo->exec(
    'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskImageID`, `taskNFSGroupID`, `taskNFSMemberID`, `taskBootIP`)'
    . " VALUES (200, 100, 1, 10, 0, 0, ''), (201, 100, 4, 10, 0, 0, ''), (202, 101, 1, 11, 0, 0, '')"
);
$bound = static function (int $task) use ($pdo) {
    return wrVal($pdo, "SELECT CONCAT(`taskNFSMemberID`, '/', `taskNFSGroupID`) FROM `tasks` WHERE `taskID` = $task");
};
$r = wrOne('A', ['op' => 'taskBind', 'task' => 200, 'node' => 1]);
$t->check('taskBind of an active task to the own node works', true === $r['ok'] && '1/1' === $bound(200));
$r = wrOne('A', ['op' => 'taskBind', 'task' => 200, 'node' => 3]);
$t->check('taskBind to a node the key is not bound to is refused', false === $r['ok'] && '1/1' === $bound(200));
$r = wrOne('B', ['op' => 'taskBind', 'task' => 200, 'node' => 2]);
$t->check('taskBind to a node of a group that holds neither the image nor the task is refused', false === $r['ok'] && '1/1' === $bound(200));
$r = wrOne('A', ['op' => 'taskBind', 'task' => 201, 'node' => 1]);
$t->check('taskBind of a task that is not active is refused', false === $r['ok'] && '0/0' === $bound(201));
$r = wrOne('A', ['op' => 'taskBind', 'task' => 202, 'node' => 1]);
$t->check('taskBind of a task of an image of another group is refused', false === $r['ok'] && '0/0' === $bound(202));
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = 0 WHERE `ngmID` = 1');
$t->check('taskBind to a disabled node is refused', false === wrOne('A', ['op' => 'taskBind', 'task' => 200, 'node' => 1])['ok']);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 1");
$t->check('taskBind with an unknown field is refused', false === wrOne('A', ['op' => 'taskBind', 'task' => 200, 'node' => 1, 'group' => 2])['ok']);

$ip = static function (int $task) use ($pdo) {
    return wrVal($pdo, "SELECT `taskBootIP` FROM `tasks` WHERE `taskID` = $task");
};
$arm = ['op' => 'bootArm', 'task' => 200, 'ip' => '10.1.1.1', 'newBoot' => true, 'who' => 'host100'];
$r = wrOne('B', $arm);
$t->check('bootArm of a task that names a node of another key is refused', false === $r['ok'] && '' === $ip(200));
$r = wrOne('A', $arm);
$t->check('bootArm of a task bound to the own node arms it, and answers the result word', true === $r['ok'] && 'owned' === ($r['arm'] ?? null) && '10.1.1.1' === $ip(200));
$r = wrOne('A', ['ip' => '10.9.9.9'] + $arm);
$t->check('a second address is refused by the arm rules, and the owner stays', true === $r['ok'] && 'refused' === ($r['arm'] ?? null) && '10.1.1.1' === $ip(200));
$t->check('bootArm of a task that is not active is refused', false === wrOne('A', ['task' => 201] + $arm)['ok']);
$t->check('bootArm with an address that is no IP is refused', false === wrOne('A', ['ip' => 'x; DROP'] + $arm)['ok']);
$t->check('bootArm with a new boot flag that is no bool is refused', false === wrOne('A', ['newBoot' => 'yes'] + $arm)['ok']);
$t->check('bootArm with an unknown field is refused', false === wrOne('A', $arm + ['secret' => 'x'])['ok']);
$r = wrOne('A', ['task' => 202] + $arm);
$t->check('bootArm of a task of an unbound image group is refused', false === $r['ok'] && '' === $ip(202));

$arch = static function (int $host) use ($pdo) {
    return (int)wrVal($pdo, "SELECT `hostArchID` FROM `hosts` WHERE `hostID` = $host");
};
$sb = static function (int $host) use ($pdo) {
    return wrVal($pdo, "SELECT `hostSbState` FROM `hosts` WHERE `hostID` = $host");
};
$r = wrOne('A', ['op' => 'hostBoot', 'host' => 100, 'arch' => 'x86_64']);
$t->check('hostBoot writes the architecture', true === $r['ok'] && 1 === $arch(100));
$t->check('hostBoot with an architecture outside the enum is refused', false === wrOne('A', ['op' => 'hostBoot', 'host' => 100, 'arch' => 'sparc'])['ok']);
$r = wrOne('A', ['op' => 'hostBoot', 'host' => 100, 'sbstate' => 'enforcing']);
$t->check('hostBoot writes the Secure Boot state, and the time comes from the main server', true === $r['ok'] && 'enforcing' === $sb(100)
    && null !== wrVal($pdo, 'SELECT `hostSbStateTime` FROM `hosts` WHERE `hostID` = 100'));
$t->check('hostBoot with a state outside the enum is refused', false === wrOne('A', ['op' => 'hostBoot', 'host' => 100, 'sbstate' => 'bogus'])['ok']);
$t->check('hostBoot of "unknown" writes nothing and is refused', false === wrOne('A', ['op' => 'hostBoot', 'host' => 100, 'sbstate' => 'unknown'])['ok']);
$t->check('hostBoot of a host that does not exist is refused', false === wrOne('A', ['op' => 'hostBoot', 'host' => 999, 'sbstate' => 'enforcing'])['ok']);
$t->check('hostBoot with a time from the node is refused', false === wrOne('A', ['op' => 'hostBoot', 'host' => 100, 'sbstate' => 'setup', 'sbstatetime' => '2020-01-01 00:00:00'])['ok']);
$t->check('hostBoot with nothing to write is refused', false === wrOne('A', ['op' => 'hostBoot', 'host' => 100])['ok']);

$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (300, 'snap', 'snap.zip')");
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`) VALUES (300, 1)');
$pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (400, 100, 1), (401, 101, 1)');
$pdo->exec('INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (500, 400, 1, 300), (501, 401, 4, 300)');
$stState = static function (int $id) use ($pdo) {
    return (int)wrVal($pdo, "SELECT `stState` FROM `snapinTasks` WHERE `stID` = $id");
};
$r = wrOne('B', ['op' => 'snapinStart', 'task' => 500]);
$t->check('snapinStart of a snapin no node of the key holds is refused', false === $r['ok'] && 1 === $stState(500));
$r = wrOne('A', ['op' => 'snapinStart', 'task' => 501]);
$t->check('snapinStart of a snapin task that is complete is refused', false === $r['ok'] && 4 === $stState(501));
$r = wrOne('A', ['op' => 'snapinStart', 'task' => 500]);
$t->check('snapinStart of a queued snapin task a node of the key holds works', true === $r['ok'] && 3 === $stState(500));
$t->check('snapinStart with an unknown field is refused', false === wrOne('A', ['op' => 'snapinStart', 'task' => 500, 'state' => 4])['ok']);

// ---- unknown operation -----------------------------------------------------
$t->check('an operation that does not exist is refused', false === wrOne('A', ['op' => 'dropEverything'])['ok']);

NodeWrites::useForTest();
$t->finish();
