<?php
/**
 * An archived unicast task requires its exact Ready source at every handoff.
 */

use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Items\StorageNode;
use FOG\Managers\ImageArchiveManager;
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
// stays 0, compression -1 uses FOG_PIGZ_COMP, and a null OS is osid=0. The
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
    '0' === $last('imgFormat') && '-6' === $last('PIGZ_COMP') && '0' === $last('osid')
    && '.chunks/fog-archived-unicast-test/deploy/21' === $last('img'));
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
$checks->finish();
