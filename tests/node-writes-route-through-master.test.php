<?php
/**
 * On a storage node install every database write goes to the main server, and
 * a 404 alone falls back to the direct write (#2988, ADR 0062).
 *
 * The test sets NodeWrites to "this is a storage node" with a NodeReportClient
 * whose post seam records each request and answers as the test says. The
 * database is a scratch one: a write that reached it instead of the client
 * shows as a row. For each writer it checks that:
 *  - on a node, the write is one operation of the right name, and no row is
 *    written;
 *  - on the main server (not a node), the same call writes the row and sends
 *    nothing;
 *  - an answer of 404 (an older main server) writes the row directly;
 *  - any other answer (500, 403, no answer, ok:false) writes nothing, and the
 *    log gets one line an hour for the operation.
 * The writers are the managers of imageVerifications, fileHashes and
 * syncStates, the software cache record and restamp seams,
 * FOGReplicator::_stampCycle and MulticastSessionWrites.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_rt_<pid>.
 *
 * Usage: php tests/node-writes-route-through-master.test.php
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
    echo "SKIP node writes route through the master: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Agent\SoftwareCache;
use FOG\Items\MulticastSession;
use FOG\Managers\FileHashManager;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Managers\SyncStateManager;
use FOG\Net\NodeIdentity;
use FOG\Service\FOGReplicator;
use FOG\Service\MulticastSessionWrites;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;

$pdo = nodeReportRigOpen('rt');
$t = new FogChecks();

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-nodereport-rt-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
$keyFile = $dir . '/node.key';
NodeIdentity::ensureKey($keyFile);

nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigImage($pdo, 10, 1, 1);
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`) VALUES (1, 'one', 1)");

/** The requests of the stub, and its next answer. */
$GLOBALS['sent'] = [];
$GLOBALS['logged'] = [];
$GLOBALS['answer'] = null;
$GLOBALS['clock'] = 1800000000;

/**
 * Makes the client: a recording post, a canned answer.
 */
function rtClient(string $keyFile): NodeReportClient
{
    return new NodeReportClient(
        [1],
        [
            'keyFile' => function () use ($keyFile) {
                return $keyFile;
            },
            'url' => function () {
                return 'https://10.0.0.9/fog/service/nodereport.php';
            },
            'pin' => function () {
                return str_repeat('a', 64);
            },
            'now' => function () {
                return $GLOBALS['clock'];
            },
            'log' => function ($line) {
                $GLOBALS['logged'][] = $line;
            },
            'post' => function ($url, $headers, $body, $pin) {
                $doc = json_decode($body, true);
                $GLOBALS['sent'][] = $doc['ops'];
                $a = $GLOBALS['answer'];
                if (is_callable($a)) {
                    return $a($doc['ops']);
                }
                return $a;
            },
        ]
    );
}

/**
 * An answer: HTTP 200 with a result for each op.
 */
function rtOk(array $extra = []): callable
{
    return function (array $ops) use ($extra) {
        $results = [];
        foreach ($ops as $_) {
            $results[] = ['ok' => true, 'changed' => true] + $extra;
        }
        return [200, json_encode(['results' => $results])];
    };
}

/**
 * Rows in a table.
 */
function rtRows(\PDO $pdo, string $table): int
{
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
}

/**
 * Runs every writer once. Returns the names of the operations it sent.
 */
function rtWriters(string $keyFile): void
{
    $iv = new ImageVerificationManager();
    $iv->record(10, 1, ['state' => 'verified', 'generation' => 1]);
    $iv->markDue(10, 1);
    $iv->markRefused(10, 1, 'deleted');
    // No row says that it is refused, so this sends nothing.
    $iv->clearRefused(10, 1);
    $iv->markRepairing(10, 1, 1);
    $iv->demoteScheduled(10, 1);
    $iv->markScheduled([1]);
    $iv->clearRequested(10, 1, '2099-01-01 00:00:00');
    $icw = new ImageCopyWaitManager();
    $icw->store(10, 1, 'reading');
    // No row says that it waits, so this sends nothing.
    $icw->clear(10, 1);
    $fh = new FileHashManager();
    $fh->store(1, '/images/a', hash('sha256', '/images/a'), 1, 2, 3, str_repeat('b', 64));
    $fh->flushStores();
    $fh->forget(1, hash('sha256', '/images/z'), 'image', 10);
    (new SyncStateManager())->record('syncpath', 5, 1, 'insync', 'm');
    $io = new \ReflectionMethod(SoftwareCache::class, '_mirrorIo');
    $io->setAccessible(true);
    $seams = $io->invoke(null);
    $seams['record'](7, 1, str_repeat('c', 64), 'held', '');
    $seams['restamp'](7, 1, str_repeat('c', 64));
    $rep = (new \ReflectionClass(\FOG\Service\SyncReplicator::class))->newInstanceWithoutConstructor();
    $stamp = new \ReflectionMethod(FOGReplicator::class, '_stampCycle');
    $stamp->setAccessible(true);
    $stamp->invoke($rep, [(object)['id' => 1]], 'ngmSyncCycleStart');
    MulticastSessionWrites::claim(1, 1);
    MulticastSessionWrites::release(1);
    MulticastSessionWrites::state(new MulticastSession(1), ['senderpid' => 4]);
    MulticastSessionWrites::stats(1, 40);
    MulticastSessionWrites::transferStart(1, '2030-01-01 00:00:00');
    MulticastSessionWrites::cancelEmpty(1, 4, 1);
    MulticastSessionWrites::cancel(new MulticastSession(1));
    MulticastSessionWrites::complete(new MulticastSession(1), false);
}

$tables = ['imageVerifications', 'imageCopyWaits', 'fileHashes', 'syncStates', 'softwareCacheNodes'];
$expected = [
    'verify', 'verify', 'verify', 'verify', 'verify', 'verify', 'verify', 'verify',
    'hashStore', 'hashForget', 'syncState', 'cacheNode', 'cacheNode', 'syncCycle',
    'mcClaim', 'mcRelease', 'mcState', 'mcStats', 'mcState', 'mcClaim', 'mcState', 'mcRelease', 'mcCancel', 'mcComplete',
];
$kinds = ['record', 'due', 'refused', 'repairing', 'demote', 'scheduled', 'clearRequested', 'waiting'];

// ---- a storage node: every writer sends one operation, none writes ---------
NodeWrites::useForTest(rtClient($keyFile), true);
$GLOBALS['answer'] = rtOk(['repair' => false]);
rtWriters($keyFile);
$names = [];
foreach ($GLOBALS['sent'] as $ops) {
    foreach ($ops as $op) {
        $names[] = $op['op'];
    }
}
$t->check('a node sends one operation for each writer, in order', $expected === $names);
$verifyKinds = [];
foreach ($GLOBALS['sent'] as $ops) {
    foreach ($ops as $op) {
        if ('verify' === $op['op']) {
            $verifyKinds[] = $op['kind'];
        }
    }
}
$t->check('the verify operations are the eight kinds', $kinds === $verifyKinds);
$t->check(
    'a node sends the code of a refusal, and no text (#3834)',
    [['op' => 'verify', 'kind' => 'refused', 'image' => 10, 'node' => 1, 'reason' => 'deleted']]
        === array_values(array_filter(array_merge(...$GLOBALS['sent']), static function ($op) {
            return 'refused' === ($op['kind'] ?? '');
        }))
);
$forgets = array_values(array_filter(array_merge(...$GLOBALS['sent']), function ($op) {
    return 'hashForget' === $op['op'];
}));
$t->check(
    'the hashForget operation names the item (#3443)',
    [['op' => 'hashForget', 'node' => 1, 'pathHash' => hash('sha256', '/images/z'), 'kind' => 'image', 'item' => 10]] === $forgets
);
foreach ($tables as $table) {
    $t->check("a node wrote no row of $table", 0 === rtRows($pdo, $table));
}
$t->check(
    'a node changed no node record',
    null === $pdo->query('SELECT `ngmSyncCycleStart` FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetchColumn()
);
$t->check(
    'a node changed no session',
    ['0', '0'] === array_map('strval', array_values($pdo->query('SELECT `msSenderPID`, `msPercent` FROM `multicastSessions` WHERE `msID` = 1')->fetch(\PDO::FETCH_ASSOC)))
);
$GLOBALS['answer'] = rtOk(['repair' => true]);
$t->check(
    'markRepairing returns the answer of the main server',
    true === (new ImageVerificationManager())->markRepairing(10, 1, 1)
);
$hashOp = null;
foreach ($GLOBALS['sent'] as $ops) {
    foreach ($ops as $op) {
        if ('hashStore' === $op['op']) {
            $hashOp = $op;
        }
    }
}
$t->check('hashStore carries the rows of the node', null !== $hashOp && 1 === count($hashOp['rows']) && 1 === $hashOp['rows'][0]['node']);
// The main server writes the audit row when it applies the operation, so the
// node, whose account cannot write auditLog, does not try (#3443).
$mark = new \ReflectionMethod(\FOG\Service\FOGService::class, '_markImageRepairing');
$mark->setAccessible(true);
$marked = false;
$GLOBALS['sent'] = [];
$mark->invokeArgs(null, [new \FOG\Items\Image(10), 1, &$marked, 'node1']);
$t->check('a node sends the repair mark', 1 === count($GLOBALS['sent']) && 'repairing' === $GLOBALS['sent'][0][0]['kind']);
$t->check('and writes no audit row of the repair', 0 === rtRows($pdo, 'auditLog'));
// count (#4321): a boolean in the operation, and false is never a repair.
$GLOBALS['sent'] = [];
$answers = [
    (new ImageVerificationManager())->markRepairing(10, 1, 1),
    (new ImageVerificationManager())->markRepairing(10, 1, 1, false),
];
$t->check(
    'the repair mark carries count, and one with count false answers false',
    [true, false] === $answers
        && [true, false] === [$GLOBALS['sent'][0][0]['count'], $GLOBALS['sent'][1][0]['count']]
);
// ended (#4439): a boolean in the operation. The replicator sends false for a
// copy that it did not see end, and forgets the copy when it marks.
$copies = new \ReflectionProperty(\FOG\Service\FOGService::class, 'imageCopies');
$copies->setAccessible(true);
$GLOBALS['sent'] = [];
(new ImageVerificationManager())->markRepairing(10, 1, 1);
(new ImageVerificationManager())->markRepairing(10, 1, 1, true, false);
$copies->setValue(null, ['10|1' => 1, '10|2' => 0]);
foreach ([1, 2] as $cycle) {
    $marked = false;
    $mark->invokeArgs(null, [new \FOG\Items\Image(10), 1, &$marked, 'node1']);
}
$t->check(
    'the repair mark carries ended: true by default, and true once for a copy that ended',
    [true, false, true, false] === array_map(
        static function ($ops) {
            return $ops[0]['ended'];
        },
        $GLOBALS['sent']
    )
);
$t->check('a mark forgets the copy to its own target only', ['10|2' => 0] === $copies->getValue());
$copies->setValue(null, []);

// A node sends no refusal that the row already has, and none with a reason
// that FOG does not know (#3834).
$pdo->prepare(
    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivGeneration`, `ivMessage`, `ivFailures`)'
    . " SELECT 10, 1, 'failed', `imageGeneration`, REPLACE(?, '#', `imagePath`), '[]' FROM `images` WHERE `imageID` = 10"
)->execute([\FOG\Items\Image::refusalText('deleted', '#')]);
$GLOBALS['sent'] = [];
(new ImageVerificationManager())->markRefused(10, 1, 'deleted');
$t->check('a refusal that the row has is not sent', [] === $GLOBALS['sent']);
(new ImageVerificationManager())->markRefused(10, 1, 'live');
$t->check('another reason is', 'live' === ($GLOBALS['sent'][0][0]['reason'] ?? ''));
$GLOBALS['sent'] = [];
try {
    (new ImageVerificationManager())->markRefused(10, 1, 'why');
    $unknown = false;
} catch (\InvalidArgumentException $e) {
    $unknown = true;
}
$t->check('an unknown reason is an error, and nothing is sent', $unknown && [] === $GLOBALS['sent']);
$pdo->exec('DELETE FROM `imageVerifications`');

// ended (#4446): a node sends false only while there is an attempt to give
// back, also when the refusal itself needs no write.
$pdo->exec(
    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivGeneration`, `ivRepairAt`, `ivRepairAttempts`)'
    . " SELECT 10, 1, 'pending', `imageGeneration`, NOW(), 2 FROM `images` WHERE `imageID` = 10"
);
$GLOBALS['sent'] = [];
(new ImageVerificationManager())->markRefused(10, 1, 'deleted', false);
$t->check(
    'a node sends ended false for an open repair, and writes no row',
    [[['op' => 'verify', 'kind' => 'refused', 'image' => 10, 'node' => 1, 'reason' => 'deleted', 'ended' => false]]] === $GLOBALS['sent']
        && '2' === (string)$pdo->query('SELECT `ivRepairAttempts` FROM `imageVerifications`')->fetchColumn()
);
$GLOBALS['sent'] = [];
(new ImageVerificationManager())->markRefused(10, 1, 'deleted');
$t->check('a copy that ended sends no ended', 1 === count($GLOBALS['sent']) && !isset($GLOBALS['sent'][0][0]['ended']));
$pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'verified', `ivRepairAt` = NULL, `ivRequested` = 0");
$GLOBALS['sent'] = [];
(new ImageVerificationManager())->markRefused(10, 1, 'deleted', false);
$t->check('with no open repair, a confirmed copy sends nothing', [] === $GLOBALS['sent']);
$pdo->exec('DELETE FROM `imageVerifications`');

// A node takes a refusal back only when a row has one (#3834).
$pdo->exec(
    "INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivMessage`, `ivFailures`)"
    . " VALUES (10, 1, 'failed', 'why', '[]'), (11, 1, 'failed', 'a pull stopped', NULL)"
);
$GLOBALS['sent'] = [];
(new ImageVerificationManager())->clearRefused(10, 1);
(new ImageVerificationManager())->clearRefused(11, 1);
$t->check(
    'a node takes back the refusal, and sends nothing for a pull that stopped',
    [[['op' => 'verify', 'kind' => 'unrefused', 'image' => 10, 'node' => 1]]] === $GLOBALS['sent']
);
$t->check(
    'and changes no row',
    ['failed', 'failed'] === $pdo->query('SELECT `ivState` FROM `imageVerifications`')->fetchAll(\PDO::FETCH_COLUMN)
);
$pdo->exec('DELETE FROM `imageVerifications`');

// The refusal of a copy with problems is in imageCopyWaits (#4338). A node
// sends the same two operations for it: the reason once an hour, and the end
// only when a row is there.
$pdo->exec(
    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivGeneration`, `ivFailures`)'
    . " SELECT 10, 1, 'failed', `imageGeneration`, '{\"count\":1,\"items\":[]}' FROM `images` WHERE `imageID` = 10"
);
$refusedOp = ['op' => 'verify', 'kind' => 'refused', 'image' => 10, 'node' => 1, 'reason' => 'deleted'];
$unrefusedOp = ['op' => 'verify', 'kind' => 'unrefused', 'image' => 10, 'node' => 1];
$iv = new ImageVerificationManager();
$GLOBALS['sent'] = [];
$iv->clearRefused(10, 1);
$t->check('no refusal beside the problems: its end is not sent', [] === $GLOBALS['sent']);
$iv->markRefused(10, 1, 'deleted');
$t->check('a node sends the refusal of a copy with problems, and writes no row', [[$refusedOp]] === $GLOBALS['sent'] && 0 === rtRows($pdo, 'imageCopyWaits'));
$pdo->prepare(
    "INSERT INTO `imageCopyWaits` (`icwImageID`, `icwNodeID`, `icwReason`, `icwSince`, `icwLastReport`) VALUES (10, 1, 'deleted', ?, ?)"
)->execute([gmdate('Y-m-d H:i:s', time() - 600), gmdate('Y-m-d H:i:s', time() - 600)]);
$GLOBALS['sent'] = [];
$iv->markRefused(10, 1, 'deleted');
$t->check('the same reason is not sent again in the hour', [] === $GLOBALS['sent']);
$iv->markRefused(10, 1, 'live');
$t->check('another reason is sent at once', [[['reason' => 'live'] + $refusedOp]] == $GLOBALS['sent']);
$GLOBALS['sent'] = [];
$iv->clearRefused(10, 1);
$t->check('a node sends the end of it, and the row stays', [[$unrefusedOp]] === $GLOBALS['sent'] && 1 === rtRows($pdo, 'imageCopyWaits'));
$pdo->exec('DELETE FROM `imageCopyWaits`');
$pdo->exec('DELETE FROM `imageVerifications`');

// A node reports a wait once an hour, and takes one back only when a row is
// there (#4190). It learns whether the main server took the change.
$waits = new ImageCopyWaitManager();
$waitRow = static function (int $age) use ($pdo): void {
    $pdo->exec('DELETE FROM `imageCopyWaits`');
    $pdo->prepare(
        'INSERT INTO `imageCopyWaits` (`icwImageID`, `icwNodeID`, `icwReason`, `icwSince`, `icwLastReport`) VALUES (10, 1, ?, ?, ?)'
    )->execute(['silent', '2001-01-01 00:00:00', gmdate('Y-m-d H:i:s', time() - $age)]);
};
$waitNow = static function () use ($pdo) {
    return $pdo->query('SELECT CONCAT(`icwReason`, "|", `icwSince`) FROM `imageCopyWaits`')->fetchAll(\PDO::FETCH_COLUMN);
};
$stored = ['silent|2001-01-01 00:00:00'];
$waitOp = ['op' => 'verify', 'kind' => 'waiting', 'image' => 10, 'node' => 1, 'reason' => 'reading'];
$unwaitOp = ['op' => 'verify', 'kind' => 'unwaiting', 'image' => 10, 'node' => 1];
$GLOBALS['answer'] = rtOk();
$waitRow(3500);
$GLOBALS['sent'] = [];
$t->check('a wait that was reported in the last hour is not sent', 0 === $waits->store(10, 1, 'reading') && [] === $GLOBALS['sent']);
$waitRow(3700);
$t->check('after the hour it is, with the reason of now', 0 === $waits->store(10, 1, 'reading') && [[$waitOp]] === $GLOBALS['sent']);
$GLOBALS['sent'] = [];
$t->check('a node takes back a wait that has a row', 0 === $waits->clear(10, 1) && [[$unwaitOp]] === $GLOBALS['sent']);
$t->check('and changes no row', $stored === $waitNow());
foreach ([
    'ok:false' => [200, json_encode(['results' => [['ok' => false, 'changed' => false, 'error' => 'refused']]])],
    'HTTP 500' => [500, ''],
    'no answer' => [0, ''],
] as $label => $answer) {
    $GLOBALS['answer'] = $answer;
    $t->check(
        "$label: a wait and its end answer false, and the row stays",
        false === $waits->store(10, 1, 'reading') && false === $waits->clear(10, 1) && $stored === $waitNow()
    );
}
// logFaultOnce() writes here: this run has no fault folder.
$faultLog = FOG_LOG_DIR . '/node-writes.log';
ini_set('error_log', $faultLog);
$pdo->exec('RENAME TABLE `imageCopyWaits` TO `icwGone`');
$GLOBALS['answer'] = rtOk();
$GLOBALS['sent'] = [];
$t->check(
    'a read that fails counts as no row: the wait is sent, its end is not',
    0 === $waits->store(10, 1, 'reading') && 0 === $waits->clear(10, 1) && [[$waitOp]] === $GLOBALS['sent']
);
$t->check(
    'and the fault log says so',
    false !== strpos((string)file_get_contents($faultLog), 'The waits of image copies did not read: ')
);
$pdo->exec('RENAME TABLE `icwGone` TO `imageCopyWaits`');
$pdo->exec('DELETE FROM `imageCopyWaits`');

// ---- the main server: direct writes, nothing sent -------------------------
NodeWrites::useForTest(rtClient($keyFile), false);
$GLOBALS['sent'] = [];
$GLOBALS['answer'] = rtOk();
(new ImageVerificationManager())->record(10, 1, ['state' => 'verified', 'generation' => 1]);
(new SyncStateManager())->record('syncpath', 5, 1, 'insync', 'm');
$t->check('the main server writes its own rows', 1 === rtRows($pdo, 'imageVerifications') && 1 === rtRows($pdo, 'syncStates'));
$t->check('and sends nothing', [] === $GLOBALS['sent']);
$pdo->exec('DELETE FROM `imageVerifications`');
$pdo->exec('DELETE FROM `syncStates`');

// ---- 404: an older main server, the direct write ---------------------------
NodeWrites::useForTest(rtClient($keyFile), true);
$GLOBALS['sent'] = [];
$GLOBALS['answer'] = [404, ''];
(new ImageVerificationManager())->record(10, 1, ['state' => 'verified', 'generation' => 1]);
(new SyncStateManager())->record('syncpath', 5, 1, 'insync', 'm');
(new ImageVerificationManager())->markDue(10, 1);
$t->check('a 404 falls back to the direct write', 1 === rtRows($pdo, 'imageVerifications') && 1 === rtRows($pdo, 'syncStates'));
$t->check('after the node asked first', 3 === count($GLOBALS['sent']));
$pdo->exec('DELETE FROM `imageVerifications`');
$pdo->exec('DELETE FROM `syncStates`');

// ---- any other answer: no write, one log line an hour ----------------------
$others = [
    'HTTP 500' => [500, ''],
    'HTTP 403' => [403, json_encode(['error' => 'forbidden'])],
    'HTTP 401' => [401, json_encode(['error' => 'unauthorized'])],
    'no answer' => [0, ''],
    'HTTP 200 without results' => [200, '{}'],
    'ok:false' => [200, json_encode(['results' => [['ok' => false, 'changed' => false, 'error' => 'refused']]])],
];
foreach ($others as $label => $answer) {
    $GLOBALS['answer'] = $answer;
    (new ImageVerificationManager())->record(10, 1, ['state' => 'verified', 'generation' => 1]);
    (new SyncStateManager())->record('syncpath', 5, 1, 'insync', 'm');
    $t->check("$label: no row is written", 0 === rtRows($pdo, 'imageVerifications') && 0 === rtRows($pdo, 'syncStates'));
}
$GLOBALS['logged'] = [];
$GLOBALS['clock'] += 100000;
$GLOBALS['answer'] = [500, ''];
for ($i = 0; $i < 3; $i++) {
    (new SyncStateManager())->record('syncpath', 5, 1, 'insync', 'm');
}
$lines = array_filter($GLOBALS['logged'], static function ($l) {
    return false !== strpos($l, 'syncState');
});
$t->check('a failed write logs one line in an hour for its operation', 1 === count($lines));
$GLOBALS['clock'] += 4000;
(new SyncStateManager())->record('syncpath', 5, 1, 'insync', 'm');
$lines = array_filter($GLOBALS['logged'], static function ($l) {
    return false !== strpos($l, 'syncState');
});
$t->check('and one more line after the hour', 2 === count($lines));

// A session that cannot be claimed is not started: claim() answers false.
$GLOBALS['answer'] = [500, ''];
$t->check('a node that cannot claim a session gets false', false === MulticastSessionWrites::claim(1, 1));
$GLOBALS['answer'] = [404, ''];
$t->check('a 404 on a claim falls back to the direct UPDATE', true === MulticastSessionWrites::claim(1, 1));

// ---- the web paths of a node: arm, task bind, snapin start, host boot -------
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostArchID`) VALUES (100, 'host100', 10, 0)");
$pdo->exec("INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskImageID`, `taskBootIP`) VALUES (200, 100, 1, 10, '')");
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (300, 'snap', 'snap.zip')");
$pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (400, 100, 1)');
$pdo->exec('INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (500, 400, 1, 300)');
$taskRow = static function () use ($pdo) {
    $row = $pdo->query('SELECT `taskBootIP`, `taskNFSMemberID` FROM `tasks` WHERE `taskID` = 200')->fetch(\PDO::FETCH_NUM);
    return $row[0] . '/' . (int)$row[1];
};
$sentOps = static function () {
    $names = [];
    foreach ($GLOBALS['sent'] as $ops) {
        foreach ($ops as $op) {
            $names[] = $op;
        }
    }
    return $names;
};

// A node: the arm is one bootArm with the five fields, and the answer is the word.
NodeWrites::useForTest(rtClient($keyFile), true);
$GLOBALS['sent'] = [];
$GLOBALS['answer'] = rtOk(['arm' => 'owned']);
$word = \FOG\Net\TaskBootArm::arm(200, '10.1.1.1', true, 'host100');
$ops = $sentOps();
$t->check('a node arms through one bootArm and returns the word of the main server', 'owned' === $word && 1 === count($ops) && 'bootArm' === $ops[0]['op']);
$t->check(
    'bootArm carries the task, the address, the flag and the name, and no secret',
    [200, '10.1.1.1', true, 'host100'] === [$ops[0]['task'], $ops[0]['ip'], $ops[0]['newBoot'], $ops[0]['who']]
    && ['op', 'task', 'ip', 'newBoot', 'who'] === array_keys($ops[0])
);
$t->check('and the node wrote no boot IP', '/0' === $taskRow());
$GLOBALS['answer'] = [200, json_encode(['results' => [['ok' => false, 'changed' => false, 'error' => 'refused']]])];
$t->check('a refused arm is skipped: the task stays unarmed (fail closed)', 'skipped' === \FOG\Net\TaskBootArm::arm(200, '10.1.1.1', true, 'host100') && '/0' === substr($taskRow(), 0, 2));
$GLOBALS['answer'] = [500, ''];
$t->check('an arm with no answer is skipped, and writes nothing', 'skipped' === \FOG\Net\TaskBootArm::arm(200, '10.1.1.1', true, 'host100') && '/0' === substr($taskRow(), 0, 2));

// A node: the task bind is one taskBind, and the object keeps the node.
$bind = new \ReflectionMethod(\FOG\Boot\BootMenuBase::class, '_saveTaskNode');
$bind->setAccessible(true);
$task = new \FOG\Items\Task(200);
$task->set('storagenodeID', 1);
$GLOBALS['sent'] = [];
$GLOBALS['answer'] = rtOk();
$bind->invoke(null, $task);
$ops = $sentOps();
$t->check('a node binds a task through one taskBind', 1 === count($ops) && 'taskBind' === $ops[0]['op'] && 200 === $ops[0]['task'] && 1 === $ops[0]['node']);
$t->check('and writes no task row', '/0' === $taskRow());

// A node: the snapin download marks nothing. The file streams, unless the
// main server says that the run has ended (#3447): only a false stops it.
$mark = \FOG\Net\ContentEndpoint::defaultIo()['markSnapin'];
$GLOBALS['sent'] = [];
$mark(100, 500);
$ops = $sentOps();
$t->check('a node starts a snapin task through one snapinStart', 1 === count($ops) && 'snapinStart' === $ops[0]['op'] && 500 === $ops[0]['task']);
$t->check('and writes no snapin task row', 1 === (int)$pdo->query('SELECT `stState` FROM `snapinTasks` WHERE `stID` = 500')->fetchColumn());
$refusal = ['ok' => false, 'changed' => false, 'error' => 'refused'];
$GLOBALS['answer'] = [200, json_encode(['results' => [$refusal + ['ended' => true]]])];
$t->check('a refusal that says the run has ended sends no file', false === $mark(100, 500));
$GLOBALS['answer'] = [200, json_encode(['results' => [$refusal]])];
$t->check('any other refusal, and one of an older main server, lets the file stream', null === $mark(100, 500));
$GLOBALS['answer'] = [500, ''];
$t->check('so does no answer', null === $mark(100, 500));
$t->check('a snapin start the main server did not take is dropped without an error', 1 === (int)$pdo->query('SELECT `stState` FROM `snapinTasks` WHERE `stID` = 500')->fetchColumn());

// A node: the boot menu sends the architecture and the Secure Boot word.
\FOG\Base\FOGBase::$Host = new \FOG\Items\Host(100);
$_POST['arch'] = 'x86_64';
$GLOBALS['sent'] = [];
$GLOBALS['answer'] = rtOk();
$arch = new \ReflectionMethod(\FOG\Boot\IpxeBootMenu::class, '_recordHostArch');
$arch->setAccessible(true);
$arch->invoke(null);
$ops = $sentOps();
$t->check('a node sends the architecture of a booting host as hostBoot', 1 === count($ops) && 'hostBoot' === $ops[0]['op'] && 100 === $ops[0]['host'] && 'x86_64' === $ops[0]['arch']);
$t->check('and writes no host row', 0 === (int)$pdo->query('SELECT `hostArchID` FROM `hosts` WHERE `hostID` = 100')->fetchColumn());

// A node: the iPXE record, the mok-pending stamp and the firmware identity of
// a host are operations, and the node writes no row.
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (100, 'aa:bb:cc:dd:ee:01', 1)");
$_POST['product'] = 'prod';
$call = static function (string $name) {
    $m = new \ReflectionMethod(\FOG\Boot\IpxeBootMenu::class, $name);
    $m->setAccessible(true);
    $m->invoke($m->isStatic() ? null : (new \ReflectionClass(\FOG\Boot\IpxeBootMenu::class))->newInstanceWithoutConstructor());
};
$print = new \ReflectionProperty(\FOG\Boot\SecureBootState::class, '_serverPrint');
$print->setAccessible(true);
$print->setValue(null, strtoupper(implode(':', str_split(str_repeat('ab', 32), 2))));
NodeWrites::useForTest(rtClient($keyFile), true);
\FOG\Base\FOGBase::$Host = new \FOG\Items\Host(100);
$GLOBALS['sent'] = [];
$GLOBALS['answer'] = rtOk();
$call('_ipxeLog');
$call('_recordMokPending');
$ops = $sentOps();
$names = array_map(static function ($op) {
    return $op['op'];
}, $ops);
// The identity operation reads filter_input(), which a CLI run cannot seed; the
// source-shape test pins its two routes.
$t->check('a node sends the iPXE record and the mok stamp as two operations', ['ipxeLog', 'hostMok'] === $names);
$t->check('ipxeLog carries the host and the values, and no MAC', 100 === $ops[0]['host'] && 'prod' === $ops[0]['product'] && !isset($ops[0]['mac']));
$t->check('hostMok carries the host and the fingerprint', 100 === $ops[1]['host'] && 1 === preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', $ops[1]['cert']));
$t->check('and the node wrote no ipxe, host or inventory row', 0 === rtRows($pdo, 'ipxeTable') && 0 === rtRows($pdo, 'inventory')
    && '' === (string)$pdo->query('SELECT `hostSbEnrollVia` FROM `hosts` WHERE `hostID` = 100')->fetchColumn());
$GLOBALS['answer'] = [500, ''];
$GLOBALS['sent'] = [];
$call('_ipxeLog');
$call('_recordMokPending');
$t->check('operations the main server did not take write nothing on the node', 0 === rtRows($pdo, 'ipxeTable')
    && '' === (string)$pdo->query('SELECT `hostSbEnrollVia` FROM `hosts` WHERE `hostID` = 100')->fetchColumn());

// A node: a hostless boot token is one bootToken, and the token is the main server's.
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`) VALUES (1, 'Deploy', 'x')");
$pdo->exec('UPDATE `images` SET `imageOSID` = 5');
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$bt = static function () {
    return \FOG\TaskHandling\BootToken::issue(
        new \FOG\Items\TaskType(1),
        new \FOG\Items\Image(10),
        new \FOG\Items\StorageNode(1),
        'AA:BB:CC:DD:EE:02',
        'menu',
        null,
        '10.1.1.9'
    );
};
$GLOBALS['sent'] = [];
$minted = str_repeat('ef', 32);
$GLOBALS['answer'] = rtOk(['token' => $minted]);
$got = $bt();
$ops = $sentOps();
$t->check('a node asks for its boot token with one bootToken, and puts the main server\'s token on the line', $minted === $got && 1 === count($ops) && 'bootToken' === $ops[0]['op']
    && [1, 10, 1, 0, 'aa:bb:cc:dd:ee:02', 'menu', '10.1.1.9'] === [$ops[0]['type'], $ops[0]['image'], $ops[0]['node'], $ops[0]['mc'], $ops[0]['mac'], $ops[0]['who'], $ops[0]['ip']]);
$t->check('and the node saved no task', 0 === rtRows($pdo, 'tasks') - 1);
$GLOBALS['answer'] = rtOk(['token' => 'not a token']);
$t->check('a token that is not 64 hex characters is dropped', null === $bt());
$GLOBALS['answer'] = [200, json_encode(['results' => [['ok' => false, 'changed' => false, 'error' => 'refused']]])];
$t->check('a refused boot token is null: the machine boots without one, and no task is saved', null === $bt() && 0 === rtRows($pdo, 'tasks') - 1);

// The main server: the same calls write directly and send nothing.
NodeWrites::useForTest(rtClient($keyFile), false);
$GLOBALS['sent'] = [];
$GLOBALS['answer'] = rtOk();
$mark(100, 500);
// The node call set archID on the object, as the page does for its own render.
\FOG\Base\FOGBase::$Host = new \FOG\Items\Host(100);
$arch->invoke(null);
$t->check('the main server starts the snapin task itself', 3 === (int)$pdo->query('SELECT `stState` FROM `snapinTasks` WHERE `stID` = 500')->fetchColumn());
$t->check('and records the architecture itself', 1 === (int)$pdo->query('SELECT `hostArchID` FROM `hosts` WHERE `hostID` = 100')->fetchColumn());
$t->check('and sends nothing', [] === $GLOBALS['sent']);

NodeWrites::useForTest();
$t->finish();
