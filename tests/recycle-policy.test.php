<?php
/**
 * The Recently Deleted type registry and the generic capture's fail-closed
 * inputs (#3158, Phase 3 unit 2). DB-free: the harness's fake connection.
 *
 * THE RISK.
 *  - A deletable class that nobody classified is lost for good when it is
 *    deleted, or is kept with no policy. The classification below fails
 *    until every deletable class is turned on, or listed with its reason.
 *  - The generic capture fails open: an unreadable foreign-key list or a
 *    missing table reads as "no rows", the copy is empty, and the delete
 *    goes ahead. Or an oversized copy is cut short by the server (PDODB
 *    clears sql_mode) and stored broken.
 *
 * The guard inputs covered here:
 *  - fails open: a null constraintSnapshot(), a missing table;
 *  - edge input: an oversized snapshot;
 *  - who asks: no REST class or route reaches deletedObjects.
 *
 * Usage: php tests/recycle-policy.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('recycle-policy');
$db = FogTestHarness::fakeDb();

use FOG\Auth\Authorization;
use FOG\Items\RecycleBin;
use FOG\Items\RecyclePolicy;
use FOG\Router\Route;

$t = new FogChecks();
$root = dirname(__DIR__);


// --- A: the classification ---------------------------------------------------
$nodes = Authorization::registry();
$deletable = [];
foreach (RecyclePolicy::routedClasses() as $class) {
    $permission = (string)Authorization::resolveApiPermission('delete', $class);
    $node = (string)strstr($permission, '.', true);
    if (in_array('delete', (array)($nodes[$node] ?? []), true)) {
        $deletable[] = $class;
    }
}
$t->check('A: there are deletable classes to classify', count($deletable) > 20);
$unclassified = [];
foreach ($deletable as $class) {
    $places = 0;
    // Unit 6: the gate is gone, so a registered class is a type.
    $places += isset(RecyclePolicy::registry()[$class]) ? 1 : 0;
    $places += isset(RecyclePolicy::EXCLUDED[$class]) ? 1 : 0;
    $places += in_array($class, RecyclePolicy::CHILD, true) ? 1 : 0;
    $places += in_array($class, RecyclePolicy::RUNTIME, true) ? 1 : 0;
    if (1 !== $places) {
        $unclassified[] = $class . ' (' . $places . ')';
    }
}
$t->check(
    'A: every deletable class is a type, or listed with a reason, exactly once: '
    . implode(', ', $unclassified),
    [] === $unclassified
);
$d1 = [];
foreach (['setting', 'tasktype', 'taskstate', 'oui', 'notifyevent'] as $class) {
    if (in_array($class, $deletable, true) && '' !== trim(RecyclePolicy::EXCLUDED[$class])) {
        $d1[] = $class;
    }
}
$t->check('A: the five exclusions of decision D1 are deletable, and each has a reason', 5 === count($d1));
$active = array_keys(RecyclePolicy::activeTypes());
sort($active);
$unit2 = ['bundle', 'software', 'module', 'hardwaremodel', 'hardwaremanufacturer', 'syncpath',
    'architecture', 'os', 'imagetype', 'imagepartitiontype', 'keysequence', 'host', 'printer', 'pxemenuoptions',
    // Unit 3.
    'group', 'regprofile', 'storagegroup',
    // Unit 4.
    'image', 'snapin',
    // Unit 5b.
    'user', 'usergroup', 'role', 'site', 'storagenode',
    // Client certificates (#4440).
    'certificate'];
sort($unit2);
$manifest0 = require $root . '/packages/web/commons/schema-expected.php';
$t->check(
    'A: units 2 to 5b activate bundle, software, module, the hardware catalog, sync paths, five lookups,'
    . ' groups, registration profiles, storage groups, images, snapins, users, user groups, roles, sites,'
    . ' storage nodes and certificates',
    $unit2 === $active
);
// Unit 5b: each column a restore writes (D8) and each yielding flag (D6)
// names a column that exists.
$columnsOk = true;
foreach (RecyclePolicy::RESTORE_AS as $asTable => $asColumns) {
    foreach (array_keys($asColumns) as $asColumn) {
        $columnsOk = $columnsOk && isset($manifest0['tables'][$asTable]['columns'][$asColumn]);
    }
}
foreach (RecyclePolicy::YIELDS as $yTable => $yield) {
    $columnsOk = $columnsOk && isset($manifest0['tables'][$yTable]['columns'][$yield['column']])
        && (null === $yield['within'] || isset($manifest0['tables'][$yTable]['columns'][$yield['within']]));
}
$t->check('A: unit 5b: every column a restore writes or yields exists', $columnsOk);
$t->check(
    'A: D9: a table with an unresolved polymorphic column is not kept; bundleItems and the user grants have a resolver',
    RecyclePolicy::unresolvedPoly('syncStates') && !RecyclePolicy::unresolvedPoly('bundleItems')
    && !RecyclePolicy::unresolvedPoly('ldapUserGrant') && !RecyclePolicy::unresolvedPoly('oidcUserGrant')
    && !RecyclePolicy::unresolvedPoly('roleUserAssoc')
);
// A resolver for a column that is not declared 'poly' would never be read.
$poly = [];
foreach (require $root . '/packages/web/commons/schema-constraints.php' as $relation) {
    if ('poly' === ($relation['class'] ?? '')) {
        $poly[] = $relation['child'] . '.' . $relation['column'];
    }
}
$resolved = [];
foreach (RecyclePolicy::OWNERS as $ownerTable => $owner) {
    $resolved[] = $ownerTable . '.' . $owner[0];
}
$t->check(
    'A: D9: each resolver reads a column that is declared polymorphic: ' . implode(', ', array_diff($resolved, $poly)),
    [] === array_diff($resolved, $poly)
);
$t->check(
    'A: each plugin table with a resolver says what a row records, and no core table does',
    array_keys(RecyclePolicy::PLUGIN_RECORDS) === array_values(array_filter(
        array_keys(RecyclePolicy::OWNERS),
        static function ($ownerTable) {
            return !RecyclePolicy::isCoreTable($ownerTable);
        }
    ))
);
$registry = RecyclePolicy::registry();
// Each held type names columns that exist: its path column on its own
// table, and the owner and group columns of its group table.
$heldOk = true;
foreach (RecyclePolicy::HELD_FILES as $heldType => $held) {
    $own = $registry[$heldType]['table'] ?? '';
    [$gTable, $gOwner, $gGroup] = $held['groups'];
    $heldOk = $heldOk
        && isset($manifest0['tables'][$own]['columns'][$held['path']])
        && isset($manifest0['tables'][$gTable]['columns'][$gOwner])
        && isset($manifest0['tables'][$gTable]['columns'][$gGroup]);
}
$t->check(
    'A: unit 4: each type that holds its file deletes names a path and a group table that exist',
    $heldOk
);
$expected = array_values(array_filter($deletable, static function ($class) {
    return !isset(RecyclePolicy::EXCLUDED[$class])
        && !in_array($class, RecyclePolicy::CHILD, true)
        && !in_array($class, RecyclePolicy::RUNTIME, true);
}));
sort($expected);
$got = array_keys($registry);
sort($got);
$t->check('A: the registry is the deletable classes less exclusions, children and runtime', $expected === $got);
$t->check(
    'A: every core type has a label',
    [] === array_diff($got, array_keys(RecyclePolicy::labels()))
);
$bin = array_keys(RecycleBin::types());
sort($bin);
$t->check('A: unit 6: the bin holds every registered type, with no activation gate', $got === $bin);
$t->check(
    'A: unit 6: the activation gate is gone',
    !defined(RecyclePolicy::class . '::ACTIVATED')
);
$t->check(
    'A: unit 6: isGeneric() is every registered type but the legacy three, compared exactly',
    RecyclePolicy::isGeneric('bundle') && RecyclePolicy::isGeneric('storagenode')
    && !RecyclePolicy::isGeneric('host') && !RecyclePolicy::isGeneric('BUNDLE')
    && !RecyclePolicy::isGeneric('hostnetwork')
);
$needsAll = RecyclePolicy::restoreNeedsAll();
sort($needsAll);
$t->check('A: D3: a restore of a user, role, user group, site or storage node needs *', ['role', 'site', 'storagenode', 'user', 'usergroup'] === $needsAll);
$t->check(
    'A: D3: restorePermission() answers * for them, and <node>.create for the rest',
    '*' === RecyclePolicy::restorePermission('user', 'user') && '*' === RecyclePolicy::restorePermission('site', 'site')
    && '*' === RecyclePolicy::restorePermission('role', 'role') && '*' === RecyclePolicy::restorePermission('usergroup', 'usergroup')
    && '*' === RecyclePolicy::restorePermission('storagenode', 'storagenode')
    && 'snapin.create' === RecyclePolicy::restorePermission('snapin', 'snapin')
);
$t->check('A: a restore needs <node>.create', 'image.create' === RecyclePolicy::restorePermission('os', 'image'));
$t->check(
    'A: the lookups keep the node they are governed by',
    'image' === $registry['os']['node'] && 'ipxe' === $registry['keysequence']['node']
    && 'hardwaremodel' === $registry['hardwaremanufacturer']['node']
);
$t->check(
    'A: the node scope judges the node\'s own class only, so an os id is never asked about as an image id',
    !RecyclePolicy::scopedById($registry['os']) && !RecyclePolicy::scopedById($registry['keysequence'])
    && RecyclePolicy::scopedById($registry['bundle']) && RecyclePolicy::scopedById(['node' => 'image'])
    && RecyclePolicy::scopedById(['class' => 'host', 'node' => 'host'])
);
$manifest = require $root . '/packages/web/commons/schema-expected.php';
$declaredChildren = array_column(require $root . '/packages/web/commons/schema-constraints.php', 'child');
$t->check(
    'A: every credential table names a core table, and every credential column a core table',
    [] === array_diff(RecyclePolicy::CREDENTIAL_TABLES, array_keys($manifest['tables']))
    && [] === array_diff(array_keys(RecyclePolicy::CREDENTIAL_COLUMNS), array_keys($manifest['tables']))
);
$t->check(
    'A: only the copy of a user keeps identity links, and every link table and provider is declared',
    !RecyclePolicy::leftOut('oidcIdentity', 'users') && !RecyclePolicy::leftOut('ldapIdentity', 'users')
    && !RecyclePolicy::leftOut('oidcIdentity', 'OIDCProviders') && !RecyclePolicy::leftOut('ldapIdentity', 'LDAPServers')
    && RecyclePolicy::leftOut('oidcIdentity', 'LDAPServers') && RecyclePolicy::leftOut('oidcIdentity', 'snapins')
    && RecyclePolicy::leftOut('apiTokens', 'users')
    && !RecyclePolicy::leftOut('userPrefs', 'users')
    && [] === array_diff(array_keys(RecyclePolicy::IDENTITY_LINKS), $declaredChildren)
);
$t->check(
    'A: unique keys come from the manifest, primary first',
    [['spID'], ['spName'], ['spPath']] === RecyclePolicy::uniqueKeys('syncPaths')
    && [['biID'], ['biBundleID', 'biType', 'biItemID']] === RecyclePolicy::uniqueKeys('bundleItems')
    && ['ksID'] === RecyclePolicy::primaryKey('keySequence')
);
$t->check(
    'A: no REST class reads deletedObjects, and no route is named for a restore',
    null === RecyclePolicy::tableEntry('deletedObjects')
    && !in_array('deletedobject', Route::$validClasses, true)
    && !in_array('recyclebin', Route::$validClasses, true)
    && false === strpos(file_get_contents($root . '/packages/web/src/Router/Route.php'), 'recyclebin')
);

// --- B: the capture fails closed ---------------------------------------------
$bundle = ['bID' => 7, 'bName' => 'fails-closed', 'bDescription' => '', 'bCreatedBy' => '', 'bCreatedTime' => '2026-12-21 00:00:00'];
// What the fake server refuses: the key list, or one table.
$mode = new class {
    /** @var string */
    public $keys = 'fail';
    /** @var string|null */
    public $missing = null;
};
$db->responder = function ($sql, $p) use ($mode, $db) {
    $db->error = false;
    $db->errorCode = false;
    if (false !== strpos($sql, 'information_schema')) {
        if ('fail' === $mode->keys) {
            $db->error = 'simulated refusal';
            return [];
        }
        return [];
    }
    if (null !== $mode->missing && false !== strpos($sql, '`' . $mode->missing . '`')) {
        $db->error = "Table 'fog." . $mode->missing . "' doesn't exist";
        $db->errorCode = 1146;
        return [];
    }
    return null;
};
$inserted = static function () use ($db) {
    foreach ($db->log as $sql) {
        if (false !== strpos($sql, 'INSERT INTO `deletedObjects`')) {
            return true;
        }
    }
    return false;
};
$threw = null;
try {
    RecycleBin::capture('bundle', $bundle);
} catch (\Throwable $e) {
    $threw = $e;
}
$t->check('B: an unreadable foreign-key list throws', $threw instanceof \PDOException);
$t->check('B: and nothing is stored', !$inserted());

$mode->keys = 'ok';
$mode->missing = 'groupBundleAssoc';
$db->log = [];
$threw = null;
try {
    RecycleBin::capture('bundle', $bundle);
    RecycleBin::captureDependents('bundle', [7], [
        'bundleitem' => ['bundleID' => [7]],
        'groupbundleassociation' => ['bundleID' => [7]]
    ]);
} catch (\Throwable $e) {
    $threw = $e;
}
$t->check('B: a missing table throws, it is not read as no rows', $threw instanceof \PDOException);
$t->check('B: and nothing is stored', !$inserted());

$mode->keys = 'ok';
$mode->missing = null;
$db->log = [];
$threw = null;
try {
    RecycleBin::capture('bundle', ['bDescription' => str_repeat('x', RecyclePolicy::MAX_SNAPSHOT_BYTES)] + $bundle);
    RecycleBin::captureDependents('bundle', [7], []);
} catch (\Throwable $e) {
    $threw = $e;
}
$t->check(
    'B: an oversized snapshot is refused with 409, so the server cannot cut it short',
    $threw instanceof \RuntimeException && 409 === $threw->getCode()
    && false !== strpos($threw->getMessage(), 'too large')
);
$t->check('B: and nothing is stored', !$inserted());

$db->log = [];
RecycleBin::capture('bundle', $bundle);
RecycleBin::captureDependents('bundle', [7], []);
$t->check('B: a readable bundle is stored once', $inserted());

$t->finish();
