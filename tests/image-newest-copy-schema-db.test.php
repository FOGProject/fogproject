<?php
/**
 * The named step gh2961-image-newest-copy, run on a real database (#2961).
 *
 * THE RISK. imageGroupAssoc.igaNewest marks the group that holds the newest
 * copy of an image. A column that is nullable, or has a default other than 0,
 * lets a row read as "newest" with no capture. A step that writes data would
 * move replication on every existing image. A step that is not idempotent
 * breaks the second update, and a manifest that disagrees with the step makes
 * the reconcile at step 290 fight it.
 *
 * Runs the shipped step on an imageGroupAssoc table in its shape before the
 * step, and checks:
 *  - the step runs, then runs a second time with no error and no change;
 *  - the column is NOT NULL with default 0, and the manifest says the same;
 *  - every existing row reads 0;
 *  - a row inserted without the column reads 0;
 *  - a run when the reconcile already added the column changes nothing.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/image-newest-copy-schema-db.test.php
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
    echo "SKIP image newest copy schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('image-newest-copy-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// imageGroupAssoc in its shape before the step.
$pdo->exec(
    'CREATE TABLE `imageGroupAssoc` ('
    . '`igaID` mediumint(9) NOT NULL AUTO_INCREMENT, '
    . '`igaImageID` int(11) NOT NULL, '
    . '`igaStorageGroupID` int(11) NOT NULL, '
    . '`igaPrimary` tinyint(1) NOT NULL DEFAULT 0, '
    . 'PRIMARY KEY (`igaID`), '
    . 'UNIQUE KEY `igaImageID` (`igaImageID`,`igaStorageGroupID`)) ENGINE=InnoDB'
);
$pdo->exec(
    'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) '
    . 'VALUES (1, 1, 1), (1, 2, 0), (2, 1, 1)'
);
$before = $pdo->query('SELECT * FROM `imageGroupAssoc` ORDER BY `igaID`')->fetchAll(\PDO::FETCH_ASSOC);

Schema::$namedFile = null;
$steps = [];
foreach (Schema::namedSteps() as $candidate) {
    $steps[$candidate['id']] = $candidate;
}
if (!$t->check('the step is shipped', isset($steps['gh2961-image-newest-copy']))) {
    $t->finish();
}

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
$show = static function () use ($pdo): string {
    $row = $pdo->query('SHOW CREATE TABLE `imageGroupAssoc`')->fetch(\PDO::FETCH_NUM);
    return (string)$row[1];
};

$t->check('the step runs on the old shape', [] === $runStep('gh2961-image-newest-copy'));
$first = $show();
$t->check('the step runs a second time with no error', [] === $runStep('gh2961-image-newest-copy'));
$t->check('a second run changes nothing', $first === $show());

// The column: NOT NULL, default 0.
$q = $pdo->prepare(
    'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS '
    . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
);
$q->execute(['imageGroupAssoc', 'igaNewest']);
$mine = $q->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'igaNewest is tinyint(1) NOT NULL DEFAULT 0',
    is_array($mine) && 'tinyint(1)' === $mine['COLUMN_TYPE'] && 'NO' === $mine['IS_NULLABLE']
    && '0' === (string)$mine['COLUMN_DEFAULT']
);

// The manifest agrees, in the column list and in the create statement.
$manifest = require $web . '/commons/schema-expected.php';
$t->check(
    'the manifest has igaNewest as tinyint(1) NOT NULL DEFAULT 0, in columns and in create',
    'tinyint(1) NOT NULL DEFAULT 0' === ($manifest['tables']['imageGroupAssoc']['columns']['igaNewest'] ?? null)
    && false !== strpos(
        $manifest['tables']['imageGroupAssoc']['create'],
        '`igaNewest` tinyint(1) NOT NULL DEFAULT 0'
    )
);

// No data was written: every old row reads as before, plus a 0 flag.
$after = $pdo->query('SELECT * FROM `imageGroupAssoc` ORDER BY `igaID`')->fetchAll(\PDO::FETCH_ASSOC);
$same = count($before) === count($after);
foreach ($after as $i => $row) {
    $flag = array_key_exists('igaNewest', $row) ? $row['igaNewest'] : 'absent';
    unset($row['igaNewest']);
    $same = $same && $row === ($before[$i] ?? null) && '0' === (string)$flag;
}
$t->check('no existing row changes, and every flag is 0', $same);

// A row written without the column reads 0.
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (3, 1)');
$flag = $pdo->query('SELECT `igaNewest` FROM `imageGroupAssoc` WHERE `igaImageID` = 3')->fetchColumn();
$t->check('a row inserted without igaNewest reads 0', '0' === (string)$flag);

// The reconcile at step 290 may add the column from the manifest first. The
// step then finds it and changes nothing, even when a flag is set.
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaNewest` = 1 WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 2');
$withFlag = $show();
$t->check('the step runs with the column present', [] === $runStep('gh2961-image-newest-copy'));
$t->check('the run with the column present changes nothing', $withFlag === $show());
$flag = $pdo->query(
    'SELECT `igaNewest` FROM `imageGroupAssoc` WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 2'
)->fetchColumn();
$t->check('a set flag survives the second run', '1' === (string)$flag);

// --- gh2961-image-newest-since: igaNewestSince datetime NULL ------------------
$t->check('the since step is shipped, after the flag step', (function () use ($steps) {
    $ids = array_keys($steps);
    $a = array_search('gh2961-image-newest-copy', $ids, true);
    $b = array_search('gh2961-image-newest-since', $ids, true);
    return false !== $b && false !== $a && $b > $a;
})());
$t->check('(*) the since step runs on the shape without the column', [] === $runStep('gh2961-image-newest-since'));
$sinceShape = $show();
$t->check('the since step runs a second time with no error and no change', [] === $runStep('gh2961-image-newest-since') && $sinceShape === $show());
$q->execute(['imageGroupAssoc', 'igaNewestSince']);
$since = $q->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'igaNewestSince is datetime, nullable, default NULL',
    is_array($since) && 'datetime' === $since['COLUMN_TYPE'] && 'YES' === $since['IS_NULLABLE']
    // MariaDB reports a NULL default as the string 'NULL'; MySQL as null.
    && in_array($since['COLUMN_DEFAULT'], [null, 'NULL'], true)
);
$t->check(
    'the manifest has igaNewestSince as datetime DEFAULT NULL, in columns and in create',
    'datetime DEFAULT NULL' === ($manifest['tables']['imageGroupAssoc']['columns']['igaNewestSince'] ?? null)
    && false !== strpos($manifest['tables']['imageGroupAssoc']['create'], '`igaNewestSince` datetime DEFAULT NULL')
);
$t->check(
    'every row reads NULL for the new column',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaNewestSince` IS NOT NULL')->fetchColumn()
);
$pdo->exec("UPDATE `imageGroupAssoc` SET `igaNewestSince` = '2026-12-16 10:00:00' WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 2");
$t->check('the since step with the column present changes nothing and keeps a time', [] === $runStep('gh2961-image-newest-since')
    && '2026-12-16 10:00:00' === (string)$pdo->query('SELECT `igaNewestSince` FROM `imageGroupAssoc` WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 2')->fetchColumn());

$t->finish();
