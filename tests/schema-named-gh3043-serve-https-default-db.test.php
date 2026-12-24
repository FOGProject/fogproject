<?php
/**
 * The named schema step gh3043-serve-https-default makes a NEW storage node
 * serve images over HTTPS (#3043, ADR 0046).
 *
 * THE RISK. The step must move only the column default. An ALTER that
 * restates the column (MODIFY), or an UPDATE, would flip every node an
 * administrator already set, so an upgrade would switch a live node to HTTPS
 * with no pin behind it. A step that runs its ALTER on every update would
 * also rebuild the table each time. And a new node must really get the
 * default, through each path that makes one.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff (as the upgrade rehearsal builds it):
 *  - a node row with ngmServeHttps = 0 and one with 1 exist before the step;
 *  - the step runs. Both rows keep their value. The column default is 1;
 *  - an INSERT that names only the required columns gets 1;
 *  - a second run issues no ALTER (Com_alter_table does not move) and
 *    SHOW CREATE TABLE is what it was;
 *  - a node record built the way the storage-node installer builds it
 *    (NodeRecordRules::newRecord, plainInsert, save) has serveHttps = 1.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3043-serve-https-default-db.test.php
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
    echo "SKIP schema gh3043 serve https default: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-named-gh3043-serve-https-default-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;
use FOG\Items\StorageNode;
use FOG\Net\NodeRecordRules;

$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

// The shipped steps, not a fixture.
Schema::$namedFile = null;
$steps = Schema::namedSteps();
$step = null;
foreach ($steps as $candidate) {
    if ('gh3043-serve-https-default' === $candidate['id']) {
        $step = $candidate;
    }
}
$t->check('schema-named.php carries the step gh3043-serve-https-default', null !== $step);
if (null === $step) {
    $t->finish();
}
$t->check('the step has no requires', [] === ($step['requires'] ?? []));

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
$pdo->exec('SET SESSION sql_mode=' . $pdo->quote($serverMode));

$defaultOf = static function () use ($pdo): string {
    return (string)$pdo->query(
        "SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
        . "AND TABLE_NAME = 'nfsGroupMembers' AND COLUMN_NAME = 'ngmServeHttps'"
    )->fetchColumn();
};
$create = static function () use ($pdo): string {
    $row = $pdo->query('SHOW CREATE TABLE `nfsGroupMembers`')->fetch(\PDO::FETCH_NUM);
    return (string)preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$row[1]);
};
$alters = static function () use ($pdo): int {
    return (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_alter_table'")->fetch(\PDO::FETCH_NUM)[1];
};
$runStep = static function () use ($step, $exec, $sink): ?string {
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

$t->check('before the step, a new node defaults to 0', '0' === $defaultOf());
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, "
    . "`ngmFTPPath`, `ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`, `ngmServeHttps`) VALUES "
    . "('off', '0', 1, '/a', '/a', '10.0.0.1', '1', 'u', 'p', 0), ('on', '0', 1, '/b', '/b', '10.0.0.2', '1', 'u', 'p', 1)"
);

$err = $runStep();
$t->check('the step runs: ' . (string)$err, null === $err);
$t->check('the column default is 1', '1' === $defaultOf());
$kept = $pdo->query(
    "SELECT ngmMemberName, ngmServeHttps FROM nfsGroupMembers "
    . "WHERE ngmMemberName IN ('off', 'on', 'DefaultMember') ORDER BY ngmMemberName"
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'an existing node keeps its value (0 stays 0, 1 stays 1, the installer\'s own row stays 0)',
    ['DefaultMember' => '0', 'off' => '0', 'on' => '1'] === array_map('strval', $kept)
);

$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, "
    . "`ngmFTPPath`, `ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`) VALUES "
    . "('fresh', '0', 1, '/c', '/c', '10.0.0.3', '1', 'u', 'p')"
);
$t->check(
    'an INSERT that names only the required columns gets 1',
    '1' === (string)$pdo->query("SELECT ngmServeHttps FROM nfsGroupMembers WHERE ngmMemberName = 'fresh'")->fetchColumn()
);

$before = $create();
$altersBefore = $alters();
$err = $runStep();
$t->check('a second run succeeds: ' . (string)$err, null === $err);
$t->check('a second run issues no ALTER', $altersBefore === $alters());
$t->check('a second run leaves SHOW CREATE TABLE as it was', $before === $create());

// The storage-node installer's record (create_update_node.php registerNewNode).
$node = NodeRecordRules::newRecord(
    ['path' => '/images', 'ftppath' => '/images', 'user' => 'u', 'pass' => 'p'],
    '10.0.0.9',
    'installed',
    1
);
// plainInsert() is the FOGController method create_update_node.php calls.
// phpstan resolves newRecord()'s docblock class without that method, so the
// call goes through call_user_func().
call_user_func([$node, 'plainInsert']);
$saved = call_user_func([$node, 'save']);
$t->check('the installer record saves', (bool)$saved);
$row = $pdo->query("SELECT ngmServeHttps FROM nfsGroupMembers WHERE ngmMemberName = 'installed'")->fetchColumn();
$t->check('the installer record has serveHttps = 1', '1' === (string)$row);

$t->finish();
