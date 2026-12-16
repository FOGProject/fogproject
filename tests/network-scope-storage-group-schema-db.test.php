<?php
/**
 * The named step gh2960-scope-storage-group, run on a real database (#2960).
 *
 * THE RISK. networkScopes.nsStorageGroupID names the storage group a site
 * scope takes its nodes from. A column whose type differs from nfsGroups.ngID
 * makes the foreign key fail (errno 150), a key that is not SET NULL lets a
 * group delete either fail or take the scope with it, and a step that is not
 * idempotent breaks the second update. A step that writes data would change
 * every existing scope.
 *
 * Runs the shipped step on a networkScopes table in its shape before the
 * step, and checks:
 *  - the step runs, then runs a second time with no error and no change;
 *  - the column is nullable with no default and has the type of
 *    nfsGroups.ngID, and the manifest says the same;
 *  - exactly one foreign key, fk_networkScopes_nsStorageGroupID, references
 *    ngID with ON DELETE SET NULL;
 *  - deleting the group keeps the scope and sets the column to NULL;
 *  - a missing group id is refused (1452);
 *  - a run when the reconcile already added the column (no key) adds the key
 *    and the foreign key;
 *  - no existing scope row changes.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/network-scope-storage-group-schema-db.test.php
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
    echo "SKIP scope storage group schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('network-scope-storage-group-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// nfsGroups and networkScopes in their shape before the step.
$pdo->exec(
    'CREATE TABLE `nfsGroups` ('
    . '`ngID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`ngName` varchar(250) NOT NULL, '
    . 'PRIMARY KEY (`ngID`)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `networkScopes` ('
    . '`nsID` int(10) unsigned NOT NULL AUTO_INCREMENT, '
    . '`nsName` varchar(64) NOT NULL, '
    . 'PRIMARY KEY (`nsID`)) ENGINE=InnoDB'
);
$pdo->exec("INSERT INTO `networkScopes` (`nsName`) VALUES ('old1'), ('old2')");
$before = $pdo->query('SELECT * FROM `networkScopes` ORDER BY `nsID`')->fetchAll(\PDO::FETCH_ASSOC);

Schema::$namedFile = null;
$steps = [];
foreach (Schema::namedSteps() as $candidate) {
    $steps[$candidate['id']] = $candidate;
}
if (!$t->check('the step is shipped', isset($steps['gh2960-scope-storage-group']))) {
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
$fks = static function () use ($pdo): array {
    return $pdo->query(
        "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS "
        . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'networkScopes' "
        . "AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$show = static function () use ($pdo): string {
    $row = $pdo->query('SHOW CREATE TABLE `networkScopes`')->fetch(\PDO::FETCH_NUM);
    return (string)$row[1];
};

$t->check('the step runs on the old shape', [] === $runStep('gh2960-scope-storage-group'));
$first = $show();
$t->check('the step runs a second time with no error', [] === $runStep('gh2960-scope-storage-group'));
$t->check('a second run changes nothing', $first === $show());

// The column: nullable, no default, the type of nfsGroups.ngID.
$col = function (string $table, string $name) use ($pdo) {
    $q = $pdo->prepare(
        'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $q->execute([$table, $name]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
$mine = $col('networkScopes', 'nsStorageGroupID');
$parent = $col('nfsGroups', 'ngID');
$t->check(
    'nsStorageGroupID is nullable with no default',
    is_array($mine) && 'YES' === $mine['IS_NULLABLE']
    // MySQL reports a NULL default as SQL NULL, MariaDB (10.2.7 and later)
    // as the string 'NULL'.
    && (null === $mine['COLUMN_DEFAULT'] || 'NULL' === $mine['COLUMN_DEFAULT'])
);
$t->check(
    'nsStorageGroupID has the type of nfsGroups.ngID',
    is_array($mine) && is_array($parent) && $mine['COLUMN_TYPE'] === $parent['COLUMN_TYPE']
);

// The manifest agrees. Without its row, columnIsNullable() reads the column
// as not nullable and a scope save that never sets the field writes 0, which
// the foreign key refuses.
$manifest = require $web . '/commons/schema-expected.php';
$t->check(
    'the manifest has nsStorageGroupID as int(11) DEFAULT NULL, ngID as int(11) NOT NULL',
    'int(11) DEFAULT NULL' === ($manifest['tables']['networkScopes']['columns']['nsStorageGroupID'] ?? null)
    && 'int(11) NOT NULL' === ($manifest['tables']['nfsGroups']['columns']['ngID'] ?? null)
    && false !== strpos($manifest['tables']['networkScopes']['create'], '`nsStorageGroupID` int(11) DEFAULT NULL')
    && false !== strpos($manifest['tables']['networkScopes']['create'], 'KEY `nsStorageGroupID` (`nsStorageGroupID`)')
);

$t->check(
    'exactly one foreign key exists after two runs',
    ['fk_networkScopes_nsStorageGroupID'] === $fks()
);
$ref = $pdo->query(
    "SELECT REFERENCED_TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_networkScopes_nsStorageGroupID'"
)->fetch(\PDO::FETCH_ASSOC);
$refCol = $pdo->query(
    "SELECT REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_networkScopes_nsStorageGroupID'"
)->fetchColumn();
$t->check(
    'the key references nfsGroups.ngID, ON DELETE SET NULL',
    is_array($ref) && 0 === strcasecmp('nfsGroups', $ref['REFERENCED_TABLE_NAME'])
    && 0 === strcasecmp('ngID', (string)$refCol) && 'SET NULL' === $ref['DELETE_RULE']
);

// No data was written: every old scope reads as before, plus a NULL group.
$after = $pdo->query('SELECT * FROM `networkScopes` ORDER BY `nsID`')->fetchAll(\PDO::FETCH_ASSOC);
$same = count($before) === count($after);
foreach ($after as $i => $row) {
    $grp = array_key_exists('nsStorageGroupID', $row) ? $row['nsStorageGroupID'] : 'absent';
    unset($row['nsStorageGroupID']);
    $same = $same && $row === ($before[$i] ?? null) && null === $grp;
}
$t->check('no existing scope row changes, and every group is NULL', $same);

// A missing group id is refused.
$refused = false;
try {
    $pdo->exec("INSERT INTO `networkScopes` (`nsName`, `nsStorageGroupID`) VALUES ('ghost', 999)");
} catch (\PDOException $e) {
    $refused = 1452 === (int)$e->errorInfo[1];
}
$t->check('a scope naming a missing group id is refused (1452)', $refused);

// SET NULL: a raw DELETE of a group that a scope uses keeps the scope and
// clears the column.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (7, 'site-a')");
$pdo->exec("INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsStorageGroupID`) VALUES (50, 'grouped', 7)");
$pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 7');
$row = $pdo->query('SELECT * FROM `networkScopes` WHERE `nsID` = 50')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'deleting the group keeps the scope and sets nsStorageGroupID to NULL',
    is_array($row) && 'grouped' === $row['nsName'] && null === $row['nsStorageGroupID']
);

// The reconcile at step 290 may add the column from the manifest first, with
// no key. The step then adds the key and the foreign key.
$pdo->exec('ALTER TABLE `networkScopes` DROP FOREIGN KEY `fk_networkScopes_nsStorageGroupID`');
$pdo->exec('ALTER TABLE `networkScopes` DROP KEY `nsStorageGroupID`');
$t->check('the key and the foreign key are gone before the next run', [] === $fks());
$t->check('the step runs with the column present and no key', [] === $runStep('gh2960-scope-storage-group'));
$t->check('the foreign key is back', ['fk_networkScopes_nsStorageGroupID'] === $fks());
$idx = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'networkScopes' AND INDEX_NAME = 'nsStorageGroupID'"
)->fetchColumn();
$t->check('the key is back', 1 === (int)$idx);

$t->finish();
