<?php
/**
 * The replication provider reads the observation used by Image Integrity.
 */

use FOG\Items\Image;
use FOG\Managers\ImageVerificationManager;
use FOG\Util\BackgroundOperationOverview;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageReplicationOverview;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image replication overview: database unavailable\n";
    exit(0);
}
require_once __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('replication_overview');
$t = new FogChecks();
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (10,'Primary'),(20,'Secondary')");
$db->exec("INSERT INTO nfsGroupMembers"
    . " (ngmID,ngmGroupID,ngmMemberName,ngmRootPath,ngmFTPPath,ngmHostname,ngmUser,ngmPass,ngmIsMasterNode,ngmIsEnabled)"
    . " VALUES (11,10,'Primary master','/images','/images','one.invalid','fixture','fixture-secret',1,1),"
    . " (12,10,'Replica A','/images','/images','two.invalid','fixture','fixture-secret',0,1),"
    . " (13,10,'Replica B','/images','/images','three.invalid','fixture','fixture-secret',0,1),"
    . " (21,20,'Secondary master','/images','/images','four.invalid','fixture','fixture-secret',1,1)");
$db->exec("INSERT INTO storageNodePaths (snpID,snpNodeID,snpPath,snpFtpPath,snpDefault,snpEnabled)"
    . " VALUES (51,12,'/default-a','/default-a',1,1),(52,12,'/assigned-a','/assigned-a',NULL,0),"
    . " (53,13,'/default-b','/default-b',1,1)");
$insertImage = $db->prepare('INSERT INTO images'
    . ' (imageID,imageName,imagePath,imageGeneration,imageEnabled,imageReplicate,imageTypeID,imagePartitionTypeID)'
    . " VALUES (?,?,'example-image',7,1,1,1,1)");
$insertGroup = $db->prepare('INSERT INTO imageGroupAssoc'
    . ' (igaImageID,igaStorageGroupID,igaPrimary,igaNewest) VALUES (?,?,?,?)');
$insertImage->execute([1, 'Visible image']);
$insertGroup->execute([1, 10, 1, 0]);
$insertGroup->execute([1, 20, 0, 0]);
$db->exec('INSERT INTO imageOnNode (ionImageID,ionNodeID,ionPathID) VALUES (1,12,52)');

$operation = 'storage-node-image-replication';
$t->check('The sixth provider is advertised', isset(BackgroundOperationOverview::operations()[$operation]));
$rows = static function (): array {
    return array_column(ImageReplicationOverview::snapshot()['rows'] ?? [], null, 'destination');
};
$byNode = $rows();
$t->check('One row per target, with source-group and local-master topology',
    ['Replica A', 'Replica B', 'Secondary master'] === array_keys($byNode)
    && 'Primary master' === $byNode['Replica A']['configuredSource']
    && 'Primary master' === $byNode['Secondary master']['configuredSource']);
$t->check('Pool configuration does not confirm a wait or a copy',
    'Pool #52 (disabled)' === $byNode['Replica A']['configuredPool']
    && 'Pool #53' === $byNode['Replica B']['configuredPool']
    && 'unknown' === $byNode['Replica A']['status'] && null === $byNode['Replica A']['message']
    && 7 === $byNode['Replica A']['targetGeneration'] && null === $byNode['Replica A']['sourceGeneration']);

$manager = new ImageVerificationManager();
$manager->markRefused(1, 12, 'deleted');
$byNode = $rows();
$integrity = array_column(ImageIntegrity::rows(1), null, 'nodeID');
$t->check('The native Recently Deleted reason is shared with the image view and confined to its target',
    'refused' === $byNode['Replica A']['status']
    && 7 === $byNode['Replica A']['sourceGeneration']
    && Image::refusalText('deleted', 'example-image') === $byNode['Replica A']['message']
    && $integrity[12]['message'] === $byNode['Replica A']['message']
    && 'unknown' === $byNode['Replica B']['status']);
// The table sorts by the stored time and shows the text (#4293).
$t->check('Only a refused row has a last attempt, as a sortable time and as text',
    1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)$byNode['Replica A']['lastAttempt'])
    && $integrity[12]['lastAttempt'] === $byNode['Replica A']['lastAttempt']
    && $integrity[12]['lastAttempt__display'] === $byNode['Replica A']['lastAttempt__display']
    && '' !== $byNode['Replica A']['lastAttempt__display']
    && null === $byNode['Replica B']['lastAttempt'] && null === $byNode['Replica B']['lastAttempt__display']);
// The row of a copy with the problems of a check keeps them, and the overview
// shows the refusal too (#4338).
$found = '{"count":1,"items":[{"path":"d1p1.img","problem":"checksum"}]}';
foreach (['failed', 'pending', 'pulling', 'unavailable'] as $is) {
    $manager->record(1, 13, ['generation' => 7, 'state' => 'failed', 'failures' => $found, 'message' => 'a check']);
    $manager->record(1, 13, ['state' => $is]);
    $before = $rows()['Replica B'];
    $manager->markRefused(1, 13, 'live');
    $during = $rows()['Replica B'];
    $blocked = $manager->sourceFailed(1, 13, 7);
    $manager->clearRefused(1, 13);
    $t->check("The overview shows the refusal of a copy with problems, $is, until it ends",
        'refused' !== $before['status'] && null === $before['message']
        && 'refused' === $during['status'] && 7 === $during['sourceGeneration']
        && Image::refusalText('live', 'example-image') === $during['message']
        && 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)$during['lastAttempt'])
        && '' !== (string)$during['lastAttempt__display']
        && $before === $rows()['Replica B']
        && $blocked && $manager->sourceFailed(1, 13, 7));
}
$manager->markRefused(1, 13, 'live');
$seen = [$rows()['Replica B']['status']];
$db->exec("UPDATE imageCopyWaits SET icwLastReport = '2000-01-01 00:00:00'");
$seen[] = $rows()['Replica B']['status'];
$t->check('A refusal that no pass reports any more is not shown', ['refused', 'unknown'] === $seen);
$db->exec('DELETE FROM imageCopyWaits');
$manager->markRefused(1, 13, 'live');
$manager->record(1, 13, ['state' => 'verified', 'failures' => null, 'readAt' => date('Y-m-d H:i:s')]);
$t->check('A copy that a check confirms shows no refusal',
    'verified' === $rows()['Replica B']['status'] && null === $rows()['Replica B']['message']);
$manager->record(1, 13, ['state' => 'failed', 'failures' => $found]);
$db->exec("UPDATE imageCopyWaits SET icwReason = 'reading'");
$t->check('A wait of a storage pool is no refusal',
    'unknown' === $rows()['Replica B']['status'] && null === $rows()['Replica B']['message']);
$db->exec('DELETE FROM imageCopyWaits');
$db->exec('DELETE FROM imageVerifications WHERE ivNodeID = 13');
$db->exec('UPDATE images SET imageGeneration = 8 WHERE imageID = 1');
$byNode = $rows();
$t->check('A prior generation cannot confirm a current wait',
    'unknown' === $byNode['Replica A']['status'] && null === $byNode['Replica A']['message']
    && 8 === $byNode['Replica A']['targetGeneration'] && null === $byNode['Replica A']['sourceGeneration']);
$db->exec('UPDATE imageGroupAssoc SET igaNewest = 1 WHERE igaImageID = 1 AND igaStorageGroupID = 20');
$byNode = $rows();
$t->check('A source change updates configured edges without attributing old status to the new source',
    'Secondary master' === $byNode['Primary master']['configuredSource']
    && 'Primary master' === $byNode['Replica A']['configuredSource']
    && !isset($byNode['Secondary master']));

$permissions = ['syncpath.view', 'image.view', 'storagegroup.view', 'storagenode.view'];
foreach ($permissions as $missing) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => array_diff($permissions, [$missing])]);
    $t->check("The provider requires $missing",
        !isset(BackgroundOperationOverview::operations()[$operation]) && [] === $rows());
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
$scope = new class {
    public $enabled = false;

    public function processEvent($event, $args = [])
    {
        if (!$this->enabled || 'API_SCOPE_WHERE' !== $event) {
            return;
        }
        $allowed = ['image' => '= 1', 'storagegroup' => '<> 0', 'storagenode' => 'NOT IN (13,21)'];
        if (isset($allowed[$args['classname']])) {
            $args['where'] = $args['idExpr'] . ' ' . $allowed[$args['classname']];
        }
    }
};
FogTestHarness::setStatic('FOGBase', 'HookManager', $scope);
$limit = BackgroundOperationOverview::ROW_LIMIT;
for ($i = 2; $i <= $limit + 2; $i++) {
    $insertImage->execute([$i, sprintf('Hidden image %05d', $i)]);
    $insertGroup->execute([$i, 10, 1, 0]);
}
$snapshot = ImageReplicationOverview::snapshot();
$t->check('The shared cap detects truncation',
    $limit === count($snapshot['rows']) && $snapshot['truncated']);
$scope->enabled = true;
$snapshot = ImageReplicationOverview::snapshot();
$t->check('Hidden images, targets and sources do not use slots',
    !$snapshot['truncated'] && ['Replica A'] === array_column($snapshot['rows'], 'destination'));
$json = json_encode($snapshot, JSON_THROW_ON_ERROR);
$t->check('A scoped snapshot exposes no credentials, addresses, paths, or hidden nodes',
    false === strpos($json, 'fixture-secret') && false === strpos($json, '.invalid')
    && false === strpos($json, 'assigned-a') && false === strpos($json, 'Secondary master'));
$t->finish();
