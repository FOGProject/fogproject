<?php
/**
 * The image export names the architecture and the pull reads the name (#3050).
 *
 * Architecture ids differ between servers, so the export row (the image
 * definition of an image transfer grant, and the image export file) carries
 * the architecture by name, as it does the OS and the image type. This pins:
 *
 * - the export row holds the name, '' for an image with none, and the sector
 *   size, size and capture time as stored;
 * - the importer's resolver (resolveAssociationIds()) takes that name, and
 *   still takes an id from a file an older server wrote;
 * - RemotePull::imageMetadata() turns the row into the values a pull writes.
 *
 * Needs FOG_TEST_DSN; skips without it. It makes its own scratch database,
 * fog_editfield_imgexport_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-export-arch-name-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image export architecture name DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('imgexport');
$t = new FogChecks();

/**
 * The real image page, stubbed as EfdPageStub says.
 */
class IeaPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)"
    . " VALUES (1, 'Everything', 'all')"
);
$pdo->exec("INSERT INTO `architectures` (`archID`, `archName`, `archIsAccess`) VALUES (1, 'x86_64', 'both'), (2, 'arm64', 'both')");
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,"
    . " `imageArchID`, `imageSectorSize`, `imageSize`, `imageDateTime`) VALUES"
    . " (1, 'withArch', 'withArch', 1, 1, 1, 2, 4096, '1:2:3', '2026-03-04 05:06:07'),"
    . " (2, 'noArch', 'noArch', 1, 1, 1, NULL, NULL, '', '2026-03-04 05:06:07')"
);

$page = new IeaPage();
$row = $page->exportRow(1);
$none = $page->exportRow(2);
$t->check('export row: the architecture is its name (' . json_encode($row['archID'] ?? null) . ')', 'arm64' === ($row['archID'] ?? null));
$t->check(
    'export row: the sector size, size and capture time are stored values',
    '4096' === (string)$row['sectorsize'] && '1:2:3' === $row['size'] && '2026-03-04 05:06:07' === $row['createdTime']
);
$t->check('export row: an image with no architecture exports an empty one', '' === ($none['archID'] ?? null));

// The importer: a name from this export, and an id from an older file.
$unresolved = [];
$byName = \FOG\Base\FOGPage::resolveAssociationIds('Architecture', 'name', [$row['archID']], $unresolved);
$byId = \FOG\Base\FOGPage::resolveAssociationIds('Architecture', 'name', ['2'], $unresolved);
$t->check('import: the exported name resolves to the architecture, and an old id still does', [2] === $byName && [2] === $byId && [] === $unresolved);
$t->check(
    'import: the file column is read through the architecture lookup',
    ['class' => 'Architecture', 'namefield' => 'name'] === (\FOG\Base\FOGPage::getFkConfig('Image')['archID'] ?? null)
);

// The pull: the same row gives the values written to the local image.
$meta = \FOG\Service\RemotePull::imageMetadata($row);
$t->check(
    'pull: the export row gives the architecture id, sector size, size and capture time (' . json_encode($meta) . ')',
    ['archID' => 2, 'sectorsize' => 4096, 'size' => '1:2:3', 'createdTime' => '2026-03-04 05:06:07'] === $meta
);
$t->check(
    'pull: an image with no architecture gives NULL, and a row without the keys gives nothing',
    null === \FOG\Service\RemotePull::imageMetadata($none)['archID'] && [] === \FOG\Service\RemotePull::imageMetadata([])
);

$t->finish();
