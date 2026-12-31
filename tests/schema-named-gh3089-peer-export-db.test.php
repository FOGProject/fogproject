<?php
/**
 * Upgrade and replay the Remote FOG export identity migration.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP peer export schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
FogTestHarness::boot('schema-named-gh3089-peer-export-db');
$pdo = namedDbOpen();
$t = new FogChecks();
$manifest = (require dirname(__DIR__) . '/packages/web/commons/schema-expected.php')['tables'];
foreach (['hosts', 'groups', 'inventory', 'storageEpoch'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest[$table]['create']));
}
$pdo->exec('ALTER TABLE `hosts` DROP COLUMN `hostExportOrigin`');
$pdo->exec('ALTER TABLE `groups` DROP COLUMN `groupExportOrigin`');
$pdo->exec('ALTER TABLE `inventory` DROP COLUMN `iObservedAt`');
$pdo->exec("INSERT INTO `hosts` (`hostName`) VALUES ('old-host')");
$pdo->exec("INSERT INTO `groups` (`groupName`) VALUES ('old-group')");
$pdo->exec('INSERT INTO `inventory` (`iHostID`) VALUES (1)');

$step = null;
foreach (\FOG\Items\Schema::namedSteps() as $candidate) {
    if ('gh3089-peer-export' === $candidate['id']) {
        $step = $candidate;
        break;
    }
}
$t->check('the export schema step is registered', null !== $step);
if (null === $step) {
    $t->finish();
}
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$run = static function () use ($step, $sink, $exec): ?string {
    $statements = $step['run']();
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$exec($statement, $step['id'], $statements)) {
            return $sink->first();
        }
    }
    return null;
};
// A database with no hostFactState: the step has no agent to ask.
$error = $run();
$t->check('the upgrade succeeds without hostFactState: ' . $error, null === $error
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
        . " AND TABLE_NAME = 'inventory' AND COLUMN_NAME = 'iObservedAt'")->fetchColumn());
$pdo->exec('ALTER TABLE `inventory` DROP COLUMN `iObservedAt`');
$pdo->exec(portableCreate($pdo, $manifest['hostFactState']['create']));
$pdo->exec("INSERT INTO `hostFactState` (`hfsHostID`, `hfsKind`, `hfsHash`) VALUES"
    . " (1, 'inventory', 'aaaa'), (2, 'inventory', 'bbbb'), (1, 'directory', 'cccc'), (1, 'software:linux', 'dddd')");
$hashes = static function () use ($pdo): array {
    return $pdo->query('SELECT `hfsHash` FROM `hostFactState` ORDER BY `hfsID`')->fetchAll(\PDO::FETCH_COLUMN);
};
$error = $run();
$t->check('the upgrade succeeds: ' . $error, null === $error);
$t->check('the new column empties each inventory hash and no other, got ' . json_encode($hashes()),
    ['', '', 'cccc', 'dddd'] === $hashes());
$pdo->exec("UPDATE `hostFactState` SET `hfsHash` = 'eeee' WHERE `hfsKind` = 'inventory'");
$pdo->exec("INSERT INTO `hosts` (`hostName`) VALUES ('new-host')");
$pdo->exec("INSERT INTO `groups` (`groupName`) VALUES ('new-group')");
$pdo->exec('INSERT INTO `inventory` (`iHostID`) VALUES (2)');
$id = $pdo->query('SELECT `peiServerID` FROM `peerExportIdentity`')->fetchColumn();
$t->check('the migration generates a 128-bit random server ID', is_string($id) && 1 === preg_match('/^[0-9a-f]{32}$/D', $id));
$t->check('legacy hosts, legacy groups and database-only inserts have unknown ownership',
    ['unknown', 'unknown'] === $pdo->query('SELECT `hostExportOrigin` FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_COLUMN)
    && ['unknown', 'unknown'] === $pdo->query('SELECT `groupExportOrigin` FROM `groups` ORDER BY `groupID`')->fetchAll(\PDO::FETCH_COLUMN));
$t->check('the migration does not give a new collection time to an old observation',
    null === $pdo->query('SELECT `iObservedAt` FROM `inventory` WHERE `iHostID` = 1')->fetchColumn());
$pdo->exec("UPDATE `inventory` SET `iObservedAt` = '2026-01-02 03:04:05' WHERE `iHostID` = 2");
$pdo->exec("UPDATE `inventory` SET `iSysserial` = 'replacement' WHERE `iHostID` = 2");
// The database cannot tell a hardware report from a tag, so it sets no time.
$t->check('an update of another column leaves the collection time', '2026-01-02 03:04:05' ===
    $pdo->query('SELECT `iObservedAt` FROM `inventory` WHERE `iHostID` = 2')->fetchColumn());
$alters = static function () use ($pdo): int {
    return (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_alter_table'")->fetch(\PDO::FETCH_NUM)[1];
};
$before = $alters();
$error = $run();
$t->check('replay keeps the same server ID and issues no ALTER: ' . $error, null === $error && $before === $alters()
    && [$id] === $pdo->query('SELECT `peiServerID` FROM `peerExportIdentity`')->fetchAll(\PDO::FETCH_COLUMN));
$t->check('replay leaves the hash an agent sent after the upgrade', ['eeee', 'eeee', 'cccc', 'dddd'] === $hashes());
$t->finish();
