<?php

/** Migrates an existing snapin job through the native named-schema adapter. */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task-order schema link: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('schema-task-order-link-db');
$test = new FogChecks();
$name = 'fog_task_order_schema_' . getmypid();
$user = getenv('FOG_TEST_USER') ?: 'root';
$password = getenv('FOG_TEST_PASS') ?: '';
$server = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
$admin = new \PDO($server, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$name`");
register_shutdown_function(static function () use ($admin, $name): void {
    $admin->exec("DROP DATABASE `$name`");
});

putenv('FOG_DIRECTORY_TEST_DB=' . $name);
$pdo = new \PDO(directoryTestDsn($name), $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
directoryTestBindPdodb($pdo);
$pdo->exec('CREATE TABLE snapinJobs (sjID INT PRIMARY KEY, sjHostID INT, sjStateID INT)');
$pdo->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (1, 10, 1)');

$file = dirname(__DIR__) . '/packages/web/commons/schema-named/gh4596-snapin-job-task.php';
$step = require $file;
$run = $step['run'];
$statements = $run();
$test->check('one ALTER for the missing link and index', is_array($statements) && 1 === count($statements));
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
$test->check('the original job stays unbound', null === $pdo->query('SELECT sjTaskID FROM snapinJobs WHERE sjID = 1')->fetchColumn());
$test->check('rerunning the named step makes no changes', [] === $run());

$pdo->exec('UPDATE snapinJobs SET sjTaskID = 15 WHERE sjID = 1');
$pdo->exec('ALTER TABLE snapinJobs DROP INDEX sjTaskID');
$repair = $run();
$test->check('a missing index does not recreate the link column', ['ALTER TABLE `snapinJobs` ADD INDEX `sjTaskID` (`sjTaskID`)'] === $repair);
foreach ($repair as $sql) {
    $pdo->exec($sql);
}
$test->check('the association survives index repair', 15 === (int)$pdo->query('SELECT sjTaskID FROM snapinJobs WHERE sjID = 1')->fetchColumn());
$test->check('rerunning after repair makes no changes', [] === $run());
$test->finish();
