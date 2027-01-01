<?php
/**
 * What a signed node report may write to the database (#2988, ADR 0062).
 *
 * Runs the real FOG\Net\NodeReportEndpoint::handle() and NodeReportOps against
 * a scratch database, with three keys. Key A is bound to node 1, the master of
 * group 1 (node 3 is a plain member of group 1). Key B is bound to node 2, the
 * master of group 2 (node 4 is a member). Key C is bound to node 3. Image 10
 * and sync path 5 belong to group 1; image 11 and sync path 6 belong to group
 * 2; image 12, sync path 7 and snapin 8 belong to both. For each operation it
 * checks:
 *  - a row of the key's own node is written;
 *  - a row of a node in a group the key's node masters is written (the target
 *    rule), and a row of the master of a group the item belongs to is written
 *    when the key's node is the enabled master of another group of the item;
 *  - a result a node reads from its own files is written for the own node only;
 *  - each caller that reports for a node it does not own is accepted;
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

use FOG\Items\Image;
use FOG\Managers\ImageVerificationManager;
use FOG\Managers\SyncStateManager;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\FOGService;
use FOG\Service\ImagePull;
use FOG\Service\NodeReportClient;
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
list($fileC, $pemC, $fpC) = nodeReportRigKey($dir, 'c.key');
NodeIdentity::enroll([1], $pemA);
NodeIdentity::enroll([2], $pemB);
NodeIdentity::enroll([3], $pemC);

/**
 * Sends one operation as a node; returns its result.
 */
function wrOne(string $who, array $op): array
{
    $now = ++$GLOBALS['clock'];
    list($h, $b) = nodeReportRigRequest(
        $GLOBALS['file' . $who],
        $GLOBALS['fp' . $who],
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
// Image 12, sync path 7 and snapin 8 belong to both groups.
nodeReportRigImage($pdo, 12, 1, 1);
$pdo->exec(
    'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`)'
    . ' VALUES (10, 1, 1), (11, 2, 1), (12, 1, 1), (12, 2, 0)'
);
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (8, 1, 1), (8, 2, 0)');
$pdo->exec(
    "INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`) VALUES (5, 'five', '/five'), (6, 'six', '/six'), (7, 'seven', '/seven')"
);
$pdo->exec(
    'INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`, `spgaPrimary`)'
    . ' VALUES (5, 1, 1), (6, 2, 1), (7, 1, 1), (7, 2, 0)'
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
// A result is what the node read from its own files.
foreach ([[10, 3], [10, 2], [10, 4], [11, 2], [11, 4], [12, 2], [12, 3]] as list($image, $node)) {
    $r = wrOne('A', $rec($image, $node));
    $t->check("verify record of image $image on node $node, another node, is refused", false === $r['ok'] && 0 === $iv($image, $node));
}
$t->check('verify record of a member by its own key works', true === wrOne('C', $rec(10, 3))['ok'] && 1 === $iv(10, 3));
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
foreach (['demote' => [], 'clearRequested' => ['passStart' => '2099-01-01 00:00:00']] as $kind => $more) {
    $r = wrOne('A', ['op' => 'verify', 'kind' => $kind, 'image' => 10, 'node' => 3] + $more);
    $t->check("verify $kind of a member of the mastered group is refused", false === $r['ok'] && 3 === $req3());
}
// The marks of the replicator, for a copy it changes or may not change: a
// member of the mastered group, or the master of another group of the image.
$refusedOp = ['reason' => 'deleted'];
foreach (['due' => [], 'repairing' => ['generation' => 1], 'refused' => $refusedOp] as $kind => $more) {
    $mark = static function (string $who, int $image, int $node) use ($kind, $more) {
        return wrOne($who, ['op' => 'verify', 'kind' => $kind, 'image' => $image, 'node' => $node] + $more)['ok'];
    };
    $pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` IN (11, 12)');
    $t->check("verify $kind of a member of the mastered group works", true === $mark('A', 12, 3) && 1 === $iv(12, 3));
    $t->check("verify $kind of the master of another group of the image works", true === $mark('A', 12, 2) && 1 === $iv(12, 2));
    $t->check("verify $kind of a plain member of that group is refused", false === $mark('A', 12, 4) && 0 === $iv(12, 4));
    $t->check("verify $kind is refused when no group of the key holds the image", false === $mark('A', 11, 2) && 0 === $iv(11, 2));
    $pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 12');
    $t->check("verify $kind is refused when the key's node is no master", false === $mark('C', 12, 2) && 0 === $iv(12, 2));
    foreach ([1 => "the key's master", 2 => 'the target'] as $off => $name) {
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = $off");
        $t->check("verify $kind is refused when $name is disabled", false === $mark('A', 12, 2) && 0 === $iv(12, 2));
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = $off");
    }
}
// A copy that a node does not get, and that nothing stops any more (#3834).
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` IN (11, 12)');
$state = static function (int $image, int $node) use ($pdo) {
    return $pdo->query(
        'SELECT CONCAT_WS("|", `ivState`, `ivMessage`, `ivGeneration`, IFNULL(`ivFailures`, "none")) FROM `imageVerifications`'
        . " WHERE `ivImageID` = $image AND `ivNodeID` = $node"
    )->fetchColumn();
};
$mark = static function (string $who, string $kind, int $node, array $more = []) {
    return wrOne($who, ['op' => 'verify', 'kind' => $kind, 'image' => 12, 'node' => $node] + $more)['ok'];
};
// The text is of the main server: it names the path of the image itself.
$why = static function (string $code) use ($pdo): string {
    return 'failed|' . \FOG\Items\Image::refusalText($code, (string)wrVal($pdo, 'SELECT `imagePath` FROM `images` WHERE `imageID` = 12')) . '|1|[]';
};
$pdo->exec('UPDATE `images` SET `imageGeneration` = 1 WHERE `imageID` = 12');
$mark('A', 'refused', 3, $refusedOp);
$t->check(
    'verify refused stores Failed, the reason and an empty list of problems (' . $state(12, 3) . ')',
    $why('deleted') === $state(12, 3) && false !== strpos($why('deleted'), 'An image in Recently Deleted still has its files in the folder ')
);
foreach ([
    'no reason' => [],
    'an unknown reason' => ['reason' => 'why'],
    'a reason that is no text' => ['reason' => ['deleted']],
    'a text' => ['reason' => 'deleted', 'message' => 'why'],
    'a generation' => ['reason' => 'deleted', 'generation' => 1],
    'the fields of an older node' => ['generation' => 1, 'message' => 'why'],
    'an unknown field' => $refusedOp + ['state' => 'verified'],
] as $what => $more) {
    $t->check("verify refused with $what is refused", false === $mark('A', 'refused', 3, $more) && $why('deleted') === $state(12, 3));
}
// The main server decides: the word of a node does not make a copy that is
// right Failed, which can stop the deploys from it.
$pdo->exec("UPDATE `imageVerifications` SET `ivLastAttempt` = '2000-01-01 00:00:00' WHERE `ivImageID` = 12");
$tried = static function () use ($pdo) {
    return wrVal($pdo, 'SELECT `ivLastAttempt` FROM `imageVerifications` WHERE `ivImageID` = 12 AND `ivNodeID` = 3');
};
$t->check('the same refusal again writes nothing', true === $mark('A', 'refused', 3, $refusedOp) && '2000-01-01 00:00:00' === $tried());
$mark('A', 'refused', 3, ['reason' => 'live']);
$t->check('another reason is written', $why('live') === $state(12, 3) && '2000-01-01 00:00:00' !== $tried());
foreach ([
    'Verified' => ["`ivState` = 'verified', `ivGeneration` = 1", false],
    'Pending on request, and Verified before' => ["`ivState` = 'pending', `ivGeneration` = 1, `ivRequested` = 1, `ivLastSuccessGeneration` = 1", false],
    'Verified at an older generation' => ["`ivState` = 'verified', `ivGeneration` = 0", true],
    'Verified, but due' => ["`ivState` = 'verified', `ivGeneration` = 1, `ivRequested` = 2", true],
    'Failed in a check' => ["`ivState` = 'failed', `ivGeneration` = 1, `ivFailures` = '{\"count\":1,\"items\":[]}'", false],
    'Failed in a check at an older generation' => ["`ivState` = 'failed', `ivGeneration` = 0, `ivFailures` = '{\"count\":1,\"items\":[]}'", true],
] as $what => list($set, $writes)) {
    $pdo->exec("UPDATE `imageVerifications` SET `ivMessage` = '', `ivFailures` = NULL, `ivRequested` = 0, $set WHERE `ivImageID` = 12 AND `ivNodeID` = 3");
    $before = $state(12, 3);
    $mark('A', 'refused', 3, $refusedOp);
    $t->check(
        "verify refused of a copy that is $what: " . ($writes ? 'written' : 'the row stays') . ' (' . $state(12, 3) . ')',
        ($writes ? $why('deleted') : $before) === $state(12, 3)
    );
}
$pdo->exec("UPDATE `imageVerifications` SET `ivRequested` = 0 WHERE `ivImageID` = 12");
$t->check('verify unrefused for a node of another key is refused', false === $mark('B', 'unrefused', 3) && $why('deleted') === $state(12, 3));
$t->check('verify unrefused with an unknown field is refused', false === $mark('A', 'unrefused', 3, ['message' => 'x']) && $why('deleted') === $state(12, 3));
$t->check('verify unrefused makes it Not Verified, without the reason', true === $mark('A', 'unrefused', 3) && 'notverified||1|none' === $state(12, 3));
$t->check(
    'and a check is due',
    \FOG\Util\ImageIntegrity::DUE === (int)wrVal($pdo, 'SELECT `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = 12 AND `ivNodeID` = 3')
);
// A refusal that stopped a repair gives its attempt back (#4446).
$repair = static function () use ($pdo): void {
    $pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'pending', `ivRequested` = 2, `ivRepairAt` = NOW(), `ivRepairAttempts` = 3 WHERE `ivImageID` = 12 AND `ivNodeID` = 3");
};
$count = static function () use ($pdo) {
    return wrVal($pdo, 'SELECT CONCAT(`ivRepairAttempts`, IF(`ivRepairAt` IS NULL, "", "+")) FROM `imageVerifications` WHERE `ivImageID` = 12 AND `ivNodeID` = 3');
};
$repair();
$t->check('verify refused with no ended keeps the count', true === $mark('A', 'refused', 3, $refusedOp) && '3+' === $count());
$repair();
$t->check('verify refused with ended true keeps the count', true === $mark('A', 'refused', 3, $refusedOp + ['ended' => true]) && '3+' === $count());
$repair();
$t->check('verify refused with an ended that is no boolean is refused', false === $mark('A', 'refused', 3, $refusedOp + ['ended' => 0]) && '3+' === $count());
$t->check('verify refused with ended false for a node of another key is refused', false === $mark('B', 'refused', 3, $refusedOp + ['ended' => false]) && '3+' === $count());
$t->check('verify refused with ended false gives the attempt back', true === $mark('A', 'refused', 3, $refusedOp + ['ended' => false]) && '2+' === $count());
$t->check('and only once', true === $mark('A', 'refused', 3, $refusedOp + ['ended' => false]) && '2+' === $count());
foreach (['a check' => "'[{}]'", 'a pull that stopped' => 'NULL'] as $what => $failures) {
    $pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'failed', `ivMessage` = 'x', `ivFailures` = $failures WHERE `ivImageID` = 12 AND `ivNodeID` = 3");
    $mark('A', 'unrefused', 3);
    $t->check("verify unrefused leaves the result of $what", 0 === strpos((string)$state(12, 3), 'failed|x|1|'));
}
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 12');
// The newest copy of an image waits for a node, and does not any more (#4190).
$waits = static function (int $image = 12) use ($pdo): array {
    return $pdo->query(
        "SELECT `icwNodeID`, `icwReason` FROM `imageCopyWaits` WHERE `icwImageID` = $image ORDER BY `icwNodeID`"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$reading = ['reason' => 'reading'];
$t->check('verify waiting of a member of the mastered group works', true === $mark('A', 'waiting', 3, $reading) && [3 => 'reading'] === $waits());
$t->check('verify waiting of the master of another group of the image works', true === $mark('A', 'waiting', 2, $reading) && [2 => 'reading', 3 => 'reading'] === $waits());
$t->check('verify waiting of a plain member of that group is refused', false === $mark('A', 'waiting', 4, $reading) && !isset($waits()[4]));
$t->check('verify unwaiting for a node of another key is refused', false === $mark('B', 'unwaiting', 3) && isset($waits()[3]));
$t->check('verify unwaiting with an unknown field is refused', false === $mark('A', 'unwaiting', 3, $reading) && isset($waits()[3]));
$t->check('verify unwaiting removes the row of that node only', true === $mark('A', 'unwaiting', 3) && [2 => 'reading'] === $waits());
$t->check('verify waiting for a node of another key is refused', false === $mark('B', 'waiting', 3, $reading) && !isset($waits()[3]));
$t->check(
    'verify waiting is refused when no group of the key holds the image',
    false === wrOne('A', ['op' => 'verify', 'kind' => 'waiting', 'image' => 11, 'node' => 2] + $reading)['ok'] && [] === $waits(11)
);
foreach ([
    'no reason' => [],
    'an unknown reason' => ['reason' => 'why'],
    'the text of a reason' => ['reason' => 'the target is still reading its files'],
    'a reason that is no text' => ['reason' => ['reading']],
    'a time' => $reading + ['since' => '2000-01-01 00:00:00'],
] as $what => $more) {
    $t->check("verify waiting with $what is refused", false === $mark('A', 'waiting', 3, $more) && !isset($waits()[3]));
}
$pdo->exec('DELETE FROM `imageCopyWaits`');
// The refusal of a copy with the problems of a check (#4338): the same
// operations, and the main server puts the reason in the row of a wait.
$pdo->exec(
    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivMessage`, `ivGeneration`, `ivFailures`)'
    . " SELECT 12, 3, 'failed', 'x', `imageGeneration`, '{\"count\":1,\"items\":[]}' FROM `images` WHERE `imageID` = 12"
);
$before = $state(12, 3);
$t->check('verify refused of a copy with problems stores the reason beside them', true === $mark('A', 'refused', 3, $refusedOp) && [3 => 'deleted'] === $waits() && $before === $state(12, 3));
$t->check('verify waiting takes no code of a refusal', false === $mark('A', 'waiting', 3, $refusedOp) && [3 => 'deleted'] === $waits());
$t->check('verify unrefused of it for a node of another key is refused', false === $mark('B', 'unrefused', 3) && [3 => 'deleted'] === $waits());
$t->check('verify unrefused removes it, and the problems stay', true === $mark('A', 'unrefused', 3) && [] === $waits() && $before === $state(12, 3));
$mark('A', 'waiting', 3, $reading);
$mark('A', 'unrefused', 3);
$t->check('verify unrefused leaves a wait', [3 => 'reading'] === $waits());
$pdo->exec('DELETE FROM `imageCopyWaits`');
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 12');
$r = wrOne('A', ['op' => 'verify', 'kind' => 'scheduled', 'nodeIDs' => [1, 3]]);
$t->check('verify scheduled names own nodes only', false === $r['ok']);
$r = wrOne('A', ['op' => 'verify', 'kind' => 'scheduled', 'nodeIDs' => [1]]);
$t->check('verify scheduled of the own node works', true === $r['ok']);
$r = wrOne('A', ['op' => 'verify', 'kind' => 'nonsense', 'image' => 10, 'node' => 1]);
$t->check('verify with an unknown kind is refused', false === $r['ok']);

// ---- the audit rows of verify (#3443) --------------------------------------
// The node cannot write auditLog, so the main server writes the row when it
// applies the operation, by the rules of ImageVerify::serveImage().
$pdo->exec('DELETE FROM `auditLog`');
$pdo->exec('DELETE FROM `imageVerifications`');
$audits = static function () use ($pdo) {
    $rows = $pdo->query('SELECT `alType`, `alSubjectID`, `alSubjectLabel`, `alCreatedBy`, `alAuthSource`, `alOutcome`, `alText` FROM `auditLog` ORDER BY `alID`')->fetchAll(\PDO::FETCH_NUM);
    $pdo->exec('DELETE FROM `auditLog`');
    return array_map(
        static function ($row) {
            return implode('|', $row);
        },
        $rows
    );
};
$failedAt = static function (int $generation, array $failures) {
    return [
        'state' => 'failed', 'generation' => $generation,
        'failures' => \FOG\Util\ImageIntegrity::encodeFailures($failures),
    ];
};
$two = [['path' => 'd1.img', 'problem' => 'checksum'], ['path' => 'd2.img', 'problem' => 'missing']];
$oneFailed = ['image.verify.failed|10|image10|(system)|image-verify|failed|Verification failed on node node1: 2 problem(s), first: checksum d1.img'];
$t->check('a verify record that is Verified and ends no repair writes no audit row', true === wrOne('A', $rec(10, 1))['ok'] && [] === $audits());
$t->check('a verify record that changes to Failed writes one row with the first problem', true === wrOne('A', $rec(10, 1, $failedAt(1, $two)))['ok'] && $oneFailed === $audits());
$t->check('a repeated Failed at the generation writes none', true === wrOne('A', $rec(10, 1, $failedAt(1, $two)))['ok'] && [] === $audits());
$t->check('a Failed at a new generation writes one', true === wrOne('A', $rec(10, 1, $failedAt(2, $two)))['ok'] && $oneFailed === $audits());
$t->check('a refused verify record writes none', false === wrOne('B', $rec(10, 1, $failedAt(3, $two)))['ok'] && [] === $audits());
// A pull that stops records Failed with no problem: it checked nothing.
$t->check('a Failed of a pull, with no problem, writes none', true === wrOne('A', $rec(10, 1, $failedAt(3, [])))['ok'] && [] === $audits());
$repairOp = ['op' => 'verify', 'kind' => 'repairing', 'image' => 10, 'node' => 3, 'generation' => 1];
$t->check('verify repairing for a new capture writes no audit row', false === wrOne('A', $repairOp)['repair'] && [] === $audits());
wrOne('C', $rec(10, 3, ['state' => 'verified', 'generation' => 1, 'lastSuccess' => '2026-01-01 00:00:00', 'lastSuccessGeneration' => 1, 'repairAt' => null]));
$audits();
$t->check(
    'verify repairing that is a repair writes one row, naming the target',
    true === wrOne('A', $repairOp)['repair'] && ['image.repair.started|10|image10|(system)|replicator|allowed|Repair started on node node3'] === $audits()
);
$done = $rec(10, 3, ['state' => 'verified', 'generation' => 1, 'repairAt' => null, 'repairAttempts' => 0]);
$t->check('a Verified record that the repair mark withholds writes none', true === wrOne('C', ['unless' => '2020-01-01 00:00:00'] + $done)['ok'] && [] === $audits());
$t->check(
    'a Verified record that ends a repair writes one row',
    true === wrOne('C', $done)['ok'] && ['image.repair.succeeded|10|image10|(system)|image-verify|allowed|Repair verified on node node3'] === $audits()
);
$t->check('and the next Verified record writes none', true === wrOne('C', $done)['ok'] && [] === $audits());
// count (#4321): the mark of a replicator with IMAGEVERIFYREPAIR off. The copy
// verified at generation 1, so a counted mark is a repair.
$marked = static function () use ($pdo) {
    return implode('|', $pdo->query('SELECT `ivState`, `ivRepairAttempts` FROM `imageVerifications` WHERE `ivImageID` = 10 AND `ivNodeID` = 3')->fetch(\PDO::FETCH_NUM));
};
foreach ([0, 1, 'false', null, []] as $bad) {
    $r = wrOne('A', $repairOp + ['count' => $bad]);
    $t->check('verify repairing with a count that is no boolean is refused: ' . json_encode($bad), false === $r['ok'] && 'verified|0' === $marked());
}
$r = wrOne('A', $repairOp + ['count' => false]);
$t->check('verify repairing with count false: Pending, no attempt, no repair, no audit row', true === $r['ok'] && false === $r['repair'] && 'pending|0' === $marked() && [] === $audits());
$t->check('and the Verified record after it writes no audit row', true === wrOne('C', $done)['ok'] && 'verified|0' === $marked() && [] === $audits());
$r = wrOne('A', $repairOp + ['count' => true]);
$t->check('verify repairing with count true counts, as without it', true === $r['repair'] && 'pending|1' === $marked() && 1 === count($audits()));
// ended (#4439): the last copy was interrupted, so the open repair goes on.
foreach ([0, 1, 'false', null, []] as $bad) {
    $r = wrOne('A', $repairOp + ['ended' => $bad]);
    $t->check('verify repairing with an ended that is no boolean is refused: ' . json_encode($bad), false === $r['ok'] && 'pending|1' === $marked());
}
$r = wrOne('A', $repairOp + ['ended' => true, 'done' => true]);
$t->check('verify repairing with an unknown field is refused', false === $r['ok'] && 'pending|1' === $marked());
$r = wrOne('A', $repairOp + ['ended' => false]);
$t->check('verify repairing with ended false inside an open repair: no attempt, no repair, no audit row', true === $r['ok'] && false === $r['repair'] && 'pending|1' === $marked() && [] === $audits());
$r = wrOne('A', $repairOp + ['ended' => true]);
$t->check('verify repairing with ended true counts', true === $r['repair'] && 'pending|2' === $marked() && 1 === count($audits()));
$r = wrOne('A', $repairOp);
$t->check('verify repairing without ended counts, as from an older node', true === $r['repair'] && 'pending|3' === $marked() && 1 === count($audits()));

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
// The master of another group of the item: node 2 for image 12, sync path 7 and
// snapin 8. The stored path must be one of the item (#3443).
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (8, 'eight', 'eight.zip')");
$pathOf = [
    'image' => [12, '/images/' . wrVal($pdo, 'SELECT `imagePath` FROM `images` WHERE `imageID` = 12') . '/d1.img'],
    'syncpath' => [7, '/mnt/store/seven/sub/file'],
    'snapin' => [8, '/opt/fog/snapins/eight.zip'],
];
foreach ($pathOf as $kind => list($item, $path)) {
    $forget = static function (string $who, string $path, array $of = [], int $node = 2) {
        return wrOne($who, ['op' => 'hashForget', 'node' => $node, 'pathHash' => hash('sha256', $path)] + $of)['ok'];
    };
    $of = ['kind' => $kind, 'item' => $item];
    foreach ([$path, '/images/other/d1.img', $path . 'x/y'] as $p) {
        wrOne('B', ['op' => 'hashStore', 'rows' => [$row(2, $p)]]);
    }
    $t->check("hashForget of a $kind with no item is refused", false === $forget('A', $path) && 3 === $fh(2));
    $t->check("hashForget of a file that is not of the $kind is refused", false === $forget('A', '/images/other/d1.img', $of) && 3 === $fh(2));
    $longer = str_replace(['/path12/', '/seven/', '/eight.zip'], ['/xpath12/', '/xseven/', '/xeight.zip'], $path);
    wrOne('B', ['op' => 'hashStore', 'rows' => [$row(2, $longer)]]);
    $t->check("hashForget of a longer name than the $kind is refused", $longer !== $path && false === $forget('A', $longer, $of) && 4 === $fh(2));
    $pdo->exec("DELETE FROM `fileHashes` WHERE `fhPathHash` = '" . hash('sha256', $longer) . "'");
    $t->check("hashForget of a $kind by a key that masters no group is refused", false === $forget('C', $path, $of) && 3 === $fh(2));
    $t->check("hashForget of a $kind on a plain member of the other group is refused", false === $forget('A', $path, $of, 4));
    $t->check("hashForget of a $kind of the other group works", true === $forget('A', $path, $of) && 2 === $fh(2));
    $t->check("and again, with no row, is no refusal", true === $forget('A', $path, $of) && 2 === $fh(2));
    $pdo->exec('DELETE FROM `fileHashes`');
}
// The item path in another place of the stored path is not the item.
$imageFolder = explode('/', $pathOf['image'][1])[2];
foreach (['image' => "/images/other/$imageFolder/d1.img", 'snapin' => '/images/eight.zip/d1.img'] as $kind => $p) {
    wrOne('B', ['op' => 'hashStore', 'rows' => [$row(2, $p)]]);
    $r = wrOne('A', ['op' => 'hashForget', 'node' => 2, 'pathHash' => hash('sha256', $p), 'kind' => $kind, 'item' => $pathOf[$kind][0]]);
    $t->check("hashForget of a path that only holds the $kind name is refused", false === $r['ok'] && 1 === $fh(2));
    $pdo->exec('DELETE FROM `fileHashes`');
}
foreach ([['kind' => ['image'], 'item' => 12], ['kind' => 'nonsense', 'item' => 12], ['kind' => 'image'], ['item' => 12], ['kind' => 'image', 'item' => 'zz']] as $of) {
    $r = wrOne('A', ['op' => 'hashForget', 'node' => 1, 'pathHash' => $h] + $of);
    $t->check('hashForget with bad item fields is refused: ' . json_encode($of), false === $r['ok']);
}
$r = wrOne('A', ['op' => 'hashForget', 'node' => 2, 'pathHash' => $h, 'kind' => 'image', 'item' => 11]);
$t->check('hashForget is refused when no group of the key holds the image', false === $r['ok']);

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
$r = wrOne('A', $st(7, 2));
$t->check('syncState of the master of another group of the item works', true === $r['ok'] && 1 === $ss(7, 2));
$r = wrOne('A', $st(6, 2));
$t->check('syncState is refused when no group of the key holds the item', false === $r['ok'] && 0 === $ss(6, 2));
$r = wrOne('A', $st(6, 4));
$t->check('syncState of a plain member of another group is refused', false === $r['ok'] && 0 === $ss(6, 4));
$t->check('syncState with a bad state is refused', false === wrOne('A', $st(5, 1, 'bogus'))['ok']);

// ---- the callers that report for a node they do not own ---------------------
// The code of a storage node, with its requests answered by the endpoint above.
$asNode = static function (string $who, callable $call) {
    $client = null;
    $sent = [];
    $client = new NodeReportClient(
        [],
        [
            'keyFile' => static function () use ($who) {
                return $GLOBALS['file' . $who];
            },
            'url' => static function () {
                return 'https://10.0.0.9' . PATH;
            },
            'pin' => static function () {
                return str_repeat('a', 64);
            },
            'now' => static function () {
                return ++$GLOBALS['clock'];
            },
            'log' => static function () {
            },
            'post' => static function ($url, $headers, $body) use (&$client, &$sent) {
                $h = [];
                foreach ($headers as $line) {
                    list($name, $value) = explode(':', $line, 2);
                    $h[strtolower($name)] = trim($value);
                }
                NodeWrites::useForTest(null, false);
                list($code, $out) = NodeReportEndpoint::handle($h, 'POST', PATH, $body, $GLOBALS['clock']);
                NodeWrites::useForTest($client, true);
                $sent = array_merge($sent, array_column((array)($out['results'] ?? []), 'ok'));
                return [$code, json_encode($out)];
            },
        ]
    );
    NodeWrites::useForTest($client, true);
    try {
        $call();
    } finally {
        NodeWrites::useForTest(null, false);
    }
    return $sent;
};
$hidden = static function (string $class, string $method) {
    $m = new \ReflectionMethod($class, $method);
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }
    return $m;
};
$shared = new Image(12);
$due = $hidden(FOGService::class, '_markImageDue');
$repair = $hidden(FOGService::class, '_markImageRepairing');
foreach ([2 => 'the group pass, to the master of another group', 3 => 'the node pass, to a member of its group'] as $node => $pass) {
    $pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 12');
    $t->check(
        "replicator, $pass: the recopy mark is accepted",
        [true] === $asNode('A', static function () use ($due, $shared, $node) {
            $due->invoke(null, 'Image', $shared, $node);
        }) && 1 === $iv(12, $node)
    );
    $t->check(
        "replicator, $pass: the repair mark is accepted",
        [true] === $asNode('A', static function () use ($repair, $shared, $node) {
            $marked = false;
            $repair->invokeArgs(null, [$shared, $node, &$marked, 'node']);
        }) && 'pending' === wrVal($pdo, "SELECT `ivState` FROM `imageVerifications` WHERE `ivImageID` = 12 AND `ivNodeID` = $node")
    );
    foreach (['syncpath' => 7, 'snapin' => 8] as $kind => $item) {
        $t->check(
            "replicator, $pass: the state of a $kind is accepted",
            [true] === $asNode('A', static function () use ($kind, $item, $node) {
                (new SyncStateManager())->record($kind, $item, $node, 'copying');
            }) && 1 === $ss($item, $node)
        );
    }
}
$t->check(
    'replicator, the node pass of a sync path its group is not in: the state is accepted',
    [true] === $asNode('A', static function () {
        (new SyncStateManager())->record('syncpath', 6, 3, 'insync');
    }) && 1 === $ss(6, 3)
);
$t->check(
    'the pull of a member records its own verified copy',
    [true] === $asNode('C', static function () {
        (new ImageVerificationManager())->record(12, 3, ImagePull::verifiedValues(1, 1, 2, null));
    }) && 'verified' === wrVal($pdo, 'SELECT `ivState` FROM `imageVerifications` WHERE `ivImageID` = 12 AND `ivNodeID` = 3')
);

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
$r = wrOne('A', ['op' => 'mcRelease', 'session' => 3]);
$t->check('mcRelease after mcCancel works, so a node can end first and release last (#3462)', true === $r['ok'] && null === $sender(3));
$pdo->exec('UPDATE `multicastSessions` SET `msSenderNode` = 1 WHERE `msID` = 3');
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

$pdo->exec('UPDATE `multicastSessions` SET `msSenderNode` = NULL WHERE `msID` = 4');
// An empty session with no sender: claim, cancel and release in one request.
$pdo->exec('DELETE FROM `multicastSessionsAssoc` WHERE `msID` = 4');
$canceled = (int)\FOG\Base\FOGBase::getCancelledState();
foreach ([['op' => 'mcClaim', 'session' => 4, 'node' => 2],
    ['op' => 'mcState', 'session' => 4, 'fields' => ['stateID' => $canceled, 'name' => '']],
    ['op' => 'mcRelease', 'session' => 4]] as $op) {
    $t->check("an empty session is canceled by a node that claims it first: {$op['op']} (#3462)", true === wrOne('B', $op)['ok']);
}
$t->check('and it ends canceled and free', $canceled === (int)wrVal($pdo, 'SELECT `msState` FROM `multicastSessions` WHERE `msID` = 4') && null === $sender(4));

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
$pdo->exec(
    "UPDATE `hosts` SET `hostSbEnrolled` = '2026-01-01 02:03:04', "
    . "`hostSbEnrollCert` = 'AA:BB', `hostSbEnrollVia` = 'db' WHERE `hostID` = 100"
);
$host = static function () use ($pdo): array {
    return $pdo->query('SELECT * FROM `hosts` WHERE `hostID` = 100')->fetch(\PDO::FETCH_ASSOC);
};
$before = $host();
$r = wrOne('A', ['op' => 'hostBoot', 'host' => 100, 'sbstate' => 'enforcing']);
$t->check('hostBoot writes the Secure Boot state, and the time comes from the main server', true === $r['ok'] && 'enforcing' === $sb(100)
    && null !== wrVal($pdo, 'SELECT `hostSbStateTime` FROM `hosts` WHERE `hostID` = 100'));
$after = $host();
unset($before['hostSbState'], $before['hostSbStateTime'], $after['hostSbState'], $after['hostSbStateTime']);
$t->check('hostBoot leaves the rest of the host row intact, including enrollment', $before === $after);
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
// The node sends no file for an ended run, so the refusal names it (#3447).
$t->check('and the refusal says that the run has ended', true === ($r['ended'] ?? null));
$t->check('but not to a key that holds no copy', !isset(wrOne('B', ['op' => 'snapinStart', 'task' => 501])['ended']));
$t->check('nor for a task that does not exist', !isset(wrOne('A', ['op' => 'snapinStart', 'task' => 999])['ended']));
$pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (403, 101, 5)');
$pdo->exec('INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (503, 403, 1, 300)');
$r = wrOne('A', ['op' => 'snapinStart', 'task' => 503]);
$t->check('a run whose job has ended says so too', false === $r['ok'] && true === ($r['ended'] ?? null) && 1 === $stState(503));
$r = wrOne('A', ['op' => 'snapinStart', 'task' => 500]);
$t->check('snapinStart of a queued snapin task a node of the key holds works', true === $r['ok'] && 3 === $stState(500));
$t->check('snapinStart with an unknown field is refused', false === wrOne('A', ['op' => 'snapinStart', 'task' => 500, 'state' => 4])['ok']);
// A save that fails answers not-ok, not ok (the marks are the node's only way
// to know the main server moved the task).
$pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (402, 100, 1)');
$pdo->exec('INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (502, 402, 1, 300)');
$pdo->exec(
    "CREATE TRIGGER `snapinStartFails` BEFORE UPDATE ON `snapinTasks` FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
);
$r = wrOne('A', ['op' => 'snapinStart', 'task' => 502]);
$t->check('snapinStart whose save fails answers not-ok', false === $r['ok'] && 1 === $stState(502));
$t->check('and does not call the run ended', !isset($r['ended']));
$pdo->exec('DROP TRIGGER `snapinStartFails`');

// ---- ipxeLog, hostMok, hostIdentity, bootToken (the boot menu of a node) -----
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (100, 'aa:bb:cc:dd:ee:01', 1)");
$ipxe = static function () use ($pdo) {
    return $pdo->query('SELECT `ipxeProduct`, `ipxeMAC`, `ipxeVersion` FROM `ipxeTable` ORDER BY `ipxeID`')->fetchAll(\PDO::FETCH_NUM);
};
$log = ['op' => 'ipxeLog', 'host' => 100, 'product' => 'p1', 'manufacturer' => 'm1', 'file' => 'snp.efi', 'version' => '1.0'];
$r = wrOne('A', $log);
$t->check('ipxeLog records the product, and the MAC comes from the host', true === $r['ok'] && [['p1', 'aa:bb:cc:dd:ee:01', '1.0']] === $ipxe());
$r = wrOne('A', ['version' => '2.0'] + $log);
$t->check('ipxeLog of the same boot updates its row', true === $r['ok'] && [['p1', 'aa:bb:cc:dd:ee:01', '2.0']] === $ipxe());
$t->check('ipxeLog of a host that does not exist is refused', false === wrOne('A', ['host' => 999] + $log)['ok'] && 1 === count($ipxe()));
$t->check('ipxeLog with a MAC from the node is refused', false === wrOne('A', $log + ['mac' => 'aa:bb:cc:dd:ee:ff'])['ok']);
$t->check('ipxeLog with a control byte is refused', false === wrOne('A', ['product' => "p\nq"] + $log)['ok']);
$t->check('ipxeLog with a value over 255 bytes is refused', false === wrOne('A', ['file' => str_repeat('a', 256)] + $log)['ok'] && 1 === count($ipxe()));
$r = wrOne('A', ['host' => 0, 'product' => 'p2'] + $log);
$t->check('ipxeLog of host 0 records no MAC', true === $r['ok'] && '' === $ipxe()[1][1]);

$mok = static function (int $host) use ($pdo) {
    return $pdo->query("SELECT CONCAT(`hostSbEnrollVia`, '/', `hostSbEnrollCert`) FROM `hosts` WHERE `hostID` = $host")->fetchColumn();
};
$certA = strtoupper(implode(':', str_split(str_repeat('ab', 32), 2)));
$certB = strtoupper(implode(':', str_split(str_repeat('cd', 32), 2)));
$r = wrOne('A', ['op' => 'hostMok', 'host' => 100, 'cert' => $certA]);
$t->check('hostMok writes mok-pending and the certificate, and the time is the main server\'s', true === $r['ok'] && "mok-pending/$certA" === $mok(100)
    && null !== wrVal($pdo, 'SELECT `hostSbEnrolled` FROM `hosts` WHERE `hostID` = 100'));
$pdo->exec("UPDATE `hosts` SET `hostSbEnrollVia` = 'db' WHERE `hostID` = 100");
$r = wrOne('A', ['op' => 'hostMok', 'host' => 100, 'cert' => $certA]);
$t->check('hostMok never replaces a record that confirms the same certificate', true === $r['ok'] && false === $r['changed'] && "db/$certA" === $mok(100));
$r = wrOne('A', ['op' => 'hostMok', 'host' => 100, 'cert' => $certB]);
$t->check('hostMok replaces a record of another certificate', true === $r['ok'] && "mok-pending/$certB" === $mok(100));
$t->check('hostMok with a certificate that is not a canonical SHA-256 is refused', false === wrOne('A', ['op' => 'hostMok', 'host' => 100, 'cert' => 'abc'])['ok']
    && false === wrOne('A', ['op' => 'hostMok', 'host' => 100, 'cert' => strtolower($certA)])['ok'] && "mok-pending/$certB" === $mok(100));
$t->check('hostMok of a host that does not exist is refused', false === wrOne('A', ['op' => 'hostMok', 'host' => 999, 'cert' => $certA])['ok']);
$t->check('hostMok with a time or a via from the node is refused', false === wrOne('A', ['op' => 'hostMok', 'host' => 100, 'cert' => $certA, 'via' => 'db'])['ok']);

$inv = static function (int $host, string $col) use ($pdo) {
    return $pdo->query("SELECT `$col` FROM `inventory` WHERE `iHostID` = $host")->fetchColumn();
};
$uuid = '12345678-1234-1234-1234-123456789ABC';
$mk = static function (array $values, bool $create) {
    return ['op' => 'hostIdentity', 'host' => 100, 'create' => $create, 'values' => $values];
};
$t->check('hostIdentity update of a host with no inventory row is refused', false === wrOne('A', $mk(['sysserial' => 'SN1'], false))['ok']);
$r = wrOne('A', $mk(['sysuuid' => $uuid, 'sysserial' => 'SN1'], true));
$t->check('hostIdentity create makes the row with the values', true === $r['ok'] && $uuid === $inv(100, 'iSystemUUID') && 'SN1' === $inv(100, 'iSysserial'));
$t->check('hostIdentity create of a host that has a row is refused', false === wrOne('A', $mk(['sysserial' => 'SN2'], true))['ok'] && 'SN1' === $inv(100, 'iSysserial'));
$t->check('hostIdentity create of a host that does not exist is refused', false === wrOne('A', ['host' => 999] + $mk(['sysserial' => 'SN2'], true))['ok']);
$t->check('hostIdentity refuses a serial over a stored one', false === wrOne('A', $mk(['sysserial' => 'SN2'], false))['ok'] && 'SN1' === $inv(100, 'iSysserial'));
// The main server checks the rule of the boot menu again (#4585).
$new = ['sysuuid' => '87654321-1234-1234-1234-123456789ABC', 'mbserial' => 'MB1'];
$t->check('hostIdentity with another UUID and no serial that agrees writes nothing', false === wrOne('A', $mk($new, false))['ok'] && $uuid === $inv(100, 'iSystemUUID') && 'MB1' !== $inv(100, 'iMBSerial'));
$r = wrOne('A', $mk($new + ['sysserial' => 'SN1'], false));
$t->check('hostIdentity with an equal serial replaces the UUID and fills an empty serial', true === $r['ok'] && '87654321-1234-1234-1234-123456789ABC' === $inv(100, 'iSystemUUID') && 'MB1' === $inv(100, 'iMBSerial'));
$fp = str_repeat('a1', 20);
$t->check('hostIdentity with no equal UUID or serial fills no gap', false === wrOne('A', $mk(['memserials' => $fp], false))['ok'] && $fp !== $inv(100, 'iMemSerials'));
$t->check('hostIdentity with an equal UUID in the other byte order fills a gap and keeps the UUID', true === wrOne('A', $mk(['memserials' => $fp, 'sysuuid' => '21436587-3412-3412-1234-123456789ABC'], false))['ok']
    && $fp === $inv(100, 'iMemSerials') && '87654321-1234-1234-1234-123456789ABC' === $inv(100, 'iSystemUUID'));
$fpNew = str_repeat('b2', 20);
$t->check('hostIdentity with no equal serial keeps the stored fingerprint', false === wrOne('A', $mk(['memserials' => $fpNew], false))['ok'] && $fp === $inv(100, 'iMemSerials'));
$t->check('hostIdentity with an equal serial replaces the fingerprint', true === wrOne('A', $mk(['memserials' => $fpNew, 'sysserial' => 'SN1'], false))['ok'] && $fpNew === $inv(100, 'iMemSerials'));
$t->check('hostIdentity with only an equal serial has nothing to write', false === wrOne('A', $mk(['sysserial' => 'SN1'], false))['ok']);
// #3089: the firmware identity of a boot is no hardware report.
$t->check('hostIdentity sets no collection time', null === $inv(100, 'iObservedAt'));
// A pending host gets no identity from a boot (#4509).
$pdo->exec('UPDATE `hosts` SET `hostPending` = 1 WHERE `hostID` = 100');
$t->check('hostIdentity of a pending host replaces no UUID', false === wrOne('A', $mk(['sysuuid' => $uuid, 'sysserial' => 'SN1'], false))['ok'] && '87654321-1234-1234-1234-123456789ABC' === $inv(100, 'iSystemUUID'));
$pdo->exec('DELETE FROM `inventory` WHERE `iHostID` = 100');
$t->check('hostIdentity of a pending host makes no row', false === wrOne('A', $mk(['sysserial' => 'SN9'], true))['ok'] && 'SN9' !== $inv(100, 'iSysserial'));
$pdo->exec('UPDATE `hosts` SET `hostPending` = 0 WHERE `hostID` = 100');
$t->check('hostIdentity of the approved host makes it', true === wrOne('A', $mk(['sysserial' => 'SN1'], true))['ok'] && 'SN1' === $inv(100, 'iSysserial'));
$t->check('hostIdentity with a UUID that is no UUID is refused', false === wrOne('A', $mk(['sysuuid' => '<b>x</b>'], false))['ok']);
$t->check('hostIdentity with a fingerprint that is no SHA-1 is refused', false === wrOne('A', $mk(['memserials' => 'zz'], false))['ok']);
$t->check('hostIdentity with a field that is not an identity field is refused', false === wrOne('A', $mk(['sysman' => 'Dell'], false))['ok']);
$t->check('hostIdentity with a placeholder serial is refused', false === wrOne('A', $mk(['caseasset' => 'Default string'], false))['ok']);
$t->check('hostIdentity with no values is refused', false === wrOne('A', $mk([], false))['ok']);
$t->check('hostIdentity with create that is no bool is refused', false === wrOne('A', ['create' => 'yes'] + $mk(['caseasset' => 'AT1'], false))['ok']);

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$pdo->exec('UPDATE `images` SET `imageOSID` = 5');
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`) VALUES (1, 'Deploy', 'x'), (8, 'Multicast', 'x')");
$pdo->exec(
    'INSERT INTO `multicastSessions` (`msID`, `msName`, `msImage`, `msNFSGroupID`, `msState`) VALUES (700, \'s\', 10, 1, 0), (701, \'s\', 11, 2, 0), (702, \'s\', 11, 1, 0)'
);
$tok = ['op' => 'bootToken', 'type' => 1, 'image' => 10, 'node' => 1, 'mc' => 0, 'mac' => 'AA:BB:CC:DD:EE:02', 'who' => 'menu', 'ip' => '10.1.1.9'];
$tasks = static function () use ($pdo) {
    return (int)wrVal($pdo, 'SELECT COUNT(*) FROM `tasks` WHERE `taskHostID` IS NULL');
};
$r = wrOne('A', $tok);
$t->check('bootToken of an image of the group of the own node issues a task and answers a raw token', true === $r['ok'] && 1 === preg_match('/^[0-9a-f]{64}$/', (string)($r['token'] ?? ''))
    && 1 === $tasks());
$t->check('and the main server stores only the hash, and arms the task for the address', hash('sha256', (string)$r['token']) === wrVal($pdo, 'SELECT `taskTokenHash` FROM `tasks` WHERE `taskHostID` IS NULL')
    && '10.1.1.9' === wrVal($pdo, 'SELECT `taskBootIP` FROM `tasks` WHERE `taskHostID` IS NULL')
    && 'aa:bb:cc:dd:ee:02' === wrVal($pdo, 'SELECT `taskMAC` FROM `tasks` WHERE `taskHostID` IS NULL'));
$t->check('bootToken for a node of a group of another key is refused', false === wrOne('A', ['node' => 2, 'image' => 11] + $tok)['ok'] && 1 === $tasks());
$t->check('bootToken for a member of the own group works', true === wrOne('A', ['node' => 3] + $tok)['ok'] && 2 === $tasks());
$t->check('bootToken of an image that is not in the group of the node is refused', false === wrOne('A', ['image' => 11] + $tok)['ok'] && 2 === $tasks());
// A node starts no WIM deploy (#3576), and Task::save() lets a new hostless
// one through.
$engine = wrVal($pdo, 'SELECT `imageEngine` FROM `images` WHERE `imageID` = 10');
$pdo->exec("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 10");
$t->check('bootToken of a WIM image is refused, with no task', false === wrOne('A', $tok)['ok'] && 2 === $tasks());
$pdo->prepare('UPDATE `images` SET `imageEngine` = ? WHERE `imageID` = 10')->execute([$engine]);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 3");
$t->check('bootToken for a disabled node is refused', false === wrOne('A', ['node' => 3] + $tok)['ok'] && 2 === $tasks());
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 3");
$t->check('bootToken with a type outside 1 and 8 is refused', false === wrOne('A', ['type' => 2] + $tok)['ok']);
$t->check('bootToken of a join without a session is refused', false === wrOne('A', ['type' => 8] + $tok)['ok']);
$t->check('bootToken of a deploy that names a session is refused', false === wrOne('A', ['mc' => 700] + $tok)['ok']);
$join = ['type' => 8, 'mc' => 700] + $tok;
$r = wrOne('A', $join);
$t->check('bootToken of a join of a session of the group and image issues a token and its association', true === $r['ok'] && 3 === $tasks()
    && 1 === (int)wrVal($pdo, 'SELECT COUNT(*) FROM `multicastSessionsAssoc` WHERE `msID` = 700'));
$t->check('bootToken of a join of a session of another group is refused', false === wrOne('A', ['mc' => 701, 'image' => 11, 'node' => 2] + $join)['ok'] && false === wrOne('A', ['mc' => 702] + $join)['ok'] && 3 === $tasks());
$t->check('bootToken with a MAC that is no MAC is refused', false === wrOne('A', ['mac' => 'x'] + $tok)['ok']);
$t->check('bootToken with an address that is no IP is refused', false === wrOne('A', ['ip' => 'x; DROP'] + $tok)['ok']);
$t->check('bootToken with a user name over 200 characters is refused', false === wrOne('A', ['who' => str_repeat('a', 201)] + $tok)['ok']);
$t->check('bootToken with a state or a token from the node is refused', false === wrOne('A', $tok + ['tokenHash' => str_repeat('a', 64)])['ok'] && 3 === $tasks());
$t->check('bootToken with 200 characters of two bytes each is accepted', true === wrOne('A', ['who' => str_repeat("\u{00e9}", 200)] + $tok)['ok']);

// ---- unknown operation -----------------------------------------------------
$t->check('an operation that does not exist is refused', false === wrOne('A', ['op' => 'dropEverything'])['ok']);

NodeWrites::useForTest();
$t->finish();
