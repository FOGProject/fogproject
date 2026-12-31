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

    if ('' !== (string)getenv('BIN_SCOPE_ERROR')) {
        // A scope check that fails for a reason other than a refusal: a
        // database error on the group read, thrown as PDO would.
        $manager = new \ReflectionProperty(FOGBase::class, 'HookManager');
        $manager->setAccessible(true);
        $manager->getValue()->register('OBJECT_SCOPE_CHECK', static function ($args) {
            if ('group' === $args['node']) {
                throw new \PDOException('synthetic scope read failure');
            }
        });
    }
    $action = (string)getenv('BIN_PAGE');
    if ('perm' === $action) {
        echo Authorization::resolvePagePermission('recyclebin', (string)getenv('BIN_SUB'), true);
        exit;
    }
    if ('mass' === $action || 'delete' === $action) {
        $hook = (string)getenv('BIN_HOOK');
        if ('' !== $hook) {
            // Records whether a transaction is open when DELETEMASS_API
            // fires and what the listener was handed, then may throw.
            $manager = new \ReflectionProperty(FOGBase::class, 'HookManager');
            $manager->setAccessible(true);
            $manager->getValue()->register('DELETEMASS_API', static function ($args) use ($hook) {
                if ('printer' !== $args['classname']) {
                    // The cascade's own dependents fire it too, inside the
                    // delete transaction.
                    return;
                }
                $depth = new \ReflectionProperty(\FOG\Db\PDODB::class, '_txDepth');
                $depth->setAccessible(true);
                file_put_contents(
                    (string)getenv('BIN_PROBE'),
                    json_encode([
                        'tx' => $depth->getValue(),
                        'class' => $args['classname'],
                        'keys' => array_keys($args['removeItems'])
                    ])
                );
                if ('throw' === $hook) {
                    throw new \RuntimeException('synthetic listener failure');
                }
                if ('concurrent' === $hook) {
                    // A plugin cascade addition, and a concurrent delete
                    // that takes one of the fired printers first.
                    $args['removeItems']['groupassociation'] = ['hostID' => [11]];
                    global $DB;
                    $DB->query('DELETE FROM `printers` WHERE `pID` = 602');
                }
                if ('late' === $hook) {
                    // A plugin cascade addition, and a printer that matches
                    // the delete only after the hook fired.
                    $args['removeItems']['groupassociation'] = ['hostID' => [12]];
                    global $DB;
                    $DB->query("INSERT INTO `printers` (`pID`,`pAlias`) VALUES (642,'Late printer')");
                    $DB->query('INSERT INTO `printerAssoc` (`paHostID`,`paPrinterID`,`paIsDefault`) VALUES (12,642,0)');
                }
                if ('disjoint' === $hook) {
                    // A concurrent delete takes the only fired printer and
                    // another one appears: no locked printer was fired.
                    $args['removeItems']['groupassociation'] = ['hostID' => [13]];
                    global $DB;
                    $DB->query('DELETE FROM `printers` WHERE `pID` = 643');
                    $DB->query("INSERT INTO `printers` (`pID`,`pAlias`) VALUES (644,'Appeared printer')");
                    $DB->query('INSERT INTO `printerAssoc` (`paHostID`,`paPrinterID`,`paIsDefault`) VALUES (13,644,0)');
                }
            });
        }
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
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault,paAppliedAt,paError,paRemoteApplied)"
    . " VALUES (10,101,1,'2026-01-02 03:04:05','synthetic',1)");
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
    'SELECT paHostID,paPrinterID,paIsDefault,paAppliedAt,paError,paRemoteApplied FROM printerAssoc WHERE paPrinterID=101',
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
$pdo->exec("DELETE FROM printers WHERE pID=102");
$pdo->exec("CREATE TRIGGER fail_restore BEFORE INSERT ON groupPrinterAssoc FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic restore failure'");
$status('a late SQL failure refuses restore', 500, $page('restore', "remitems[]=$id"));
$t->check('late failure rolls back the printer and earlier host assignment', $id === $binID(101)
    && [[], [], [], []] === array_map($fetch, $queries));
$pdo->exec('DROP TRIGGER fail_restore');
$status('conflict-free restore', 200, $page('restore', "remitems[]=$id", ['BIN_GRANTS' => 'printer.create']));
// The applied state and the error belong to the old run, and the bundle
// item goes to the end: the snapin left behind holds sequence 4, so 5.
$expected = $original;
$expected[1][0]['paAppliedAt'] = null;
$expected[1][0]['paError'] = '';
$expected[3][0]['biSequence'] = is_int($original[3][0]['biSequence']) ? 5 : '5';
$t->check('original ID, configuration and each assignment are restored, state cleared and bundle item appended',
    $expected === array_map($fetch, $queries));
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

// Partial restore: a gone host is skipped and reported.
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (11,'keep-host'),(12,'gone-host'),(13,'default-host'),(14,'other-site-host')");
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (201,'Skip printer'),(202,'Default printer')");
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault) VALUES (11,201,0),(12,201,0),(13,202,1)");
$status('delete the printer for the partial restore', 200, $api('DELETE', '/fog/printer/201'));
$status('delete the printer whose default will be taken', 200, $api('DELETE', '/fog/printer/202'));
$pdo->exec('DELETE FROM hosts WHERE hostID=12');
$skip = $page('restore', 'remitems[]=' . $binID(201));
$body = json_decode($skip['body'], true) ?: [];
$t->check('restore with a deleted host succeeds and reports it skipped (' . $skip['status'] . ')',
    200 === $skip['status'] && 0 === $binID(201)
    && ['11'] === array_map('strval', array_column($fetch('SELECT paHostID FROM printerAssoc WHERE paPrinterID=201'), 'paHostID'))
    && 1 === count($body['skipped'] ?? []) && false !== strpos($body['skipped'][0], '#12'));

// A host that took another default printer: the link returns with default off.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (203,'New default')");
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault) VALUES (13,203,1)");
$def = $page('restore', 'remitems[]=' . $binID(202));
$body = json_decode($def['body'], true) ?: [];
$t->check('restore under another default printer restores the link with default off (' . $def['status'] . ')',
    200 === $def['status']
    && '0' === (string)$pdo->query('SELECT paIsDefault FROM printerAssoc WHERE paPrinterID=202')->fetchColumn()
    && '1' === (string)$pdo->query('SELECT paIsDefault FROM printerAssoc WHERE paPrinterID=203')->fetchColumn()
    && 1 === count($body['defaultOff'] ?? []) && false !== strpos($body['defaultOff'][0], 'default-host'));

// A scoped caller may not delete a printer linked outside their sites.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (204,'Shared printer')");
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault) VALUES (14,204,0)");
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site'),(20,'Other site')");
$pdo->exec("INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)");
$pdo->exec("INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,14)");
$r = $page('delete', '', ['BIN_PRINTER' => '204', 'BIN_GRANTS' => 'printer.delete,printer.view']);
$t->check('a scoped caller cannot delete a printer linked to an out-of-scope host (' . $r['status'] . ')',
    403 === $r['status'] && 1 === $count('SELECT COUNT(*) FROM printers WHERE pID=204')
    && 1 === $count('SELECT COUNT(*) FROM printerAssoc WHERE paPrinterID=204') && 0 === $binID(204));
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM sites');
$status('an unscoped admin can delete it', 200, $page('delete', '', ['BIN_PRINTER' => '204']));
$t->check('and the printer is archived', $binID(204) > 0 && 0 === $count('SELECT COUNT(*) FROM printers WHERE pID=204'));
// Restoring as a scoped caller skips the out-of-scope host instead of refusing.
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site'),(20,'Other site')");
$pdo->exec("INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)");
$pdo->exec("INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,14)");
$r = $page('restore', 'remitems[]=' . $binID(204), ['BIN_GRANTS' => 'printer.create']);
$body = json_decode($r['body'], true) ?: [];
$t->check('a scoped restore skips the out-of-scope host (' . $r['status'] . ')',
    200 === $r['status'] && 1 === $count('SELECT COUNT(*) FROM printers WHERE pID=204')
    && 0 === $count('SELECT COUNT(*) FROM printerAssoc WHERE paPrinterID=204')
    && 1 === count($body['skipped'] ?? []) && false !== strpos($body['skipped'][0], '#14'));
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM sites');

// Restore and purge are gated by the selected row's own type.
$pdo->exec("INSERT INTO deletedObjects (doType,doObjectID,doName,doSnapshot,doDeletedBy,doDeletedAt) VALUES"
    . " ('printer',301,'p','{}',1,NOW()),('pxemenuoptions',302,'m','{}',1,NOW()),('bogus',303,'b','{}',1,NOW())");
$rowID = static function ($oid) use ($count) {
    return $count('SELECT doID FROM deletedObjects WHERE doObjectID=' . (int)$oid);
};
$perm = static function ($sub, $row) use ($page) {
    return $page('perm', 'remitems[]=' . (int)$row, ['BIN_SUB' => $sub])['body'];
};
$t->check('restore needs the row type\'s create grant', 'printer.create' === $perm('recyclebinrestore', $rowID(301))
    && 'ipxe.create' === $perm('recyclebinrestore', $rowID(302)));
$t->check('purge needs the row type\'s delete grant', 'printer.delete' === $perm('recyclebinpurge', $rowID(301))
    && 'ipxe.delete' === $perm('recyclebinpurge', $rowID(302)));
$t->check('an unknown or missing type resolves to a grant nobody holds',
    'unmapped.recyclebin' === $perm('recyclebinrestore', $rowID(303))
    && 'unmapped.recyclebin' === $perm('recyclebinpurge', 999999));

// DELETEMASS_API fires before the delete and outside the transaction.
$probe = tempnam(sys_get_temp_dir(), 'binprobe');
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (401,'Hook printer'),(402,'Hook printer 2')");
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault) VALUES (11,402,0)");
$status('a listening plugin does not stop the delete', 200,
    $page('delete', '', ['BIN_PRINTER' => '401', 'BIN_HOOK' => 'probe', 'BIN_PROBE' => $probe]));
$seen = json_decode((string)file_get_contents($probe), true) ?: [];
$t->check('DELETEMASS_API fires outside any transaction with the base keys',
    0 === ($seen['tx'] ?? -1) && 'printer' === ($seen['class'] ?? '')
    && in_array('printerassociation', $seen['keys'] ?? [], true) && in_array('bundleitem', $seen['keys'] ?? [], true));
$r = $page('delete', '', ['BIN_PRINTER' => '402', 'BIN_HOOK' => 'throw', 'BIN_PROBE' => $probe]);
$t->check('a throwing DELETEMASS_API listener leaves the printer, its links and the bin untouched (' . $r['status'] . ')',
    $r['status'] >= 400 && 1 === $count('SELECT COUNT(*) FROM printers WHERE pID=402')
    && 1 === $count('SELECT COUNT(*) FROM printerAssoc WHERE paPrinterID=402') && 0 === $binID(402));
unlink($probe);

// A failed delete writes the "has failed to destroy" row again.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (501,'Failing printer')");
$pdo->exec("CREATE TRIGGER fail_delete2 BEFORE DELETE ON printers FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic delete failure'");
$page('delete', '', ['BIN_PRINTER' => '501']);
$pdo->exec('DROP TRIGGER fail_delete2');
$t->check('a failed printer delete writes a failed-to-destroy History row',
    1 <= $count("SELECT COUNT(*) FROM history WHERE hSubjectType='printer' AND hSubjectID=501 AND hText LIKE '%has failed to destroy%'"));
$t->check('the failed row has the sentence FOGController writes, with the name',
    1 <= $count("SELECT COUNT(*) FROM history WHERE hSubjectID=501 AND hText LIKE '%Printer ID: 501 Name: Failing printer has failed to destroy.%'"));

// A group link: gone, in the default slot taken by another printer, and out
// of the caller's sites.
$pdo->exec("INSERT INTO `groups` (`groupID`,`groupName`) VALUES (21,'gone-group'),(22,'default-group'),(23,'other-site-group')");
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (601,'Group printer'),(603,'Group default taker')");
$pdo->exec("INSERT INTO groupPrinterAssoc (gpaGroupID,gpaPrinterID,gpaIsDefault) VALUES (21,601,0),(22,601,1),(23,601,0)");
$status('delete the printer linked to groups', 200, $api('DELETE', '/fog/printer/601'));
$pdo->exec('DELETE FROM `groups` WHERE groupID=21');
$pdo->exec("INSERT INTO groupPrinterAssoc (gpaGroupID,gpaPrinterID,gpaIsDefault) VALUES (22,603,1)");
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site'),(20,'Other site')");
$pdo->exec("INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)");
$pdo->exec("INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (10,22),(20,23)");
$r = $page('restore', 'remitems[]=' . $binID(601), ['BIN_GRANTS' => 'printer.create']);
$body = json_decode($r['body'], true) ?: [];
$groupLinks = $fetch('SELECT gpaGroupID,gpaIsDefault FROM groupPrinterAssoc WHERE gpaPrinterID=601');
$t->check('a group restore skips the gone group and the out-of-scope group and restores the default off (' . $r['status'] . ')',
    200 === $r['status'] && 1 === count($groupLinks) && 22 === (int)$groupLinks[0]['gpaGroupID']
    && 0 === (int)$groupLinks[0]['gpaIsDefault']
    && 2 === count($body['skipped'] ?? []) && 1 === count($body['defaultOff'] ?? [])
    && false !== strpos(implode(' ', $body['skipped']), '#21') && false !== strpos(implode(' ', $body['skipped']), '#23')
    && false !== strpos($body['defaultOff'][0], 'default-group')
    && 'Restore notes' === ($body['notesTitle'] ?? '') && 'Restore Success' === ($body['title'] ?? ''));
$pdo->exec('DELETE FROM siteGroupMembers');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM sites');

// A bundle that already holds the printer: skipped, and no second row.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (611,'Bundle printer')");
$pdo->exec("INSERT INTO bundleItems (biBundleID,biType,biItemID,biSequence) VALUES (30,'printer',611,9)");
$status('delete the printer held by a bundle', 200, $api('DELETE', '/fog/printer/611'));
$pdo->exec("INSERT INTO bundleItems (biBundleID,biType,biItemID,biSequence) VALUES (30,'printer',611,12)");
$r = $page('restore', 'remitems[]=' . $binID(611));
$body = json_decode($r['body'], true) ?: [];
$t->check('a bundle that already holds the printer is skipped, with no second row (' . $r['status'] . ')',
    200 === $r['status'] && 1 === $count("SELECT COUNT(*) FROM bundleItems WHERE biType='printer' AND biItemID=611")
    && 1 === count($body['skipped'] ?? []) && false !== strpos($body['skipped'][0], '#30'));

// remitems that name more than one row, or a scalar, resolve to a grant nobody holds.
$t->check('several remitems resolve to the denied grant',
    'unmapped.recyclebin' === $page('perm', 'remitems[]=' . $rowID(301) . '&remitems[]=' . $rowID(302), ['BIN_SUB' => 'recyclebinrestore'])['body']);
$t->check('a scalar remitems resolves to the denied grant',
    'unmapped.recyclebin' === $page('perm', 'remitems=' . $rowID(301), ['BIN_SUB' => 'recyclebinpurge'])['body']);

// A delete that is refused fires no DELETEMASS_API listener.
$probe = tempnam(sys_get_temp_dir(), 'binprobe');
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (621,'Refused printer')");
$pdo->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault) VALUES (14,621,0)");
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site'),(20,'Other site')");
$pdo->exec("INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)");
$pdo->exec("INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,14)");
$r = $page('delete', '', ['BIN_PRINTER' => '621', 'BIN_GRANTS' => 'printer.delete,printer.view',
    'BIN_HOOK' => 'probe', 'BIN_PROBE' => $probe]);
$t->check('a scope-refused delete fires no DELETEMASS_API listener (' . $r['status'] . ')',
    403 === $r['status'] && 0 === filesize($probe) && 1 === $count('SELECT COUNT(*) FROM printers WHERE pID=621'));
unlink($probe);
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM sites');

// A concurrent delete takes one fired printer: the listener's additions stay.
$probe = tempnam(sys_get_temp_dir(), 'binprobe');
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (601000,'Race A'),(602,'Race B')");
$pdo->exec("UPDATE printers SET pID=601001 WHERE pID=601000");
$pdo->exec("INSERT INTO `groups` (`groupID`,`groupName`) VALUES (26,'member-group')");
$pdo->exec("INSERT INTO groupMembers (gmGroupID,gmHostID) VALUES (26,11)");
$r = $page('mass', 'remitems[]=601001&remitems[]=602', ['BIN_HOOK' => 'concurrent', 'BIN_PROBE' => $probe]);
$t->check('locked printers inside the fired set keep the listener additions (' . $r['status'] . ')',
    200 === $r['status'] && 0 === $count('SELECT COUNT(*) FROM printers WHERE pID IN (601001,602)')
    && $binID(601001) > 0 && 0 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=11'));
unlink($probe);

// A printer that matches only after the hook fired: the listener's map still
// applies to the fired one, and the late one gets the built-in cascade.
$probe = tempnam(sys_get_temp_dir(), 'binprobe');
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (641,'Fired printer')");
$pdo->exec("INSERT INTO groupMembers (gmGroupID,gmHostID) VALUES (26,12),(26,13)");
$r = $page('mass', 'remitems[]=641&remitems[]=642', ['BIN_HOOK' => 'late', 'BIN_PROBE' => $probe]);
$t->check('a late printer gets the built-in cascade and the fired one keeps the listener additions (' . $r['status'] . ')',
    200 === $r['status'] && 0 === $count('SELECT COUNT(*) FROM printers WHERE pID IN (641,642)')
    && 0 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=12')
    && 0 === $count('SELECT COUNT(*) FROM printerAssoc WHERE paPrinterID=642'));
unlink($probe);

// No locked printer was fired: the listener's map is dropped, and the
// printer that appeared gets the built-in cascade alone.
$probe = tempnam(sys_get_temp_dir(), 'binprobe');
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (643,'Taken printer')");
$r = $page('mass', 'remitems[]=643&remitems[]=644', ['BIN_HOOK' => 'disjoint', 'BIN_PROBE' => $probe]);
$t->check('a disjoint locked set drops the listener additions and cascades the new printer (' . $r['status'] . ')',
    200 === $r['status'] && 0 === $count('SELECT COUNT(*) FROM printers WHERE pID IN (643,644)')
    && 1 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=13')
    && 0 === $count('SELECT COUNT(*) FROM printerAssoc WHERE paPrinterID=644'));
unlink($probe);

// A database error in the scope check is not a skipped owner: it rolls back.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (631,'Scope error printer')");
$pdo->exec("INSERT INTO `groups` (`groupID`,`groupName`) VALUES (27,'in-site-group')");
$pdo->exec("INSERT INTO groupPrinterAssoc (gpaGroupID,gpaPrinterID,gpaIsDefault) VALUES (27,631,0)");
$status('delete the printer for the scope error', 200, $api('DELETE', '/fog/printer/631'));
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site')");
$pdo->exec("INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)");
$pdo->exec("INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (10,27)");
$r = $page('restore', 'remitems[]=' . $binID(631), ['BIN_GRANTS' => 'printer.create', 'BIN_SCOPE_ERROR' => '1']);
$t->check('a database error in the scope check rolls the restore back (' . $r['status'] . ')',
    $r['status'] >= 400 && 0 === $count('SELECT COUNT(*) FROM printers WHERE pID=631') && $binID(631) > 0);
$pdo->exec('DELETE FROM siteGroupMembers');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM sites');

// A snapshot made before paRemoteApplied was saved restores as local.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (651,'Old snapshot printer')");
$pdo->exec('INSERT INTO printerAssoc (paHostID,paPrinterID,paRemoteApplied) VALUES (11,651,1)');
$status('delete the printer for the old snapshot', 200, $api('DELETE', '/fog/printer/651'));
$old = json_decode($fetch('SELECT doSnapshot FROM deletedObjects WHERE doID=' . $binID(651))[0]['doSnapshot'], true);
unset($old['tables']['printerAssoc'][0]['paRemoteApplied']);
$pdo->prepare('UPDATE deletedObjects SET doSnapshot=? WHERE doID=?')->execute([json_encode($old), $binID(651)]);
$status('a snapshot without the field restores', 200, $page('restore', 'remitems[]=' . $binID(651)));
$t->check('and its assignment is local',
    1 === $count('SELECT COUNT(*) FROM printerAssoc WHERE paPrinterID=651 AND paRemoteApplied=0'));

// The schema step has not run: a delete and a restore still work, also of a
// snapshot that was made with the column.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (652,'Column printer'),(653,'No column printer')");
$pdo->exec('INSERT INTO printerAssoc (paHostID,paPrinterID,paRemoteApplied) VALUES (11,652,1),(11,653,0)');
$status('delete a printer while the column exists', 200, $api('DELETE', '/fog/printer/652'));
$pdo->exec('ALTER TABLE printerAssoc DROP COLUMN paRemoteApplied');
$status('that snapshot restores without the column', 200, $page('restore', 'remitems[]=' . $binID(652)));
$status('delete without the column', 200, $api('DELETE', '/fog/printer/653'));
$status('restore without the column', 200, $page('restore', 'remitems[]=' . $binID(653)));
$t->check('both assignments are back',
    2 === $count('SELECT COUNT(*) FROM printerAssoc WHERE paPrinterID IN (652,653)'));
$t->finish();
