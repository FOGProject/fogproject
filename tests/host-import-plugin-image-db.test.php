<?php
/**
 * A host import does not store an image that a plugin hides from the user with
 * the OBJECT_SCOPE_CHECK event alone (#3536).
 *
 * The import finds a referenced object through the list limit, which does not
 * ask that event. So the image was stored, although the host form and the API
 * refuse it. A hidden image now counts as not found: the field stays unset and
 * the row gets the warning of an unknown name.
 *
 * The associations column of a row follows the same rule, for each type.
 *
 * Both doors: FOGPage::importText(), which the Import page calls, and
 * POST /host/import through the real router. Real database.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-import-plugin-image-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/** A plugin that denies one image, and answers no list event. */
function importPluginListener()
{
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            $hidden = [
                'image' => 951, 'group' => 971, 'snapin' => 981, 'printer' => 983,
                'module' => 985, 'site' => 902, 'host' => 912, 'storagegroup' => 962,
            ];
            if (($hidden[$arguments['node']] ?? 0) === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
}

/** Called by apiRouteChild() before the request runs. */
function apiRouteRigHook($db)
{
    if ('1' === (string)getenv('IMPORT_PLUGIN')) {
        importPluginListener();
    }
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host import plugin image: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Route;

const IMPORT_PERMS = 'host.view,host.create,image.view';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')",
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`) VALUES (950, 'shown', 'shown', 1, 1, 1), (951, 'hidden', 'hidden', 1, 1, 1)",
] as $sql) {
    $pdo->exec($sql);
}

/**
 * The stored image of a host: null for no host, 0 for no image.
 *
 * @param \PDO   $pdo  the connection
 * @param string $name the host
 *
 * @return int|null
 */
$image = static function ($name) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostImage` FROM `hosts` WHERE `hostName` = ?');
    $q->execute([$name]);
    $value = $q->fetchColumn();
    return false === $value ? null : (int)$value;
};
$csv = static function ($n, $name, $imageName) {
    return "primac,name,imageID\n02:00:00:00:36:0$n,$name,$imageName\n";
};

// POST /host/import.
$n = 0;
foreach ([
    'a hidden image, with the plugin' => ['1', 'hidden', 0],
    'an image the plugin allows' => ['1', 'shown', 950],
    'no plugin. Guard.' => ['', 'hidden', 951],
] as $what => list($plugin, $imageName, $want)) {
    $name = 'api' . ++$n;
    $r = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/host/import',
        $csv($n, $name, $imageName),
        ['SNAP_PERMS' => IMPORT_PERMS, 'IMPORT_PLUGIN' => $plugin, 'CONTENT_TYPE' => 'text/csv']
    );
    $t->check(
        "POST /host/import, $what: {$r['status']} " . json_encode($image($name)) . ' ' . substr($r['body'], 0, 300),
        $want === $image($name)
        && ($want > 0) !== (false !== strpos($r['body'], 'did not match any Image'))
    );
}

// The Import page.
FogTestHarness::boot('host-import-plugin-image-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$user = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', IMPORT_PERMS)]);
importPluginListener();
foreach (['a hidden image' => ['hidden', 0], 'an image the plugin allows' => ['shown', 950]] as $what => list($imageName, $want)) {
    $name = 'page' . ++$n;
    $answer = (string)json_encode(
        Route::importExportPage('host', 'import')->importText($csv($n, $name, $imageName), false)
    );
    $t->check(
        "Import page, $what: " . json_encode($image($name)) . ' ' . substr($answer, 0, 300),
        $want === $image($name)
        && ($want > 0) !== (false !== strpos($answer, 'did not match any Image'))
    );
}

// The associations column, one case for each type (#3536).
foreach ([
    "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (970, 'g-shown'), (971, 'g-hidden'), (972, 'g-into')",
    "INSERT INTO `snapins` (`sID`, `sName`) VALUES (980, 's-shown'), (981, 's-hidden')",
    "INSERT INTO `printers` (`pID`, `pAlias`) VALUES (982, 'p-shown'), (983, 'p-hidden')",
    "INSERT INTO `modules` (`id`, `name`, `short_name`) VALUES (984, 'm-shown', 'mshown'), (985, 'm-hidden', 'mhidden')",
    "INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (901, 'alpha', NULL), (902, 'beta', NULL), (903, 'all', 1)",
    'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (903, 1)',
    "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (911, 'h-shown'), (912, 'h-hidden')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (961, 'sg-shown'), (962, 'sg-hidden')",
] as $sql) {
    $pdo->exec($sql);
}
$perms = 'host.view,host.create,host.edit,image.view,image.create,image.edit,group.view,group.create,group.edit,'
    . 'snapin.view,snapin.create,snapin.edit,printer.view,printer.create,printer.edit,module.view,'
    . 'site.view,site.edit,storagegroup.view';
FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
$ids = static function ($sql) use ($pdo) {
    return array_map('intval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
$host = "primac,name,associations\n02:00:00:00:37:%02d,%s,%s:%s\n";
$n = 0;
foreach ([
    'groups' => ['g-shown|g-hidden', 'SELECT `gmGroupID` FROM `groupMembers` JOIN `hosts` ON `hostID` = `gmHostID` WHERE `hostName` = \'%s\'', [970]],
    'snapins' => ['s-shown|s-hidden', 'SELECT `saSnapinID` FROM `snapinAssoc` JOIN `hosts` ON `hostID` = `saHostID` WHERE `hostName` = \'%s\'', [980]],
    'printers' => ['p-shown|p-hidden', 'SELECT `paPrinterID` FROM `printerAssoc` JOIN `hosts` ON `hostID` = `paHostID` WHERE `hostName` = \'%s\'', [982]],
    'modules' => ['m-shown|m-hidden', 'SELECT `msModuleID` FROM `moduleStatusByHost` JOIN `hosts` ON `hostID` = `msHostID` WHERE `hostName` = \'%s\' AND `msModuleID` > 983', [984]],
    'site' => ['beta', 'SELECT `shmSiteID` FROM `siteHostMembers` JOIN `hosts` ON `hostID` = `shmHostID` WHERE `hostName` = \'%s\'', []],
] as $label => list($names, $sql, $want)) {
    $name = 'assoc' . ++$n;
    $answer = (string)json_encode(
        Route::importExportPage('host', 'import')->importText(sprintf($host, $n, $name, $label, $names), false)
    );
    $got = $ids(sprintf($sql, $name));
    $t->check("host import, $label: " . json_encode($got) . ' ' . substr($answer, 0, 400), $want === $got && false !== strpos($answer, 'Skipped unknown ' . $label));
}
foreach ([
    'hosts' => ['group', "name,associations\ng-new,hosts:h-shown|h-hidden\n", 'SELECT `gmHostID` FROM `groupMembers` JOIN `groups` ON `groupID` = `gmGroupID` WHERE `groupName` = \'g-new\'', [911]],
    'storagegroups' => ['snapin', "name,file,associations\ns-new,x.sh,storagegroups:sg-shown|sg-hidden\n", 'SELECT `sgaStorageGroupID` FROM `snapinGroupAssoc` JOIN `snapins` ON `sID` = `sgaSnapinID` WHERE `sName` = \'s-new\'', [961]],
] as $label => list($class, $text, $sql, $want)) {
    $answer = (string)json_encode(Route::importExportPage($class, 'import')->importText($text, false));
    $got = $ids($sql);
    $t->check("$class import, $label: " . json_encode($got) . ' ' . substr($answer, 0, 400), $want === $got && false !== strpos($answer, 'Skipped unknown ' . $label));
}

$t->finish();
