<?php
/**
 * A host import does not pin a host to "no model" (#2651, ADR 0056 D6), through
 * the real FOGPage::importText() against a real scratch database.
 *
 * THE RISK. The host export writes the model by name (hardwareModelID) next to
 * hardwareModelManual. Model ids differ between servers, so the name may not
 * exist on the server that imports. The importer leaves that column unset, and
 * the Manual flag of the same row still says 1: the host holds "no model" and
 * inventory never assigns one, with only a warning to say why. The importer
 * now drops the flag for such a row, whatever the order of the two columns.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-import-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model import db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('hardware-model-import-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'ModelA')");

/**
 * Imports one host row and reads back its model columns.
 *
 * @param string $header the CSV header
 * @param string $row    the CSV row
 * @param string $name   the host name in the row
 *
 * @return array [model id or null, manual flag], or null when no host row
 */
$import = static function ($header, $row, $name) use ($pdo) {
    $page = Route::importExportPage('host', 'import');
    $page->importText($header . "\n" . $row . "\n", false);
    $q = $pdo->prepare('SELECT `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` WHERE `hostName` = ?');
    $q->execute([$name]);
    $r = $q->fetch(\PDO::FETCH_NUM);

    return false === $r ? null : [null === $r[0] ? null : (int)$r[0], (int)$r[1]];
};

$r = $import('primac,name,hardwareModelID,hardwareModelManual', '02:00:00:00:51:01,imp51a,ModelA,1', 'imp51a');
$t->check('a model name that exists, Manual 1: the host holds it and is pinned, got ' . json_encode($r), [1, 1] === $r);
$r = $import('primac,name,hardwareModelID,hardwareModelManual', '02:00:00:00:51:02,imp51b,ModelA,0', 'imp51b');
$t->check('a model name that exists, Manual 0: the host holds it and stays automatic, got ' . json_encode($r), [1, 0] === $r);
$r = $import('primac,name,hardwareModelID,hardwareModelManual', '02:00:00:00:51:03,imp51c,NoSuchModel,1', 'imp51c');
$t->check('a model name that does not exist, Manual 1: no model and Manual 0, got ' . json_encode($r), [null, 0] === $r);
$r = $import('primac,name,hardwareModelManual,hardwareModelID', '02:00:00:00:51:04,imp51d,1,NoSuchModel', 'imp51d');
$t->check('the same with the Manual column first: no model and Manual 0, got ' . json_encode($r), [null, 0] === $r);
$r = $import('primac,name,hardwareModelID,hardwareModelManual', '02:00:00:00:51:05,imp51e,,0', 'imp51e');
$t->check('an empty model cell: no model and Manual 0, got ' . json_encode($r), [null, 0] === $r);

$t->finish();
