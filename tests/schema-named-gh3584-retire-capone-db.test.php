<?php
/**
 * The named schema step gh3584-retire-capone converts the rules of the
 * retired capone plugin to hardware models, then removes what the plugin left
 * (#3584).
 *
 * THE RISK. The plugin's foreign keys are RESTRICT. With the plugin retired
 * there is no page to remove a rule, so a leftover rule blocks the delete of
 * its image for good. And the step must not delete a rule, or a setting whose
 * name only starts like one of the plugin's. A conversion that fails halfway
 * must not lose the settings it reads. A conversion of a plugin that is
 * turned off would turn on deploys with no login.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff and the steps this one requires: the step on a server
 * that never had the plugin, then on one with the capone table, both foreign
 * keys, one rule, the menu row, the three settings and an active plugins row,
 * and then a second run. After that, one run for each case of the conversion,
 * most on the 1.5 shape of the table (MyISAM, no foreign key, 0 for no image).
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3584-retire-capone-db.test.php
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
    echo "SKIP schema gh3584 retire capone: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-named-gh3584-retire-capone-db');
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
$step = $steps['gh3584-retire-capone'] ?? null;
$t->check('the step gh3584-retire-capone is there', null !== $step);
if (null === $step) {
    $t->finish();
}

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

$runStep = static function (?array $other = null) use ($pdo, $step, $exec, $sink, $serverMode): ?string {
    $step = $other ?? $step;
    // The step runs in the server's own mode, as the updater runs it.
    $pdo->exec('SET SESSION sql_mode=' . $pdo->quote($serverMode));
    \FOG\Db\DatabaseManager::forgetTableColumns();
    $statements = $step['run']();
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$exec($statement, $step['id'], $statements)) {
            return $sink->first();
        }
    }
    return null;
};
$count = static function (string $from) use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM $from")->fetchColumn();
};

// The steps it requires, and theirs, in order.
$ran = [];
$need = static function (string $id) use (&$need, &$ran, $steps, $runStep, $t) {
    foreach ($steps[$id]['requires'] as $before) {
        if (!isset($ran[$before])) {
            $need($before);
            $ran[$before] = true;
            $err = $runStep($steps[$before]);
            $t->check("setup: $before runs: " . (string)$err, null === $err);
        }
    }
};
$need('gh3584-retire-capone');
$t->check('the step requires the step that allows any manufacturer', isset($ran['gh3584-rule-any-manufacturer']));

$audits = "`auditLog` WHERE `alType` = 'schema.capone.convert'";
$err = $runStep();
$t->check('the step runs on a server without the plugin: ' . (string)$err, null === $err);
$t->check('and it reports nothing there', 0 === $count($audits));

// What an installed capone leaves. One foreign key has a name of its own,
// so the step cannot find it by name.
$pdo->exec("SET SESSION sql_mode=''");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (900, 'capone test os')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`) VALUES (900, 'caponetest', 900, 1, 1)");
$imageIdType = (string)$pdo->query("SHOW COLUMNS FROM `images` LIKE 'imageID'")->fetch(\PDO::FETCH_ASSOC)['Type'];
$osIdType = (string)$pdo->query("SHOW COLUMNS FROM `os` LIKE 'osID'")->fetch(\PDO::FETCH_ASSOC)['Type'];
$pdo->exec(
    'CREATE TABLE `capone` (`cID` int NOT NULL AUTO_INCREMENT, '
    . "`cImageID` $imageIdType NULL DEFAULT NULL, `cOSID` $osIdType NULL DEFAULT NULL, "
    . "`cKey` varchar(255) NOT NULL DEFAULT '', PRIMARY KEY (`cID`), "
    . 'CONSTRAINT `fk_capone_cImageID` FOREIGN KEY (`cImageID`) REFERENCES `images` (`imageID`) ON DELETE RESTRICT, '
    . 'CONSTRAINT `capone_hand_named` FOREIGN KEY (`cOSID`) REFERENCES `os` (`osID`) ON DELETE RESTRICT'
    . ') ENGINE=InnoDB'
);
$pdo->exec("INSERT INTO `capone` (`cImageID`, `cOSID`, `cKey`) VALUES (900, 900, 'Latitude 5400')");
$pdo->exec("INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`) VALUES ('fog.capone', 'Capone Deploy')");
foreach (['DMI', 'REGEX', 'SHUTDOWN', 'DMI_EXTRA'] as $suffix) {
    $pdo->exec(
        'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
        . " VALUES ('FOG_PLUGIN_CAPONE_$suffix', 'd', 'v', 'Plugin: Capone')"
    );
}
$pdo->exec("INSERT INTO `plugins` (`pName`, `pState`, `pInstalled`) VALUES ('Capone', '1', '1')");
$menuRows = $count('`pxeMenu`');
$roleID = (int)$pdo->query('SELECT MIN(`rID`) FROM `roles`')->fetchColumn();
foreach (['capone.view', 'capone.*', 'caponeother.view'] as $grant) {
    $pdo->exec("INSERT IGNORE INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES ($roleID, '$grant')");
}

$refused = false;
try {
    $pdo->exec('DELETE FROM `images` WHERE `imageID` = 900');
} catch (\PDOException $e) {
    $refused = true;
}
$t->check('before the step the rule blocks the delete of its image (control)', $refused);

$err = $runStep();
$t->check('the step runs: ' . (string)$err, null === $err);
$t->check(
    'the capone table has no foreign key',
    0 === $count(
        'information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE()'
        . " AND TABLE_NAME = 'capone' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )
);
$t->check(
    'the menu row is gone, and no other menu row',
    0 === $count("`pxeMenu` WHERE `pxeName` = 'fog.capone'")
    && $menuRows - 1 === $count('`pxeMenu`')
);
$t->check(
    'the three settings are gone, and one that only starts alike stays',
    ['FOG_PLUGIN_CAPONE_DMI_EXTRA'] === $pdo->query(
        "SELECT `settingKey` FROM `globalSettings` WHERE `settingKey` LIKE 'FOG\\_PLUGIN\\_CAPONE%'"
    )->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check(
    'the role grants are gone, and a node that only starts alike keeps its own',
    ['caponeother.view'] === $pdo->query(
        "SELECT DISTINCT `rpName` FROM `rolePermissions` WHERE `rpName` LIKE 'capone%'"
    )->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check('the plugins row is gone', 0 === $count("`plugins` WHERE LOWER(`pName`) = 'capone'"));
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 900');
$t->check('the image can be deleted', 0 === $count('`images` WHERE `imageID` = 900'));
$t->check(
    'the rule row remains',
    1 === $count("`capone` WHERE `cImageID` = 900 AND `cKey` = 'Latitude 5400'")
);

$err = $runStep();
$t->check('a second run succeeds: ' . (string)$err, null === $err);
$t->check('a second run keeps the rule row', 1 === $count('`capone`'));
$t->check('a second run writes no second report', 1 === $count($audits));

// ---------------------------------------------------------------------------
// The conversion. Each case starts with no model and a new capone table.
// ---------------------------------------------------------------------------
// The step logs each line of its report. The checks read the audit row.
ini_set('error_log', '/dev/null');
$pdo->exec("SET SESSION sql_mode=''");
foreach ([901 => 1, 902 => 1, 903 => 0] as $id => $enabled) {
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`)'
        . " VALUES ($id, 'capone$id', 900, 1, 1, $enabled)"
    );
}
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (900, 'caponehost')");
$pdo->exec("INSERT INTO `inventory` (`iHostID`, `iSysproduct`) VALUES (900, 'Latitude 5400')");
$hosts = static function () use ($pdo): string {
    return serialize($pdo->query('SELECT * FROM `hosts`')->fetchAll(\PDO::FETCH_ASSOC));
};
$hostsBefore = $hosts();

/**
 * What an installed capone leaves, with these rules.
 *
 * @param array  $rules    each [key, image id]
 * @param string $dmi      the DMI field
 * @param array  $plugin   pInstalled and pState
 * @param string $shutdown the shutdown setting
 */
$seed = static function (
    array $rules,
    string $dmi = 'system-product-name',
    array $plugin = ['1', '1'],
    string $shutdown = '0'
) use ($pdo) {
    $pdo->exec("SET SESSION sql_mode=''");
    foreach (['hardwareModelImageAssoc', 'hardwareModelRules', 'hardwareModels', 'hardwareManufacturerAliases', 'hardwareManufacturers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("DELETE FROM `auditLog` WHERE `alType` = 'schema.capone.convert'");
    $pdo->exec("DELETE FROM `plugins` WHERE `pName` = 'capone'");
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` LIKE 'FOG\\_PLUGIN\\_CAPONE%'");
    $pdo->exec('DROP TABLE IF EXISTS `capone`');
    // The 1.5 table.
    $pdo->exec(
        'CREATE TABLE `capone` (`cID` int NOT NULL AUTO_INCREMENT, `cImageID` int NOT NULL, '
        . '`cOSID` int NOT NULL, `cKey` varchar(255) NOT NULL, PRIMARY KEY (`cID`)) ENGINE=MyISAM DEFAULT CHARSET=utf8'
    );
    $add = $pdo->prepare('INSERT INTO `capone` (`cKey`, `cImageID`, `cOSID`) VALUES (?, ?, 0)');
    foreach ($rules as $rule) {
        $add->execute($rule);
    }
    $add = $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
        . " VALUES (?, 'd', ?, 'Plugin: Capone')"
    );
    $add->execute(['FOG_PLUGIN_CAPONE_DMI', $dmi]);
    $add->execute(['FOG_PLUGIN_CAPONE_SHUTDOWN', $shutdown]);
    $pdo->prepare("INSERT INTO `plugins` (`pName`, `pInstalled`, `pState`) VALUES ('capone', ?, ?)")->execute($plugin);
};
// Every model as name => [rules, image ids].
$models = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT `hwmID`, `hwmName` FROM `hardwareModels` ORDER BY `hwmID`')->fetchAll(\PDO::FETCH_NUM) as $row) {
        $rules = $pdo->query(
            "SELECT CONCAT_WS('|', IFNULL(`hwrManufacturerID`, 'any'), `hwrSource`, `hwrMode`, `hwrPattern`)"
            . ' FROM `hardwareModelRules` WHERE `hwrModelID` = ' . (int)$row[0]
        )->fetchAll(\PDO::FETCH_COLUMN);
        $images = $pdo->query(
            'SELECT `hmiaImageID` FROM `hardwareModelImageAssoc` WHERE `hmiaModelID` = ' . (int)$row[0] . ' ORDER BY `hmiaImageID`'
        )->fetchAll(\PDO::FETCH_COLUMN);
        $out[$row[1]] = [$rules, array_map('intval', $images)];
    }
    return $out;
};
$report = static function () use ($pdo): array {
    $rows = $pdo->query(
        'SELECT `alText`, `alOutcome`, `alAffectedCount` FROM `auditLog`'
        . " WHERE `alType` = 'schema.capone.convert'"
    )->fetchAll(\PDO::FETCH_NUM);
    return 1 === count($rows) ? $rows[0] : ['no single report', count($rows), 0];
};
$says = static function (string ...$parts) use ($report): bool {
    foreach ($parts as $part) {
        if (false === strpos($report()[0], $part)) {
            return false;
        }
    }
    return true;
};
$leftovers = static function () use ($count): array {
    return [
        $count("`plugins` WHERE `pName` = 'capone'"),
        $count("`globalSettings` WHERE `settingKey` LIKE 'FOG\\_PLUGIN\\_CAPONE%'")
    ];
};

// The five DMI fields. An unregistered machine with the value and a
// manufacturer FOG does not know gets the converted model.
foreach ([
    'system-product-name' => 'sysproduct',
    'system-version' => 'sysversion',
    'baseboard-product-name' => 'mbproductname',
    'system-serial-number' => 'sysserial',
    'chassis-asset-tag' => 'caseasset'
] as $dmi => $source) {
    $seed([['Latitude 5400', 901]], $dmi);
    $err = $runStep();
    $t->check(
        "$dmi converts to one exact $source rule of any manufacturer: " . (string)$err,
        null === $err && ['Latitude 5400' => [["any|$source|exact|LATITUDE 5400"], [901]]] === $models()
    );
    $found = \FOG\Util\HardwareModelMatcher::match(
        'A Maker Nobody Entered',
        [$source => 'latitude  5400 '],
        \FOG\Util\HardwareModelAssignment::catalog()
    );
    $t->check(
        "$dmi: the matcher gives the converted model",
        'matched' === $found['reason']
        && $count("`hardwareModels` WHERE `hwmName` = 'Latitude 5400' AND `hwmID` = " . (int)$found['modelID']) === 1
    );
}
$t->check(
    'the report says that every rule converted',
    ['1 of 1 Capone rule(s) converted to 1 hardware model(s).', 'allowed', 1]
    === [$report()[0], $report()[1], (int)$report()[2]]
);
$t->check('what the plugin left is gone after a conversion', [0, 0] === $leftovers());
$t->check('the capone rows stay after a conversion', 1 === $count('`capone`'));
$t->check(
    'the model says where it came from',
    1 === $count("`hardwareModels` WHERE `hwmDescription` LIKE '%Capone rule%' AND `hwmCreatedBy` = '(system)'")
);

// Keys that are one key, two images, a disabled image, an entity, digits.
$seed([
    [' OptiPlex  7010', 901], ['OPTIPLEX 7010 ', 902], ['optiplex 7010', 901],
    ['A &amp; B', 903], ['5400', 901]
]);
$err = $runStep();
$t->check(
    'keys that differ in case or spaces are one model with each image once: ' . (string)$err,
    [
        'OptiPlex  7010' => [['any|sysproduct|exact|OPTIPLEX 7010'], [901, 902]],
        'A & B' => [['any|sysproduct|exact|A & B'], [903]],
        '5400' => [['any|sysproduct|exact|5400'], [901]]
    ] === $models()
);
$t->check('the counts are of rules and of models', $says('5 of 5 Capone rule(s) converted to 3 '));

// Rules that cannot convert.
$long = str_repeat('x', 251);
$seed([
    ['  ', 901], [$long, 901], ['No Image', 0], ['Gone Image', 999],
    ['Half', 0], ['Half', 902], ['Smile &#x1F600;', 901]
]);
$err = $runStep();
$t->check(
    'only a key with an image and a usable pattern converts: ' . (string)$err,
    null === $err && ['Half' => [['any|sysproduct|exact|HALF'], [902]]] === $models()
);
$t->check(
    'the report names each rule that did not convert, and why',
    $says(
        '1 of 7 ',
        'The pattern is empty.',
        "\"$long\": The pattern is longer than 250 characters.",
        '"No Image": The rule has no image',
        '"Gone Image": The rule has no image',
        '"Half": The rule has no image',
        '"Smile &#x1F600;": The key holds a character'
    ) && 'partial' === $report()[1]
);

// A model name that is taken, twice.
$seed([['T580', 901]]);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmName`) VALUES ('t580')");
$err = $runStep();
$t->check('a taken name gets a suffix: ' . (string)$err, ['t580', 'T580 (Capone)'] === array_keys($models()));
$name = str_repeat('N', 250);
$seed([[$name, 901]]);
$cut = str_repeat('N', 241) . ' (Capone)';
$pdo->exec("INSERT INTO `hardwareModels` (`hwmName`) VALUES ('$name'), ('$cut')");
$err = $runStep();
$t->check(
    'the next one gets a number, cut to the column: ' . (string)$err,
    [$name, $cut, str_repeat('N', 239) . ' (Capone 2)'] === array_keys($models())
);

// A rule of any manufacturer for the value is there already.
$seed([['T580', 901], ['T590', 901]]);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Mine')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (7, NULL, 'sysproduct', 'exact', 'T580')"
);
$err = $runStep();
$t->check(
    'an existing rule and its model stay as they are: ' . (string)$err,
    [
        'Mine' => [['any|sysproduct|exact|T580'], []],
        'T590' => [['any|sysproduct|exact|T590'], [901]]
    ] === $models()
);
$t->check('and the report names the key', $says('1 of 2 ', '"T580": A rule of any manufacturer'));

// A rule of a manufacturer matches the value. One on another source does not,
// and a wildcard rule of any manufacturer loses to the converted exact rule.
$seed([['T580', 901], ['T590', 901]]);
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (5, 'LENOVO')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Lenovo Five'), (8, 'Other Source')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (7, 5, 'sysproduct', 'suffix', 'T580'), (8, 5, 'sysversion', 'exact', 'T590'),"
    . " (8, NULL, 'sysproduct', 'prefix', 'T590')"
);
$err = $runStep();
$t->check(
    'the key still converts: ' . (string)$err,
    ['Lenovo Five', 'Other Source', 'T580', 'T590'] === array_keys($models())
);
$t->check(
    'the report names the model that wins, and only for its key',
    $says('2 of 2 ', '"T580": A rule with a manufacturer matches this value too: "Lenovo Five".')
    && !$says('"T590":') && !$says('Other Source')
);

// A firmware placeholder converts, and the report warns about it.
$seed([['to be filled by  O.E.M.', 901], ['T590', 901]]);
$err = $runStep();
$t->check('a placeholder converts: ' . (string)$err, 2 === count($models()));
$t->check(
    'the report names the placeholder, and only it',
    $says('"to be filled by  O.E.M.": This is a placeholder') && !$says('"T590"')
);

// The plugin is off, or the field has no source.
foreach ([['1', '0'], ['0', '1'], ['', '']] as $plugin) {
    $seed([['T580', 901], ['T590', 901]], 'system-product-name', $plugin);
    $err = $runStep();
    $t->check(
        'nothing converts with pInstalled and pState ' . json_encode($plugin) . ': ' . (string)$err,
        null === $err && [] === $models() && [0, 0] === $leftovers()
    );
    $t->check('and the report says so', $says('0 of 2 ', 'was not installed and active'));
}
foreach (['system-uuid' => '"system-uuid"', '' => 'no DMI field set'] as $dmi => $text) {
    $seed([['T580', 901], ['T590', 901]], (string)$dmi);
    $err = $runStep();
    $t->check(
        "nothing converts with the field '$dmi': " . (string)$err,
        null === $err && [] === $models() && $says('0 of 2 ', $text)
    );
}

// The shutdown setting.
$t->check('no word on the shutdown when it was off', !$says('shut the machine down'));
$seed([['T580', 901]], 'system-product-name', ['1', '1'], '1');
$err = $runStep();
$t->check(
    'the report says that the shutdown is gone: ' . (string)$err,
    $says('1 of 1 ', 'shut the machine down') && 'allowed' === $report()[1]
);

// No rules: no report.
$seed([]);
$err = $runStep();
$t->check('an empty capone table reports nothing: ' . (string)$err, null === $err && 0 === $count($audits));

// More lines than the report holds.
$seed(array_map(static function ($n) {
    return ["Key $n", 0];
}, range(1, 53)));
$err = $runStep();
$t->check(
    'a long list says how many more: ' . (string)$err,
    $says('"Key 50"', 'And 3 more') && !$says('"Key 51"')
);

// A failure in the middle: the model and the rule are written, the images
// fail. Nothing is kept and nothing is deleted. The next run converts.
$seed([['T580', 901], ['T590', 902]]);
$before = $leftovers();
$pdo->exec('RENAME TABLE `hardwareModelImageAssoc` TO `hmiaAway`');
$err = $runStep();
$pdo->exec('RENAME TABLE `hmiaAway` TO `hardwareModelImageAssoc`');
$t->check('a failed conversion stops the step with its error', false !== strpos((string)$err, 'hardwareModelImageAssoc'));
$t->check(
    'it keeps no half model, and deletes nothing',
    [] === $models() && [1, 2] === $before && $before === $leftovers() && 0 === $count($audits)
);
$err = $runStep();
$t->check('the next run converts both: ' . (string)$err, null === $err && ['T580', 'T590'] === array_keys($models()));

// A run after the conversion, but before the settings went: no duplicate.
$converted = $models();
$pdo->exec("INSERT INTO `plugins` (`pName`, `pInstalled`, `pState`) VALUES ('capone', '1', '1')");
$pdo->exec(
    'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
    . " VALUES ('FOG_PLUGIN_CAPONE_DMI', 'd', 'system-product-name', 'c')"
);
$err = $runStep();
$t->check('a rerun makes no duplicate: ' . (string)$err, null === $err && $converted === $models());

// A report that cannot be written does not fail the step.
$seed([['T580', 901]]);
$pdo->exec('RENAME TABLE `auditLog` TO `auditAway`');
$err = $runStep();
$pdo->exec('RENAME TABLE `auditAway` TO `auditLog`');
$t->check(
    'a report that fails does not fail the step: ' . (string)$err,
    null === $err && 1 === count($models()) && [0, 0] === $leftovers()
);

$t->check('no host row changed', $hostsBefore === $hosts());

$t->finish();
