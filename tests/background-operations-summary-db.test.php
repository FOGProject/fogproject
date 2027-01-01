<?php
/**
 * The Phase 1 counters and schedule use native records and viewer scope.
 */

use FOG\Base\FOGBase;
use FOG\Base\HookManager;
use FOG\Pages\SyncPathManagement;
use FOG\Util\BackgroundOperationOverview;
use FOG\Util\FOGCron;
use FOG\Util\ImageIntegrity;
use FOG\Managers\ImageVerificationManager;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP background operations summary: database unavailable\n";
    exit(0);
}
require_once __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('operations_summary');
$t = new FogChecks();
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (10,'Site A'), (20,'Site B')");
$db->exec(
    "INSERT INTO nfsGroupMembers (ngmID, ngmGroupID, ngmMemberName, ngmHostname,"
    . " ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmIsEnabled) VALUES"
    . " (11,10,'Node A','node-a.example.test','/images','/images','fixture','fixture',1),"
    . " (21,20,'Node B','node-b.example.test','/images','/images','fixture','fixture',1)"
);
$addImage = $db->prepare('INSERT INTO images (imageID,imageName,imagePath,imageGeneration,imageEnabled,imageTypeID,imagePartitionTypeID)'
    . ' VALUES (?,?,?,20,?,1,1)');
for ($id = 1; $id <= 10; $id++) {
    $addImage->execute([$id, "Image $id", "image-$id", 8 === $id ? 0 : 1]);
    $db->exec('INSERT INTO imageGroupAssoc (igaImageID,igaStorageGroupID) VALUES (' . $id . ',' . (10 === $id ? 20 : 10) . ')');
}
$db->exec(
    "INSERT INTO imageVerifications (ivImageID,ivNodeID,ivGeneration,ivState,ivRequested,ivRequestedAt,ivReadAt) VALUES"
    . " (1,11,20,'verified',1,NOW(),NOW()), (2,11,20,'verified',2,NOW(),NOW()),"
    . " (3,11,20,'verified',2,NOW() - INTERVAL 4 HOUR,NOW()),"
    . " (4,11,19,'failed',3,NOW(),NOW()), (5,11,19,'failed',0,NULL,NOW()),"
    . " (6,11,20,'verified',0,NULL,NOW() - INTERVAL 4 DAY),"
    . " (7,11,20,'failed',0,NULL,NOW()), (8,11,20,'pending',1,NOW(),NULL),"
    . " (9,11,20,'failed',0,NULL,NOW())"
);
$refusal = $db->prepare('UPDATE imageVerifications SET ivFailures = ? WHERE ivImageID = 9');
$refusal->execute([ImageVerificationManager::REFUSED]);
$configure = static function (string $schedule, bool $enabled = true): void {
    $settings = [
        'IMAGEVERIFYGLOBALENABLED' => $enabled ? '1' : '0',
        'IMAGEVERIFYSCHEDULE' => $schedule,
        'IMAGEVERIFYSLEEPTIME' => '3600',
        'IMAGEVERIFYVALIDDAYS' => '2',
    ];
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    FogTestHarness::setStatic('FOGBase', '_settingsCache', array_map(static function (string $value): array {
        return ['value' => $value, 'ts' => time()];
    }, $settings));
};
$verify = static function (): array {
    return BackgroundOperationOverview::snapshot()['summary']['image-verification'];
};
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/Chicago');
FogTestHarness::setStatic('FOGBase', '_displayTimeZone', new \DateTimeZone('Asia/Tokyo'));
$cron = '17 15 * * *';
$configure($cron);
$t->check('P1-02: current requests take precedence and expired, disabled, stale and refused copies follow native rules',
    ['queued' => 3, 'completed' => 1, 'failed' => 1, 'running' => null] === $verify()['counts']);
$next = FOGCron::parse($cron, false, time());
$t->check('P1-09: the native installation-zone plan formats as the same instant in the viewer zone',
    $verify()['nextPlannedCheck'] === FOGBase::formatTime(new \DateTime('@' . $next), FOGBase::displayFormat())
    && false !== strpos((string)$verify()['nextPlannedCheck'], 'JST'));
foreach (['', '99 * * * *', '0 0 30 2 *'] as $inactive) {
    $configure($inactive);
    $t->check('P1-08: an empty, invalid or impossible plan provides no time', null === $verify()['nextPlannedCheck']);
}
$configure($cron, false);
$t->check('P1-08: disabling verification removes the plan and the pending work count',
    null === $verify()['nextPlannedCheck'] && 0 === $verify()['counts']['queued']);

$configure($cron);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => [
    'syncpath.view', 'image.view', 'storagegroup.view', 'storagenode.view',
]]);
$manager = new HookManager();
FogTestHarness::setStatic('FOGBase', 'HookManager', $manager);
$hiddenNode = 11;
$manager->register('OBJECT_SCOPE_CHECK', static function ($args) use (&$hiddenNode) {
    if ('storagenode' === $args['node'] && $hiddenNode === (int)$args['id']) {
        $args['allowed'] = false;
    }
});
$t->check('P1-05/P1-08: a visible eligible target needs no prior verification record',
    0 === $verify()['counts']['queued'] && null !== $verify()['nextPlannedCheck']);
$db->exec('UPDATE images SET imageEnabled = 0 WHERE imageID = 10');
$t->check('P1-05/P1-08: hidden targets alone cannot expose a plan', null === $verify()['nextPlannedCheck']);

$snapshot = BackgroundOperationOverview::snapshot();
$notAvailable = array_fill_keys(['queued', 'running', 'completed', 'failed'], null);
$t->check('P1-04: index and replication retain rows without asserting execution counts',
    $notAvailable === $snapshot['summary']['chunk-index']['counts']
    && $notAvailable === $snapshot['summary']['storage-node-image-replication']['counts']);
$t->check('P2 limits: a Phase 1 response carries no new attempt, measurement or service-log fields',
    array_keys($snapshot) === ['rows', 'truncated', 'summary']
    && ['counts', 'nextPlannedCheck'] === array_keys($snapshot['summary']['image-verification'])
    && [] === array_filter(array_column($snapshot['rows'], 'progress')));

$page = new class extends SyncPathManagement {
    use EfdPageStub;

    public function __construct()
    {
    }
};
$db->exec('DROP TABLE imageRestore');
try {
    $page->getOverviewBackgroundOperations();
} catch (EfdSent $response) {
    $t->check('P1-07: a provider failure returns HTTP 500 without partial results', 500 === $response->status && [] === $response->body);
}
$t->finish();
