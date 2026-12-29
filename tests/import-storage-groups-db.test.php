<?php
/**
 * An exported image or snapin comes back in the same storage groups, with the
 * same primary group, through the real FOGPage::importText() on a real
 * scratch database.
 *
 * THE GAP THIS GUARDS. The storagegroups list of an item with no association
 * row holds the lowest group, as a fallback for the readers. The save writes
 * what the object added to the list it read, so the lowest group counted as
 * there already and was never written. An item of the lowest group alone got
 * a warning that its group does not exist. An item of two groups lost the
 * lowest one with no warning. The same fallback put every new item that names
 * another group in the lowest group too. And the file did not say which group
 * is the primary, the group that replication copies from.
 *
 * It also checks that the other associations an import applies come back.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/import-storage-groups-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP import storage groups db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Base\FOGPage;
use FOG\Items\Image;
use FOG\Items\Snapin;
use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('import-storage-groups-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// Group 3 is the lowest. Group 7 has every delimiter of the cell in its name.
$insert = $pdo->prepare('INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (?, ?)');
foreach ([3 => 'default', 5 => 'Second', 7 => 'Lab A, B: "c"|d;e\\f', 9 => 'Aaa'] as $gid => $label) {
    $insert->execute([$gid, $label]);
}
$pdo->exec("INSERT INTO `imageTypes` VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` VALUES (1, 'Everything', 'all')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (5, 'Linux')");

const ISG_CLASS = ['image' => Image::class, 'snapin' => Snapin::class];
const ISG_TABLE = [
    'image' => ['imageGroupAssoc', 'igaStorageGroupID', 'igaPrimary', 'igaImageID'],
    'snapin' => ['snapinGroupAssoc', 'sgaStorageGroupID', 'sgaPrimary', 'sgaSnapinID'],
];

/**
 * The groups of an item, lowest first, the primary with a star: "3 5*".
 *
 * @param \PDO   $pdo  the connection
 * @param string $kind image or snapin
 * @param int    $item the item id
 *
 * @return string
 */
function isgGroups(\PDO $pdo, $kind, $item)
{
    list($table, $group, $primary, $owner) = ISG_TABLE[$kind];
    $out = [];
    foreach ($pdo->query("SELECT `$group`, `$primary` FROM `$table` WHERE `$owner` = $item ORDER BY 1") as $row) {
        $out[] = $row[0] . ((int)$row[1] ? '*' : '');
    }

    return implode(' ', $out);
}

/**
 * A new, unsaved image or snapin.
 *
 * @param string $kind  image or snapin
 * @param string $label its name
 *
 * @return object
 */
function isgNew($kind, $label)
{
    if ('snapin' === $kind) {
        return (new Snapin())->set('name', $label)->set('file', $label . '.ps1');
    }

    return (new Image())->set('name', $label)->set('path', $label)->set('osID', 5)
        ->set('imageTypeID', 1)->set('imagePartitionTypeID', 1);
}

/**
 * Imports one row and returns the text of the answer.
 *
 * @param string $kind the class
 * @param array  $row  column => value
 *
 * @return string
 */
function isgImport($kind, array $row)
{
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, array_keys($row), ',', '"', '');
    fputcsv($fh, array_values($row), ',', '"', '');
    rewind($fh);
    list(, $body) = Route::importExportPage($kind, 'import')
        ->importText(stream_get_contents($fh), false);

    return (string)($body['warning'] ?? $body['msg'] ?? json_encode($body));
}

/**
 * Imports one image or snapin row with an associations cell.
 *
 * @param \PDO   $pdo   the connection
 * @param string $kind  image or snapin
 * @param string $label the name
 * @param string $cell  the associations cell
 *
 * @return array [groups as isgGroups() writes them, the answer]
 */
function isgImportItem(\PDO $pdo, $kind, $label, $cell)
{
    $row = 'snapin' === $kind
        ? ['name' => $label, 'file' => $label . '.ps1']
        : ['name' => $label, 'path' => $label, 'osID' => 5, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1];
    $text = isgImport($kind, $row + ['associations' => $cell]);
    $item = (int)$pdo->query(
        'snapin' === $kind
            ? "SELECT `sID` FROM `snapins` WHERE `sName` = '$label'"
            : "SELECT `imageID` FROM `images` WHERE `imageName` = '$label'"
    )->fetchColumn();

    return [isgGroups($pdo, $kind, $item), $text];
}

// The class that applies an API edit: RouteEntityWrite from 1.9, Route before.
$editor = is_file(dirname(__DIR__) . '/packages/web/src/Router/RouteEntityWrite.php')
    ? 'FOG\\Router\\RouteEntityWrite'
    : 'Route';
$n = 0;
foreach (ISG_CLASS as $kind => $class) {
    // [groups, primary, rows wanted]
    $sets = [
        [[3], 3, '3*'],
        [[5], 5, '5*'],
        [[3, 5], 3, '3* 5'],
        [[3, 5], 5, '3 5*'],
        [[9, 5], 9, '5 9*'],
        [[3, 7], 7, '3 7*'],
        [[7], 7, '7*'],
    ];
    foreach ($sets as list($set, $primary, $want)) {
        $label = 'isg' . ++$n;
        $what = "$kind in groups " . implode(',', $set) . ", primary $primary";
        $item = isgNew($kind, $label)->addGroup($set);
        $item->save();
        $oid = (int)$item->get('id');
        $t->check(
            "$what: a new item is in the groups it names and no other, got " . isgGroups($pdo, $kind, $oid),
            str_replace('*', '', $want) === isgGroups($pdo, $kind, $oid)
        );
        $class::setPrimaryGroup($primary, $oid);
        $cell = FOGPage::buildAssociationString(ucfirst($kind), $oid);
        Route::deletemass($kind, ['id' => [$oid]]);
        list($got, $text) = isgImportItem($pdo, $kind, $label, $cell);
        $t->check("$what: export, delete, import gives $want, got $got from $cell", $want === $got);
        $t->check("$what: and no warning, got $text", false === strpos($text, 'Warnings'));
    }

    // A file from another server, and one with no associations.
    list($got, $text) = isgImportItem($pdo, $kind, 'isgx' . $kind, 'storagegroups:Nowhere|Second');
    $t->check(
        "$kind: an unknown group is named in a warning, the next one is the primary, got $got, $text",
        '5*' === $got && false !== strpos($text, 'Nowhere') && false === strpos($text, 'names no storage group')
    );
    foreach (['Nowhere' => 'storagegroups:Nowhere', 'none' => ''] as $case => $cell) {
        list($got, $text) = isgImportItem($pdo, $kind, 'isgy' . $kind . $case, $cell);
        $t->check(
            "$kind: with no group that exists ($case) the default group and a warning, got $got, $text",
            '3*' === $got && false !== strpos($text, 'names no storage group')
        );
    }

    // A stored item with no association row: the tab, then the API edit.
    $stored = static function ($label) use ($pdo, $kind, $class) {
        $pdo->exec(
            'snapin' === $kind
                ? "INSERT INTO `snapins` (`sName`, `sFilePath`) VALUES ('$label', '$label.ps1')"
                : 'INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) '
                    . "VALUES ('$label', '$label', 1, 1, 5)"
        );

        return new $class((int)$pdo->lastInsertId());
    };
    foreach (['3' => [3], '5' => [5], '3 5' => [3, 5]] as $want => $set) {
        $item = $stored('isgtab' . ++$n);
        $t->check("$kind with no group: a reader still gets the lowest", [3] === array_map('intval', $item->get('storagegroups')));
        $item->addGroup($set)->save();
        $got = isgGroups($pdo, $kind, (int)$item->get('id'));
        $t->check("$kind with no group: adding $want writes $want, got $got", (string)$want === str_replace('*', '', $got));

        $item = $stored('isgapi' . ++$n);
        FogTestHarness::callStatic(
            $editor,
            '_applyEditAssociations',
            [$item, $kind, (object)['storagegroups' => $set], (int)$item->get('id')]
        );
        $item->save();
        $got = isgGroups($pdo, $kind, (int)$item->get('id'));
        $t->check("$kind with no group: an API edit to $want writes $want, got $got", (string)$want === str_replace('*', '', $got));
    }
    $item = $stored('isgkeep' . $kind);
    $item->get('storagegroups');
    $item->set('description', 'changed')->save();
    $t->check(
        "$kind with no group: another edit writes no group",
        '' === isgGroups($pdo, $kind, (int)$item->get('id'))
    );
}

// Removing groups from an item: only the groups it is in.
foreach (ISG_CLASS as $kind => $class) {
    $cases = [
        'no group, a group it is not in goes' => [[], [5], [], ''],
        'no group, the lowest group goes' => [[], [3], [], ''],
        'no group, one goes and another comes' => [[], [5], [7], '7'],
        'two groups, one goes' => [[3, 5], [5], [], '3'],
        'two groups, both go' => [[3, 5], [3, 5], [], ''],
        'two groups, both go and another comes' => [[3, 5], [3, 5], [7], '7'],
    ];
    foreach ($cases as $case => list($has, $out, $in, $want)) {
        $item = isgNew($kind, 'isgrem' . ++$n);
        $item->save();
        $oid = (int)$item->get('id');
        list($table, $group, , $owner) = ISG_TABLE[$kind];
        $pdo->exec("DELETE FROM `$table` WHERE `$owner` = $oid");
        foreach ($has as $gid) {
            $pdo->exec("INSERT INTO `$table` (`$owner`, `$group`) VALUES ($oid, $gid)");
        }
        $item = new $class($oid);
        $item->removeGroup($out)->addGroup($in)->save();
        $got = isgGroups($pdo, $kind, $oid);
        $t->check("$kind with $case: want '$want', got '$got'", $want === $got);
    }
}

// Items that an earlier import or the API left with groups and no primary.
foreach (ISG_CLASS as $kind => $class) {
    $item = isgNew($kind, 'isgnoprimary' . $kind)->addGroup([9, 5]);
    $item->save();
    $oid = (int)$item->get('id');
    $cell = FOGPage::buildAssociationString(ucfirst($kind), $oid);
    $t->check(
        "$kind in groups with no primary: the lowest of them is first in the export, got $cell",
        false !== strpos($cell, 'storagegroups:Second|Aaa')
    );
    $source = [$class::getPrimaryGroup(9, $oid), $class::getPrimaryGroup(5, $oid)];
    $t->check(
        "$kind in groups with no primary: the lowest of them becomes it, got " . isgGroups($pdo, $kind, $oid),
        [false, true] === $source && '5* 9' === isgGroups($pdo, $kind, $oid)
    );
}

// The other associations: the lowest row of each class and a second one.
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g1'), (2, 'g: 2')");
$pdo->exec("INSERT INTO `printers` (`pID`, `pAlias`, `pConfig`, `pModel`) VALUES (1, 'p1', 'Local', 'm'), (2, 'p,2', 'Local', 'm')");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 's1'), (2, 's2')");
$pdo->exec("INSERT INTO `modules` (`id`, `name`, `short_name`, `description`) VALUES (1, 'm1', 'm1', ''), (2, 'm2', 'm2', '')");
$snapins = $pdo->query('SELECT `sName` FROM `snapins` ORDER BY `sID` LIMIT 2')->fetchAll(\PDO::FETCH_COLUMN);
$cells = [
    'groups:g1|g\\: 2;snapins:' . implode('|', $snapins) . ';printers:p1|p,2;modules:m1|m2;site:s1',
    'groups:g1;snapins:' . $snapins[0] . ';printers:p1;modules:m1;site:s2',
];
foreach ($cells as $i => $cell) {
    $text = isgImport('host', ['primac' => "02:00:00:00:77:0$i", 'name' => "isghost$i", 'associations' => $cell]);
    $oid = (int)$pdo->query("SELECT `hostID` FROM `hosts` WHERE `hostName` = 'isghost$i'")->fetchColumn();
    $got = FOGPage::buildAssociationString('Host', $oid);
    $t->check("a host comes back with $cell, got $got, $text", $cell === $got);
}
foreach (['group', 'printer'] as $kind) {
    foreach (['isghost0', 'isghost0|isghost1'] as $i => $hosts) {
        $row = ['name' => "isg$kind$i", 'associations' => 'hosts:' . $hosts];
        if ('printer' === $kind) {
            $row += ['config' => 'Local', 'model' => 'm'];
        }
        $text = isgImport($kind, $row);
        $oid = (int)$pdo->query(
            'group' === $kind
                ? "SELECT `groupID` FROM `groups` WHERE `groupName` = 'isggroup$i'"
                : "SELECT `pID` FROM `printers` WHERE `pAlias` = 'isgprinter$i'"
        )->fetchColumn();
        $got = $oid > 0 ? FOGPage::buildAssociationString(ucfirst($kind), $oid) : 'no row';
        $t->check("a $kind comes back with hosts:$hosts, got $got, $text", false !== strpos($got, 'hosts:' . $hosts));
    }
}

$t->finish();
