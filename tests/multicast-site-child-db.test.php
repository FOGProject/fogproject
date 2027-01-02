<?php
/**
 * MulticastSession::childFor() and moveTask() on a real database (#2892, S2).
 *
 * The site child is made under a GET_LOCK and a unique key on
 * (msParentID, msNodeID), and a task moves with one conditional UPDATE. A fake
 * database only repeats the code's own assumption about both, so this runs
 * them against MariaDB:
 *  - childFor() makes a child once for a (parent, node), returns the same
 *    child on a second call, and refuses at capacity without a row;
 *  - the child copies the parent: image, log path, maxwait, family, and takes
 *    its own port and the node's group;
 *  - moveTask() moves the association row and the task's lasting link, is
 *    idempotent, and refuses a task that already sits in another child;
 *  - TWO CLIENTS AT ONCE: four processes (two for each of two site nodes) call
 *    childFor() on one parent at the same instant, each on its own database
 *    connection. One child is made for each node, both processes of a node
 *    get the same child, and the two children hold different ports.
 *
 * FOG_TEST_SERIAL: races four workers at one instant and holds GET_LOCK
 * (the multicast port lock), so a neighbor's CPU load could skew the race.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php; the workers join it.
 *
 * Usage: php tests/multicast-site-child-db.test.php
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
    echo "SKIP multicast site child: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

use FOG\Items\MulticastSession;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;

/**
 * A Unix time as a session writer stores it: niceDate()'s storage zone, not
 * PHP's date.timezone. A PHP-zone write read back in the storage zone puts
 * the session hours off, and its window looks closed (or not yet open)
 * anywhere but UTC.
 *
 * @param int $ts The Unix time.
 *
 * @return string
 */
function storeTime(int $ts): string
{
    return (new \DateTime('@' . $ts))
        ->setTimezone(\FOG\Base\FOGBase::storageTimeZone())
        ->format('Y-m-d H:i:s');
}

/**
 * The site node and group objects childFor() takes, with no database row.
 *
 * @param int $nodeID  The node id.
 * @param int $groupID The group id.
 *
 * @return array [StorageNode, StorageGroup]
 */
function childNodeAndGroup(int $nodeID, int $groupID): array
{
    // Built from an array, which loads nothing: PHPStan reads tests/ as one
    // program and sees a test stand-in of StorageGroup that has no set().
    $node = new StorageNode();
    $node->set('id', $nodeID);
    $node->set('name', 'N' . $nodeID);
    $node->set('interface', 'eth' . $nodeID);
    return [$node, new StorageGroup(['id' => $groupID])];
}

// A worker: one client of a site, booting at the instant the parent names.
if ('worker' === ($argv[1] ?? '')) {
    list(, , $dbName, $parentID, $nodeID, $startAt) = $argv;
    FogTestHarness::boot('multicast-site-child-db-worker');
    $pdo = namedDbOpen();
    namedUseDatabase($pdo, $dbName);
    $parent = new MulticastSession((int)$parentID);
    list($node, $group) = childNodeAndGroup((int)$nodeID, 2);
    // Connected and loaded; wait for the shared start so the calls collide.
    while (microtime(true) < (float)$startAt) {
        usleep(200);
    }
    $child = MulticastSession::childFor($parent, $node, $group);
    echo json_encode(['child' => $child ? (int)$child->get('id') : null]), "\n";
    FogTestHarness::verdict(0);
}

// A second kind of worker: an admin-created session, which picks a port and
// saves its row under the port lock. The pause between the pick and the save
// is what the lock has to cover.
if ('allocworker' === ($argv[1] ?? '')) {
    list(, , $dbName, $name, $startAt) = $argv;
    FogTestHarness::boot('multicast-site-child-db-allocworker');
    $pdo = namedDbOpen();
    namedUseDatabase($pdo, $dbName);
    while (microtime(true) < (float)$startAt) {
        usleep(200);
    }
    $port = MulticastSession::withPortLock(
        static function () use ($pdo, $name) {
            $port = MulticastSession::allocatePort();
            usleep(400000);
            $pdo->prepare(
                'INSERT INTO `multicastSessions` (`msName`, `msBasePort`, `msState`) '
                . 'VALUES (?, ?, 1)'
            )->execute([$name, $port]);
            return $port;
        }
    );
    echo json_encode(['port' => $port]), "\n";
    FogTestHarness::verdict(0);
}

FogTestHarness::boot('multicast-site-child-db');
$pdo = namedDbOpen();
// A setting changed below must be read again at once, not after the cache TTL.
\FOG\Base\FOGBase::$settingsCacheTTL = 0;
$t = new FogChecks();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();

// The tables the model reads: the session with its joins, the association,
// the task link and the settings.
$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingID` int AUTO_INCREMENT PRIMARY KEY, '
    . '`settingKey` varchar(255) NOT NULL, `settingValue` text, '
    . "`settingName` varchar(255) DEFAULT '', `settingDesc` text, "
    . "`settingCategory` varchar(255) DEFAULT '', `settingActive` int DEFAULT 1, "
    . 'UNIQUE KEY `k` (`settingKey`))'
);
$setting = static function (string $key, string $value) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?) '
        . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
    )->execute([$key, $value]);
};
$setting('FOG_UDPCAST_STARTINGPORT', '63100');
$setting('FOG_MULTICAST_PORT_OVERRIDE', '');
$setting('FOG_UDPCAST_MAXWAIT', '10');
$setting('FOG_MULTICAST_MAX_SESSIONS', '0');
$joins = [
    'images' => '`imageID` int PRIMARY KEY, `imageOSID` int, `imagePartitionTypeID` int, '
        . '`imageTypeID` int, `imageArchID` int',
    'os' => '`osID` int PRIMARY KEY',
    'imagePartitionTypes' => '`imagePartitionTypeID` int PRIMARY KEY',
    'imageTypes' => '`imageTypeID` int PRIMARY KEY',
    'architectures' => '`archID` int PRIMARY KEY',
    'taskStates' => '`tsID` int PRIMARY KEY',
    'hookEvents' => '`heID` int AUTO_INCREMENT PRIMARY KEY, `heName` varchar(255), UNIQUE KEY `n` (`heName`)',
];
foreach ($joins as $table => $columns) {
    $pdo->exec("CREATE TABLE `$table` ($columns)");
}
$pdo->exec(
    'CREATE TABLE `multicastSessions` ('
    . '`msID` int AUTO_INCREMENT PRIMARY KEY, `msName` varchar(250) NOT NULL, '
    . '`msBasePort` int, `msLogPath` varchar(250), `msImage` int, '
    . '`msClients` int DEFAULT 0, `msSessClients` int DEFAULT 0, '
    . "`msInterface` varchar(250) NOT NULL DEFAULT '', `msStartDateTime` datetime NULL, "
    . '`msPercent` int DEFAULT 0, `msState` int, `msCompleteDateTime` datetime NULL, '
    . '`msIsDD` int DEFAULT 0, `msNFSGroupID` int, `msShutdown` int DEFAULT 0, '
    . '`msMaxwait` int DEFAULT 0, `msSenderPID` int DEFAULT 0, `msSenderNode` int NULL, '
    . '`msNodeID` int NULL, `msParentID` int NULL, `msSenderStart` datetime NULL, '
    . "`msAnon5` varchar(10) DEFAULT '', `msTransferStart` datetime NULL, "
    . '`msFamily` int DEFAULT 0, `msPredictedSecs` int NULL, `msArchiveGeneration` int NULL, '
    . 'UNIQUE KEY `uq_multicastSessions_parent_node` (`msParentID`, `msNodeID`)'
    . ') ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `multicastSessionsAssoc` ('
    . '`msaID` int AUTO_INCREMENT PRIMARY KEY, `msID` int NOT NULL, `tID` int NOT NULL)'
);
$pdo->exec(
    'CREATE TABLE `tasks` (`taskID` int PRIMARY KEY, `taskMulticastSessionID` int NULL)'
);

/**
 * A parent session with four tasks in it.
 *
 * @param int $id The session id.
 *
 * @return void
 */
$makeParent = static function (int $id) use ($pdo): void {
    $pdo->prepare(
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msLogPath`, '
        . '`msImage`, `msState`, `msStartDateTime`, `msNFSGroupID`, `msMaxwait`, `msFamily`, '
        . '`msShutdown`) VALUES (?, ?, 63100, ?, 5, 1, ?, 1, 600, 4, 1)'
    )->execute([$id, 'lab' . $id, 'win11', storeTime(time())]);
    for ($i = 1; $i <= 4; $i++) {
        $task = $id * 100 + $i;
        $pdo->exec("INSERT INTO `tasks` VALUES ($task, $id)");
        $pdo->exec("INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES ($id, $task)");
    }
};
$childRows = static function (int $parentID) use ($pdo): array {
    return $pdo->query(
        "SELECT `msID`, `msNodeID`, `msBasePort`, `msNFSGroupID` FROM `multicastSessions` "
        . "WHERE `msParentID` = $parentID ORDER BY `msNodeID`"
    )->fetchAll(\PDO::FETCH_ASSOC);
};

$makeParent(1);
$parent = new MulticastSession(1);
$t->check('the parent session loads and its window is open', $parent->isValid() && $parent->windowIsOpen());

// --- a child is made once for a (parent, node) -----------------------------
list($node7, $group2) = childNodeAndGroup(7, 2);
ob_start();
$child = MulticastSession::childFor($parent, $node7, $group2);
ob_end_clean();
$t->check('childFor() makes a child', null !== $child && (int)$child->get('id') > 1);
$rows = $childRows(1);
$t->check('one child row exists, for node 7', 1 === count($rows) && '7' === (string)$rows[0]['msNodeID']);
$t->check('it sits in the node\'s group', '2' === (string)$rows[0]['msNFSGroupID']);
$t->check('it has its own port, not the parent\'s', '63100' !== (string)$rows[0]['msBasePort']);
$copy = $pdo->query(
    'SELECT * FROM `multicastSessions` WHERE `msParentID` = 1'
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'it copies the image, log path, maxwait, family and shutdown of the parent',
    '5' === (string)$copy['msImage'] && 'win11' === $copy['msLogPath']
    && '600' === (string)$copy['msMaxwait'] && '4' === (string)$copy['msFamily']
    && '1' === (string)$copy['msShutdown'] && 'lab1 - N7' === $copy['msName']
    && 'eth7' === $copy['msInterface']
);
$t->check('and starts queued, with no sender node', '1' === (string)$copy['msState'] && null === $copy['msSenderNode']);

ob_start();
$again = MulticastSession::childFor($parent, $node7, $group2);
ob_end_clean();
$t->check(
    'a second call for the node returns the same child and adds no row',
    null !== $again && null !== $child
    && (int)$again->get('id') === (int)$child->get('id')
    && 1 === count($childRows(1))
);

list($node8, $group3) = childNodeAndGroup(8, 3);
ob_start();
$other = MulticastSession::childFor($parent, $node8, $group3);
ob_end_clean();
$rows = $childRows(1);
$t->check(
    'a second node gets its own child on another port',
    null !== $other && 2 === count($rows) && $rows[0]['msBasePort'] !== $rows[1]['msBasePort']
);

// A child that has begun to transmit takes no one.
$pdo->exec('UPDATE `multicastSessions` SET `msTransferStart` = NOW() WHERE `msNodeID` = 8');
ob_start();
$late = MulticastSession::childFor($parent, $node8, $group3);
ob_end_clean();
$t->check('a child that has begun to transmit takes no one', null === $late);

// Capacity: the parent and two children are active, so a limit of 3 refuses.
$setting('FOG_MULTICAST_MAX_SESSIONS', '3');
list($node9, $group4) = childNodeAndGroup(9, 4);
ob_start();
$refused = MulticastSession::childFor($parent, $node9, $group4);
ob_end_clean();
$t->check(
    'at capacity childFor() answers null and writes no row',
    null === $refused && 2 === count($childRows(1))
);
$setting('FOG_MULTICAST_MAX_SESSIONS', '0');

// The parent's window closed: no child.
// PHP's clock in the storage zone, as the session's own start is written: the
// database clock can be in another zone.
$pdo->exec(
    "UPDATE `multicastSessions` SET `msStartDateTime` = '"
    . storeTime(time() - 3600) . "' WHERE `msID` = 1"
);
$closed = new MulticastSession(1);
ob_start();
$none = MulticastSession::childFor($closed, $node9, $group4);
ob_end_clean();
$t->check('past the parent\'s window no child is made', null === $none && 2 === count($childRows(1)));
$pdo->exec(
    "UPDATE `multicastSessions` SET `msStartDateTime` = '"
    . storeTime(time()) . "' WHERE `msID` = 1"
);

// --- moveTask() ---------------------------------------------------------------
$childID = (int)$child->get('id');
$otherID = (int)$other->get('id');
$assocOf = static function (int $task) use ($pdo): array {
    return array_map(
        'intval',
        $pdo->query("SELECT `msID` FROM `multicastSessionsAssoc` WHERE `tID` = $task")
            ->fetchAll(\PDO::FETCH_COLUMN)
    );
};
$linkOf = static function (int $task) use ($pdo): int {
    return (int)$pdo->query("SELECT `taskMulticastSessionID` FROM `tasks` WHERE `taskID` = $task")
        ->fetchColumn();
};
$t->check('moveTask() moves a task into the child', true === MulticastSession::moveTask(101, 1, $childID));
$t->check(
    'the association row names the child, and there is still one row',
    [$childID] === $assocOf(101)
);
$t->check('the task\'s lasting link names the child', $childID === $linkOf(101));
$t->check(
    'a retried move changes nothing and still answers true',
    true === MulticastSession::moveTask(101, 1, $childID)
    && [$childID] === $assocOf(101) && $childID === $linkOf(101)
);
$t->check(
    'a task in one child is not moved into another',
    false === MulticastSession::moveTask(101, 1, $otherID)
    && [$childID] === $assocOf(101) && $childID === $linkOf(101)
);
$t->check(
    'a task that is in no session is not moved, and gets no link',
    false === MulticastSession::moveTask(999, 1, $childID) && 0 === $linkOf(999)
);
$t->check(
    'the other tasks of the parent stay',
    [1] === $assocOf(102) && 1 === $linkOf(102)
);

// A task that moves only into a child that is still active (A2): a child
// canceled before the move gets no task, and the task stays in the parent.
$pdo->exec(
    'UPDATE `multicastSessions` SET `msState` = ' . (int)MulticastSession::getCancelledState()
    . ' WHERE `msID` = ' . $otherID
);
$t->check(
    'a task is not moved into a canceled child, and stays in the parent',
    false === MulticastSession::moveTask(103, 1, $otherID)
    && [1] === $assocOf(103) && 1 === $linkOf(103)
);
$pdo->exec('UPDATE `multicastSessions` SET `msState` = 1 WHERE `msID` = ' . $otherID);

// A3: the second UPDATE is checked. A task whose row is gone from `tasks` has
// an association row but no link to write, so the move is undone.
$pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 777)');
$t->check(
    'a move whose task row is gone answers false and leaves the task in the parent',
    false === MulticastSession::moveTask(777, 1, $childID) && [1] === $assocOf(777)
);

// childFor() moves the task in itself, before it releases the lock (A2).
list($node31, $group5) = childNodeAndGroup(31, 5);
ob_start();
$moved = MulticastSession::childFor($parent, $node31, $group5, 104);
ob_end_clean();
$t->check(
    'childFor() with a task moves it into the new child',
    null !== $moved && [(int)$moved->get('id')] === $assocOf(104)
    && (int)$moved->get('id') === $linkOf(104)
);
ob_start();
$notMoved = MulticastSession::childFor($parent, $node31, $group5, 777);
ob_end_clean();
$t->check(
    'childFor() answers null when the task cannot move',
    null === $notMoved && [1] === $assocOf(777)
);
$pdo->exec('DELETE FROM `multicastSessionsAssoc` WHERE `tID` = 777');

// A1: with the lock bypassed, a second insert for a pair that has a child
// must return the FIRST child, unchanged: same id, same port.
$insert = new \ReflectionMethod(MulticastSession::class, '_childInsert');
$insert->setAccessible(true);
$before = $pdo->query(
    'SELECT `msID`, `msBasePort`, `msName` FROM `multicastSessions` WHERE `msID` = ' . $childID
)->fetch(\PDO::FETCH_ASSOC);
ob_start();
$dup = $insert->invoke(null, $parent, $node7, $group2, 63999);
ob_end_clean();
$after = $pdo->query(
    'SELECT `msID`, `msBasePort`, `msName` FROM `multicastSessions` WHERE `msID` = ' . $childID
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'a duplicate insert returns the first child, with its id and port unchanged',
    null !== $dup && (int)$dup->get('id') === $childID && $before === $after
    && (string)$before['msBasePort'] !== '63999'
);

// B1: the port lock is re-entrant, takes one GET_LOCK, and lets go.
$depth = MulticastSession::withPortLock(
    static function () {
        return MulticastSession::withPortLock(static function () {
            return 'inner';
        });
    }
);
$t->check('withPortLock() is re-entrant', 'inner' === $depth);
$t->check(
    'and holds no lock after it returns',
    null === $pdo->query("SELECT IS_USED_LOCK(CONCAT('fog_mc_port_', MD5(DATABASE())))")->fetchColumn()
    || false === $pdo->query("SELECT IS_USED_LOCK(CONCAT('fog_mc_port_', MD5(DATABASE())))")->fetchColumn()
);

// B1: two admin-style allocations from distinct connections, at one instant.
$startAt = microtime(true) + 3.0;
$procs = [];
foreach (['adm-a', 'adm-b'] as $name) {
    $proc = proc_open(
        [PHP_BINARY, __FILE__, 'allocworker', $dbName, $name, sprintf('%.6F', $startAt)],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        null
    );
    $procs[] = [$proc, $pipes];
}
$ports = [];
foreach ($procs as $one) {
    list($proc, $pipes) = $one;
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    foreach (explode("\n", $out) as $l) {
        if (0 === strpos($l, '{"port"')) {
            $got = json_decode($l, true);
            $ports[] = is_array($got) ? $got['port'] : null;
        }
    }
}
$t->check(
    'two allocations under the port lock, on two connections, get two ports',
    2 === count($ports) && !in_array(null, $ports, true) && $ports[0] !== $ports[1]
);

// --- two clients of one site, at the same instant ---------------------------------
$makeParent(900);
$startAt = microtime(true) + 3.0;
$procs = [];
// Two clients for each of two site nodes, read from a string so PHPStan keeps
// the shape open.
foreach (explode(',', '21,21,22,22') as $spec) {
    $spec = [(int)$spec];
    $cmd = [
        PHP_BINARY, __FILE__, 'worker', $dbName, '900', (string)$spec[0],
        sprintf('%.6F', $startAt),
    ];
    // stderr is dropped: a worker writes harness warnings, and an unread
    // pipe would block it.
    $proc = proc_open(
        $cmd,
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        null
    );
    $procs[] = [$proc, $pipes, $spec[0]];
}
$byNode = [];
foreach ($procs as $one) {
    list($proc, $pipes, $nodeID) = $one;
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $line = '';
    foreach (explode("\n", $out) as $l) {
        if (0 === strpos($l, '{"child"')) {
            $line = $l;
        }
    }
    $got = json_decode($line, true);
    $byNode[$nodeID][] = is_array($got) ? $got['child'] : 'no answer';
}
$t->check(
    'every worker answered with a child',
    2 === count($byNode[21] ?? []) && 2 === count($byNode[22] ?? [])
    && !in_array(null, $byNode[21], true) && !in_array(null, $byNode[22], true)
    && !in_array('no answer', array_merge($byNode[21], $byNode[22]), true)
);
$t->check(
    'the two clients of node 21 reached one child, and those of node 22 one',
    $byNode[21][0] === $byNode[21][1] && $byNode[22][0] === $byNode[22][1]
    && $byNode[21][0] !== $byNode[22][0]
);
$rows = $childRows(900);
$t->check(
    'exactly one child row exists for each node',
    2 === count($rows) && '21' === (string)$rows[0]['msNodeID'] && '22' === (string)$rows[1]['msNodeID']
);
$t->check(
    'the two children hold different ports, neither the parent\'s',
    2 === count($rows)
    && $rows[0]['msBasePort'] !== $rows[1]['msBasePort']
    && '63100' !== (string)$rows[0]['msBasePort'] && '63100' !== (string)$rows[1]['msBasePort']
);

$t->finish();
