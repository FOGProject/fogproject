<?php
/**
 * The agent's inventory report gives its host a hardware model (#2651, ADR
 * 0056 D6, D7), through the real InventoryFacts::report() against a real
 * scratch database.
 *
 * THE RISK. The agent reports the SMBIOS strings of its own host over mTLS.
 * Without the hook after the save, an agent-reported host never gets a model,
 * and the FOS post and the agent disagree about the same machine. Without the
 * guards:
 *  - a host a person pinned (Manual 1) is overwritten by the next report;
 *  - a match of two models gives another model than the first in the list;
 *  - a report with no SMBIOS strings clears the model of a host;
 *  - one change writes two audit rows, or an unchanged host writes one.
 *
 * The catalog is the one tests/hardware-model-inventory-post-db.test.php
 * uses: manufacturer LENOVO; model 1 (T580) by an exact sysversion rule;
 * models 3 and 2 by two contains rules that both match "Yoga 9i". The rule of
 * model 3 is the first in the list (#3829).
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-agent-inventory-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model agent inventory db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Agent\InventoryFacts;
use FOG\Agent\Principal;
use FOG\Items\Host;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('hardware-model-agent-inventory');
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580'), (2, 'Yoga A'), (3, 'Yoga B')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`, `hwrOrder`) VALUES '
    . "(1, 1, 'sysversion', 'exact', 'THINKPAD T580', 1), "
    . "(2, 1, 'sysversion', 'contains', 'YOGA', 3), "
    . "(3, 1, 'sysversion', 'contains', 'YOGA 9', 2)"
);
$host = $pdo->prepare(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostHardwareModelManual`) VALUES (?, ?, ?, ?)'
);
foreach ([
    1 => ['auto-1', null, 0],
    2 => ['manual-2', null, 1],
    3 => ['two-match-3', 1, 0],
    4 => ['serial-only-4', 1, 0],
] as $id => $h) {
    $host->execute([$id, $h[0], $h[1], $h[2]]);
}

$report = static function ($id, array $block) {
    InventoryFacts::report(new Host($id), $block);
};
$model = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostHardwareModelID` FROM `hosts` WHERE `hostID` = ?');
    $q->execute([$id]);
    $v = $q->fetchColumn();

    return null === $v ? null : (int)$v;
};
$audits = static function ($id) use ($pdo) {
    $q = $pdo->prepare("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'host.hardwaremodel' AND `alSubjectID` = ?");
    $q->execute([$id]);

    return (int)$q->fetchColumn();
};
$match = ['sysman' => 'Lenovo', 'sysversion' => 'ThinkPad T580'];

$report(1, $match);
$t->check('auto host: it gets model 1 (T580), got ' . var_export($model(1), true), 1 === $model(1));
$t->check('auto host: exactly one host.hardwaremodel audit row', 1 === $audits(1));
$source = (string)$pdo->query("SELECT `alAuthSource` FROM `auditLog` WHERE `alType` = 'host.hardwaremodel' AND `alSubjectID` = 1")->fetchColumn();
$t->check('the audit row carries the agent auth source, got ' . $source, Principal::AUTH_SOURCE === $source);

$report(1, $match);
$t->check('the same report again: model unchanged, still one audit row', 1 === $model(1) && 1 === $audits(1));

// The time of the last hardware report (#3089). An old time stands in for an
// earlier report, so no check depends on two reports in one second.
$old = '2020-01-02 03:04:05';
$collected = static function () use ($pdo) {
    return $pdo->query('SELECT `iObservedAt` FROM `inventory` WHERE `iHostID` = 1')->fetchColumn();
};
$age = static function () use ($pdo, $old) {
    $pdo->exec("UPDATE `inventory` SET `iObservedAt` = '$old' WHERE `iHostID` = 1");
};
$t->check('collected: the first report sets the time', is_string($collected()));
$age();
$report(1, $match);
$t->check('collected: a report that changes nothing sets a new time', $collected() > $old);
$age();
$report(1, $match + ['mem' => '16 GiB']);
$t->check('collected: a report that changes a value sets a new time', $collected() > $old);
$age();
$report(1, ['cpuman' => ' ']);
$t->check('collected: a report of blank values leaves the time', $old === $collected());

$report(2, $match);
$t->check('manual host: no model written, no audit row', null === $model(2) && 0 === $audits(2));
$saved = (string)$pdo->query('SELECT `iSysman` FROM `inventory` WHERE `iHostID` = 2')->fetchColumn();
$t->check('manual host: the inventory itself was saved', 'Lenovo' === $saved);

$report(3, ['sysman' => 'LENOVO', 'sysversion' => 'Yoga 9i']);
$t->check('two models match: the host gets the first in the list, got ' . json_encode($model(3)), 3 === $model(3));
$t->check('two models match: one audit row', 1 === $audits(3));

$report(4, ['sysserial' => 'S-4']);
$t->check('a report with no SMBIOS strings leaves the model alone', 1 === $model(4) && 0 === $audits(4));
$report(4, ['sysman' => '', 'sysproduct' => '  ', 'sysversion' => '', 'mbproductname' => '', 'mem' => '8 GiB']);
$t->check('a report with blank SMBIOS strings leaves the model alone', 1 === $model(4) && 0 === $audits(4));

// A rule of any manufacturer reads the serial number and the asset tag (#3584).
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES '
    . "(2, NULL, 'sysserial', 'exact', 'ANY-SERIAL'), (3, NULL, 'caseasset', 'exact', 'ANY-ASSET')"
);
foreach ([10 => ['sysserial', 'any-serial', 2], 11 => ['caseasset', 'any-asset', 3]] as $id => $h) {
    $host->execute([$id, 'any-' . $id, null, 0]);
    $report($id, ['sysman' => 'Nobody', 'sysproduct' => 'X', $h[0] => $h[1]]);
    $t->check("a rule of any on $h[0] gives the model, got " . var_export($model($id), true), $h[2] === $model($id));
}

$t->finish();
