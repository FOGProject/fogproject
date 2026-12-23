<?php
/**
 * An open deployment source protects its archive through all three archive
 * SQL guards (#3129). FOG_TEST_DSN points to the disposable test database host.
 */

use FOG\Items\Image;
use FOG\Db\PDODB;
use FOG\Managers\ImageArchiveManager;

require_once __DIR__ . '/lib/named-schema-db.php';
require_once __DIR__ . '/lib/directory-db-connect.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archive deployment holds: FOG_TEST_DSN not set\n";
    exit(0);
}

FogTestHarness::boot('archive-deployment-holds');
$pdo = namedDbOpen();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ([
    'images', 'imageArchive', 'imageDeploySources', 'imageRestore',
    'os', 'imagePartitionTypes', 'imageTypes', 'architectures', 'storageEpoch', 'schemaNamedSteps',
] as $name) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$name]['create']));
}
$pdo->exec(
    "INSERT INTO `imageArchive` (`iaID`, `iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`)"
    . " VALUES (11, 3, 0, 7, 'archived'), (12, 3, 1, 7, 'archived'), (13, 3, 2, 7, 'deleting')"
);
$pdo->exec(
    "INSERT INTO `imageDeploySources` (`idsArchiveID`, `idsOwnerType`, `idsOwnerID`, `idsRoot`, `idsSettings`, `idsState`)"
    . " VALUES (11, 'task', 1, '/images', '{}', 'preparing'), (11, 'session', 1, '/images', '{}', 'ready'),"
    . " (13, 'task', 2, '/images', '{}', 'ready')"
);

$archives = new ImageArchiveManager();
$t = new FogChecks();
$t->check('manual delete refuses an archive with an open deployment', !$archives->markDeleting(3, 0));
$pdo->exec("UPDATE `imageArchive` SET `iaState` = 'archived' WHERE `iaID` = 11");
$t->check('retention cannot mark a held archive', 1 === $archives->markTrimmed([11, 12]));
$t->check(
    'held generation stays archived after retention and delete',
    'archived' === $pdo->query('SELECT `iaState` FROM `imageArchive` WHERE `iaID` = 11')->fetchColumn()
);
$t->check('the sweep keeps even a deleting row with an open source', in_array('3/2', $archives->keepList([7]), true));
// @phpstan-ignore function.alreadyNarrowedType (The red run uses the reviewed base manager.)
if (method_exists($archives, 'openDeploymentForDelete')) {
    $pdo->beginTransaction();
    try {
        $imageOwner = $archives->openDeploymentForDelete([3], false);
        $nodeOwner = $archives->openDeploymentForDelete([7], true);
        $t->check('whole-image delete finds the open task',
            'task' === ($imageOwner['idsOwnerType'] ?? null) && 1 === (int)($imageOwner['idsOwnerID'] ?? 0));
        $t->check('storage-node delete finds the same open task', $nodeOwner === $imageOwner);
        $t->check('an unrelated storage node can be deleted', null === $archives->openDeploymentForDelete([8], true));
    } finally {
        $pdo->rollBack();
    }
} else {
    $t->check('whole-image and storage-node delete can check open deployments', false);
}
$pdo->exec("UPDATE `imageDeploySources` SET `idsState` = 'canceled' WHERE `idsOwnerType` = 'task'");
$t->check('one remaining active session still holds the archive', !$archives->markDeleting(3, 0));
$pdo->exec("UPDATE `imageDeploySources` SET `idsState` = 'done' WHERE `idsOwnerType` = 'session'");
$t->check('delete can proceed once every deployment is terminal', $archives->markDeleting(3, 0));
$t->check('the sweep drops its keep entries when all holds end', [] === $archives->keepList([7]));

// The same guard assertions run against the unmodified manager on the base.
// @phpstan-ignore function.alreadyNarrowedType (The red run uses the base manager.)
if (method_exists($archives, 'holdForDeployment')) {
    $pdo->exec(
        "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageGeneration`)"
        . " VALUES (3, 'sample', 'sample', 1, 1, 3)"
    );
    $image = new Image(3);
    $image->set('format', 4);
    $image->set('compress', 2);
    $image->set('archID', 2);
    $archives->recordCaptureSettings($image);
    $settings = $archives->capturedSettings(3, 3);
    $t->check('format and compression are recorded on the captured generation', is_string($settings)
        && 4 === (json_decode($settings, true)['format'] ?? null)
        && 2 === (json_decode($settings, true)['compress'] ?? null));
    $t->check('older generations are not given the current captured settings', null === $archives->capturedSettings(3, 2));
    $t->check('the architecture is recorded on the captured generation', is_string($settings)
        && 2 === (json_decode($settings, true)['archID'] ?? null));
    $zero = new Image(3);
    $zero->set('format', 0);
    $zero->set('compress', 0);
    $zero->set('osID', 0);
    $zeroSettings = ImageArchiveManager::captureSettings($zero);
    $t->check('format 0 (Partclone Gzip) is stored as 0, not null',
        0 === $zeroSettings['format'] && 0 === $zeroSettings['compress'] && 0 === $zeroSettings['osID']);
    $unset = new Image(3);
    foreach (['format', 'compress', 'osID', 'archID'] as $field) {
        $unset->set($field, null);
    }
    $unsetSettings = ImageArchiveManager::captureSettings($unset);
    $t->check('a NULL architecture is stored as JSON null, with its key',
        array_key_exists('archID', $unsetSettings) && null === $unsetSettings['archID']);
    $t->check('a NULL format, compression and OS are stored as JSON null',
        null === $unsetSettings['format'] && null === $unsetSettings['compress'] && null === $unsetSettings['osID']
        && false !== strpos((string)json_encode($unsetSettings), '"format":null'));
    $pdo->exec(
        "INSERT INTO `imageArchive` (`iaID`, `iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`)"
        . " VALUES (14, 3, 3, 7, 'archived')"
    );
    $pdo->prepare('UPDATE `imageArchive` SET `iaCaptureSettings` = ? WHERE `iaID` = 14')->execute([$settings]);
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    putenv('FOG_DIRECTORY_TEST_DB=' . $database);
    $rival = directoryTestPdo();
    $rival->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $link = new \ReflectionProperty(PDODB::class, '_link');
    if (PHP_VERSION_ID < 80100) {
        $link->setAccessible(true);
    }
    $pdo->beginTransaction();
    $bound = $archives->holdForDeployment(3, 3, 7, 'task', 4, '/images', ['format' => 6]);
    $link->setValue(null, $rival);
    try {
        $archives->markDeleting(3, 3);
        $t->check('delete cannot pass an uncommitted admission', false);
    } catch (\PDOException $error) {
        $t->check('delete and admission lock the same archive row', 1205 === ($error->errorInfo[1] ?? null));
    } finally {
        $link->setValue(null, $pdo);
        $pdo->commit();
    }
    $t->check('delete rechecks the committed hold', !$archives->markDeleting(3, 3));
    $t->check('admission binds the recorded settings instead of the legacy fallback', $settings === $pdo->query(
        'SELECT `idsSettings` FROM `imageDeploySources` WHERE `idsID` = ' . $bound
    )->fetchColumn());
    // An archive from before the snapshot has NULL settings. Its source
    // binds the current image settings the caller passes.
    $pdo->exec(
        "INSERT INTO `imageArchive` (`iaID`, `iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`)"
        . " VALUES (15, 3, 4, 7, 'archived')"
    );
    $pdo->beginTransaction();
    $legacy = $archives->holdForDeployment(3, 4, 7, 'task', 6, '/images', ['format' => 6]);
    $pdo->commit();
    $t->check('a legacy archive binds the current image settings', '{"format":6}' === $pdo->query(
        'SELECT `idsSettings` FROM `imageDeploySources` WHERE `idsID` = ' . $legacy
    )->fetchColumn());
    $pdo->beginTransaction();
    try {
        $archives->holdForDeployment(3, 3, 8, 'task', 5, '/images', ['format' => 6]);
        $t->check('wrong serving node cannot acquire a hold', false);
    } catch (\FOG\Exception\DeployRefused $error) {
        $t->check('wrong serving node cannot acquire a hold', true);
    } finally {
        $pdo->rollBack();
    }
}
$t->finish();
