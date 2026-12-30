<?php
/**
 * What the metrics need of the schema (ADR 0067 D6, D7).
 *
 * Runs the shipped schema steps on a scratch database, then checks:
 *
 * - MetricsCounts::STATES and ::TYPES hold a word for each task state and
 *   task type that the steps ship, and for nothing else. A step that adds a
 *   task type fails here until the type has a word;
 * - the step gh3290-agent-checkin-index adds one index, and a second run
 *   changes nothing.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/api-metrics-schema-db.test.php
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
    echo "SKIP api metrics schema: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Items\Schema;
use FOG\Router\MetricsCounts;

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';
FogTestHarness::boot('api-metrics-schema-db');
$pdo = namedDbOpen();
$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
Schema::$namedFile = null;

require_once __DIR__ . '/lib/schema-placeholders.php';
fogDefineSchemaPlaceholders(dirname(__DIR__) . '/packages/web/commons/schema.php');
$pdo->exec("SET SESSION sql_mode=''");
require_once __DIR__ . '/lib/rehearsal-runner.php';
namedUseDatabase($pdo, 'fog_named_' . getmypid());
$built = (new RehearsalRunner())->run(0, FOG_SCHEMA);
$t->check('the positional steps run: ' . implode('; ', $built['errors']), [] === $built['errors'] && FOG_SCHEMA === $built['landed']);

$run = static function (array $step) use ($exec, $sink) {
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
$indexes = static function () use ($pdo) {
    return $pdo->query(
        "SELECT `INDEX_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() "
        . "AND `TABLE_NAME` = 'hostAgents' AND `COLUMN_NAME` = 'haCheckin'"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$own = null;
$t->check('hostAgents ships with no index on haCheckin', [] === $indexes());
foreach (Schema::namedSteps() as $step) {
    $error = $run($step);
    if (null !== $error) {
        $t->check("the step {$step['id']} runs: $error", false);
    }
    $own = 'gh3290-agent-checkin-index' === $step['id'] ? $step : $own;
}
$t->check('the step adds the index', null !== $own && ['idx_haCheckin'] === $indexes());
$alters = static function () use ($pdo) {
    return (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_alter_table'")->fetchAll(\PDO::FETCH_NUM)[0][1];
};
$before = $alters();
$t->check(
    'a second run changes nothing',
    null !== $own && null === $run($own) && $before === $alters() && ['idx_haCheckin'] === $indexes()
);

// The word of a shipped row is its name, except for these.
$other = [
    'Multi-Cast' => 'multicast',
    'Memtest86+' => 'memtest86',
    'Deploy - No Snapins' => 'deploy_no_snapins',
    // The column holds 30 characters, so the server cuts the seeded name here.
    'Enroll Secure Boot (TEST - for' => 'enroll_secure_boot_test',
];
foreach (
    [
        'taskStates' => ['tsID', 'tsName', MetricsCounts::STATES],
        'taskTypes' => ['ttID', 'ttName', MetricsCounts::TYPES]
    ] as $table => list($id, $name, $words)
) {
    $want = [];
    foreach ($pdo->query("SELECT `$id`, `$name` FROM `$table` ORDER BY `$id`")->fetchAll(\PDO::FETCH_KEY_PAIR) as $row => $text) {
        // Its ID is the next free one, so it has no word (ADR 0067).
        if ('No Report' !== $text) {
            // State 5 is seeded with the UK spelling. The word has the US one.
            $text = str_replace('celled', 'celed', $text);
            $want[(int)$row] = $other[$text] ?? trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower($text)), '_');
        }
    }
    $t->check(
        "each shipped row of $table has its word, and no word is left over: "
        . json_encode([array_diff_assoc($want, $words), array_diff_assoc($words, $want)]),
        count($want) > 5 && $want === $words
    );
    $t->check("two rows of $table do not share a word", count($words) === count(array_unique($words)));
}

$t->finish();
