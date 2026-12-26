<?php
/**
 * The named step gh3029-winpe-wim-imaging, run on a real database (#3029).
 *
 * THE RISK. A WIM task boots a WinPE media only when an administrator
 * flagged it, because only a media built with the PowerShell components can
 * run the FOG script. A step that flagged existing media on upgrade would
 * send WIM tasks to media that cannot run them. A step that is not
 * self-guarding fails, or changes the table, on a second run.
 *
 * Builds winpeMedia with the shipped gh2914-winpe-media step, stores a row,
 * then runs the shipped gh3029-winpe-wim-imaging step, and checks:
 *  - the step is shipped and requires gh2914-winpe-media;
 *  - the column is added as tinyint(1) NOT NULL DEFAULT 0, as the manifest
 *    says;
 *  - the existing row is not flagged;
 *  - a second run gives no error and changes nothing.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/winpe-wim-flag-schema-db.test.php
 * Exit status 0 = pass, 1 = fail.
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
    echo "SKIP WinPE WIM flag schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('winpe-wim-flag-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

Schema::$namedFile = null;
$steps = [];
foreach (Schema::namedSteps() as $candidate) {
    $steps[$candidate['id']] = $candidate;
}
$id = 'gh3029-winpe-wim-imaging';
if (!$t->check('the step is shipped', isset($steps[$id]))) {
    $t->finish();
}
$t->check(
    'the step requires gh2914-winpe-media',
    in_array('gh2914-winpe-media', (array)$steps[$id]['requires'], true)
);

$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$run = static function (string $stepId) use ($steps, $exec, $sink): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $sink->reset();
    $statements = $steps[$stepId]['run']();
    foreach ($statements as $statement) {
        $exec($statement, $stepId, $statements);
    }
    return $sink->errors;
};
$state = static function () use ($pdo): string {
    $row = $pdo->query('SHOW CREATE TABLE `winpeMedia`')->fetch(\PDO::FETCH_NUM);
    $sum = $pdo->query('CHECKSUM TABLE `winpeMedia`')->fetch(\PDO::FETCH_NUM);
    return (string)preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$row[1])
        . '|' . (string)$sum[1];
};

$t->check('the table is made by gh2914-winpe-media', [] === $run('gh2914-winpe-media'));
$pdo->exec("INSERT INTO `winpeMedia` (`wpmName`) VALUES ('before upgrade')");

$t->check('the step runs', [] === $run($id));
$col = $pdo->query(
    "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'winpeMedia' "
    . "AND COLUMN_NAME = 'wpmWimImaging'"
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the column is tinyint(1) NOT NULL DEFAULT 0',
    is_array($col) && 'tinyint(1)' === $col['COLUMN_TYPE']
    && 'NO' === $col['IS_NULLABLE'] && '0' === (string)$col['COLUMN_DEFAULT']
);
$manifest = require $web . '/commons/schema-expected.php';
$t->check(
    'the manifest has the same column',
    'tinyint(1) NOT NULL DEFAULT 0'
    === ($manifest['tables']['winpeMedia']['columns']['wpmWimImaging'] ?? null)
);
$t->check(
    'an existing media is not flagged',
    '0' === (string)$pdo->query(
        "SELECT `wpmWimImaging` FROM `winpeMedia` WHERE `wpmName` = 'before upgrade'"
    )->fetchColumn()
);

$before = $state();
$t->check('a second run gives no error', [] === $run($id));
$t->check('a second run changes nothing', $before === $state());

$t->finish();
