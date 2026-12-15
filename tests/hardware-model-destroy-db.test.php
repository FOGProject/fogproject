<?php
/**
 * HardwareModel::destroy() and HardwareManufacturer::destroy() hold the same
 * rules as the REST delete (#2651, ADR 0056 D10), against a real scratch
 * database.
 *
 * THE RISK. The UI deletes through destroy(), the REST API through
 * Route::deletemass(). tests/hardware-model-api-db.test.php drives the second.
 * Without the rules in destroy():
 *  - a model deleted in the UI leaves its pinned hosts at "no model, never
 *    automatic" (the Manual flag stays at 1);
 *  - a delete that fails still released the hosts, because the release ran
 *    before the delete, outside any transaction;
 *  - a manufacturer a rule names is deleted from the UI with no answer.
 * The failing delete is a BEFORE DELETE trigger on the scratch database, so
 * the production code carries no test hook.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-destroy-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model destroy db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The foreign key the delete of a model leans on, as the reconciler declares
// it (schema-constraints.php, group 23).
$pdo->exec(
    'ALTER TABLE `hosts` ADD CONSTRAINT `fk_hosts_hostHardwareModelID` '
    . 'FOREIGN KEY (`hostHardwareModelID`) REFERENCES `hardwareModels` (`hwmID`) '
    . 'ON DELETE SET NULL'
);
FogTestHarness::boot('hardware-model-destroy-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'M1'), (2, 'M2')");
$host = $pdo->prepare(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostHardwareModelManual`) VALUES (?, ?, ?, ?)'
);
foreach ([
    // id => name, model, manual
    1 => ['pinned-1', 1, 1],
    2 => ['auto-2', 1, 0],
    3 => ['pinned-none-3', null, 1],
    4 => ['pinned-4', 2, 1],
] as $id => $h) {
    $host->execute([$id, $h[0], $h[1], $h[2]]);
}
$state = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` WHERE `hostID` = ?');
    $q->execute([$id]);
    $r = $q->fetch(\PDO::FETCH_NUM);

    return [null === $r[0] ? null : (int)$r[0], (int)$r[1]];
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};

// --- model: a destroy releases the hosts pinned to it -------------------------
(new \FOG\Items\HardwareModel(1))->destroy();
$t->check('destroy() deleted the model', 0 === $count('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = 1'));
$t->check('destroy(): the pinned host has no model and Manual 0, got ' . json_encode($state(1)), [null, 0] === $state(1));
$t->check('destroy(): the automatic host has no model, got ' . json_encode($state(2)), [null, 0] === $state(2));
$t->check('destroy(): a host pinned to no model is not touched, got ' . json_encode($state(3)), [null, 1] === $state(3));
$t->check('destroy(): a host of another model is not touched, got ' . json_encode($state(4)), [2, 1] === $state(4));

// --- model: a delete that fails releases nobody -------------------------------
$pdo->exec(
    'CREATE TRIGGER `hwm_block_delete` BEFORE DELETE ON `hardwareModels` FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked'"
);
// FOGController::destroy() answers false for a failed delete; it does not throw.
$t->check('a delete the database refuses answers false', false === (new \FOG\Items\HardwareModel(2))->destroy());
$t->check('the refused delete left the model', 1 === $count('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = 2'));
$t->check('the refused delete left the host pinned, got ' . json_encode($state(4)), [2, 1] === $state(4));
$pdo->exec('DROP TRIGGER `hwm_block_delete`');
(new \FOG\Items\HardwareModel(2))->destroy();
$t->check('the same delete without the trigger lands and releases the host, got ' . json_encode($state(4)), [null, 0] === $state(4));

// --- manufacturer: a rule that names it refuses the delete --------------------
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'MAKER'), (2, 'OTHER')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (3, 'M3')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (3, 1, 'sysversion', 'exact', 'ONE')"
);
$pdo->exec("INSERT INTO `hardwareManufacturerAliases` (`hwaManufacturerID`, `hwaAlias`) VALUES (2, 'OTHER INC')");
$code = 0;
try {
    (new \FOG\Items\HardwareManufacturer(1))->destroy();
} catch (\Throwable $e) {
    $code = (int)$e->getCode();
}
$t->check('a manufacturer a rule names is refused with 409, got ' . $code, 409 === $code);
$t->check('the refused manufacturer is still there', 1 === $count('SELECT COUNT(*) FROM `hardwareManufacturers` WHERE `hwfID` = 1'));
(new \FOG\Items\HardwareManufacturer(2))->destroy();
$t->check('a manufacturer no rule names is deleted', 0 === $count('SELECT COUNT(*) FROM `hardwareManufacturers` WHERE `hwfID` = 2'));

// --- a server without the cascade keys: nothing is left behind ----------------
// This database carries only the hosts key, like a server where the reconciler
// could not add the hwrModelID and hwaManufacturerID keys.
$t->check('the deleted manufacturer left no alias', 0 === $count('SELECT COUNT(*) FROM `hardwareManufacturerAliases` WHERE `hwaManufacturerID` = 2'));
(new \FOG\Items\HardwareModel(3))->destroy();
$t->check('the deleted model left no rule', 0 === $count('SELECT COUNT(*) FROM `hardwareModelRules` WHERE `hwrModelID` = 3'));
// An orphan rule, written straight to the table, never matches.
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (99, 1, 'sysversion', 'exact', 'ORPHAN')"
);
$t->check(
    'the catalog leaves out a rule whose model is gone',
    [] === array_values(array_filter(
        \FOG\Util\HardwareModelAssignment::catalog()['rules'],
        static function ($r) {
            return 99 === $r['model'];
        }
    ))
);

$t->finish();
