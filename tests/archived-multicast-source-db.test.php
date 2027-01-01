<?php
/**
 * An effective multicast session owns one verified source on its sender.
 */

use FOG\Base\FOGBase;
use FOG\Boot\BootMenuBase;
use FOG\Boot\IpxeBootMenu;
use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Managers\ImageArchiveManager;
use FOG\Service\MulticastTask;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archived multicast source: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';

$db = nodeReportRigOpen('multicast_archive');
$checks = new FogChecks();
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable($ip, $timeout = 1, $port = -1): array
    {
        return [true];
    }
});
nodeReportRigNode($db, 1, 1, true);
nodeReportRigNode($db, 2, 1, false, '10.0.0.2');
nodeReportRigImage($db, 10, 4, 1);
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', 'archived-multicast-test')");
$db->exec("UPDATE images SET imageFormat = 5, imageCompress = 3, imageOSID = 1, imageEngine = 'wim', imageWimCompress = 'fast' WHERE imageID = 10");
$db->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings)"
    . " VALUES (12, 10, 0, 2, 'archived', '{\"engine\":\"partclone\",\"format\":0,\"compress\":-1,\"osID\":null,"
    . "\"imageTypeID\":1,\"imagePartitionTypeID\":1}'), (13, 10, 1, 2, 'archived', NULL)");
$db->prepare('INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)'
    . ' VALUES (10, 0, ?, ?, ?, NOW())')->execute(['d1.partitions', 7, hash('sha256', 'fixture')]);
$db->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)"
    . " VALUES (91, 2, '/current-multicast', '/current-multicast', 0, 'ffff-0000')");
$db->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (10, 2, 91)');

$newSession = static function (string $name, int $nodeID, int $port): MulticastSession {
    return (new MulticastSession())
        ->set('name', $name)->set('stateID', 1)->set('nodeID', $nodeID)
        ->set('image', 10)->set('storagegroupID', 1)->set('port', $port)
        ->set('sessclients', 2)->set('maxwait', 300);
};
$refuses = static function (string $label, callable $call, string $expected = DeployRefused::class) use ($checks): void {
    try {
        $call();
        $checks->check($label, false);
    } catch (DeployRefused $error) {
        $checks->check($label, get_class($error) === $expected);
    }
};
$archives = new ImageArchiveManager();
$site = new StorageNode(2);
$master = new StorageNode(1);
$refuses('the master cannot claim a generation stored on the site sender', static function () use ($newSession, $master): void {
    $newSession('wrong sender', 1, 4010)->saveArchived($master, 0);
});
$refuses('an archive without a manifest refuses before creating a session', static function () use ($newSession, $site): void {
    $newSession('missing manifest', 2, 4010)->saveArchived($site, 1);
});
$checks->check('source refusal leaves no session or hold', 0 === (int)$db->query(
    'SELECT (SELECT COUNT(*) FROM multicastSessions) + (SELECT COUNT(*) FROM imageDeploySources)'
)->fetchColumn());

$first = $newSession('first session', 2, 4010);
$first->saveArchived($site, 0);
$second = $newSession('second session', 2, 4012);
$second->saveArchived($site, 0);
$first = new MulticastSession($first->get('id'));
$second = new MulticastSession($second->get('id'));
$checks->check('generation zero persists with one source per session on the site node',
    0 === $first->archiveGeneration() && 2 === (int)$first->siteNode()->get('id')
    && 2 === count($archives->deploymentSources([2])) && [] === $archives->deploymentSources([1])
    && '/images' === $db->query('SELECT idsRoot FROM imageDeploySources LIMIT 1')->fetchColumn());
$refuses('clients wait while the worker is preparing', static function () use ($first): void {
    $first->archivedSource();
}, ArchivePreparing::class);
$refuses('the master cannot start a sender for the site session', static function () use ($first): void {
    $first->archivedSource(1);
});

$db->exec("UPDATE imageDeploySources SET idsState = 'ready' WHERE idsOwnerType = 'session'");
$source = $first->archivedSource();
$checks->check('clients of one session receive the same source while another session gets its own',
    $source === $first->archivedSource(2) && $source['id'] !== $second->archivedSource(2)['id']);
$checks->check('the shared source retains historical settings and a server-derived path',
    '.chunks/fog-archived-multicast-test/deploy/' . $source['id'] === $source['path']
    && 0 === $source['settings']['format'] && -1 === $source['settings']['compress']
    && null === $source['settings']['osID']);
FOGBase::$Host = new Host();
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_PIGZ_COMP', '6'),
    ('FOG_MULTICAST_RENDEZVOUS', '10.0.0.1')");
$kernel = BootMenuBase::flattenKernelArgs(BootMenuBase::taskKernelArgs(
    (new Task())->set('typeID', TaskType::MULTICAST),
    (new TaskType())->set('id', TaskType::MULTICAST)
        ->set('name', 'Multi-Cast')->set('icon', 'share-alt')->set('kernelArgs', 'type=down mc=yes'),
    new Image(10),
    $site,
    $first,
    ''
));
$checks->check('the archived FOS handoff sends the archived path, format, compression and empty OS',
    false !== strpos($kernel, 'img=' . $source['path'])
    && false !== strpos($kernel, 'imgFormat=0') && false !== strpos($kernel, 'PIGZ_COMP=-6')
    && 1 === preg_match('/(?:^| )osid=(?: |$)/', $kernel) && false === strpos($kernel, 'osid=0'));
$checks->check('the archived multicast FOS handoff has no Current WinPE compression argument',
    false === strpos($kernel, 'wimcompress='));
$checks->check('an explicit archive session cannot split into an unbound site child',
    null === MulticastSession::childFor($first, $master, new \FOG\Items\StorageGroup(1)));

$testRoot = dirname(FOG_CACHE_DIR) . '/multicast-send';
$db->prepare("UPDATE nfsGroupMembers SET ngmRootPath = ?, ngmInterface = 'eth0' WHERE ngmID = 2")
    ->execute([$testRoot]);
$db->prepare("UPDATE imageDeploySources SET idsRoot = ? WHERE idsOwnerType = 'session'")
    ->execute([$testRoot]);
$path = $testRoot . '/' . $source['path'];
mkdir($path, 0700, true);
file_put_contents($path . '/d1.partitions', 'fixture');
$senders = MulticastTask::getAllMulticastTasks($testRoot, 2, [1]);
$checks->check('the sender lists only the Ready session with a local tree and uses its snapshot',
    1 === count($senders) && (int)$first->get('id') === (int)$senders[0]->getID()
    && $path === $senders[0]->getImagePath() && 0 === $senders[0]->getImageFormat()
    && 0 === $senders[0]->getOSID());
$checks->check('the master lists no sender for the archive held by the site node',
    empty(MulticastTask::getAllMulticastTasks($testRoot, 1, [1])));
// The copy is gone: the session waits as long as a Current one, then the list
// carries it, so the manager can end it.
rename($path, $path . '.gone');
$firstRow = (int)$first->get('id');
$started = $db->prepare("UPDATE multicastSessions SET msStartDateTime = ? WHERE msID = $firstRow");
$started->execute([FOGBase::niceDate()->format('Y-m-d H:i:s')]);
$checks->check('a session whose archived copy is missing waits before its max wait',
    empty(MulticastTask::getAllMulticastTasks($testRoot, 2, [1])));
$started->execute([FOGBase::niceDate('-1 hour')->format('Y-m-d H:i:s')]);
$late = MulticastTask::getAllMulticastTasks($testRoot, 2, [1]);
$checks->check('...and goes to the manager after it, which ends it',
    1 === count($late) && $firstRow === (int)$late[0]->getID()
    && !file_exists($late[0]->getImagePath()) && $late[0]->getSess()->mayEndWithoutImage(2));
// The manager then cancels the session, so the log must say why (#4501). A
// refusal with a cause of its own, here a broken table, gives that cause.
$startLog = dirname(FOG_CACHE_DIR) . '/multicast-start.log';
$start = static function () use ($late, $startLog): array {
    @unlink($startLog);
    FogTestHarness::setStatic('FOGService', 'log', $startLog);
    $isStarted = isset($late[0]) ? $late[0]->startTask() : null;
    FogTestHarness::setStatic('FOGService', 'log', '');
    return [$isStarted, is_file($startLog) ? (string)file_get_contents($startLog) : ''];
};
list($isStarted, $said) = $start();
$checks->check('...and never starts a sender', false === $isStarted);
$checks->check("...and the sender log says why once; got '$said'",
    1 === substr_count($said, "Session $firstRow (first session) cannot start: The archived multicast image tree is unavailable\n")
    && 1 === substr_count($said, "\n"));
$db->exec('RENAME TABLE imageDeploySources TO imageDeploySourcesGone');
list($isStarted, $said) = $start();
$db->exec('RENAME TABLE imageDeploySourcesGone TO imageDeploySources');
$checks->check("a source that the database cannot read starts no sender, and the log names the table; got '$said'",
    false === $isStarted && 1 === preg_match("/Session $firstRow \\(first session\\) cannot start: .*imageDeploySources/", $said)
    && false === strpos($said, 'SQL: '));
rename($path . '.gone', $path);
$started->execute([FOGBase::niceDate()->format('Y-m-d H:i:s')]);
$db->exec("UPDATE imageDeploySources SET idsRoot = '/images' WHERE idsOwnerType = 'session'");

$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/changed' WHERE ngmID = 2");
$refuses('a changed root refuses before the sender restarts', static function () use ($first): void {
    $first->archivedSource(2);
});
$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images' WHERE ngmID = 2");
$db->exec('UPDATE multicastSessions SET msState = 4 WHERE msID = ' . (int)$first->get('id'));
$refuses('a terminal session cannot reopen its Ready source', static function () use ($first): void {
    (new MulticastSession($first->get('id')))->archivedSource(2);
});
// udp-sender's exit completes the session while a client still reads the
// folder. The lasting link keeps the source; the association is not needed.
$firstID = (int)$first->get('id');
$secondID = (int)$second->get('id');
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (201, 'finishing', 10), (202, 'finished', 10)");
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskStateID, taskTypeID, taskStateChangedTime, taskMulticastSessionID) VALUES
    (301, 'finishing', 201, 10, 3, 8, NOW(), $firstID), (302, 'finished', 202, 10, 4, 8, NOW(), $firstID)");
$ask = static function (int $taskID, int $session) {
    return static function () use ($taskID, $session): void {
        (new MulticastSession($session))->archivedSource(null, $taskID);
    };
};
$deleteHold = static function () {
    return FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function (): ?array {
        return (new ImageArchiveManager())->openDeploymentForDelete([10], false);
    });
};
foreach ([1 => 'queued', 2 => 'checked-in', 3 => 'in-progress'] as $state => $name) {
    $db->exec("UPDATE tasks SET taskStateID = $state WHERE taskID = 301");
    $checks->check("a $name task keeps the completed session's source open",
        0 === $archives->reconcileDeploymentOwners() && $archives->deploymentSourceOpen($source['id']));
}
$db->exec("UPDATE imageDeploySources SET idsState = 'done' WHERE idsOwnerID = $secondID");
$checks->check('an image or archive delete stays refused while the client finishes', null !== $deleteHold());
$db->exec("UPDATE imageDeploySources SET idsState = 'ready' WHERE idsOwnerID = $secondID");
try {
    $got = (new MulticastSession($firstID))->archivedSource(null, 301);
    $why = '';
} catch (DeployRefused $error) {
    $got = null;
    $why = $error->getMessage();
}
$checks->check("the finishing client still gets the same folder; got '$why'", $source === $got);
$refuses('a finished task gets no folder from a completed session', $ask(302, $firstID));
$refuses('a finishing task gets no folder from another completed session', static function () use ($db, $ask, $secondID): void {
    $db->exec("UPDATE multicastSessions SET msState = 4 WHERE msID = $secondID");
    $ask(301, $secondID)();
});
$db->exec("UPDATE multicastSessions SET msState = 1 WHERE msID = $secondID");
$db->exec("UPDATE multicastSessions SET msState = 5 WHERE msID = $firstID");
$refuses('a canceled session gives no folder to its task', $ask(301, $firstID));
$db->exec("UPDATE multicastSessions SET msState = 4 WHERE msID = $firstID");
$db->exec('UPDATE tasks SET taskStateID = 1 WHERE taskID = 301');
$refuses('a task that never checked in gets no folder from a completed session', $ask(301, $firstID));

// The client's checkout, after the image's Current engine changed to WIM.
$db->exec('UPDATE tasks SET taskStateID = 3 WHERE taskID = 301');
$queue = (new \ReflectionClass(\FOG\TaskHandling\TaskQueue::class))->newInstanceWithoutConstructor();
foreach (['Task' => new Task(301), 'Image' => new Image(10), 'imagingTask' => true] as $name => $value) {
    $property = new \ReflectionProperty(\FOG\TaskHandling\TaskingElement::class, $name);
    $property->setAccessible(true);
    $property->setValue($queue, $value);
}
FOGBase::$Host = new Host(201);
ob_start();
$queue->checkout();
$answer = (string)ob_get_clean();
$checks->check("the finishing client checks out; got '$answer'",
    '##' === $answer && 4 === (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = 301')->fetchColumn());
FOGBase::$Host = new Host();

$checks->check('ending the last task releases only its session\'s hold', 1 === $archives->reconcileDeploymentOwners()
    && !$archives->deploymentSourceOpen($source['id'])
    && $archives->deploymentSourceOpen($second->archivedSource(2)['id']));

// The sender's log: one line for a refusal, none for the normal wait, and a
// source that failed for good ends its session.
$log = dirname(FOG_CACHE_DIR) . '/multicast-sender.log';
FogTestHarness::setStatic('FOGService', 'log', $log);
$listed = static function () use ($testRoot, $log): string {
    @unlink($log);
    MulticastTask::getAllMulticastTasks($testRoot, 2, [1]);
    MulticastTask::getAllMulticastTasks($testRoot, 2, [1]);
    return is_file($log) ? (string)file_get_contents($log) : '';
};
$db->exec("UPDATE imageDeploySources SET idsState = 'preparing' WHERE idsOwnerID = $secondID");
$checks->check('the sender says nothing while the source is being prepared', '' === $listed());
$db->exec("UPDATE imageDeploySources SET idsState = 'ready', idsRoot = '/elsewhere' WHERE idsOwnerID = $secondID");
$said = $listed();
$checks->check("the sender logs a refusal once; got '$said'",
    1 === substr_count($said, "Session $secondID (second session) cannot start: ")
    && 1 === (int)$db->query("SELECT msState FROM multicastSessions WHERE msID = $secondID")->fetchColumn());
$db->exec("UPDATE imageDeploySources SET idsState = 'failed' WHERE idsOwnerID = $secondID");
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskStateID, taskTypeID, taskStateChangedTime, taskMulticastSessionID) VALUES
    (303, 'never starts', 202, 10, 1, 8, NOW(), $secondID)");
$db->exec("INSERT INTO multicastSessionsAssoc (msID, tID) VALUES ($secondID, 303)");
$said = $listed();
$checks->check("a failed source cancels its session and its task, and says so once; got '$said'",
    1 === substr_count($said, 'canceling the session')
    && 5 === (int)$db->query("SELECT msState FROM multicastSessions WHERE msID = $secondID")->fetchColumn()
    && 5 === (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = 303')->fetchColumn());
$db->exec("UPDATE multicastSessions SET msState = 1 WHERE msID = $secondID");

// An archive on its own storage pool.
$db->exec('UPDATE imageArchive SET iaPathID = 91 WHERE iaID = 12');
$refuses('a disabled pool of the archive refuses before creating a session', static function () use ($newSession, $site): void {
    $newSession('disabled pool', 2, 4014)->saveArchived($site, 0);
});
$db->exec('UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpID = 91');
$pooled = $newSession('pooled session', 2, 4014);
$pooled->saveArchived($site, 0);
$pooledID = (int)$pooled->get('id');
$db->exec("UPDATE imageDeploySources SET idsState = 'ready' WHERE idsOwnerID = $pooledID");
$checks->check('the hold and the clients use the pool of the archive, not the folder of the node',
    '/current-multicast' === $db->query("SELECT idsRoot FROM imageDeploySources WHERE idsOwnerID = $pooledID")->fetchColumn()
    && '/current-multicast' === (new MulticastSession($pooledID))->archivedSource()['root']);
// The sender looks at the disk, and this pool is not mounted here.
$db->exec("UPDATE multicastSessions SET msState = 5 WHERE msID = $secondID");
$pooledStart = $db->prepare("UPDATE multicastSessions SET msStartDateTime = ? WHERE msID = $pooledID");
$pooledStart->execute([FOGBase::niceDate()->format('Y-m-d H:i:s')]);
$said = $listed();
$checks->check("a session whose pool is not mounted waits; got '$said'",
    1 === substr_count($said, "Session $pooledID (pooled session) cannot start: ")
    && 1 === (int)$db->query("SELECT msState FROM multicastSessions WHERE msID = $pooledID")->fetchColumn());
$pooledStart->execute([FOGBase::niceDate('-1 hour')->format('Y-m-d H:i:s')]);
$pooledState = static function () use ($db, $pooledID): int {
    return (int)$db->query("SELECT msState FROM multicastSessions WHERE msID = $pooledID")->fetchColumn();
};
$db->exec("UPDATE multicastSessions SET msSenderPID = 4242 WHERE msID = $pooledID");
$said = $listed();
$checks->check("a session that is sending is not canceled; got '$said'",
    1 === $pooledState() && false === strpos($said, 'canceling'));
$db->exec("UPDATE multicastSessions SET msSenderPID = 0 WHERE msID = $pooledID");
$db->exec('RENAME TABLE storageNodePaths TO storageNodePathsAway');
try {
    $said = $listed();
} finally {
    $db->exec('RENAME TABLE storageNodePathsAway TO storageNodePaths');
}
$checks->check("a database fault cancels nothing; got '$said'", 1 === $pooledState() && false === strpos($said, 'canceling'));
$said = $listed();
$checks->check("...and is canceled after its max wait; got '$said'",
    1 === substr_count($said, 'still unavailable after the maximum wait')
    && 5 === (int)$db->query("SELECT msState FROM multicastSessions WHERE msID = $pooledID")->fetchColumn());

// The worker prepares the copy on that pool too.
$worker = (new \ReflectionClass(\FOG\Service\ImageVerify::class))->newInstanceWithoutConstructor();
$workerRoot = new \ReflectionMethod(\FOG\Service\ImageVerify::class, '_deploymentRoot');
$workerRoot->setAccessible(true);
$prepare = static function (?int $poolID) use ($worker, $workerRoot, $testRoot): string {
    try {
        return $workerRoot->invoke($worker, ['iaImageID' => 10, 'iaState' => 'archived', 'iaNodeID' => 2,
            'iaPathID' => $poolID, 'idsRoot' => $testRoot])['ftppath'];
    } catch (\RuntimeException $error) {
        return 'refused: ' . $error->getMessage();
    }
};
$db->prepare('UPDATE nfsGroupMembers SET ngmRootPath = ?, ngmFTPPath = ? WHERE ngmID = 2')->execute([$testRoot, $testRoot]);
$db->prepare('UPDATE storageNodePaths SET snpPath = ?, snpFtpPath = ? WHERE snpID = 91')->execute([$testRoot, $testRoot . '/.']);
$got = $prepare(null);
$checks->check("the worker prepares an older archive in the folder of the node; got '$got'", $testRoot === $got);
$got = $prepare(91);
$checks->check("the worker refuses a pool on another filesystem; got '$got'", 0 === strpos($got, 'refused: The disk of the storage pool '));
$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images', ngmFTPPath = '/images' WHERE ngmID = 2");
$db->exec("UPDATE storageNodePaths SET snpPath = '/current-multicast', snpFtpPath = '/current-multicast', snpEnabled = 0 WHERE snpID = 91");
$db->exec('UPDATE imageArchive SET iaPathID = NULL WHERE iaID = 12');
$db->exec("DELETE FROM imageDeploySources WHERE idsOwnerID = $pooledID");
$db->exec("UPDATE multicastSessions SET msState = 1 WHERE msID = $secondID");

// The rendezvous address is the group master's.
$pinned = static function (int $nodeID, int $parentID = 0, int $groupID = 1): bool {
    return (new MulticastSession())->set('nodeID', $nodeID)->set('parentID', $parentID)
        ->set('storagegroupID', $groupID)->skipsRendezvous();
};
$checks->check('an archived session on the group master keeps the rendezvous address', !$pinned(1));
$checks->check('an archived session on another node drops it', $pinned(2));
$checks->check('a session on the master of another group drops it', $pinned(1, 0, 2));
$checks->check('a site child drops it on any node', $pinned(1, 7) && $pinned(2, 7));
$checks->check('an unpinned session keeps it', !$pinned(0));

$db->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings)"
    . " SELECT 14, iaImageID, 2, 1, iaState, iaCaptureSettings FROM imageArchive WHERE iaID = 12");
$db->prepare('INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)'
    . ' VALUES (10, 2, ?, ?, ?, NOW())')->execute(['d1.partitions', 7, hash('sha256', 'fixture')]);
$onMaster = $newSession('on the master', 1, 4016);
$onMaster->saveArchived($master, 2);
$db->exec("UPDATE imageDeploySources SET idsState = 'ready', idsRoot = '/images' WHERE idsOwnerType = 'session'");
$rendezvous = static function (MulticastSession $session, StorageNode $node): string {
    $args = BootMenuBase::flattenKernelArgs(BootMenuBase::taskKernelArgs(
        (new Task())->set('typeID', TaskType::MULTICAST),
        (new TaskType())->set('id', TaskType::MULTICAST)
            ->set('name', 'Multi-Cast')->set('icon', 'share-alt')->set('kernelArgs', 'type=down mc=yes'),
        new Image(10),
        $node,
        $session,
        ''
    ));
    return preg_match('/(?:^| )mcastrdv=(\S*)/', $args, $found) ? $found[1] : '';
};
$got = $rendezvous(new MulticastSession($onMaster->get('id')), $master);
$checks->check("the boot line names the rendezvous for a session the master sends; got '$got'", '10.0.0.1' === $got);
$checks->check('the boot line names none for a session the site node sends',
    '' === $rendezvous(new MulticastSession($secondID), $site));

// The sender's own command agrees with the boot line.
defined('UDPSENDERPATH') || define('UDPSENDERPATH', '/usr/local/sbin/udp-sender');
$sender = static function (MulticastSession $session, int $nodeID) use ($db, $testRoot): string {
    $id = (int)$session->get('id');
    $db->prepare("UPDATE nfsGroupMembers SET ngmRootPath = ?, ngmInterface = 'lo' WHERE ngmID = ?")->execute([$testRoot, $nodeID]);
    $db->prepare('UPDATE imageDeploySources SET idsRoot = ? WHERE idsOwnerID = ?')->execute([$testRoot, $id]);
    $source = (new MulticastSession($id))->archivedSource($nodeID);
    @mkdir($testRoot . '/' . $source['path'], 0700, true);
    file_put_contents($testRoot . '/' . $source['path'] . '/d1p1.img', 'fixture');
    file_put_contents($testRoot . '/' . $source['path'] . '/d1.partitions', 'fixture');
    // Every file: the partition choice is not what this reads.
    $task = new class ($id, 'fixture', 4016, $testRoot . '/' . $source['path'], 'lo', 1, 1, 0, false, [], $nodeID) extends MulticastTask {
        public function getPartitions()
        {
            return 0;
        }
    };
    return (string)$task->getCMD();
};
$db->exec("UPDATE nfsGroupMembers SET ngmInterface = 'lo'");
$command = $sender(new MulticastSession($onMaster->get('id')), 1);
$checks->check("the master's sender uses the rendezvous address; got $command", false !== strpos($command, '--mcast-rdv-address 10.0.0.1'));
$command = $sender(new MulticastSession($secondID), 2);
$checks->check("the site node's sender uses none; got $command",
    false !== strpos($command, 'udp-sender') && false === strpos($command, '--mcast-rdv-address'));
$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images'");

// The hostless join at the iPXE menu prints its own boot line.
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES (8, 'Multi-Cast', 'share-alt', 'type=down mc=yes')");
$db->exec("INSERT INTO architectures (archID, archName) VALUES (1, 'x86_64'), (2, 'arm64')");
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage, hostPending, hostArchID) VALUES (204, 'pending', 10, '1', 1)");
$db->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (204, '02:00:00:00:02:04', '1')");
$db->exec("UPDATE imageDeploySources SET idsState = 'ready', idsRoot = '/images' WHERE idsOwnerType = 'session'");
$hostless = static function (int $sessionID, int $hostID = 0) use ($db): string {
    FOGBase::$Host = new Host($hostID);
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.0.50');
    FogTestHarness::setStatic('FOGBase', 'requestMacs', ['02:00:00:00:02:04']);
    $menu = new class extends IpxeBootMenu {
        /** @var string What the client gets. */
        public $answer = '';
        public function __construct()
        {
            $this->_kernel = $this->_storage = '';
        }
        protected function _printDeployRefused($reason)
        {
            $this->answer .= '[refused] ' . $reason;
        }
        protected function _printArchivePreparing($reason)
        {
            $this->answer .= '[preparing]';
        }
        protected function _printTasking($kernelArgsArray, array $messages = [])
        {
            $this->answer .= '[boot] ' . BootMenuBase::flattenKernelArgs($kernelArgsArray);
        }
    };
    ob_start();
    try {
        $menu->multijoin($sessionID, 'fixture');
    } catch (\Throwable $error) {
        $menu->answer .= '[thrown] ' . $error->getMessage();
    }
    ob_end_clean();
    FOGBase::$Host = new Host();
    // The hostless task of the boot token.
    $db->exec('DELETE FROM multicastSessionsAssoc WHERE tID > 303');
    $db->exec('DELETE FROM tasks WHERE taskID > 303');
    return $menu->answer;
};
$got = $hostless((int)$onMaster->get('id'));
$checks->check("the hostless join names the rendezvous for a session the master sends; got $got",
    0 === strpos($got, '[boot] ') && false !== strpos($got, ' mcastrdv=10.0.0.1')
    && false !== strpos($got, 'img=.chunks/fog-archived-multicast-test/deploy/'));
$got = $hostless($secondID);
$checks->check("the hostless join names none for a session the site node sends; got $got",
    0 === strpos($got, '[boot] ') && false === strpos($got, 'mcastrdv='));
// The session pinned arm64. The image's own architecture does not decide.
$pinArch = static function (int $archID, int $current) use ($db, $secondID): void {
    $db->prepare("UPDATE imageDeploySources SET idsSettings = JSON_SET(idsSettings, '$.archID', ?) WHERE idsOwnerID = ?")
        ->execute([$archID, $secondID]);
    $db->exec("UPDATE images SET imageArchID = $current WHERE imageID = 10");
};
$pinArch(2, 1);
$got = $hostless($secondID, 204);
$checks->check("a pending host is refused by the architecture the session pinned; got $got",
    '[refused] ' === substr($got, 0, 10) && false !== strpos($got, 'image is arm64, host is x86_64'));
$pinArch(1, 2);
$got = $hostless($secondID, 204);
$checks->check("a pending host joins by the architecture the session pinned; got $got", 0 === strpos($got, '[boot] '));
$db->exec('UPDATE images SET imageArchID = NULL WHERE imageID = 10');

// The recorded settings decide, not the Current ones: the image is WIM and
// sends every partition, the generation is Partclone and sends partition 1.
$db->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue)
    VALUES (1, 'Everything', 'all'), (3, 'Partition 1 only', '1')");
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single disk', 'n')");
$recorded = $newSession('recorded', 2, 4020);
$recorded->saveArchived($site, 0);
$recordedID = (int)$recorded->get('id');
$record = static function (string $engine) use ($db, $recordedID): void {
    $db->prepare("UPDATE imageDeploySources SET idsState = 'ready', idsRoot = '/images', idsSettings = ? WHERE idsOwnerID = ?")
        ->execute(['{"engine":"' . $engine . '","format":0,"compress":-1,"osID":null,"imageTypeID":1,"imagePartitionTypeID":3}', $recordedID]);
};
$caught = static function (callable $call): string {
    try {
        return 'allowed ' . json_encode($call());
    } catch (\Exception $error) {
        return $error->getCode() . ' ' . $error->getMessage();
    }
};

// The boot of a registered host.
$bootHost = new class extends Host {
    /** @var bool Whether the MAC is ignored for imaging. */
    public $ignored = false;
    public function get($key = '')
    {
        if ('task' === $key) {
            return new Task(304);
        }
        if ('mac' === $key) {
            return new class ($this->ignored) {
                /** @var bool */
                private $ignored;
                public function __construct(bool $ignored)
                {
                    $this->ignored = $ignored;
                }
                public function isImageIgnored(): bool
                {
                    return $this->ignored;
                }
                public function isPending(): bool
                {
                    return false;
                }
                public function __toString(): string
                {
                    return '02:00:00:00:02:03';
                }
            };
        }
        return parent::get($key);
    }
};
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (203, 'booting', 10)");
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskStateID, taskTypeID, taskStateChangedTime, taskMulticastSessionID)
    VALUES (304, 'booting', 203, 10, 1, 8, NOW(), $recordedID)");
$db->exec("INSERT INTO multicastSessionsAssoc (msID, tID) VALUES ($recordedID, 304)");
$boot = static function () use ($bootHost): string {
    FOGBase::$Host = $bootHost;
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.0.50');
    $menu = new class extends BootMenuBase {
        /** @var string What the client gets. */
        public $answer = '';
        public function __construct()
        {
            $this->_kernel = $this->_storage = '';
        }
        public function printDefault()
        {
            $this->answer .= '[default menu]';
        }
        protected function _printImageIgnored()
        {
            $this->answer .= '[ignored]';
        }
        protected function _printDeployRefused($reason)
        {
            $this->answer .= '[refused] ' . $reason;
        }
        protected function _printArchivePreparing($reason)
        {
            $this->answer .= '[preparing]';
        }
        protected function _printTasking($kernelArgsArray, array $messages = [])
        {
            $this->answer .= '[boot] ' . BootMenuBase::flattenKernelArgs($kernelArgsArray);
        }
        protected function _printMemtestTasking()
        {
        }
    };
    ob_start();
    try {
        $menu->getTasking();
    } catch (\Throwable $error) {
        $menu->answer .= '[thrown] ' . $error->getMessage();
    }
    ob_end_clean();
    FOGBase::$Host = new Host();
    return $menu->answer;
};
$record('partclone');
$got = $boot();
$checks->check("a Partclone generation boots when Current is WIM; got $got",
    0 === strpos($got, '[boot] ') && false !== strpos($got, 'img=.chunks/fog-archived-multicast-test/deploy/')
    && false !== strpos($got, 'imgPartitionType=1'));
$bootHost->ignored = true;
$ignoredWim = $boot();
$db->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 10");
$ignoredPartclone = $boot();
$checks->check("an ignored MAC gets no archived boot line, whatever Current is; got $ignoredWim and $ignoredPartclone",
    '[ignored]' === $ignoredWim && '[ignored]' === $ignoredPartclone);
$bootHost->ignored = false;
$record('wim');
$got = $boot();
$checks->check("a WIM generation is refused when Current is Partclone; got $got", 0 === strpos($got, '[refused] '));
$db->exec("UPDATE images SET imageEngine = 'wim' WHERE imageID = 10");
$db->exec('DELETE FROM multicastSessionsAssoc WHERE tID = 304');
$got = $boot();
$checks->check("a WIM multicast with no session is still refused; got $got",
    '[refused] WIM images do not support multicast.' === $got);

// The save of a task, and the hostless join that saves one.
$save = static function (int $sessionID, int $imageID = 10) use ($caught): string {
    return $caught(static function () use ($sessionID, $imageID): bool {
        return (bool)(new Task())->set('name', 'saved')->set('hostID', 203)->set('typeID', 8)->set('stateID', 1)
            ->set('imageID', $imageID)->set('multicastSessionID', $sessionID ?: null)->save();
    });
};
$record('partclone');
$got = $save($recordedID);
$checks->check("a task of a Partclone generation is saved when Current is WIM; got $got", 'allowed true' === $got);
$got = $save(0);
$checks->check("a WIM multicast task with no session is refused; got $got", '400 WIM images do not support multicast.' === $got);
$db->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageEnabled, imageEngine)
    VALUES (30, 'other', 'other', 1, 1, 1, 'wim')");
$got = $save($recordedID, 30);
$checks->check("the session does not vouch for another image; got $got", '400 WIM images do not support multicast.' === $got);
$token = static function () use ($recordedID, $site): bool {
    return null !== \FOG\TaskHandling\BootToken::issue(
        new TaskType(8),
        new Image(10),
        $site,
        '02:00:00:00:00:99',
        'fixture',
        new MulticastSession($recordedID)
    );
};
$checks->check('a hostless join of a Partclone generation gets its task when Current is WIM', $token()
    && 1 === (int)$db->query("SELECT COUNT(*) FROM tasks JOIN multicastSessionsAssoc ON tID = taskID
        WHERE taskMAC = '02:00:00:00:00:99' AND taskMulticastSessionID = $recordedID AND msID = $recordedID")->fetchColumn());

// Start now and Retry.
$start = static function () use ($recordedID, $caught): string {
    return $caught(static function () use ($recordedID): int {
        return (new MulticastSession($recordedID))->startNow();
    });
};
$got = $start();
$checks->check("Start now asks the recorded engine, then for a joined host; got $got", '409 No host has joined this session yet.' === $got);
$got = $caught(static function () use ($recordedID): array {
    return (new MulticastSession($recordedID))->retryHosts([203], 'fixture');
});
$checks->check("Retry names the archive, not the Current engine; got $got", false !== strpos($got, 'Create a new archived multicast session'));
$record('wim');
$db->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 10");
$got = $save($recordedID) . ' / ' . $start();
$checks->check("a WIM generation is refused with 400 when Current is Partclone; got $got",
    2 === substr_count($got, '400 The archived generation is unavailable for native multicast'));
$db->exec("UPDATE images SET imageEngine = 'wim' WHERE imageID = 10");

// The sender sends the partitions the boot line names.
$record('partclone');
$db->prepare('UPDATE imageDeploySources SET idsRoot = ? WHERE idsOwnerID = ?')->execute([$testRoot, $recordedID]);
$db->prepare('UPDATE nfsGroupMembers SET ngmRootPath = ? WHERE ngmID = 2')->execute([$testRoot]);
$recordedPath = $testRoot . '/' . (new MulticastSession($recordedID))->archivedSource(2)['path'];
@mkdir($recordedPath, 0700, true);
$partitions = [];
foreach (MulticastTask::getAllMulticastTasks($testRoot, 2, [1]) as $listedTask) {
    $partitions[(int)$listedTask->getID()] = $listedTask->getPartitions();
}
$checks->check('a listed sender takes the recorded partition; got ' . json_encode($partitions), 1 === ($partitions[$recordedID] ?? null));
$started = new class ($recordedID, 'fixture', 4020, $recordedPath, 'lo', 1, 1, 0, false, [], 2) extends MulticastTask {
    public function getCMD()
    {
        return '';
    }
    public function getUDPCastLogFile()
    {
        return dirname(FOG_CACHE_DIR) . '/no-sender.log';
    }
    public function startTasking($cmd, $logname, $index = 0, $itemType = false, $filename = false, $runAs = null, $stdin = null)
    {
        (new \ReflectionProperty(MulticastTask::class, 'procRef'))->setValue($this, [null]);
        return true;
    }
};
$started->startTask();
$checks->check('a started sender takes the recorded partition; got ' . json_encode($started->getPartitions()), 1 === $started->getPartitions());
$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images'");
$db->exec("DELETE FROM imageDeploySources WHERE idsOwnerID = $recordedID");
$got = $save($recordedID);
$checks->check("a session with no source is refused, with no fallback to Current; got $got",
    '400 The archived generation is unavailable for native multicast' === $got);

// The architecture: an ID that cannot be read is refused, unknown is not.
$arch = static function (array $settings) use ($caught): string {
    return $caught(static function () use ($settings): string {
        return ImageArchiveManager::settingsArchName(new Image(10), $settings);
    });
};
$checks->check('an unreadable recorded architecture is refused and names its ID; got ' . $arch(['archID' => 99]),
    false !== strpos($arch(['archID' => 99]), '(ID 99) cannot be read'));
$checks->check('a recorded 0 or null is unknown, and a readable ID gives its name',
    'allowed ""' === $arch(['archID' => 0]) && 'allowed ""' === $arch(['archID' => null])
    && 'allowed "arm64"' === $arch(['archID' => 2]));

// A database fault while the path is read is not a refusal.
$faulted = $newSession('faulted', 2, 4018);
$db->exec('RENAME TABLE storageNodePaths TO storageNodePathsAway');
try {
    $faulted->saveArchived($site, 0);
    $fault = 'saved';
} catch (\Exception $error) {
    $fault = get_class($error);
} finally {
    $db->exec('RENAME TABLE storageNodePathsAway TO storageNodePaths');
}
$checks->check("a database fault stays a database fault; got $fault", \PDOException::class === $fault);

$db->exec("DELETE FROM imageDeploySources WHERE idsOwnerID IN ($secondID, " . (int)$onMaster->get('id') . ')');
$refuses('a lost source row cannot fall back to Current', static function () use ($second): void {
    (new MulticastSession($second->get('id')))->archivedSource();
});
$db->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 10");
$current = $newSession('Current', 1, 4014);
$checks->check('Current remains the default and does not create an archive source',
    $current->save() && null === (new MulticastSession($current->get('id')))->archiveGeneration()
    && 1 === (int)$db->query('SELECT COUNT(*) FROM imageDeploySources')->fetchColumn());

// The Current image on its own pool: the sender reads the pool that the
// clients mount, not the folder of the node.
require_once __DIR__ . '/lib/findmnt-stub.php';
$bin = $testRoot . '/bin';
mkdir($bin);
$uuid = findmntStub($bin);
putenv('PATH=' . $bin . ':' . getenv('PATH'));
$poolRoot = $testRoot . '/pool';
$db->prepare('UPDATE storageNodePaths SET snpPath = ?, snpFtpPath = ?, snpEnabled = 1, snpFilesystemUUID = ? WHERE snpID = 91')
    ->execute([$poolRoot, $poolRoot, $uuid]);
$assigned = $newSession('assigned', 2, 4020);
$assigned->save();
$assignedID = (int)$assigned->get('id');
$imagePath = $db->query('SELECT imagePath FROM images WHERE imageID = 10')->fetchColumn();
$db->prepare("UPDATE multicastSessions SET msState = 1, msLogPath = ?, msStartDateTime = ? WHERE msID = $assignedID")
    ->execute([$imagePath, FOGBase::niceDate()->format('Y-m-d H:i:s')]);
mkdir($poolRoot . '/' . $imagePath, 0700, true);
$sentFrom = static function () use ($testRoot, $assignedID): string {
    foreach (MulticastTask::getAllMulticastTasks($testRoot, 2, [1]) as $task) {
        if ($assignedID === (int)$task->getID()) {
            return $task->getImagePath();
        }
    }
    return 'not listed';
};
$got = $sentFrom();
$checks->check("the sender reads the Current image from its pool; got '$got'", $poolRoot . '/' . $imagePath === $got);
$db->exec('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = 91');
$assignedState = static function () use ($db, $assignedID): int {
    return (int)$db->query("SELECT msState FROM multicastSessions WHERE msID = $assignedID")->fetchColumn();
};
$checks->check('a disabled pool makes the session wait', 'not listed' === $sentFrom() && 1 === $assignedState());
$db->prepare("UPDATE multicastSessions SET msStartDateTime = ?, msSenderPID = 4242 WHERE msID = $assignedID")
    ->execute([FOGBase::niceDate()->format('Y-m-d H:i:s')]);
$checks->check('...a session that is sending stays listed, so the manager sees its end', '' === $sentFrom() && 1 === $assignedState());
$db->prepare("UPDATE multicastSessions SET msStartDateTime = ?, msSenderPID = 0 WHERE msID = $assignedID")
    ->execute([FOGBase::niceDate('-1 hour')->format('Y-m-d H:i:s')]);
$checks->check('...and after the max wait the manager gets it with no path, and ends it', '' === $sentFrom());

$checks->finish();
