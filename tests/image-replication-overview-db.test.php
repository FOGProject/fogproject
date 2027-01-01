<?php
/**
 * The replication provider reads the observation used by Image Integrity.
 */

use FOG\Items\Image;
use FOG\Managers\ImageVerificationManager;
use FOG\Util\BackgroundOperationOverview;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageReplicationOverview;
use FOG\Util\StoragePaths;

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
    . " VALUES (51,12,'/default-a','/default-a',1,1),(52,12,'/assigned-a','/assigned-a',NULL,1),"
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
    'Pool #52' === $byNode['Replica A']['configuredPool']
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

// ---- a storage pool that is turned off (#4353) ---------------------------------
// Node 21 is the master of the source group now, and node 11 is a target.
$pool = static function (int $id, int $enabled) use ($db): void {
    $db->exec("UPDATE storageNodePaths SET snpEnabled = $enabled WHERE snpID = $id");
};
$off = static function (string $path): string {
    return "The storage pool $path is turned off.";
};
$isOff = static function (array $row, string $path) use ($off): bool {
    return 'refused' === $row['status'] && $off($path) === $row['message'] && null === $row['sourceGeneration']
        && null === $row['lastAttempt'] && null === $row['lastAttempt__display'];
};
$db->exec('DELETE FROM imageVerifications');
$on = $rows();
$t->check('No pool is off: no node waits for one', [] === StoragePaths::offPools(1));
$pool(52, 0);
$byNode = $rows();
$t->check('An assigned pool that is off is the reason why the copy waits, and it has no time and no generation',
    'Pool #52 (disabled)' === $byNode['Replica A']['configuredPool'] && $isOff($byNode['Replica A'], '/assigned-a')
    && 8 === $byNode['Replica A']['targetGeneration']
    && $on['Replica B'] === $byNode['Replica B'] && $on['Primary master'] === $byNode['Primary master']);
$t->check('The image page reads the same node and path', [12 => '/assigned-a'] === StoragePaths::offPools(1));
$tab = new \ReflectionMethod(\FOG\Pages\ImageManagement::class, '_integrityRows');
$tab->setAccessible(true);
$waits = static function () use ($tab): array {
    return array_column($tab->invoke(null, 1), 'wait', 'nodeID');
};
$t->check('The Integrity tab shows the same text on the row of that node only', [12 => $off('/assigned-a')] === $waits());

$manager->markRefused(1, 12, 'deleted');
$t->check('It comes before a stored refusal', $isOff($rows()['Replica A'], '/assigned-a'));
$manager->record(1, 12, ['generation' => 8, 'state' => 'failed', 'failures' => $found]);
$manager->markRefused(1, 12, 'live');
$t->check('And before the refusal of a copy with problems, on both pages',
    1 === (int)$db->query('SELECT COUNT(*) FROM imageCopyWaits')->fetchColumn()
    && $isOff($rows()['Replica A'], '/assigned-a') && [12 => $off('/assigned-a')] === $waits());
$db->exec('DELETE FROM imageCopyWaits');
foreach (['failed', 'pending', 'pulling', 'unavailable'] as $is) {
    $manager->record(1, 12, ['generation' => 8, 'state' => $is, 'failures' => null]);
    $t->check("A row of the current generation in the state $is is no copy", $isOff($rows()['Replica A'], '/assigned-a'));
}
$manager->record(1, 12, ['generation' => 7, 'state' => 'verified', 'readAt' => date('Y-m-d H:i:s')]);
$t->check('A verified copy of a prior generation is no copy', $isOff($rows()['Replica A'], '/assigned-a'));
$manager->record(1, 12, ['generation' => 8]);
$row = $rows()['Replica A'];
$t->check('A verified copy of the current generation stays verified',
    'verified' === $row['status'] && null === $row['message'] && 8 === $row['sourceGeneration'] && [] === $waits());
FogTestHarness::setStatic('FOGBase', '_settingsCache', ['IMAGEVERIFYVALIDDAYS' => ['value' => '30', 'ts' => time()]]);
$manager->record(1, 12, ['readAt' => '2000-01-01 00:00:00']);
$row = $rows()['Replica A'];
$t->check('An expired copy of the current generation keeps its state',
    'expired' === array_column(ImageIntegrity::rows(1), 'state', 'nodeID')[12]
    && 'unknown' === $row['status'] && null === $row['message'] && [] === $waits());
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$db->exec('DELETE FROM imageVerifications');

$db->exec('UPDATE imageOnNode SET ionMoving = 1');
$row = $rows()['Replica A'];
$t->check('An image that is being moved does not wait for its pool',
    'unknown' === $row['status'] && null === $row['message'] && [] === StoragePaths::offPools(1));
$db->exec('UPDATE imageOnNode SET ionMoving = 0');
$db->exec('UPDATE nfsGroupMembers SET ngmIsExternal = 1 WHERE ngmID = 12');
$row = $rows()['Replica A'];
$t->check('An external node does not wait for a pool',
    'unknown' === $row['status'] && null === $row['message'] && [] === StoragePaths::offPools(1));
$db->exec('UPDATE nfsGroupMembers SET ngmIsExternal = 0 WHERE ngmID = 12');
$db->exec('UPDATE nfsGroupMembers SET ngmIsEnabled = 0 WHERE ngmID = 12');
$t->check('A disabled storage node is no target', !isset($rows()['Replica A']) && [] === StoragePaths::offPools(1));
$db->exec('UPDATE nfsGroupMembers SET ngmIsEnabled = 1 WHERE ngmID = 12');
foreach (['imageEnabled', 'imageReplicate'] as $column) {
    $db->exec("UPDATE images SET $column = 0 WHERE imageID = 1");
    $t->check("An image with $column = 0 has no target", [] === $rows() && [] === StoragePaths::offPools(1));
    $db->exec("UPDATE images SET $column = 1 WHERE imageID = 1");
}

$pool(52, 1);
$t->check('When the pool is turned on again, the rows are as before',
    $on === $rows() && 'Pool #52' === $on['Replica A']['configuredPool'] && 'unknown' === $on['Replica A']['status']
    && null === $on['Replica A']['message'] && [] === $waits());

$pool(53, 0);
$byNode = $rows();
$t->check('An image with no assignment waits for the default pool of the node',
    'Pool #53 (disabled)' === $byNode['Replica B']['configuredPool'] && $isOff($byNode['Replica B'], '/default-b')
    && [13 => '/default-b'] === StoragePaths::offPools(1) && [13 => $off('/default-b')] === $waits());
$db->exec("UPDATE storageNodePaths SET snpPath = '' WHERE snpID = 53");
$row = $rows()['Replica B'];
$t->check('A pool with no path is not the reason', 'unknown' === $row['status'] && null === $row['message']
    && [] === StoragePaths::offPools(1));
$db->exec("UPDATE storageNodePaths SET snpPath = '/default-b' WHERE snpID = 53");
$pool(53, 1);
$pool(51, 0);
$t->check('A default pool that is off does not count for an image that is assigned to another pool',
    $on === $rows() && [] === StoragePaths::offPools(1));
$pool(51, 1);
// Each master has a default pool that is off, and so has a node of a group
// that does not hold the image.
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (30,'Other')");
$db->exec("INSERT INTO nfsGroupMembers"
    . " (ngmID,ngmGroupID,ngmMemberName,ngmRootPath,ngmFTPPath,ngmHostname,ngmUser,ngmPass,ngmIsMasterNode,ngmIsEnabled)"
    . " VALUES (31,30,'Other node','/images','/images','five.invalid','fixture','fixture-secret',0,1)");
$db->exec("INSERT INTO storageNodePaths (snpID,snpNodeID,snpPath,snpFtpPath,snpDefault,snpEnabled)"
    . " VALUES (61,11,'/default-m','/default-m',1,0),(62,21,'/default-s','/default-s',1,0),(63,31,'/default-o','/default-o',1,0)");
$t->check('The master of the source group is no target, and another master is',
    $isOff($rows()['Primary master'], '/default-m') && !isset($rows()['Secondary master'])
    && [11 => '/default-m'] === StoragePaths::offPools(1) && [11 => $off('/default-m')] === $waits());
$db->exec('DELETE FROM storageNodePaths WHERE snpID > 60');
$db->exec('DELETE FROM nfsGroupMembers WHERE ngmID = 31');
$db->exec('DELETE FROM nfsGroups WHERE ngID = 30');
$row = $rows()['Primary master'];
$t->check('A node with no pool has nothing that can be off',
    null === $row['configuredPool'] && 'unknown' === $row['status'] && null === $row['message']
    && $on === $rows() && [] === StoragePaths::offPools(1));

$permissions = ['syncpath.view', 'image.view', 'storagegroup.view', 'storagenode.view'];
foreach ($permissions as $missing) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => array_diff($permissions, [$missing])]);
    $t->check("The provider requires $missing",
        !isset(BackgroundOperationOverview::operations()[$operation]) && [] === $rows());
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
$scope = new class {
    public function hasListeners($event)
    {
        return false;
    }

    public $enabled = false;
    public $allowed = ['image' => '= 1', 'storagegroup' => '<> 0', 'storagenode' => 'NOT IN (13,21)'];

    public function processEvent($event, $args = [])
    {
        if (!$this->enabled || 'API_SCOPE_WHERE' !== $event) {
            return;
        }
        if (isset($this->allowed[$args['classname']])) {
            $args['where'] = $args['idExpr'] . ' ' . $this->allowed[$args['classname']];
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
$pool(52, 0);
$t->check('A user who may see the node reads the path of its pool that is off', $isOff($rows()['Replica A'], '/assigned-a'));
$all = $scope->allowed;
foreach (['storagenode' => 'NOT IN (12,13,21)', 'storagegroup' => '<> 10'] as $class => $rule) {
    $scope->allowed = [$class => $rule] + $all;
    $snapshot = ImageReplicationOverview::snapshot();
    $t->check("A user who may not see the $class gets no row and no path",
        !in_array('Replica A', array_column($snapshot['rows'], 'destination'), true)
        && false === strpos(json_encode($snapshot, JSON_THROW_ON_ERROR), 'assigned-a'));
}
$t->finish();
