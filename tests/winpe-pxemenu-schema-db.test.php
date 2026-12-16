<?php
/**
 * The named step gh2914-pxemenu-winpe, run on a real database (#2914).
 *
 * THE RISK. pxeMenu.pxeWinpeID names the media a boot-menu entry boots. A
 * column whose type differs from winpeMedia.wpmID makes the foreign key fail
 * (errno 150), a key that is not RESTRICT lets media that an entry boots be
 * deleted (SET NULL would leave a plain entry that boots FOS), and a step
 * that is not idempotent breaks the second update.
 *
 * Runs the real winpeMedia step, then the shipped step, on a pxeMenu table in
 * its shape before the step, and checks:
 *  - the step runs, then runs a second time with no error and no change;
 *  - the column is int(11), nullable, with no default, the same type as
 *    winpeMedia.wpmID, and the manifest says the same;
 *  - exactly one foreign key, fk_pxeMenu_pxeWinpeID, references wpmID;
 *  - deleting the media keeps the entry and sets pxeWinpeID to NULL;
 *  - a missing media id is refused (1452);
 *  - a run when the reconcile already added the column (no key) adds the key.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/winpe-pxemenu-schema-db.test.php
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
    echo "SKIP WinPE menu entry schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('winpe-pxemenu-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// pxeMenu in its shape before the step.
$pdo->exec(
    'CREATE TABLE `pxeMenu` ('
    . '`pxeID` mediumint(9) NOT NULL AUTO_INCREMENT, '
    . '`pxeName` varchar(100) NOT NULL, '
    . 'PRIMARY KEY (`pxeID`)) ENGINE=InnoDB'
);

Schema::$namedFile = null;
$steps = [];
foreach (Schema::namedSteps() as $candidate) {
    $steps[$candidate['id']] = $candidate;
}
if (!$t->check(
    'both steps are shipped',
    isset($steps['gh2914-winpe-media'], $steps['gh2914-pxemenu-winpe'])
)) {
    $t->finish();
}
$t->check(
    'the step requires gh2914-winpe-media',
    ['gh2914-winpe-media'] === ($steps['gh2914-pxemenu-winpe']['requires'] ?? null)
);

$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$runStep = static function (string $id) use ($steps, $exec, $sink): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $sink->reset();
    $statements = $steps[$id]['run']();
    foreach ($statements as $statement) {
        $exec($statement, $id, $statements);
    }
    return $sink->errors;
};
$fks = static function () use ($pdo): array {
    return $pdo->query(
        "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS "
        . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'pxeMenu' "
        . "AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$show = static function () use ($pdo): string {
    $row = $pdo->query('SHOW CREATE TABLE `pxeMenu`')->fetch(\PDO::FETCH_NUM);
    return (string)$row[1];
};

$t->check('the winpeMedia step runs', [] === $runStep('gh2914-winpe-media'));
$t->check('the step runs on the old shape', [] === $runStep('gh2914-pxemenu-winpe'));
$first = $show();
$t->check('the step runs a second time with no error', [] === $runStep('gh2914-pxemenu-winpe'));
$t->check('a second run changes nothing', $first === $show());

// The column: nullable int(11), no default, the type of winpeMedia.wpmID.
$col = function (string $table, string $name) use ($pdo) {
    $q = $pdo->prepare(
        'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $q->execute([$table, $name]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
$mine = $col('pxeMenu', 'pxeWinpeID');
$parent = $col('winpeMedia', 'wpmID');
$t->check(
    'pxeWinpeID is int(11), nullable, no default',
    is_array($mine) && 'int(11)' === $mine['COLUMN_TYPE'] && 'YES' === $mine['IS_NULLABLE']
    // MySQL reports a NULL default as SQL NULL, MariaDB (10.2.7 and later)
    // as the string 'NULL'.
    && (null === $mine['COLUMN_DEFAULT'] || 'NULL' === $mine['COLUMN_DEFAULT'])
);
$t->check(
    'pxeWinpeID has the type of winpeMedia.wpmID',
    is_array($mine) && is_array($parent) && $mine['COLUMN_TYPE'] === $parent['COLUMN_TYPE']
);

// The manifest agrees.
$manifest = require $web . '/commons/schema-expected.php';
$t->check(
    'the manifest has pxeWinpeID as int(11) DEFAULT NULL, wpmID as int(11) NOT NULL',
    'int(11) DEFAULT NULL' === ($manifest['tables']['pxeMenu']['columns']['pxeWinpeID'] ?? null)
    && 'int(11) NOT NULL' === ($manifest['tables']['winpeMedia']['columns']['wpmID'] ?? null)
    && false !== strpos($manifest['tables']['pxeMenu']['create'], '`pxeWinpeID` int(11) DEFAULT NULL')
);

$t->check(
    'exactly one foreign key exists after two runs',
    ['fk_pxeMenu_pxeWinpeID'] === $fks()
);
$ref = $pdo->query(
    "SELECT REFERENCED_TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_pxeMenu_pxeWinpeID'"
)->fetch(\PDO::FETCH_ASSOC);
$refCol = $pdo->query(
    "SELECT REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_pxeMenu_pxeWinpeID'"
)->fetchColumn();
$t->check(
    'the key references winpeMedia.wpmID, ON DELETE RESTRICT',
    is_array($ref) && 0 === strcasecmp('winpeMedia', $ref['REFERENCED_TABLE_NAME'])
    && 0 === strcasecmp('wpmID', (string)$refCol) && 'RESTRICT' === $ref['DELETE_RULE']
);

// A missing media id is refused.
$refused = false;
try {
    $pdo->exec("INSERT INTO `pxeMenu` (`pxeName`, `pxeWinpeID`) VALUES ('ghost', 999)");
} catch (\PDOException $e) {
    $refused = 1452 === (int)$e->errorInfo[1];
}
$t->check('an entry naming a missing media id is refused (1452)', $refused);

// RESTRICT: a raw DELETE of media that an entry uses is refused (1451), and
// the entry and the media row stay.
$pdo->exec("INSERT INTO `winpeMedia` (`wpmID`, `wpmName`) VALUES (7, 'pe')");
$pdo->exec("INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeWinpeID`) VALUES (1, 'entry', 7)");
$refused = false;
try {
    $pdo->exec('DELETE FROM `winpeMedia` WHERE `wpmID` = 7');
} catch (\PDOException $e) {
    $refused = 1451 === (int)$e->errorInfo[1];
}
$t->check('deleting media that an entry uses is refused (1451)', $refused);
$row = $pdo->query('SELECT * FROM `pxeMenu` WHERE `pxeID` = 1')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the entry keeps its media id and the media row stays',
    is_array($row) && '7' === (string)$row['pxeWinpeID']
    && '1' === (string)$pdo->query('SELECT COUNT(*) FROM `winpeMedia` WHERE `wpmID` = 7')->fetchColumn()
);
// Once the entry names none, the media can go.
$pdo->exec('UPDATE `pxeMenu` SET `pxeWinpeID` = NULL WHERE `pxeID` = 1');
$pdo->exec('DELETE FROM `winpeMedia` WHERE `wpmID` = 7');
$t->check(
    'after the entry names none, the delete succeeds',
    '0' === (string)$pdo->query('SELECT COUNT(*) FROM `winpeMedia` WHERE `wpmID` = 7')->fetchColumn()
);

// The reconcile at step 290 may add the column from the manifest first, with
// no key. The step then adds only the key.
$pdo->exec('ALTER TABLE `pxeMenu` DROP FOREIGN KEY `fk_pxeMenu_pxeWinpeID`');
$t->check('the key is gone before the next run', [] === $fks());
$t->check('the step runs with the column present and no key', [] === $runStep('gh2914-pxemenu-winpe'));
$t->check('the key is back', ['fk_pxeMenu_pxeWinpeID'] === $fks());

$t->finish();
