<?php
/**
 * The named step gh2959-host-site-scope, run on a real database (#2959).
 *
 * THE RISK. hosts.hostSiteScopeID pins a host to a network scope. A column
 * whose type differs from networkScopes.nsID makes the foreign key fail
 * (errno 150), a key that is not SET NULL lets a scope delete either fail or
 * take the host with it, and a step that is not idempotent breaks the second
 * update. A step that writes data would change every existing host.
 *
 * Runs the shipped step on a hosts table in its shape before the step, and
 * checks:
 *  - the step runs, then runs a second time with no error and no change;
 *  - the column is nullable with no default and has the type of
 *    networkScopes.nsID, and the manifest says the same;
 *  - exactly one foreign key, fk_hosts_hostSiteScopeID, references nsID with
 *    ON DELETE SET NULL;
 *  - deleting the scope keeps the host and sets the column to NULL;
 *  - a missing scope id is refused (1452);
 *  - a run when the reconcile already added the column (no key) adds the key
 *    and the foreign key;
 *  - no existing host row changes.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/host-site-scope-schema-db.test.php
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
    echo "SKIP host site scope schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('host-site-scope-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// hosts and networkScopes in their shape before the step.
$pdo->exec(
    'CREATE TABLE `networkScopes` ('
    . '`nsID` int(10) unsigned NOT NULL AUTO_INCREMENT, '
    . '`nsName` varchar(64) NOT NULL, '
    . 'PRIMARY KEY (`nsID`)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `hosts` ('
    . '`hostID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`hostName` varchar(16) NOT NULL, '
    . 'PRIMARY KEY (`hostID`)) ENGINE=InnoDB'
);
$pdo->exec("INSERT INTO `hosts` (`hostName`) VALUES ('old1'), ('old2')");
$before = $pdo->query('SELECT * FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_ASSOC);

Schema::$namedFile = null;
$steps = [];
foreach (Schema::namedSteps() as $candidate) {
    $steps[$candidate['id']] = $candidate;
}
if (!$t->check('the step is shipped', isset($steps['gh2959-host-site-scope']))) {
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
        . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hosts' "
        . "AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$show = static function () use ($pdo): string {
    $row = $pdo->query('SHOW CREATE TABLE `hosts`')->fetch(\PDO::FETCH_NUM);
    return (string)$row[1];
};

$t->check('the step runs on the old shape', [] === $runStep('gh2959-host-site-scope'));
$first = $show();
$t->check('the step runs a second time with no error', [] === $runStep('gh2959-host-site-scope'));
$t->check('a second run changes nothing', $first === $show());

// The column: nullable, no default, the type of networkScopes.nsID.
$col = function (string $table, string $name) use ($pdo) {
    $q = $pdo->prepare(
        'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $q->execute([$table, $name]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
$mine = $col('hosts', 'hostSiteScopeID');
$parent = $col('networkScopes', 'nsID');
$t->check(
    'hostSiteScopeID is nullable with no default',
    is_array($mine) && 'YES' === $mine['IS_NULLABLE']
    // MySQL reports a NULL default as SQL NULL, MariaDB (10.2.7 and later)
    // as the string 'NULL'.
    && (null === $mine['COLUMN_DEFAULT'] || 'NULL' === $mine['COLUMN_DEFAULT'])
);
$t->check(
    'hostSiteScopeID has the type of networkScopes.nsID',
    is_array($mine) && is_array($parent) && $mine['COLUMN_TYPE'] === $parent['COLUMN_TYPE']
);

// The manifest agrees. Without its row, columnIsNullable() reads the column
// as not nullable and a host save that never sets the field writes 0, which
// the foreign key refuses.
$manifest = require $web . '/commons/schema-expected.php';
$t->check(
    'the manifest has hostSiteScopeID as int(10) unsigned DEFAULT NULL, nsID as int(10) unsigned NOT NULL',
    'int(10) unsigned DEFAULT NULL' === ($manifest['tables']['hosts']['columns']['hostSiteScopeID'] ?? null)
    && 'int(10) unsigned NOT NULL' === ($manifest['tables']['networkScopes']['columns']['nsID'] ?? null)
    && false !== strpos($manifest['tables']['hosts']['create'], '`hostSiteScopeID` int(10) unsigned DEFAULT NULL')
    && false !== strpos($manifest['tables']['hosts']['create'], 'KEY `hostSiteScopeID` (`hostSiteScopeID`)')
);

$t->check(
    'exactly one foreign key exists after two runs',
    ['fk_hosts_hostSiteScopeID'] === $fks()
);
$ref = $pdo->query(
    "SELECT REFERENCED_TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_hosts_hostSiteScopeID'"
)->fetch(\PDO::FETCH_ASSOC);
$refCol = $pdo->query(
    "SELECT REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_hosts_hostSiteScopeID'"
)->fetchColumn();
$t->check(
    'the key references networkScopes.nsID, ON DELETE SET NULL',
    is_array($ref) && 0 === strcasecmp('networkScopes', $ref['REFERENCED_TABLE_NAME'])
    && 0 === strcasecmp('nsID', (string)$refCol) && 'SET NULL' === $ref['DELETE_RULE']
);

// No data was written: every old host reads as before, plus a NULL pin.
$after = $pdo->query('SELECT * FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_ASSOC);
$same = count($before) === count($after);
foreach ($after as $i => $row) {
    $pin = array_key_exists('hostSiteScopeID', $row) ? $row['hostSiteScopeID'] : 'absent';
    unset($row['hostSiteScopeID']);
    $same = $same && $row === ($before[$i] ?? null) && null === $pin;
}
$t->check('no existing host row changes, and every pin is NULL', $same);

// A missing scope id is refused.
$refused = false;
try {
    $pdo->exec("INSERT INTO `hosts` (`hostName`, `hostSiteScopeID`) VALUES ('ghost', 999)");
} catch (\PDOException $e) {
    $refused = 1452 === (int)$e->errorInfo[1];
}
$t->check('a host naming a missing scope id is refused (1452)', $refused);

// SET NULL: a raw DELETE of a scope that a host uses keeps the host and
// clears the pin.
$pdo->exec("INSERT INTO `networkScopes` (`nsID`, `nsName`) VALUES (7, 'site-a')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostSiteScopeID`) VALUES (50, 'pinned', 7)");
$pdo->exec('DELETE FROM `networkScopes` WHERE `nsID` = 7');
$row = $pdo->query('SELECT * FROM `hosts` WHERE `hostID` = 50')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'deleting the scope keeps the host and sets hostSiteScopeID to NULL',
    is_array($row) && 'pinned' === $row['hostName'] && null === $row['hostSiteScopeID']
);

// The reconcile at step 290 may add the column from the manifest first, with
// no key. The step then adds the key and the foreign key.
$pdo->exec('ALTER TABLE `hosts` DROP FOREIGN KEY `fk_hosts_hostSiteScopeID`');
$pdo->exec('ALTER TABLE `hosts` DROP KEY `hostSiteScopeID`');
$t->check('the key and the foreign key are gone before the next run', [] === $fks());
$t->check('the step runs with the column present and no key', [] === $runStep('gh2959-host-site-scope'));
$t->check('the foreign key is back', ['fk_hosts_hostSiteScopeID'] === $fks());
$idx = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'hosts' AND INDEX_NAME = 'hostSiteScopeID'"
)->fetchColumn();
$t->check('the key is back', 1 === (int)$idx);

$t->finish();
