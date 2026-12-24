<?php
/**
 * The start rule of a site child session (#2892, S3).
 *
 * A child's udp-sender is launched with --min-receivers for the whole family
 * (the parent's hosts and every child's), so it can never see that many
 * receivers and cannot start by itself while hosts are still on the parent.
 * MulticastTask::startIfAllConnected() therefore tells a child to go (CMD_GO,
 * opcode 2) when:
 *  - every live host of the child has arrived and connected, and
 *  - every task still on the parent has booted (taskBootIP set), or the
 *    parent's window has closed: its start plus its max wait, the same
 *    MulticastSession::windowEnd() that stops PXE boot moving hosts.
 * It runs the real method on a real database, with a real UDP socket on the
 * sender's port + 1 for the message, and a sender log the test writes.
 *
 * Also pinned: canceling an empty parent leaves its children alone, and a
 * session that is not a child keeps the rule of #2258.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/multicast-site-start-rule.test.php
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
    echo "SKIP multicast site start rule: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

/**
 * A Unix time as a session writer stores it: niceDate()'s storage zone, not
 * PHP's date.timezone.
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

use FOG\Items\MulticastSession;
use FOG\Service\MulticastTask;

FogTestHarness::boot('multicast-site-start-rule');
$pdo = namedDbOpen();
\FOG\Base\FOGBase::$settingsCacheTTL = 0;
$t = new FogChecks();

/**
 * A sender whose udpcast log is a file the test writes.
 */
class StartRuleTask extends MulticastTask
{
    public $logPath;

    public function getUDPCastLogFile()
    {
        return $this->logPath;
    }
}

$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingID` int AUTO_INCREMENT PRIMARY KEY, '
    . '`settingKey` varchar(255) NOT NULL, `settingValue` text, '
    . "`settingName` varchar(255) DEFAULT '', `settingDesc` text, "
    . "`settingCategory` varchar(255) DEFAULT '', `settingActive` int DEFAULT 1, "
    . 'UNIQUE KEY `k` (`settingKey`))'
);
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_UDPCAST_MAXWAIT', '10')");
foreach ([
    'images' => '`imageID` int PRIMARY KEY, `imageOSID` int, `imagePartitionTypeID` int, '
        . '`imageTypeID` int, `imageArchID` int',
    'os' => '`osID` int PRIMARY KEY',
    'imagePartitionTypes' => '`imagePartitionTypeID` int PRIMARY KEY',
    'imageTypes' => '`imageTypeID` int PRIMARY KEY',
    'architectures' => '`archID` int PRIMARY KEY',
    'taskStates' => '`tsID` int PRIMARY KEY',
    'hookEvents' => '`heID` int AUTO_INCREMENT PRIMARY KEY, `heName` varchar(255), UNIQUE KEY `n` (`heName`)',
] as $table => $columns) {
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
    . '`msFamily` int DEFAULT 0, `msPredictedSecs` int NULL, `msArchiveGeneration` int NULL) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `multicastSessionsAssoc` ('
    . '`msaID` int AUTO_INCREMENT PRIMARY KEY, `msID` int NOT NULL, `tID` int NOT NULL)'
);
$pdo->exec(
    'CREATE TABLE `tasks` (`taskID` int PRIMARY KEY, `taskStateID` int, '
    . "`taskName` varchar(250) NOT NULL DEFAULT '', `taskStateChangedTime` datetime NULL, "
    . "`taskBootIP` varchar(45) NOT NULL DEFAULT '', `taskHostID` int NULL, "
    . '`taskMulticastSessionID` int NULL)'
);

$queued = (int)MulticastSession::getQueuedState();
$checkedIn = (int)MulticastSession::getCheckedInState();
$progress = (int)MulticastSession::getProgressState();

/**
 * The world: parent 1 and its child 2 (site node 7).
 *
 * Parent tasks: 11 (host 111, queued, not booted), 12 (host 112, queued,
 * booted from 10.0.0.9). Child tasks: 21 and 22 (hosts 121, 122), in progress.
 *
 * @param string $parentStart The parent's start time.
 *
 * @return void
 */
function startWorld(string $parentStart): void
{
    global $pdo, $queued, $progress;
    foreach (['multicastSessions', 'multicastSessionsAssoc', 'tasks'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $session = $pdo->prepare(
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msLogPath`, '
        . '`msImage`, `msState`, `msStartDateTime`, `msNFSGroupID`, `msMaxwait`, '
        . '`msNodeID`, `msParentID`) VALUES (?, ?, ?, ?, 5, ?, ?, 1, 600, ?, ?)'
    );
    $session->execute([1, 'parent', 63100, 'img', $queued, $parentStart, null, null]);
    $session->execute([2, 'child', 63102, 'img', $queued, storeTime(time()), 7, 1]);
    $task = $pdo->prepare(
        'INSERT INTO `tasks` (`taskID`, `taskStateID`, `taskBootIP`, `taskHostID`, '
        . '`taskMulticastSessionID`) VALUES (?, ?, ?, ?, ?)'
    );
    $assoc = $pdo->prepare('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (?, ?)');
    foreach ([
        [11, $queued, '', 111, 1, 1],
        [12, $queued, '10.0.0.9', 112, 1, 1],
        [21, $progress, '10.0.5.1', 121, 2, 2],
        [22, $progress, '10.0.5.2', 122, 2, 2],
    ] as $row) {
        $task->execute([$row[0], $row[1], $row[2], $row[3], $row[4]]);
        $assoc->execute([$row[5], $row[0]]);
    }
}

/**
 * Runs startIfAllConnected() on the child (session 2) and reads the wire.
 *
 * @param int $connections How many receivers the sender's log shows.
 * @param int $session     The session id to run for (2 is the child).
 *
 * @return array [returned, bytes the sender's port received]
 */
function childGo(int $connections, int $session = 2, int $expected = 4): array
{
    // The code under test sends CMD_GO to the sender's port + 1. So the
    // receiver binds port 0, and the task is given the port just below the
    // one the kernel chose.
    $recv = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
    if (false === $recv) {
        fwrite(STDERR, "cannot bind a UDP receiver: $errstr\n");
        exit(1);
    }
    $bound = (string)stream_socket_get_name($recv, false);
    $port = (int)substr($bound, strrpos($bound, ':') + 1) - 1;
    stream_set_blocking($recv, false);
    $log = tempnam(sys_get_temp_dir(), 'mcrule');
    $text = "Udp-sender 20250223\nUDP sender for img at 127.0.0.1 on lo\n";
    for ($i = 0; $i < $connections; $i++) {
        $text .= "New connection from 10.20.0.$i  (#$i) 00000009\n";
    }
    file_put_contents($log, $text);
    // The family's four live hosts: that is what --min-receivers was.
    $task = new StartRuleTask($session, 'child', $port, 'img', 'lo', 4, 1, 50, false, [21, 22]);
    $task->logPath = $log;
    ob_start();
    $ret = $task->startIfAllConnected($expected, [21, 22], '127.0.0.1');
    ob_end_clean();
    usleep(100000);
    $got = (string)@fread($recv, 64);
    fclose($recv);
    unlink($log);
    return [$ret, $got];
}
$go = pack('nn', 2, 0);

// The parent started a minute ago: its window (10 minutes) is open.
$parentAt = time() - 60;
$parentStart = storeTime($parentAt);
startWorld($parentStart);
$t->check(
    'the fixture child is a child of the parent',
    1 === (int)(new MulticastSession(2))->get('parentID')
);
$t->check(
    'the parent\'s window ends at its start plus its max wait',
    (new MulticastSession(1))->windowEnd() === $parentAt + 600
);

list($ret, $got) = childGo(2);
$t->check(
    'no CMD_GO while a task on the parent has not booted',
    false === $ret && '' === $got
);

// Host 11 boots.
$pdo->exec("UPDATE `tasks` SET `taskBootIP` = '10.0.0.8' WHERE `taskID` = 11");
list($ret, $got) = childGo(2);
$t->check(
    'CMD_GO once every task on the parent has booted and the child\'s hosts are connected',
    true === $ret && $go === $got
);
list($ret, $got) = childGo(1);
$t->check(
    'no CMD_GO while one of the child\'s own hosts has not connected',
    false === $ret && '' === $got
);

// A task on the parent that checked in has booted, whatever its address.
$pdo->exec("UPDATE `tasks` SET `taskBootIP` = '', `taskStateID` = $checkedIn WHERE `taskID` = 11");
list($ret, $got) = childGo(2);
$t->check(
    'a checked-in task on the parent counts as booted',
    true === $ret && $go === $got
);

// After the window: go without the late host.
$pdo->exec("UPDATE `tasks` SET `taskBootIP` = '', `taskStateID` = $queued WHERE `taskID` = 11");
list($ret, $got) = childGo(2);
$t->check('(control) the late host holds the child while the window is open', false === $ret);
$pdo->exec(
    "UPDATE `multicastSessions` SET `msStartDateTime` = '"
    . storeTime(time() - 3600) . "' WHERE `msID` = 1"
);
list($ret, $got) = childGo(2);
$t->check(
    'after the parent\'s window CMD_GO goes without the late host',
    true === $ret && $go === $got
);
$t->check(
    'and PXE boot moves no one by then: the same window is closed',
    false === (new MulticastSession(1))->windowIsOpen()
);

// A session that is not a child keeps its rule: it sends only when hosts were
// removed (fewer expected than launched for).
$pdo->exec(
    "UPDATE `multicastSessions` SET `msStartDateTime` = '" . storeTime(time()) . "' WHERE `msID` = 1"
);
$pdo->exec("UPDATE `tasks` SET `taskStateID` = $progress WHERE `taskID` IN (12)");
$pdo->exec("INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 13)");
list($ret) = childGo(2, 1);
$t->check(
    'a session with no parent still sends nothing when no host was removed',
    false === $ret
);
list($ret, $got) = childGo(2, 1, 2);
$t->check(
    'and still sends when two of four hosts remain and both connected (#2258)',
    true === $ret && $go === $got
);

// An empty parent: cancel() ends it and leaves its children alone.
startWorld(storeTime(time()));
$pdo->exec('DELETE FROM `multicastSessionsAssoc` WHERE `msID` = 1');
$parent = new MulticastSession(1);
$parent->cancel();
$states = $pdo->query('SELECT `msID`, `msState` FROM `multicastSessions` ORDER BY `msID`')
    ->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'canceling an empty parent cancels it',
    (int)MulticastSession::getCancelledState() === (int)$states[1]
);
$t->check(
    'and leaves its child queued, with its two hosts in it',
    $queued === (int)$states[2]
    && 2 === (int)$pdo->query('SELECT COUNT(*) FROM `multicastSessionsAssoc` WHERE `msID` = 2')->fetchColumn()
);
$t->check(
    'the child\'s family is the child\'s hosts alone once the parent is empty',
    [21, 22] === (function () {
        $ids = MulticastSession::familyTaskIDs(1);
        sort($ids);
        return $ids;
    })()
);

$t->finish();
