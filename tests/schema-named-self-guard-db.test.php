<?php
/**
 * Every named schema step guards itself (#2894).
 *
 * THE RISK. Named steps from two branches run in whatever order the merged
 * file lists them, and a second updater may run a step that a first already
 * ran. So a step must not depend on a step from another branch, and a second
 * run of it must change nothing. A step that breaks either rule works in the
 * author's database and fails, or corrupts data, in another one.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff:
 *  1. Each step runs on its own copy of the cutoff, together with ONLY the
 *     steps it names in `requires` (and theirs), in file order. It must
 *     succeed. A step that needs a step it does not name fails here.
 *  2. Every step runs on one copy, in file order. Then each step runs a
 *     second time, one after the other. After each second run, every table
 *     (SHOW CREATE TABLE without the AUTO_INCREMENT counter, and CHECKSUM
 *     TABLE) must be what it was. A step that is not idempotent is named,
 *     with the tables it changed. The ledger table is not compared: the
 *     steps do not write it.
 *
 * The checker is proven on fixture steps first: a good pair passes, a step
 * that adds one to a setting on every run is reported, and a step that needs
 * a row another step seeds is reported until it names that step.
 *
 * The shipped commons/schema-named.php is checked last, on the cutoff built
 * by running the positional steps, as the upgrade rehearsal does. With no
 * step shipped, a realistic fixture step stands in, so the build and the
 * guard run every time. FOG_SELF_GUARD_NAMED_FILE reads another steps file
 * instead of the shipped one.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-self-guard-db.test.php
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
    echo "SKIP schema named self guard: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-named-self-guard-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();

$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

$guardDbs = ['fog_named_' . getmypid() . '_fx'];
register_shutdown_function(static function () use ($pdo, &$guardDbs) {
    foreach ($guardDbs as $name) {
        $pdo->exec("DROP DATABASE IF EXISTS `$name`");
    }
});

/**
 * Copy every table of $from, with its rows, into a new database $to.
 */
$guardClone = static function (string $from, string $to) use ($pdo, &$guardDbs) {
    $guardDbs[] = $to;
    $pdo->exec("DROP DATABASE IF EXISTS `$to`");
    $pdo->exec("CREATE DATABASE `$to`");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $tables = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$from' AND TABLE_TYPE = 'BASE TABLE'"
    )->fetchAll(\PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->exec("CREATE TABLE `$to`.`$table` LIKE `$from`.`$table`");
        $pdo->exec("INSERT INTO `$to`.`$table` SELECT * FROM `$from`.`$table`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
};

/**
 * What a database holds, for one comparison: each table's definition
 * (without the AUTO_INCREMENT counter, which a duplicate INSERT IGNORE moves)
 * and its checksum. The ledger is left out.
 */
$guardSnapshot = static function (string $db) use ($pdo): array {
    $out = [];
    $tables = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db' AND TABLE_TYPE = 'BASE TABLE'"
    )->fetchAll(\PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        if ('schemaNamedSteps' === $table) {
            continue;
        }
        $create = (string)$pdo->query("SHOW CREATE TABLE `$db`.`$table`")->fetch(\PDO::FETCH_NUM)[1];
        $create = preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
        $sum = $pdo->query("CHECKSUM TABLE `$db`.`$table`")->fetch(\PDO::FETCH_ASSOC)['Checksum'];
        $out[$table] = $create . '|' . $sum;
    }
    return $out;
};

/**
 * Run steps in the given order against the database the connection is in.
 *
 * @return string|null The first error, or null.
 */
$guardRun = static function (array $steps) use ($exec, $sink): ?string {
    // The codes _runStatement() tolerates. A step that guards itself never
    // reaches one: the real runner hides the failure, so a guard that did not
    // hold would pass here too. The code is reset before each statement, so
    // the one read afterwards is this statement's own (PDODB sets errorCode on
    // a failed query and never clears it). A callable's inner queries count.
    $skip = [1050, 1054, 1060, 1061, 1062, 1091];
    $db = FogTestHarness::getStatic('FOGBase', 'DB');
    // Read through a function: the query inside the statement sets it.
    $codeOf = static function ($handle): int {
        return (int)$handle->errorCode;
    };
    foreach ($steps as $step) {
        // As runNamedSteps() does: the guard reads the columns as they are.
        \FOG\Db\DatabaseManager::forgetTableColumns();
        $statements = $step['run']();
        foreach ($statements as $statement) {
            $sink->reset();
            $db->errorCode = false;
            if (!$exec($statement, $step['id'], $statements)) {
                return $sink->first();
            }
            $code = $codeOf($db);
            if (in_array($code, $skip, true)) {
                return sprintf(
                    'step %s hit %d on a statement: its guard did not hold',
                    $step['id'],
                    $code
                );
            }
        }
    }
    return null;
};

/**
 * The step at $index and every step it requires, directly or not, in file
 * order.
 */
$guardClosure = static function (array $steps, int $index): array {
    $byId = [];
    foreach ($steps as $i => $step) {
        $byId[$step['id']] = $i;
    }
    $want = [];
    $walk = static function (int $i) use (&$walk, &$want, $steps, $byId) {
        if (isset($want[$i])) {
            return;
        }
        $want[$i] = true;
        foreach ($steps[$i]['requires'] ?? [] as $need) {
            if (isset($byId[$need])) {
                $walk($byId[$need]);
            }
        }
    };
    $walk($index);
    ksort($want);
    return array_map(static function ($i) use ($steps) {
        return $steps[$i];
    }, array_keys($want));
};

/**
 * Every way the named steps fail to guard themselves, on the database $base.
 *
 * @return array A list of strings.
 */
$guardProblems = static function (string $base, array $steps) use ($pdo, $guardClone, $guardSnapshot, $guardRun, $guardClosure): array {
    $problems = [];
    // 1. Each step, with only its requires.
    foreach ($steps as $i => $step) {
        $db = $base . '_g' . $i;
        $guardClone($base, $db);
        namedUseDatabase($pdo, $db);
        $err = $guardRun($guardClosure($steps, $i));
        $pdo->exec("DROP DATABASE `$db`");
        if (null !== $err) {
            $problems[] = sprintf(
                'step %s does not run from the cutoff with only its requires: %s',
                $step['id'],
                $err
            );
        }
    }
    // 2. All steps in file order, then each one a second time.
    $db = $base . '_gall';
    $guardClone($base, $db);
    namedUseDatabase($pdo, $db);
    $err = $guardRun($steps);
    if (null !== $err) {
        $problems[] = 'the steps do not run together in file order: ' . $err;
    } else {
        $before = $guardSnapshot($db);
        foreach ($steps as $step) {
            $err = $guardRun([$step]);
            if (null !== $err) {
                $problems[] = sprintf('step %s fails when it runs a second time: %s', $step['id'], $err);
                break;
            }
            $after = $guardSnapshot($db);
            $changed = [];
            foreach ($after as $table => $state) {
                if (($before[$table] ?? null) !== $state) {
                    $changed[] = $table;
                }
            }
            if ($changed) {
                $problems[] = sprintf(
                    'step %s changes %s when it runs a second time',
                    $step['id'],
                    implode(', ', $changed)
                );
            }
            $before = $after;
        }
    }
    $pdo->exec("DROP DATABASE `$db`");
    return $problems;
};

// The fixture cutoff: a settings table with one row and an empty seeds table.
$fixtureDb = $guardDbs[0];
$pdo->exec("DROP DATABASE IF EXISTS `$fixtureDb`");
$pdo->exec("CREATE DATABASE `$fixtureDb`");
namedUseDatabase($pdo, $fixtureDb);
$pdo->exec('CREATE TABLE `globalSettings` (`settingKey` varchar(64) NOT NULL, `settingValue` int NOT NULL, PRIMARY KEY (`settingKey`))');
$pdo->exec('CREATE TABLE `seeds` (`k` varchar(10) NOT NULL, `v` int NOT NULL, PRIMARY KEY (`k`))');
$pdo->exec("INSERT INTO `globalSettings` VALUES ('k', 1)");

$good = [
    [
        'id' => 'gh1-table',
        'run' => function (): array {
            return [
                'CREATE TABLE IF NOT EXISTS `t1` (`id` int NOT NULL, PRIMARY KEY (`id`))',
                'INSERT IGNORE INTO `t1` VALUES (1)',
            ];
        },
    ],
    [
        'id' => 'gh2-row',
        'requires' => ['gh1-table'],
        'run' => function (): array {
            return ['INSERT IGNORE INTO `t1` VALUES (2)'];
        },
    ],
];
$t->check(
    'fixture: two steps that guard themselves have no problem',
    [] === $guardProblems($fixtureDb, $good)
);

$bump = [
    [
        'id' => 'gh3-bump',
        'run' => function (): array {
            return ["UPDATE `globalSettings` SET `settingValue` = `settingValue` + 1 WHERE `settingKey` = 'k'"];
        },
    ],
];
$got = $guardProblems($fixtureDb, $bump);
$t->check(
    'fixture: a step that adds one to a setting on every run is reported, with the table',
    1 === count($got) && false !== strpos($got[0], 'gh3-bump') && false !== strpos($got[0], 'globalSettings')
);

$derived = static function (array $requires): array {
    return [
        [
            'id' => 'gh1-seed',
            'run' => function (): array {
                return ["INSERT IGNORE INTO `seeds` VALUES ('a', 5)"];
            },
        ],
        array_merge(
            ['id' => 'gh4-derived'],
            $requires ? ['requires' => $requires] : [],
            [
                'run' => function (): array {
                    // Without the seeded row the subquery is NULL, and a strict
                    // server refuses NULL in the NOT NULL column (1048).
                    return [
                        "INSERT INTO `globalSettings` (`settingKey`, `settingValue`)"
                        . " SELECT 'derived', (SELECT `v` FROM `seeds` WHERE `k` = 'a') FROM DUAL"
                        . " WHERE NOT EXISTS (SELECT 1 FROM `globalSettings` WHERE `settingKey` = 'derived')",
                    ];
                },
            ]
        ),
    ];
};
$got = $guardProblems($fixtureDb, $derived([]));
$t->check(
    'fixture: a step that needs a row another step seeds, and does not name it, is reported',
    1 === count($got) && false !== strpos($got[0], 'gh4-derived') && false !== strpos($got[0], 'only its requires')
);
$t->check(
    'fixture: the same step passes once it names the step',
    [] === $guardProblems($fixtureDb, $derived(['gh1-seed']))
);

$got = $guardProblems($fixtureDb, [[
    'id' => 'gh5-broken',
    'run' => function (): array {
        return ['THIS IS NOT SQL'];
    },
]]);
$t->check('fixture: a statement that is not SQL fails the step', count($got) >= 1 && false !== strpos($got[0], 'gh5-broken'));
namedUseDatabase($pdo, $fixtureDb);

// The shipped steps, on the real cutoff. FOG_SELF_GUARD_NAMED_FILE points the
// read at another steps file, to try this path with a step that is not shipped.
// With no shipped step, a fixture step stands in, so the cutoff build and the
// guard run on every CI run. One build of the cutoff, shared by every check.
$envFile = getenv('FOG_SELF_GUARD_NAMED_FILE');
if (false !== $envFile && '' !== $envFile) {
    Schema::$namedFile = $envFile;
} else {
    Schema::$namedFile = null;
}
$shipped = Schema::namedSteps();
$source = 'every shipped named step';
if (!$shipped) {
    $files = [namedFixture(namedRealisticSteps())];
    $shipped = Schema::namedSteps();
    $source = 'the fixture named step';
}

// schema.php names constants the installer defines (TFTP_HOST, STORAGE_* ...).
// schema-placeholders.php holds the one copy of that discovery. The collector
// is NOT loaded: its stub classes (a global Schema among them) stay declared,
// and a bare `Schema::x()` in a step would reach a stub here and fatal only in
// production.
require_once __DIR__ . '/lib/schema-placeholders.php';
fogDefineSchemaPlaceholders(dirname(__DIR__) . '/packages/web/commons/schema.php');

// The cutoff is built with sql_mode cleared: a strict session refuses old
// positional steps (1292 at step 320), and this test is not about those.
// The named steps then run in the server's own mode, which is the mode the
// real updater runs them in (PDODB no longer clears it, GH-1245), so a step
// that only works without strict mode fails here and not on a user's server.
$serverMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$pdo->exec("SET SESSION sql_mode=''");
// A non-strict server would let a step that needs no strict mode pass here, so
// the test refuses to stand in for the server's own mode when it is lax.
$t->check(
    "the server sql_mode is strict (found: '$serverMode')",
    1 === preg_match('/STRICT_(TRANS|ALL)_TABLES/', $serverMode)
);

require_once __DIR__ . '/lib/rehearsal-runner.php';
$base = 'fog_named_' . getmypid();
namedUseDatabase($pdo, $base);
$built = (new RehearsalRunner())->run(0, FOG_SCHEMA);
$t->check(
    'the positional steps build the cutoff: ' . implode('; ', $built['errors']),
    [] === $built['errors'] && FOG_SCHEMA === $built['landed']
);
$pdo->exec('SET SESSION sql_mode=' . $pdo->quote($serverMode));
$problems = $guardProblems($base, $shipped);
$t->check(
    "$source guards itself" . ($problems ? ': ' . implode('; ', $problems) : ''),
    [] === $problems
);
foreach ($files ?? [] as $f) {
    unlink($f);
}
Schema::$namedFile = null;

$t->finish();
