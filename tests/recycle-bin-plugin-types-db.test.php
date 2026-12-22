<?php
/**
 * Recently Deleted for plugin types (#3158, Phase 3 unit 6), over the real
 * engine, the real page and a real scratch database, with a fixture plugin.
 *
 * Core holds no LDAP code. The fixture is a plugin named `ldap` laid out as
 * a real one: its classes under FOG_PLUGIN_DIR, its REST classes, its
 * permission nodes and its DELETEMASS_API listener registered on the hook
 * manager. Its tables are the ones the core declarations name (group
 * `ldap` in commons/schema-constraints.php), so the engine reads its keys as
 * it reads the real plugin's.
 *
 * THE RISK.
 *  - A plugin object is gone for good when it is deleted: the activation
 *    gate never turned plugin types on, and destroy() deleted a plugin row
 *    directly, so no copy was kept.
 *  - A plugin's link rows (a junction) become objects of their own, so a
 *    delete of one link fills Recently Deleted with links.
 *  - A plugin credential table (oidcIdentity) becomes a type, and a restore
 *    brings back a way in.
 *  - A restored LDAP server comes back with a changed bind password, or
 *    without its groups and their role and user group mappings (D4).
 *  - A restored LDAP group names a role that is gone, or comes back
 *    under a server that is gone.
 *
 * The guard inputs:
 *  - who asks: '*'; a caller with ldap.create and ldap.delete; a caller
 *    with ldap.view only;
 *  - edge input: a group whose role is gone, a group whose server is gone,
 *    a group whose name a live group took (a plugin unique key);
 *  - the delete paths: destroy() (the page's single delete) and
 *    Route::deletemass() (the page's mass delete and REST).
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/recycle-bin-plugin-types-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGController;
use FOG\Base\FOGCore;
use FOG\Items\RecycleBin;
use FOG\Items\RecyclePolicy;
use FOG\Items\User;
use FOG\Pages\RecycleBinManagement;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Registers the fixture plugin's REST classes, permission nodes and
 * DELETEMASS_API listener, as the real plugin's hooks do.
 *
 * @return void
 */
function pluginTypesFixtureHooks()
{
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    $hooks->register('API_VALID_CLASSES', static function ($arguments) {
        array_push(
            $arguments['validClasses'],
            'ldap',
            'ldapgroup',
            'ldapgrouproleassociation',
            'ldapgroupusergroupassociation',
            'oidcidentity',
            'subnetgroup'
        );
    });
    $hooks->register('PERMISSION_REGISTRY_DATA', static function ($arguments) {
        $arguments['registry']['ldap'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['ldapgroup'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['oidcidentity'] = ['view', 'delete'];
        $arguments['registry']['subnetgroup'] = ['view', 'create', 'edit', 'delete'];
    });
    // The real plugin's LDAPDeleteMassItems, for its own two classes.
    $hooks->register('DELETEMASS_API', static function ($arguments) {
        switch ($arguments['classname']) {
            case 'ldap':
                $arguments['removeItems']['ldapgroup'] = ['serverID' => $arguments['itemIDs']];
                break;
            case 'ldapgroup':
                $arguments['removeItems']['ldapgrouproleassociation'] = ['ldapgroupID' => $arguments['itemIDs']];
                $arguments['removeItems']['ldapgroupusergroupassociation'] = ['ldapgroupID' => $arguments['itemIDs']];
                break;
        }
    });
}

if ('1' === getenv('SNAP_CHILD')) {
    define('FOG_PLUGIN_DIR', (string)getenv('BIN_PLUGIN_DIR'));
    FogTestHarness::boot('recycle-bin-plugin-types');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    pluginTypesFixtureHooks();
    $_SESSION['_csrf_token'] = 'test-token';
    $action = (string)getenv('BIN_ACTION');
    if ('registry' === $action) {
        $types = RecycleBin::types();
        echo json_encode([
            'types' => array_keys($types),
            'labels' => array_column($types, 'label', 'class'),
            'funnel' => [
                'ldap' => FOGController::destroysThroughDeleteMass('ldap'),
                'ldapgroup' => FOGController::destroysThroughDeleteMass('ldapgroup'),
                'ldapgrouproleassociation' => FOGController::destroysThroughDeleteMass('ldapgrouproleassociation'),
                'oidcidentity' => FOGController::destroysThroughDeleteMass('oidcidentity'),
                'os' => FOGController::destroysThroughDeleteMass('os')
            ],
            'restore' => RecyclePolicy::restorePermission('ldap', $types['ldap']['node'] ?? '')
        ]);
        exit;
    }
    if ('destroy' === $action) {
        $class = '\\FOG\\Plugins\\LDAP\\Items\\' . getenv('BIN_CLASS');
        $result = (new $class((int)getenv('BIN_ID')))->destroy();
        echo json_encode(['destroyed' => false !== $result]);
        exit;
    }
    if ('deletemass' === $action) {
        Route::asValue(static function () {
            Route::deletemass((string)getenv('BIN_CLASS'), ['id' => [(int)getenv('BIN_ID')]]);
        });
        echo json_encode(['deleted' => true]);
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
    echo "SKIP recycle bin plugin types: FOG_TEST_DSN not set\n";
    exit(0);
}

// --- The fixture plugin -----------------------------------------------------
$plugRoot = (string)tempnam(sys_get_temp_dir(), 'fog-bin-plugin-');
unlink($plugRoot);
$items = $plugRoot . '/ldap/src/Items';
mkdir($items, 0755, true);
mkdir($plugRoot . '/ldap/config', 0755, true);
file_put_contents($plugRoot . '/ldap/config/plugin.config.php', "<?php\n\$fog_plugin['name'] = 'ldap';\n");
$classes = [
    'LDAP' => ['LDAPServers', ['id' => 'lsID', 'name' => 'lsName', 'bindPwd' => 'lsBindPwd']],
    'LDAPGroup' => ['LDAPGroups', ['id' => 'lgID', 'name' => 'lgName', 'serverID' => 'lgServerID']],
    'LDAPGroupRoleAssociation' => [
        'ldapGroupRoleAssoc', ['id' => 'lgraID', 'ldapgroupID' => 'lgraGroupID', 'roleID' => 'lgraRoleID']
    ],
    'LDAPGroupUserGroupAssociation' => [
        'ldapGroupUserGroupAssoc', ['id' => 'lgugID', 'ldapgroupID' => 'lgugGroupID', 'usergroupID' => 'lgugUserGroupID']
    ],
    // A credential table: a type of its own would bring back a way in.
    'OIDCIdentity' => ['oidcIdentity', ['id' => 'oiID', 'name' => 'oiSubject', 'userID' => 'oiUserID']],
    // A named object with one junction key (to groups): a type, not a link.
    'SubnetGroup' => ['subnetgroup', ['id' => 'sgID', 'name' => 'sgName', 'groupID' => 'sgGroupID']]
];
foreach ($classes as $name => list($table, $fields)) {
    file_put_contents(
        $items . '/' . $name . '.php',
        "<?php\nnamespace FOG\\Plugins\\LDAP\\Items;\n"
        . 'class ' . $name . " extends \\FOG\\Base\\FOGController\n{\n"
        . "    protected \$databaseTable = '" . $table . "';\n"
        . '    protected $databaseFields = ' . var_export($fields, true) . ";\n}\n"
    );
}
register_shutdown_function(static function () use ($plugRoot, $items, $classes) {
    foreach (array_keys($classes) as $name) {
        @unlink($items . '/' . $name . '.php');
    }
    @rmdir($items);
    @rmdir(dirname($items));
    @unlink($plugRoot . '/ldap/config/plugin.config.php');
    @rmdir($plugRoot . '/ldap/config');
    @rmdir($plugRoot . '/ldap');
    @rmdir($plugRoot);
});

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$pdo->exec(
    'CREATE TABLE LDAPServers (lsID INT NOT NULL AUTO_INCREMENT, lsName VARCHAR(250) NOT NULL,'
    . ' lsBindPwd TEXT NULL, PRIMARY KEY (lsID), UNIQUE KEY name (lsID, lsName)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE LDAPGroups (lgID INT NOT NULL AUTO_INCREMENT, lgServerID INT NOT NULL,'
    . ' lgName VARCHAR(250) NOT NULL, PRIMARY KEY (lgID), UNIQUE KEY server_name (lgServerID, lgName)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE ldapGroupRoleAssoc (lgraID INT NOT NULL AUTO_INCREMENT, lgraGroupID INT NOT NULL,'
    . ' lgraRoleID INT NOT NULL, PRIMARY KEY (lgraID)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE ldapGroupUserGroupAssoc (lgugID INT NOT NULL AUTO_INCREMENT, lgugGroupID INT NOT NULL,'
    . ' lgugUserGroupID INT NOT NULL, PRIMARY KEY (lgugID)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE oidcIdentity (oiID INT NOT NULL AUTO_INCREMENT, oiProviderID INT NULL,'
    . ' oiUserID INT NOT NULL, oiSubject VARCHAR(250) NOT NULL, PRIMARY KEY (oiID)) ENGINE=InnoDB'
);
$pdo->exec(
    "INSERT INTO plugins (pName, pDescription, pVersion, pInstalled, pLocation)"
    . " VALUES ('ldap', 'fixture', '1', '1', " . $pdo->quote($plugRoot . '/ldap') . ')'
);
// The keys the declarations name for the plugin, as a reconcile installs
// them. The oidc keys need OIDCProviders, which the fixture does not have.
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || 'ldap' !== ($rel['group'] ?? null)) {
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
        // The user grant table is not in the fixture.
    }
}
$installedKeys = $pdo->query(
    'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'setup: the plugin keys the checks need are installed',
    [] === array_diff([
        'fk_LDAPGroups_lgServerID', 'fk_ldapGroupRoleAssoc_lgraGroupID', 'fk_ldapGroupRoleAssoc_lgraRoleID',
        'fk_ldapGroupUserGroupAssoc_lgugGroupID', 'fk_ldapGroupUserGroupAssoc_lgugUserGroupID'
    ], $installedKeys)
);

$call = static function ($action, array $env = [], $body = '') use ($db, $plugRoot) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', $body, [
        'BIN_ACTION' => $action,
        'BIN_PLUGIN_DIR' => $plugRoot,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $env, false);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$entry = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT doID FROM deletedObjects WHERE BINARY doType = ? AND doObjectID = ?');
    $q->execute([$type, (int)$id]);
    return (int)$q->fetchColumn();
};
$snapshot = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT doSnapshot FROM deletedObjects WHERE BINARY doType = ? AND doObjectID = ?');
    $q->execute([$type, (int)$id]);
    return (string)$q->fetchColumn();
};
$digest = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT SHA2(lsBindPwd, 256) FROM LDAPServers WHERE lsID = ?');
    $q->execute([(int)$id]);
    return (string)$q->fetchColumn();
};
$status = static function ($label, $code, array $response) use ($t) {
    $t->check(
        $label . ' (' . $response['status'] . ' ' . substr($response['body'], 0, 300) . ')',
        $response['status'] === $code
    );
};

// --- The fixtures -----------------------------------------------------------
$pdo->exec("INSERT INTO roles (rID,rName) VALUES (1,'Administrator'),(801,'u6-role'),(802,'u6-gone-role')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaID,ruaRoleID,ruaUserID) VALUES (1,1,1)');
$pdo->exec("INSERT INTO userGroups (ugID,ugName) VALUES (811,'u6-group')");
// Server 821 has a sealed bind password and two groups, each mapped.
$sealed = 'fogsealed:v1:' . base64_encode(random_bytes(48));
$pdo->exec("INSERT INTO LDAPServers (lsID,lsName,lsBindPwd) VALUES (821,'u6-server'," . $pdo->quote($sealed) . "),"
    . "(822,'u6-server-two','fogsealed:v1:two'),(823,'u6-server-bare',NULL)");
$pdo->exec("INSERT INTO LDAPGroups (lgID,lgServerID,lgName) VALUES (831,821,'u6-admins'),(832,821,'u6-staff'),"
    . "(833,822,'u6-lone'),(834,822,'u6-renamed')");
$pdo->exec('INSERT INTO ldapGroupRoleAssoc (lgraID,lgraGroupID,lgraRoleID) VALUES (841,831,801),(842,833,802),(843,834,801)');
$pdo->exec('INSERT INTO ldapGroupUserGroupAssoc (lgugID,lgugGroupID,lgugUserGroupID) VALUES (851,832,811)');
$pdo->exec("INSERT INTO oidcIdentity (oiID,oiUserID,oiSubject) VALUES (861,1,'u6-subject')");
$bindBefore = $digest(821);

// --- The registry ------------------------------------------------------------
$r = $call('registry');
$reg = json_decode($r['body'], true) ?: [];
$t->check(
    'registry: the LDAP server and the LDAP group are types, labeled by their class ' . substr($r['body'], 0, 600),
    in_array('ldap', (array)($reg['types'] ?? []), true) && in_array('ldapgroup', (array)($reg['types'] ?? []), true)
    && 'LDAP' === ($reg['labels']['ldap'] ?? null) && 'LDAPGroup' === ($reg['labels']['ldapgroup'] ?? null)
);
$t->check(
    'registry: a junction link class and a credential class of a plugin are not types',
    !in_array('ldapgrouproleassociation', (array)($reg['types'] ?? []), true)
    && !in_array('ldapgroupusergroupassociation', (array)($reg['types'] ?? []), true)
    && !in_array('oidcidentity', (array)($reg['types'] ?? []), true)
);
$t->check(
    'registry: destroy() funnels the plugin types only; a link, a credential class and a core lookup keep their path',
    [
        'ldap' => true, 'ldapgroup' => true, 'ldapgrouproleassociation' => false,
        'oidcidentity' => false, 'os' => false
    ] === ($reg['funnel'] ?? null)
);
$t->check(
    'registry: a named plugin object with one junction key (subnetgroup) is a type',
    in_array('subnetgroup', (array)($reg['types'] ?? []), true)
);
$t->check('registry: a restore of the server needs ldap.create', 'ldap.create' === ($reg['restore'] ?? null));

// --- An LDAP server, deleted with destroy() (the page's single delete) -----
$r = $call('destroy', ['BIN_CLASS' => 'LDAP', 'BIN_ID' => '821']);
$status('server 821: destroy()', 200, $r);
$saved = $snapshot('ldap', 821);
$copy = json_decode($saved, true) ?: [];
$t->check(
    'server 821: one entry; the server, its groups and their mappings are gone',
    $entry('ldap', 821) > 0 && 0 === $count('SELECT COUNT(*) FROM LDAPServers WHERE lsID=821')
    && 0 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgServerID=821')
    && 0 === $count('SELECT COUNT(*) FROM ldapGroupRoleAssoc WHERE lgraID=841')
    && 0 === $count('SELECT COUNT(*) FROM ldapGroupUserGroupAssoc WHERE lgugID=851')
);
$t->check(
    'server 821: the copy names the plugin and holds the two groups and both mappings',
    'ldap' === ($copy['plugin'] ?? null)
    && 2 === count((array)($copy['tables']['LDAPGroups'] ?? []))
    && 1 === count((array)($copy['tables']['ldapGroupRoleAssoc'] ?? []))
    && 1 === count((array)($copy['tables']['ldapGroupUserGroupAssoc'] ?? []))
);
$t->check(
    'server 821: the groups are in the server\'s copy only, with no entry of their own',
    0 === $entry('ldapgroup', 831) && 0 === $entry('ldapgroup', 832)
);
$t->check(
    'server 821: D4: the copy holds the sealed bind password as it was',
    $sealed === ($copy['root']['row']['lsBindPwd'] ?? null)
);

// Who may restore it.
$status('server 821: ldap.view alone cannot restore it', 403,
    $call('restore', ['BIN_GRANTS' => 'ldap.view'], 'remitems[]=' . $entry('ldap', 821)));
$status('server 821: ldap.view alone cannot purge it', 403,
    $call('purge', ['BIN_GRANTS' => 'ldap.view'], 'remitems[]=' . $entry('ldap', 821)));
$list = json_decode($call('list', ['BIN_GRANTS' => 'ldap.view,ldap.create,ldap.delete'], 'type=ldap')['body'], true);
$listed = array_values(array_filter((array)($list['data'] ?? []), static function ($row) {
    return 'u6-server' === ($row['name'] ?? '');
}));
// The copy holds role and user group mappings, so its restore needs '*'
// (Tom 2026-12-22): ldap.create alone would hand out a role.
$t->check(
    'server 821: the list shows it to ldap.view, with Restore off for ldap.create and Delete on for ldap.delete '
        . substr(json_encode($list), 0, 400),
    1 === count($listed) && false === $listed[0]['restore'] && true === $listed[0]['purge']
);

$r = $call('restore', ['BIN_GRANTS' => 'ldap.view,ldap.create,ldap.delete,role.view,usergroup.view'],
    'remitems[]=' . $entry('ldap', 821));
$status('server 821: ldap.create cannot restore a copy that holds mappings', 403, $r);
$t->check(
    'server 821: the refused restore keeps the entry and writes nothing',
    $entry('ldap', 821) > 0 && 0 === $count('SELECT COUNT(*) FROM LDAPServers WHERE lsID=821')
    && 0 === $count('SELECT COUNT(*) FROM ldapGroupRoleAssoc WHERE lgraID=841')
);

$r = $call('restore', [], 'remitems[]=' . $entry('ldap', 821));
$status('server 821: * restores it', 200, $r);
$t->check(
    'server 821: back with its id and name, and the entry is gone',
    1 === $count("SELECT COUNT(*) FROM LDAPServers WHERE lsID=821 AND lsName='u6-server'") && 0 === $entry('ldap', 821)
);
$t->check(
    'server 821: D4: the sealed bind password is byte-identical (SHA-256)',
    '' !== $bindBefore && $bindBefore === $digest(821)
);
$t->check(
    'server 821: both groups and both mappings are back with their ids',
    2 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgServerID=821 AND lgID IN (831,832)')
    && 1 === $count('SELECT COUNT(*) FROM ldapGroupRoleAssoc WHERE lgraID=841 AND lgraGroupID=831 AND lgraRoleID=801')
    && 1 === $count('SELECT COUNT(*) FROM ldapGroupUserGroupAssoc WHERE lgugID=851 AND lgugGroupID=832 AND lgugUserGroupID=811')
);
$t->check(
    'server 821: the delete and the restore are audited once each, the restore under *',
    1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='ldap.deleted' AND alSubjectID=821")
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='ldap.restored' AND alSubjectID=821"
        . " AND alPermission='*'")
);

// --- A plugin copy with no mapping restores under <node>.create ------------
$r = $call('destroy', ['BIN_CLASS' => 'LDAP', 'BIN_ID' => '823']);
$status('server 823 (no groups): destroy()', 200, $r);
$list = json_decode($call('list', ['BIN_GRANTS' => 'ldap.view,ldap.create'], 'type=ldap')['body'], true);
$listed = array_values(array_filter((array)($list['data'] ?? []), static function ($row) {
    return 'u6-server-bare' === ($row['name'] ?? '');
}));
$t->check(
    'server 823: the list shows Restore on for ldap.create',
    1 === count($listed) && true === $listed[0]['restore']
);
$r = $call('restore', ['BIN_GRANTS' => 'ldap.view,ldap.create'], 'remitems[]=' . $entry('ldap', 823));
$status('server 823: ldap.create restores a copy with no mapping', 200, $r);
$t->check(
    'server 823: back, and audited under ldap.create',
    1 === $count('SELECT COUNT(*) FROM LDAPServers WHERE lsID=823') && 0 === $entry('ldap', 823)
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='ldap.restored' AND alSubjectID=823"
        . " AND alPermission='ldap.create'")
);

// --- An LDAP group, deleted with Route::deletemass() (mass delete, REST) ---
$r = $call('deletemass', ['BIN_CLASS' => 'ldapgroup', 'BIN_ID' => '833']);
$status('group 833: deletemass', 200, $r);
$t->check(
    'group 833: one entry of its own; the group and its mapping are gone, and the copy holds the mapping',
    $entry('ldapgroup', 833) > 0 && 0 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgID=833')
    && 0 === $count('SELECT COUNT(*) FROM ldapGroupRoleAssoc WHERE lgraGroupID=833')
    && 1 === count((array)(json_decode($snapshot('ldapgroup', 833), true)['tables']['ldapGroupRoleAssoc'] ?? []))
);
// The role the mapping names goes while the group is in the bin.
$pdo->exec('DELETE FROM roles WHERE rID=802');
$r = $call('restore', ['BIN_GRANTS' => 'ldapgroup.view,ldapgroup.create,role.view'],
    'remitems[]=' . $entry('ldapgroup', 833));
$status('group 833: ldapgroup.create cannot restore a copy that holds a role mapping', 403, $r);
$t->check(
    'group 833: the refused restore keeps the entry and writes nothing',
    $entry('ldapgroup', 833) > 0 && 0 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgID=833')
);
$r = $call('restore', [], 'remitems[]=' . $entry('ldapgroup', 833));
$status('group 833: * restores it', 200, $r);
$t->check(
    'group 833: back under its server, with no mapping to the role that is gone, and the notes name it '
        . substr($r['body'], 0, 500),
    1 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgID=833 AND lgServerID=822')
    && 0 === $count('SELECT COUNT(*) FROM ldapGroupRoleAssoc WHERE lgraGroupID=833')
    && false !== strpos($r['body'], '802')
);

// A group whose server is gone is refused: the key to the server cascades.
$r = $call('destroy', ['BIN_CLASS' => 'LDAPGroup', 'BIN_ID' => '834']);
$status('group 834: destroy()', 200, $r);
$t->check('group 834: one entry of its own', $entry('ldapgroup', 834) > 0);
// IGNORE: on a build that did not delete group 834, the checks report it.
$pdo->exec("INSERT IGNORE INTO LDAPGroups (lgID,lgServerID,lgName) VALUES (835,822,'u6-renamed')");
$r = $call('restore', [], 'remitems[]=' . $entry('ldapgroup', 834));
$status('group 834: a live group that took its name refuses the restore', 409, $r);
$t->check(
    'group 834: the refused restore keeps the entry and writes nothing',
    $entry('ldapgroup', 834) > 0 && 0 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgID=834')
    && 0 === $count('SELECT COUNT(*) FROM ldapGroupRoleAssoc WHERE lgraID=843')
);
$pdo->exec('DELETE FROM LDAPGroups WHERE lgID=835');
$r = $call('destroy', ['BIN_CLASS' => 'LDAP', 'BIN_ID' => '822']);
$status('server 822: destroy()', 200, $r);
$r = $call('restore', [], 'remitems[]=' . $entry('ldapgroup', 834));
$status('group 834: its server is in Recently Deleted, so the restore is refused', 409, $r);
$t->check(
    'group 834: the refusal names the server it needs ' . substr($r['body'], 0, 300),
    false !== strpos($r['body'], 'ldap #822') && $entry('ldapgroup', 834) > 0
);

// Purge needs ldap.delete, and removes the entry for good.
$status('server 822: ldap.delete purges it', 200,
    $call('purge', ['BIN_GRANTS' => 'ldap.view,ldap.delete'], 'remitems[]=' . $entry('ldap', 822)));
$t->check(
    'server 822: gone for good, audited as purged',
    0 === $entry('ldap', 822) && 0 === $count('SELECT COUNT(*) FROM LDAPServers WHERE lsID=822')
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='ldap.purged' AND alSubjectID=822")
);

// --- A credential class keeps its direct delete -----------------------------
$r = $call('destroy', ['BIN_CLASS' => 'OIDCIdentity', 'BIN_ID' => '861']);
$status('identity 861: destroy()', 200, $r);
$t->check(
    'identity 861: deleted, with no entry: an identity link is never kept',
    0 === $count('SELECT COUNT(*) FROM oidcIdentity WHERE oiID=861')
    && 0 === $count("SELECT COUNT(*) FROM deletedObjects WHERE BINARY doType='oidcidentity'")
);

$t->finish();
