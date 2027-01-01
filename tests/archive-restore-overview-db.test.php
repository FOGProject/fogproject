<?php
/**
 * Native archive and restore records in the background operations snapshot.
 */

use FOG\Util\BackgroundOperationOverview;
use FOG\Util\ImageArchiveOverview;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageRestoreOverview;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archive and restore overview DB: database unavailable\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('archive_restore_overview');
$t = new FogChecks();
$empty = ['rows' => [], 'truncated' => false];
$t->check('Empty native record sets yield empty snapshots',
    $empty + ['counts' => ['queued' => 0, 'completed' => 0]] === ImageArchiveOverview::snapshot()
    && $empty + ['counts' => ['queued' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0]]
        === ImageRestoreOverview::snapshot());

$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (10, 'First group'), (20, 'Second group')");
$db->exec("INSERT INTO nfsGroupMembers"
    . " (ngmID, ngmGroupID, ngmMemberName, ngmRootPath, ngmFTPPath, ngmHostname, ngmUser, ngmPass)"
    . " VALUES (11,10,'First node','/unmounted','/unmounted','first.invalid','fixture','fixture-secret'),"
    . " (12,10,'Peer node','/unmounted','/unmounted','peer.invalid','fixture','fixture-secret'),"
    . " (21,20,'Second node','/unmounted','/unmounted','second.invalid','fixture','fixture-secret')");
$insertImage = $db->prepare(
    'INSERT INTO images (imageID,imageName,imagePath,imageGeneration,imageEnabled,imageTypeID,imagePartitionTypeID)'
    . ' VALUES (?,?,?,20,?,1,1)'
);
foreach ([1 => 'Source', 2 => 'Restored', 3 => 'Private', 4 => 'Queued target'] as $id => $image) {
    $insertImage->execute([$id, $image, strtolower($image), 4 === $id ? 0 : 1]);
}
$db->exec("INSERT INTO imageArchive (iaID,iaImageID,iaGeneration,iaNodeID,iaState,iaPendingPath,iaCreated) VALUES"
    . " (1,1,1,11,'pending','/fixture/pending','2026-01-02 03:04:05'), (2,1,2,12,'archived','',NOW()),"
    . " (3,1,3,21,'broken','',NOW()), (4,1,4,0,'deleting','',NOW()), (5,3,5,11,'archived','',NOW()),"
    . " (6,1,6,11,'future-state','',NOW())");
$message = '<img src=x onerror=alert(1)> & "restore error"';
$insertRestore = $db->prepare(
    'INSERT INTO imageRestore (irSourceImageID,irGeneration,irNewImageID,irState,irMessage,irCreated)'
    . ' VALUES (?,?,?,?,?,?)'
);
$now = '2026-01-02 04:05:06';
foreach ([
    [1, 1, 4, 'queued', '', $now],
    [1, 2, 2, 'running', '', $now],
    [1, 3, 2, 'placing', '', $now],
    [1, 4, 2, 'done', '', $now],
    [1, 5, 2, 'failed', $message, $now],
    [1, 6, 3, 'queued', '', $now],
    [3, 5, 2, 'queued', '', $now],
] as $restore) {
    $insertRestore->execute($restore);
}
$db->exec("INSERT INTO imageDeploySources (idsArchiveID,idsOwnerType,idsOwnerID,idsRoot,idsSettings)"
    . " VALUES (2,'task',123,'/fixture/deploy','{}')");

$rowsFor = static function (string $operation): array {
    $rows = BackgroundOperationOverview::snapshot()['rows'];
    $visible = array_filter($rows, static function (array $row) use ($operation): bool {
        return $operation === $row['operation'];
    });
    return array_column($visible, null, 'sourceGeneration');
};
$archive = $rowsFor('image-archive');
$restores = $rowsFor('image-restore');
$summary = BackgroundOperationOverview::snapshot()['summary'];
$t->check('P1-03: diagnoses are excluded and missing archive associations retain unrestricted history',
    ['queued' => 1, 'completed' => 2, 'running' => null, 'failed' => null] === $summary['image-archive']['counts']
    && ['queued' => 3, 'running' => 2, 'completed' => 1, 'failed' => 1] === $summary['image-restore']['counts']);
$t->check('Archive states and their generation, node and group come from the native records',
    'pending' === $archive[1]['status'] && ImageIntegrity::timeDisplay('2026-01-02 03:04:05') === $archive[1]['recordedAt']
    && 'archived' === $archive[2]['status'] && 'Peer node' === $archive[2]['source']
    && 'First group' === $archive[2]['sourceGroup'] && 'broken' === $archive[3]['status']
    && 'deleting' === $archive[4]['status'] && null === $archive[4]['source']
    && 'unknown' === $archive[6]['status']);
$t->check('Restore states come from requests, including disabled targets and retained failure history',
    'Queued target' === $restores[1]['targetImage'] && 'queued' === $restores[1]['status']
    && 'running' === $restores[2]['status'] && 'placing' === $restores[3]['status']
    && 'done' === $restores[4]['status'] && null === $restores[4]['source']
    && count(ImageRestoreOverview::snapshot()['rows']) === 7);
$failed = array_column(ImageRestoreOverview::snapshot()['rows'], 'message', 'status');
$t->check('Missing archive metadata and recorded failure are preserved',
    'failed' === $restores[5]['status'] && null === $restores[5]['source']
    && $message === $failed['failed'] && ImageIntegrity::timeDisplay($now) === $restores[5]['recordedAt']);
$t->check('Stored states do not imply progress or completion timestamps',
    null === $archive[2]['lastSuccess'] && null === $archive[2]['progress']
    && null === $restores[2]['progress'] && null === $restores[3]['progress']
    && null === $restores[4]['lastSuccess'] && null === $restores[4]['targetGeneration']
    && false === strpos(json_encode($archive), 'fixture-secret')
    && false === strpos(json_encode($archive), '/fixture/pending'));

$t->check('The recorded time is in the time zone and format of the viewer; got ' . $archive[1]['recordedAt'],
    1 === preg_match('/ [A-Z+-][A-Z0-9:+-]*$/', $archive[1]['recordedAt']));

$permissions = ['syncpath.view', 'image.view', 'storagegroup.view', 'storagenode.view'];
foreach ($permissions as $missing) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => array_diff($permissions, [$missing])]);
    $operations = BackgroundOperationOverview::operations();
    $t->check("Both providers require $missing",
        !isset($operations['image-archive']) && !isset($operations['image-restore'])
        && $empty === ImageArchiveOverview::snapshot() && $empty === ImageRestoreOverview::snapshot());
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
FogTestHarness::setStatic('FOGBase', 'HookManager', new class {
    public function hasListeners($event)
    {
        return false;
    }

    public function processEvent($event, $args = [])
    {
        $excluded = ['image' => 3, 'storagegroup' => 20, 'storagenode' => 12];
        if ('API_SCOPE_WHERE' === $event && isset($excluded[$args['classname']])) {
            $args['where'] = $args['idExpr'] . ' <> ' . $excluded[$args['classname']];
        }
    }
});
$t->check('Object scopes cover source and target images, nodes and groups before the result limit',
    [6, 1] === array_keys($rowsFor('image-archive')) && [1] === array_keys($rowsFor('image-restore')));

$selectCount = static function () use ($db): int {
    return (int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
};
FogTestHarness::holdStorageEpochRead();
$before = $selectCount();
ImageArchiveOverview::snapshot();
ImageRestoreOverview::snapshot();
$t->check('Each archive or restore refresh uses a bounded row read and one aggregate',
    4 === $selectCount() - $before);

$insertArchive = $db->prepare(
    "INSERT INTO imageArchive (iaImageID,iaGeneration,iaNodeID,iaState) VALUES (1,?,11,'archived')"
);
for ($generation = 100; $generation <= 100 + BackgroundOperationOverview::ROW_LIMIT; $generation++) {
    $insertArchive->execute([$generation]);
    $insertRestore->execute([1, $generation, 2, 'done', '', $now]);
}
$archiveSnapshot = ImageArchiveOverview::snapshot();
$restoreSnapshot = ImageRestoreOverview::snapshot();
$t->check('Both reads return a capped, newest-first snapshot and report truncation',
    $archiveSnapshot['truncated'] && $restoreSnapshot['truncated'] && BackgroundOperationOverview::snapshot()['truncated']
    && BackgroundOperationOverview::ROW_LIMIT === count($archiveSnapshot['rows'])
    && BackgroundOperationOverview::ROW_LIMIT === count($restoreSnapshot['rows'])
    && 100 + BackgroundOperationOverview::ROW_LIMIT === $archiveSnapshot['rows'][0]['sourceGeneration']
    && 100 + BackgroundOperationOverview::ROW_LIMIT === $restoreSnapshot['rows'][0]['sourceGeneration']);

// The newest records fill more than the limit and are all out of scope.
for ($generation = 5000; $generation <= 5000 + BackgroundOperationOverview::ROW_LIMIT; $generation++) {
    $db->exec("INSERT INTO imageArchive (iaImageID,iaGeneration,iaNodeID,iaState) VALUES (3,$generation,11,'archived')");
    $insertRestore->execute([1, 100, 3, 'done', '', $now]);
}
$t->check('Rows out of scope do not use up the limit',
    100 + BackgroundOperationOverview::ROW_LIMIT === (ImageArchiveOverview::snapshot()['rows'][0]['sourceGeneration'] ?? 0)
    && 100 + BackgroundOperationOverview::ROW_LIMIT === (ImageRestoreOverview::snapshot()['rows'][0]['sourceGeneration'] ?? 0));
$t->check('P1-06: aggregates include the uncapped authorized population and exclude hidden identities',
    ['queued' => 1, 'completed' => 1001] === ImageArchiveOverview::snapshot()['counts']
    && ['queued' => 1, 'running' => 0, 'completed' => 1001, 'failed' => 0] === ImageRestoreOverview::snapshot()['counts']);

$t->finish();
