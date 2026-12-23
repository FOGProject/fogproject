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
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_PIGZ_COMP', '6')");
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
$checks->check('ending one owner releases only its hold', 1 === $archives->reconcileDeploymentOwners()
    && !$archives->deploymentSourceOpen($source['id'])
    && $archives->deploymentSourceOpen($second->archivedSource(2)['id']));
$db->exec('DELETE FROM imageDeploySources WHERE idsOwnerID = ' . (int)$second->get('id'));
$refuses('a lost source row cannot fall back to Current', static function () use ($second): void {
    (new MulticastSession($second->get('id')))->archivedSource();
});
$db->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 10");
$current = $newSession('Current', 1, 4014);
$checks->check('Current remains the default and does not create an archive source',
    $current->save() && null === (new MulticastSession($current->get('id')))->archiveGeneration()
    && 1 === (int)$db->query('SELECT COUNT(*) FROM imageDeploySources')->fetchColumn());

$checks->finish();
