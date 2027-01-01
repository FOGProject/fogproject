<?php
/**
 * Chunk Index Generation in the scoped background-operation snapshot.
 */

use FOG\Util\BackgroundOperationOverview;
use FOG\Util\ChunkIndexOverview;
use FOG\Util\ImageChunker;

if (!getenv('FOG_TEST_DSN') || PHP_INT_SIZE < 8) {
    echo "SKIP chunk index overview DB: database or 64-bit PHP unavailable\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('chunk_index_overview');
$t = new FogChecks();
$t->check('Empty storage yields an empty snapshot', ['rows' => [], 'truncated' => false] === ChunkIndexOverview::snapshot());

$root = sys_get_temp_dir() . '/fog-chunk-view-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
register_shutdown_function(static function () use ($root) {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($root);
});
FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
$settings = static function (bool $enabled) {
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'IMAGECHUNKINDEX' => ['value' => $enabled ? '1' : '0', 'ts' => time()],
        'IMAGEVERIFYGLOBALENABLED' => ['value' => '1', 'ts' => time()],
    ]);
};
$settings(true);
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (10, 'Local group'), (20, 'Hidden group')");
$node = $db->prepare(
    'INSERT INTO nfsGroupMembers (ngmID, ngmGroupID, ngmMemberName, ngmRootPath, ngmFTPPath, ngmHostname, ngmUser, ngmPass, ngmIsEnabled)'
    . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, '1')"
);
foreach ([[1, 10, 'Local node', '127.0.0.1'], [2, 10, 'Other node', 'remote.invalid'], [3, 20, 'Hidden node', '127.0.0.1']] as $n) {
    [$id, $group, $name, $host] = $n;
    $node->execute([$id, $group, $name, $root, $root, $host, 'test', 'fixture-storage-secret']);
}
$insertImage = $db->prepare(
    'INSERT INTO images (imageID,imageName,imagePath,imageGeneration,imageEnabled,imageTypeID,imagePartitionTypeID,imageOSID)'
    . ' VALUES (?,?,?,2,1,1,1,1)'
);
$addFile = $db->prepare(
    'INSERT INTO imageManifestFiles (imfImageID,imfGeneration,imfPath,imfSize,imfSha256,imfCreatedAt)'
    . ' VALUES (?,2,?,1,?,NOW())'
);
foreach ([1 => 'actual', 2 => 'unverified', 3 => 'unavailable', 4 => 'hidden', 5 => 'without-manifest'] as $id => $name) {
    $insertImage->execute([$id, $name, $name]);
    $db->exec("INSERT INTO imageGroupAssoc (igaImageID,igaStorageGroupID,igaPrimary) VALUES ($id," . (4 === $id ? 20 : 10) . ',1)');
    if (5 !== $id) {
        $addFile->execute([$id, 'payload.img', hash('sha256', 'x')]);
    }
    if (3 !== $id) {
        mkdir("$root/$name");
        file_put_contents("$root/$name/payload.img", 'x');
    }
}
$db->exec("INSERT INTO imageVerifications (ivImageID,ivNodeID,ivGeneration,ivState,ivMessage)"
    . " VALUES (1,1,2,'verified',''), (3,1,2,'failed','verify-private-details')");
$getRows = static function () {
    $records = array_filter(BackgroundOperationOverview::snapshot()['rows'], static function ($row) {
        return 'chunk-index' === $row['operation'];
    });
    $byCopy = [];
    foreach ($records as $row) {
        $byCopy[$row['destination']][$row['image']] = $row;
    }
    return $byCopy;
};
$rows = $getRows();
$t->check('Missing index of a verified generation is awaiting with no live activity claim',
    'awaiting' === $rows['Local node']['actual']['status']
    && null === $rows['Local node']['actual']['progress']
    && null === $rows['Local node']['actual']['requested']
    && null === $rows['Local node']['actual']['lastSuccess']
    && 2 === $rows['Local node']['actual']['targetGeneration']);
$t->check('An unverified copy can have a missing index without an eligibility claim',
    'missing' === $rows['Local node']['unverified']['status']);
$t->check('The monitor keeps remote, unreadable and unrecorded states unknown',
    'unknown' === $rows['Other node']['actual']['status']
    && 'unknown' === $rows['Local node']['unavailable']['status']
    && 'unknown' === $rows['Local node']['without-manifest']['status']);
$t->check('Verification failure does not become an indexing failure or expose its diagnostic',
    null === $rows['Local node']['unavailable']['message']
    && false === strpos(json_encode($rows), 'verify-private-details')
    && false === strpos(json_encode($rows), 'fixture-storage-secret'));
$chunker = new ImageChunker($root);
$chunker->indexFile('actual', 'payload.img');
$t->check('The native indexer publishes a header the overview observes',
    'indexed' === $getRows()['Local node']['actual']['status']);
file_put_contents("$root/actual/payload.img", 'new contents');
$t->check('Native metadata mismatch marks rebuild required', 'outdated' === $getRows()['Local node']['actual']['status']);
$settings(false);
$t->check('A disabled indexing configuration is explicit', 'disabled' === $getRows()['Local node']['actual']['status']);
$settings(true);

// An image on a storage pool (#3996). The main folder has a folder of the same
// name with an index that is outdated, and the FTP path of the pool has nothing.
$selects = static function () use ($db): int {
    $count = static function () use ($db): int {
        return (int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
    };
    $before = $count();
    ChunkIndexOverview::snapshot();
    return $count() - $before;
};
FogTestHarness::holdStorageEpochRead();
$t->check('The list needs two queries', 2 === $selects());
$withoutPools = $getRows();
$pool = "$root/data pool";
$db->prepare(
    'INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, snpFilesystemUUID) VALUES'
    . " (1, 1, ?, ?, 1, NULL), (2, 1, ?, '/not-there', NULL, 'aaaa-0002'), (3, 1, '/off', '/off', NULL, 'aaaa-0003')"
)->execute([$root, $root, $pool]);
$t->check('Pools that no image uses do not change the list', $withoutPools === $getRows());
$db->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 1, 2), (2, 1, 2)');
mkdir("$pool/actual", 0700, true);
file_put_contents("$pool/actual/payload.img", 'x');
$status = static function (string $image, string $node = 'Local node') use ($getRows): string {
    return $getRows()[$node][$image]['status'];
};
$t->check('An image on a pool has no index there yet', 'awaiting' === $status('actual'));
(new ImageChunker($pool))->indexFile('actual', 'payload.img');
$t->check('The index in the pool is found, not the one in the main folder', 'indexed' === $status('actual'));
$t->check('An image that is not in its pool is unknown', 'unknown' === $status('unverified'));
$t->check('The other node keeps its own folder', 'unknown' === $status('actual', 'Other node'));
$t->check('The placements need no query of their own', 2 === $selects());
$db->exec('UPDATE imageOnNode SET ionMoving = 1 WHERE ionImageID = 1');
$t->check('An image that moves is unknown', 'unknown' === $status('actual'));
$db->exec('UPDATE imageOnNode SET ionMoving = 0, ionPathID = 3 WHERE ionImageID = 1');
$db->exec('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = 3');
$t->check('An image whose pool is off is disabled, and no other one is',
    'disabled' === $status('actual') && 'unknown' === $status('unverified'));
$db->exec('RENAME TABLE imageOnNode TO gone_imageOnNode');
$t->check('A failed query is an error of the list', null === ChunkIndexOverview::snapshot());
$db->exec('RENAME TABLE gone_imageOnNode TO imageOnNode');
$db->exec('DELETE FROM imageOnNode');
$db->exec('DELETE FROM storageNodePaths');

$permissions = ['syncpath.view', 'image.view', 'storagegroup.view', 'storagenode.view'];
foreach ($permissions as $missing) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => array_diff($permissions, [$missing])]);
    $t->check("Chunk index rejects viewers lacking $missing",
        !isset(BackgroundOperationOverview::operations()['chunk-index']) && [] === ChunkIndexOverview::snapshot()['rows']);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
FogTestHarness::setStatic('FOGBase', 'HookManager', new class {
    public function hasListeners($event)
    {
        return false;
    }

    public function processEvent($event, $args = [])
    {
        $excluded = ['image' => 2, 'storagegroup' => 20, 'storagenode' => 2];
        if ('API_SCOPE_WHERE' === $event && isset($excluded[$args['classname']])) {
            $args['where'] = $args['idExpr'] . ' <> ' . $excluded[$args['classname']];
        }
    }
});
$rows = $getRows();
$t->check('Image, storage node and storage group are scoped before checking files',
    ['Local node'] === array_keys($rows) && !isset($rows['Local node']['unverified']));

for ($i = 0; $i < 512; $i++) {
    $addFile->execute([1, 'extra-' . $i, hash('sha256', 'x')]);
}
$t->check('A clipped manifest is unknown rather than partially classified',
    ChunkIndexOverview::snapshot()['truncated'] && 'unknown' === $getRows()['Local node']['actual']['status']);
$t->finish();
