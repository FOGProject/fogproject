<?php
/**
 * Who may read and write the hardware model catalog, and who may set the model
 * of a host (#2651, ADR 0056 D9).
 *
 * THE RISK. The four REST classes (hardwaremodel, hardwaremodelrule,
 * hardwaremanufacturer, hardwaremanufactureralias) decide which model
 * inventory gives every host. If a class is not mapped to the
 * `hardwaremodel` node, the router judges it by a node nobody holds, or by
 * another node such as `host`, and a user with host.edit can rewrite the
 * catalog. The model of one host stays on host.edit, and that must not open
 * the catalog.
 *
 * WHAT THIS PINS, through the real router against a real scratch database
 * (tests/lib/api-write-safety-db.php), as user 1 with a fixed permission set
 * (SNAP_PERMS):
 *  - with no hardwaremodel permission every verb on each of the four classes
 *    is 403, and nothing changes;
 *  - hardwaremodel.view reads (200) and writes nothing (403);
 *  - hardwaremodel.create creates, and still cannot edit or delete;
 *  - host.edit alone sets the model of a host and cannot read, write or
 *    delete anything in the catalog;
 *  - the registry names the node, with the four actions, and the label
 *    exists.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-permission-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model permission gate: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'lab-1')");
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'Lenovo')");
$pdo->exec("INSERT INTO `hardwareManufacturerAliases` (`hwaID`, `hwaManufacturerID`, `hwaAlias`) VALUES (1, 1, 'LENOVO GROUP')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (1, 1, 1, 'sysversion', 'exact', 'THINKPAD T580')"
);

/**
 * One request as user 1 holding exactly these permissions.
 *
 * @param string $perms  comma-separated permissions
 * @param string $method the verb
 * @param string $path   the path after the webroot
 * @param array  $body   the JSON body, or null
 *
 * @return int the HTTP status
 */
$status = static function ($perms, $method, $path, $body = null) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        ['SNAP_PERMS' => $perms]
    );

    return $r['status'];
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
$hostModel = static function () use ($pdo) {
    return $pdo->query('SELECT `hostHardwareModelID` AS m, `hostHardwareModelManual` AS f FROM `hosts` WHERE `hostID` = 1')
        ->fetch(\PDO::FETCH_ASSOC);
};

// Each class: its path, a create body, an edit body, and the table that holds it.
$classes = [
    'hardwaremodel' => ['hardwareModels', ['name' => 'T14'], ['name' => 'T580 renamed']],
    'hardwaremodelrule' => ['hardwareModelRules', ['modelID' => 1, 'manufacturerID' => 1, 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'THINKPAD T14'], ['pattern' => 'THINKPAD T580 GEN2']],
    'hardwaremanufacturer' => ['hardwareManufacturers', ['name' => 'Dell Inc.'], ['name' => 'Lenovo renamed']],
    'hardwaremanufactureralias' => ['hardwareManufacturerAliases', ['manufacturerID' => 1, 'alias' => 'LENOVO LIMITED'], ['alias' => 'LENOVO GROUP LIMITED']],
];
$before = [];
foreach ($classes as $class => $spec) {
    $before[$class] = $count($spec[0]);
}
$unchanged = static function () use ($classes, $before, $count) {
    foreach ($classes as $class => $spec) {
        if ($before[$class] !== $count($spec[0])) {
            return false;
        }
    }

    return true;
};

// --- no hardwaremodel permission ------------------------------------------------
foreach (['host.view', 'host.view,host.edit,host.create,host.delete'] as $perms) {
    foreach ($classes as $class => $spec) {
        $t->check("[$perms] GET $class is 403", 403 === $status($perms, 'GET', $class));
        $t->check("[$perms] POST $class is 403", 403 === $status($perms, 'POST', $class, $spec[1]));
        $t->check("[$perms] PUT $class/1 is 403", 403 === $status($perms, 'PUT', $class . '/1', $spec[2]));
        $t->check("[$perms] DELETE $class/1 is 403", 403 === $status($perms, 'DELETE', $class . '/1'));
    }
}
$t->check('nothing in the catalog changed', $unchanged());
$names = $pdo->query('SELECT `hwmName` FROM `hardwareModels` WHERE `hwmID` = 1')->fetchColumn();
$t->check('the model name is as seeded', 'T580' === $names);

// --- view only ---------------------------------------------------------------
foreach ($classes as $class => $spec) {
    $t->check("[hardwaremodel.view] GET $class is 200", 200 === $status('hardwaremodel.view', 'GET', $class));
    $t->check("[hardwaremodel.view] POST $class is 403", 403 === $status('hardwaremodel.view', 'POST', $class, $spec[1]));
    $t->check("[hardwaremodel.view] PUT $class/1 is 403", 403 === $status('hardwaremodel.view', 'PUT', $class . '/1', $spec[2]));
    $t->check("[hardwaremodel.view] DELETE $class/1 is 403", 403 === $status('hardwaremodel.view', 'DELETE', $class . '/1'));
}
$t->check('view changed nothing', $unchanged());

// --- create only ---------------------------------------------------------------
foreach ($classes as $class => $spec) {
    $code = $status('hardwaremodel.create', 'POST', $class, $spec[1]);
    $t->check("[hardwaremodel.create] POST $class is 2xx, got $code", $code >= 200 && $code < 300);
    $t->check("[hardwaremodel.create] PUT $class/1 is 403", 403 === $status('hardwaremodel.create', 'PUT', $class . '/1', $spec[2]));
    $t->check("[hardwaremodel.create] DELETE $class/1 is 403", 403 === $status('hardwaremodel.create', 'DELETE', $class . '/1'));
    $t->check("$class gained one row", $before[$class] + 1 === $count($spec[0]));
}
$t->check(
    'the seeded rows are as they were',
    'T580' === $pdo->query('SELECT `hwmName` FROM `hardwareModels` WHERE `hwmID` = 1')->fetchColumn()
        && 'Lenovo' === $pdo->query('SELECT `hwfName` FROM `hardwareManufacturers` WHERE `hwfID` = 1')->fetchColumn()
);

// --- host.edit sets the model of one host, and nothing in the catalog ----------
$code = $status('host.view,host.edit', 'PUT', 'host/1', ['hardwareModelID' => 1]);
$h = $hostModel();
$t->check(
    "[host.edit] PUT host/1 with a model is 2xx and pins the host, got $code",
    $code >= 200 && $code < 300 && 1 === (int)$h['m'] && 1 === (int)$h['f']
);
$t->check('[host.edit] GET hardwaremodel is 403', 403 === $status('host.view,host.edit', 'GET', 'hardwaremodel'));
$t->check('[host.edit] POST hardwaremodel is 403', 403 === $status('host.view,host.edit', 'POST', 'hardwaremodel', ['name' => 'X1']));
$t->check('[host.edit] PUT hardwaremodel/1 is 403', 403 === $status('host.view,host.edit', 'PUT', 'hardwaremodel/1', ['name' => 'X1']));
$t->check('[host.edit] DELETE hardwaremodel/1 is 403', 403 === $status('host.view,host.edit', 'DELETE', 'hardwaremodel/1'));
$h = $hostModel();
$t->check('the refused delete left the host pinned to its model', 1 === (int)$h['m'] && 1 === (int)$h['f']);

// --- the registry ----------------------------------------------------------------
FogTestHarness::boot('hardware-model-permission-gate');
FogTestHarness::fakeDb();
$registry = \FOG\Auth\Authorization::coreRegistry();
$t->check(
    'the registry names the hardwaremodel node with view, create, edit and delete',
    ['view', 'create', 'edit', 'delete'] === ($registry['hardwaremodel'] ?? null)
);
$t->check(
    'the node has a label',
    isset(\FOG\Auth\Authorization::permNodeLabels()['hardwaremodel'])
);
$entities = (new \ReflectionClassConstant(\FOG\Auth\Authorization::class, 'API_CLASS_ENTITIES'))->getValue();
foreach (array_keys($classes) as $class) {
    $t->check(
        "$class is gated by the hardwaremodel node",
        'hardwaremodel' === ($entities[$class] ?? null)
    );
}

$t->finish();
