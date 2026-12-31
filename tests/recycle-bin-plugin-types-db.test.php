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
 *  - A restored user comes back with a role that a directory gave, but
 *    without the record of it, so the plugin never takes the role away. Or
 *    a restored role or user group brings its users back without the record,
 *    or takes the record of a user group for that of a role with the same id.
 *  - A plugin is removed, and the record it kept of a deleted user, role or
 *    user group refuses the restore for good. Or an error on that table is
 *    read as a removed plugin, and the record is lost.
 *  - The plugin is installed again, and a new record has the saved id, or
 *    records the same. The restore is refused for good.
 *  - A restored provider or LDAP server comes back without the identity
 *    links of its accounts, so nobody can sign in with it; or a link comes
 *    back to a new account that has the old user ID, or a second time.
 *  - A provider has so many accounts that its copy does not fit, or needs
 *    more memory than a request has, and its delete is refused.
 *  - The keys of a plugin table cannot be read during a delete. The copy then
 *    lacks the links, and nobody is told (#4516).
 *  - The foreign keys cannot be read during a restore. The answer then says
 *    that the relationship changed, or nothing at all (#4520).
 *  - A user and their provider are restored at the same time. InnoDB ends
 *    one of the two, and it answers 500, or its audit row, history row or
 *    webhook event is written twice.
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
 * It also declares a plugin link that the database clears (SET NULL). No
 * shipped plugin has one since the location plugin was retired (#3688).
 *
 * @return void
 */
function pluginTypesFixtureHooks()
{
    $relations = \FOG\Db\SchemaReconciler::constraints();
    $relations[] = [
        'child' => 'location', 'column' => 'lStorageNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID',
        'class' => 'config', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 'location'
    ];
    $memo = FogTestHarness::getStatic('FOG\Db\SchemaReconciler', '_constraintsMemo');
    FogTestHarness::setStatic('FOG\Db\SchemaReconciler', '_constraintsMemo', array_fill_keys(array_keys($memo), $relations));
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    $hooks->register('API_VALID_CLASSES', static function ($arguments) {
        array_push(
            $arguments['validClasses'],
            'ldap',
            'ldapgroup',
            'ldapgrouproleassociation',
            'ldapgroupusergroupassociation',
            'oidcidentity',
            'oidc',
            'ldapidentity',
            'ldapusergrant',
            'oidcusergrant',
            'subnetgroup',
            'location',
            'signinserver'
        );
    });
    $hooks->register('PERMISSION_REGISTRY_DATA', static function ($arguments) {
        $arguments['registry']['ldap'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['ldapgroup'] = ['view', 'create', 'edit', 'delete'];
        $arguments['registry']['oidcidentity'] = ['view', 'delete'];
        $arguments['registry']['ldapidentity'] = ['view', 'delete'];
        $arguments['registry']['oidc'] = ['view', 'create', 'edit', 'delete'];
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
    // The real plugins' LDAPDeleteMassItems and OIDCDeleteMassItems.
    $hooks->register('DELETEMASS_API', static function ($arguments) {
        switch ($arguments['classname']) {
            case 'ldap':
                $arguments['removeItems']['ldapgroup'] = ['serverID' => $arguments['itemIDs']];
                $arguments['removeItems']['ldapidentity'] = ['serverID' => $arguments['itemIDs']];
                break;
            case 'oidc':
                $arguments['removeItems']['oidcidentity'] = ['providerId' => $arguments['itemIDs']];
                break;
            case 'user':
                $arguments['removeItems']['oidcidentity'] = ['userID' => $arguments['itemIDs']];
                $arguments['removeItems']['ldapidentity'] = ['userID' => $arguments['itemIDs']];
                $arguments['removeItems']['ldapusergrant'] = ['userID' => $arguments['itemIDs']];
                $arguments['removeItems']['oidcusergrant'] = ['userID' => $arguments['itemIDs']];
                break;
            case 'role':
            case 'usergroup':
                // BIN_NO_TYPE: a listener that forgets the type of the target.
                $given = ['targetType' => $arguments['classname'], 'targetID' => $arguments['itemIDs']];
                if ('1' === getenv('BIN_NO_TYPE')) {
                    unset($given['targetType']);
                }
                $arguments['removeItems']['ldapusergrant'] = $given;
                $arguments['removeItems']['oidcusergrant'] = $given;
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
    if ('api' === getenv('BIN_ACTION')) {
        // The real router, with the fixture plugin (#4516).
        function apiRouteRigHook()
        {
            pluginTypesFixtureHooks();
        }
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('recycle-bin-plugin-types');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    pluginTypesFixtureHooks();
    if (getenv('SNAP_BARRIER')) {
        $barrier = (string)getenv('SNAP_BARRIER');
        touch($barrier . '.ready.' . getmypid());
        $until = microtime(true) + 20;
        while (!is_file($barrier . '.go') && microtime(true) < $until) {
            usleep(1000);
        }
    }
    if ('1' === getenv('BIN_NESTED')) {
        // A caller that has its own transaction open.
        FogTestHarness::getStatic('PDODB', '_link')->beginTransaction();
    }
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
    if (getenv('BIN_QUESTIONS')) {
        // How many statements the request sent on its connection.
        $sent = static function () {
            return (int)FogTestHarness::getStatic('PDODB', '_link')
                ->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
        };
        $before = $sent();
        register_shutdown_function(static function () use ($sent, $before) {
            file_put_contents((string)getenv('BIN_QUESTIONS'), ($sent() - $before) . ' ' . memory_get_peak_usage(true));
        });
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
    if (in_array($action, ['pagedelete', 'pagedeletemulti'], true)) {
        // The page's own handler; the sign-in and CSRF gate is not under test.
        $page = new class extends \FOG\Pages\StorageNodeManagement {
            public function __construct()
            {
                $this->node = 'storagenode';
                $this->childClass = 'StorageNode';
                $this->obj = new \FOG\Items\StorageNode((int)getenv('BIN_ID'));
            }
            public static function checkAuthAndCSRF()
            {
            }
        };
        $GLOBALS['node'] = 'storagenode';
        'pagedelete' === $action ? $page->delete() : $page->deletemulti();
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
    'LDAP' => ['LDAPServers', ['id' => 'lsID', 'name' => 'lsName', 'address' => 'lsAddress', 'bindPwd' => 'lsBindPwd']],
    'LDAPGroup' => ['LDAPGroups', ['id' => 'lgID', 'name' => 'lgName', 'serverID' => 'lgServerID']],
    'LDAPGroupRoleAssociation' => [
        'ldapGroupRoleAssoc', ['id' => 'lgraID', 'ldapgroupID' => 'lgraGroupID', 'roleID' => 'lgraRoleID']
    ],
    'LDAPGroupUserGroupAssociation' => [
        'ldapGroupUserGroupAssoc', ['id' => 'lgugID', 'ldapgroupID' => 'lgugGroupID', 'usergroupID' => 'lgugUserGroupID']
    ],
    // A credential table: a type of its own would bring back a way in.
    'OIDCIdentity' => [
        'oidcIdentity',
        ['id' => 'oiID', 'name' => 'oiSubject', 'userID' => 'oiUserID', 'providerId' => 'oiProviderID']
    ],
    'LDAPIdentity' => [
        'ldapIdentity',
        ['id' => 'liID', 'name' => 'liExternalID', 'serverID' => 'liServerID', 'userID' => 'liUserID']
    ],
    // What a directory gave a user: the target table is named by a column.
    'LDAPUserGrant' => [
        'ldapUserGrant',
        ['id' => 'lugID', 'name' => 'lugName', 'userID' => 'lugUserID', 'targetType' => 'lugTargetType', 'targetID' => 'lugTargetID']
    ],
    'OIDCUserGrant' => [
        'oidcUserGrant',
        ['id' => 'ougID', 'name' => 'ougName', 'userID' => 'ougUserID', 'targetType' => 'ougTargetType', 'targetID' => 'ougTargetID']
    ],
    'OIDC' => ['OIDCProviders', ['id' => 'opID', 'name' => 'opName'], "    protected \$restoreNeedsAll = true;\n"],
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
    . " lsAddress VARCHAR(250) NOT NULL DEFAULT '192.0.2.1',"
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
    'CREATE TABLE OIDCProviders (opID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, opName VARCHAR(250) NOT NULL,'
    . ' opIssuer VARCHAR(250) NOT NULL, opClientID VARCHAR(250) NOT NULL) ENGINE=InnoDB'
);
// The names are long text here, so that a few rows make a copy too large.
$pdo->exec(
    'CREATE TABLE oidcIdentity (oiID INT NOT NULL AUTO_INCREMENT, oiProviderID INT NULL,'
    . ' oiUserID INT NOT NULL, oiSubject VARCHAR(250) NOT NULL, oiName LONGTEXT NULL,'
    . ' PRIMARY KEY (oiID)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE ldapIdentity (liID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, liServerID INT NOT NULL,'
    . ' liUserID INT NOT NULL, liExternalID VARCHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL, liName LONGTEXT NULL,'
    . ' UNIQUE KEY liIdentity (liServerID, liExternalID), UNIQUE KEY liUser (liServerID, liUserID)) ENGINE=InnoDB'
);
foreach (['ldapUserGrant' => 'lug', 'oidcUserGrant' => 'oug'] as $grantTable => $p) {
    $pdo->exec(
        "CREATE TABLE `$grantTable` ({$p}ID INT NOT NULL AUTO_INCREMENT, {$p}Name VARCHAR(60) NOT NULL DEFAULT '',"
        . " {$p}UserID INT NOT NULL, {$p}TargetType ENUM('role','usergroup') NOT NULL DEFAULT 'role',"
        . " {$p}TargetID INT NOT NULL, PRIMARY KEY ({$p}ID),"
        . " UNIQUE KEY {$p}Grant ({$p}UserID, {$p}TargetType, {$p}TargetID)) ENGINE=InnoDB"
    );
}
$pdo->exec(
    "INSERT INTO plugins (pName, pDescription, pVersion, pInstalled, pLocation)"
    . " VALUES ('ldap', 'fixture', '1', '1', " . $pdo->quote($plugRoot . '/ldap') . ')'
);
// The keys the declarations name for the plugin, as a reconcile installs
// them.
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || !in_array($rel['group'] ?? null, ['ldap', 'oidc'], true)) {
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
        // The other plugin tables are not in the fixture.
    }
}
$installedKeys = $pdo->query(
    'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'setup: the plugin keys the checks need are installed',
    [] === array_diff([
        'fk_LDAPGroups_lgServerID', 'fk_ldapGroupRoleAssoc_lgraGroupID', 'fk_ldapGroupRoleAssoc_lgraRoleID',
        'fk_ldapGroupUserGroupAssoc_lgugGroupID', 'fk_ldapGroupUserGroupAssoc_lgugUserGroupID',
        'fk_ldapIdentity_liServerID', 'fk_ldapIdentity_liUserID',
        'fk_ldapUserGrant_lugUserID', 'fk_oidcUserGrant_ougUserID',
        'fk_oidcIdentity_oiProviderID', 'fk_oidcIdentity_oiUserID'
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
    '#3310, #4384: the composite plugin key conflict names its live holder and the fields, not the columns '
        . substr($r['body'], 0, 300),
    false !== strpos($r['body'], '#835') && false !== strpos($r['body'], 'u6-renamed')
    && 1 === preg_match('/already uses the saved \w+, name\./', $r['body'])
    && false === strpos($r['body'], 'lgServerID') && false === strpos($r['body'], 'lgName')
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
// A restore that meets a rival write in $table. InnoDB keeps the key of a
// deleted row until its purge, which is late on a busy server. The restore
// locks that old key, and the rival waits for the lock until it gives up. The
// copy of the table takes only live rows, so the rival has nothing to wait for
// (#4598). When the rival still wrote nothing, the answer says nothing about
// FOG: delete the restored object and race again, and never return that answer.
$raceRestore = static function ($class, $id, array $env, $table) use ($restore, $delete, $pdo) {
    for ($try = 1; $try <= 5; $try++) {
        $pdo->exec("ALTER TABLE `$table` FORCE, ALGORITHM=COPY");
        $r = $restore($class, $id, $env);
        if (isset($r['headers']['x-snap-raced']) && !isset($r['headers']['x-snap-rival-lost'])) {
            return $r;
        }
        echo "the rival of $class $id wrote nothing, try $try\n";
        $delete($class, $id);
    }
    throw new \RuntimeException("The race of $class $id did not happen, so it was not tested. Last answer: "
        . $r['status'] . ' ' . $r['body']);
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
$r = $raceRestore('ldap', 850, [
    'BIN_READ_COMMITTED' => '1',
    'SNAP_RACE_MATCH' => '/^INSERT INTO `LDAPServers` /',
    'SNAP_RACE_SQL' => "INSERT INTO LDAPServers (lsID,lsName) VALUES (852,'race-holder')",
    'SNAP_RACE_OWN_CONN' => '1'
], 'LDAPServers');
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
// The key itself changed: that is a conflict, with its own text.
$pdo->exec('ALTER TABLE location DROP FOREIGN KEY fk_location_lStorageNodeID');
$r = $restore('storagenode', 871);
$status('#4520: a plugin relationship that really changed refuses the restore', 409, $r);
$t->check('#4520: and says so',
    ['error' => 'The plugin relationship in the saved copy has changed.'] === json_decode($r['body'], true));
$pdo->exec('ALTER TABLE location ADD CONSTRAINT fk_location_lStorageNodeID FOREIGN KEY (lStorageNodeID)'
    . ' REFERENCES nfsGroupMembers (ngmID) ON DELETE SET NULL');
// A failed read of the foreign keys is no change of them (#4520).
$keysMatch = ['SNAP_RACE_MATCH' => '/REFERENTIAL_CONSTRAINTS/'];
$r = $restore('storagenode', 871, $keysMatch + ['SNAP_RACE_SQL' => 'SELECT * FROM fixture_missing_metadata_table']);
$status('#4520: a failed read of the foreign keys refuses the restore', 409, $r);
$t->check('#4520: the answer says that the database could not be read',
    ['error' => 'The database could not be read. Nothing was restored.'] === json_decode($r['body'], true));
$t->check('#4520: nothing is restored, and the entry stays',
    $beforeDrift === $snapshot('storagenode', 871)
    && 0 === $count('SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=871')
    && 4 === $count('SELECT COUNT(*) FROM location WHERE lStorageNodeID IS NULL'));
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

// InnoDB ends the restore at that read. It runs again, and works.
$status('#4520: archive the node again for the deadlock', 200, $delete('storagenode', 871));
$status('#4520: a deadlock at the read of the foreign keys is tried again', 200, $restore('storagenode', 871, $keysMatch + [
    'SNAP_RACE_SQL' => "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'try restarting transaction'"
]));
$t->check('#4520: the second run restores the node and its link',
    1 === $count('SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=871')
    && 1 === $count('SELECT COUNT(*) FROM location WHERE lID=873 AND lStorageNodeID=871'));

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

// A delete that cannot read the keys of the plugin table would keep a copy
// without its links. It must stop, and nothing may change (#4516).
$pdo->exec('ALTER TABLE location DROP PRIMARY KEY, DROP COLUMN lPart, ADD PRIMARY KEY (lID)');
$rowsNow = static function () use ($pdo) {
    $rows = [];
    foreach (['nfsGroupMembers', 'location', 'deletedObjects'] as $table) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $rows;
};
$pdo->exec('UPDATE apiTokens SET atScopes=NULL');
$api = static function ($uri) use ($db, $plugRoot, $metadataFailure) {
    return wsafeRequest(__FILE__, $db, 'DELETE', $uri, '', [
        'BIN_ACTION' => 'api',
        'BIN_PLUGIN_DIR' => $plugRoot,
        'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER
    ] + $metadataFailure, false);
};
// Each path has a node and a link of its own: a delete that goes on fails there
// only, and does not make the next path answer 404.
$nodeID = 880;
foreach ([
    'the page, one node' => [500, 'Failed to remove: plugin-keys-own', static function ($id) use ($call, $metadataFailure) {
        return $call('pagedelete', ['BIN_ID' => (string)$id] + $metadataFailure);
    }],
    'the page, selected nodes' => [406, 'server.database', static function ($id) use ($call, $metadataFailure) {
        return $call('pagedeletemulti', ['BIN_ID' => (string)$id] + $metadataFailure, "remitems[]=$id&remitems[]=872");
    }],
    'the unversioned API' => [406, 'server.database', static function ($id) use ($api) {
        return $api('/fog/storagenode/' . $id);
    }],
    'the v1 API' => [500, 'server.database', static function ($id) use ($api) {
        return $api('/fog/api/v1/storagenode/' . $id);
    }],
    'the v2 API' => [500, 'server.database', static function ($id) use ($api) {
        return $api('/fog/api/v2/storage-nodes/' . $id);
    }]
] as $path => list($code, $text, $run)) {
    $pdo->exec('INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmGroupID,ngmRootPath,ngmFTPPath,ngmHostname,ngmUser) VALUES'
        . " (" . ++$nodeID . ",'plugin-keys-own$nodeID',870,'/images','/images','node-$nodeID.example.test','fixture')");
    $pdo->exec("INSERT INTO location (lID,lStorageNodeID) VALUES ($nodeID,$nodeID)");
    $before = $rowsNow();
    $r = $run($nodeID);
    $status("#4516: $path: a failed read of the plugin keys stops the delete", $code, $r);
    $t->check("#4516: $path: the answer is an error of the server", false !== strpos($r['body'], $text));
    $t->check("#4516: $path: the node, its links and Recently Deleted are unchanged", $before === $rowsNow());
}

// MariaDB 11.6+ refuses a locking read of a row that changed after a plain
// read in the same transaction (error 1020). The scope check of the live LDAP
// server reads first. A rival then takes the group's global key just before
// the plugin key lookups. The rival uses another server: the restore locks
// server 821, and a rival row there would wait on that lock. Every server
// must answer 409, not an internal error.
$pdo->exec("INSERT INTO LDAPServers (lsID,lsName) VALUES (895,'race-rival-server')");
$pdo->exec("INSERT INTO LDAPGroups (lgID,lgServerID,lgName,lgGlobal) VALUES (890,821,'race-after-read','race-global')");
$status('#3310: archive the LDAP group for the read-then-lock race', 200, $delete('ldapgroup', 890));
$r = $raceRestore('ldapgroup', 890, $createOnly + [
    'BIN_SCOPE_READ' => '1',
    'SNAP_RACE_MATCH' => '/^SELECT \\* FROM `LDAPGroups` WHERE .* LIMIT 1 FOR UPDATE$/',
    'SNAP_RACE_SQL' => "INSERT INTO LDAPGroups (lgID,lgServerID,lgName,lgGlobal) VALUES (891,895,'race-rival','race-global')",
    'SNAP_RACE_OWN_CONN' => '1'
], 'LDAPGroups');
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

// --- The roles and user groups that a directory gave a user ------------------
foreach (['ldapUserGrant' => ['lug', 906], 'oidcUserGrant' => ['oug', 907]] as $grantTable => list($p, $userID)) {
    $pdo->exec("INSERT INTO roles (rID,rName) VALUES (803,'u6-given'),(804,'u6-given-gone')");
    $pdo->exec("INSERT INTO userGroups (ugID,ugName) VALUES (803,'u6-given')");
    $pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken) VALUES ($userID,'u6-given-$userID','','')");
    // The role and the user group have the same id: the type tells them apart.
    $pdo->exec("INSERT INTO `$grantTable` ({$p}ID,{$p}Name,{$p}UserID,{$p}TargetType,{$p}TargetID) VALUES"
        . " (951,'live role',$userID,'role',803),(952,'live group',$userID,'usergroup',803),"
        . "(953,'gone role',$userID,'role',804)");
    $grantRows = static function () use ($pdo, $grantTable, $p) {
        return implode(', ', $pdo->query(
            "SELECT CONCAT_WS(' ',{$p}Name,{$p}UserID,{$p}TargetType,{$p}TargetID) FROM `$grantTable` ORDER BY {$p}ID"
        )->fetchAll(\PDO::FETCH_COLUMN));
    };
    $status("$grantTable: delete user $userID", 200, $call('deletemass', ['BIN_CLASS' => 'user', 'BIN_ID' => (string)$userID]));
    $copy = json_decode($snapshot('user', $userID), true) ?: [];
    $t->check(
        "$grantTable: the rows are gone, and the copy holds the three and counts none as not kept",
        '' === $grantRows() && 3 === count((array)($copy['tables'][$grantTable] ?? []))
        && !isset($copy['omitted'][$grantTable]) && !isset($copy['unrestorable'][$grantTable])
    );
    // One role goes while the user is in Recently Deleted.
    $pdo->exec('DELETE FROM roles WHERE rID=804');
    $r = $call('restore', [], 'remitems[]=' . $entry('user', $userID));
    $status("$grantTable: the restore works with one role gone", 200, $r);
    $t->check(
        "$grantTable: the user is back, with the live role and the live user group as they were, and not the role that is gone: "
            . $grantRows(),
        1 === $count("SELECT COUNT(*) FROM users WHERE uId=$userID") && 0 === $entry('user', $userID)
        && "live role $userID role 803, live group $userID usergroup 803" === $grantRows()
    );
    $t->check(
        "$grantTable: the notes name the role that is gone, and count no row as not kept: " . substr($r['body'], 0, 500),
        false !== strpos($r['body'], 'The role dependency #804 was unavailable.')
        && false === strpos($r['body'], 'dependency #803') && false === strpos($r['body'], 'no declared key')
    );
    $pdo->exec("DELETE FROM users WHERE uId=$userID");
    $pdo->exec('DELETE FROM roles WHERE rID=803');
    $pdo->exec('DELETE FROM userGroups WHERE ugID=803');
}

// --- A role or a user group that a directory gave, deleted and restored ------
$linkTables = [
    'role' => ['roleUserAssoc', 'ruaRoleID', 'ruaUserID'],
    'usergroup' => ['userGroupMembers', 'ugmGroupID', 'ugmUserID']
];
foreach (['ldapUserGrant' => 'lug', 'oidcUserGrant' => 'oug'] as $grantTable => $p) {
    foreach (['role' => 'usergroup', 'usergroup' => 'role'] as $given => $other) {
        list($linkTable, $linkTarget, $linkUser) = $linkTables[$given];
        // The role and the user group have the same id, and user 908 has both.
        $giveBoth = static function () use ($pdo, $grantTable, $p, $given, $other, $linkTable, $linkTarget, $linkUser) {
            $pdo->exec('DELETE FROM deletedObjects');
            // The core link tables have no key in this database.
            $pdo->exec("DELETE FROM `$linkTable` WHERE `$linkTarget`=805");
            $pdo->exec('DELETE FROM users WHERE uId IN (908,909)');
            $pdo->exec('DELETE FROM roles WHERE rID=805');
            $pdo->exec('DELETE FROM userGroups WHERE ugID=805');
            $pdo->exec("INSERT INTO roles (rID,rName) VALUES (805,'u6-both')");
            $pdo->exec("INSERT INTO userGroups (ugID,ugName) VALUES (805,'u6-both')");
            $pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken) VALUES (908,'u6-both-908','',''),(909,'u6-both-909','','')");
            $pdo->exec("INSERT INTO `$linkTable` (`$linkTarget`,`$linkUser`) VALUES (805,908)");
            $pdo->exec("INSERT INTO `$grantTable` ({$p}ID,{$p}UserID,{$p}TargetType,{$p}TargetID) VALUES"
                . " (961,908,'$given',805),(962,909,'$given',805),(963,908,'$other',805)");
            if ('role' === $given) {
                $pdo->exec('INSERT INTO ldapGroupRoleAssoc (lgraID,lgraGroupID,lgraRoleID) VALUES (965,831,805)');
            }
        };
        // Who has what, without the ids: a restore gives new ones.
        $grants = static function () use ($pdo, $grantTable, $p) {
            return implode(', ', $pdo->query(
                "SELECT CONCAT_WS(' ',{$p}UserID,{$p}TargetType) FROM `$grantTable` ORDER BY {$p}UserID,{$p}TargetType"
            )->fetchAll(\PDO::FETCH_COLUMN));
        };
        $linked = static function () use ($count, $linkTable, $linkTarget, $linkUser) {
            return $count("SELECT COUNT(*) FROM `$linkTable` WHERE `$linkTarget`=805 AND `$linkUser`=908");
        };
        // Delete one object, change the database, restore it, change it back.
        $ids = ['user' => 908, $given => 805];
        $trip = static function ($label, $one, array $between, array $after = [], $code = 200, array $env = []) use ($pdo, $call, $status, $entry, $giveBoth, $ids) {
            $giveBoth();
            $status("$label: delete", 200, $call('deletemass', ['BIN_CLASS' => $one, 'BIN_ID' => (string)$ids[$one]]));
            array_map([$pdo, 'exec'], $between);
            $r = $call('restore', $env, 'remitems[]=' . $entry($one, $ids[$one]));
            array_map([$pdo, 'exec'], $after);
            $status("$label: restore", $code, $r);
            return (string)$r['body'];
        };
        foreach (['' => "908 $other", '1' => ''] as $noType => $live) {
            $noType = (string)$noType;
            $label = "$grantTable, $given" . ('1' === $noType ? ' (the listener names no type)' : '');
            $giveBoth();
            $status("$label: delete", 200, $call('deletemass', ['BIN_CLASS' => $given, 'BIN_ID' => '805', 'BIN_NO_TYPE' => $noType]));
            $copy = json_decode($snapshot($given, 805), true) ?: [];
            $t->check(
                "$label: the copy holds the two rows of the $given, and not the row of the $other with the same id: "
                    . json_encode($copy['tables'][$grantTable] ?? null),
                ['961', '962'] === array_map('strval', array_column((array)($copy['tables'][$grantTable] ?? []), $p . 'ID'))
                && $live === $grants()
                && ('1' === $noType ? 1 : null) === ($copy['unrestorable'][$grantTable] ?? null)
            );
            // One user goes while the role or the group is in Recently Deleted.
            $pdo->exec('DELETE FROM users WHERE uId=909');
            $r = $call('restore', [], 'remitems[]=' . $entry($given, 805));
            $status("$label: the restore works with one user gone", 200, $r);
            $t->check(
                "$label: the user has the $given and the record of it, and the row of the user who is gone stays out: "
                    . $grants() . ' ' . substr($r['body'], 0, 300),
                ('1' === $noType ? "908 $given" : '908 role, 908 usergroup') === $grants() && 1 === $linked()
                && 1 === $count("SELECT COUNT(*) FROM `$grantTable` WHERE {$p}UserID=908 AND {$p}TargetType='$given' AND {$p}TargetID=805")
                && false !== strpos($r['body'], 'The user dependency #909 was unavailable.')
            );
        }
        // Both deleted. The copy of the one deleted first holds the link and
        // the record, so both come back when that one is restored last, and
        // neither when it is restored first.
        foreach ([['user', $given], [$given, 'user']] as $deleted) {
            foreach ([['user', $given], [$given, 'user']] as $restored) {
                $label = "$grantTable, deleted " . implode(' then ', $deleted) . ', restored ' . implode(' then ', $restored);
                $giveBoth();
                foreach ($deleted as $one) {
                    $status("$label: delete $one", 200, $call('deletemass', ['BIN_CLASS' => $one, 'BIN_ID' => (string)$ids[$one]]));
                }
                foreach ($restored as $one) {
                    $status("$label: restore $one", 200, $call('restore', [], 'remitems[]=' . $entry($one, $ids[$one])));
                }
                $want = $deleted[0] === $restored[1] ? 1 : 0;
                $got = [
                    $linked(),
                    $count("SELECT COUNT(*) FROM `$grantTable` WHERE {$p}UserID=908 AND {$p}TargetType='$given'")
                ];
                $t->check("$label: the link and the record are both " . ($want ? 'back' : 'left out') . ': ' . json_encode($got), [$want, $want] === $got);
            }
        }
        // The plugin is removed while the object is in Recently Deleted.
        foreach ($ids as $one => $oneID) {
            $label = "$grantTable of a $given, table gone, $one";
            $body = $trip($label, $one, ["RENAME TABLE `$grantTable` TO parked"], ["RENAME TABLE parked TO `$grantTable`"]);
            $t->check(
                "$label: it is back with its link, and the notes count the two rows left out: " . substr($body, 0, 300),
                0 === $entry($one, $oneID) && 1 === $linked()
                && ('user' === $one ? "909 $given" : "908 $other") === $grants()
                && false !== strpos($body, '2 related rows were not restored, because their plugin is not installed now.')
            );
            // The plugin is installed again: another live user's row has the
            // saved id.
            $label = "$grantTable of a $given, saved id in use, $one";
            $body = $trip($label, $one, [
                "DELETE FROM `$grantTable`",
                "INSERT INTO `$grantTable` ({$p}ID,{$p}UserID,{$p}TargetType,{$p}TargetID) VALUES (961,909,'$other',805)"
            ]);
            $t->check(
                "$label: the saved rows are back with new ids, and the live row keeps its own: " . $grants(),
                ('user' === $one ? "908 role, 908 usergroup, 909 $other" : "908 $given, 909 role, 909 usergroup") === $grants()
                && 1 === $count("SELECT COUNT(*) FROM `$grantTable` WHERE {$p}ID=961 AND {$p}UserID=909 AND {$p}TargetType='$other'")
                && 1 === $linked() && false === strpos($body, 'related row')
            );
        }
        // A live row records the same by now. A deleted user cannot have one.
        $label = "$grantTable, $given, the same row is live";
        $body = $trip($label, $given, [
            "INSERT INTO `$grantTable` ({$p}ID,{$p}UserID,{$p}TargetType,{$p}TargetID) VALUES (970,908,'$given',805)"
        ]);
        $t->check(
            "$label: it stays, with no second row, and the other rows are back: " . $grants(),
            "908 role, 908 usergroup, 909 $given" === $grants() && 1 === $linked() && false === strpos($body, 'related row')
            && 1 === $count("SELECT COUNT(*) FROM `$grantTable` WHERE {$p}ID=970 AND {$p}UserID=908 AND {$p}TargetType='$given'")
        );
        // What is not a removed plugin still refuses the restore: an error
        // when the table is checked, a column that is gone, and any other
        // plugin table that is gone.
        $refused = [
            'a database error on the check' => [[], [], 500, [
                'SNAP_RACE_MATCH' => "/^SELECT 1 FROM `$grantTable` /",
                'SNAP_RACE_SQL' => "SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1205, MESSAGE_TEXT='fixture'"
            ]],
            'a column is gone' => [
                ["ALTER TABLE `$grantTable` RENAME COLUMN {$p}Name TO parked"],
                ["ALTER TABLE `$grantTable` RENAME COLUMN parked TO {$p}Name"], 500, []
            ]
        ];
        if ('role' === $given) {
            $refused['another plugin table is gone'] = [
                ['RENAME TABLE ldapGroupRoleAssoc TO parked'], ['RENAME TABLE parked TO ldapGroupRoleAssoc'], 409, []
            ];
        }
        foreach ($refused as $why => list($break, $mend, $code, $env)) {
            $label = "$grantTable, $given, $why";
            $trip($label, $given, $break, $mend, $code, $env);
            $t->check(
                "$label: nothing is written, and the entry stays",
                $entry($given, 805) > 0 && "908 $other" === $grants()
                && 0 === $count('role' === $given ? 'SELECT COUNT(*) FROM roles WHERE rID=805' : 'SELECT COUNT(*) FROM userGroups WHERE ugID=805')
            );
        }
    }
}
$pdo->exec('DELETE FROM deletedObjects');
$pdo->exec('DELETE FROM roleUserAssoc WHERE ruaRoleID=805');
$pdo->exec('DELETE FROM userGroupMembers WHERE ugmGroupID=805');
$pdo->exec('DELETE FROM users WHERE uId IN (908,909)');
$pdo->exec('DELETE FROM roles WHERE rID=805');
$pdo->exec('DELETE FROM userGroups WHERE ugID=805');

// --- The identity links of a provider or an LDAP server ----------------------
// Each kind: the type, the provider table, its id column, the link table, its
// owner, external, user and name columns, and the provider's row.
$kinds = [
    'oidc' => ['OIDCProviders', 'opID', 'oidcIdentity', 'oiProviderID', 'oiSubject', 'oiUserID', 'oiName',
        "INSERT INTO OIDCProviders VALUES (911,'u6-idp','https://idp.example.test/','fog')"],
    'ldap' => ['LDAPServers', 'lsID', 'ldapIdentity', 'liServerID', 'liExternalID', 'liUserID', 'liName',
        "INSERT INTO LDAPServers (lsID,lsName,lsAddress) VALUES (911,'u6-dir','192.0.2.91')"]
];
$gone = 'its account is gone, or is not the same one now.';
$again = 'its account already has one for that OIDC provider or LDAP server.';
$taken = 'it belongs to another account now.';
$later = '1 sign-in ID is not back yet: its account, or its OIDC provider or LDAP server, is still in Recently Deleted.';
$counted = (string)tempnam(sys_get_temp_dir(), 'fog-bin-count-');
register_shutdown_function(static function () use ($counted) {
    @unlink($counted);
});
$copyOf = static function ($type, $id) use ($snapshot) {
    return json_decode($snapshot($type, $id), true) ?: [];
};
$rewrite = static function ($type, $id, array $copy) use ($pdo, $entry) {
    $pdo->prepare('UPDATE deletedObjects SET doSnapshot=? WHERE doID=?')
        ->execute([json_encode($copy), $entry($type, $id)]);
};
foreach ($kinds as $type => list($ptable, $pkey, $table, $owner, $external, $user, $name, $make)) {
    // A clean start: provider 911 and accounts 921 to 923, each linked.
    $fresh = static function () use ($pdo, $ptable, $pkey, $table, $owner, $external, $user, $name, $make) {
        $pdo->exec("DELETE FROM deletedObjects");
        $pdo->exec("DELETE FROM `$table`");
        $pdo->exec("DELETE FROM `$ptable` WHERE `$pkey`=911");
        $pdo->exec('DELETE FROM users WHERE uId BETWEEN 921 AND 9999');
        $pdo->exec($make);
        foreach ([921, 922, 923] as $id) {
            $pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken,uAuthSource,uCreateDate)"
                . " VALUES ($id,'link-$id','','','ldap','2026-01-02 03:04:05')");
            $pdo->exec("INSERT INTO `$table` (`$owner`,`$external`,`$user`,`$name`) VALUES (911,'Subject-$id',$id,'n$id')");
        }
    };
    $links = static function () use ($pdo, $table, $owner, $external, $user, $name) {
        return implode(', ', $pdo->query(
            "SELECT CONCAT_WS(' ',`$owner`,`$external`,`$user`,LEFT(`$name`,8)) FROM `$table` ORDER BY `$user`,`$external`"
        )->fetchAll(\PDO::FETCH_COLUMN));
    };
    $drop = static function ($label, $dropType, $id, array $env = []) use ($call, $status) {
        $status("$label: delete $dropType $id", 200, $call('deletemass', $env + ['BIN_CLASS' => $dropType, 'BIN_ID' => (string)$id]));
    };
    $back = static function ($label, $backType, $id, array $env = []) use ($call, $status, $entry) {
        $r = $call('restore', $env, 'remitems[]=' . $entry($backType, $id));
        $status("$label: restore $backType $id", 200, $r);
        return (string)$r['body'];
    };
    $all = '911 Subject-921 921 n921, 911 Subject-922 922 n922, 911 Subject-923 923 n923';

    $fresh();
    $drop("$type links", $type, 911);
    $copy = $copyOf($type, 911);
    $t->check("$type links: the copy holds the three links and what proves their accounts, and counts none",
        '' === $links() && 3 === count((array)($copy['tables'][$table] ?? []))
        && '{"uAuthSource":"ldap","uCreateDate":"2026-01-02 03:04:05","uName":"link-921"}' === ($copy['accounts'][921] ?? null)
        && !isset($copy['omitted'][$table]) && !isset($copy['unrestorable'][$table]));
    $r = $call('restore', ['BIN_GRANTS' => "$type.view,$type.create,$type.delete,user.view,user.create"],
        'remitems[]=' . $entry($type, 911));
    $status("$type links: a restore without full access is refused", 403, $r);
    $t->check("$type links: and writes nothing", '' === $links()
        && 0 === $count("SELECT COUNT(*) FROM `$ptable` WHERE `$pkey`=911"));
    $pdo->exec(str_replace(['u6-idp', 'u6-dir'], 'holder', $make));
    $r = $call('restore', [], 'remitems[]=' . $entry($type, 911));
    $status("$type links: a live provider that has the ID refuses the restore", 409, $r);
    $t->check("$type links: and the entry keeps the links",
        '' === $links() && 3 === count((array)($copyOf($type, 911)['tables'][$table] ?? [])));
    $pdo->exec("DELETE FROM `$ptable` WHERE `$pkey`=911");
    $body = $back("$type links", $type, 911);
    $t->check("$type links: full access brings all three back as they were, with no note: " . $links(),
        $all === $links() && false === strpos($body, 'sign-in ID'));

    // The links that must stay out. Each case leaves the other two alone.
    $two = '911 Subject-922 922 n922, 911 Subject-923 923 n923';
    $stale = "INSERT INTO `$table` (`$owner`,`$external`,`$user`,`$name`) VALUES ";
    $cases = [
        ['the account is gone', ['DELETE FROM users WHERE uId=921'], $two, $gone],
        ['a new account has the user ID', ["UPDATE users SET uName='other' WHERE uId=921"], $two, $gone],
        ['a new account of another source has the ID and the name', ["UPDATE users SET uAuthSource='' WHERE uId=921"], $two, $gone],
        ['a new account has the ID, the name and the source', ["UPDATE users SET uCreateDate='2026-01-02 03:04:06' WHERE uId=921"], $two, $gone],
        ['the account has a link by now', [$stale . "(911,'Other',921,'new')"], "911 Other 921 new, $two", $again],
        ['the same link is there by now', [$stale . "(911,'Subject-921',921,'new')"], "911 Subject-921 921 new, $two", $again],
        ['another account has the identity', [$stale . "(911,'Subject-921',924,'new')"], "$two, 911 Subject-921 924 new", $taken]
    ];
    if ('ldap' === $type) {
        // The key compares bytes, but a space at the end does not count: the
        // batch insert fails.
        $cases[] = ['a unique key refuses one link of the batch', [$stale . "(911,'Subject-921 ',924,'new')"],
            "$two, 911 Subject-921  924 new", $taken];
    }
    $cases[] = ['another account has the identity in another case', [$stale . "(911,'subject-921',924,'new')"],
        "$all, 911 subject-921 924 new", ''];
    foreach ($cases as list($label, $between, $want, $note)) {
        $fresh();
        $drop("$type, $label", $type, 911);
        $pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken) VALUES (924,'link-924','','')");
        // A link to a provider that is not there: a table without its key.
        $pdo->exec("ALTER TABLE `$table` DROP FOREIGN KEY `fk_{$table}_{$owner}`");
        array_map([$pdo, 'exec'], $between);
        $body = $back("$type, $label", $type, 911);
        $t->check("$type, $label: the notes say so, and the other links are back: " . $links(),
            $want === $links() && ('' === $note
                ? false === strpos($body, 'sign-in ID')
                : false !== strpos($body, "1 sign-in ID was left out: $note")));
        $pdo->exec("ALTER TABLE `$table` ADD CONSTRAINT `fk_{$table}_{$owner}` FOREIGN KEY (`$owner`)"
            . " REFERENCES `$ptable` (`$pkey`) ON DELETE CASCADE");
    }

    // Both deleted, in each order, and restored in each order.
    foreach ([['user', $type], [$type, 'user']] as $deleted) {
        foreach ([['user', $type], [$type, 'user']] as $restored) {
            $label = "$type, deleted " . implode(' then ', $deleted) . ', restored ' . implode(' then ', $restored);
            $ids = ['user' => 921, $type => 911];
            $fresh();
            foreach ($deleted as $one) {
                $drop($label, $one, $ids[$one]);
            }
            $first = $back($label, $restored[0], $ids[$restored[0]]);
            // The link is in the entry of the object deleted first. When
            // that one is restored first, the link waits in the other.
            $waits = $deleted[0] === $restored[0];
            $t->check("$label: the first restore " . ($waits ? 'says that the link waits' : 'has nothing to say'),
                $waits === (false !== strpos($first, $later)) && $waits === (false !== strpos($first, 'sign-in ID')));
            $second = $back($label, $restored[1], $ids[$restored[1]]);
            $t->check("$label: after both, each link is there once: " . $links(),
                $all === $links() && false === strpos($second, 'sign-in ID')
                && 0 === $count('SELECT COUNT(*) FROM deletedObjects'));
        }
    }

    // The waiting entry must be of the same object.
    $fresh();
    $drop("$type, renamed", $type, 911);
    $pdo->exec("UPDATE users SET uName='other' WHERE uId=921");
    $drop("$type, renamed", 'user', 921);
    $body = $back("$type, renamed", $type, 911);
    $t->check("$type: a link does not move to the entry of another account with that ID",
        $two === $links() && false !== strpos($body, "1 sign-in ID was left out: $gone")
        && !isset($copyOf('user', 921)['tables'][$table]));
    $fresh();
    $drop("$type, changed", 'user', 921);
    $pdo->exec('oidc' === $type ? "UPDATE OIDCProviders SET opIssuer='https://other.example.test/' WHERE opID=911"
        : "UPDATE LDAPServers SET lsAddress='192.0.2.92' WHERE lsID=911");
    $drop("$type, changed", $type, 911);
    $body = $back("$type, changed", 'user', 921);
    $t->check("$type: a link does not move to the entry of another provider with that ID",
        false !== strpos($body, '1 sign-in ID was left out: its OIDC provider or LDAP server is gone')
        && 2 === count((array)($copyOf($type, 911)['tables'][$table] ?? [])));

    // A copy from before FOG kept the links, and a link table that is gone.
    $fresh();
    $drop("$type, old copy", $type, 911);
    $copy = $copyOf($type, 911);
    unset($copy['accounts'], $copy['tables'][$table], $copy['edges'][$table]);
    $copy['omitted'][$table] = 3;
    $rewrite($type, 911, $copy);
    $body = $back("$type, old copy", $type, 911);
    $t->check("$type, old copy: the provider is back with no link, and the notes count them",
        '' === $links() && false !== strpos($body, '3 sign-in IDs were not in the saved copy, so their accounts'));
    $fresh();
    $drop("$type, no table", $type, 911);
    $pdo->exec("RENAME TABLE `$table` TO `parked`");
    $body = $back("$type, no table", $type, 911);
    $pdo->exec("RENAME TABLE `parked` TO `$table`");
    $t->check("$type, no table: the provider is back, and the notes count the links",
        false !== strpos($body, '3 sign-in IDs were not in the saved copy, so their accounts'));
    $fresh();
    $drop("$type, forged", $type, 911);
    $copy = $copyOf($type, 911);
    $copy['tables'][$table][0][$owner] = 912;
    $rewrite($type, 911, $copy);
    $r = $call('restore', [], 'remitems[]=' . $entry($type, 911));
    $status("$type: a saved link of another provider refuses the restore", 409, $r);
    $r = $call('purge', [], 'remitems[]=' . $entry($type, 911));
    $status("$type: the entry can be purged", 200, $r);
    $t->check("$type: a purge brings no link back", '' === $links() && 0 === $entry($type, 911));

    // Bytes that are not text must not block the delete.
    $fresh();
    $pdo->exec("ALTER TABLE `$table` MODIFY `$name` LONGBLOB NULL");
    $pdo->exec("UPDATE `$table` SET `$name`=0xFF WHERE `$user`=921");
    $drop("$type, not text", $type, 911);
    $pdo->exec("ALTER TABLE `$table` MODIFY `$name` LONGTEXT NULL");
    $body = $back("$type, not text", $type, 911);
    $t->check("$type, not text: only that link is left out, and the note says so: " . $links(),
        $two === $links() && false !== strpos($body, '1 sign-in ID was not in the saved copy, so its account'));

    // More accounts than a copy keeps: the delete does not read the links.
    $fresh();
    $digits = '(SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5'
        . ' UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    $pdo->exec('INSERT INTO users (uId,uName,uPass,uAPIToken,uAuthSource)'
        . " SELECT n,CONCAT('link-',n),'','','ldap' FROM (SELECT 1000+a.d+10*b.d+100*c.d+1000*e.d+10000*f.d n"
        . " FROM $digits a, $digits b, $digits c, $digits e, $digits f) x WHERE n < 1000+" . RecyclePolicy::MAX_KEPT_LINKS);
    $pdo->exec("INSERT INTO `$table` (`$owner`,`$external`,`$user`,`$name`) SELECT 911,uName,uId,'n' FROM users WHERE uId>=1000");
    $drop("$type, too many", $type, 911);
    $many = RecyclePolicy::MAX_KEPT_LINKS + 3;
    $copy = $copyOf($type, 911);
    $body = $back("$type, too many", $type, 911);
    $t->check("$type, too many: the delete works, the copy counts the links once, and the notes say so",
        $many === ($copy['omitted'][$table] ?? 0) && !isset($copy['tables'][$table]) && '' === $links()
        && false !== strpos($body, "$many sign-in IDs were not in the saved copy"));
    $pdo->exec('DELETE FROM users WHERE uId>=1000');

    // The most links a copy keeps, near the size limit and far over it. The
    // memory limit of a request is 128 MB: each request stays below 100 MB.
    // A database that takes only small statements (max_allowed_packet) cannot
    // store that copy. Then the links are left out, and the notes say so.
    $small = (int)$pdo->query('SELECT @@max_allowed_packet')->fetchColumn() < RecyclePolicy::MAX_LINK_COPY_BYTES;
    foreach ('oidc' === $type ? [['x', 140, true], ['é', 1000, false]] : [] as list($char, $length, $keeps)) {
        $fresh();
        $pdo->exec('INSERT INTO users (uId,uName,uPass,uAPIToken,uAuthSource)'
            . " SELECT n,CONCAT('link-',n),'','','ldap' FROM (SELECT 1000+a.d+10*b.d+100*c.d+1000*e.d+10000*f.d n"
            . " FROM $digits a, $digits b, $digits c, $digits e, $digits f) x WHERE n < 997+" . RecyclePolicy::MAX_KEPT_LINKS);
        $pdo->exec("INSERT INTO `$table` (`$owner`,`$external`,`$user`,`$name`) SELECT 911,uName,uId,'n' FROM users WHERE uId>=1000");
        $pdo->exec("UPDATE `$table` SET `$name`=REPEAT('$char',$length)");
        $label = "$type, " . RecyclePolicy::MAX_KEPT_LINKS . " links with names of $length characters";
        $drop($label, $type, 911, ['BIN_QUESTIONS' => $counted]);
        $peak = [(int)explode(' ', file_get_contents($counted))[1]];
        $body = $back($label, $type, 911, ['BIN_QUESTIONS' => $counted]);
        $peak[] = (int)explode(' ', file_get_contents($counted))[1];
        $t->check("$label: the memory of the delete and the restore: " . json_encode($peak), max($peak) < 100 * 1048576);
        $keeps = $keeps && !$small;
        $kept = $count("SELECT COUNT(*) FROM `$table`");
        $t->check("$label: $kept links are back, and the notes name the others",
            ($keeps ? RecyclePolicy::MAX_KEPT_LINKS : 0) === $kept
            && $keeps === (false === strpos($body, RecyclePolicy::MAX_KEPT_LINKS . ' sign-in IDs were not in the saved copy')));
        $pdo->exec('DELETE FROM users WHERE uId>=1000');
    }

    // Many accounts: the same number of statements, but for a few batches.
    $sent = [];
    foreach ([3, 1503] as $n) {
        $fresh();
        $people = [];
        $rows = [];
        for ($id = 924; $id < 921 + $n; $id++) {
            $people[] = "($id,'link-$id','','','ldap')";
            $rows[] = "(911,'Subject-$id',$id,'n$id')";
        }
        if ($rows) {
            $pdo->exec('INSERT INTO users (uId,uName,uPass,uAPIToken,uAuthSource) VALUES ' . implode(',', $people));
            $pdo->exec($stale . implode(',', $rows));
        }
        $drop("$type, $n accounts", $type, 911, ['BIN_QUESTIONS' => $counted]);
        $deletes = (int)file_get_contents($counted);
        $back("$type, $n accounts", $type, 911, ['BIN_QUESTIONS' => $counted]);
        $sent[$n] = [$deletes, (int)file_get_contents($counted)];
        $t->check("$type, $n accounts: every link is back", $n === $count("SELECT COUNT(*) FROM `$table` WHERE `$owner`=911"));
    }
    $t->check("$type: 1500 more accounts add only batches to the statements: " . json_encode($sent),
        $sent[3][0] > 5 && $sent[3][1] > 5
        && $sent[1503][0] - $sent[3][0] <= 3 && $sent[1503][1] - $sent[3][1] <= 6);

    // A copy that does not fit: the column first, then the server's packet.
    $big = static function ($bytes, $char = 'x') use ($pdo, $table, $name) {
        $pdo->exec("UPDATE `$table` SET `$name`=REPEAT('$char',$bytes)");
    };
    $tooLarge = static function ($label) use ($drop, $back, $type, $copyOf, $table, $t, $links, $count, $ptable, $pkey) {
        $drop($label, $type, 911);
        $copy = $copyOf($type, 911);
        $body = $back($label, $type, 911);
        $t->check("$label: the delete works, the copy counts the links, and the notes say so",
            3 === ($copy['omitted'][$table] ?? 0) && !isset($copy['tables'][$table]) && !isset($copy['accounts'])
            && '' === $links() && 1 === $count("SELECT COUNT(*) FROM `$ptable` WHERE `$pkey`=911")
            && false !== strpos($body, '3 sign-in IDs were not in the saved copy, so their accounts'));
    };
    $fresh();
    $big(2796203);
    $tooLarge("$type, links larger than a copy");
    // JSON writes each quote as two bytes: the links fit, their copy does not.
    $fresh();
    $big(1400000, '"');
    $tooLarge("$type, larger than a copy as JSON");
    $packet = $count('SELECT @@GLOBAL.max_allowed_packet');
    try {
        $pdo->exec('SET GLOBAL max_allowed_packet=4194304');
    } catch (\PDOException $e) {
        echo "SKIP $type: the packet checks need the right to set max_allowed_packet\n";
        continue;
    }
    register_shutdown_function(static function () use ($pdo, $packet) {
        $pdo->exec("SET GLOBAL max_allowed_packet=$packet");
    });
    $fresh();
    $big(1000000, '"');
    $tooLarge("$type, larger than the packet");
    // The other entry has no room for the link.
    foreach ([['user', 921, $type, 911, 'its OIDC provider or LDAP server is gone'], [$type, 911, 'user', 921, $gone]] as list($first, $firstID, $last, $lastID, $note)) {
        $fresh();
        $drop("$type, no room in $last", $first, $firstID);
        $drop("$type, no room in $last", $last, $lastID);
        $rewrite($last, $lastID, $copyOf($last, $lastID) + ['pad' => str_repeat('x', 4128700)]);
        $body = $back("$type, no room in $last", $first, $firstID);
        $t->check("$type: a link does not move to an entry with no room, and the restore works",
            false !== strpos($body, "1 sign-in ID was left out: $note")
            && (int)('user' === $last ? 0 : 2) === count((array)($copyOf($last, $lastID)['tables'][$table] ?? [])));
    }
    $pdo->exec("SET GLOBAL max_allowed_packet=$packet");
}

// --- A restore that loses a race ---------------------------------------------
// A trigger answers as the server does for the first $times runs. The variable
// is of the connection, so a rollback keeps its count.
$lose = static function ($table, $when, $code, $times) use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS binLose');
    if ($times) {
        $pdo->exec("CREATE TRIGGER binLose BEFORE $when ON `$table` FOR EACH ROW BEGIN"
            . ' SET @lost = IFNULL(@lost, 0) + 1;'
            . " IF @lost <= $times THEN SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=$code, MESSAGE_TEXT='lost'; END IF; END");
    }
};
$written = static function () use ($count) {
    return [
        $count("SELECT COUNT(*) FROM auditLog WHERE alType LIKE '%.restored'"),
        $count("SELECT COUNT(*) FROM history WHERE hText LIKE '%was restored from Recently Deleted%'"),
        $count('SELECT COUNT(*) FROM webhookEvents')
    ];
};
$pdo->exec("INSERT IGNORE INTO imageTypes (imageTypeID,imageTypeName) VALUES (1,'u6-type')");
$pdo->exec("INSERT IGNORE INTO imagePartitionTypes (imagePartitionTypeID,imagePartitionTypeName) VALUES (1,'u6-part')");
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID) VALUES (931,'u6-race','u6race',1,1)");
foreach ([['deletedObjects', 'DELETE', 1213, 1, 200], ['deletedObjects', 'DELETE', 1020, 1, 200], ['webhookEvents', 'INSERT', 1213, 1, 200],
    ['deletedObjects', 'DELETE', 1213, 3, 200],
    ['deletedObjects', 'DELETE', 1213, 4, 409], ['deletedObjects', 'DELETE', 1020, 4, 409], ['deletedObjects', 'DELETE', 1205, 1, 500]
] as list($table, $when, $code, $times, $want)) {
    $label = "race: $code on $table, $times time(s)";
    if (!$entry('image', 931)) {
        $status("$label: delete image 931", 200, $call('deletemass', ['BIN_CLASS' => 'image', 'BIN_ID' => '931']));
    }
    $before = $written();
    $lose($table, $when, $code, $times);
    $r = $call('restore', [], 'remitems[]=' . $entry('image', 931));
    $lose('', '', 0, 0);
    $status($label, $want, $r);
    $more = array_map(static function ($now, $was) {
        return $now - $was;
    }, $written(), $before);
    $done = 200 === $want;
    $t->check("$label: " . ($done ? 'the image is back, with one row of each log' : 'nothing is written, and the entry stays')
        . ': ' . json_encode($more),
        ($done ? [1, 1, 1] : [0, 0, 0]) === $more
        && ($done ? 1 : 0) === $count('SELECT COUNT(*) FROM images WHERE imageID=931')
        && $done === !$entry('image', 931)
        && (409 !== $want || false !== strpos($r['body'], 'Try again.')));
}
// The caller's own work is gone with the rollback, so no second run.
$lose('deletedObjects', 'DELETE', 1213, 1);
$r = $call('restore', ['BIN_NESTED' => '1'], 'remitems[]=' . $entry('image', 931));
$lose('', '', 0, 0);
$status('race: inside a transaction of the caller there is no second run', 500, $r);

// Two connections, for real: a user and their provider at the same time.
$deadlocks = static function () use ($pdo) {
    return (int)$pdo->query("SELECT `COUNT` FROM information_schema.INNODB_METRICS WHERE NAME='lock_deadlocks'")->fetchColumn();
};
$start = $deadlocks();
foreach ($kinds as $type => list($ptable, $pkey, $table, $owner, $external, $user, $name, $make)) {
    $bad = [];
    for ($round = 0; $round < 12; $round++) {
        $pdo->exec('DELETE FROM deletedObjects');
        $pdo->exec("DELETE FROM `$ptable` WHERE `$pkey`=911");
        $pdo->exec('DELETE FROM users WHERE uId BETWEEN 921 AND 9999');
        $pdo->exec($make);
        $pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken,uAuthSource) VALUES (921,'link-921','','','ldap')");
        $pdo->exec("INSERT INTO `$table` (`$owner`,`$external`,`$user`,`$name`) VALUES (911,'Subject-921',921,'n921')");
        $order = $round % 2 ? [['user', 921], [$type, 911]] : [[$type, 911], ['user', 921]];
        foreach ($order as list($class, $id)) {
            $call('deletemass', ['BIN_CLASS' => $class, 'BIN_ID' => (string)$id]);
        }
        $was = $written();
        $requests = [];
        foreach ($order as list($class, $id)) {
            $requests[] = ['POST', '/fog/management/index.php', 'remitems[]=' . $entry($class, $id), [
                'BIN_ACTION' => 'restore', 'BIN_PLUGIN_DIR' => $plugRoot, 'HTTP_X_CSRF_TOKEN' => 'test-token'
            ]];
        }
        $two = wsafeConcurrent(__FILE__, $db, $requests, ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        $now = $written();
        $got = [$two[0]['status'], $two[1]['status'], $count('SELECT COUNT(*) FROM deletedObjects'),
            $count("SELECT COUNT(*) FROM `$table` WHERE `$owner`=911 AND `$user`=921"), $now[0] - $was[0], $now[1] - $was[1]];
        if ([200, 200, 0, 1, 2, 2] !== $got) {
            $bad[] = $got + ['body' => substr($two[0]['body'] . $two[1]['body'], 0, 200)];
        }
    }
    $t->check("race: a user and their $type provider at once, 12 times: both are back, with the link, each logged once "
        . json_encode($bad), [] === $bad);
}
echo 'deadlocks in the real races: ' . ($deadlocks() - $start) . "\n";

$t->finish();
