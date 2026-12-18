<?php
/**
 * Printer recycle bin through the real routes, pages and MariaDB.
 *
 * Uses a per-process synthetic database, as the API write-safety tests do.
 */

use FOG\Audit\Retention;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Base\FOGPage;
use FOG\Items\Printer;
use FOG\Items\User;
use FOG\Pages\RecycleBinManagement;
use FOG\Pages\PrinterManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === getenv('SNAP_CHILD')) {
    if (!getenv('BIN_PAGE')) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('printer-recycle-bin-page');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    $_SESSION['_csrf_token'] = 'test-token';

    $action = (string)getenv('BIN_PAGE');
    if ('mass' === $action || 'delete' === $action) {
        $node = 'printer';
        $page = (new \ReflectionClass(PrinterManagement::class))->newInstanceWithoutConstructor();
        $childClass = new \ReflectionProperty(FOGPage::class, 'childClass');
        $obj = new \ReflectionProperty(FOGPage::class, 'obj');
        $childClass->setAccessible(true);
        $obj->setAccessible(true);
        $childClass->setValue($page, 'Printer');
        if ('mass' === $action) {
            Authorization::requirePagePermission($node, 'deletemulti');
            $page->deletemulti();
        }
        Authorization::requirePagePermission($node, 'delete');
        $obj->setValue($page, new Printer((int)getenv('BIN_PRINTER')));
        $page->delete();
    }
    $page = (new \ReflectionClass(RecycleBinManagement::class))->newInstanceWithoutConstructor();
    switch ($action) {
        case 'list':
            $page->recyclebinlistPost();
            break;
        case 'restore':
            $page->recyclebinrestorePost();
            break;
        case 'purge':
            $page->recyclebinpurgePost();
            break;
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP printer recycle bin: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$page = static function ($action, $body = '', array $env = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', $body, $env + [
        'BIN_PAGE' => $action,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ], false);
};
$api = static function ($method, $uri, $body = '') use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};
$fetch = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$binID = static function ($printerID) use ($count) {
    return $count("SELECT doID FROM deletedObjects WHERE doType='printer' AND doObjectID=" . (int)$printerID);
};
$status = static function ($label, $wanted, array $response) use ($t) {
    $details = $response['status'] . ' ' . $response['body'];
    if ($wanted !== $response['status'] && '' === $response['body']) {
        $details .= ' ' . $response['log'];
    }
    $t->check($label . ' (' . $details . ')', $wanted === $response['status']);
};

$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (10,'test-target')");
$pdo->exec("INSERT INTO `groups` (`groupID`,`groupName`) VALUES (20,'test-group')");
$pdo->exec("INSERT INTO bundles (bID,bName) VALUES (30,'test-bundle')");
$pdo->exec("INSERT INTO printers (pID,pAlias,pDesc,pPort,pDefFile,pModel,pConfig,pConfigFile,pIP,pURI)"
    . " VALUES (101,'Test printer','d','PORT','driver.inf','M','TCP/IP','private.ini','192.0.2.5','ipp://example.test/print')");
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault,paAppliedAt,paError)"
    . " VALUES (10,101,1,'2026-01-02 03:04:05','synthetic')");
$pdo->exec("INSERT INTO groupPrinterAssoc (gpaGroupID,gpaPrinterID,gpaIsDefault) VALUES (20,101,1)");
$pdo->exec("INSERT INTO bundleItems (biBundleID,biType,biItemID,biSequence)"
    . " VALUES (30,'printer',101,7),(30,'snapin',101,4)");
foreach ([
    ['printerAssoc', 'paHostID', 'hosts', 'hostID'],
    ['printerAssoc', 'paPrinterID', 'printers', 'pID'],
    ['groupPrinterAssoc', 'gpaGroupID', 'groups', 'groupID'],
    ['groupPrinterAssoc', 'gpaPrinterID', 'printers', 'pID'],
    ['bundleItems', 'biBundleID', 'bundles', 'bID']
] as list($table, $key, $parent, $id)) {
    $pdo->exec("ALTER TABLE `$table` ADD FOREIGN KEY (`$key`) REFERENCES `$parent` (`$id`) ON DELETE CASCADE");
}
$queries = [
    'SELECT * FROM printers WHERE pID=101',
    'SELECT paHostID,paPrinterID,paIsDefault,paAppliedAt,paError FROM printerAssoc WHERE paPrinterID=101',
    'SELECT gpaGroupID,gpaPrinterID,gpaIsDefault FROM groupPrinterAssoc WHERE gpaPrinterID=101',
    "SELECT biBundleID,biType,biItemID,biSequence,biState FROM bundleItems WHERE biType='printer' AND biItemID=101"
];
$original = array_map($fetch, $queries);
$pdo->exec("CREATE TRIGGER fail_delete BEFORE DELETE ON printers FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic delete failure'");
$r = $page('delete', '', ['BIN_PRINTER' => '101']);
$t->check('late delete failure rolls back the snapshot and association deletions', $r['status'] >= 400
    && 0 === $binID(101) && $original === array_map($fetch, $queries));
$pdo->exec('DROP TRIGGER fail_delete');
$status('single web delete', 200, $page('delete', '', ['BIN_PRINTER' => '101']));
$id = $binID(101);
$t->check('one snapshot, all live printer rows removed', $id > 0 && [[], [], [], []] === array_map($fetch, $queries));
$t->check('a snapin with the same ID stays in the bundle', 1 === $count("SELECT COUNT(*) FROM bundleItems WHERE biType='snapin'"));
$t->check('snapshot records the deleting account', 1 === $count("SELECT doDeletedBy FROM deletedObjects WHERE doID=$id"));

$list = $page('list', 'type=printer', ['BIN_GRANTS' => 'printer.view']);
$data = json_decode($list['body'], true)['data'] ?? [];
$t->check('grid returns only authorized metadata', $data && 'Test printer' === $data[0]['name']
    && false === $data[0]['restore'] && false === $data[0]['purge']
    && false === strpos($list['body'], 'private.ini'));
$t->check('type filter excludes printers', [] === (json_decode($page('list', 'type=pxemenuoptions')['body'], true)['data'] ?? null));
$status('restore requires create', 403, $page('restore', "remitems[]=$id", ['BIN_GRANTS' => 'printer.view,printer.delete']));
$status('purge requires delete', 403, $page('purge', "remitems[]=$id", ['BIN_GRANTS' => 'printer.view,printer.create']));
$status('restore requires CSRF', 403, $page('restore', "remitems[]=$id", ['HTTP_X_CSRF_TOKEN' => 'wrong']));
$t->check('denials leave the snapshot', $id === $binID(101));

$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (101,'Different printer')");
$status('occupied ID refuses restore', 409, $page('restore', "remitems[]=$id"));
$t->check('occupied ID stays untouched', 'Different printer' === $pdo->query('SELECT pAlias FROM printers WHERE pID=101')->fetchColumn());
$pdo->exec("UPDATE printers SET pID=102,pAlias='TEST PRINTER' WHERE pID=101");
$status('case-insensitive name conflict refuses restore', 409, $page('restore', "remitems[]=$id"));
$pdo->exec("UPDATE printers SET pAlias='Different printer' WHERE pID=102");
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault) VALUES (10,102,1)");
$status('a replacement default refuses restore', 409, $page('restore', "remitems[]=$id"));
$pdo->exec("DELETE FROM printers WHERE pID=102");
$pdo->exec("DELETE FROM bundles WHERE bID=30");
$status('a missing bundle refuses restore', 409, $page('restore', "remitems[]=$id"));
$pdo->exec("INSERT INTO bundles (bID,bName) VALUES (30,'test-bundle')");
$pdo->exec("CREATE TRIGGER fail_restore BEFORE INSERT ON groupPrinterAssoc FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic restore failure'");
$status('a late SQL failure refuses restore', 500, $page('restore', "remitems[]=$id"));
$t->check('late failure rolls back the printer and earlier host assignment', $id === $binID(101)
    && [[], [], [], []] === array_map($fetch, $queries));
$pdo->exec('DROP TRIGGER fail_restore');
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site'),(20,'Other site')");
$pdo->exec("INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)");
$pdo->exec("INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,10)");
$status('a host assignment outside the caller site refuses restore', 403,
    $page('restore', "remitems[]=$id", ['BIN_GRANTS' => 'printer.create']));
$t->check('site denial preserves the snapshot', $id === $binID(101));
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM sites');
$status('conflict-free restore', 200, $page('restore', "remitems[]=$id", ['BIN_GRANTS' => 'printer.create']));
$t->check('original ID, configuration and each assignment are restored', $original === array_map($fetch, $queries));
$t->check('restore consumes the snapshot', 0 === $binID(101));

$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (110,'Batch A'),(111,'Batch B')");
$pdo->exec("CREATE TRIGGER fail_capture BEFORE INSERT ON deletedObjects FOR EACH ROW"
    . " BEGIN IF NEW.doObjectID=111 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic capture failure'; END IF; END");
$r = $page('mass', 'remitems[]=110&remitems[]=111');
$t->check('failed snapshot aborts the whole batch (' . $r['status'] . ')', $r['status'] >= 400
    && 2 === $count('SELECT COUNT(*) FROM printers WHERE pID IN (110,111)')
    && 0 === $binID(110) && 0 === $binID(111));
$pdo->exec('DROP TRIGGER fail_capture');
$status('web mass delete', 200, $page('mass', 'remitems[]=110&remitems[]=111'));
$t->check('mass delete archives both selected printers', $binID(110) > 0 && $binID(111) > 0
    && 0 === $count('SELECT COUNT(*) FROM printers WHERE pID IN (110,111)'));

$status('REST DELETE', 200, $api('DELETE', '/fog/printer/101'));
$t->check('REST captures the same assignments', $binID(101) > 0 && [[], [], [], []] === array_map($fetch, $queries));
$status('REST retry of a deleted printer', 404, $api('DELETE', '/fog/printer/101'));
$t->check('REST retry creates no duplicate snapshot', 1 === $count("SELECT COUNT(*) FROM deletedObjects WHERE doObjectID=101"));
$status('a polymorphic bundle link cannot target a deleted printer', 409, $api(
    'POST',
    '/fog/bundleitem',
    json_encode(['bundleID' => 30, 'type' => 'printer', 'itemID' => 101])
));
$t->check('snapshot table has no REST endpoint', $api('GET', '/fog/deletedobjects')['status'] >= 400);

$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (120,'Race printer')");
wsafeConcurrent(__FILE__, $db, [
    ['DELETE', '/fog/printer/120', '', []],
    ['DELETE', '/fog/printer/120', '', []]
]);
$t->check('parallel deletion archives exactly one copy', 0 === $count('SELECT COUNT(*) FROM printers WHERE pID=120')
    && 1 === $count("SELECT COUNT(*) FROM deletedObjects WHERE doType='printer' AND doObjectID=120"));

$purge = $binID(110);
$status('permanent removal', 200, $page('purge', "remitems[]=$purge", ['BIN_GRANTS' => 'printer.delete']));
$t->check('purge consumes only the selected snapshot', 0 === $binID(110) && $binID(111) > 0);
$status('purge retry refuses', 404, $page('purge', "remitems[]=$purge"));

FogTestHarness::boot('printer-recycle-bin-retention');
apiRouteBindRealDb($db);
$pdo->exec("UPDATE deletedObjects SET doDeletedAt='2000-01-01 00:00:00' WHERE doObjectID=111");
$pdo->exec("INSERT INTO globalSettings (settingKey,settingValue) VALUES ('FOG_RECYCLEBIN_RETENTION_DAYS','0')");
$t->check('zero retention keeps snapshots', !isset(Retention::sweep()['deletedObjects']) && $binID(111) > 0);
$pdo->exec("UPDATE globalSettings SET settingValue='30' WHERE settingKey='FOG_RECYCLEBIN_RETENTION_DAYS'");
FOGBase::clearSettingsCache();
$t->check('shared retention removes old snapshots and keeps recent ones',
    1 === (Retention::sweep()['deletedObjects'] ?? 0) && 0 === $binID(111) && $binID(101) > 0);
$t->check('delete, restore and permanent removal are audited',
    5 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='printer.deleted'")
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='printer.restored'")
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='printer.purged'"));
$t->check('ordinary printer deletion remains in History',
    1 <= $count("SELECT COUNT(*) FROM history WHERE hSubjectType='printer' AND hSubjectID=101"));
$t->finish();
