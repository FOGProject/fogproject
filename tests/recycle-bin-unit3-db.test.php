<?php
/**
 * Recently Deleted for groups, registration profiles and storage groups
 * (#3158, Phase 3 unit 3), and the empty archive delete of #3279, over the
 * real router, the real page and a real scratch database.
 *
 * THE RISK.
 *  - A group, a registration profile or a storage group is gone for good
 *    when it is deleted, or comes back without its links.
 *  - A restored group reattaches a host that is gone or that the caller
 *    cannot see.
 *  - A restored profile has no boot menu entry, or points at a gone one.
 *  - A storage group that still has nodes is deleted, and its nodes are
 *    left pointing at nothing.
 *  - A delete whose rows a concurrent delete took answers success (#3279).
 *  - A refused group delete leaves an audit row that reads allowed.
 *
 * The guard inputs:
 *  - who asks: a site-bounded caller (delete refused for a group with a
 *    host outside their sites; restore skips that host; a group of another
 *    site is hidden), a plugin scope hook that denies one group;
 *  - two at once: a delete that loses its rows to a concurrent delete, two
 *    deletes of one group, a group restore beside a member host delete;
 *  - fails closed: a missing table on delete, a missing menu table on a
 *    profile restore;
 *  - edge input: an empty group, a member deleted since, the restore order
 *    of a group and its host.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: the #3279 cases force a race between two connections and
 * need the DELETE request to read the row inside a 3 s lock window.
 *
 * Usage: FOG_TEST_DSN=... php tests/recycle-bin-unit3-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\User;
use FOG\Pages\RecycleBinManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The router child calls this before the request runs: a plugin scope hook
 * that denies one group, when BIN_DENY_GROUP names it.
 *
 * @param object $db The fake database of the harness.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    unit3DenyGroup();
}

/**
 * Registers an OBJECT_SCOPE_CHECK listener that denies BIN_DENY_GROUP, as a
 * plugin that scopes groups does.
 *
 * @return void
 */
function unit3DenyGroup()
{
    if ('' === (string)getenv('BIN_DENY_GROUP')) {
        return;
    }
    $denied = (int)getenv('BIN_DENY_GROUP');
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        function ($arguments) use ($denied) {
            if ('group' === $arguments['node'] && $denied === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
}

if ('1' === getenv('SNAP_CHILD')) {
    $action = (string)getenv('BIN_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    $hold = null;
    $table = [];
    if ('hold' === $action) {
        // A concurrent delete. The lock is taken BEFORE this child says it
        // is ready, so the DELETE request cannot lock the row first.
        // BIN_TABLE is a fixed name from this file: `groups` or `os`.
        $table = 'os' === getenv('BIN_TABLE') ? ['os', 'osID'] : ['groups', 'groupID'];
        $hold = wsafePdo((string)getenv('SNAP_REAL_DB'));
        $hold->beginTransaction();
        $hold->query(sprintf('SELECT %2$s FROM `%1$s` WHERE %2$s = %3$d FOR UPDATE', $table[0], $table[1], (int)getenv('BIN_ID')))
            ->fetchAll();
    }
    $barrier = (string)getenv('SNAP_BARRIER');
    if ('' !== $barrier) {
        touch($barrier . '.ready.' . getmypid());
        $until = microtime(true) + 20;
        while (!is_file($barrier . '.go') && microtime(true) < $until) {
            usleep(1000);
        }
    }
    if (null !== $hold) {
        // Wait while the other request reads that the row exists (a plain
        // read, which the lock does not block), then delete it and commit.
        usleep(3000000);
        $hold->exec(sprintf('DELETE FROM `%1$s` WHERE %2$s = %3$d', $table[0], $table[1], (int)getenv('BIN_ID')));
        $hold->commit();
        exit;
    }
    FogTestHarness::boot('recycle-bin-unit3');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    unit3DenyGroup();
    $_SESSION['_csrf_token'] = 'test-token';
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
    echo "SKIP recycle bin unit 3: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The installed keys a server has, for the tables under test. Core
// declarations only; a key the scratch schema cannot take is left out.
$wanted = ['groups', 'groupMembers', 'regProfiles', 'nfsGroups'];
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
$installedKeys = $pdo->query(
    'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'setup: the keys the checks need are installed',
    [] === array_diff([
        'fk_groupMembers_gmGroupID', 'fk_groupMembers_gmHostID', 'fk_regProfileGroups_rpgProfileID',
        'fk_nfsGroupMembers_ngmGroupID', 'fk_imageGroupAssoc_igaStorageGroupID', 'fk_networkScopes_nsRegProfileID'
    ], $installedKeys)
);

$api = static function ($class, $id, array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'DELETE', '/fog/' . $class . '/' . $id, '', $more);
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
// The outcome and text of the newest audit row that names the request's
// message: the gate row the router marks, or the refusal row.
$auditFor = static function ($needle) use ($pdo) {
    $q = $pdo->prepare('SELECT alOutcome, alText FROM auditLog WHERE alText LIKE ? ORDER BY alID DESC LIMIT 1');
    $q->execute(['%' . $needle . '%']);
    return $q->fetch(\PDO::FETCH_ASSOC) ?: ['alOutcome' => '', 'alText' => ''];
};
$status = static function ($label, $code, array $response) use ($t) {
    $t->check(
        $label . ' (' . $response['status'] . ' ' . substr($response['body'], 0, 300) . ')',
        $response['status'] === $code
    );
};

// The fixtures.
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (1,'default'),(801,'u3-sg'),(802,'u3-sg-nodes')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmGroupID,ngmRootPath,ngmFTPPath,ngmHostname,ngmUser)"
    . " VALUES (8201,'u3-node',802,'/images','/images','192.0.2.20','fogproject')");
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (501,'u3-a'),(502,'u3-b'),(503,'u3-out'),(504,'u3-gone'),"
    . "(505,'u3-order'),(506,'u3-race')");
$pdo->exec("INSERT INTO `groups` (groupID,groupName) VALUES (401,'u3-group'),(402,'u3-empty'),(403,'u3-lost-member'),"
    . "(405,'u3-order-group'),(406,'u3-mixed'),(407,'u3-other-site'),(408,'u3-hooked'),(409,'u3-held'),"
    . "(410,'u3-twice'),(411,'u3-race-group'),(412,'u3-missing-table')");
// #3089: the origin of a group comes back with it. The round trip of group
// 401 compares every column.
$pdo->exec("UPDATE `groups` SET `groupExportOrigin` = 'local' WHERE `groupID` = 401");
$pdo->exec('INSERT INTO groupMembers (gmID,gmHostID,gmGroupID) VALUES (4011,501,401),(4012,502,401),'
    . '(4031,501,403),(4032,504,403),(4051,505,405),(4061,501,406),(4062,503,406),(4111,506,411),(4121,501,412)');
$pdo->exec("INSERT INTO bundles (bID,bName) VALUES (201,'u3-bundle')");
$pdo->exec('INSERT INTO groupBundleAssoc (gbaID,gbaGroupID,gbaBundleID) VALUES (4013,401,201)');
$pdo->exec("INSERT INTO modules (id,name,short_name) VALUES (601,'u3-module','u3mod')");
$pdo->exec('INSERT INTO groupModuleAssoc (gmaID,gmaGroupID,gmaModuleID) VALUES (4014,401,601),(4122,412,601)');
$pdo->exec("INSERT INTO software (swID,swName,swPackage) VALUES (301,'u3-software','u3')");
$pdo->exec('INSERT INTO groupSoftwareAssoc (gswaID,gswaGroupID,gswaSoftwareID) VALUES (4015,401,301)');
$pdo->exec("INSERT INTO scheduledTasks (stID,stName,stType,stTaskTypeID,stIsGroup,stGroupHostID)"
    . " VALUES (4016,'u3-group-schedule','C',1,'1',401)");
$pdo->exec("INSERT INTO pxeMenu (pxeID,pxeName,pxeDesc,pxeArgs,pxeRegOnly)"
    . " VALUES (9701,'fog.reg.u3p','Register: u3-profile','mode=autoreg regprofile=u3p',0)");
$pdo->exec("INSERT INTO regProfiles (rpID,rpName,rpSlug,rpMask,rpManageMenu,rpMenuID,rpShutdown)"
    . " VALUES (701,'u3-profile','u3p','u3-*',1,9701,1),(702,'u3-plain','u3plain','u3plain-*',0,NULL,0),"
    . "(703,'u3-fail','u3fail','u3fail-*',1,NULL,0)");
$pdo->exec('INSERT INTO regProfileGroups (rpgID,rpgProfileID,rpgGroupID) VALUES (7011,701,401),(7012,701,402)');
$pdo->exec("INSERT INTO networkScopes (nsID,nsName,nsKind,nsNetwork,nsPrefix,nsRangeStart,nsRangeEnd,nsRegProfileID,nsStorageGroupID)"
    . " VALUES (7101,'u3-scope','dhcp','192.0.2.0',24,'192.0.2.10','192.0.2.20',701,801)");
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID) VALUES (901,'u3-image','u3img',1,1)");
$pdo->exec('INSERT INTO imageGroupAssoc (igaID,igaImageID,igaStorageGroupID,igaPrimary) VALUES (8011,901,801,1)');
$pdo->exec("INSERT INTO snapins (sID,sName,sFilePath) VALUES (951,'u3-snapin','u3.exe')");
$pdo->exec('INSERT INTO snapinGroupAssoc (sgaID,sgaSnapinID,sgaStorageGroupID,sgaPrimary) VALUES (8012,951,801,1)');

/**
 * Delete over REST, check the entry and the rows, restore on the page, and
 * check that every row is back as it was.
 */
$roundTrip = static function ($class, $id, array $tables) use ($t, $api, $page, $rows, $entry, $audits, $status) {
    $before = [];
    foreach ($tables as $table => $where) {
        $before[$table] = $rows($table, $where);
    }
    $status("$class $id: REST DELETE", 200, $api($class, $id));
    $doID = $entry($class, $id);
    $gone = true;
    foreach ($tables as $table => $where) {
        if ($rows($table, $where)) {
            $gone = false;
        }
    }
    $t->check("$class $id: one entry, and the object and its rows are gone", $doID > 0 && $gone);
    $restored = $page('restore', 'remitems[]=' . $doID);
    $status("$class $id: restore", 200, $restored);
    $diff = [];
    foreach ($tables as $table => $where) {
        if ($rows($table, $where) !== $before[$table]) {
            $diff[] = $table;
        }
    }
    $t->check("$class $id: every row is back, identical: " . implode(', ', $diff), [] === $diff && !$entry($class, $id));
    $t->check(
        "$class $id: the delete and the restore are audited once each",
        1 === $audits($class . '.deleted', $id) && 1 === $audits($class . '.restored', $id)
    );
    return $restored;
};

// --- Round trips -----------------------------------------------------------
$r = $roundTrip('group', 401, [
    'groups' => 'groupID=401',
    'groupMembers' => 'gmGroupID=401',
    'groupBundleAssoc' => 'gbaGroupID=401',
    'groupModuleAssoc' => 'gmaGroupID=401',
    'groupSoftwareAssoc' => 'gswaGroupID=401',
    'regProfileGroups' => 'rpgGroupID=401'
]);
$t->check(
    'group 401: its schedule is not restored, and the notes say a runtime row was left out',
    0 === $count('SELECT COUNT(*) FROM scheduledTasks WHERE stID=4016')
    && false !== strpos($r['body'], '1 runtime row was left out')
);
// Edge: a group with no members and no links.
$roundTrip('group', 402, ['groups' => 'groupID=402']);

// A member deleted since: the live member comes back, the gone one is
// skipped and named.
$status('group 403: REST DELETE', 200, $api('group', 403));
$status('host 504: REST DELETE after its group', 200, $api('host', 504));
$r = $page('restore', 'remitems[]=' . $entry('group', 403));
$status('group 403: restore', 200, $r);
$t->check(
    'group 403: the live member is back, the gone one is skipped and reported',
    1 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmID=4031')
    && 0 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=504')
    && false !== strpos($r['body'], 'Host #504 was not restored: it no longer exists.')
);

// Restore order: the host went first, so its copy holds the membership.
// Group first, then its host, and the membership is back.
$status('host 505: REST DELETE before its group', 200, $api('host', 505));
$status('group 405: REST DELETE', 200, $api('group', 405));
$status('group 405: restore first', 200, $page('restore', 'remitems[]=' . $entry('group', 405)));
$status('host 505: restore after its group', 200, $page('restore', 'remitems[]=' . $entry('host', 505)));
$t->check(
    'group 405 then host 505: the membership is back',
    1 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=505 AND gmGroupID=405')
);

// The registration profile: its groups and its network scope come back,
// and it makes its menu entry again.
$profileBefore = $rows('regProfiles', 'rpID=701');
$groupsBefore = $rows('regProfileGroups', 'rpgProfileID=701');
$status('regprofile 701: REST DELETE', 200, $api('regprofile', 701));
$t->check(
    'regprofile 701: the profile, its group links and its menu entry are gone; the scope is cleared',
    0 === $count('SELECT COUNT(*) FROM regProfiles WHERE rpID=701')
    && 0 === $count('SELECT COUNT(*) FROM regProfileGroups WHERE rpgProfileID=701')
    && 0 === $count('SELECT COUNT(*) FROM pxeMenu WHERE pxeID=9701')
    && 1 === $count('SELECT COUNT(*) FROM networkScopes WHERE nsID=7101 AND nsRegProfileID IS NULL')
    && $entry('regprofile', 701) > 0
);
$r = $page('restore', 'remitems[]=' . $entry('regprofile', 701));
$status('regprofile 701: restore', 200, $r);
$profileAfter = $rows('regProfiles', 'rpID=701');
$menuID = (int)($profileAfter[0]['rpMenuID'] ?? 0);
$t->check(
    'regprofile 701: the profile is back as it was, but for its new menu entry id',
    isset($profileAfter[0]) && array_diff_key($profileAfter[0], ['rpMenuID' => 1])
        === array_diff_key($profileBefore[0], ['rpMenuID' => 1])
    && $groupsBefore === $rows('regProfileGroups', 'rpgProfileID=701')
);
$t->check(
    'regprofile 701: it made its menu entry again, and its scope points back',
    $menuID > 0 && 1 === $count("SELECT COUNT(*) FROM pxeMenu WHERE pxeID=$menuID AND pxeName='fog.reg.u3p'"
        . " AND pxeArgs='mode=autoreg regprofile=u3p'")
    && 1 === $count('SELECT COUNT(*) FROM networkScopes WHERE nsID=7101 AND nsRegProfileID=701')
);
$t->check(
    'regprofile 701: the notes say the menu entry was made again, and do not call it lost',
    false === strpos($r['body'], 'no declared key') && false === strpos($r['body'], 'that field is now empty')
    && false !== strpos($r['body'], 'The boot menu entry was made again')
    && 1 === $audits('regprofile.deleted', 701) && 1 === $audits('regprofile.restored', 701)
);
// The scope lost its network while the profile was deleted (#3688). A scope
// with no network has no registration profile, so it does not point back.
$scopeWas = $rows('networkScopes', 'nsID=7101')[0];
$api('regprofile', 701);
$pdo->exec('UPDATE networkScopes SET nsNetwork=NULL, nsPrefix=NULL WHERE nsID=7101');
$status('regprofile 701: restore, its scope has no network now', 200, $page('restore', 'remitems[]=' . $entry('regprofile', 701)));
$t->check(
    'regprofile 701: it is back, and a scope with no network does not point back to it',
    1 === $count('SELECT COUNT(*) FROM regProfiles WHERE rpID=701')
    && 1 === $count('SELECT COUNT(*) FROM networkScopes WHERE nsID=7101 AND nsRegProfileID IS NULL')
);
$pdo->prepare('UPDATE networkScopes SET nsNetwork=?, nsPrefix=?, nsRegProfileID=701 WHERE nsID=7101')
    ->execute([$scopeWas['nsNetwork'], $scopeWas['nsPrefix']]);
// A profile that does not manage its entry gets none.
$roundTrip('regprofile', 702, ['regProfiles' => 'rpID=702']);
$t->check('regprofile 702: no menu entry is made for it', 0 === $count("SELECT COUNT(*) FROM pxeMenu WHERE pxeName='fog.reg.u3plain'"));

// Fails closed: the menu entry cannot be made, so the restore writes
// nothing and the entry stays.
$status('regprofile 703: REST DELETE', 200, $api('regprofile', 703));
$pdo->exec('RENAME TABLE pxeMenu TO pxeMenuHidden');
$r = $page('restore', 'remitems[]=' . $entry('regprofile', 703));
$pdo->exec('RENAME TABLE pxeMenuHidden TO pxeMenu');
$t->check(
    'regprofile 703: a menu entry that cannot be made refuses the restore (' . $r['status'] . ')',
    200 !== $r['status'] && 0 === $count('SELECT COUNT(*) FROM regProfiles WHERE rpID=703') && $entry('regprofile', 703) > 0
);

// The storage group: its image and snapin links and its scope come back.
$r = $roundTrip('storagegroup', 801, [
    'nfsGroups' => 'ngID=801',
    'imageGroupAssoc' => 'igaStorageGroupID=801',
    'snapinGroupAssoc' => 'sgaStorageGroupID=801'
]);
$t->check(
    'storagegroup 801: the network scope that named it names it again',
    1 === $count('SELECT COUNT(*) FROM networkScopes WHERE nsID=7101 AND nsStorageGroupID=801')
);
// A storage group that still has a node is refused, as before: its node is
// its own object (unit 5b), and the key is RESTRICT.
$r = $api('storagegroup', 802);
$t->check(
    'storagegroup 802: a group with a node is refused, kept, and not put in the bin (' . $r['status'] . ' '
        . substr($r['body'], 0, 200) . ')',
    409 === $r['status'] && false !== strpos($r['body'], 'storage node')
    && 1 === $count('SELECT COUNT(*) FROM nfsGroups WHERE ngID=802')
    && 1 === $count('SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=8201 AND ngmGroupID=802')
    && !$entry('storagegroup', 802)
);

// --- Fails closed: a missing table on delete ------------------------------
$pdo->exec('RENAME TABLE groupModuleAssoc TO groupModuleAssocHidden');
$r = $api('group', 412);
$pdo->exec('RENAME TABLE groupModuleAssocHidden TO groupModuleAssoc');
$t->check(
    'group 412: a missing table refuses the delete, keeps the group and its links, stores nothing (' . $r['status'] . ')',
    200 !== $r['status'] && 1 === $count('SELECT COUNT(*) FROM `groups` WHERE groupID=412')
    && 1 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmID=4121') && !$entry('group', 412)
);

// --- Who asks -------------------------------------------------------------
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Caller site'),(20,'Other site')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (10,501),(10,502),(20,503)');
$pdo->exec('INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (10,406),(20,406),(20,407),(10,408)');
$bounded = ['SNAP_PERMS' => 'group.view,group.delete,group.create,host.view'];
$r = $api('group', 406, $bounded);
$status('group 406: a bounded caller cannot delete a group with a host outside their sites', 403, $r);
$denied = $auditFor('This group has hosts outside your sites');
$t->check(
    'group 406: the group stays, nothing is put in the bin, and the refusal is audited as denied ('
        . $denied['alOutcome'] . ')',
    1 === $count('SELECT COUNT(*) FROM `groups` WHERE groupID=406') && !$entry('group', 406)
    && 'denied' === $denied['alOutcome']
);
$status('group 406: an administrator deletes it', 200, $api('group', 406));
$status('group 407: an administrator deletes it', 200, $api('group', 407));
$status('group 408: an administrator deletes it', 200, $api('group', 408));
$binGrants = ['BIN_GRANTS' => 'group.view,group.create,group.delete'];
$r = $page('list', 'type=group', $binGrants);
$t->check(
    'bounded list: the group of the caller\'s site is listed, the other site\'s is not',
    200 === $r['status'] && false !== strpos($r['body'], 'u3-mixed') && false === strpos($r['body'], 'u3-other-site')
);
$status('group 407: a bounded caller cannot restore a group of another site', 403,
    $page('restore', 'remitems[]=' . $entry('group', 407), $binGrants));
$r = $page('restore', 'remitems[]=' . $entry('group', 406), $binGrants);
$status('group 406: a bounded caller restores the group of their site', 200, $r);
$t->check(
    'group 406: the member in the caller\'s site is back, the other is skipped and reported',
    1 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmID=4061')
    && 0 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmID=4062')
    && false !== strpos($r['body'], 'Host #503 was not restored: it is outside your sites.')
);
// The group was in two sites. Both come back as they were: a site is not a
// site-scoped object, and dropping the other site would take the group away
// from that site's users. The group gains no site it did not have.
$t->check(
    'group 406: both of its site memberships are back, and no other',
    [10, 20] === array_map('intval', $pdo->query(
        'SELECT sgmSiteID FROM siteGroupMembers WHERE sgmGroupID=406 ORDER BY sgmSiteID'
    )->fetchAll(\PDO::FETCH_COLUMN))
);
// The hook speaks to a caller without '*', as every scope check does.
$hook = ['BIN_DENY_GROUP' => '408'] + $binGrants;
$r = $page('list', 'type=group', $hook);
$t->check('group 408: a plugin scope hook hides the entry', 200 === $r['status'] && false === strpos($r['body'], 'u3-hooked'));
$status('group 408: the hook refuses a restore', 403, $page('restore', 'remitems[]=' . $entry('group', 408), $hook));
$status('group 408: the hook refuses a purge', 403, $page('purge', 'remitems[]=' . $entry('group', 408), $hook));
$t->check('group 408: the entry stays', $entry('group', 408) > 0 && 0 === $count('SELECT COUNT(*) FROM `groups` WHERE groupID=408'));
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM siteGroupMembers');
$pdo->exec('DELETE FROM sites');

// --- Two at once ----------------------------------------------------------
// #3279: the rows go to a concurrent delete after the request read that the
// group exists. The archive arm locks nothing, and must not answer success.
$held = wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', '', ['BIN_ACTION' => 'hold', 'BIN_ID' => '409']],
    ['DELETE', '/fog/group/409', '', []]
]);
$status('group 409: a delete whose rows a concurrent delete took is refused', 404, $held[1]);
$failed = $auditFor('Nothing you can delete matches the request.');
$t->check(
    'group 409: the refusal names the reason, nothing is put in the bin, and the audit row survives ('
        . $failed['alOutcome'] . ')',
    false !== strpos($held[1]['body'], 'Nothing you can delete matches the request.')
    && !$entry('group', 409) && 0 === $audits('group.deleted', 409) && 'failed' === $failed['alOutcome']
);
// The same race on a type unit 2 already archives: the fix is in the
// archive arm, not in the group activation.
$pdo->exec("INSERT INTO os (osID,osName) VALUES (1301,'u3-held-os')");
$held = wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', '', ['BIN_ACTION' => 'hold', 'BIN_TABLE' => 'os', 'BIN_ID' => '1301']],
    ['DELETE', '/fog/os/1301', '', []]
]);
$status('os 1301: a delete whose rows a concurrent delete took is refused', 404, $held[1]);
$t->check(
    'os 1301: the refusal is the archive arm\'s, and nothing is put in the bin',
    false !== strpos($held[1]['body'], 'Nothing you can delete matches the request.')
    && !$entry('os', 1301) && 0 === $audits('os.deleted', 1301)
);
$twice = wsafeConcurrent(__FILE__, $db, [
    ['DELETE', '/fog/group/410', '', []],
    ['DELETE', '/fog/group/410', '', []]
]);
$codes = array_column($twice, 'status');
sort($codes);
$t->check(
    'group 410: two deletes at once: one deletes, the other gets 404 (' . implode(',', $codes) . ')',
    [200, 404] === $codes && $entry('group', 410) > 0 && 1 === $audits('group.deleted', 410)
);
// A group restore beside a delete of its member: the membership is back
// after the host is restored, or the group restore named the host.
$status('group 411: REST DELETE', 200, $api('group', 411));
$race = wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', 'remitems[]=' . $entry('group', 411), $pageHeaders('restore')],
    ['DELETE', '/fog/host/506', '', []]
]);
$t->check(
    'group 411 and host 506 at once: both succeed (' . $race[0]['status'] . ',' . $race[1]['status'] . ')',
    200 === $race[0]['status'] && 200 === $race[1]['status']
);
$status('host 506: restore', 200, $page('restore', 'remitems[]=' . $entry('host', 506)));
$t->check(
    'group 411: the membership is back, or the group restore named host 506',
    1 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=506 AND gmGroupID=411')
    || false !== strpos($race[0]['body'], 'Host #506 was not restored')
);
$t->check('group 411: no membership names a gone host', 0 === $count(
    'SELECT COUNT(*) FROM groupMembers gm LEFT JOIN hosts h ON h.hostID=gm.gmHostID WHERE h.hostID IS NULL'
));

$t->finish();
