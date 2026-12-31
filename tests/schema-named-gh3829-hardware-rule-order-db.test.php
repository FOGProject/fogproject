<?php
/**
 * The named schema step gh3829-hardware-rule-order gives the hardware model
 * rules an order, the one that FOG used before (#3829).
 *
 * THE RISK. After the step the first rule that matches wins. A step that
 * numbers the rules in another order gives machines another model on the
 * upgrade, and with it another firmware policy and other images. A step that
 * numbers them again on a second run undoes the order a user made.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff and the steps this one requires: the step on an empty
 * table; with rules, for 30 machines whose model before the upgrade is
 * written down here; twice; after an interruption; and after the step
 * gh3584-retire-capone converted a rule.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3829-hardware-rule-order-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema gh3829 hardware rule order: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/capone-retire-db.php';

use FOG\Util\HardwareModelAssignment;
use FOG\Util\HardwareModelMatcher;

/**
 * The step under test. The rig runs the steps before it.
 */
class RuleOrderRig extends CaponeRetireRig
{
    const STEP = 'gh3829-hardware-rule-order';
}

$rig = new RuleOrderRig('schema-named-gh3829-hardware-rule-order-db', 'fog_named_' . getmypid());
$pdo = $rig->pdo;
$t = $rig->t;
$t->check('the step runs after the step that converts the Capone rules', isset($rig->ran['gh3584-retire-capone']));

$column = static function () use ($pdo) {
    return $pdo->query("SHOW COLUMNS FROM `hardwareModelRules` LIKE 'hwrOrder'")->fetch(\PDO::FETCH_ASSOC);
};
// The table as it is before the step, with no rule.
$reset = static function () use ($pdo, $column) {
    if ($column()) {
        $pdo->exec('ALTER TABLE `hardwareModelRules` DROP COLUMN `hwrOrder`');
    }
    foreach (['hardwareModelRules', 'hardwareModels', 'hardwareManufacturerAliases', 'hardwareManufacturers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
};
// The rule ids by number. A rule with no number is not in it.
$numbers = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `hwrOrder`, `hwrID` FROM `hardwareModelRules` WHERE `hwrOrder` IS NOT NULL ORDER BY `hwrOrder`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};

// --- an empty table, twice -------------------------------------------------------
$t->check('before the step there is no column', false === $column());
foreach (['the first', 'the second'] as $run) {
    $err = $rig->runStep();
    $made = (array)$column();
    $t->check(
        "an empty table, $run run: a nullable int with no default, " . json_encode([$err, $made]),
        null === $err && 0 === strpos((string)$made['Type'], 'int') && 'YES' === $made['Null'] && null === $made['Default']
    );
}

// The catalog reads the columns of a later step.
$err = $rig->runStep('gh3828-rule-conditions');
$t->check('setup: the later step gh3828-rule-conditions runs: ' . (string)$err, null === $err);

// --- the catalog -----------------------------------------------------------------
$seed = static function () use ($pdo, $reset) {
    $reset();
    $pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO'), (2, 'DELL INC.'), (3, 'HP')");
    $pdo->exec("INSERT INTO `hardwareManufacturerAliases` (`hwaManufacturerID`, `hwaAlias`) VALUES (1, 'LENOVO GROUP')");
    for ($id = 1; $id <= 9; $id++) {
        $pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES ($id, 'Model $id')");
    }
    $rule = $pdo->prepare(
        'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
        . ' VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach (
        [
            1 => [9, null, 'sysproduct', 'contains', 'BOOK'],
            2 => [8, null, 'sysproduct', 'exact', 'PRODESK 400'],
            3 => [2, 1, 'sysversion', 'prefix', 'THINKPAD T'],
            4 => [1, 1, 'sysversion', 'exact', 'THINKPAD T580'],
            5 => [3, 2, 'sysproduct', 'prefix', 'LATITUDE'],
            6 => [4, 2, 'sysproduct', 'exact', 'LATITUDE 5400'],
            7 => [5, 3, 'sysproduct', 'contains', 'ELITEBOOK'],
            8 => [6, 3, 'mbproductname', 'suffix', '8AB8'],
            9 => [7, null, 'caseasset', 'prefix', 'LAB-'],
            10 => [1, null, 'sysserial', 'exact', 'SER-1'],
            11 => [5, 1, 'sysversion', 'contains', 'YOGA'],
            12 => [6, 1, 'sysversion', 'contains', 'YOGA 9'],
            13 => [2, 2, 'sysversion', 'exact', 'TWIN'],
            14 => [3, 2, 'mbproductname', 'exact', 'TWIN'],
            15 => [7, null, 'sysproduct', 'contains', 'NOTE'],
            16 => [4, null, 'sysproduct', 'exact', 'TWO EXACT'],
            17 => [5, null, 'sysversion', 'exact', 'TWO EXACT']
        ] as $id => $values
    ) {
        $rule->execute(array_merge([$id], $values));
    }
};
// Manufacturer, product, version, board, serial, asset tag; then the model
// that the matcher before #3829 gave (null for none), and why.
$machines = [
    [['LENOVO', '', 'ThinkPad T580'], 1, 'matched'],
    [['LENOVO', '', 'ThinkPad T490'], 2, 'matched'],
    [['Lenovo Group', '', 'THINKPAD  T580'], 1, 'matched'],
    [['LENOVO', '', 'ThinkPad T580', '', '', 'LAB-1'], 1, 'matched'],
    [['LENOVO', '', 'X1', '', '', 'lab-2'], 7, 'matched'],
    [['LENOVO', '', 'Yoga 9i'], null, 'ambiguous'],
    [['LENOVO', '', 'Yoga 7'], 5, 'matched'],
    [['LENOVO', 'ThinkBook 14', 'X1'], 9, 'matched'],
    [['LENOVO', '', 'X1', '', 'SER-1'], 1, 'matched'],
    [['LENOVO', '', 'X1', '', 'SER-1', 'LAB-3'], 1, 'matched'],
    [['Dell Inc.', 'Latitude 5400'], 4, 'matched'],
    [['Dell Inc.', 'Latitude 7400'], 3, 'matched'],
    [['Dell Inc.', 'Latitude 5400', 'TWIN'], null, 'ambiguous'],
    [['Dell Inc.', '', 'Twin', 'Twin'], null, 'ambiguous'],
    [['Dell Inc.', '', 'Twin'], 2, 'matched'],
    [['Dell Inc.', 'OptiPlex 7090'], null, 'no-rule'],
    [['Dell Inc.', 'XPS Notebook'], null, 'ambiguous'],
    [['HP', 'HP EliteBook 840'], 5, 'matched'],
    [['HP', 'ProDesk 400'], 8, 'matched'],
    [['HP', 'ProDesk 400', '', '8AB8'], 6, 'matched'],
    [['HP', 'EliteBook 840', '', 'X 8AB8'], null, 'ambiguous'],
    [['HP', 'ProBook 450'], 9, 'matched'],
    [['Acme', 'ProDesk 400'], 8, 'matched'],
    [['Acme', 'ChromeBook'], 9, 'matched'],
    [['Acme', 'Tower'], null, 'no-manufacturer'],
    [['Acme', 'Two Exact', 'Two Exact'], null, 'ambiguous'],
    [['', ''], null, 'blank'],
    [['', '', '', '', 'SER-1'], 1, 'matched'],
    [['', '', '', '', '', 'LAB-9'], 7, 'matched'],
    [['Acme', 'Notepad'], 7, 'matched']
];
$match = static function (array $machine) {
    return HardwareModelMatcher::match(
        $machine[0],
        [
            'sysproduct' => $machine[1],
            'sysversion' => $machine[2] ?? '',
            'mbproductname' => $machine[3] ?? '',
            'sysserial' => $machine[4] ?? '',
            'caseasset' => $machine[5] ?? ''
        ],
        HardwareModelAssignment::catalog()
    );
};

$seed();
$err = $rig->runStep();
$t->check('the step runs with rules: ' . (string)$err, null === $err);
// A named manufacturer first; in each group Equals first; then the id.
$ranked = array_combine(range(1, 17), [4, 6, 13, 14, 3, 5, 7, 8, 11, 12, 2, 10, 16, 17, 1, 9, 15]);
$t->check('it numbers them in the order FOG ranked them, got ' . json_encode($numbers()), $ranked === array_map('intval', $numbers()));
// What the two models that tied give now: the first of them.
$first = [5 => 5, 12 => 4, 13 => 2, 16 => 9, 20 => 5, 25 => 4];
foreach ($machines as $i => list($machine, $model, $reason)) {
    $now = $match($machine);
    $want = 'ambiguous' === $reason
        ? ['modelID' => $first[$i], 'reason' => 'matched']
        : ['modelID' => $model, 'reason' => $reason];
    $t->check(
        'machine ' . ($i + 1) . ' ' . json_encode($machine) . ' had ' . json_encode($model) . " ($reason), has " . json_encode($now),
        $want === $now
    );
}

// --- twice -----------------------------------------------------------------------
$pdo->exec('UPDATE `hardwareModelRules` SET `hwrOrder` = 18 - `hwrOrder`');
$byUser = $numbers();
$err = $rig->runStep();
$t->check('a second run keeps the order a user made: ' . (string)$err, null === $err && $byUser === $numbers());
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (18, 9, 3, 'sysproduct', 'exact', 'BY SQL')"
);
$err = $rig->runStep();
$rules = HardwareModelAssignment::catalog()['rules'];
$t->check(
    'a rule that SQL adds later has no number, and is the last: ' . (string)$err,
    null === $err && $byUser === $numbers() && 'BY SQL' === end($rules)['pattern']
);

// --- the column is there and no rule has a number ----------------------------------
// The step stopped after the ALTER, or the reconcile of a 1.5 upgrade added
// the column.
$seed();
$err = $rig->runStep(null, 1);
$t->check('stopped after the column: no rule has a number: ' . (string)$err, null === $err && [] === $numbers());
$err = $rig->runStep();
$t->check('the next run numbers the rules: ' . (string)$err, null === $err && $ranked === array_map('intval', $numbers()));

// --- after the Capone conversion ---------------------------------------------------
$rig->images();
$reset();
$rig->seed([['Latitude 5400', 901], ['Precision 3650', 901]]);
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (2, 'DELL INC.')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (3, 'Latitude')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (100, 3, NULL, 'sysproduct', 'prefix', 'PRECISION'), (101, 3, 2, 'sysproduct', 'prefix', 'LATITUDE')"
);
$err = [$rig->runStep('gh3584-retire-capone'), $rig->runStep()];
$order = $pdo->query('SELECT `hwrPattern` FROM `hardwareModelRules` ORDER BY `hwrOrder`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'after the Capone step: its Equals rules are below the named rule and above the wildcard of any, got ' . json_encode([$err, $order]),
    [null, null] === $err && ['LATITUDE', 'LATITUDE 5400', 'PRECISION 3650', 'PRECISION'] === $order && 4 === count($numbers())
);
$name = static function (array $machine) use ($match) {
    return HardwareModelAssignment::catalog()['models'][$match($machine)['modelID']] ?? null;
};
$t->check(
    'a Dell keeps the model of its own rule, another maker gets the Capone model',
    ['Latitude', 'Latitude 5400', 'Precision 3650']
    === [$name(['Dell Inc.', 'Latitude 5400']), $name(['Acme', 'Latitude 5400']), $name(['Dell Inc.', 'Precision 3650'])]
);

$t->finish();
