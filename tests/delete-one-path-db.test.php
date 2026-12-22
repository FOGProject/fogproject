<?php
/**
 * One delete path, with the guards on the ids it removes (#3158, Phase 3 U1),
 * against a real scratch database.
 *
 * THE RISK.
 *  - A model destroy() that issues its own DELETE skips what
 *    Route::deletemass() does: the guards, the cascade map, DELETEMASS_API
 *    and, once a type is registered, Recently Deleted. Snapin, Software,
 *    StorageNode, SyncPath, RegProfile and HardwareModel each did.
 *  - The archive arm of deletemass() resolved no ids before its transaction,
 *    so the guards judged an empty list and passed: the last administrator
 *    could be deleted, and a site-bounded caller could delete a hardware
 *    model that grants bundles. Its hosts pinned to the model stayed pinned.
 *
 * The archive arm is reached with a type registered here only: a stand-in
 * for RecycleBin's registry, declared before the autoloader can load the
 * real class. No production code carries a test hook.
 *
 * The guard inputs:
 *  - who asks: a bounded caller is refused, an unbounded one is not;
 *  - two at once: two administrators in one delete;
 *  - fails open: a filter that names no row is refused, not passed;
 *  - edge input: an id as a string, repeated.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/delete-one-path-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

// The registry stand-in, by eval() so static analysis does not see a second
// declaration of the class. A type is registered for archiving by adding it
// to $GLOBALS['deleteOnePathBin']['types'], and recordCapturedDelete() records
// the type in ['captured']. The snapshot itself is not under test here.
$GLOBALS['deleteOnePathBin'] = ['types' => [], 'captured' => []];
// Every DELETEMASS_API the spy below saw, as [class, ids].
$GLOBALS['deleteOnePathSeen'] = [];

/**
 * The types the stand-in captured since the last reset.
 *
 * @return string[]
 */
function capturedTypes()
{
    return (array)$GLOBALS['deleteOnePathBin']['captured'];
}

/**
 * The DELETEMASS_API events the spy saw since the last reset.
 *
 * @return array<int, array{0: string, 1: int[]}>
 */
function seenEvents()
{
    return (array)$GLOBALS['deleteOnePathSeen'];
}
eval(
    'namespace FOG\Items;'
    . 'class RecycleBin {'
    . ' public static function types() { return $GLOBALS["deleteOnePathBin"]["types"]; }'
    // A copy counts once its delete lands, as the real one does: the copy
    // is taken before the guards (#3158, unit 3), and a refusal rolls it back.
    . ' public static function capture($type, array $row) {}'
    . ' public static function captureDependents($type, array $ids, array $map) {}'
    . ' public static function recordCapturedDelete($type, $id, $name) {'
    . '  $GLOBALS["deleteOnePathBin"]["captured"][] = $type;'
    . ' }'
    . ' public static function logPrinterDeleteFailed($ids, $message) {}'
    . ' public static function assertPrintersDeletable(array $ids) {}'
    . '}'
);

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP delete one path db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The key the hardware model delete leans on, as the reconciler declares it
// (schema-constraints.php, group 23): it clears the model on the hosts.
$pdo->exec(
    'ALTER TABLE `hosts` ADD CONSTRAINT `fk_hosts_hostHardwareModelID` '
    . 'FOREIGN KEY (`hostHardwareModelID`) REFERENCES `hardwareModels` (`hwmID`) '
    . 'ON DELETE SET NULL'
);
FogTestHarness::boot('delete-one-path-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// A hook manager that bounds the caller to some hosts, as a site plugin's
// API_SCOPE_IDS answer does, when $bound is set.
$hooks = new class extends \FOG\Base\HookManager {
    /** @var int[]|null the hosts the caller is bounded to */
    public $bound = null;

    /**
     * Answers API_SCOPE_IDS for hosts, else the real dispatch.
     *
     * @param string $event     the event
     * @param array  $arguments its arguments
     *
     * @return void
     */
    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_IDS' === $event
            && 'host' === $arguments['classname']
            && null !== $this->bound
        ) {
            $arguments['ids'] = $this->bound;
            return;
        }
        parent::processEvent($event, $arguments);
    }
};
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);

// The spy: every DELETEMASS_API, as [class, ids].
$hooks->register(
    'DELETEMASS_API',
    static function ($args) {
        $GLOBALS['deleteOnePathSeen'][] = [
            (string)$args['classname'],
            array_map('intval', (array)$args['itemIDs'])
        ];
    }
);

/**
 * Acts as one user with these permissions.
 *
 * @param int   $id    the user id
 * @param array $perms the permission names
 *
 * @return void
 */
function actAs($id, array $perms)
{
    $user = (new \FOG\Items\User())->set('id', $id)->set('name', 'u' . $id);
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [$id => $perms]);
}

// Inserts a row, with a blank or a zero for each required column it does not
// name: these tests are about the delete, not the columns.
$insert = static function ($table, array $row) use ($pdo) {
    $q = $pdo->prepare(
        'SELECT `COLUMN_NAME`, `DATA_TYPE` FROM `information_schema`.`COLUMNS` '
        . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `IS_NULLABLE` = \'NO\' '
        . "AND `COLUMN_DEFAULT` IS NULL AND `EXTRA` NOT LIKE '%auto_increment%'"
    );
    $q->execute([$table]);
    foreach ($q->fetchAll(\PDO::FETCH_NUM) as list($column, $type)) {
        if (!array_key_exists($column, $row)) {
            $row[$column] = preg_match('/int|decimal|float|double/', $type) ? 0
                : (preg_match('/date|time/', $type) ? '2026-01-01 00:00:00' : '');
        }
    }
    $pdo->prepare(
        'INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')'
    )->execute(array_values($row));
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
// A top-level delete, as the REST delete runs it. A refusal throws; answers
// [status, body], 0 for a delete that landed.
$attempt = static function ($class, array $where) {
    try {
        Route::asValue(static function () use ($class, $where) {
            Route::deletemass($class, $where);
        });
    } catch (\Throwable $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return [0, ''];
};

actAs(10, ['*']);

// --- every listed destroy() reaches DELETEMASS_API as its own root ---------
$insert('snapins', ['sID' => 1, 'sName' => 'sn1']);
$insert('software', ['swID' => 1, 'swName' => 'sw1']);
$insert('nfsGroupMembers', ['ngmID' => 1, 'ngmMemberName' => 'node1']);
$insert('syncPaths', ['spID' => 1, 'spName' => 'Tools', 'spPath' => 'tools']);
$insert('regProfiles', ['rpID' => 1, 'rpName' => 'Lab', 'rpSlug' => 'lab']);
$insert('hardwareModels', ['hwmID' => 1, 'hwmName' => 'M1']);
foreach ([
    ['snapin', \FOG\Items\Snapin::class, 'SELECT COUNT(*) FROM `snapins`'],
    ['software', \FOG\Items\Software::class, 'SELECT COUNT(*) FROM `software`'],
    ['storagenode', \FOG\Items\StorageNode::class, 'SELECT COUNT(*) FROM `nfsGroupMembers`'],
    ['syncpath', \FOG\Items\SyncPath::class, 'SELECT COUNT(*) FROM `syncPaths`'],
    ['regprofile', \FOG\Items\RegProfile::class, 'SELECT COUNT(*) FROM `regProfiles`'],
    ['hardwaremodel', \FOG\Items\HardwareModel::class, 'SELECT COUNT(*) FROM `hardwareModels`'],
] as list($node, $class, $rows)) {
    $GLOBALS['deleteOnePathSeen'] = [];
    $result = (new $class(1))->destroy();
    $roots = array_values(array_filter(
        seenEvents(),
        static function ($event) use ($node) {
            return $node === $event[0];
        }
    ));
    $t->check(
        "$node: destroy() reaches DELETEMASS_API once, for its own id, got "
        . json_encode(seenEvents()),
        [[$node, [1]]] === $roots
    );
    $t->check(
        "$node: destroy() deleted the row and answered the object",
        0 === $count($rows) && $result instanceof $class
    );
}

// --- the archive arm judges the ids it locks --------------------------------
$GLOBALS['deleteOnePathBin']['types'] = [
    'user' => ['node' => 'user', 'label' => 'User'],
    'hardwaremodel' => ['node' => 'hardwaremodel', 'label' => 'Hardware Model'],
];
// Role 1 holds '*'. Users 20 and 21 hold role 1; user 22 holds nothing.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'Administrator')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')");
foreach ([20 => 'admin-a', 21 => 'admin-b', 22 => 'plain'] as $id => $name) {
    $pdo->exec(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAuthSource`, `uAPIOnly`) '
        . "VALUES ($id, '$name', 'x', '', '0')"
    );
}
$pdo->exec(
    'INSERT INTO `roleUserAssoc` (`ruaName`, `ruaRoleID`, `ruaUserID`) '
    . "VALUES ('a', 1, 20), ('b', 1, 21)"
);
$users = static function () use ($count) {
    return $count('SELECT COUNT(*) FROM `users` WHERE `uId` IN (20, 21, 22)');
};

// Two at once: both administrators in one delete.
$GLOBALS['deleteOnePathBin']['captured'] = [];
list($code) = $attempt('user', ['id' => [20, 21]]);
$t->check(
    'two at once: deleting both administrators is refused, got ' . $code,
    $code >= 400 && 3 === $users() && [] === capturedTypes()
);
// One of the two is not the last: it goes, through the archive.
list($code) = $attempt('user', ['id' => [21]]);
$t->check(
    'an administrator who is not the last is deleted through the archive, got ' . $code,
    0 === $code && 2 === $users() && ['user'] === capturedTypes()
);
// The last administrator, then the same id as a repeated string.
list($code, $body) = $attempt('user', ['id' => [20]]);
$t->check(
    'the last administrator is refused through the archive, got ' . $code . ' ' . $body,
    $code >= 400 && 2 === $users()
);
list($code) = $attempt('user', ['id' => ['20', '20']]);
$t->check(
    'edge input: the last administrator as a repeated string is refused, got ' . $code,
    $code >= 400 && 2 === $users()
);
// Fails open: a filter that names no row has no id for a guard to judge.
list($code) = $attempt('user', ['id' => [999]]);
$t->check('fails open: an id that matches nothing is refused with 404, got ' . $code, 404 === $code);
list($code) = $attempt('user', ['name' => 'nobody']);
$t->check('fails open: a filter that matches nothing is refused with 404, got ' . $code, 404 === $code);
// A plain user goes.
list($code) = $attempt('user', ['id' => [22]]);
$t->check('a user who is not an administrator is deleted, got ' . $code, 0 === $code && 1 === $users());

// --- an archived hardware model: grants and pinned hosts --------------------
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (2, 'M2'), (3, 'M3')");
$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (5, 'b5')");
$pdo->exec('INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`) VALUES (2, 5)');
$host = $pdo->prepare(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostHardwareModelManual`) VALUES (?, ?, ?, ?)'
);
$host->execute([50, 'pinned-50', 3, 1]);
$host->execute([51, 'auto-51', 3, 0]);
$state = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` WHERE `hostID` = ?');
    $q->execute([$id]);
    $r = $q->fetch(\PDO::FETCH_NUM);
    return [null === $r[0] ? null : (int)$r[0], (int)$r[1]];
};
$models = static function ($id) use ($count) {
    return $count('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = ' . (int)$id);
};

// Who asks: a bounded caller with both edit rights is refused.
actAs(30, ['hardwaremodel.view', 'hardwaremodel.delete', 'hardwaremodel.edit', 'bundle.edit']);
$hooks->bound = [50];
list($code) = $attempt('hardwaremodel', ['id' => [2]]);
$t->check(
    'who asks: a bounded caller cannot delete an archived model that grants a bundle, got ' . $code,
    403 === $code && 1 === $models(2)
        && 1 === $count('SELECT COUNT(*) FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = 2')
);
// Two at once: the model with grants beside one without is refused whole.
list($code) = $attempt('hardwaremodel', ['id' => [2, 3]]);
$t->check(
    'two at once: a model with grants beside one without is refused whole, got ' . $code,
    403 === $code && 1 === $models(2) && 1 === $models(3)
);
// Who asks: an unbounded caller deletes it.
$hooks->bound = null;
actAs(10, ['*']);
list($code) = $attempt('hardwaremodel', ['id' => [2]]);
$t->check('who asks: an unbounded caller deletes the archived model, got ' . $code, 0 === $code && 0 === $models(2));

// The archived delete releases the hosts pinned to the model.
list($code) = $attempt('hardwaremodel', ['id' => [3]]);
$t->check(
    'an archived model delete returns its pinned host to automatic, got ' . $code . ' ' . json_encode($state(50)),
    0 === $code && [null, 0] === $state(50)
);
$t->check('...and its automatic host holds no model, got ' . json_encode($state(51)), [null, 0] === $state(51));

$t->finish();
