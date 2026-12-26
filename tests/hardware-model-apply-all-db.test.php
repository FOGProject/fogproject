<?php
/**
 * HardwareModelAssignment::applyAll() is "Apply rules now" (#2651, ADR 0056
 * D7), through the real code against a real scratch database.
 *
 * THE RISK. Apply rules now writes the model of many hosts at once. Without
 * the guards:
 *  - it reaches a host outside the caller's host scope;
 *  - it overwrites a host a person chose a model for (Manual 1);
 *  - it counts a changed host as unchanged, or one that no rule matches as
 *    unchanged, so the administrator reads the wrong result;
 *  - one change writes no audit row, or two;
 *  - a catalog with no rule writes something.
 *
 * The catalog: manufacturer LENOVO; model 1 (T580) by an exact sysversion
 * rule; models 3 and 2 by two contains rules that both match "Yoga 9i". The
 * rule of model 3 has the higher id and is the first in the list (#3829).
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-apply-all-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model apply all db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Util\HardwareModelAssignment;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('hardware-model-apply-all');
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580'), (2, 'Yoga A'), (3, 'Yoga B')");
$host = $pdo->prepare(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostHardwareModelManual`) VALUES (?, ?, ?, ?)'
);
$inv = $pdo->prepare(
    'INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`, `iSysversion`, `iMbproductname`) VALUES (?, ?, ?, ?, ?)'
);
$t580 = ['Lenovo', '20L9', 'ThinkPad T580', ''];
$yoga = ['LENOVO', '82BG', 'Yoga 9i', ''];
// id => [name, model, manual, inventory or null]
foreach ([
    1 => ['auto-match', null, 0, $t580],
    2 => ['manual-match', null, 1, $t580],
    3 => ['auto-same', 1, 0, $t580],
    4 => ['auto-two-match', null, 0, $yoga],
    5 => ['auto-nomatch', null, 0, ['Dell Inc.', 'OptiPlex', '7090', '']],
    6 => ['out-of-scope', null, 0, $t580],
    7 => ['no-inventory', null, 0, null],
    8 => ['auto-other-model', 1, 0, $yoga],
    9 => ['auto-loses-model', 1, 0, ['LENOVO', '1', 'Legion', '']],
] as $id => $h) {
    $host->execute([$id, $h[0], $h[1], $h[2]]);
    if (null !== $h[3]) {
        $inv->execute([$id, $h[3][0], $h[3][1], $h[3][2], $h[3][3]]);
    }
}
$state = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` WHERE `hostID` = ?');
    $q->execute([$id]);
    $r = $q->fetch(\PDO::FETCH_NUM);

    return [null === $r[0] ? null : (int)$r[0], (int)$r[1]];
};
$audits = static function ($id) use ($pdo) {
    $q = $pdo->prepare("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'host.hardwaremodel' AND `alSubjectID` = ?");
    $q->execute([$id]);

    return (int)$q->fetchColumn();
};

// --- an empty catalog: every host is no match, nothing is written --------------
$counts = HardwareModelAssignment::applyAll(null, 'ui-test');
$t->check(
    'no rule: every automatic host with an inventory is no match, got ' . json_encode($counts),
    ['changed' => 0, 'unchanged' => 0, HardwareModelAssignment::NOMATCH => 7] === $counts
);
$t->check(
    'no rule: no host changed, no audit row',
    [null, 0] === $state(1) && [1, 0] === $state(3) && [1, 0] === $state(8) && [1, 0] === $state(9)
        && 0 === (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'host.hardwaremodel'")->fetchColumn()
);

$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`, `hwrOrder`) VALUES '
    . "(1, 1, 'sysversion', 'exact', 'THINKPAD T580', 1), "
    . "(2, 1, 'sysversion', 'contains', 'YOGA', 3), "
    . "(3, 1, 'sysversion', 'contains', 'YOGA 9', 2)"
);

// --- an empty scope list reaches nobody ---------------------------------------
$counts = HardwareModelAssignment::applyAll([], 'ui-test');
$t->check(
    'an empty scope list: nothing is counted and nothing written, got ' . json_encode($counts),
    ['changed' => 0, 'unchanged' => 0, HardwareModelAssignment::NOMATCH => 0] === $counts
        && [null, 0] === $state(1)
);

// --- the scope list is honored; manual hosts are never read -------------------
$counts = HardwareModelAssignment::applyAll([1, 2, 3, 4, 5, 7, 8, 9], 'ui-test');
$t->check(
    'the counts: 4 changed (1 gets T580, 4 and 8 get Yoga B, 9 loses its model), 1 unchanged, 1 no match, got '
        . json_encode($counts),
    ['changed' => 4, 'unchanged' => 1, HardwareModelAssignment::NOMATCH => 1] === $counts
);
$t->check('an automatic matching host gets the model, got ' . json_encode($state(1)), [1, 0] === $state(1));
$t->check('a manual host is untouched, got ' . json_encode($state(2)), [null, 1] === $state(2));
$t->check('a host that matched its own model is unchanged', [1, 0] === $state(3));
$t->check('a host that two models match gets the first in the list, got ' . json_encode($state(4)), [3, 0] === $state(4));
$t->check('a host with no match stays without a model', [null, 0] === $state(5));
$t->check('a host outside the scope list is untouched, got ' . json_encode($state(6)), [null, 0] === $state(6));
$t->check('a host with no inventory row is untouched', [null, 0] === $state(7));
$t->check('so does one that had another model, got ' . json_encode($state(8)), [3, 0] === $state(8));
$t->check('a host that no rule matches any more loses its model, got ' . json_encode($state(9)), [null, 0] === $state(9));

// --- one audit row per change, with the caller's auth source ------------------
$t->check('host 1: exactly one audit row', 1 === $audits(1));
foreach ([4, 8, 9] as $id) {
    $t->check("host $id: exactly one audit row", 1 === $audits($id));
}
foreach ([2, 3, 5, 6, 7] as $id) {
    $t->check("host $id: no audit row", 0 === $audits($id));
}
$source = (string)$pdo->query("SELECT `alAuthSource` FROM `auditLog` WHERE `alType` = 'host.hardwaremodel' AND `alSubjectID` = 1")->fetchColumn();
$t->check('the audit row carries the source the caller passed, got ' . $source, 'ui-test' === $source);

// --- a second run is a no-op; no scope means every host -----------------------
$counts = HardwareModelAssignment::applyAll(null, 'ui-test');
$t->check(
    'a second run with no scope: host 6 changes, the rest is stable, got ' . json_encode($counts),
    ['changed' => 1, 'unchanged' => 4, HardwareModelAssignment::NOMATCH => 2] === $counts
        && [1, 0] === $state(6)
);
$t->check('the second run wrote one more audit row only', 1 === $audits(6) && 1 === $audits(1) && 1 === $audits(8));

// --- a rule of any manufacturer, on the serial number and the asset tag (#3584) -
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES '
    . "(2, NULL, 'sysserial', 'exact', 'SER-5'), (3, NULL, 'caseasset', 'exact', 'TAG-7'), "
    . "(3, NULL, 'sysproduct', 'exact', '20L9')"
);
$pdo->exec("UPDATE `inventory` SET `iSysserial` = 'ser-5' WHERE `iHostID` = 5");
$pdo->exec("INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`, `iCaseasset`) VALUES (7, 'HP', 'X', 'tag-7')");
$counts = HardwareModelAssignment::applyAll([1, 5, 7], 'ui-test');
$t->check('a Dell gets the model of a rule of any on its serial number, got ' . json_encode($state(5)), [2, 0] === $state(5));
$t->check('an unknown manufacturer gets the model of a rule of any on its asset tag, got ' . json_encode($state(7)), [3, 0] === $state(7));
$t->check('a host that its own manufacturer matches keeps its model, got ' . json_encode($state(1)), [1, 0] === $state(1));

// --- an empty read: only a serial number or an asset tag (#3584) --------------
// The manufacturer and the model strings are blank. A host that has a model
// keeps it, whatever the rules of any manufacturer say. A host with none gets
// the first that matches. The rules have no number here, so hwrID is the order.
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES '
    . "(2, NULL, 'sysserial', 'exact', 'TWO'), (3, NULL, 'sysserial', 'prefix', 'TWO')"
);
// label => [model before, serial number, model after, audit rows]
$empty = [
    'an assigned host with two matches' => [1, 'TWO', 1, 0],
    'an assigned host with one match' => [1, 'SER-5', 1, 0],
    'a host with no model and one match' => [null, 'SER-5', 2, 1],
    'a host with no model and two matches' => [null, 'TWO', 2, 1],
    'a host with no model and no match' => [null, 'X-9', null, 0],
];
$ids = ['forHost' => [], 'applyAll' => []];
$next = 20;
foreach ($empty as $label => $case) {
    foreach (array_keys($ids) as $way) {
        $host->execute([$next, 'empty-' . $next, $case[0], 0]);
        $ids[$way][$label] = $next++;
    }
    $inv->execute([$ids['applyAll'][$label], '', ' ', '', '']);
    $pdo->prepare('UPDATE `inventory` SET `iSysserial` = ? WHERE `iHostID` = ?')->execute([$case[1], $ids['applyAll'][$label]]);
    HardwareModelAssignment::forHost($ids['forHost'][$label], ['sysproduct' => ' ', 'sysserial' => $case[1]], 'fos');
}
$counts = HardwareModelAssignment::applyAll($ids['applyAll'], 'ui-test');
foreach ($empty as $label => $case) {
    foreach ($ids as $way => $of) {
        $id = $of[$label];
        $t->check(
            "$way, an empty read: $label, got " . json_encode($state($id)) . ' and ' . $audits($id) . ' audit rows',
            [$case[2], 0] === $state($id) && $case[3] === $audits($id)
        );
    }
}
$t->check(
    'the counts of an empty read: 2 changed, 2 unchanged, 1 no match, got ' . json_encode($counts),
    ['changed' => 2, 'unchanged' => 2, HardwareModelAssignment::NOMATCH => 1] === $counts
);

$t->finish();
