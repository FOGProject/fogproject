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
 *  - A table of identity links (oidcIdentity) becomes a type, and a restore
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
 * FOG_TEST_SERIAL: a rival database connection takes a key between the
 * restore's locked preflight and its insert.
 *
 * Usage: FOG_TEST_DSN=... php tests/recycle-bin-plugin-types-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Base\FOGController;
use FOG\Base\FOGCore;
use FOG\Items\APIToken;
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
            'subnetgroup',
            'location',
            'signinserver'
        );
    });
    $hooks->register('PERMISSION_REGISTRY_DATA', static function ($arguments) {
        $arguments['registry']['ldap'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['ldapgroup'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['oidcidentity'] = ['view', 'delete'];
        $arguments['registry']['subnetgroup'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['signinserver'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['location'] = ['view', 'create', 'edit', 'delete'];
    });
    $hooks->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
        if (('ldapgroup' === $arguments['node'] && (int)$arguments['id'] === (int)getenv('BIN_DENY_GROUP'))
            || ('location' === $arguments['node'] && (int)$arguments['id'] === (int)getenv('BIN_DENY_LOCATION'))
        ) {
            $arguments['allowed'] = false;
        }
        // A plain read on the restore's own connection, as a site check
        // or a plugin listener does, opens the transaction's read view.
        if ('1' === getenv('BIN_SCOPE_READ') && 'ldap' === $arguments['node']) {
            FogTestHarness::getStatic('PDODB', '_link')->query('SELECT COUNT(*) FROM LDAPGroups')->fetchAll();
        }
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
    if ('1' === getenv('BIN_SCOPED_TOKEN')) {
        // The Recently Deleted page is a management endpoint. Bind a real
        // token's scope as the router would, then call that endpoint.
        $token = APIToken::lookup(WSAFE_BEARER);
        if (null === $token) {
            throw new \RuntimeException('Fixture API token was rejected');
        }
        TokenScope::bind(1, $token->scopes());
        if (Authorization::can('ldapgroup.view') || !Authorization::can('ldapgroup.create')) {
            throw new \RuntimeException('Fixture API token does not have exactly the required access');
        }
    }
    if ('1' === getenv('BIN_READ_COMMITTED')) {
        FogTestHarness::getStatic('PDODB', '_link')->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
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
    'SubnetGroup' => ['subnetgroup', ['id' => 'sgID', 'name' => 'sgName', 'groupID' => 'sgGroupID']],
    'Location' => ['location', ['id' => 'lID', 'name' => 'lName', 'storageNodeID' => 'lStorageNodeID']],
    // Only full access may add one, and its model says so.
    'SigninServer' => ['signinServer', ['id' => 'ssID', 'name' => 'ssName'], "    protected \$restoreNeedsAll = true;\n"]
];
foreach ($classes as $name => $class) {
    list($table, $fields) = $class;
    file_put_contents(
        $items . '/' . $name . '.php',
        "<?php\nnamespace FOG\\Plugins\\LDAP\\Items;\n"
        . 'class ' . $name . " extends \\FOG\\Base\\FOGController\n{\n"
        . "    protected \$databaseTable = '" . $table . "';\n"
        . '    protected $databaseFields = ' . var_export($fields, true) . ";\n" . ($class[2] ?? '') . "}\n"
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
    . ' lsBindPwd TEXT NULL, PRIMARY KEY (lsID), UNIQUE KEY name (lsName)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE LDAPGroups (lgID INT NOT NULL AUTO_INCREMENT, lgServerID INT NOT NULL,'
    . ' lgName VARCHAR(250) NOT NULL, lgAlias VARCHAR(250) NULL, lgGlobal VARCHAR(250) NULL,'
    . ' PRIMARY KEY (lgID), UNIQUE KEY server_name (lgServerID, lgName),'
    . ' UNIQUE KEY server_alias (lgServerID, lgAlias(6)), UNIQUE KEY global_name (lgGlobal)) ENGINE=InnoDB'
);
$pdo->exec(
    "CREATE TABLE location (lID INT NOT NULL, lName VARCHAR(100) NOT NULL DEFAULT '',"
    . ' lStorageNodeID INT NULL, PRIMARY KEY (lID),'
    . ' CONSTRAINT fk_location_lStorageNodeID FOREIGN KEY (lStorageNodeID)'
    . ' REFERENCES nfsGroupMembers (ngmID) ON DELETE SET NULL) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE signinServer (ssID INT NOT NULL AUTO_INCREMENT, ssName VARCHAR(100) NOT NULL,'
    . ' PRIMARY KEY (ssID)) ENGINE=InnoDB'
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
$pdo->exec("UPDATE LDAPGroups SET lgGlobal='same-across-servers' WHERE lgID=831");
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

$pdo->exec("INSERT INTO LDAPGroups (lgID,lgServerID,lgName,lgGlobal) VALUES (830,822,'dependent-holder','same-across-servers')");
$r = $call('restore', [], 'remitems[]=' . $entry('ldap', 821));
$status('#3310: a dependent plugin conflict refuses the restore after inserting the root', 409, $r);
$t->check('#3310: the dependent holder is named and rollback keeps the exact archive',
    false !== strpos($r['body'], 'dependent-holder') && $saved === $snapshot('ldap', 821)
    && 0 === $count('SELECT COUNT(*) FROM LDAPServers WHERE lsID=821')
    && 0 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgID IN (831,832)'));
$pdo->exec('DELETE FROM LDAPGroups WHERE lgID=830');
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
    '#3310: the composite plugin key conflict names its live holder and columns',
    false !== strpos($r['body'], '#835') && false !== strpos($r['body'], 'u6-renamed')
    && false !== strpos($r['body'], 'lgServerID, lgName')
);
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
    'identity 861: deleted, with no entry: an identity link is only in the copy of its user',
    0 === $count('SELECT COUNT(*) FROM oidcIdentity WHERE oiID=861')
    && 0 === $count("SELECT COUNT(*) FROM deletedObjects WHERE BINARY doType='oidcidentity'")
);

$delete = static function ($class, $id) use ($call) {
    return $call('deletemass', ['BIN_CLASS' => $class, 'BIN_ID' => (string)$id]);
};
$restore = static function ($class, $id, array $env = []) use ($call, $entry) {
    return $call('restore', $env, 'remitems[]=' . $entry($class, $id));
};
$genericConflict = 'A live record conflicts with this snapshot.';
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Caller site'),(20,'Other site')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
$pdo->exec("INSERT INTO LDAPGroups (lgID,lgServerID,lgName,lgAlias) VALUES (836,821,'scope-name','prefix-first')");
$status('#3310: archive the LDAP group without a role mapping', 200, $delete('ldapgroup', 836));
$pdo->exec("INSERT INTO LDAPGroups (lgID,lgServerID,lgName) VALUES (837,821,'scope-name')");
$createOnly = ['BIN_GRANTS' => 'ldapgroup.create'];
$r = $restore('ldapgroup', 836, $createOnly);
$status('#3310: a site-scoped caller can reach a holder of an LDAP key', 409, $r);
$t->check('#3310: this plugin has no site rule for the holder, so its id and name are reported',
    false !== strpos($r['body'], '#837') && false !== strpos($r['body'], 'scope-name'));
$pdo->exec("UPDATE apiTokens SET atScopes='[\"ldapgroup.create\"]'");
$r = $restore('ldapgroup', 836, ['BIN_SCOPED_TOKEN' => '1']);
$status('#3310: a create-only API token reaches the LDAP conflict without a view grant', 409, $r);
$t->check('#3310: the create-only token can identify the in-scope holder',
    false !== strpos($r['body'], '#837') && false !== strpos($r['body'], 'scope-name'));
$r = $restore('ldapgroup', 836, $createOnly + ['BIN_DENY_GROUP' => '837']);
$status('#3310: a plugin object scope hook hides the LDAP holder', 409, $r);
$t->check('#3310: the hidden holder response has no live id, name, or key columns',
    ['error' => $genericConflict] === json_decode($r['body'], true));

// Inject a query failure only when production reads STATISTICS, inside the
// transaction. Uniqueness still holds at INSERT and the response stays generic.
$metadataFailure = [
    'SNAP_RACE_MATCH' => '/information_schema.*STATISTICS/',
    'SNAP_RACE_SQL' => 'SELECT * FROM fixture_missing_metadata_table'
];
$r = $restore('ldapgroup', 836, $metadataFailure);
$status('#3310: a metadata query failure leaves the conflict to the database', 409, $r);
$t->check('#3310: a metadata failure returns the generic conflict', ['error' => $genericConflict] === json_decode($r['body'], true));

$pdo->exec("UPDATE LDAPGroups SET lgName='other-name', lgAlias='prefix-second' WHERE lgID=837");
$r = $restore('ldapgroup', 836);
$status('#3310: distinct full values with the same prefix conflict', 409, $r);
$t->check('#3310: a prefix conflict omits the holder details', ['error' => $genericConflict] === json_decode($r['body'], true));
$pdo->exec('UPDATE LDAPGroups SET lgAlias=NULL WHERE lgID=837');
$pdo->exec("INSERT INTO LDAPGroups (lgID,lgServerID,lgName,lgAlias) VALUES (838,821,'nullable-name',NULL)");
$status('#3310: archive a row with a NULL unique index part', 200, $delete('ldapgroup', 838));
$status('#3310: a second NULL in the same composite key permits restore', 200, $restore('ldapgroup', 838));

// The built-in site boundary still masks the conflict of an out-of-site
// holder. The snapshot retains the archived group's own site assignments.
$pdo->exec("INSERT INTO `groups` (groupID,groupName) VALUES (880,'site-collision')");
$pdo->exec('INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (10,880)');
$pdo->exec('ALTER TABLE siteGroupMembers ADD CONSTRAINT fk_siteGroupMembers_sgmGroupID'
    . ' FOREIGN KEY (sgmGroupID) REFERENCES `groups` (groupID) ON DELETE CASCADE');
$status('#3310: archive a group at the caller site', 200, $delete('group', 880));
$pdo->exec("INSERT INTO `groups` (groupID,groupName) VALUES (881,'site-collision')");
$pdo->exec('INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (20,881)');
$r = $restore('group', 880, ['BIN_GRANTS' => 'group.create']);
$status('#3310: the out-of-site core holder still blocks the write', 409, $r);
$t->check('#3310: the core site boundary masks the holder',
    ['error' => 'Not restored: the saved id or a saved unique value is already in use.'] === json_decode($r['body'], true));

// READ COMMITTED permits the second connection to occupy a key that the
// preflight did not find. The fixture injects the competing write after
// preflight, immediately before preparing the restore's real INSERT.
$pdo->exec("INSERT INTO LDAPServers (lsID,lsName) VALUES (850,'race-holder')");
$status('#3310: archive the LDAP server before the competing insert', 200, $delete('ldap', 850));
$beforeRace = $snapshot('ldap', 850);
$r = $restore('ldap', 850, [
    'BIN_READ_COMMITTED' => '1',
    'SNAP_RACE_MATCH' => '/^INSERT INTO `LDAPServers` /',
    'SNAP_RACE_SQL' => "INSERT INTO LDAPServers (lsID,lsName) VALUES (852,'race-holder')",
    'SNAP_RACE_OWN_CONN' => '1'
]);
$status('#3310: a racing 1062 at the INSERT returns HTTP 409', 409, $r);
$t->check('#3310: the race preserves the competing row and the unchanged archive',
    ['error' => $genericConflict] === json_decode($r['body'], true) && $beforeRace === $snapshot('ldap', 850)
    && 0 === $count('SELECT COUNT(*) FROM LDAPServers WHERE lsID=850')
    && 1 === $count("SELECT COUNT(*) FROM LDAPServers WHERE lsID=852 AND lsName='race-holder'"));

// A storage node clears links to Location rows without deleting the rows.
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (870,'plugin-keys-storage')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmGroupID,ngmRootPath,ngmFTPPath,ngmHostname,ngmUser)"
    . " VALUES (871,'plugin-keys-node',870,'/images','/images','node-a.example.test','fixture'),"
    . " (872,'plugin-keys-other',870,'/images','/images','node-b.example.test','fixture')");
$pdo->exec('INSERT INTO location (lID,lStorageNodeID) VALUES (873,871),(874,871),(875,871),(876,871)');
$status('#3310: storage node delete', 200, $delete('storagenode', 871));
$t->check('#3310: the database clears all four links', 4 === $count('SELECT COUNT(*) FROM location WHERE lStorageNodeID IS NULL'));
$beforeDrift = $snapshot('storagenode', 871);
$t->check('#3310: D10 preserves the original key spelling in the archive',
    'lID' === (json_decode($beforeDrift, true)['affected'][0]['key']['column'] ?? null));
$pdo->exec('ALTER TABLE location MODIFY lID BIGINT NOT NULL');
$r = $restore('storagenode', 871);
$status('#3310: changed primary key type refuses the restore', 409, $r);
$t->check('#3310: changed key keeps the archive and all links clear',
    $beforeDrift === $snapshot('storagenode', 871)
    && 0 === $count('SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=871')
    && 4 === $count('SELECT COUNT(*) FROM location WHERE lStorageNodeID IS NULL'));
$pdo->exec('ALTER TABLE location MODIFY lID INT NOT NULL');
$pdo->exec('RENAME TABLE location TO missingLocation');
$status('#3310: missing plugin table gives a conflict', 409, $restore('storagenode', 871));
$pdo->exec('RENAME TABLE missingLocation TO location');
$pdo->exec('DELETE FROM location WHERE lID=874');
$pdo->exec('UPDATE location SET lStorageNodeID=872 WHERE lID=875');
$status('#3310: storagenode.create alone cannot restore the node', 403,
    $restore('storagenode', 871, ['BIN_GRANTS' => 'storagenode.create', 'BIN_DENY_LOCATION' => '876']));
$status('#3310: full access restores the node', 200,
    $restore('storagenode', 871, ['BIN_GRANTS' => '*', 'BIN_DENY_LOCATION' => '876']));
$t->check('#3310: restore points the in-scope Location row back',
    1 === $count('SELECT COUNT(*) FROM location WHERE lID=873 AND lStorageNodeID=871'));
// Only full access restores a node, and no scope hook limits full access.
$t->check('#3310: restore points back the Location row that its scope hook hides from others',
    1 === $count('SELECT COUNT(*) FROM location WHERE lID=876 AND lStorageNodeID=871'));
$t->check('#3310: restore leaves deleted and reassigned Location rows alone',
    0 === $count('SELECT COUNT(*) FROM location WHERE lID=874')
    && 1 === $count('SELECT COUNT(*) FROM location WHERE lID=875 AND lStorageNodeID=872'));

$status('#3310: archive the node again for the metadata fallback', 200, $delete('storagenode', 871));
$status('#3310: the metadata error skips point-back while the root restores', 200, $restore('storagenode', 871, $metadataFailure));
$t->check('#3310: a metadata error leaves the plugin link clear',
    1 === $count('SELECT COUNT(*) FROM location WHERE lID=873 AND lStorageNodeID IS NULL'));

$pdo->exec('UPDATE location SET lStorageNodeID=871 WHERE lID=873');
$status('#3310: archive the node again for the old-format copy', 200, $delete('storagenode', 871));
$legacy = json_decode($snapshot('storagenode', 871), true);
unset($legacy['affected']);
$pdo->prepare('UPDATE deletedObjects SET doSnapshot=? WHERE doID=?')->execute([json_encode($legacy), $entry('storagenode', 871)]);
$status('#3310: an old archive restores the node', 200, $restore('storagenode', 871));
$t->check('#3310: an old archive does not reconstruct the plugin link',
    1 === $count('SELECT COUNT(*) FROM location WHERE lID=873 AND lStorageNodeID IS NULL'));

$pdo->exec('ALTER TABLE location ADD COLUMN lPart INT NOT NULL DEFAULT 1, DROP PRIMARY KEY, ADD PRIMARY KEY (lID,lPart)');
$pdo->exec('UPDATE location SET lStorageNodeID=871 WHERE lID=873');
$status('#3310: archive a node linked by a plugin row with a composite primary key', 200, $delete('storagenode', 871));
$status('#3310: D10 does not extend to composite primary keys', 200, $restore('storagenode', 871));
$t->check('#3310: the unsupported row is not pointed back',
    1 === $count('SELECT COUNT(*) FROM location WHERE lID=873 AND lStorageNodeID IS NULL'));

// MariaDB 11.6+ refuses a locking read of a row that changed after a plain
// read in the same transaction (error 1020). The scope check of the live LDAP
// server reads first. A rival then takes the group's global key just before
// the plugin key lookups. The rival uses another server: the restore locks
// server 821, and a rival row there would wait on that lock. Every server
// must answer 409, not an internal error.
$pdo->exec("INSERT INTO LDAPServers (lsID,lsName) VALUES (895,'race-rival-server')");
$pdo->exec("INSERT INTO LDAPGroups (lgID,lgServerID,lgName,lgGlobal) VALUES (890,821,'race-after-read','race-global')");
$status('#3310: archive the LDAP group for the read-then-lock race', 200, $delete('ldapgroup', 890));
$r = $restore('ldapgroup', 890, $createOnly + [
    'BIN_SCOPE_READ' => '1',
    'SNAP_RACE_MATCH' => '/^SELECT \\* FROM `LDAPGroups` WHERE .* LIMIT 1 FOR UPDATE$/',
    'SNAP_RACE_SQL' => "INSERT INTO LDAPGroups (lgID,lgServerID,lgName,lgGlobal) VALUES (891,895,'race-rival','race-global')",
    'SNAP_RACE_OWN_CONN' => '1'
]);
$status('#3310: a key taken after a plain read in the restore answers 409', 409, $r);
$t->check('#3310: the read-then-lock race keeps the entry and the rival row',
    $entry('ldapgroup', 890) > 0 && 0 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgID=890')
    && 1 === $count('SELECT COUNT(*) FROM LDAPGroups WHERE lgID=891'));

// --- A type whose model says that only full access may add one ---------------
$pdo->exec("INSERT INTO signinServer (ssID, ssName) VALUES (901, 'u6-signin')");
$call('deletemass', ['BIN_CLASS' => 'signinserver', 'BIN_ID' => '901']);
$held = $entry('signinserver', 901);
$t->check('signin: the delete keeps a copy', $held > 0 && 0 === $count('SELECT COUNT(*) FROM signinServer'));
$body = 'remitems[]=' . $held;
$r = $call('restore', ['BIN_GRANTS' => 'signinserver.view,signinserver.create,signinserver.delete'], $body);
$status('signin: a restore without full access is refused', 403, $r);
$t->check('signin: and writes nothing', 0 === $count('SELECT COUNT(*) FROM signinServer'));
$r = $call('restore', ['BIN_GRANTS' => '*'], $body);
$t->check('signin: full access restores it, got ' . $r['status'], $r['status'] < 300 && 1 === $count('SELECT COUNT(*) FROM signinServer'));

$t->finish();
