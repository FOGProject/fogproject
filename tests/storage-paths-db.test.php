<?php
/**
 * Named storage pool migration and transactional placement tests.
 *
 * PHP version 7.4+
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage paths DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Service\ImageSize;
use FOG\Util\StoragePaths;

$pdo = efdBoot('storage_paths');
$t = new FogChecks();
$pdo->exec('DROP TABLE IF EXISTS imageOnNode');
$pdo->exec('DROP TABLE IF EXISTS storageNodePaths');
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'first'), (2, 'second')");
$pdo->exec(
    "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, "
    . "ngmHostname, ngmIsExternal, ngmUser) VALUES (1, 'native', 1, '/legacy/images/', '/ftp/images', '192.0.2.10', 0, 'test'), "
    . "(2, 'external', 1, '/nas', '/nas-ftp', '192.0.2.20', 1, 'test'), "
    . "(3, 'peer', 2, '/peer', '/peer', '192.0.2.30', 0, 'test')"
);
$pdo->exec(
    "INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) VALUES "
    . "(1, 'implicit', 'implicit', 1, 1), (2, 'explicit', 'explicit', 1, 1), "
    . "(3, 'other-group', 'other-group', 1, 1), (4, 'new-image', 'new-image', 1, 1), (5, 'archived', 'archived', 1, 1)"
);
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID) VALUES (1, 1), (2, 1), (3, 2)');
$pdo->exec('INSERT INTO imageVerifications (ivImageID, ivNodeID) VALUES (5, 1)');
$pdo->exec('ALTER TABLE imageArchive DROP COLUMN iaPathID');
$pdo->exec('ALTER TABLE imageArchiveStats DROP PRIMARY KEY, DROP COLUMN iasStoreID, ADD PRIMARY KEY (iasNodeID)');
$pdo->exec('ALTER TABLE imageArchiveStats ADD CONSTRAINT fk_imageArchiveStats_iasNodeID '
    . 'FOREIGN KEY (iasNodeID) REFERENCES nfsGroupMembers (ngmID) ON DELETE CASCADE');
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState) VALUES (5, 10, 1, 'archived')");
$pdo->exec('INSERT INTO imageArchiveStats (iasNodeID, iasChunks) VALUES (1, 23)');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3128-storage-paths.php';
$run = static function () use ($pdo, $step) {
    foreach ($step['run']() as $statement) {
        if (is_callable($statement)) {
            $statement();
        } else {
            $pdo->exec($statement);
        }
    }
};
$run();
$run();
$archiveStep = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3128-historical-archive-path.php';
$statsKey = static function () use ($pdo): string {
    return (string)$pdo->query(
        "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS "
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'imageArchiveStats' AND INDEX_NAME = 'PRIMARY'"
    )->fetchColumn();
};
// The reconciler added the column and no key, as after a failed earlier step.
$pdo->exec('ALTER TABLE imageArchiveStats ADD COLUMN iasStoreID int(11) NOT NULL DEFAULT 0');
$t->check('the statistics key is the node alone before the step', 'iasNodeID' === $statsKey());
for ($pass = 0; $pass < 2; ++$pass) {
    foreach ($archiveStep['run']() as $statement) {
        if (is_callable($statement)) {
            // The updater gives a step the scope of FOGBase.
            \Closure::bind($statement, null, \FOG\Base\FOGBase::class)();
        } else {
            $pdo->exec($statement);
        }
    }
}
$t->check('the store joins the statistics key, also when the column was there first', 'iasNodeID,iasStoreID' === $statsKey());
$t->check('the archive schema rerun preserves legacy rows and statistics',
    1 === (int)$pdo->query('SELECT COUNT(*) FROM imageArchive WHERE iaImageID = 5 AND iaGeneration = 10 AND iaPathID IS NULL')->fetchColumn()
    && 23 === (int)$pdo->query('SELECT iasChunks FROM imageArchiveStats WHERE iasNodeID = 1 AND iasStoreID = 0')->fetchColumn());
$t->check('migration is repeatable and backfills exactly one default per node', 3 === (int)$pdo->query(
    'SELECT COUNT(*) FROM storageNodePaths WHERE snpDefault = 1'
)->fetchColumn());
$t->check('upgrade does not invent an image placement', 0 === (int)$pdo->query('SELECT COUNT(*) FROM imageOnNode')->fetchColumn());

$node = new StorageNode(1);
$external = new StorageNode(2);
$image = new Image(1);
$explicit = new Image(2);
$t->check('legacy image root and distinct alias are preserved before UUID registration',
    ['path' => '/legacy/images/', 'ftppath' => '/ftp/images'] === StoragePaths::resolve($image, $node));
$t->check('capture on the legacy root still needs no pool pin', null === StoragePaths::capturePlacement($image, $node));
$reserved = (clone $image)->set('path', 'nested/.fog-pools-42/image');
foreach (['resolve', 'placement', 'capturePlacement'] as $method) {
    try {
        StoragePaths::$method($reserved, $node);
        $t->check("$method rejects a reserved NFS alias", false);
    } catch (\RuntimeException $e) {
        $t->check("$method rejects a reserved NFS alias",
            _('The image path uses the reserved NFS pool alias folder.') === $e->getMessage());
    }
}
$t->check('external uses its single legacy pool with a distinct alias',
    ['path' => '/nas', 'ftppath' => '/nas-ftp'] === StoragePaths::resolve($image, $external));
$t->check('do not record UUID for a different path', !StoragePaths::recordInstallerUuid('192.0.2.10', '/wrong', 'abcd-1234'));
$t->check('record UUID from native installer on matching path', StoragePaths::recordInstallerUuid('192.0.2.10', '/legacy/images', 'ABCD-1234'));
$t->check('external UUID is ignored', !StoragePaths::recordInstallerUuid('192.0.2.20', '/nas', 'abcd-1234'));
$t->check('a later report cannot replace the original UUID', !StoragePaths::recordInstallerUuid('192.0.2.10', '/legacy/images', 'abcd-5678'));
$t->check('native UUID stored once', 'abcd-1234' === $pdo->query(
    'SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = 1'
)->fetchColumn());
$t->check('only pools at the requested native installer address are listed',
    1 === count(StoragePaths::installerPools('192.0.2.10')) && [] === StoragePaths::installerPools('192.0.2.20'));

// A record by name is this machine only with proof (#3997). The .invalid names
// never resolve, so only the extra address of the record can tell.
$pdo->exec(
    'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, '
    . "ngmHostname, ngmIsExternal, ngmUser) VALUES (90, 'by name', 2, '/n90', '/n90', 'node90.invalid', 0, 'test'), "
    . "(91, 'cannot tell', 2, '/n91', '/n91', 'node91.invalid', 0, 'test'), "
    . "(92, 'other machine', 2, '/n92', '/n92', '192.0.2.92', 0, 'test'), "
    . "(93, 'external by name', 2, '/n93', '/n93', 'node93.invalid', 1, 'test'), "
    . "(94, 'host name', 2, '/n94', '/n94', 'localhost', 0, 'test')"
);
$pdo->exec(
    'INSERT INTO nodeAddresses (naStorageNodeID, naAddress, naFamily) '
    . "VALUES (90, '192.0.2.10', 4), (93, '192.0.2.10', 4)"
);
$pdo->exec(
    'INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpEnabled) '
    . "VALUES (90, '/p90', '/p90', 1), (90, '/p90-off', '/p90-off', 0), (91, '/p91', '/p91', 1), "
    . "(92, '/p92', '/p92', 1), (93, '/p93', '/p93', 1), (94, '/p94', '/p94', 1)"
);
$t->check('a record by name with the address of the machine is listed, one that nobody can tell is not',
    ['/legacy/images/', '/p90'] === array_column(StoragePaths::installerPools('192.0.2.10'), 'snpPath'));
$t->check('the one that nobody can tell is marked as unknown when the caller asks for it',
    ['/legacy/images/' => false, '/p90' => false, '/p91' => true]
        === array_column(StoragePaths::installerPools('192.0.2.10', true), 'unknown', 'snpPath'));
$t->check('a record with the host name of the machine is listed',
    ['/p94'] === array_column(StoragePaths::installerPools('127.0.0.1'), 'snpPath'));
$pdo->exec('RENAME TABLE nodeAddresses TO nodeAddressesGone');
try {
    StoragePaths::installerPools('192.0.2.11');
    $t->check('a failed read of the addresses is an error, not a shorter list', false);
} catch (\PDOException $e) {
    $t->check('a failed read of the addresses is an error, not a shorter list', true);
}
$pdo->exec('RENAME TABLE nodeAddressesGone TO nodeAddresses');
$pdo->exec('DELETE FROM storageNodePaths WHERE snpNodeID BETWEEN 90 AND 94');
$pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID BETWEEN 90 AND 94');
$legacyPool = (int)$pdo->query('SELECT snpID FROM storageNodePaths WHERE snpNodeID = 1')->fetchColumn();
$t->check('a pool with the legacy FTP root canonicalizes to a NULL archive pin',
    ['path' => '/legacy/images/', 'ftppath' => '/ftp/images', 'poolID' => null, 'uuid' => null]
        === StoragePaths::archiveStore(1, $legacyPool));
StoragePaths::replaceFilesystemUuid(1, $legacyPool, 'ABCD-1234', 'ABCD-5678');
$t->check('intentional replacement records the new UUID for that pool', 'abcd-5678' === $pdo->query(
    'SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = 1'
)->fetchColumn());
foreach ([[1, 'abcd-1234'], [3, 'abcd-5678']] as [$owner, $expected]) {
    try {
        StoragePaths::replaceFilesystemUuid($owner, $legacyPool, $expected, 'abcd-9876');
        $t->check('a stale UUID or different owner cannot replace the identity', false);
    } catch (\RuntimeException $e) {
        $t->check('a stale UUID or different owner cannot replace the identity', 'abcd-5678' === $pdo->query(
            'SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = 1'
        )->fetchColumn());
    }
}
$pair = "/second\\040pool\t*(ro,sync)\n/second\\040pool/dev\t*(rw,async)\n";
$t->check('a complete active export pair allows a new pool', StoragePaths::hasExportPair('/second pool', $pair));
$t->check('a read-only staging export fails the pool write guard', !StoragePaths::hasExportPair('/second pool', str_replace('(rw,', '(ro,', $pair)));
$t->check('a missing export pair fails the pool write guard', !StoragePaths::hasExportPair('/second pool', "/second\\040pool\t*(ro)\n"));
$t->check('mountd lists both installer exports when its table is root-readable', StoragePaths::hasMountdPair(
    '/second pool', "/second pool    (everyone)\n/second pool/dev  *\n"
));
$t->check('mountd still needs a distinct staging export', !StoragePaths::hasMountdPair(
    '/second pool', "/second pool    (everyone)\n/second pool/devices  *\n"
));
StoragePaths::assertPoolWrite(3, '/peer');
$t->check('an unregistered native default keeps legacy write behavior', true);

// Analyze the real editor through its base class. Several tests declare
// unrelated StorageNode stubs that PHPStan sees in the same pass.
/** @var \FOG\Base\FOGController $editor */
$editor = (new \ReflectionClass(StorageNode::class))->newInstance(1);
$editor->set('path', '/edited/images');
$t->check('editing the node path saves', (bool)$editor->save());
$t->check('resolver returns the edited image root and the existing alias',
    ['path' => '/edited/images', 'ftppath' => '/ftp/images'] === StoragePaths::resolve($image, $node));
$t->check('editing the image root clears its UUID', null === $pdo->query(
    'SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = 1 AND snpDefault = 1'
)->fetchColumn());
$t->check('registration accepts the edited root', StoragePaths::recordInstallerUuid('192.0.2.10', '/edited/images', 'abcd-4321'));

$pdo->exec("CREATE TRIGGER refuse_default_edit BEFORE UPDATE ON storageNodePaths "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated default edit failure'");
$editor->set('ftppath', '/edited/ftp');
$t->check('pool edit failure fails the node save', false === $editor->save());
$t->check('pool edit failure rolls back the legacy alias', '/ftp/images' === (new StorageNode(1))->get('ftppath'));
$pdo->exec('DROP TRIGGER refuse_default_edit');
$t->check('the same object can retry the failed edit', (bool)$editor->save());
$t->check('alias-only editing updates the resolver and clears the UUID',
    ['path' => '/edited/images', 'ftppath' => '/edited/ftp'] === StoragePaths::resolve($image, $node)
    && null === $pdo->query('SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = 1 AND snpDefault = 1')->fetchColumn());
$t->check('an unchanged save retains the recorded UUID',
    StoragePaths::recordInstallerUuid('192.0.2.10', '/edited/images', 'abcd-4321')
    && (bool)$editor->set('path', '/edited/images')->save()
    && 'abcd-4321' === $pdo->query('SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = 1 AND snpDefault = 1')->fetchColumn());

StoragePaths::assertFilesystem('/no-such-fixture', null);
try {
    StoragePaths::assertFilesystem('/no-such-fixture', 'abcd-1234');
    $t->check('recorded UUID cannot be bypassed when the filesystem is unavailable', false);
} catch (\RuntimeException $e) {
    $t->check('recorded UUID cannot be bypassed when the filesystem is unavailable', strpos($e->getMessage(), '/no-such-fixture') !== false);
}
try {
    StoragePaths::addPool(2, '/nas-extra', 'abcd-5678');
    $t->check('no second external pool', false);
} catch (\RuntimeException $e) {
    $t->check('no second external pool', true);
}
try {
    StoragePaths::addPool(1, '/edited/images/nested', 'abcd-5678');
    $t->check('nested pool refused', false);
} catch (\RuntimeException $e) {
    $t->check('nested pool refused', true);
}
$old = (int)$pdo->query('SELECT snpID FROM storageNodePaths WHERE snpNodeID = 1')->fetchColumn();
$new = StoragePaths::addPool(1, '/new-pool', 'abcd-5678');
$separate = StoragePaths::addPool(1, '/separate-pool', 'abcd-9012');
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (2, 1, $separate)");
$pdo->exec("UPDATE storageNodePaths SET snpFtpPath = '/separate-ftp' WHERE snpID = $separate");
try {
    $pdo->exec("DELETE FROM storageNodePaths WHERE snpID = $separate");
    $t->check('database refuses deletion of an occupied pool', false);
} catch (\PDOException $e) {
    $t->check('database refuses deletion of an occupied pool', 1451 === (int)($e->errorInfo[1] ?? 0));
}
$t->check('the image still resolves to its assigned pool and alias',
    ['path' => '/separate-pool', 'ftppath' => '/separate-ftp'] === StoragePaths::resolve($explicit, $node));
$t->check('legacy pulls permit a legacy unassigned image and refuse assigned images',
    StoragePaths::usesLegacyImageRoot(1, 1) && !StoragePaths::usesLegacyImageRoot(2, 1));
try {
    StoragePaths::resolve($explicit, $node, true);
    $t->check('a local read refuses a pool without its recorded filesystem', false);
} catch (\RuntimeException $e) {
    $t->check('a local read refuses a pool without its recorded filesystem',
        strpos($e->getMessage(), '/separate-pool') !== false);
}
$t->check('local reads keep the legacy root behavior',
    '/edited/images' === StoragePaths::resolve($image, $node, true)['path']);

$scanner = new class extends ImageSize {
    public function __construct()
    {
        static::$log = FOG_LOG_DIR . '/image-size.log';
    }

    public function measure($ssh, StorageNode $node, Image $image): void
    {
        $this->updateItemRemote($ssh, $node, (object)[
            'id' => $image->get('id'),
            'name' => $image->get('name'),
            'path' => $image->get('path')
        ]);
    }
};
$ssh = new class {
    public $paths = [];

    public function sftp_stat(string $path): array
    {
        $this->paths[] = $path;
        return ['size' => 128, 'mode' => 0100644];
    }
};
$scanner->measure($ssh, $node, $explicit);
$scanner->measure($ssh, $external, $image);
$t->check('image sizing uses the explicit FTP alias and the external legacy alias',
    ['/separate-ftp/explicit', '/nas-ftp/implicit'] === $ssh->paths
    && 128 === (int)$pdo->query('SELECT imageServerSize FROM images WHERE imageID = 2')->fetchColumn());
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = $separate");
try {
    $scanner->measure($ssh, $node, $explicit);
    $t->check('image sizing refuses a disabled explicit assignment', false);
} catch (\RuntimeException $error) {
    $t->check('image sizing refuses a disabled explicit assignment without an SFTP read or size change',
        2 === count($ssh->paths)
        && 128 === (int)$pdo->query('SELECT imageServerSize FROM images WHERE imageID = 2')->fetchColumn());
} finally {
    $pdo->exec("UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpID = $separate");
}

$pdo->exec("CREATE TRIGGER refuse_default_switch BEFORE UPDATE ON storageNodePaths "
    . "FOR EACH ROW BEGIN IF NEW.snpID = $new AND NEW.snpDefault = 1 THEN SIGNAL SQLSTATE '45000' "
    . "SET MESSAGE_TEXT = 'simulated default switch failure'; END IF; END");
try {
    StoragePaths::changeDefault(1, $new);
    $t->check('default switch fault is surfaced', false);
} catch (\PDOException $e) {
    $t->check('default switch fault is surfaced', '45000' === $e->getCode());
}
$t->check('failed switch rolls back inserted placement', 1 === (int)$pdo->query('SELECT COUNT(*) FROM imageOnNode')->fetchColumn());
$t->check('failed switch rolls back default', $old === (int)$pdo->query(
    'SELECT snpID FROM storageNodePaths WHERE snpNodeID = 1 AND snpDefault = 1'
)->fetchColumn());
$pdo->exec('DROP TRIGGER refuse_default_switch');
StoragePaths::changeDefault(1, $new);
StoragePaths::changeDefault(1, $new);
$t->check('implicit image is explicitly preserved on its old root and alias',
    ['path' => '/edited/images', 'ftppath' => '/edited/ftp'] === StoragePaths::resolve($image, $node));
try {
    StoragePaths::resolve($image, $node, true);
    $t->check('a preserved explicit assignment on the legacy root still checks the filesystem', false);
} catch (\RuntimeException $error) {
    $t->check('a preserved explicit assignment on the legacy root still checks the filesystem',
        strpos($error->getMessage(), '/edited/images') !== false);
}
$t->check('existing explicit assignment is preserved',
    ['path' => '/separate-pool', 'ftppath' => '/separate-ftp'] === StoragePaths::resolve($explicit, $node));
$t->check('known copy outside the current group stays on its old root', '/edited/images' === StoragePaths::resolve(new Image(5), $node)['path']);
// It counts for the lowest group, which is the group of this node.
$t->check('an image with no group row stays on its old root', '/edited/images' === StoragePaths::resolve(new Image(4), $node)['path']);
$pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) VALUES (60, 'later', 'later', 1, 1)");
$t->check('an image made after the switch follows the new default', '/new-pool' === StoragePaths::resolve(new Image(60), $node)['path']);
$t->check('another group keeps independent placement', '/peer' === StoragePaths::resolve(new Image(3), new StorageNode(3))['path']);
$t->check('editing the legacy fields leaves a separately promoted default intact',
    (bool)$editor->set('path', '/later/images')->set('ftppath', '/later/ftp')->save()
    && ['path' => '/new-pool', 'ftppath' => '/new-pool'] === StoragePaths::resolve(new Image(60), $node)
    && 'abcd-5678' === $pdo->query("SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpID = $new")->fetchColumn());
$t->check('unrelated image received no assignment', 0 === (int)$pdo->query(
    'SELECT COUNT(*) FROM imageOnNode WHERE ionImageID = 3'
)->fetchColumn());
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = $old");
try {
    StoragePaths::resolve($image, $node);
    $t->check('disabled explicit pool never falls back to default', false);
} catch (\RuntimeException $e) {
    $t->check('disabled explicit pool never falls back to default', strpos($e->getMessage(), '/edited/images') !== false);
}
$pdo->exec('UPDATE imageOnNode SET ionMoving = 1 WHERE ionImageID = 2 AND ionNodeID = 1');
try {
    StoragePaths::resolve($explicit, $node);
    $t->check('moving copy refuses new use', false);
} catch (\RuntimeException $e) {
    $t->check('moving copy refuses new use', strpos($e->getMessage(), 'being moved') !== false);
}

// The refusals of a local read, on a real directory. Each asserts its own
// message, so that a later refusal cannot stand in for a removed one.
$base = realpath(sys_get_temp_dir()) . '/storage-paths-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($base . '/real', 0777, true);
symlink($base . '/real', $base . '/link');
register_shutdown_function(static function () use ($base) {
    @unlink($base . '/link');
    @rmdir($base . '/real');
    @rmdir($base);
});
$pdo->exec(
    "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, "
    . "ngmHostname, ngmIsExternal, ngmUser) VALUES (4, 'local', 2, '/legacy4', '/legacy4', '192.0.2.40', 0, 'test')"
);
$pdo->prepare(
    'INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled) VALUES (4, ?, ?, 1, 1)'
)->execute([$base . '/real', $base . '/real']);
$refusal = static function (): string {
    try {
        StoragePaths::resolve(new Image(3), new StorageNode(4), true);
        return '';
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
};
$t->check('a local read refuses a pool that has no recorded UUID',
    "No filesystem UUID recorded for storage path $base/real" === $refusal());
$pdo->prepare('UPDATE storageNodePaths SET snpPath = ?, snpFilesystemUUID = ? WHERE snpNodeID = 4')
    ->execute([$base . '/link', 'ffff-0000']);
$t->check('a local read refuses a symlinked pool root', "Storage path $base/link is unavailable" === $refusal());
$t->check('a default pool away from the legacy root does not count as the legacy root',
    !StoragePaths::usesLegacyImageRoot(3, 4));
$replica = StoragePaths::addPool(3, '/receiver-pool', '0123-abcd');
$pdo->exec("UPDATE storageNodePaths SET snpFtpPath = '/receiver-alias' WHERE snpID = $replica");
$pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) VALUES (6, 'replica', 'replica', 1, 1)");
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (6, 1, $separate), (6, 3, $replica)");
$copy = new Image(6);
$target = new StorageNode(3);
$t->check('the same image has independently resolved sender and receiver paths and transport aliases',
    ['path' => '/separate-pool', 'ftppath' => '/separate-ftp', 'managed' => true, 'uuid' => 'abcd-9012']
        === StoragePaths::placement($copy, $node)
    && ['path' => '/receiver-pool', 'ftppath' => '/receiver-alias', 'managed' => true, 'uuid' => '0123-abcd']
        === StoragePaths::placement($copy, $target));

$capturePool = StoragePaths::addPool(1, '/capture-pool', 'abcd-7551');
$pdo->exec('ALTER TABLE tasks ADD CONSTRAINT fk_tasks_taskCapturePathID '
    . 'FOREIGN KEY (taskCapturePathID) REFERENCES storageNodePaths (snpID) ON DELETE RESTRICT');
$pdo->exec('INSERT INTO tasks (taskID, taskStateID, taskTypeID, taskNFSMemberID, taskCapturePathID) VALUES '
    . "(901, 3, 2, 1, $capturePool), (902, 4, 2, 1, $capturePool), (903, 3, 2, 1, NULL)");
$t->check('capture pool is resolved by its pin and owner', [
    'path' => '/capture-pool', 'ftppath' => '/capture-pool', 'uuid' => 'abcd-7551',
] === StoragePaths::capturePool(1, $capturePool));
foreach ([3, 2] as $foreignNode) {
    try {
        StoragePaths::capturePool($foreignNode, $capturePool);
        $t->check('a capture pin is refused on a different node', false);
    } catch (\RuntimeException $e) {
        $t->check('a capture pin is refused on a different node', true);
    }
}
try {
    StoragePaths::removePool(1, $capturePool);
    $t->check('an active capture protects its pool', false);
} catch (\RuntimeException $e) {
    $t->check('an active capture protects its pool and finished pins stay intact',
        2 === (int)$pdo->query("SELECT COUNT(*) FROM tasks WHERE taskCapturePathID = $capturePool")->fetchColumn());
}
try {
    $pdo->exec("DELETE FROM storageNodePaths WHERE snpID = $capturePool");
    $t->check('the foreign key never turns a pinned capture into legacy', false);
} catch (\PDOException $e) {
    $t->check('the foreign key never turns a pinned capture into legacy', 1451 === (int)$e->errorInfo[1]);
}
$pdo->exec('UPDATE tasks SET taskStateID = 4 WHERE taskID = 901');
StoragePaths::removePool(1, $capturePool);
$t->check('removal clears finished pins and preserves all task records',
    3 === (int)$pdo->query('SELECT COUNT(*) FROM tasks WHERE taskCapturePathID IS NULL AND taskID IN (901,902,903)')->fetchColumn()
    && 0 === (int)$pdo->query("SELECT COUNT(*) FROM storageNodePaths WHERE snpID = $capturePool")->fetchColumn());

$deletedPool = StoragePaths::addPool(1, '/deleted-image-pool', 'abcd-7552');
$pdo->exec(
    "INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) "
    . "VALUES (904, 'protected capture', 'protected-capture', 1, 1)"
);
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (904, 1, $deletedPool)");
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['image.delete']]);
(new Image(904))->destroy();
$t->check('image deletion retains its old pool in Recently Deleted',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM imageOnNode WHERE ionImageID = 904')->fetchColumn()
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM deletedObjects WHERE doType = 'image' AND doObjectID = 904")->fetchColumn());
try {
    StoragePaths::removePool(1, $deletedPool);
    $t->check('a removed image still protects its pool', false);
} catch (\RuntimeException $e) {
    $t->check('a removed image still protects its pool',
        false !== strpos($e->getMessage(), 'Recently Deleted')
        && 1 === (int)$pdo->query("SELECT COUNT(*) FROM storageNodePaths WHERE snpID = $deletedPool")->fetchColumn());
}

$archivePool = StoragePaths::addPool(1, '/archive-history', 'abcd-7553');
$pdo->exec(
    "INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) "
    . "VALUES (905, 'historical capture', 'historical-capture', 1, 1)"
);
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaPathID) VALUES (905, 1, 1, 'archived', $archivePool)");
\FOG\Db\SchemaReconciler::applyConstraints(17);
$t->check('a historical archive resolves its recorded pool independently of Current',
    ['path' => '/archive-history', 'ftppath' => '/archive-history', 'poolID' => $archivePool, 'uuid' => 'abcd-7553']
        === StoragePaths::archiveStore(1, $archivePool));
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = $archivePool");
foreach ([[1, false], [1, true], [3, false]] as [$owner, $local]) {
    try {
        StoragePaths::archiveStore($owner, $archivePool, $local);
        $t->check('a disabled or foreign archive pool cannot fall back to legacy', false);
    } catch (\RuntimeException $e) {
        $t->check('a disabled or foreign archive pool cannot fall back to legacy',
            false !== strpos($e->getMessage(), $owner === 1 ? '/archive-history' : (string)$archivePool));
    }
}
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpID = $archivePool");
$pdo->exec("INSERT INTO imageArchiveStats (iasNodeID, iasStoreID, iasChunks) VALUES (1, $archivePool, 7)");
$pdo->exec('UPDATE imageArchiveStats SET iasAt = 500 WHERE iasNodeID = 1 AND iasStoreID = 0');
$pdo->exec("UPDATE imageArchiveStats SET iasAt = 900 WHERE iasNodeID = 1 AND iasStoreID = $archivePool");
$t->check('the sweep time is the one of the FTP store', [1 => 500] === (new \FOG\Managers\ImageArchiveManager())->statsAt([1]));
$summary = (new \FOG\Managers\ImageArchiveManager())->nodeSummaries([1]);
$t->check('the node total sums legacy and managed store statistics', 30 === $summary[1]['store']['chunks']);
$archiveManager = new \FOG\Managers\ImageArchiveManager();
$pdo->exec("UPDATE imageArchiveStats SET iasAt = 19 WHERE iasNodeID = 1 AND iasStoreID = $archivePool");
$t->check('one store cannot suppress another store statistics refresh',
    [1 => 500] === $archiveManager->statsAt([1])
    && [1 => 19] === $archiveManager->statsAt([1], $archivePool));
$t->check('legacy work sees only the legacy generation while sweep protects both stores',
    [10] === array_column($archiveManager->rowsInState([1], 'archived', [0]), 'generation')
    && [1] === array_column($archiveManager->rowsInState([1], 'archived', [$archivePool]), 'generation')
    && [1, 10] === array_column($archiveManager->rowsInState([1], 'archived'), 'generation'));
try {
    $pdo->exec("DELETE FROM storageNodePaths WHERE snpID = $archivePool");
    $t->check('the database restricts removal of a referenced archive pool', false);
} catch (\PDOException $e) {
    $t->check('the database restricts removal of a referenced archive pool', 1451 === (int)$e->errorInfo[1]);
}
try {
    StoragePaths::removePool(1, $archivePool);
    $t->check('a live historical archive keeps its pool', false);
} catch (\RuntimeException $e) {
    $t->check('a live historical archive keeps its pool', false !== strpos($e->getMessage(), 'archived generation'));
}
(new Image(905))->destroy();
try {
    StoragePaths::removePool(1, $archivePool);
    $t->check('a historical archive in Recently Deleted keeps its pool', false);
} catch (\RuntimeException $e) {
    $t->check('a historical archive in Recently Deleted keeps its pool',
        false !== strpos($e->getMessage(), 'archived generation in Recently Deleted')
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM imageArchive WHERE iaImageID = 905')->fetchColumn());
}

$pdo->exec(
    "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, ngmHostname, ngmUser) "
    . "VALUES (6, 'archive node', 2, '/archive-legacy', '/archive-legacy', '192.0.2.60', 'test')"
);
$pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault) VALUES (6, '/archive-legacy', '/archive-legacy', 1)");
$nodePool = StoragePaths::addPool(6, '/node-archive', 'abcd-7554');
$waiting = (new \FOG\Items\ImageArchive())->plainInsert()
    ->set('imageID', 5)->set('generation', 12)->set('nodeID', 1)
    ->set('created', '2026-01-01 01:00:00')->set('state', 'pending');
$waiting->pinArchiveStore($archivePool);
$t->check('capture handoff persists its archive store without exposing another public field',
    $waiting->save() && !array_key_exists('archivePathID', $waiting->get()));
$waitingID = (int)$waiting->get('id');
$binding = static function () use ($pdo, $waitingID): array {
    $row = $pdo->query("SELECT iaNodeID, iaPathID FROM imageArchive WHERE iaID = $waitingID")->fetch(\PDO::FETCH_NUM);
    return array_map('intval', $row);
};
$t->check('the legacy worker cannot select or redirect a waiting managed archive',
    !in_array($waitingID, array_column($archiveManager->pendingElsewhere([6]), 'id'), true)
    && !$archiveManager->takeOver($waitingID, 1, 6, null, null)
    && [1, $archivePool] === $binding());
$t->check('a stale source pool or a foreign destination pool leaves both bindings unchanged',
    !$archiveManager->takeOver($waitingID, 1, 6, $nodePool, $nodePool)
    && !$archiveManager->takeOver($waitingID, 1, 6, $archivePool, $archivePool)
    && [1, $archivePool] === $binding());
$t->check('takeover changes owner and store together',
    $archiveManager->takeOver($waitingID, 1, 6, $archivePool, $nodePool)
    && [6, $nodePool] === $binding());
$t->check('replaying the previous ownership leaves the new binding unchanged',
    !$archiveManager->takeOver($waitingID, 1, 6, $archivePool, $nodePool)
    && [6, $nodePool] === $binding());
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID) VALUES (19, 5, 12, 4)");
$restoreManager = new \FOG\Managers\ImageRestoreManager();
$t->check('a legacy restore pass cannot settle work belonging to a managed store',
    [] === $restoreManager->rowsForNodes([6], ['queued'], [0])
    && [19] === array_column($restoreManager->rowsForNodes([6], ['queued'], [$nodePool]), 'id'));
$pdo->exec('DELETE FROM imageRestore WHERE irID = 19');
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaPathID) VALUES (5, 11, 6, 'archived', $nodePool)");
$pdo->exec("INSERT INTO imageArchiveStats (iasNodeID, iasStoreID, iasChunks) VALUES (6, $nodePool, 3)");

// The new image of a restore gets its placement with the move to `placing`.
$pdo->exec(
    "INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) "
    . "VALUES (920, 'restored', 'restored', 1, 1)"
);
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState) VALUES (5, 13, 6, 'archived')");
$pdo->exec(
    "INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) "
    . "VALUES (20, 5, 11, 920, 'running'), (21, 5, 13, 920, 'running')"
);
$placed = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT ionPathID FROM imageOnNode WHERE ionImageID = 920')->fetchAll(\PDO::FETCH_COLUMN));
};
$stateOf = static function (int $id) use ($pdo): string {
    return (string)$pdo->query("SELECT irState FROM imageRestore WHERE irID = $id")->fetchColumn();
};
$t->check('a restore to the default folder of the node needs no placement',
    $restoreManager->move(21, 'running', 'placing', '', 6, null) && [] === $placed()
    && $restoreManager->move(21, 'placing', 'running', '', 6, null));
$t->check('the move to placing records the pool of the archive',
    $restoreManager->move(20, 'running', 'placing', '', 6, $nodePool) && [$nodePool] === $placed());
$t->check('a repeat of the move changes nothing and is no error',
    [false, true, true] === array_map(static function (array $move) use ($restoreManager, $nodePool): bool {
        return $restoreManager->move(20, $move[0], $move[1], '', 6, $nodePool);
    }, [['running', 'placing'], ['placing', 'running'], ['running', 'placing']])
    && [$nodePool] === $placed() && 'placing' === $stateOf(20));
try {
    $restoreManager->move(21, 'running', 'placing', '', 6, null);
    $t->check('a restore to the folder of the node refuses an image that is in a pool', false);
} catch (\RuntimeException $e) {
    $t->check('a restore to the folder of the node refuses an image that is in a pool',
        'The restored image has a different storage placement' === $e->getMessage()
        && [$nodePool] === $placed() && 'running' === $stateOf(21));
}
$pdo->exec('DELETE FROM images WHERE imageID = 920');
$t->check('the placement goes with the new image', [] === $placed());
$pdo->exec('DELETE FROM imageRestore WHERE irID IN (20, 21)');

$pdo->exec('INSERT INTO imageArchiveStats (iasNodeID, iasStoreID, iasChunks) VALUES (6, 0, 5)');
$t->check('the pool of another folder adds to the node total',
    8 === $archiveManager->nodeSummaries([6])[6]['store']['chunks']);
$pdo->exec("UPDATE storageNodePaths SET snpFtpPath = '/archive-legacy/' WHERE snpID = $nodePool");
$t->check('the pool of the folder of the node is not counted twice',
    5 === $archiveManager->nodeSummaries([6])[6]['store']['chunks']);
$pdo->exec("UPDATE storageNodePaths SET snpFtpPath = '/node-archive' WHERE snpID = $nodePool");
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['storagenode.delete']]);
\FOG\Router\Route::deletemass('storagenode', ['id' => [6]]);
$t->check('the normal node delete removes its archive references, pools and store statistics',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID = 6')->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM storageNodePaths WHERE snpNodeID = 6')->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM imageArchive WHERE iaNodeID = 6')->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM imageArchiveStats WHERE iasNodeID = 6')->fetchColumn()
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM imageArchive WHERE iaNodeID = 1 AND iaGeneration = 10')->fetchColumn());

$pdo->exec("UPDATE deletedObjects SET doSnapshot = '{broken' WHERE doType = 'image' AND doObjectID = 904");
try {
    StoragePaths::removePool(1, $deletedPool);
    $t->check('an unreadable image in Recently Deleted keeps its pool', false);
} catch (\RuntimeException $e) {
    $t->check('an unreadable image in Recently Deleted is named and keeps its pool',
        false !== strpos($e->getMessage(), 'protected capture')
        && false !== strpos($e->getMessage(), 'Recently Deleted')
        && 1 === (int)$pdo->query("SELECT COUNT(*) FROM storageNodePaths WHERE snpID = $deletedPool")->fetchColumn());
    $t->check('and the text says how to end it (#4528): ' . $e->getMessage(),
        'The copy of protected capture in Recently Deleted cannot be read. To end this, open Recently Deleted and delete that entry for good.' === $e->getMessage()
        && 409 === $e->getCode());
}

$t->finish();
