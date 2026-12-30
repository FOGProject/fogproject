<?php
/**
 * The requests to copy one sync item to chosen storage nodes (#3848): the
 * table syncNow and FOG\Util\SyncNow, on a scratch database.
 *
 * It checks:
 *  - the named step makes the table and its three foreign keys, and a second
 *    run changes nothing. A deleted item or target takes its rows with it, and
 *    a deleted source node leaves the row with no source;
 *  - plan(): the source of each target, and the reason of each node that is
 *    not one. Two records of one place are one entry;
 *  - request(): all rows or none; what the user saw is checked again; an
 *    active row stays as it is, also when some processes ask at one moment;
 *  - take(): only the rows of the asking sources, checked again, in the order
 *    source node before its members;
 *  - report(): only an active row of these sources, and one audit row for each
 *    result;
 *  - a row whose source gave no sign for 24 hours counts as failed, and
 *    nothing takes it;
 *  - due() and folders(): what a target node must hash, and the real
 *    ImageVerify that hashes it: the 60 second look those that wait, the full
 *    pass also an item with Replicate off.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_syncnow_<pid>.
 *
 * Usage: php tests/sync-now-db.test.php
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
    echo "SKIP sync now: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Audit\Audit;
use FOG\Service\ImageVerify;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\Util\SyncNow;

// Before the classes below: it loads their parents.
$pdo = nodeReportRigOpen('syncnow');

/** The verify service of a target node, with its look and its item hashes open. */
class SyncNowVerify extends ImageVerify
{
    /** @var object[] The node records of this machine. */
    public static $nodes = [];

    protected function _myNodes()
    {
        return self::$nodes;
    }

    /** The rig opened the connection, so it stays open. */
    protected function releaseDbWhileIdle()
    {
    }

    /** @var int How often a hash loop asked for a waiting deploy (#4367). */
    public static $deployLooks = 0;

    protected function lookForDeploys(): void
    {
        self::$deployLooks++;
    }

    /** One look between two full passes, in a new process. */
    public static function look(): void
    {
        self::_service()->waitUntilDue(new \DateTime('-1 hour'));
    }

    /** The part of the full pass that hashes the snapins and the sync items. */
    public static function fullPass(): void
    {
        $hash = new \ReflectionMethod(ImageVerify::class, '_hashItemFiles');
        $hash->setAccessible(true);
        $hash->invoke(self::_service(), self::$nodes[0]);
    }

    private static function _service(): self
    {
        return (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
    }
}

/** The main server, as a storage node sees it. */
class SyncNowClient extends NodeReportClient
{
    /** @var array The operations that arrived. */
    public $ops = [];
    /** @var bool Does the main server answer? */
    public $up = true;

    public function send(array $ops, array $ok = []): ?array
    {
        $this->ops = array_merge($this->ops, $ops);
        return !$this->up ? null : array_map(static function (array $op): array {
            return 'syncNow' === $op['op'] ? ['ok' => true, 'folders' => SyncNow::due($op['nodes'])] : ['ok' => true];
        }, $ops);
    }

    public function note(string $line): void
    {
    }
}

$t = new FogChecks();
NodeWrites::useForTest(null, false);

// ---- the table ---------------------------------------------------------------
$pdo->exec('DROP TABLE `syncNow`');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3848-sync-now.php';
foreach ([1, 2] as $run) {
    foreach (($step['run'])() as $part) {
        $done = is_callable($part) ? $part() : false !== $pdo->exec($part);
        $t->check("run $run of the step works", true === $done);
    }
}
$keys = $pdo->query(
    "SELECT CONCAT(k.COLUMN_NAME, '>', k.REFERENCED_TABLE_NAME, '.', k.REFERENCED_COLUMN_NAME, ' ', r.DELETE_RULE)"
    . ' FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r'
    . ' ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME'
    . " WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'syncNow' ORDER BY k.COLUMN_NAME"
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'the table has its three foreign keys: ' . implode(', ', $keys),
    [
        'snitemid>syncpaths.spid cascade',
        'snnodeid>nfsgroupmembers.ngmid cascade',
        'snsourceid>nfsgroupmembers.ngmid set null',
    ] === array_map('strtolower', $keys)
);

// ---- the nodes ---------------------------------------------------------------
$pdo->exec(
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2'), (3, 'g3'), (4, 'g4'), (5, 'g5'), (6, 'g6')"
);
// Group 1 is the primary group of the item, and group 2 is associated.
nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 2, 1, false, '10.0.0.2');
nodeReportRigNode($pdo, 3, 1, false, '10.0.0.3');
nodeReportRigNode($pdo, 4, 2, true, '10.0.0.4');
nodeReportRigNode($pdo, 5, 2, false, '10.0.0.5');
// Group 3 is not associated. Group 4 has no master, group 5 has two.
nodeReportRigNode($pdo, 6, 3, true, '10.0.0.6');
nodeReportRigNode($pdo, 7, 3, false, '10.0.0.7');
nodeReportRigNode($pdo, 8, 4, false, '10.0.0.8');
nodeReportRigNode($pdo, 9, 5, true, '10.0.0.9');
nodeReportRigNode($pdo, 10, 5, true, '10.0.0.10');
nodeReportRigNode($pdo, 11, 5, false, '10.0.0.11');
// The master of group 6 runs no FOG service.
nodeReportRigNode($pdo, 12, 6, true, '10.0.0.12');
nodeReportRigNode($pdo, 13, 6, false, '10.0.0.13');
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsExternal` = 1 WHERE `ngmID` = 12');
// In group 1: a disabled node, two records of one place, and a second record
// of the source itself.
nodeReportRigNode($pdo, 14, 1, false, '10.0.0.14');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 14");
nodeReportRigNode($pdo, 15, 1, false, '10.0.0.15');
nodeReportRigNode($pdo, 16, 1, false, '10.0.0.15');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/images/' WHERE `ngmID` = 16");
nodeReportRigNode($pdo, 17, 1, false, '10.0.0.1');

$pdo->exec(
    'INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`, `spToReplicate`) VALUES'
    . " (5, 'tools', 'tools', 1), (6, 'manual only', 'manual', 0), (7, 'built in', 'postdownloadscripts', 1)"
);
$pdo->exec(
    'INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`, `spgaPrimary`)'
    . ' VALUES (5, 1, 1), (5, 2, 0), (6, 1, 1), (7, 1, 1), (7, 2, 0)'
);

/** One row as the table has it, or null. */
$raw = static function (int $item, int $node) use ($pdo): ?array {
    $row = $pdo->query("SELECT * FROM `syncNow` WHERE `snItemID` = $item AND `snNodeID` = $node")->fetch(\PDO::FETCH_ASSOC);
    return $row ?: null;
};
$count = static function (string $where = '1') use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `syncNow` WHERE $where")->fetchColumn();
};
/** The source of each target of a plan, for request(). */
$seen = static function (int $item): array {
    return array_column(SyncNow::plan($item), 'source', 'id');
};
/** The message of the refusal, or '' when the request was taken. */
$refused = static function (int $item, array $nodes, string $path, array $sources): string {
    try {
        SyncNow::request($item, $nodes, $path, $sources, 'tom');
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
};
$audits = static function () use ($pdo): array {
    return $pdo->query(
        "SELECT * FROM `auditLog` WHERE `alType` = 'syncpath.syncnow.ended' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_ASSOC);
};

// ---- plan() ------------------------------------------------------------------
$plan = SyncNow::plan(5);
$targets = array_column(array_filter($plan, static function (array $n): bool {
    return '' === $n['reason'];
}), 'source', 'id');
ksort($targets);
$t->check(
    'a member gets the files from the master of its group, the master of an associated group from the primary one: '
        . json_encode($targets),
    [2 => 1, 3 => 1, 4 => 1, 5 => 4, 7 => 6, 15 => 1] === $targets
);
$t->check('two records of one place are one entry, with both names', ['node15', 'node16'] === $plan[15]['names'] && !isset($plan[16]));
$t->check('an entry names its source and its group', 'node1' === $plan[2]['sourceName'] && 'g1' === $plan[2]['groupName']);
foreach ([
    1 => 'This node is the source of the sync item.',
    6 => 'No storage node sends files to this master node, because its storage group is not associated with the sync item.',
    8 => 'The storage group of this node has no enabled master node.',
    11 => 'The storage group of the source has more than one enabled master node, so the source is not clear.',
    13 => 'The source node is external, so no FOG service runs there.',
    14 => 'The node is disabled.',
    17 => 'The node has the same address and FTP path as its source.',
] as $id => $reason) {
    $t->check("node $id is not a target: $reason", $reason === ($plan[$id]['reason'] ?? null) && 0 === $plan[$id]['source']);
}
$builtIn = SyncNow::plan(7);
$t->check(
    'a built-in item has no target',
    17 === count($builtIn) && ['FOG does not copy a built-in sync item.'] === array_values(array_unique(array_column($builtIn, 'reason')))
);
$t->check('an item that does not exist has no plan', [] === SyncNow::plan(99));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1' WHERE `ngmID` = 3");
$two = SyncNow::plan(5);
$t->check(
    'two masters in the primary group: no node of it and no other master is a target',
    false !== strpos($two[2]['reason'], 'more than one') && false !== strpos($two[4]['reason'], 'more than one') && '' === $two[5]['reason']
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` = 3");

// ---- request() ---------------------------------------------------------------
$t->check('no node: refused', '' !== $refused(5, [], 'tools', $seen(5)));
$t->check('an item that is gone: refused', '' !== $refused(99, [2], 'tools', [2 => 1]));
$t->check('a built-in item: refused', '' !== $refused(7, [2], 'postdownloadscripts', [2 => 1]));
$t->check('the path that the user saw is not the one now: refused', '' !== $refused(5, [2], 'other', $seen(5)));
$t->check('the source that the user saw is not the one now: refused', '' !== $refused(5, [2], 'tools', [2 => 4]));
$t->check('no source in the plan of the user: refused', '' !== $refused(5, [2], 'tools', []));
$t->check('a node that is not a target: refused, with the reason', 'node14: The node is disabled.' === $refused(5, [14], 'tools', [14 => 1]));
$t->check('one bad node of three: nothing is written', '' !== $refused(5, [2, 3, 6], 'tools', $seen(5)) && 0 === $count());
$pdo->exec('UPDATE `syncPaths` SET `spIsEnabled` = 0 WHERE `spID` = 5');
$t->check('a disabled item: refused', 'The sync item is disabled.' === $refused(5, [2], 'tools', $seen(5)) && 0 === $count());
$pdo->exec('UPDATE `syncPaths` SET `spIsEnabled` = 1 WHERE `spID` = 5');

$t->check('a request for two nodes', [2, 5] === SyncNow::request(5, [5, 2, 5], 'tools', $seen(5), 'tom'));
$row = $raw(5, 2);
$t->check(
    'its row has the source, the path, the state and the user',
    1 === (int)$row['snSourceID'] && 'tools' === $row['snPath'] && 'waiting' === $row['snState']
        && 'tom' === $row['snBy'] && null === $row['snEnded']
);
$t->check('all rows of one request have one time', $row['snTime'] === $raw(5, 5)['snTime'] && 2 === $count());
$t->check('a request for an item with Replicate off', [2] === SyncNow::request(6, [2], 'manual', $seen(6), 'tom'));

// An active row stays as it is; the others of the request are new.
$pdo->exec("UPDATE `syncNow` SET `snState` = 'copying', `snTime` = NOW() - INTERVAL 1 MINUTE WHERE `snItemID` = 5 AND `snNodeID` = 2");
$before = $raw(5, 2);
$t->check('a second request for an active node is not a new one', [3] === SyncNow::request(5, [2, 3], 'tools', $seen(5), 'ann'));
$t->check('the active row did not change', $before === $raw(5, 2) && 'ann' === $raw(5, 3)['snBy']);
// One transaction: the write of the second row fails, so the first is not there.
$pdo->exec('DELETE FROM `syncNow`');
$pdo->exec(
    'CREATE TRIGGER `snFail` BEFORE INSERT ON `syncNow` FOR EACH ROW'
    . " BEGIN IF NEW.snNodeID = 3 THEN SIGNAL SQLSTATE '45000'; END IF; END"
);
$threw = false;
try {
    SyncNow::request(5, [2, 3], 'tools', $seen(5), 'tom');
} catch (\Throwable $e) {
    $threw = !$e instanceof \InvalidArgumentException;
}
$pdo->exec('DROP TRIGGER `snFail`');
$t->check('an error in the second row: no row is written', $threw && 0 === $count());

// Some processes ask for one node at the same moment. No FOG_TEST_SERIAL
// marker: one of them is new, whatever the order and the load.
$workers = $pipes = [];
$start = microtime(true) + 1.5;
for ($i = 0; $i < 4; $i++) {
    $workers[$i] = proc_open(
        [PHP_BINARY, __DIR__ . '/fixtures/sync-now-request-worker.php', '5', '2', '1', 'tools', (string)$start],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes[$i]
    );
}
$answers = [];
foreach ($workers as $i => $worker) {
    $said = stream_get_contents($pipes[$i][1]);
    $answers[] = $said ?: stream_get_contents($pipes[$i][2]);
    proc_close($worker);
}
sort($answers);
$t->check('four requests at one moment: one of them is new: ' . implode(' ', $answers), ['[2]', '[]', '[]', '[]'] === $answers && 1 === $count());

// ---- take() ------------------------------------------------------------------
$pdo->exec('DELETE FROM `syncNow`');
SyncNow::request(5, [2, 3], 'tools', $seen(5), 'tom');
SyncNow::request(5, [7], 'tools', $seen(5), 'tom');
$pdo->exec('UPDATE `syncNow` SET `snSeen` = NOW() - INTERVAL 1 HOUR');
$t->check('no source: no row', [] === SyncNow::take([]) && [] === SyncNow::take([0, -1]));
$rows = SyncNow::take([1]);
$t->check('a source gets its own rows only', [2, 3] === array_column($rows, 'node'));
$t->check(
    'a row says what to copy, from where and to whom',
    [
        'item' => 5, 'itemName' => 'tools', 'node' => 2, 'name' => 'node2', 'source' => 1, 'group' => 1,
        'master' => false, 'state' => 'waiting', 'message' => '', 'enabled' => true, 'external' => false, 'hold' => false
    ] === array_diff_key($rows[0], ['id' => 1, 'time' => 1, 'age' => 1])
);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsExternal` = 1 WHERE `ngmID` = 2');
$t->check('it says that the target is external', [true, false] === array_column(SyncNow::take([1]), 'external'));
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsExternal` = 0 WHERE `ngmID` = 2');
$pdo->exec("UPDATE `syncNow` SET `snState` = 'checking', `snMessage` = 'waits', `snTime` = `snTime` - INTERVAL 2 HOUR WHERE `snNodeID` = 2");
$rows = SyncNow::take([1]);
$t->check(
    'it has the last message, and the seconds since the request',
    'waits' === $rows[0]['message'] && $rows[0]['age'] >= 7200 && $rows[0]['age'] < 7260 && $rows[1]['age'] < 60
);
$t->check(
    'take() is a sign of life for these rows only',
    2 === $count('`snSeen` > NOW() - INTERVAL 1 MINUTE') && 1 === $count('`snSeen` < NOW() - INTERVAL 30 MINUTE')
);
$t->check('a source with no request gets nothing', [] === SyncNow::take([4]));
$t->check('two master records of one machine', [2, 3, 7] === array_column(SyncNow::take([1, 6]), 'node'));

/** What take() makes of a new request after a change: [state, message, how many rows it returned]. */
$after = static function (string $change, string $undo, string $state = 'waiting', int $node = 2, int $source = 1) use ($pdo, $raw, $seen): array {
    $pdo->exec('DELETE FROM `syncNow`');
    SyncNow::request(5, [$node], 'tools', $seen(5), 'tom');
    $pdo->exec("UPDATE `syncNow` SET `snState` = '$state'");
    $pdo->exec($change);
    $taken = count(SyncNow::take([$source]));
    $row = $raw(5, $node);
    $pdo->exec($undo);
    return [$row['snState'], $row['snMessage'], $taken];
};
$node2 = 'UPDATE `nfsGroupMembers` SET %s WHERE `ngmID` = 2';
$item5 = 'UPDATE `syncPaths` SET %s WHERE `spID` = 5';
foreach (['waiting', 'checking', 'copying'] as $state) {
    $t->check(
        "the path of the item changed, $state: failed",
        ['failed', 'The path of the sync item changed.', 0] === $after(sprintf($item5, "`spPath` = 'new'"), sprintf($item5, "`spPath` = 'tools'"), $state)
    );
    $t->check(
        "the target was disabled, $state: failed",
        ['failed', 'The node is disabled.', 0] === $after(sprintf($node2, "`ngmIsEnabled` = '0'"), sprintf($node2, "`ngmIsEnabled` = '1'"), $state)
    );
    $t->check(
        "the target moved to another group, $state: failed",
        ['failed', 'The node gets the files from another storage node now.', 0]
            === $after(sprintf($node2, '`ngmGroupID` = 2'), sprintf($node2, '`ngmGroupID` = 1'), $state)
    );
    $t->check(
        "the master changed, $state: failed",
        ['failed', 'The node gets the files from another storage node now.', 0] === $after(
            "UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = IF(`ngmID` = 3, '1', '0') WHERE `ngmID` IN (1, 3)",
            "UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = IF(`ngmID` = 1, '1', '0') WHERE `ngmID` IN (1, 3)",
            $state
        )
    );
    $t->check(
        "the item was renamed, $state: nothing changes",
        [$state, '', 1] === $after(sprintf($item5, "`spName` = 'other'"), sprintf($item5, "`spName` = 'tools'"), $state)
    );
    $t->check(
        "Replicate was turned off, $state: nothing changes",
        [$state, '', 1] === $after(sprintf($item5, '`spToReplicate` = 0'), sprintf($item5, '`spToReplicate` = 1'), $state)
    );
}
$off = sprintf($item5, '`spIsEnabled` = 0');
$on = sprintf($item5, '`spIsEnabled` = 1');
$t->check('the item was disabled, waiting: failed', ['failed', 'The sync item is disabled.', 0] === $after($off, $on));
$t->check('the item was disabled, copying: it goes on', ['copying', '', 1] === $after($off, $on, 'copying'));
$t->check(
    'another node of the target group is no reason to stop the copy to its master',
    ['copying', '', 1] === $after(
        "UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 5",
        "UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 5",
        'copying',
        4
    )
);

// Order: node 4 is the source of node 5, and gets the files from node 1.
$order = static function (string $first, string $time = '`snTime`') use ($pdo, $raw, $seen): array {
    $pdo->exec('DELETE FROM `syncNow`');
    SyncNow::request(5, [4, 5], 'tools', $seen(5), 'tom');
    $pdo->exec("UPDATE `syncNow` SET `snState` = '$first', `snTime` = $time WHERE `snNodeID` = 4");
    $hold = array_column(SyncNow::take([4]), 'hold', 'node');
    return [$hold, $raw(5, 5)['snState'], $raw(5, 5)['snMessage']];
};
$t->check('the master of a group is an active target: its member waits', [[5 => true], 'waiting', ''] === $order('copying'));
$t->check('the master is done: the member goes on', [[5 => false], 'waiting', ''] === $order('done'));
$t->check('the master failed: the member fails', [[], 'failed', 'The source node did not get the files.'] === $order('failed'));
$t->check(
    'the master failed in an older request: the member goes on',
    [[5 => false], 'waiting', ''] === $order('failed', '`snTime` - INTERVAL 1 MINUTE, `snSeen` = `snTime`')
);
$pdo->exec('DELETE FROM `syncNow`');
SyncNow::request(5, [4], 'tools', $seen(5), 'tom');
$pdo->exec("UPDATE `syncNow` SET `snState` = 'copying', `snTime` = `snTime` - INTERVAL 1 MINUTE, `snSeen` = `snTime`");
SyncNow::request(5, [4, 5], 'tools', $seen(5), 'tom');
SyncNow::report((int)$raw(5, 4)['snID'], [1], 'failed', 'x');
$t->check(
    'the master had an active row already, and it failed after the request: the member fails',
    [] === SyncNow::take([4]) && 'The source node did not get the files.' === $raw(5, 5)['snMessage']
);
$order('waiting');
$master = SyncNow::take([1]);
$t->check('the copy to the master of another group is marked', 1 === count($master) && true === $master[0]['master'] && false === $master[0]['hold']);

/** The rows that some sources get, after a request for some nodes: [nodeID => hold]. */
$holds = static function (int $item, array $nodes, array $sources) use ($pdo, $seen): array {
    $pdo->exec('DELETE FROM `syncNow`');
    SyncNow::request($item, $nodes, 5 === $item ? 'tools' : 'manual', $seen($item), 'tom');
    return array_column(SyncNow::take($sources), 'hold', 'node');
};
// Node 18 is a second record of node 1, in the group of node 4.
nodeReportRigNode($pdo, 18, 2, false, '10.0.0.1');
$holds(5, [18], []);
SyncNow::request(5, [4], 'tools', $seen(5), 'tom');
$t->check(
    'an older request for the place of the first source: the first source waits for nothing',
    [18 => true, 4 => false] === array_column(SyncNow::take([1, 4]), 'hold', 'node')
);
// Another record of node 4 has the result of an older request.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmGroupID` = 1, `ngmHostname` = '10.0.0.4' WHERE `ngmID` = 18");
$old = 'INSERT INTO `syncNow` (`snItemID`, `snNodeID`, `snSourceID`, `snPath`, `snState`, `snBy`, `snTime`, `snSeen`)'
    . " VALUES (5, 18, 1, 'tools', 'done', 'tom', NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY)";
foreach (['before', 'after'] as $when) {
    foreach (['copying' => [[5 => true], 'waiting'], 'failed' => [[], 'failed']] as $first => $want) {
        $pdo->exec('DELETE FROM `syncNow`');
        'before' === $when && $pdo->exec($old);
        SyncNow::request(5, [4, 5], 'tools', $seen(5), 'tom');
        'after' === $when && $pdo->exec($old);
        $pdo->exec("UPDATE `syncNow` SET `snState` = '$first' WHERE `snNodeID` = 4");
        $t->check(
            "an old row of the same place, written $when it, does not hide a master that is $first",
            $want === [array_column(SyncNow::take([4]), 'hold', 'node'), $raw(5, 5)['snState']]
        );
    }
}
// Two machines are each the master of a group, and a member in the other one.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmGroupID` = 3 WHERE `ngmID` = 18");
nodeReportRigNode($pdo, 19, 2, false, '10.0.0.6');
$t->check('two rows that wait for each other: the one with the lower ID goes first', [18 => false, 19 => true] === $holds(6, [18, 19], [4, 6]));
$t->check('a row that waits for one of them waits too', [7 => true, 18 => false, 19 => true] === $holds(6, [7, 18, 19], [4, 6]));
SyncNow::report((int)$raw(6, 18)['snID'], [6], 'done');
$t->check('it is done: the other one goes on', [7 => true, 19 => false] === array_column(SyncNow::take([4, 6]), 'hold', 'node'));
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` IN (18, 19)');

// ---- report() ----------------------------------------------------------------
$pdo->exec('DELETE FROM `syncNow`');
$pdo->exec('DELETE FROM `auditLog`');
SyncNow::request(5, [2, 3], 'tools', $seen(5), 'tom');
$id = (int)$raw(5, 2)['snID'];
/** The state and the message of the row of node 2. */
$now = static function () use ($raw): array {
    return [$raw(5, 2)['snState'], $raw(5, 2)['snMessage']];
};
$t->check('a report of another source: nothing', false === SyncNow::report($id, [4], 'done') && ['waiting', ''] === $now());
$t->check('a report of no source: nothing', false === SyncNow::report($id, [], 'done') && ['waiting', ''] === $now());
$t->check('a state that does not exist: nothing', false === SyncNow::report($id, [1], 'happy') && ['waiting', ''] === $now());
$t->check('a row that does not exist: nothing', false === SyncNow::report(99999, [1], 'done'));
$t->check('a report changes the state and the message', true === SyncNow::report($id, [1], 'checking', 'looking') && ['checking', 'looking'] === $now());
$t->check('a step writes no audit row', [] === $audits() && null === $raw(5, 2)['snEnded']);
$t->check('a result', true === SyncNow::report($id, [1], 'done') && ['done', ''] === $now() && null !== $raw(5, 2)['snEnded']);
$t->check('an ended row takes no other report', false === SyncNow::report($id, [1], 'failed', 'late') && ['done', ''] === $now());
SyncNow::report((int)$raw(5, 3)['snID'], [1], 'failed', "bad \xff bytes \u{1F600} " . str_repeat('x', 2000));
$t->check(
    'a message of any bytes is stored, cut to the column',
    'failed' === $raw(5, 3)['snState'] && 1024 === mb_strlen($raw(5, 3)['snMessage'], 'UTF-8')
);
$log = $audits();
$t->check('each result writes one audit row', 2 === count($log));
$t->check(
    'the audit row names the item, the node, the result, the actor and the source',
    'syncpath' === $log[0]['alSubjectType'] && 5 === (int)$log[0]['alSubjectID'] && 'tools' === $log[0]['alSubjectLabel']
        && 'Sync now to node node2: done.' === $log[0]['alText'] && Audit::MACHINE_ACTOR === $log[0]['alCreatedBy']
        && Audit::SOURCE_REPLICATOR === $log[0]['alAuthSource'] && Audit::ALLOWED === $log[0]['alOutcome']
        && Audit::FAILED === $log[1]['alOutcome']
);
$t->check(
    'a node that ended can start again',
    [2, 3] === SyncNow::request(5, [2, 3], 'tools', $seen(5), 'ann') && ['waiting', ''] === $now() && null === $raw(5, 2)['snEnded']
);

// ---- 24 hours ----------------------------------------------------------------
$pdo->exec("UPDATE `syncNow` SET `snState` = 'copying', `snSeen` = NOW() - INTERVAL 23 HOUR WHERE `snNodeID` = 2");
$pdo->exec("UPDATE `syncNow` SET `snState` = 'copying', `snSeen` = NOW() - INTERVAL 25 HOUR WHERE `snNodeID` = 3");
$states = SyncNow::states(5);
$t->check('no sign for 23 hours: still active', ['copying', true] === [$states[2]['state'], $states[2]['active']]);
$t->check(
    'no sign for 25 hours: it counts as failed',
    ['failed', 'The sync service of node1 did not answer for 24 hours.', false] === [$states[3]['state'], $states[3]['message'], $states[3]['active']]
);
$limited = SyncNow::states(5, [3]);
$t->check(
    'for a user who sees only node 3: no row of node 2, and no name of the source',
    [3] === array_keys($limited) && 0 === $limited[3]['source'] && false === strpos((string)json_encode($limited), 'node1')
);
$t->check('the read changed nothing', 'copying' === $raw(5, 3)['snState']);
$t->check('no service takes such a row', [2] === array_column(SyncNow::take([1]), 'node'));
$t->check('and no report changes it', false === SyncNow::report((int)$raw(5, 3)['snID'], [1], 'done') && 'copying' === $raw(5, 3)['snState']);
$pdo->exec("UPDATE `syncNow` SET `snState` = 'checking' WHERE `snNodeID` = 3");
$t->check('and no node hashes for it', [] === SyncNow::due([3]));
$t->check('a new request takes its place', [3] === SyncNow::request(5, [2, 3], 'tools', $seen(5), 'ann') && 'waiting' === $raw(5, 3)['snState']);

// ---- due() and folders() -----------------------------------------------------
$pdo->exec('DELETE FROM `syncNow`');
SyncNow::request(5, [2, 3], 'tools', $seen(5), 'tom');
SyncNow::request(6, [2], 'manual', $seen(6), 'tom');
$t->check('no row waits for a full hash', [] === SyncNow::due([2, 3]) && [] === SyncNow::due([]));
$pdo->exec("UPDATE `syncNow` SET `snState` = 'checking' WHERE `snNodeID` = 2 AND `snItemID` = 6");
$t->check('the folder of a row in checking', [['item' => 6, 'path' => 'manual']] === SyncNow::due([2, 3]));
$t->check('not for a node with no such row', [] === SyncNow::due([3]));
$pdo->exec("UPDATE `syncNow` SET `snState` = 'done'");
$t->check(
    'every item that has a row for the node',
    [['item' => 5, 'path' => 'tools'], ['item' => 6, 'path' => 'manual']] === SyncNow::folders([2]) && [] === SyncNow::folders([4])
);

// ---- the full hashes on the target node --------------------------------------
$root = (string)tempnam(sys_get_temp_dir(), 'fog-syncnow-');
unlink($root);
foreach (['tools', 'manual'] as $folder) {
    mkdir("$root/$folder", 0700, true);
    file_put_contents("$root/$folder/file.bin", $folder);
    touch("$root/$folder/file.bin", time() - 7200);
}
register_shutdown_function(static function () use ($root): void {
    foreach (['tools', 'manual'] as $folder) {
        @unlink("$root/$folder/file.bin");
        @rmdir("$root/$folder");
    }
    @rmdir($root);
});
SyncNowVerify::$nodes = [(object)[
    'id' => 2, 'name' => 'node2', 'storagegroupID' => 1, 'isMaster' => false,
    'path' => $root, 'ftppath' => $root, 'snapinpath' => $root
]];
$verification = static function (string $on): void {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'IMAGEVERIFYGLOBALENABLED' => ['value' => $on, 'ts' => time()],
        'IMAGEVERIFYSCHEDULE' => ['value' => '', 'ts' => time()],
        'IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()],
        'IMAGEVERIFYSLEEPTIME' => ['value' => '3600', 'ts' => time()]
    ]);
};
/** The folders whose file has a full hash of node 2. */
$hashed = static function () use ($pdo): array {
    $rows = $pdo->query('SELECT `fhPath`, `fhSha256` FROM `fileHashes` WHERE `fhNodeID` = 2 ORDER BY `fhPath`');
    $out = [];
    foreach ($rows->fetchAll(\PDO::FETCH_KEY_PAIR) as $file => $sha) {
        $folder = basename(dirname($file));
        $out[] = $sha === hash('sha256', $folder) ? $folder : "$file: another hash";
    }
    return $out;
};
$checking = static function (string $where) use ($pdo): void {
    $pdo->exec("UPDATE `syncNow` SET `snState` = IF($where, 'checking', 'done'), `snSeen` = NOW()");
    $pdo->exec('DELETE FROM `fileHashes`');
};
$verification('1');
$checking('0');
SyncNowVerify::look();
$t->check('a look with no row in checking hashes no sync file', [] === $hashed());
$checking('`snItemID` = 6 AND `snNodeID` = 2');
SyncNowVerify::look();
$t->check('a look hashes the item of the row in checking, also with Replicate off', ['manual'] === $hashed());
$verification('0');
$checking('`snItemID` = 6 AND `snNodeID` = 2');
SyncNowVerify::look();
$t->check('image verification is off: nothing is hashed', [] === $hashed());
$verification('1');
$checking('0');
$looks = SyncNowVerify::$deployLooks;
$t->check('a Sync now hash looks for a waiting deploy after a file', $looks > 0);
SyncNowVerify::fullPass();
$t->check('the item hashes of a full pass do so too', SyncNowVerify::$deployLooks > $looks);
$t->check('the full pass hashes an item with Replicate off that has a row for the node', ['manual', 'tools'] === $hashed());
$checking('0');
$pdo->exec('DELETE FROM `syncNow` WHERE `snItemID` = 6');
SyncNowVerify::fullPass();
$t->check('and leaves it out when it has none', ['tools'] === $hashed());

// On a storage node the main server names the folders.
SyncNow::request(6, [2], 'manual', $seen(6), 'tom');
$checking('`snItemID` = 6');
$client = new SyncNowClient([]);
NodeWrites::useForTest($client, true);
$sent = static function (string $op) use ($client): array {
    return array_values(array_filter($client->ops, static function (array $one) use ($op): bool {
        return $op === $one['op'];
    }));
};
SyncNowVerify::look();
$t->check('a storage node asks what to hash for its own record', [['op' => 'syncNow', 'kind' => 'due', 'nodes' => [2]]] === $sent('syncNow'));
$t->check(
    'and sends the hash at once',
    1 === count($sent('hashStore')) && false !== strpos((string)json_encode($sent('hashStore')), hash('sha256', 'manual'))
);
$client->ops = [];
$client->up = false;
SyncNowVerify::look();
$t->check('no answer: it hashes nothing', [] === $sent('hashStore'));
NodeWrites::useForTest(null, false);

// ---- the foreign keys --------------------------------------------------------
$pdo->exec('DELETE FROM `syncNow`');
SyncNow::request(5, [2, 3, 5], 'tools', $seen(5), 'tom');
SyncNow::request(6, [3], 'manual', $seen(6), 'tom');
$t->check('four rows before the deletes', 4 === $count());
$pdo->exec('DELETE FROM `syncPaths` WHERE `spID` = 6');
$t->check('a deleted item takes its rows with it', 0 === $count('`snItemID` = 6') && 3 === $count());
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3');
$t->check('a deleted target takes its row with it', 0 === $count('`snNodeID` = 3') && 2 === $count());
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 4');
$gone = SyncNow::states(5)[5];
$t->check(
    'a deleted source node: the row counts as failed',
    null === $raw(5, 5)['snSourceID']
        && ['failed', 'The source node does not exist any more.', false] === [$gone['state'], $gone['message'], $gone['active']]
);

$t->finish();
