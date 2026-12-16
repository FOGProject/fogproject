<?php
/**
 * The named step gh2892-site-boot-files, run on a real database (#2892
 * phase 2, slice S0).
 *
 * Builds networkScopes and nfsGroupMembers as they were before the step,
 * runs every statement of the shipped step, and checks:
 *  - the step runs a second time and every statement answers true;
 *  - nsBootFiles exists and defaults to 0 for an existing row;
 *  - bootFileNodes and its foreign key exist exactly once;
 *  - deleting a node removes its bootFileNodes rows;
 *  - the unique key refuses a second row for one (node, file).
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/site-boot-files-schema-db.test.php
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
    echo "SKIP site boot files schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('site-boot-files-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();

// The two tables the step touches, in their shape before the step.
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` ('
    . '`ngmID` int(11) NOT NULL AUTO_INCREMENT, PRIMARY KEY (`ngmID`)'
    . ') ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `networkScopes` ('
    . '`nsID` int(10) unsigned NOT NULL AUTO_INCREMENT, '
    . "`nsName` varchar(64) NOT NULL, "
    . 'PRIMARY KEY (`nsID`)) ENGINE=InnoDB'
);
$pdo->exec("INSERT INTO `networkScopes` (`nsName`) VALUES ('before')");

Schema::$namedFile = null;
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh2892-site-boot-files' === $candidate['id']) {
        $step = $candidate;
    }
}
if (!$t->check('the step is shipped', null !== $step)) {
    $t->finish();
}

// Every statement of the step, in order. A statement is SQL or a callable.
$runStep = static function () use ($step, $pdo): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $bad = [];
    foreach ($step['run']() as $statement) {
        if (is_callable($statement)) {
            $got = $statement();
        } else {
            $pdo->exec($statement);
            $got = true;
        }
        if (true !== $got) {
            $bad[] = (string)$got;
        }
    }
    return $bad;
};

$t->check('the step runs on the old shape', [] === $runStep());
$t->check('the step runs a second time', [] === $runStep());

$col = $pdo->query(
    "SELECT COLUMN_TYPE, COLUMN_DEFAULT, IS_NULLABLE FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'networkScopes' "
    . "AND COLUMN_NAME = 'nsBootFiles'"
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'nsBootFiles is tinyint(1) NOT NULL DEFAULT 0',
    is_array($col) && 'tinyint(1)' === $col['COLUMN_TYPE']
    && '0' === (string)$col['COLUMN_DEFAULT'] && 'NO' === $col['IS_NULLABLE']
);
$t->check(
    'a scope row from before the step reads 0',
    '0' === (string)$pdo->query('SELECT `nsBootFiles` FROM `networkScopes`')->fetchColumn()
);

$fks = $pdo->query(
    "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bootFileNodes' "
    . "AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'exactly one foreign key exists after two runs: ' . implode(',', $fks),
    ['fk_bootFileNodes_bfnNodeID'] === $fks
);

$pinCol = $pdo->query(
    "SELECT COLUMN_TYPE, COLUMN_DEFAULT, IS_NULLABLE FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bootFileNodes' "
    . "AND COLUMN_NAME = 'bfnTlsPin'"
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'bfnTlsPin is varchar(128) NOT NULL DEFAULT empty',
    is_array($pinCol) && 'varchar(128)' === $pinCol['COLUMN_TYPE']
    // MariaDB 10.2.7+ reports a string default quoted (''), MySQL bare.
    && '' === trim((string)$pinCol['COLUMN_DEFAULT'], "'") && 'NO' === $pinCol['IS_NULLABLE']
);

// A deleted node takes its rows.
$pdo->exec('INSERT INTO `nfsGroupMembers` VALUES (1), (2)');
$pdo->exec(
    "INSERT INTO `bootFileNodes` (`bfnNodeID`, `bfnName`) "
    . "VALUES (1, 'bzImage'), (1, 'init.xz'), (2, 'bzImage')"
);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$left = $pdo->query('SELECT `bfnNodeID` FROM `bootFileNodes`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check('deleting a node removes its rows only', ['2'] === array_map('strval', $left));

// A row for a node that does not exist is refused.
$refused = false;
try {
    $pdo->exec("INSERT INTO `bootFileNodes` (`bfnNodeID`, `bfnName`) VALUES (99, 'bzImage')");
} catch (\PDOException $e) {
    $refused = 1452 === (int)$e->errorInfo[1];
}
$t->check('a row for a missing node is refused (1452)', $refused);

// One row for each (node, file).
$refused = false;
try {
    $pdo->exec("INSERT INTO `bootFileNodes` (`bfnNodeID`, `bfnName`) VALUES (2, 'bzImage')");
} catch (\PDOException $e) {
    $refused = 1062 === (int)$e->errorInfo[1];
}
$t->check('a second row for one (node, file) is refused (1062)', $refused);

$t->finish();
