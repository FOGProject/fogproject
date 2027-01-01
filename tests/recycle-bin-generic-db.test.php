<?php
/**
 * The generic Recently Deleted engine and the unit 2 types (#3158, Phase 3),
 * over the real router, the real page and a real scratch database.
 *
 * THE RISK.
 *  - A bundle, a software entry, a client module, a hardware model or
 *    manufacturer, a sync path or a lookup row is gone for good when it is
 *    deleted, or comes back missing the rows that went with it.
 *  - A restore writes over a live object that took the name, or reattaches
 *    a row to a parent the caller cannot see.
 *  - Two operations on one entry both act on it.
 *
 * Each type makes a round trip: delete over REST, the entry is there, the
 * rows are gone, restore on the page, the rows are identical.
 *
 * A storage group that is deleted for good takes its folder in the script
 * store with it, by hand and by age. One in Recently Deleted, a live one and
 * a purge that rolls back keep it (#4185).
 *
 * The guard inputs:
 *  - who asks: a caller without <node>.create, a bundle whose group grants
 *    are outside the caller's sites, no REST route that restores;
 *  - two at once: restore and the retention sweep, restore and purge, two
 *    restores;
 *  - a database fault: a restore and a purge answer 500 with a reference, and
 *    the server log has the cause under it (#4630);
 *  - fails open: a missing table (a null constraintSnapshot() is in
 *    tests/recycle-policy.test.php);
 *  - edge input: a name a live object now holds, a truncated snapshot, an
 *    uppercase doType, a snapshot of version 2.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/recycle-bin-generic-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\User;
use FOG\Pages\RecycleBinManagement;
use FOG\Router\Problem;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/** Points the script store of a child at a folder of the test. */
function apiRouteRigHook()
{
    if ('' !== (string)getenv('SNAP_SCRIPT_ROOT')) {
        \FOG\Util\FosScriptStore::useRoot((string)getenv('SNAP_SCRIPT_ROOT'));
    }
}

if ('1' === getenv('SNAP_CHILD')) {
    $action = (string)getenv('BIN_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    // A page child waits at the same barrier as an API child, so two
    // operations really overlap.
    $barrier = (string)getenv('SNAP_BARRIER');
    if ('' !== $barrier) {
        touch($barrier . '.ready.' . getmypid());
        $until = microtime(true) + 20;
        while (!is_file($barrier . '.go') && microtime(true) < $until) {
            usleep(1000);
        }
    }
    if ('' !== (string)getenv('BIN_LOG_DIR')) {
        // The log of a child goes with its sandbox, and the test reads this one.
        define('FOG_LOG_DIR', (string)getenv('BIN_LOG_DIR'));
    }
    FogTestHarness::boot('recycle-bin-generic');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    apiRouteRigHook();
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    $_SESSION['_csrf_token'] = 'test-token';
    if ('destroy' === $action) {
        // Sync paths have no REST write route: the page and the model
        // destroy() reach deletemass() (#3158, unit 1).
        $class = 'FOG\\Items\\' . (string)getenv('BIN_CLASS');
        if (!(new $class((int)getenv('BIN_ID')))->destroy()) {
            http_response_code(500);
        }
        exit;
    }
    if ('sweep' === $action) {
        echo json_encode(\FOG\Audit\Retention::sweep());
        exit;
    }
    $page = (new \ReflectionClass(RecycleBinManagement::class))->newInstanceWithoutConstructor();
    if ('restore' === $action) {
        $page->recyclebinrestorePost();
    } elseif ('purge' === $action) {
        $page->recyclebinpurgePost();
    } else {
        $page->recyclebinlistPost();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP recycle bin generic: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The installed keys a server has, for the tables under test. Core
// declarations only; a key the scratch schema cannot take is left out.
$wanted = [
    'bundles', 'software', 'modules', 'hardwareModels', 'hardwareManufacturers',
    'syncPaths', 'architectures', 'os', 'imageTypes', 'imagePartitionTypes', 'keySequence'
];
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || is_string($rel['group'] ?? null)
        || (!in_array($rel['parent'], $wanted, true) && !in_array($rel['child'], $wanted, true))
    ) {
        continue;
    }
    try {
        $pdo->exec(sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s',
            $rel['child'],
            $rel['child'],
            $rel['column'],
            $rel['column'],
            $rel['parent'],
            $rel['pcolumn'],
            $rel['action']
        ));
    } catch (\PDOException $e) {
        // Not every declared key fits the scratch schema.
    }
}
// The point-back checks below need these keys. Without them the delete
// clears nothing and the checks would pass for the wrong reason.
$installedKeys = $pdo->query(
    'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'setup: the SET NULL keys the point-back checks need are installed',
    [] === array_diff(['fk_hosts_hostArchID', 'fk_hosts_hostHardwareModelID', 'fk_images_imageArchID'], $installedKeys)
);

$api = static function ($class, $id) use ($db) {
    if ('syncpath' === $class) {
        return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', '', [
            'BIN_ACTION' => 'destroy', 'BIN_CLASS' => 'SyncPath', 'BIN_ID' => (string)$id
        ], false);
    }
    return wsafeRequest(__FILE__, $db, 'DELETE', '/fog/' . $class . '/' . $id);
};
$pageHeaders = static function ($action, array $more = []) {
    return [
        'BIN_ACTION' => $action,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $more;
};
$page = static function ($action, $body = '', array $more = []) use ($db, $pageHeaders) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', $body, $pageHeaders($action, $more), false);
};
$rows = static function ($table, $where) use ($pdo) {
    return $pdo->query('SELECT * FROM `' . $table . '` WHERE ' . $where . ' ORDER BY 1')
        ->fetchAll(\PDO::FETCH_ASSOC);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$entry = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT doID FROM deletedObjects WHERE BINARY doType = ? AND doObjectID = ?');
    $q->execute([$type, (int)$id]);
    return (int)$q->fetchColumn();
};
$audits = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM auditLog WHERE alType = ? AND alSubjectID = ?');
    $q->execute([$type, (int)$id]);
    return (int)$q->fetchColumn();
};
$status = static function ($label, $code, array $response) use ($t) {
    $t->check(
        $label . ' (' . $response['status'] . ' ' . substr($response['body'], 0, 300) . ')',
        $response['status'] === $code
    );
};

// The fixtures.
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (1,'default')");
$pdo->exec("INSERT INTO `groups` (groupID,groupName) VALUES (401,'rt-group'),(402,'rt-out-group')");
$pdo->exec("INSERT INTO bundles (bID,bName) VALUES (201,'rt-bundle'),(202,'rt-other-bundle')");
$pdo->exec("INSERT INTO software (swID,swName,swPackage) VALUES (301,'rt-software','rt'),(302,'rt-software-two','rt2')");
$pdo->exec("INSERT INTO hardwareManufacturers (hwfID,hwfName) VALUES (701,'rt-maker'),(702,'rt-maker-two')");
$pdo->exec("INSERT INTO hardwareModels (hwmID,hwmName) VALUES (801,'rt-model'),(802,'rt-other-model')");
$pdo->exec("INSERT INTO architectures (archID,archName) VALUES (1001,'rtarch')");
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostHardwareModelID,hostHardwareModelManual,hostArchID) VALUES"
    . " (501,'rt-host',NULL,0,NULL),(502,'rt-pinned',801,1,NULL),(503,'rt-auto',801,0,1001)");
$pdo->exec("INSERT INTO bundleItems (biID,biBundleID,biType,biItemID,biSequence) VALUES"
    . " (2001,201,'software',301,1),(2002,202,'snapin',301,2),(2003,202,'software',301,3)");
$pdo->exec('INSERT INTO groupBundleAssoc (gbaID,gbaGroupID,gbaBundleID) VALUES (2101,401,201)');
$pdo->exec('INSERT INTO bundleAssoc (baID,baHostID,baBundleID) VALUES (2201,501,201)');
$pdo->exec('INSERT INTO hardwareModelBundleAssoc (hmbaID,hmbaModelID,hmbaBundleID,hmbaOSID) VALUES'
    . ' (2301,802,201,NULL),(2302,801,202,1)');
$pdo->exec('INSERT INTO softwareAssoc (swaID,swaHostID,swaSoftwareID) VALUES (2311,501,301)');
$pdo->exec('INSERT INTO groupSoftwareAssoc (gswaID,gswaGroupID,gswaSoftwareID) VALUES (2312,401,301),(2313,401,302)');
$pdo->exec("INSERT INTO softwareStatus (sstID,sstHostID,sstSoftwareID,sstStatus) VALUES (2314,501,301,'ok')");
$pdo->exec("INSERT INTO hardwareModelRules (hwrID,hwrModelID,hwrManufacturerID,hwrSource,hwrMode,hwrPattern)"
    . " VALUES (2401,801,702,'smbios','exact','RT-801')");
$pdo->exec("INSERT INTO hardwareManufacturerAliases (hwaID,hwaManufacturerID,hwaAlias) VALUES (2501,701,'rt-maker-alias')");
$pdo->exec("INSERT INTO modules (id,name,short_name) VALUES (601,'rt-module','rtmod')");
$pdo->exec('INSERT INTO moduleStatusByHost (msID,msHostID,msModuleID,msState) VALUES (2601,501,601,1)');
$pdo->exec('INSERT INTO groupModuleAssoc (gmaID,gmaGroupID,gmaModuleID) VALUES (2701,401,601)');
$pdo->exec("INSERT INTO syncPaths (spID,spName,spPath) VALUES (901,'rt-sync','rt/sync'),(904,'builtin','postdownloadscripts')");
$pdo->exec('INSERT INTO syncPathGroupAssoc (spgaID,spgaSyncPathID,spgaStorageGroupID,spgaPrimary) VALUES (2801,901,1,1)');
$pdo->exec("INSERT INTO os (osID,osName) VALUES (1002,'rt-os')");
$pdo->exec("INSERT INTO imageTypes (imageTypeID,imageTypeName,imageTypeValue) VALUES (1003,'rt-type','rt')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID,imagePartitionTypeName,imagePartitionTypeValue)"
    . " VALUES (1004,'rt-ptype','rp')");
$pdo->exec("INSERT INTO keySequence (ksID,ksValue,ksAscii) VALUES (1005,'rt-key','0x01')");

/**
 * Delete over REST, check the entry and the rows, restore on the page, and
 * check that every row is back as it was.
 */
$roundTrip = static function ($class, $id, array $tables) use ($t, $api, $page, $rows, $entry, $audits, $status) {
    $before = [];
    foreach ($tables as $table => $where) {
        $before[$table] = $rows($table, $where);
    }
    $status("$class: REST DELETE", 200, $api($class, $id));
    $doID = $entry($class, $id);
    $gone = true;
    foreach ($tables as $table => $where) {
        if ($rows($table, $where)) {
            $gone = false;
        }
    }
    $t->check("$class: one entry, and the object and its rows are gone", $doID > 0 && $gone);
    $restored = $page('restore', 'remitems[]=' . $doID);
    $status("$class: restore", 200, $restored);
    $diff = [];
    foreach ($tables as $table => $where) {
        if ($rows($table, $where) !== $before[$table]) {
            $diff[] = $table;
        }
    }
    $t->check("$class: every row is back, identical: " . implode(', ', $diff), [] === $diff && !$entry($class, $id));
    $t->check(
        "$class: the delete and the restore are audited once each",
        1 === $audits($class . '.deleted', $id) && 1 === $audits($class . '.restored', $id)
    );
    return $restored;
};

$roundTrip('bundle', 201, [
    'bundles' => 'bID=201',
    'bundleItems' => 'biBundleID=201',
    'groupBundleAssoc' => 'gbaBundleID=201',
    'bundleAssoc' => 'baBundleID=201',
    'hardwareModelBundleAssoc' => 'hmbaBundleID=201'
]);

$otherItems = $rows('bundleItems', 'biBundleID=202');
$roundTrip('software', 301, [
    'software' => 'swID=301',
    'bundleItems' => "biType='software' AND biItemID=301",
    'softwareAssoc' => 'swaSoftwareID=301',
    'groupSoftwareAssoc' => 'gswaSoftwareID=301',
    'softwareStatus' => 'sstSoftwareID=301'
]);
$t->check(
    'software: a snapin item with the same item id is untouched, and the other bundle keeps its software item',
    $otherItems === $rows('bundleItems', 'biBundleID=202')
    && 1 === $count("SELECT COUNT(*) FROM bundleItems WHERE biID=2002 AND biType='snapin' AND biItemID=301")
);

$roundTrip('module', 601, [
    'modules' => 'id=601',
    'moduleStatusByHost' => 'msModuleID=601',
    'groupModuleAssoc' => 'gmaModuleID=601'
]);
$roundTrip('hardwaremanufacturer', 701, [
    'hardwareManufacturers' => 'hwfID=701',
    'hardwareManufacturerAliases' => 'hwaManufacturerID=701'
]);

// The hardware model: its rules come back, and its hosts point back (D10).
$hostsBefore = $rows('hosts', 'hostID IN (502,503)');
$status('hardwaremodel: REST DELETE', 200, $api('hardwaremodel', 801));
$t->check(
    'hardwaremodel: the delete cleared the model of its hosts and released the pinned one',
    0 === $count('SELECT COUNT(*) FROM hosts WHERE hostHardwareModelID=801')
    && 0 === $count('SELECT COUNT(*) FROM hosts WHERE hostID=502 AND hostHardwareModelManual=1')
    && 0 === $count('SELECT COUNT(*) FROM hardwareModelRules WHERE hwrModelID=801')
);
$modelEntry = $entry('hardwaremodel', 801);
$restored = $page('restore', 'remitems[]=' . $modelEntry);
$status('hardwaremodel: restore', 200, $restored);
$t->check(
    'hardwaremodel: the rule and the bundle grant are back',
    1 === $count("SELECT COUNT(*) FROM hardwareModelRules WHERE hwrID=2401 AND hwrModelID=801 AND hwrPattern='RT-801'")
    && 1 === $count('SELECT COUNT(*) FROM hardwareModelBundleAssoc WHERE hmbaID=2302 AND hmbaModelID=801')
);
$t->check(
    'hardwaremodel: both hosts point back, the pinned one pinned again, and the report says so',
    $hostsBefore === $rows('hosts', 'hostID IN (502,503)')
    && false !== strpos($restored['body'], '2 rows that named the item now name it again')
);

$roundTrip('syncpath', 901, [
    'syncPaths' => 'spID=901',
    'syncPathGroupAssoc' => 'spgaSyncPathID=901'
]);

// The architecture of host 503 is cleared by its key and pointed back.
$roundTrip('architecture', 1001, ['architectures' => 'archID=1001']);
$t->check('architecture: the host that named it names it again', 1 === $count('SELECT COUNT(*) FROM hosts WHERE hostID=503 AND hostArchID=1001'));
$roundTrip('os', 1002, ['os' => 'osID=1002']);
$roundTrip('imagetype', 1003, ['imageTypes' => 'imageTypeID=1003']);
$roundTrip('imagepartitiontype', 1004, ['imagePartitionTypes' => 'imagePartitionTypeID=1004']);
$roundTrip('keysequence', 1005, ['keySequence' => 'ksID=1005']);

// --- Sync path guards ----------------------------------------------------
$r = $api('syncpath', 904);
$t->check(
    'syncpath: a built-in path is refused, kept, and not put in the bin (' . $r['status'] . ')',
    $r['status'] >= 400 && 1 === $count('SELECT COUNT(*) FROM syncPaths WHERE spID=904') && !$entry('syncpath', 904)
);
$pdo->exec("INSERT INTO syncPaths (spID,spName,spPath) VALUES (902,'rt-conflict','rt/conflict')");
$status('syncpath: delete the path that will conflict', 200, $api('syncpath', 902));
// A failed delete above leaves the path held; the checks below report it.
$pdo->exec("INSERT IGNORE INTO syncPaths (spID,spName,spPath) VALUES (903,'live-holder','rt/conflict')");
$conflict = $entry('syncpath', 902);
$r = $page('restore', 'remitems[]=' . $conflict);
$status('syncpath: a restore whose path a live path holds is refused', 409, $r);
$t->check(
    'syncpath: the refusal names the live holder, and the entry stays',
    false !== strpos($r['body'], '#903') && false !== strpos($r['body'], 'live-holder')
    && $entry('syncpath', 902) === $conflict && 0 === $count('SELECT COUNT(*) FROM syncPaths WHERE spID=902')
);

// --- Edge: a name a live object now holds ----------------------------------
$pdo->exec("INSERT INTO os (osID,osName) VALUES (1006,'rt-os-dup')");
$status('os: delete the os whose name will be taken', 200, $api('os', 1006));
$pdo->exec("INSERT INTO os (osID,osName) VALUES (1007,'rt-os-dup')");
$r = $page('restore', 'remitems[]=' . $entry('os', 1006));
$status('os: a restore whose name a live os holds is refused', 409, $r);
$t->check('os: the refusal names the live os', false !== strpos($r['body'], '#1007'));

// --- Fails open: a missing table -----------------------------------------
$pdo->exec('RENAME TABLE groupSoftwareAssoc TO groupSoftwareAssocHidden');
$r = $api('software', 302);
$pdo->exec('RENAME TABLE groupSoftwareAssocHidden TO groupSoftwareAssoc');
$t->check(
    'software: a missing table refuses the delete, keeps the software and stores nothing (' . $r['status'] . ')',
    200 !== $r['status'] && 1 === $count('SELECT COUNT(*) FROM software WHERE swID=302')
    && !$entry('software', 302) && 1 === $count('SELECT COUNT(*) FROM groupSoftwareAssoc WHERE gswaID=2313')
);

// --- Who asks ------------------------------------------------------------
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site'),(20,'Other site')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
$pdo->exec('INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (10,401),(20,402)');
$pdo->exec("INSERT INTO bundles (bID,bName) VALUES (203,'rt-scoped-bundle')");
$pdo->exec('INSERT INTO groupBundleAssoc (gbaID,gbaGroupID,gbaBundleID) VALUES (2102,401,203),(2103,402,203)');
$status('bundle: delete the bundle with grants in two sites', 200, $api('bundle', 203));
$scoped = $entry('bundle', 203);
$bundleGrants = ['BIN_GRANTS' => 'bundle.view,bundle.create,bundle.delete'];
$r = $page('list', 'type=bundle', $bundleGrants);
$t->check('bundle: a bundle-only caller lists the bundle', 200 === $r['status'] && false !== strpos($r['body'], 'rt-scoped-bundle'));
$status('bundle: a caller without bundle.create cannot restore', 403,
    $page('restore', 'remitems[]=' . $scoped, ['BIN_GRANTS' => 'bundle.view']));
$r = $page('restore', 'remitems[]=' . $scoped, $bundleGrants);
$status('bundle: a caller limited to one site restores the bundle', 200, $r);
$t->check(
    'bundle: the grant in the caller\'s site is back, the other is skipped and reported',
    1 === $count('SELECT COUNT(*) FROM groupBundleAssoc WHERE gbaID=2102')
    && 0 === $count('SELECT COUNT(*) FROM groupBundleAssoc WHERE gbaID=2103')
    && false !== strpos($r['body'], 'Group #402 was not restored: it is outside your sites.')
);
$pdo->exec("INSERT INTO os (osID,osName) VALUES (1013,'rt-os-rest')");
$status('os: delete for the REST restore probe', 200, $api('os', 1013));
$probe = [
    wsafeRequest(__FILE__, $db, 'POST', '/fog/recyclebin/restore', '{"id":1}'),
    wsafeRequest(__FILE__, $db, 'POST', '/fog/deletedobject/' . $entry('os', 1013) . '/restore', '{}'),
    wsafeRequest(__FILE__, $db, 'PUT', '/fog/deletedobject/' . $entry('os', 1013), '{}')
];
$t->check(
    'REST: no route restores an entry (' . implode(',', array_column($probe, 'status')) . ')',
    !in_array(200, array_column($probe, 'status'), true)
    && 0 === $count('SELECT COUNT(*) FROM os WHERE osID=1013') && $entry('os', 1013) > 0
);
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM siteGroupMembers');
$pdo->exec('DELETE FROM sites');

// --- Two at once ---------------------------------------------------------
$pdo->exec("INSERT INTO os (osID,osName) VALUES (1008,'rt-race'),(1009,'rt-race-purge'),(1010,'rt-race-sweep')");
foreach ([1008, 1009, 1010] as $id) {
    $status("os $id: delete for a race", 200, $api('os', $id));
}
$race = $entry('os', 1008);
wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', 'remitems[]=' . $race, $pageHeaders('restore')],
    ['POST', '/fog/management/index.php', 'remitems[]=' . $race, $pageHeaders('restore')]
]);
$t->check(
    'two restores: the entry is consumed once',
    !$entry('os', 1008) && 1 === $count('SELECT COUNT(*) FROM os WHERE osID=1008')
    && 1 === $audits('os.restored', 1008)
);
$race = $entry('os', 1009);
wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', 'remitems[]=' . $race, $pageHeaders('restore')],
    ['POST', '/fog/management/index.php', 'remitems[]=' . $race, $pageHeaders('purge')]
]);
$live = $count('SELECT COUNT(*) FROM os WHERE osID=1009');
$t->check(
    'restore and purge: exactly one wins, and the object matches the winner',
    !$entry('os', 1009) && 1 === $audits('os.restored', 1009) + $audits('os.purged', 1009)
    && $live === $audits('os.restored', 1009)
);
$pdo->exec("INSERT INTO globalSettings (settingKey,settingDesc,settingValue,settingCategory)"
    . " VALUES ('FOG_RECYCLEBIN_RETENTION_DAYS','',1,'General Settings')"
    . " ON DUPLICATE KEY UPDATE settingValue=1");
$race = $entry('os', 1010);
$pdo->exec("UPDATE deletedObjects SET doDeletedAt='2000-01-01 00:00:00' WHERE doID=" . $race);
wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', 'remitems[]=' . $race, $pageHeaders('restore')],
    ['POST', '/fog/management/index.php', '', $pageHeaders('sweep')]
]);
$live = $count('SELECT COUNT(*) FROM os WHERE osID=1010');
$t->check(
    'restore and the retention sweep: the entry goes once, and the object is back only if the restore won',
    !$count('SELECT COUNT(*) FROM deletedObjects WHERE doID=' . $race)
    && $live === $audits('os.restored', 1010)
);
$pdo->exec("UPDATE globalSettings SET settingValue=0 WHERE settingKey='FOG_RECYCLEBIN_RETENTION_DAYS'");

// --- Edge: stored entries the engine did not write -------------------------
$insert = $pdo->prepare('INSERT INTO deletedObjects (doType,doObjectID,doName,doSnapshot,doDeletedBy,doDeletedAt)'
    . ' VALUES (?,?,?,?,1,NOW())');
$bundleSnap = json_encode([
    'version' => 1,
    'root' => ['table' => 'bundles', 'row' => ['bID' => 204, 'bName' => 'rt-upper', 'bDescription' => null,
        'bCreatedBy' => '', 'bCreatedTime' => '2026-12-21 00:00:00']],
    'tables' => [], 'edges' => [], 'omitted' => [], 'unrestorable' => [], 'affected' => []
]);
$insert->execute(['BUNDLE', 204, 'rt-upper', $bundleSnap]);
$upper = (int)$pdo->lastInsertId();
$r = $page('list', 'type=bundle', $bundleGrants);
$t->check('uppercase doType: not listed as a bundle', 200 === $r['status'] && false === strpos($r['body'], 'rt-upper'));
$r = $page('restore', 'remitems[]=' . $upper);
$status('uppercase doType: a restore is refused', 409, $r);
$t->check('uppercase doType: nothing is written', 0 === $count('SELECT COUNT(*) FROM bundles WHERE bID=204'));
$status('uppercase doType: a bundle-only caller cannot purge it', 403,
    $page('purge', 'remitems[]=' . $upper, $bundleGrants));

$osSnap = static function ($version, $id, $name) {
    return json_encode([
        'version' => $version,
        'root' => ['table' => 'os', 'row' => ['osID' => $id, 'osName' => $name, 'osDescription' => '', 'osFamily' => 'other']],
        'tables' => [], 'edges' => [], 'omitted' => [], 'unrestorable' => [], 'affected' => []
    ]);
};
$insert->execute(['os', 1011, 'rt-v2', $osSnap(2, 1011, 'rt-v2')]);
$v2 = (int)$pdo->lastInsertId();
$r = $page('restore', 'remitems[]=' . $v2);
$status('version 2: a restore is refused', 409, $r);
$t->check('version 2: the message says why, and the entry stays',
    false !== strpos($r['body'], 'newer version') && 1 === $count('SELECT COUNT(*) FROM deletedObjects WHERE doID=' . $v2)
    && 0 === $count('SELECT COUNT(*) FROM os WHERE osID=1011'));
$insert->execute(['os', 1012, 'rt-trunc', substr($osSnap(1, 1012, 'rt-trunc'), 0, 40)]);
$trunc = (int)$pdo->lastInsertId();
$r = $page('restore', 'remitems[]=' . $trunc);
$status('truncated: a restore is refused', 409, $r);
$t->check('truncated: nothing is written, and the entry stays',
    0 === $count('SELECT COUNT(*) FROM os WHERE osID=1012') && 1 === $count('SELECT COUNT(*) FROM deletedObjects WHERE doID=' . $trunc));
$status('truncated: an administrator can still purge it', 200, $page('purge', 'remitems[]=' . $trunc));

// A type whose plugin was removed.
$insert->execute(['synthwidget', 5, 'rt-widget', json_encode([
    'version' => 1, 'plugin' => 'synth',
    'root' => ['table' => 'synthWidgets', 'row' => ['swgID' => 5, 'swgName' => 'rt-widget']],
    'tables' => [], 'edges' => [], 'omitted' => [], 'unrestorable' => [], 'affected' => []
])]);
$widget = (int)$pdo->lastInsertId();
$r = $page('list', '');
$t->check('removed plugin: an administrator sees the entry, named with its plugin',
    false !== strpos($r['body'], 'rt-widget') && false !== strpos($r['body'], 'synth plugin'));
$r = $page('list', '', $bundleGrants);
$t->check('removed plugin: nobody else sees it', false === strpos($r['body'], 'rt-widget'));
$r = $page('restore', 'remitems[]=' . $widget);
$status('removed plugin: a restore is refused', 409, $r);
$t->check('removed plugin: the refusal names the plugin', false !== strpos($r['body'], 'synth'));
$status('removed plugin: purge needs *', 403, $page('purge', 'remitems[]=' . $widget, $bundleGrants));
$status('removed plugin: an administrator purges it', 200, $page('purge', 'remitems[]=' . $widget));
$t->check('removed plugin: the entry is gone and the purge audited',
    0 === $count('SELECT COUNT(*) FROM deletedObjects WHERE doID=' . $widget) && 1 === $audits('synthwidget.purged', 5));

// --- A list that cannot be read (#4622) --------------------------------------
$pdo->exec('RENAME TABLE `deletedObjects` TO `deletedObjectsAway`');
$r = $page('list', '');
$pdo->exec('RENAME TABLE `deletedObjectsAway` TO `deletedObjects`');
$status('unreadable list: the answer is a 500', 500, $r);
$t->check('unreadable list: the answer has the generic text, its code and a reference, and nothing else', [
    'error' => Problem::genericText(),
    'code' => 'server.internal',
    'instance' => 'urn:fog:request:ID'
] === json_decode($r['body'], true));
// The body has a fixed text in place of the ID. The raw answer has the ID.
$id = preg_match('/urn:fog:request:([0-9a-f]{32})/', $r['raw'], $match) ? $match[1] : 'no reference';
$t->check(
    "unreadable list: the reference $id finds the one log entry: " . $r['log'],
    1 === substr_count($r['log'], ' recently deleted list: ')
    && 1 === preg_match(
        "/FOG API $id\\b.* recently deleted list: RuntimeException: Unable to read Recently Deleted\\./",
        $r['log']
    )
);
$status('unreadable list: it is back with its table', 200, $page('list', ''));

// --- A restore and a purge that the database refuses (#4630) -----------------
$pdo->exec("INSERT INTO os (osID,osName) VALUES (1013,'rt-os-fault')");
$status('database fault: delete the os', 200, $api('os', 1013));
$faulty = $entry('os', 1013);
$pdo->exec('RENAME TABLE `os` TO `osAway`');
$answers = ['restore' => $page('restore', 'remitems[]=' . $faulty)];
$pdo->exec('RENAME TABLE `osAway` TO `os`');
$pdo->exec("CREATE TRIGGER rt_no_purge BEFORE DELETE ON deletedObjects FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rt-refused-delete'");
$answers['purge'] = $page('purge', 'remitems[]=' . $faulty);
$pdo->exec('DROP TRIGGER rt_no_purge');
foreach (['restore' => '\.os\b', 'purge' => 'rt-refused-delete'] as $action => $cause) {
    $r = $answers[$action];
    $status("$action with a database fault: the answer is a 500", 500, $r);
    $t->check("$action with a database fault: the answer has the text of the page, its code and a reference, and nothing else", [
        'error' => 'The recycle bin operation failed.',
        'code' => 'server.internal',
        'instance' => 'urn:fog:request:ID'
    ] === json_decode($r['body'], true));
    $id = preg_match('/urn:fog:request:([0-9a-f]{32})/', $r['raw'], $match) ? $match[1] : 'no reference';
    $t->check(
        "$action with a database fault: the reference $id finds the cause: " . $r['log'],
        1 === preg_match("/FOG API $id\\b.* recycle bin: .*SQLSTATE.*$cause/", $r['log'])
    );
}
$t->check('database fault: the entry stays in Recently Deleted', $faulty > 0 && $faulty === $entry('os', 1013));
$status('database fault: the restore works again', 200, $page('restore', 'remitems[]=' . $faulty));
$r = $page('restore', 'remitems[]=' . $faulty);
$status('an entry that is gone: 404', 404, $r);
$t->check(
    'an entry that is gone: the refusal has no reference and writes no entry: ' . $r['log'],
    ['error' => 'That item is no longer in Recently Deleted.'] === json_decode($r['body'], true)
    && false === strpos($r['log'], 'FOG API')
);

// --- The script folder of a storage group (#4185) ---------------------------
$work = sys_get_temp_dir() . '/recycle-bin-scripts-' . getmypid() . '-' . bin2hex(random_bytes(4));
(mkdir($work . '/store', 0700, true) && mkdir($work . '/log/faults', 0700, true)) || exit(1);
$dropWork = static function (string $path) use (&$dropWork): void {
    $isFolder = is_dir($path) && !is_link($path);
    foreach ($isFolder ? array_diff(scandir($path), ['.', '..']) : [] as $name) {
        $dropWork($path . '/' . $name);
    }
    $isFolder ? rmdir($path) : @unlink($path);
};
$creator = getmypid();
register_shutdown_function(static function () use ($dropWork, $work, $creator) {
    if (getmypid() === $creator) {
        @chmod($work . '/store', 0700);
        $dropWork($work);
    }
});
$store = $work . '/store';
$faults = static function () use ($work): string {
    return (string)@file_get_contents($work . '/log/faults/faults-web.log');
};
$onStore = ['SNAP_SCRIPT_ROOT' => $store, 'BIN_LOG_DIR' => $work . '/log'];
/** A storage group with a script, that was deleted: its entry. */
$binGroup = static function (int $id) use ($pdo, $db, $entry, $status, $store, $onStore): int {
    $pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES ($id,'rt-storage-$id')");
    mkdir("$store/$id/postinit", 0700, true);
    mkdir("$store/$id/postdownload", 0700, true);
    file_put_contents("$store/$id/postinit/fog.postinit", "script $id");
    $status("storagegroup $id: REST DELETE", 200, wsafeRequest(__FILE__, $db, 'DELETE', "/fog/storagegroup/$id", '', $onStore));
    return $entry('storagegroup', $id);
};
$hasScript = static function (int $id) use ($store): bool {
    clearstatcache();
    return "script $id" === @file_get_contents("$store/$id/postinit/fog.postinit");
};
$age = static function (int ...$doIDs) use ($pdo): void {
    $pdo->exec("UPDATE deletedObjects SET doDeletedAt='2000-01-01 00:00:00' WHERE doID IN (" . implode(',', $doIDs) . ')');
};
$bin = $binGroup(50);
$t->check('storagegroup: in Recently Deleted it keeps its scripts', $bin > 0 && $hasScript(50));
$status('storagegroup: restore', 200, $page('restore', 'remitems[]=' . $bin, $onStore));
$t->check('storagegroup: ...and has them after a restore',
    1 === $count('SELECT COUNT(*) FROM nfsGroups WHERE ngID=50') && !$entry('storagegroup', 50) && $hasScript(50));

$bin = $binGroup(51);
file_put_contents($store . '/.import-pending', "51\n52\n");
$pdo->exec("CREATE TRIGGER rt_purge BEFORE INSERT ON auditLog FOR EACH ROW BEGIN "
    . "IF NEW.alType = 'storagegroup.purged' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no audit'; END IF; END");
$r = $page('purge', 'remitems[]=' . $bin, $onStore);
$pdo->exec('DROP TRIGGER rt_purge');
$t->check('storagegroup: a purge that rolls back keeps the entry and the folder (' . $r['status'] . ')',
    200 !== $r['status'] && $entry('storagegroup', 51) === $bin && $hasScript(51));
$status('storagegroup: purge', 200, $page('purge', 'remitems[]=' . $bin, $onStore));
$t->check('storagegroup: a purge by hand removes the folder, and the id from the pending list',
    !$entry('storagegroup', 51) && !file_exists($store . '/51') && $hasScript(50)
    && "52\n" === (string)@file_get_contents($store . '/.import-pending'));

$old = $binGroup(52);
$young = $binGroup(53);
$age($old);
$pdo->exec("UPDATE globalSettings SET settingValue=1 WHERE settingKey='FOG_RECYCLEBIN_RETENTION_DAYS'");
$status('storagegroup: the retention sweep', 200, $page('sweep', '', $onStore));
$t->check('storagegroup: the sweep removes the folder of the old entry only', !$entry('storagegroup', 52) && !file_exists($store . '/52')
    && $entry('storagegroup', 53) === $young && $hasScript(53));

// A group that is live, or has a second entry, with the id of the entry.
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (53,'rt-live-again')");
$status('storagegroup: purge the entry of a live group', 200, $page('purge', 'remitems[]=' . $young, $onStore));
$t->check('storagegroup: the folder of a live group stays, by hand', !$entry('storagegroup', 53) && $hasScript(53));
$insert->execute(['storagegroup', 53, 'rt-storage-53', '{}']);
$age((int)$pdo->lastInsertId());
$status('storagegroup: sweep the entry of a live group', 200, $page('sweep', '', $onStore));
$t->check('storagegroup: ...and by age', !$entry('storagegroup', 53) && $hasScript(53));
$bin = $binGroup(54);
$insert->execute(['storagegroup', 54, 'rt-storage-54', '{}']);
$age($bin);
$status('storagegroup: sweep one of two entries', 200, $page('sweep', '', $onStore));
$t->check('storagegroup: another entry in Recently Deleted keeps the folder', $entry('storagegroup', 54) > 0 && $hasScript(54));
$pdo->exec("UPDATE globalSettings SET settingValue=0 WHERE settingKey='FOG_RECYCLEBIN_RETENTION_DAYS'");
$t->check('storagegroup: no fault was logged', false === strpos($faults(), 'script folder'));

if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
    echo "NOTE root ignores the mode of a folder: a folder that cannot be removed is not tested\n";
} else {
    $bin = $binGroup(55);
    chmod($store, 0500);
    $status('storagegroup: purge with a store that is closed for changes', 200, $page('purge', 'remitems[]=' . $bin, $onStore));
    chmod($store, 0700);
    $log = $faults();
    $t->check("storagegroup: the group is gone, and the error log names the folder: $log",
        !$entry('storagegroup', 55) && 1 === $audits('storagegroup.purged', 55) && is_dir($store . '/55')
        && false !== strpos($log, "could not clean up its script folder $store/55."));
}

// --- D11: a restored host is created again for a webhook -------------------
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (504,'rt-webhook-host')");
$status('host: REST DELETE for the webhook check', 200, $api('host', 504));
$status('host: restore for the webhook check', 200, $page('restore', 'remitems[]=' . $entry('host', 504)));
$t->check(
    'host: the restore queues host.created with restored true',
    1 === $count("SELECT COUNT(*) FROM webhookEvents WHERE wevWireName='host.created'"
        . " AND wevPayload LIKE '%\"hostID\":504%' AND wevPayload LIKE '%\"restored\":true%'")
);

$t->finish();
