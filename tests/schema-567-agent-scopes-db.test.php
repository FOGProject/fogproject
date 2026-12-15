<?php
/**
 * Schema 567 on a real server: the agent credential scopes (ADR 0052 D10).
 *
 * The real step is run against a scratch rolePermissions table. A role that
 * held host.create (or host.*) gains agent.enroll, one that held host.edit (or
 * host.*) gains agent.approve, and one that held host.delete, host.edit (or
 * host.*) gains agent.revoke. A role with only host.view gains nothing, and a
 * role with '*' needs nothing. Running the step twice adds no row.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/schema-567-agent-scopes-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 567 agent scopes: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/fog-schema-collector.php';

FogTestHarness::boot('schema-567-agent-scopes-db');
// The collector reads column lists through the application's database handle.
FogTestHarness::fakeDb();
$t = new FogChecks();

$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$serverDsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
// A per-run name (#2532): two runs at once must not share one database.
$database = 'fog_schema567_' . getmypid();
$admin = new \PDO($serverDsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE IF NOT EXISTS `' . $database . '`');
register_shutdown_function(static function () use ($admin, $database) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $database . '`');
});
$pdo = new \PDO(
    $serverDsn . ';dbname=' . $database,
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec($manifest['tables']['rolePermissions']['create']);

$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $database,
    567
);
$step = $steps[566] ?? null;
$t->check(
    'schema 567 is three INSERT IGNORE statements on rolePermissions',
    is_array($step) && 3 === count($step)
    && 3 === count(
        array_filter(
            $step,
            static function ($sql) {
                return 0 === strpos($sql, 'INSERT IGNORE INTO `rolePermissions`');
            }
        )
    )
);

// Role 1 creates hosts, 2 edits them, 3 deletes them, 4 only views them,
// 5 holds host.*, 6 holds '*', 7 holds image.create, 8 holds nothing but host.task.
$grants = [
    1 => ['host.create'],
    2 => ['host.edit'],
    3 => ['host.delete'],
    4 => ['host.view'],
    5 => ['host.*'],
    6 => ['*'],
    7 => ['image.create'],
    8 => ['host.task']
];
$insert = $pdo->prepare('INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (?, ?)');
foreach ($grants as $role => $perms) {
    foreach ($perms as $perm) {
        $insert->execute([$role, $perm]);
    }
}
foreach ((array)$step as $sql) {
    $pdo->exec($sql);
}

$held = static function ($role) use ($pdo) {
    $q = $pdo->prepare('SELECT `rpName` FROM `rolePermissions` WHERE `rpRoleID` = ? AND `rpName` LIKE \'agent.%\' ORDER BY `rpName`');
    $q->execute([$role]);
    $out = $q->fetchAll(\PDO::FETCH_COLUMN);
    $q->closeCursor();
    return $out;
};
$t->check('a role with host.create gains agent.enroll only', ['agent.enroll'] === $held(1));
$t->check('a role with host.edit gains agent.approve and agent.revoke', ['agent.approve', 'agent.revoke'] === $held(2));
$t->check('a role with host.delete gains agent.revoke only', ['agent.revoke'] === $held(3));
$t->check('a role with host.view gains nothing', [] === $held(4));
$t->check('a role with host.* gains all three', ['agent.approve', 'agent.enroll', 'agent.revoke'] === $held(5));
$t->check("a role with '*' gains nothing", [] === $held(6));
$t->check('a role with image.create gains nothing', [] === $held(7));
$t->check('a role with host.task gains nothing', [] === $held(8));

$before = (int)$pdo->query('SELECT COUNT(*) FROM `rolePermissions`')->fetchColumn();
foreach ((array)$step as $sql) {
    $pdo->exec($sql);
}
$t->check(
    'running the step again adds no row',
    $before === (int)$pdo->query('SELECT COUNT(*) FROM `rolePermissions`')->fetchColumn()
);

$t->finish();
