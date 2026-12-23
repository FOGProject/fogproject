<?php
/**
 * An effective multicast session owns one verified source on its sender.
 */

use FOG\Base\FOGBase;
use FOG\Boot\BootMenuBase;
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
    && 2 === count($archives->deploymentSources([2])) && [] === $archives->deploymentSources([1]));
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
    1 === substr_count($said, "Session $secondID (second session): ")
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

// The hostless join prints its own boot line, so it is pinned by source.
$menu = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php');
$checks->check('the hostless join asks the same rule and prints its answer',
    1 === substr_count($menu, "if (null !== \$archive && \$mc->skipsRendezvous()) {\n            \$mcastrdv = '';")
    && false === strpos($menu, '"mcastrdv="') && 2 === substr_count($menu, '"mcastrdv=$mcastrdv"'));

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

$checks->finish();
