<?php
/**
 * A host import refuses a row whose primary MAC is another host's pending
 * MAC, and leaves that MAC with its host (#3174), through the real
 * FOGPage::importText() against a real scratch database.
 *
 * THE RISK. The import's pre-check, HostManager::getHostByMacAddresses(),
 * matches only non-pending MACs. The primary MAC is saved by an upsert on the
 * unique hmMAC, so a row that got past every guard would move the pending
 * MAC to the new host. Host::addPriMAC() is the guard: it loads the MAC's
 * row whatever its pending flag, and refuses a MAC another host holds.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-import-pending-primary-mac-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host import pending primary mac db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('host-import-pending-primary-mac-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$page = Route::importExportPage('host', 'import');
$page->importText("primac,name\n02:00:00:00:74:01,pend3174a\n", false);
$ownerID = (int)$pdo->query("SELECT `hostID` FROM `hosts` WHERE `hostName` = 'pend3174a'")->fetchColumn();
$t->check('premise: the owner host imported, id ' . $ownerID, $ownerID > 0);
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`)"
    . " VALUES ($ownerID, '02:00:00:00:74:02', 0, 1)"
);

$page = Route::importExportPage('host', 'import');
list(, $body) = $page->importText("primac,name\n02:00:00:00:74:02,pend3174b\n", false);
$newHost = (int)$pdo->query("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'pend3174b'")->fetchColumn();
$macOwner = (int)$pdo->query("SELECT `hmHostID` FROM `hostMAC` WHERE `hmMAC` = '02:00:00:00:74:02'")->fetchColumn();
$t->check(
    'a row whose primary MAC is another host\'s pending MAC is refused, got ' . json_encode($body),
    0 === $newHost && 'Import Partially Succeeded' === ($body['title'] ?? '')
);
$t->check('and the pending MAC stays with its host, got host ' . $macOwner, $ownerID === $macOwner);

$t->finish();
