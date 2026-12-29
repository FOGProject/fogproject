<?php
/**
 * The named schema step gh3828-rule-conditions gives a hardware model rule
 * room for more conditions (#3828).
 *
 * THE RISK. The unique key is what stops the same rule twice. A step that
 * drops it and stops before it adds the new one leaves the table with none,
 * and one that adds the column with no default breaks the SQL insert of the
 * step gh3584-retire-capone.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff and the steps this one requires: the step on an empty
 * table; with rules; twice; after each interruption; where a reconcile added
 * the columns; and before and after gh3584-retire-capone.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3828-rule-conditions-db.test.php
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
    echo "SKIP schema gh3828 rule conditions: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/capone-retire-db.php';

/**
 * The step under test. The rig runs the steps before it.
 */
class RuleConditionsRig extends CaponeRetireRig
{
    const STEP = 'gh3828-rule-conditions';
}

$rig = new RuleConditionsRig('schema-named-gh3828-rule-conditions-db', 'fog_named_' . getmypid());
$pdo = $rig->pdo;
$t = $rig->t;
$t->check('the step runs after the step that converts the Capone rules', isset($rig->ran['gh3584-retire-capone']));

const OLD_KEY = 'hwrManufacturerID,hwrSource,hwrMode,hwrPattern';
const NEW_KEY = OLD_KEY . ',hwrConditionsKey';

$columns = static function () use ($pdo) {
    return $pdo->query("SHOW COLUMNS FROM `hardwareModelRules` LIKE 'hwrConditions%'")->fetchAll(\PDO::FETCH_ASSOC);
};
// The columns of the unique key hwrRule. '' when there is none.
$key = static function () use ($pdo) {
    return (string)$pdo->query(
        'SELECT GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) FROM `information_schema`.`STATISTICS` '
        . "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'hardwareModelRules' "
        . "AND `INDEX_NAME` = 'hwrRule' AND `NON_UNIQUE` = 0"
    )->fetchColumn();
};
$add = static function ($id, $maker, $pattern, $more = '') use ($pdo) {
    $pdo->exec(
        'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`'
        . ('' === $more ? '' : ', `hwrConditions`, `hwrConditionsKey`') . ')'
        . " VALUES ($id, 1, $maker, 'sysproduct', 'exact', '$pattern'" . ('' === $more ? '' : ", '$more', SHA2('$more', 256)") . ')'
    );
};
$refused = static function (callable $write) {
    try {
        $write();
    } catch (\PDOException $e) {
        return 1062 === (int)$e->errorInfo[1];
    }
    return false;
};
// The table as it is before the step, with these rules.
$reset = static function (array $rules = []) use ($pdo, $columns, $key, $add) {
    foreach (['hardwareModelImageAssoc', 'hardwareModelRules', 'hardwareModels', 'hardwareManufacturers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    if (OLD_KEY !== $key()) {
        $pdo->exec(
            'ALTER TABLE `hardwareModelRules` DROP INDEX `hwrRule`, ADD UNIQUE KEY `hwrRule` '
            . '(`hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
        );
    }
    foreach ($columns() as $column) {
        $pdo->exec("ALTER TABLE `hardwareModelRules` DROP COLUMN `$column[Field]`");
    }
    $pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
    $pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'M1')");
    foreach ($rules as $rule) {
        $add(...$rule);
    }
};
$done = static function () use ($columns, $key) {
    $has = array_column($columns(), null, 'Field');

    return ['hwrConditions', 'hwrConditionsKey'] === array_keys($has) && NEW_KEY === $key()
        && 'text' === $has['hwrConditions']['Type'] && 'YES' === $has['hwrConditions']['Null']
        && null === $has['hwrConditions']['Default']
        && 'varchar(64)' === $has['hwrConditionsKey']['Type'] && 'NO' === $has['hwrConditionsKey']['Null']
        && '' === $has['hwrConditionsKey']['Default'];
};
$state = static function () use ($columns, $key) {
    return json_encode([$columns(), $key()]);
};

// --- an empty table, twice -------------------------------------------------------
$t->check('before the step: the old key and no column, ' . $state(), [] === $columns() && OLD_KEY === $key());
foreach (['the first', 'the second'] as $run) {
    $err = $rig->runStep();
    $t->check("an empty table, $run run: both columns and the new key, " . json_encode($err) . $state(), null === $err && $done());
}
$create = (string)$pdo->query('SHOW CREATE TABLE `hardwareModelRules`')->fetch(\PDO::FETCH_NUM)[1];
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$body = static function ($sql) {
    // The columns and the keys. A server may add foreign keys, and MySQL does
    // not print the NULL default of a text column.
    $sql = trim((string)preg_replace('/\s+/', ' ', $sql));
    $sql = str_replace('text DEFAULT NULL', 'text', $sql);

    return preg_replace('/^.*?`hardwareModelRules` \(|, CONSTRAINT .*$| \) ENGINE=.*$/', '', $sql);
};
$t->check(
    'the manifest has the table that the step makes, got ' . $create,
    $body($manifest['tables']['hardwareModelRules']['create']) === $body($create)
);

// --- a table with rules, twice -----------------------------------------------------
$rules = [[1, '1', 'A'], [2, '1', 'B'], [3, 'NULL', 'A'], [4, 'NULL', 'C']];
$stored = static function () use ($pdo) {
    return $pdo->query('SELECT * FROM `hardwareModelRules` ORDER BY `hwrID`')->fetchAll(\PDO::FETCH_ASSOC);
};
$reset($rules);
$before = array_map(static function ($row) {
    return $row + ['hwrConditions' => null, 'hwrConditionsKey' => ''];
}, $stored());
foreach (['the first', 'the second'] as $run) {
    $err = $rig->runStep();
    $t->check(
        "with rules, $run run: each rule is as it was, with no other condition, " . json_encode($err),
        null === $err && $done() && 4 === count($before) && $before === $stored()
    );
}
$t->check('the same rule twice is still refused', $refused(static function () use ($add) {
    $add(5, '1', 'A');
}));
$add(5, '1', 'A', '[1]');
$add(6, '1', 'A', '[2]');
$t->check('the same first condition with other extras is allowed', 6 === count($stored()));
$t->check('and the same extras twice are refused', $refused(static function () use ($add) {
    $add(7, '1', 'A', '[1]');
}));
$whole = $stored();
$err = $rig->runStep();
$t->check('a later run keeps the conditions: ' . json_encode($err), null === $err && $done() && $whole === $stored());

// --- interrupted, and after a reconcile ---------------------------------------------
foreach ([0, 1, 2] as $only) {
    $reset($rules);
    $err = $rig->runStep(null, $only);
    $t->check(
        "stopped after $only statements: the old key still refuses a second rule, " . json_encode($err) . $state(),
        null === $err && OLD_KEY === $key() && $refused(static function () use ($add) {
            $add(5, '1', 'A');
        })
    );
    $err = $rig->runStep();
    $t->check("the next run finishes after $only statements, " . json_encode($err) . $state(), null === $err && $done());
}
$reset($rules);
$pdo->exec("ALTER TABLE `hardwareModelRules` ADD COLUMN `hwrConditionsKey` varchar(64) NOT NULL DEFAULT ''");
$pdo->exec('ALTER TABLE `hardwareModelRules` ADD COLUMN `hwrConditions` text DEFAULT NULL AFTER `hwrOrder`');
$err = $rig->runStep();
$t->check('columns that a reconcile added: only the key changes, ' . json_encode($err) . $state(), null === $err && $done());

// The two parts of the key are one statement, so no statement leaves a table
// without a unique key. MySQL and MariaDB run one ALTER TABLE whole or not.
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema-named/gh3828-rule-conditions.php');
$t->check(
    'the old key goes and the new one comes in one ALTER TABLE',
    1 === substr_count($source, 'ALTER TABLE `') && 1 === substr_count($source, "'DROP INDEX `hwrRule`, '")
        && 1 === substr_count($source, 'ADD UNIQUE KEY `hwrRule`')
);

// --- before and after the Capone conversion -------------------------------------------
$rig->images();
foreach (['after' => ['gh3584-retire-capone', null], 'before' => [null, 'gh3584-retire-capone']] as $when => $order) {
    $reset();
    $rig->seed([['Latitude 5400', 901], ['Precision 3650', 901]]);
    $err = [$rig->runStep($order[0]), $rig->runStep($order[1])];
    $got = $pdo->query(
        'SELECT `hwrPattern`, `hwrManufacturerID`, `hwrConditions`, `hwrConditionsKey` FROM `hardwareModelRules` ORDER BY `hwrPattern`'
    )->fetchAll(\PDO::FETCH_NUM);
    $t->check(
        "the step $when the Capone step: both rules, with no other condition, got " . json_encode([$err, $got]),
        [null, null] === $err && $done()
            && [['LATITUDE 5400', null, null, ''], ['PRECISION 3650', null, null, '']] === $got
    );
}

$t->finish();
