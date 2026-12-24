<?php
/**
 * The named schema step gh3584-rule-any-manufacturer lets a hardware model
 * rule name no manufacturer, and adds the serial number and the asset tag to
 * the Deploy by Hardware Model boot entry (#3584).
 *
 * THE RISK. The step must keep the rules that are stored and the foreign key.
 * It must not overwrite an entry an administrator edited, and a second run
 * must change nothing.
 *
 * WHAT THIS RUNS, on a scratch database with the steps it needs: a stored
 * rule and the foreign key exist, then the step runs twice. Then the entry is
 * edited and the step runs again.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3584-rule-any-manufacturer-db.test.php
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
    echo "SKIP schema gh3584 rule any manufacturer: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-named-gh3584-rule-any-manufacturer-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

// The shipped steps, not a fixture.
Schema::$namedFile = null;
$steps = [];
foreach (Schema::namedSteps() as $candidate) {
    $steps[$candidate['id']] = $candidate;
}
$id = 'gh3584-rule-any-manufacturer';
$t->check('the step is there', isset($steps[$id]));
if (!isset($steps[$id])) {
    $t->finish();
}
$t->check(
    'the step requires the step that writes the boot entry',
    ['gh3584-hardware-model-images'] === $steps[$id]['requires']
);

require_once __DIR__ . '/lib/schema-placeholders.php';
fogDefineSchemaPlaceholders(dirname(__DIR__) . '/packages/web/commons/schema.php');
$serverMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$pdo->exec("SET SESSION sql_mode=''");
require_once __DIR__ . '/lib/rehearsal-runner.php';
namedUseDatabase($pdo, 'fog_named_' . getmypid());
$built = (new RehearsalRunner())->run(0, FOG_SCHEMA);
$t->check(
    'the positional steps build the cutoff: ' . implode('; ', $built['errors']),
    [] === $built['errors'] && FOG_SCHEMA === $built['landed']
);
$pdo->exec('SET SESSION sql_mode=' . $pdo->quote($serverMode));

$run = static function ($name) use ($steps, $exec, $sink): ?string {
    \FOG\Db\DatabaseManager::forgetTableColumns();
    $statements = $steps[$name]['run']();
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$exec($statement, $name, $statements)) {
            return $sink->first();
        }
    }
    return null;
};
$ran = [];
$need = static function ($name) use (&$need, &$ran, $steps, $run, $t) {
    if (isset($ran[$name])) {
        return;
    }
    $ran[$name] = true;
    foreach ((array)($steps[$name]['requires'] ?? []) as $before) {
        $need($before);
    }
    $err = $run($name);
    $t->check("setup: $name runs: " . (string)$err, null === $err);
};
$need('gh2651-hardware-models');
$need('gh3584-hardware-model-images');
$pdo->exec(
    'ALTER TABLE `hardwareModelRules` ADD CONSTRAINT `fk_rule_maker` FOREIGN KEY (`hwrManufacturerID`) '
    . 'REFERENCES `hardwareManufacturers` (`hwfID`) ON DELETE RESTRICT'
);
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (5, 'Lenovo')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'T580')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (1, 7, 5, 'sysproduct', 'exact', '20L9')"
);

$alters = static function () use ($pdo): int {
    return (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_alter_table'")->fetch(\PDO::FETCH_NUM)[1];
};
$params = static function () use ($pdo): string {
    return (string)$pdo->query("SELECT `pxeParams` FROM `pxeMenu` WHERE `pxeName` = 'fog.deploymodel'")->fetchColumn();
};
$stock = $params();
$t->check(
    'setup: the entry holds the text of the earlier step, without the two lines',
    false !== strpos($stock, 'param mbproductname ') && false === strpos($stock, 'param sysserial ')
);
$others = static function () use ($pdo): array {
    return $pdo->query("SELECT `pxeID`, `pxeParams` FROM `pxeMenu` WHERE `pxeName` <> 'fog.deploymodel'")
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$otherRows = $others();

$err = $run($id);
$t->check('the step runs: ' . (string)$err, null === $err);
$column = $pdo->query(
    'SELECT `IS_NULLABLE`, `COLUMN_DEFAULT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() '
    . "AND `TABLE_NAME` = 'hardwareModelRules' AND `COLUMN_NAME` = 'hwrManufacturerID'"
)->fetch(\PDO::FETCH_NUM);
$t->check(
    'the manufacturer of a rule may be NULL',
    'YES' === $column[0] && (null === $column[1] || 'NULL' === $column[1])
);
$manifest = (require dirname(__DIR__) . '/packages/web/commons/schema-expected.php')['tables']['hardwareModelRules'];
$t->check(
    'the manifest declares the same column, in columns and in create',
    'int(11) DEFAULT NULL' === $manifest['columns']['hwrManufacturerID']
    && false !== strpos($manifest['create'], '`hwrManufacturerID` int(11) DEFAULT NULL,')
);
$t->check(
    'the stored rule keeps its manufacturer',
    5 === (int)$pdo->query('SELECT `hwrManufacturerID` FROM `hardwareModelRules` WHERE `hwrID` = 1')->fetchColumn()
);
$refused = '';
try {
    $pdo->exec('DELETE FROM `hardwareManufacturers` WHERE `hwfID` = 5');
} catch (\PDOException $e) {
    $refused = (string)$e->errorInfo[1];
}
$t->check("the foreign key still refuses the delete, got '$refused'", '1451' === $refused);
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (7, NULL, 'sysserial', 'exact', 'S1')"
);
$t->check(
    'a rule with no manufacturer is stored as NULL',
    1 === (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelRules` WHERE `hwrManufacturerID` IS NULL')->fetchColumn()
);
$after = $params();
$t->check(
    'the entry posts the two strings, and nothing else changed',
    $stock === str_replace("param sysserial \${serial}\nparam caseasset \${asset}\n", '', $after)
    && $stock !== $after
    && strpos($after, 'param caseasset ') < strpos($after, 'isset ${netX/mac}')
);
$t->check('no other entry changed', $otherRows === $others());

$before = $alters();
$err = $run($id);
$t->check('a second run succeeds: ' . (string)$err, null === $err);
$t->check('a second run issues no ALTER', $before === $alters());
$t->check('a second run changes nothing in the entry', $after === $params());

// Letter case is an edit too.
foreach ([$stock . "\nparam mine 1", str_replace('param arch', 'PARAM arch', $stock)] as $edited) {
    $pdo->prepare("UPDATE `pxeMenu` SET `pxeParams` = ? WHERE `pxeName` = 'fog.deploymodel'")->execute([$edited]);
    $err = $run($id);
    $t->check('the step runs on an edited entry: ' . (string)$err, null === $err);
    $t->check('an edited entry stays as it is', $edited === $params());
}

$t->finish();
