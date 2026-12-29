<?php
/**
 * The named step gh2914-winpe-media, run on a real database (#2914).
 *
 * THE RISK. The table holds the hash and size of three files a client boots
 * without a login. A table that differs from the manifest is re-made by the
 * reconciler, a name that is not unique lets two sets share one label, and a
 * hash column that is not empty by default would make a row look complete
 * before its files exist.
 *
 * Runs every statement of the shipped step on an empty database, and checks:
 *  - the step runs, then runs a second time with no error and no change;
 *  - the statement is the manifest create, character for character, and the
 *    database agrees with the manifest column by column;
 *  - a bare insert of a name gives empty hashes and zero sizes;
 *  - the name is unique (error 1062);
 *  - gh2914-pxemenu-winpe follows it, and schema.php does not carry it.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/winpe-media-schema-db.test.php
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
    echo "SKIP WinPE media schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('winpe-media-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

Schema::$namedFile = null;
$all = Schema::namedSteps();
$step = null;
foreach ($all as $candidate) {
    if ('gh2914-winpe-media' === $candidate['id']) {
        $step = $candidate;
    }
}
if (!$t->check('the step is shipped', null !== $step)) {
    $t->finish();
}
// The menu entry step (gh2914-pxemenu-winpe) comes right after it.
$ids = array_column($all, 'id');
$t->check(
    'the step comes right before gh2914-pxemenu-winpe',
    array_search('gh2914-winpe-media', $ids, true) + 1
    === array_search('gh2914-pxemenu-winpe', $ids, true)
);
$t->check(
    'schema.php does not carry the table',
    false === strpos((string)file_get_contents($web . '/commons/schema.php'), 'winpeMedia')
);

// The real executor, so portableDdl() rewrites the longtext default for the
// server the test runs on (MySQL refuses it), as the updater does.
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$runStep = static function () use ($step, $exec, $sink): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $sink->reset();
    $statements = $step['run']();
    $sql = [];
    foreach ($statements as $statement) {
        if (is_string($statement)) {
            $sql[] = $statement;
        }
        $exec($statement, $step['id'], $statements);
    }
    return [$sink->errors, $sql];
};
$show = static function () use ($pdo): string {
    $row = $pdo->query('SHOW CREATE TABLE `winpeMedia`')->fetch(\PDO::FETCH_NUM);
    return (string)preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$row[1]);
};

list($bad, $sql) = $runStep();
$t->check('the step runs on an empty database', [] === $bad && 1 === count($sql));
$first = $show();
list($bad2) = $runStep();
$t->check('the step runs a second time with no error', [] === $bad2);
$t->check('a second run changes nothing', $first === $show());

// The statement equals the manifest create, character for character, less
// the columns that later steps add (gh3029-winpe-wim-imaging, #3029).
$manifest = require $web . '/commons/schema-expected.php';
$entry = $manifest['tables']['winpeMedia'] ?? null;
$t->check('the manifest lists winpeMedia', null !== $entry);
$later = ' `wpmWimImaging` tinyint(1) NOT NULL DEFAULT 0,';
$t->check(
    'the step statement is the manifest create less the later columns, character for character',
    null !== $entry && $sql[0] === str_replace($later, '', $entry['create'])
);

// The database agrees with the manifest, column by column, once the later
// steps ran.
foreach ($all as $candidate) {
    if ('gh3029-winpe-wim-imaging' === $candidate['id']) {
        FOG\Db\DatabaseManager::forgetTableColumns();
        $statements = $candidate['run']();
        foreach ($statements as $statement) {
            $exec($statement, $candidate['id'], $statements);
        }
    }
}
$t->check('the later steps run', [] === $sink->errors);
$cols = $pdo->query(
    "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'winpeMedia' ORDER BY ORDINAL_POSITION"
)->fetchAll(\PDO::FETCH_ASSOC);
$names = array_column($cols, 'COLUMN_NAME');
$t->check(
    'the database has the manifest columns in the manifest order',
    null !== $entry && array_keys($entry['columns']) === $names
);
$byName = array_column($cols, null, 'COLUMN_NAME');
$t->check(
    'each hash is char(64) NOT NULL and each size is bigint(20) NOT NULL',
    'char(64)' === $byName['wpmBcdSHA256']['COLUMN_TYPE']
    && 'char(64)' === $byName['wpmSdiSHA256']['COLUMN_TYPE']
    && 'char(64)' === $byName['wpmWimSHA256']['COLUMN_TYPE']
    && 'bigint(20)' === $byName['wpmBcdSize']['COLUMN_TYPE']
    && 'bigint(20)' === $byName['wpmSdiSize']['COLUMN_TYPE']
    && 'bigint(20)' === $byName['wpmWimSize']['COLUMN_TYPE']
    && 'NO' === $byName['wpmWimSHA256']['IS_NULLABLE']
    && 'NO' === $byName['wpmWimSize']['IS_NULLABLE']
);

// A bare insert: the hashes are empty and the sizes are 0, so the row is
// incomplete.
$pdo->exec("INSERT INTO `winpeMedia` (`wpmName`) VALUES ('first')");
$row = $pdo->query('SELECT * FROM `winpeMedia`')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'a new row has empty hashes and zero sizes',
    '' === $row['wpmBcdSHA256'] && '' === $row['wpmSdiSHA256'] && '' === $row['wpmWimSHA256']
    && '0' === (string)$row['wpmBcdSize'] && '0' === (string)$row['wpmSdiSize'] && '0' === (string)$row['wpmWimSize']
    && '' === $row['wpmDescription'] && '' === $row['wpmCreatedBy']
);

// The name is unique.
$refused = false;
try {
    $pdo->exec("INSERT INTO `winpeMedia` (`wpmName`) VALUES ('first')");
} catch (\PDOException $e) {
    $refused = 1062 === (int)$e->errorInfo[1];
}
$t->check('a second row with the same name is refused (1062)', $refused);

// A size past 2 GiB fits (boot.wim can be large).
$pdo->exec("INSERT INTO `winpeMedia` (`wpmName`, `wpmWimSize`) VALUES ('big', 5000000000)");
$t->check(
    'a size of 5000000000 is stored whole',
    '5000000000' === (string)$pdo->query("SELECT `wpmWimSize` FROM `winpeMedia` WHERE `wpmName` = 'big'")->fetchColumn()
);

$t->finish();
