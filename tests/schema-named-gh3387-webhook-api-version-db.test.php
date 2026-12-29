<?php
/**
 * The named schema step gh3387-webhook-api-version adds
 * webhookEndpoints.wepApiVersion (ADR 0051).
 *
 * THE RISK. A webhook made before the step must keep the body it gets today,
 * so its row must read v1. And a second run must not issue the ALTER again.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff: a webhook row exists, the step runs twice. The row and
 * a new row read v1. The column is the one the manifest declares. The second
 * run issues no ALTER.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3387-webhook-api-version-db.test.php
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
    echo "SKIP schema gh3387 webhook api version: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-named-gh3387-webhook-api-version-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

// The shipped steps, not a fixture.
Schema::$namedFile = null;
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh3387-webhook-api-version' === $candidate['id']) {
        $step = $candidate;
    }
}
$t->check('the step gh3387-webhook-api-version is there', null !== $step);
if (null === $step) {
    $t->finish();
}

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

$insert = static function ($name) use ($pdo) {
    $pdo->exec(
        "INSERT INTO `webhookEndpoints` (`wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretEnc`)"
        . " VALUES (1, '$name', 'https://example.com/', '[]', 'x')"
    );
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

$insert('before');
$err = $runStep();
$t->check('the step runs: ' . (string)$err, null === $err);
$insert('after');
$t->check(
    'a webhook from before the step and a new one read v1',
    ['before' => 'v1', 'after' => 'v1'] === $pdo->query(
        'SELECT `wepName`, `wepApiVersion` FROM `webhookEndpoints` ORDER BY `wepID`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR)
);
$columns = $pdo->query(
    "SELECT COLUMN_NAME, CONCAT(COLUMN_TYPE, IF('NO' = IS_NULLABLE, ' NOT NULL', ''),"
    . " ' DEFAULT \\'', TRIM(BOTH '\\'' FROM COLUMN_DEFAULT), '\\'') FROM information_schema.COLUMNS"
    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'webhookEndpoints' ORDER BY ORDINAL_POSITION"
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$manifest = (require dirname(__DIR__) . '/packages/web/commons/schema-expected.php')['tables']['webhookEndpoints'];
$t->check(
    'the column is the one of the manifest: ' . $columns['wepApiVersion'],
    $columns['wepApiVersion'] === ($manifest['columns']['wepApiVersion'] ?? '')
    && array_keys($columns) === array_keys($manifest['columns'])
);
$before = $alters();
$err = $runStep();
$t->check('a second run succeeds: ' . (string)$err, null === $err);
$t->check('a second run issues no ALTER', $before === $alters());

$t->finish();
