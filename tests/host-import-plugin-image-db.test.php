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
            if ('image' === $arguments['node'] && 951 === (int)$arguments['id']) {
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

$t->finish();
