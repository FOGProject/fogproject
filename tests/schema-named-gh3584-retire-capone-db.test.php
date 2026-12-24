<?php
/**
 * The named schema step gh3584-retire-capone removes what the retired capone
 * plugin left (#3584).
 *
 * THE RISK. The plugin's foreign keys are RESTRICT. With the plugin retired
 * there is no page to remove a rule, so a leftover rule blocks the delete of
 * its image for good. And the step must not delete a rule, or a setting whose
 * name only starts like one of the plugin's.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff: the step on a server that never had the plugin, then on
 * one with the capone table, both foreign keys, one rule, the menu row, the
 * three settings and an active plugins row, and then a second run.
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
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh3584-retire-capone' === $candidate['id']) {
        $step = $candidate;
    }
}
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

$runStep = static function () use ($pdo, $step, $exec, $sink, $serverMode): ?string {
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

$err = $runStep();
$t->check('the step runs on a server without the plugin: ' . (string)$err, null === $err);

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

$t->finish();
