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
    foreach ((array)($steps[$id]['requires'] ?? []) as $before) {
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

// ---------------------------------------------------------------------------
// The limits of the Capone menu item. "Deploy by Hardware Model" offers the
// converted images with no login, so it must not have fewer limits.
// ---------------------------------------------------------------------------
$pdo->exec(
    'INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, `nsRangeStart`, `nsRangeEnd`) VALUES '
    . "(80, 'elsewhere', 'subnet', '10.9.8.0', 24, '10.9.8.1', '10.9.8.2'), "
    . "(81, 'bench', 'subnet', '192.0.2.0', 24, '192.0.2.1', '192.0.2.2')"
);
$deployID = (int)$pdo->query("SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.deploymodel'")->fetchColumn();
$t->check('setup: the entry is on the menu, with no limit', $deployID > 0);
$hash = password_hash('pw', PASSWORD_DEFAULT);
$lock = static function (int $menuID, string $hash) use ($pdo) {
    $pdo->prepare(
        "INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`, `pmpSetAt`) VALUES (?, ?, '2026-01-02 03:04:05')"
    )->execute([$menuID, $hash]);
};
$bind = static function (int $menuID, int $scopeID) use ($pdo) {
    $pdo->exec("INSERT INTO `pxeMenuScopes` (`pmsMenuID`, `pmsScopeID`) VALUES ($menuID, $scopeID)");
};
// A Capone item 990 in the submenu 992, itself in the submenu 991.
$item = static function (int $shown = 2) use ($pdo, $seed, $deployID) {
    $seed([['Latitude 5400', 901], ['T590', 902]]);
    $pdo->exec("UPDATE `pxeMenu` SET `pxeRegOnly` = 2 WHERE `pxeID` = $deployID");
    $pdo->exec('DELETE FROM `pxeMenuPasswords`');
    $pdo->exec('DELETE FROM `pxeMenuScopes`');
    $pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeID` IN (990, 991, 992) OR `pxeName` = 'fog.capone'");
    $pdo->exec(
        'INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeSubmenu`, `pxeParentID`) VALUES '
        . "(991, 'site.outer', 'Outer', 2, 1, NULL), (992, 'site.inner', 'Inner', 2, 1, 991), "
        . "(990, 'fog.capone', 'Capone Deploy', $shown, 0, 992)"
    );
};
// What limits fog.deploymodel now: the password row, the networks, and who
// sees it (2 is all hosts).
$held = static function () use ($pdo, $deployID): array {
    return [
        $pdo->query("SELECT CONCAT(`pmpHash`, '|', `pmpSetAt`) FROM `pxeMenuPasswords` WHERE `pmpMenuID` = $deployID")
            ->fetchAll(\PDO::FETCH_COLUMN),
        array_map('intval', $pdo->query(
            "SELECT `pmsScopeID` FROM `pxeMenuScopes` WHERE `pmsMenuID` = $deployID ORDER BY `pmsScopeID`"
        )->fetchAll(\PDO::FETCH_COLUMN)),
        (int)$pdo->query("SELECT `pxeRegOnly` FROM `pxeMenu` WHERE `pxeID` = $deployID")->fetchColumn()
    ];
};

$item();
$err = $runStep();
$t->check(
    'an item with no limit converts, and nothing is copied: ' . (string)$err,
    null === $err && 2 === count($models()) && [[], [], 2] === $held() && !$says('carried over')
);

$item();
$lock(990, $hash);
$err = $runStep();
$t->check(
    'the menu password is copied as it is stored: ' . (string)$err,
    2 === count($models()) && [["$hash|2026-01-02 03:04:05"], [], 2] === $held()
);
$t->check(
    'the report says so, and holds no hash',
    $says('2 of 2 ', 'were carried over to "Deploy by Hardware Model": a menu password.') && !$says('$2y$')
);

$item();
$bind(990, 80);
$bind(990, 81);
$err = $runStep();
$t->check(
    'the networks are copied: ' . (string)$err,
    2 === count($models()) && [[], [80, 81], 2] === $held()
    && $says('carried over', 'only the networks elsewhere (10.9.8.0/24), bench (192.0.2.0/24)')
);

$item(0);
$err = $runStep();
$t->check(
    '"Not Registered Hosts" is copied: ' . (string)$err,
    2 === count($models()) && [[], [], 0] === $held()
    && $says('2 of 2 ', 'were carried over to "Deploy by Hardware Model": shown only with "Not Registered Hosts".')
);

$item(0);
$lock(990, $hash);
$bind(990, 80);
$err = $runStep();
$t->check(
    'all three limits are copied together: ' . (string)$err,
    2 === count($models()) && [["$hash|2026-01-02 03:04:05"], [80], 0] === $held()
    && $says('carried over', 'a menu password; only the networks elsewhere (10.9.8.0/24); shown only with "Not Registered Hosts"')
);

// A run after the conversion, but before the item went.
$item(0);
$lock(990, $hash);
$convert = $step['run']()[0];
$t->check('the conversion is the first statement', $convert instanceof \Closure);
$t->check(
    'setup: the conversion runs alone',
    $convert instanceof \Closure && true === $convert() && 2 === count($models())
);
$before = [$models(), $held()];
$pdo->exec("DELETE FROM `auditLog` WHERE `alType` = 'schema.capone.convert'");
$err = $runStep();
$t->check(
    'a rerun changes nothing, and does not blame the limit it carried over: ' . (string)$err,
    null === $err && $before === [$models(), $held()] && $says('0 of 2 ', 'is there already') && !$says('cannot take over')
);

// A limit that cannot be carried over.
$none = static function (string $label, string ...$parts) use ($t, $runStep, $models, $says, $held, $leftovers, $count) {
    $before = $held();
    $had = $models();
    $err = $runStep();
    $t->check(
        "$label: nothing converts and nothing is copied: " . (string)$err,
        null === $err && $had === $models() && $before === $held()
    );
    $t->check("$label: the report says why", $says('0 of 2 ', 'so no rule was converted', ...$parts));
    $t->check(
        "$label: what the plugin left is still removed",
        [0, 0] === $leftovers() && 0 === $count("`pxeMenu` WHERE `pxeName` = 'fog.capone'")
    );
};
foreach ([
    1 => 'Registered Hosts', 3 => 'Debug Options', 4 => 'Advanced Options', 5 => 'Advanced Login Required',
    6 => 'Pending Registered Hosts', 7 => 'Do not list on menu'
] as $shown => $label) {
    $item($shown);
    $none("an item shown with $shown", 'shown only with "' . $label . '"');
}
$item();
$lock(992, $hash);
$none('a password on the submenu', 'on the submenu "Inner": a menu password');
$item();
$bind(991, 80);
$none('a network on the submenu above it', 'on the submenu "Outer": only the networks elsewhere');
$item();
$pdo->exec('UPDATE `pxeMenu` SET `pxeRegOnly` = 1 WHERE `pxeID` = 991');
$none('a submenu for registered hosts', 'on the submenu "Outer": shown only with "Registered Hosts"');
$item(0);
$pdo->exec('UPDATE `pxeMenu` SET `pxeRegOnly` = 0 WHERE `pxeID` = 991');
$none('a submenu for unregistered hosts', 'on the submenu "Outer": shown only with "Not Registered Hosts"');
$item();
$pdo->exec('UPDATE `pxeMenu` SET `pxeParentID` = 992 WHERE `pxeID` = 991');
$none('submenus in a loop', 'a submenu that never opens');

$item();
$lock(990, $hash);
$lock($deployID, 'theirs');
$none('an entry with its own password', 'The limits: a menu password.', 'that entry has limits of its own');
$item();
$lock(990, $hash);
$bind($deployID, 81);
$none('an entry with its own network', 'that entry has limits of its own');
$item(0);
$pdo->exec("UPDATE `pxeMenu` SET `pxeRegOnly` = 6 WHERE `pxeID` = $deployID");
$none('an entry for pending hosts only', 'that entry has limits of its own');
$item();
$bind(990, 81);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Mine')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (7, 901)');
$none('a model that has images already', 'a hardware model has images already');
$item();
$lock(990, $hash);
$pdo->exec("UPDATE `pxeMenu` SET `pxeName` = 'away' WHERE `pxeID` = $deployID");
$none('no Deploy by Hardware Model entry', 'does not have that entry exactly once');
$pdo->exec("UPDATE `pxeMenu` SET `pxeName` = 'fog.deploymodel' WHERE `pxeID` = $deployID");
$item();
$lock(990, $hash);
$pdo->exec("INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`) VALUES ('fog.capone', 'Second', 2)");
$none('two Capone items, one with a password', 'on one Capone item');

// The images of others do not matter when there is no limit to carry.
$item();
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Mine')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (7, 901)');
$err = $runStep();
$t->check('with no limit, a model with images changes nothing: ' . (string)$err, 3 === count($models()));

// Nothing to convert: the entry gets no limit it does not need.
$item(0);
$lock(990, $hash);
$pdo->exec('UPDATE `capone` SET `cImageID` = 0');
$err = $runStep();
$t->check('no converted rule copies no limit: ' . (string)$err, [[], [], 2] === $held() && !$says('carried over'));

// ---------------------------------------------------------------------------
// The boot endpoint, after a conversion with a limit. The child is the one of
// deploy-by-model-db.test.php: it posts one request to the real boot menu, on
// this database, from the address 192.0.2.50.
// ---------------------------------------------------------------------------
foreach ($steps as $id => $other) {
    if ('gh3584-retire-capone' !== $id && !isset($ran[$id])) {
        $err = $runStep($other);
        $t->check("setup: $id runs: " . (string)$err, null === $err);
    }
}
$pdo->exec("SET SESSION sql_mode=''");
foreach ([
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
        . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (901, 960, '1'), (902, 960, '1')",
    "UPDATE `images` SET `imagePath` = `imageName`, `imageOSID` = 1 WHERE `imageID` IN (901, 902)"
] as $sql) {
    $pdo->exec($sql);
}
$boot = static function (array $fields = []) use ($pdo, $count): array {
    $pdo->exec('DELETE FROM `tasks`');
    $proc = proc_open(
        [
            PHP_BINARY,
            __DIR__ . '/deploy-by-model-db.test.php',
            '--menu',
            'fog_named_' . getmypid(),
            http_build_query(
                $fields + [
                    'deploymodel' => '1', 'manufacturer' => 'Nobody', 'product' => 'Latitude 5400',
                    'mac0' => '00:11:22:33:44:99'
                ],
                // iPXE sends a space as %20. Its "+" is a plus.
                '',
                '&',
                PHP_QUERY_RFC3986
            )
        ],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    return [$count('`tasks`'), $out];
};
$item();
$err = $runStep();
list($made, $out) = $boot();
$t->check(
    'control: with no limit the endpoint deploys the converted image [' . substr($out, 0, 300) . ']',
    1 === $made && false !== strpos($out, 'fogtoken=')
);

$item();
$lock(990, $hash);
$err = $runStep();
list($made, $out) = $boot();
$t->check(
    'the endpoint refuses without the copied password [' . substr($out, 0, 300) . ']',
    0 === $made && false === strpos($out, 'fogtoken=') && false !== stripos($out, 'password')
);
list($made, $out) = $boot(["menupass$deployID" => 'wrong']);
$t->check('and with a wrong one [' . substr($out, 0, 300) . ']', 0 === $made && false !== strpos($out, 'That password is not valid.'));
list($made, $out) = $boot(["menupass$deployID" => 'pw']);
$t->check('the Capone password opens it [' . substr($out, 0, 300) . ']', 1 === $made);

foreach ([80 => 0, 81 => 1] as $scope => $expect) {
    $item();
    $bind(990, $scope);
    $err = $runStep();
    list($made, $out) = $boot();
    $t->check(
        ($expect ? 'inside' : 'outside') . ' the copied network the endpoint '
        . ($expect ? 'deploys' : 'refuses') . ' [' . substr($out, 0, 300) . ']',
        $expect === $made && ($expect || false !== strpos($out, 'That menu is not available.'))
    );
}

// A pending machine passes with "All Hosts", and not with the copied "Not
// Registered Hosts". An unregistered one passes with both.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (912, 'pending', '1')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (912, '02:aa:00:00:09:12', '1')");
$pending = ['mac0' => '02:aa:00:00:09:12'];
foreach ([2 => 1, 0 => 0] as $shown => $expect) {
    $item($shown);
    $err = $runStep();
    list($made, $out) = $boot($pending);
    $t->check(
        "an item shown with $shown: the endpoint " . ($expect ? 'deploys' : 'refuses') . ' a pending machine ['
        . substr($out, 0, 300) . ']',
        $expect === $made && ($expect || false !== strpos($out, 'This host must be registered'))
    );
    list($made, $out) = $boot();
    $t->check("an item shown with $shown: an unregistered machine deploys [" . substr($out, 0, 300) . ']', 1 === $made);
}
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec('DELETE FROM `hosts` WHERE `hostID` = 912');

// The steps that ran above may add columns to a host, so the row is compared
// on the columns that it had.
$now = $pdo->query('SELECT * FROM `hosts`')->fetchAll(\PDO::FETCH_ASSOC);
$then = unserialize($hostsBefore);
$t->check(
    'no host row changed',
    count($then) === count($now) && $then[0] === array_intersect_key($now[0], $then[0])
);

$t->finish();
