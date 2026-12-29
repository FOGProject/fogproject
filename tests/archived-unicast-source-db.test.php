<?php
/**
 * An archived unicast task requires its exact Ready source at every handoff.
 */

use FOG\Boot\BootMenuBase;
use FOG\Boot\IpxeBootMenu;
use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Managers\ImageArchiveManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;
use FOG\Net\ContentToken;
use FOG\Pages\HostManagement;
use FOG\TaskHandling\BootToken;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\ArchiveUnicast;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archived unicast source: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';

$db = nodeReportRigOpen('unicast_archive');
$checks = new FogChecks();
if (!class_exists(ArchiveUnicast::class)) {
    $checks->check('the archived unicast handoff requires its own Ready source', false);
    $checks->finish();
    exit;
}

nodeReportRigNode($db, 1, 1, true);
nodeReportRigNode($db, 2, 1, false);
// The pinned node needs a client slot to serve an archived deploy (#3332).
$db->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 1');
nodeReportRigImage($db, 10, 4, 1);
nodeReportRigImage($db, 11, 4, 1);
$db->exec("UPDATE images SET imageOSID = 1 WHERE imageID IN (10, 11)");
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', 'archived-unicast-test')");
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'arrow-down')");
$db->exec(
    "INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState)"
    . " VALUES (12, 10, 0, 1, 'archived'), (13, 11, 0, 1, 'archived')"
);
$write = $db->prepare(
    "INSERT INTO imageDeploySources (idsID,idsArchiveID,idsOwnerType,idsOwnerID,idsRoot,idsSettings,idsState)"
    . " VALUES (21,12,'task',20,'/images',?,'preparing')"
);
$write->execute(['{"engine":"partclone","format":0,"compress":-1,"osID":null}']);
$selected = new class {
    public function get(string $key)
    {
        return ['archiveGeneration' => 0, 'id' => 20, 'imageID' => 10, 'storagenodeID' => 1, 'typeID' => 1][$key] ?? '';
    }
};
$checkRefusal = static function (string $label, callable $lookup, string $expected = DeployRefused::class) use ($checks): void {
    try {
        $lookup();
        $checks->check($label, false);
    } catch (DeployRefused $error) {
        $checks->check($label, get_class($error) === $expected);
    }
};
$checks->check('generation zero selects the archive branch', ArchiveUnicast::selected($selected));
$checks->check('the Web form accepts Current, generation zero and the largest stored generation',
    null === HostManagement::archiveGenerationFor('current', false)
    && 0 === HostManagement::archiveGenerationFor('archive:0', true)
    && 2147483647 === HostManagement::archiveGenerationFor('archive:2147483647', true));
foreach ([['archive:0', false], ['archive:-1', true], ['archive:2147483648', true],
    ['archive:+1', true], ['archive: 1', true], ['0', true], [['archive:0'], true]] as $invalid) {
    try {
        HostManagement::archiveGenerationFor($invalid[0], $invalid[1]);
        $checks->check('the Web form refuses an invalid selection or task type', false);
    } catch (\Exception $error) {
        $checks->check('the Web form refuses an invalid selection or task type', true);
    }
}
$archives = new ImageArchiveManager();
$checks->check('only a storage node with the requested generation can prepare it',
    [1] === $archives->deploymentNodeIDs(10, 0) && [] === $archives->deploymentNodeIDs(10, 4));
$checkRefusal('preparing never serves an image', static function (): array {
    return ArchiveUnicast::ready(20, 10, 1, 0);
}, ArchivePreparing::class);
$db->exec("UPDATE imageDeploySources SET idsState = 'ready' WHERE idsID = 21");
$source = ArchiveUnicast::ready(20, 10, 1, 0);
$checks->check('the handoff accepts the Ready source pinned to the deploy task',
    $source === ArchiveUnicast::forTask($selected, new StorageNode(1)));
$checks->check('Ready uses the archived path under the resolved root and keeps explicit settings',
    '/images' === $source['root']
    && '.chunks/fog-archived-unicast-test/deploy/21' === $source['path']
    && 0 === $source['generation']
    && ['engine' => 'partclone', 'format' => 0, 'compress' => -1, 'osID' => null] === $source['settings']);
// The kernel line takes the snapshot's settings by the native rule: format 0
// stays 0, compression -1 uses FOG_PIGZ_COMP, and a null OS is an empty osid. The
// current image has other values, so a fallback to it is visible.
$db->exec("UPDATE images SET imageFormat = 5, imageCompress = 3 WHERE imageID = 10");
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_PIGZ_COMP', '6')");
\FOG\Base\FOGBase::$Host = new \FOG\Items\Host();
$deployType = new class {
    public function isImagingTask()
    {
        return true;
    }
    public function isInitNeededTasking()
    {
        return true;
    }
    public function isMulticast()
    {
        return false;
    }
    public function isCapture()
    {
        return false;
    }
    public function isDeploy()
    {
        return true;
    }
    public function get($key)
    {
        return '';
    }
};
$line = ' ' . \FOG\Boot\BootMenuBase::flattenKernelArgs(\FOG\Boot\BootMenuBase::taskKernelArgs(
    $selected,
    $deployType,
    new \FOG\Items\Image(10),
    new StorageNode(1),
    null,
    ''
)) . ' ';
$last = static function (string $key) use ($line): ?string {
    return preg_match_all('# ' . preg_quote($key, '#') . '=(\S*)#', $line, $m) ? end($m[1]) : null;
};
$checks->check('the kernel line sends the snapshot format, compression and OS by the native rule',
    '0' === $last('imgFormat') && '-6' === $last('PIGZ_COMP') && '' === $last('osid')
    && '.chunks/fog-archived-unicast-test/deploy/21' === $last('img'));
$checks->check('post-download scripts use the same path and OS as the kernel',
    ['imagepath' => $last('img'), 'imageosid' => (int)$last('osid')] === ArchiveUnicast::scriptMetadata($source, 1));
$recorded = $source;
$recorded['settings']['osID'] = 7;
$checks->check('post-download scripts receive an explicit historical OS',
    7 === ArchiveUnicast::scriptMetadata($recorded, 1)['imageosid']);
unset($recorded['settings']['osID']);
$checks->check('post-download scripts use the native image OS when no historical OS key exists',
    1 === ArchiveUnicast::scriptMetadata($recorded, 1)['imageosid']);

// Use the real token offer, task lookup and sender on a disposable root.
$root = dirname(FOG_CACHE_DIR) . '/unicast-send';
$folder = $root . '/' . $source['path'];
mkdir($folder, 0700, true);
mkdir($root . '/path10', 0700);
file_put_contents($folder . '/archive.img', 'archived fixture');
file_put_contents($root . '/path10/current.img', 'current fixture');
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $root;
$db->prepare('UPDATE nfsGroupMembers SET ngmRootPath = ? WHERE ngmID = 1')->execute([$root]);
$db->prepare('UPDATE imageDeploySources SET idsRoot = ? WHERE idsID = 21')->execute([$root]);
$db->exec('INSERT INTO tasks (taskID, taskHostID, taskImageID, taskTypeID, taskStateID, taskNFSMemberID, taskArchiveGeneration)'
    . ' VALUES (20, 1, 10, 1, 1, 1, 0), (22, 2, 10, 1, 1, 1, NULL)');
$writeManifest = $db->prepare('INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)'
    . ' VALUES (10, ?, ?, ?, ?, NOW())');
foreach ([[0, 'archive.img', 'archived fixture'], [0, 'missing.img', 'missing fixture'], [4, 'current.img', 'current fixture']] as $file) {
    $writeManifest->execute([$file[0], $file[1], strlen($file[2]), hash('sha256', $file[2])]);
}
$pin = base64_encode(hash('sha256', 'fixture public key', true));
$io = [
    'isLocal' => static function (): bool { return true; },
    'livePin' => static function () use ($pin): string { return $pin; },
];
$offer = static function () use ($io): array {
    return ContentToken::forTask(new Task(20), new TaskType(1), new Image(10), new StorageNode(1), true, $io);
};
$read = static function ($token, string $op, string $path = '', int $image = 10) use ($io): array {
    return ContentEndpoint::handle($token, ['op' => $op, 'imageid' => (string)$image, 'path' => $path], $io);
};
$firstOffer = $offer();
$secondOffer = $offer();
$token = $secondOffer['fogcontenttoken'];
$manifest = $read($token, 'manifest');
$checks->check('a Ready archive offers its own manifest and the native HTTPS pin',
    '' !== $token && $pin === $secondOffer['fogcontentpin'] && 200 === $manifest['status']
    && $secondOffer['fogcontentmanifest'] === hash('sha256', $manifest['body'])
    && false !== strpos($manifest['body'], 'archive.img') && false === strpos($manifest['body'], 'current.img'));
$checks->check('a replaced read token is refused', 401 === $read($firstOffer['fogcontenttoken'], 'manifest')['status']);
$checks->check('the content offer refuses a different node',
    '' === ContentToken::forTask(new Task(20), new TaskType(1), new Image(10), new StorageNode(2), true, $io)['fogcontenttoken']);
$token = $offer()['fogcontenttoken'];
$currentToken = bin2hex(random_bytes(32));
$db->prepare('UPDATE tasks SET taskReadTokenHash = ? WHERE taskID = 22')->execute([hash('sha256', $currentToken)]);
$checks->check('task authorization separates archived and Current payloads',
    404 === $read($currentToken, 'file', 'archive.img')['status']
    && 404 === $read($token, 'file', 'current.img')['status']
    && 403 === $read($token, 'manifest', '', 11)['status']);
$headers = new class {
    /** @var list<string> */
    private $lines = [];

    public function add(string $line): void
    {
        $this->lines[] = $line;
    }

    /** @return list<string> */
    public function take(): array
    {
        $lines = $this->lines;
        $this->lines = [];
        return $lines;
    }
};
ContentSender::setHeaderSink([$headers, 'add']);
$checks->check('the native sender serves the pinned archive path',
    200 === $read($token, 'file', 'archive.img')['status']
    && in_array('X-Accel-Redirect: /fog-internal-images/' . $source['path'] . '/archive.img', $headers->take(), true));
$checks->check('a missing manifest file returns 404 and path manipulation is refused',
    404 === $read($token, 'file', 'missing.img')['status']
    && 404 === $read($token, 'file', '../archive.img')['status'] && [] === $headers->take());
unlink($folder . '/archive.img');
$checks->check('a file redirected outside its archived directory is refused',
    symlink($root . '/path10/current.img', $folder . '/archive.img')
    && 503 === $read($token, 'file', 'archive.img')['status'] && [] === $headers->take());
ContentSender::setHeaderSink(null);
$db->exec("UPDATE imageDeploySources SET idsState = 'preparing' WHERE idsID = 21");
$checks->check('an existing token cannot deliver Preparing and no new token is offered',
    503 === $read($token, 'manifest')['status'] && '' === $offer()['fogcontenttoken']);
$queue = new class(new Task(20)) extends TaskQueue {
    public function __construct(Task $task)
    {
        $this->Task = $task;
        $this->imagingTask = true;
    }
};
ob_start();
$queue->checkIn();
$reply = (string)ob_get_clean();
$checks->check('check-in reports Preparing before imaging and leaves the task queued',
    false !== strpos($reply, 'Preparing archived generation') && false === strpos($reply, '##@GO')
    && 1 === (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = 20')->fetchColumn());
$db->exec("UPDATE imageDeploySources SET idsState = 'ready', idsRoot = '/images' WHERE idsID = 21");
$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images' WHERE ngmID = 1");

$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'unicast fixture')");
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID) VALUES (10, 1)');
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 1");
$db->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 2');
$checkRefusal('native storage selection refuses a group without an eligible node holding the archive', static function (): array {
    $type = (object)['isCapture' => false];
    return (new Host())->resolveStorageTarget(new Image(10), $type, false, 0);
});
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '1' WHERE ngmID = 1");
$checkRefusal('a different number cannot select this generation', static function (): array {
    return ArchiveUnicast::ready(20, 10, 1, 4);
});
$checkRefusal('another node never serves this task', static function () use ($selected): array {
    return ArchiveUnicast::forTask($selected, new StorageNode(2));
});
$checkRefusal('the source image cannot be substituted', static function (): array {
    return ArchiveUnicast::ready(20, 11, 1, 0);
});
$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/other' WHERE ngmID = 1");
$checkRefusal('moving the root refuses an existing Ready source', static function (): array {
    return ArchiveUnicast::ready(20, 10, 1, 0);
});
$db->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images' WHERE ngmID = 1");
$db->exec("UPDATE imageDeploySources SET idsState = 'done' WHERE idsID = 21");
$checkRefusal('a terminal source refuses delivery', static function (): array {
    return ArchiveUnicast::ready(20, 10, 1, 0);
});
$db->exec('DELETE FROM imageDeploySources WHERE idsID = 21');
$checks->check('the task still requires its selected archive after the source goes away', ArchiveUnicast::selected($selected));
$checkRefusal('a missing source never falls back to Current', static function (): array {
    return ArchiveUnicast::ready(20, 10, 1, 0);
});
$hostlessMac = '02:31:29:00:00:02';
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single disk', 'n')");
// #4360: the API can write any text in the type columns, and an archived
// generation reads its type by the recorded ID.
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (77, 'Bad', 'x ; reboot')");
$imageValues = new \ReflectionMethod(\FOG\Boot\BootMenuBase::class, 'imageValues');
$imageValues->setAccessible(true);
$checks->check(
    'the type of an archived generation is one plain word on the kernel line',
    'xreboot' === $imageValues->invoke(null, new \FOG\Items\Image(10), ['imageTypeID' => 77], 6)[1]
);
nodeReportRigNode($db, 3, 1, false);
$db->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 3');
nodeReportRigImage($db, 30, 4);
nodeReportRigImage($db, 31, 4);
$db->exec('UPDATE images SET imageOSID = 1 WHERE imageID IN (30, 31)');
$db->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState)
    VALUES (30, 0, 3, 'archived'), (31, 0, 3, 'archived')");
$db->exec('INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)
    SELECT 30, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt
    FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = 0');
$issueArchive = static function (int $imageID = 30) use ($hostlessMac): string {
    return BootToken::issueArchive(
        new Image($imageID), new StorageNode(3), 0, $hostlessMac,
        'Archive PXE fixture', 'x86_64', false, false, false
    );
};
$db->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)"
    . " VALUES (91, 3, '/current-hostless', '/current-hostless', 0, 'ffff-0000')");
$db->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (30, 3, 91)');
$raw = $issueArchive();
$hostless = BootToken::taskFor([$hostlessMac], $raw);
$checks->check(
    'a hostless token binds the selected generation to one native task and the original MAC',
    $hostless->isValid() && 0 === (int)$hostless->get('hostID')
    && ArchiveUnicast::selected($hostless) && 0 === (int)$hostless->get('archiveGeneration')
    && !BootToken::taskFor(['02:31:29:00:00:03'], $raw)->isValid()
    && !BootToken::taskFor([$hostlessMac], str_repeat('a', 64))->isValid()
);
$checkRefusal('hostless boot also waits for its own Preparing source', static function () use ($hostless): array {
    return ArchiveUnicast::forTask($hostless, new StorageNode(3), true);
}, ArchivePreparing::class);
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_PXE_ARCHIVE_DEPLOY', '1')");
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_NONREG_DEVICE', 'wwn-0x1234')");
FogTestHarness::setStatic('FOGBase', 'Host', new Host());
FogTestHarness::setStatic('FOGBase', 'requestMacs', [$hostlessMac]);
FogTestHarness::setStatic('FOGBase', 'postedMacs', [$hostlessMac]);
FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.0.50');
$menu = new class extends IpxeBootMenu {
    /** @var string The FOS kernel arguments, when a boot was emitted. */
    public $boot = '';

    public function __construct()
    {
        $this->_kernel = $this->_storage = '';
    }

    protected function _printTasking($kernelArgsArray, array $messages = [])
    {
        $this->boot = BootMenuBase::flattenKernelArgs($kernelArgsArray);
    }
};
$bootUrl = new \ReflectionProperty(IpxeBootMenu::class, '_booturl');
$bootUrl->setAccessible(true);
$bootUrl->setValue($menu, 'http://fog.test/fog');
$resume = new \ReflectionMethod(IpxeBootMenu::class, '_bootPxeArchive');
$resume->setAccessible(true);
ob_start();
$resume->invoke($menu, $raw);
$preparing = (string)ob_get_clean();
$checks->check(
    'the iPXE Preparing script retries the same task and does not boot FOS',
    '' === $menu->boot && false !== strpos($preparing, 'sleep 15')
    && false !== strpos($preparing, 'param archiveBoot ' . $raw)
    && false === strpos($preparing, 'param bootpin') && false === strpos($preparing, 'param password')
);
$source = $db->prepare("SELECT idsID FROM imageDeploySources WHERE idsOwnerType = 'task' AND idsOwnerID = ?");
$source->execute([(int)$hostless->get('id')]);
$id = (int)$source->fetchColumn();
$source->closeCursor();
$db->prepare("UPDATE imageDeploySources SET idsState = 'ready' WHERE idsID = ?")->execute([$id]);
$again = BootToken::taskFor([$hostlessMac], $raw);
$checks->check(
    'retry resolves the same task and verified archive when Ready',
    $again->get('id') === $hostless->get('id')
    && $id > 0 && $id === ArchiveUnicast::forTask($again, new StorageNode(3), true)['id']
);
ob_start();
$resume->invoke($menu, $raw);
ob_end_clean();
$checks->check(
    'the Ready hostless task boots from the archived source with its native token',
    false !== strpos($menu->boot, 'img=.chunks/fog-archived-unicast-test/deploy/' . $id)
    && false !== strpos($menu->boot, 'fogtoken=' . $raw)
    && false !== strpos($menu->boot, 'fdrive=wwn-0x1234')
    && false !== strpos($menu->boot, 'hostless=1') && false === strpos($menu->boot, 'taskinfo=1')
    && false === strpos($menu->boot, 'shutdownforced=1')
);
// #4182: the archive arguments carry the node address in the client's network.
(new \FOG\Managers\NetworkScopeManager())->add([
    'name' => 'Site B', 'description' => '', 'vlan' => null, 'kind' => 'relay', 'interface' => '',
    'network' => '10.0.2.0', 'prefix' => 24, 'rangeStart' => '', 'rangeEnd' => '', 'router' => '',
    'dns' => '', 'leaseTime' => null, 'regProfileID' => null, 'storageNodeIDs' => [], 'enabled' => false,
], 1);
$db->exec("INSERT INTO nodeAddresses (naStorageNodeID, naAddress, naFamily) VALUES (3, '10.0.2.5', 4)");
FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.2.50');
ob_start();
$resume->invoke($menu, $raw);
ob_end_clean();
$checks->check(
    'a hostless archive boot images from the extra address in the scope of the client',
    false !== strpos($menu->boot, 'storageip=10.0.2.5 ') && false !== strpos($menu->boot, 'storage=10.0.2.5:/')
    && false !== strpos($menu->boot, 'ftp=10.0.2.5 ')
    && 0 === preg_match('/(storage|storageip|ftp)=10\.0\.0\.1/', $menu->boot)
);
FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.0.50');
$checkRefusal('hostless deploy refuses an archive with no capture manifest', static function () use ($issueArchive): string {
    return $issueArchive(31);
});
$before = (int)$db->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
$db->exec("CREATE TRIGGER test_fail_archive_source BEFORE INSERT ON imageDeploySources
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced archive source write failure'");
try {
    $issueArchive();
    $checks->check('a source write fault refuses token issuance', false);
} catch (\Exception $error) {
    $checks->check('a source write fault rolls back the task', $before === (int)$db->query('SELECT COUNT(*) FROM tasks')->fetchColumn());
} finally {
    $db->exec('DROP TRIGGER test_fail_archive_source');
}
$first = $issueArchive();
$second = $issueArchive();
$checks->check(
    'a new selection after a power cycle cancels the task the machine left behind',
    !BootToken::taskFor([$hostlessMac], $first)->isValid()
    && BootToken::taskFor([$hostlessMac], $second)->isValid()
);
// A boot NIC in the MAC filter is in no request list, so no retry finds it.
$_POST = ['mac0' => '02:31:29:00:00:09', 'arch' => 'x86_64'];
$_GET = [];
// The node pick asks whether the node is online.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable(): array
    {
        return [true];
    }
});
$queue = new \ReflectionMethod(IpxeBootMenu::class, '_queueHostlessArchive');
$queue->setAccessible(true);
ob_start();
$queue->invoke($menu, new Image(30), 0, 'Archive PXE fixture', new \FOG\Items\TaskType(1), '');
$filtered = (string)ob_get_clean();
$_POST = [];
$checks->check(
    'a filtered boot NIC queues the task under a MAC that the retry can find',
    false !== strpos($filtered, 'param archiveBoot ')
    && $hostlessMac === (string)$db->query('SELECT taskMAC FROM tasks ORDER BY taskID DESC LIMIT 1')->fetchColumn()
);
// The filter drops every address: the task takes the one the machine sent.
FogTestHarness::setStatic('FOGBase', 'requestMacs', []);
FogTestHarness::setStatic('FOGBase', 'postedMacs', ['02:bb:00:00:00:07']);
ob_start();
$queue->invoke($menu, new Image(30), 0, 'Archive PXE fixture', new \FOG\Items\TaskType(1), '');
$allFiltered = (string)ob_get_clean();
$checks->check(
    'with every address filtered, the task takes the posted one',
    false !== strpos($allFiltered, 'param archiveBoot ')
    && '02:bb:00:00:00:07' === (string)$db->query('SELECT taskMAC FROM tasks ORDER BY taskID DESC LIMIT 1')->fetchColumn()
);
// #4182: the holder is in the second storage group of the image, where only
// the scope finds it. Only its extra address puts it in the scope.
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (2, 'second group')");
$db->exec('DELETE FROM imageGroupAssoc WHERE igaImageID = 30');
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (30, 1, 1), (30, 2, 0)');
$db->exec('UPDATE nfsGroupMembers SET ngmGroupID = 2, ngmServeHttps = 0 WHERE ngmID = 3');
$queued = [];
foreach (['10.0.9.50', '10.0.2.50'] as $client) {
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $client);
    ob_start();
    try {
        $queue->invoke($menu, new Image(30), 0, 'Archive PXE fixture', new \FOG\Items\TaskType(1), '');
        $queued[$client] = (int)$db->query('SELECT taskNFSMemberID FROM tasks ORDER BY taskID DESC LIMIT 1')->fetchColumn();
    } catch (DeployRefused $refusal) {
        $queued[$client] = 'refused';
    }
    ob_end_clean();
}
$checks->check(
    'the scope finds the holder of a hostless archive by its extra address: ' . json_encode($queued),
    ['10.0.9.50' => 'refused', '10.0.2.50' => 3] === $queued
);
$checks->finish();
