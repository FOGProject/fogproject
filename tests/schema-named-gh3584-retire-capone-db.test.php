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
 * keys, one rule, the menu row, the three settings, the role grants and an
 * active plugins row, and then a second run. After that, one run for each
 * case of the conversion, on the 1.5 shape of the table (MyISAM, no foreign
 * key, 0 for no image). The limits of the Capone menu item have their own
 * test, schema-named-gh3584-retire-capone-limits-db.test.php.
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

require __DIR__ . '/lib/capone-retire-db.php';

$rig = new CaponeRetireRig('schema-named-gh3584-retire-capone-db', 'fog_named_' . getmypid());
$pdo = $rig->pdo;
$t = $rig->t;
$t->check('the step requires the step that allows any manufacturer', isset($rig->ran['gh3584-rule-any-manufacturer']));

// The rules as they are stored. HardwareModelAssignment::catalog() reads
// hwrOrder, which the step gh3829-hardware-rule-order adds after this one.
$catalog = static function () use ($pdo): array {
    return [
        'rules' => $pdo->query(
            'SELECT `hwrModelID` AS `model`, `hwrManufacturerID` AS `manufacturer`, `hwrSource` AS `source`,'
            . ' `hwrMode` AS `mode`, `hwrPattern` AS `pattern` FROM `hardwareModelRules` ORDER BY `hwrID`'
        )->fetchAll(\PDO::FETCH_ASSOC)
    ];
};
$t->check(
    'the step runs before the column of the rule order exists',
    0 === $rig->count("information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'hwrOrder'")
);

// The conversion is one transaction, so each table it writes must have them.
$tables = [
    'auditLog', 'globalSettings', 'hardwareModelImageAssoc', 'hardwareModelRules', 'hardwareModels', 'plugins',
    'pxeMenu', 'pxeMenuPasswords', 'pxeMenuScopes'
];
$t->check(
    'each table that the conversion writes is InnoDB',
    count($tables) === $rig->count(
        "information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB'"
        . " AND TABLE_NAME IN ('" . implode("', '", $tables) . "')"
    )
);

$err = $rig->runStep();
$t->check('the step runs on a server without the plugin: ' . (string)$err, null === $err);
$t->check('and it reports nothing there', 0 === $rig->count(CaponeRetireRig::AUDITS));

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
$menuRows = $rig->count('`pxeMenu`');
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

$err = $rig->runStep();
$t->check('the step runs: ' . (string)$err, null === $err);
$t->check(
    'the capone table has no foreign key',
    0 === $rig->count(
        'information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE()'
        . " AND TABLE_NAME = 'capone' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )
);
$t->check(
    'the menu row is gone, and no other menu row',
    0 === $rig->count("`pxeMenu` WHERE `pxeName` = 'fog.capone'")
    && $menuRows - 1 === $rig->count('`pxeMenu`')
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
$t->check('the plugins row is gone', 0 === $rig->count("`plugins` WHERE LOWER(`pName`) = 'capone'"));
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 900');
$t->check('the image can be deleted', 0 === $rig->count('`images` WHERE `imageID` = 900'));
$t->check(
    'the rule row remains',
    1 === $rig->count("`capone` WHERE `cImageID` = 900 AND `cKey` = 'Latitude 5400'")
);

$rig->boot();
$err = $rig->runStep();
$t->check('a second run after a boot succeeds: ' . (string)$err, null === $err);
$t->check('a second run keeps the rule row', 1 === $rig->count('`capone`'));
$t->check('a second run writes no second report', 1 === $rig->count(CaponeRetireRig::AUDITS));

// ---------------------------------------------------------------------------
// The conversion. Each case starts with no model and a new capone table.
// ---------------------------------------------------------------------------
// The step logs each line of its report. The checks read the audit row.
ini_set('error_log', '/dev/null');
$rig->images();
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (900, 'caponehost')");
$pdo->exec("INSERT INTO `inventory` (`iHostID`, `iSysproduct`) VALUES (900, 'Latitude 5400')");
$hosts = static function () use ($pdo): string {
    return serialize($pdo->query('SELECT * FROM `hosts`')->fetchAll(\PDO::FETCH_ASSOC));
};
$hostsBefore = $hosts();

// The five DMI fields. An unregistered machine with the value and a
// manufacturer FOG does not know gets the converted model.
foreach ([
    'system-product-name' => 'sysproduct',
    'system-version' => 'sysversion',
    'baseboard-product-name' => 'mbproductname',
    'system-serial-number' => 'sysserial',
    'chassis-asset-tag' => 'caseasset'
] as $dmi => $source) {
    $rig->seed([['Latitude 5400', 901]], $dmi);
    $err = $rig->runStep();
    $t->check(
        "$dmi converts to one exact $source rule of any manufacturer: " . (string)$err,
        null === $err && ['Latitude 5400' => [["any|$source|exact|LATITUDE 5400"], [901]]] === $rig->models()
    );
    $found = \FOG\Util\HardwareModelMatcher::match(
        'A Maker Nobody Entered',
        [$source => 'latitude  5400 '],
        $catalog()
    );
    $t->check(
        "$dmi: the matcher gives the converted model",
        'matched' === $found['reason']
        && 1 === $rig->count("`hardwareModels` WHERE `hwmName` = 'Latitude 5400' AND `hwmID` = " . (int)$found['modelID'])
    );
}
$t->check(
    'the report says that every rule converted',
    ['1 of 1 Capone rule(s) converted to 1 hardware model(s).', 'allowed', 1]
    === [$rig->report()[0], $rig->report()[1], (int)$rig->report()[2]]
);
$t->check('what the plugin left is gone after a conversion', [0, 0] === $rig->leftovers());
$t->check('the capone rows stay after a conversion', 1 === $rig->count('`capone`'));
$t->check(
    'the model says where it came from',
    1 === $rig->count("`hardwareModels` WHERE `hwmDescription` LIKE '%Capone rule%' AND `hwmCreatedBy` = '(system)'")
);

// Keys that are one key, two images, a disabled image, an entity, digits.
$rig->seed([
    [' OptiPlex  7010', 901], ['OPTIPLEX 7010 ', 902], ['optiplex 7010', 901],
    ['A &amp; B', 903], ['5400', 901]
]);
$err = $rig->runStep();
$t->check(
    'keys that differ in case or spaces are one model with each image once: ' . (string)$err,
    [
        'OptiPlex  7010' => [['any|sysproduct|exact|OPTIPLEX 7010'], [901, 902]],
        'A & B' => [['any|sysproduct|exact|A & B'], [903]],
        '5400' => [['any|sysproduct|exact|5400'], [901]]
    ] === $rig->models()
);
$t->check('the counts are of rules and of models', $rig->says('5 of 5 Capone rule(s) converted to 3 '));

// Rules that cannot convert. Capone answered no computer that reports "0", and
// left out an image whose OS row is gone or has no name, and an image that has
// no path or no image type.
$pdo->exec("SET SESSION sql_mode=''");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (901, '')");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`)'
    . " VALUES (904, 'capone904', 999, 1, 1, 1), (905, 'capone905', 901, 1, 1, 1),"
    . " (906, 'capone906', 900, 1, 1, 1), (907, 'capone907', 900, 0, 1, 1)"
);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("UPDATE `images` SET `imagePath` = `imageName` WHERE `imageID` IN (904, 905, 907)");
$long = str_repeat('x', 251);
$rig->seed([
    ['  ', 901], [$long, 901], ['No Image', 0], ['Gone Image', 999],
    ['Half', 0], ['Half', 902], ['Smile &#x1F600;', 901],
    ['0', 901], ['No OS', 904], ['Half', 904], ['Blank OS', 905],
    ['No Path', 906], ['No Type', 907]
]);
$err = $rig->runStep();
$t->check(
    'only a key with an image and a usable pattern converts: ' . (string)$err,
    null === $err && ['Half' => [['any|sysproduct|exact|HALF'], [902]]] === $rig->models()
);
$t->check(
    'the report names each rule that did not convert, and why',
    $rig->says(
        '1 of 13 ',
        'The pattern is empty.',
        "\"$long\": The pattern is longer than 250 characters.",
        '"No Image": The rule has no image',
        '"Gone Image": The rule has no image',
        '"Half": The rule has no image',
        '"Smile &#x1F600;": The key holds a character'
    ) && 'partial' === $rig->report()[1]
);
$t->check('the key 0 is a rule with no key', $rig->says('"0": Capone read this key as no key.'));
$t->check(
    'the report names the images with no valid operating system',
    $rig->says(
        '"No OS": The operating system of the image is not valid.',
        '"Half": The operating system of the image is not valid.',
        '"Blank OS": The operating system of the image is not valid.'
    )
);
$t->check(
    'the report names the images with no path or no image type',
    $rig->says(
        '"No Path": The image has no path or no image type.',
        '"No Type": The image has no path or no image type.'
    )
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` IN (904, 905, 906, 907)');

// Two values for the matcher, one value for the database.
$rig->seed([['Cafe', 901], ['Café', 902], ['CAFE', 902]]);
$err = $rig->runStep();
$t->check(
    'a key that differs only in an accent does not convert: ' . (string)$err,
    null === $err && ['Cafe' => [['any|sysproduct|exact|CAFE'], [901, 902]]] === $rig->models()
);
$t->check(
    'the report gives the true reason',
    $rig->says(
        '2 of 3 ',
        '"Café": The database treats this value as equal to the rule "CAFE"',
        'A computer that reports it does not match that rule.'
    ) && !$rig->says('is there already')
);
$t->check(
    'the reason is true: the matcher gives that computer no model',
    null === \FOG\Util\HardwareModelMatcher::match(
        'A Maker Nobody Entered',
        ['sysproduct' => 'Café'],
        $catalog()
    )['modelID']
);

// A model name that is taken, twice.
$rig->seed([['T580', 901]]);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmName`) VALUES ('t580')");
$err = $rig->runStep();
$t->check('a taken name gets a suffix: ' . (string)$err, ['t580', 'T580 (Capone)'] === array_keys($rig->models()));
$name = str_repeat('N', 250);
$rig->seed([[$name, 901]]);
$cut = str_repeat('N', 241) . ' (Capone)';
$pdo->exec("INSERT INTO `hardwareModels` (`hwmName`) VALUES ('$name'), ('$cut')");
$err = $rig->runStep();
$t->check(
    'the next one gets a number, cut to the column: ' . (string)$err,
    [$name, $cut, str_repeat('N', 239) . ' (Capone 2)'] === array_keys($rig->models())
);

// A rule of any manufacturer for the value is there already.
$rig->seed([['T580', 901], ['T590', 901]]);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Mine')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (7, NULL, 'sysproduct', 'exact', 'T580')"
);
$err = $rig->runStep();
$t->check(
    'an existing rule and its model stay as they are: ' . (string)$err,
    [
        'Mine' => [['any|sysproduct|exact|T580'], []],
        'T590' => [['any|sysproduct|exact|T590'], [901]]
    ] === $rig->models()
);
$t->check('and the report names the key', $rig->says('1 of 2 ', '"T580": A rule of any manufacturer'));

// A rule of a manufacturer matches the value. One on another source does not,
// and a wildcard rule of any manufacturer loses to the converted exact rule.
$rig->seed([['T580', 901], ['T590', 901]]);
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (5, 'LENOVO')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Lenovo Five'), (8, 'Other Source')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (7, 5, 'sysproduct', 'suffix', 'T580'), (8, 5, 'sysversion', 'exact', 'T590'),"
    . " (8, NULL, 'sysproduct', 'prefix', 'T590')"
);
$err = $rig->runStep();
$t->check(
    'the key still converts: ' . (string)$err,
    ['Lenovo Five', 'Other Source', 'T580', 'T590'] === array_keys($rig->models())
);
$t->check(
    'the report names the model that wins, and only for its key',
    $rig->says('2 of 2 ', '"T580": A rule with a manufacturer matches this value too: "Lenovo Five".')
    && !$rig->says('"T590":') && !$rig->says('Other Source')
);

// A firmware placeholder converts, and the report warns about it.
$rig->seed([['to be filled by  O.E.M.', 901], ['T590', 901]]);
$err = $rig->runStep();
$t->check('a placeholder converts: ' . (string)$err, 2 === count($rig->models()));
$t->check(
    'the report names the placeholder, and only it',
    $rig->says('"to be filled by  O.E.M.": This is a placeholder') && !$rig->says('"T590"')
);

// The plugin is off, or the field has no source.
foreach ([['1', '0'], ['0', '1'], ['', '']] as $plugin) {
    $rig->seed([['T580', 901], ['T590', 901]], 'system-product-name', $plugin);
    $err = $rig->runStep();
    $t->check(
        'nothing converts with pInstalled and pState ' . json_encode($plugin) . ': ' . (string)$err,
        null === $err && [] === $rig->models() && [0, 0] === $rig->leftovers()
    );
    $t->check('and the report says so', $rig->says('0 of 2 ', 'was not installed and active'));
}
// The plugin system is off. A setting with no row is off too, as
// FOGBase::getActivePlugins() reads it.
foreach (['0', '', ' 0 ', null] as $switch) {
    $rig->seed([['T580', 901], ['T590', 901]]);
    $rig->pluginSystem($switch);
    $err = $rig->runStep();
    $t->check(
        'nothing converts with the plugin system at ' . json_encode($switch) . ': ' . (string)$err,
        null === $err && [] === $rig->models() && [0, 0] === $rig->leftovers()
    );
    $t->check('and the report says so', $rig->says('0 of 2 ', 'The plugin system was turned off'));
}
foreach (['system-uuid' => '"system-uuid"', '' => 'no DMI field set'] as $dmi => $text) {
    $rig->seed([['T580', 901], ['T590', 901]], (string)$dmi);
    $err = $rig->runStep();
    $t->check(
        "nothing converts with the field '$dmi': " . (string)$err,
        null === $err && [] === $rig->models() && $rig->says('0 of 2 ', $text)
    );
}

// An active plugin with no settings is a first run: the DMI field is not set.
$rig->seed([['T580', 901], ['T590', 901]]);
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` LIKE 'FOG\\_PLUGIN\\_CAPONE%'");
$err = $rig->runStep();
$t->check(
    'an active plugin with no settings is reported: ' . (string)$err,
    null === $err && [] === $rig->models() && $rig->says('0 of 2 ', 'no DMI field set')
);
// One setting is enough to show that no run decided before.
foreach (['DMI', 'REGEX', 'SHUTDOWN'] as $suffix) {
    $rig->seed([['T580', 901], ['T590', 901]], 'system-product-name', ['0', '0']);
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` LIKE 'FOG\\_PLUGIN\\_CAPONE%'");
    $pdo->exec(
        'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
        . " VALUES ('FOG_PLUGIN_CAPONE_$suffix', 'd', '', 'Plugin: Capone')"
    );
    $err = $rig->runStep();
    $t->check(
        "an inactive plugin with only the setting $suffix is reported: " . (string)$err,
        null === $err && [0, 0] === $rig->leftovers() && $rig->says('0 of 2 ', 'was not installed and active')
    );
}

// The shutdown setting. It reaches each new model, and no model that was
// there before.
$flags = static function () use ($pdo) {
    return array_map(
        'intval',
        $pdo->query('SELECT `hwmName`, `hwmShutdown` FROM `hardwareModels` ORDER BY `hwmName`')
            ->fetchAll(\PDO::FETCH_KEY_PAIR)
    );
};
foreach (['off' => '0', 'empty' => ''] as $label => $setting) {
    $rig->seed([['T580', 901], ['T590', 901]], 'system-product-name', ['1', '1'], $setting);
    $err = $rig->runStep();
    $t->check(
        "setting $label: no new model shuts down, and no word on it: " . (string)$err . json_encode($flags()),
        ['T580' => 0, 'T590' => 0] === $flags() && $rig->says('2 of 2 ') && !$rig->says('shut the machine down')
    );
}
$rig->seed([['T580', 901], ['T590', 901]], 'system-product-name', ['1', '1'], '1');
$pdo->exec("INSERT INTO `hardwareModels` (`hwmName`) VALUES ('Own')");
$err = $rig->runStep();
$t->check(
    'setting on: each new model shuts down, a model of before does not: ' . (string)$err . json_encode($flags()),
    ['Own' => 0, 'T580' => 1, 'T590' => 1] === $flags()
);
$t->check(
    'and the report says so',
    $rig->says('2 of 2 ', 'shut the machine down', '"Shut down after deploy" is on') && 'allowed' === $rig->report()[1]
);

// No rules: no report.
$rig->seed([]);
$err = $rig->runStep();
$t->check(
    'an empty capone table reports nothing: ' . (string)$err,
    null === $err && 0 === $rig->count(CaponeRetireRig::AUDITS) && [0, 0] === $rig->leftovers()
);

// More lines than the report holds.
$rig->seed(array_map(static function ($n) {
    return ["Key $n", 0];
}, range(1, 53)));
$err = $rig->runStep();
$t->check(
    'a long list says how many more: ' . (string)$err,
    $rig->says('"Key 50"', 'And 3 more') && !$rig->says('"Key 51"')
);

// A failure in the middle: the model and the rule are written, the images
// fail. Then one at the end: the plugins row cannot be deleted. Nothing is
// kept and nothing is deleted. The next run converts.
foreach ([
    'hardwareModelImageAssoc' => [
        'RENAME TABLE `hardwareModelImageAssoc` TO `hmiaAway`',
        'RENAME TABLE `hmiaAway` TO `hardwareModelImageAssoc`'
    ],
    'plugins row stays' => [
        'CREATE TRIGGER `caponeStays` BEFORE DELETE ON `plugins` FOR EACH ROW'
        . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'plugins row stays'",
        'DROP TRIGGER `caponeStays`'
    ]
] as $error => list($break, $mend)) {
    $rig->seed([['T580', 901], ['T590', 902]]);
    $before = $rig->leftovers();
    $pdo->exec($break);
    $err = $rig->runStep();
    $pdo->exec($mend);
    $t->check("$error: a failed conversion stops the step with its error", false !== strpos((string)$err, $error));
    $t->check(
        "$error: it keeps no model and no report, and deletes nothing",
        [] === $rig->models() && [1, 2] === $before && $before === $rig->leftovers()
        && 0 === $rig->count(CaponeRetireRig::AUDITS)
    );
    $err = $rig->runStep();
    $t->check(
        "$error: the next run converts both: " . (string)$err,
        null === $err && ['T580', 'T590'] === array_keys($rig->models())
    );
}

// The lines of the report in the error log. With no Audit Log row they are the
// only report, so they are written before the commit. A plugins row that
// cannot be deleted stops the step between the two.
$log = (string)tempnam(sys_get_temp_dir(), 'capone');
$logged = static function () use ($log): array {
    preg_match_all('/FOG Capone conversion: (.*)$/m', (string)file_get_contents($log), $found);
    return $found[1];
};
$lines = [
    '1 of 2 Capone rule(s) converted to 1 hardware model(s).',
    'Not converted: "No Image": The rule has no image, or its image is gone.'
];
$noAudit = ['RENAME TABLE `auditLog` TO `auditAway`', 'RENAME TABLE `auditAway` TO `auditLog`'];
$noDelete = [
    'CREATE TRIGGER `caponeStays` BEFORE DELETE ON `plugins` FOR EACH ROW'
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'plugins row stays'",
    'DROP TRIGGER `caponeStays`'
];
foreach ([
    'a stored report is logged once' => [[], true, $lines],
    'a stored report that is rolled back is not logged' => [[$noDelete], false, []],
    'a report that is not stored does not fail the step, and is logged once' => [[$noAudit], true, $lines],
    'a report that is not stored is logged before the commit' => [[$noAudit, $noDelete], false, $lines]
] as $label => list($breaks, $runs, $expect)) {
    $rig->seed([['T580', 901], ['No Image', 0]]);
    foreach ($breaks as $break) {
        $pdo->exec($break[0]);
    }
    file_put_contents($log, '');
    ini_set('error_log', $log);
    $err = $rig->runStep();
    ini_set('error_log', '/dev/null');
    foreach (array_reverse($breaks) as $break) {
        $pdo->exec($break[1]);
    }
    $t->check(
        "$label: " . json_encode($logged()) . ' ' . substr((string)$err, 0, 200),
        $runs === (null === $err) && ($runs ? 1 : 0) === count($rig->models())
        && ($runs ? [0, 0] : [1, 2]) === $rig->leftovers() && $expect === $logged()
    );
}
unlink($log);

$t->check('no host row changed', $hostsBefore === $hosts());

$t->finish();
