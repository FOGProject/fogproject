<?php
/**
 * A scratch database for the snapin software backend tests (#2793).
 *
 * Builds every manifest table, with `software` in its pre-559 shape, then
 * runs the REAL schema steps 559 (the five columns and their keys) and 560
 * (the two foreign keys) from commons/schema.php. So a test that includes
 * this file runs against the table the upgrade produces, and the two steps
 * are exercised by every one of them.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it. The including test
 * names FOG_TEST_DSN, which is what puts it in the runner's database chain.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS).
 */

require_once __DIR__ . '/directory-db-connect.php';
require_once __DIR__ . '/fog-schema-collector.php';
/**
 * Creates the database and returns what a test needs.
 *
 * @param string $slug the test's name, for the database: fog_<slug>_<pid>
 *
 * @return array [admin PDO, application PDO, database name]
 */
function swSnapinFixture($slug)
{
    // Per-run name (#2532). The creating process drops it at the end.
    $db = 'fog_' . $slug . '_' . getmypid();
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $user = false === $user ? 'root' : $user;
    $pass = false === $pass ? '' : $pass;
    $admin = new \PDO(
        preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
        $user,
        $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
    $admin->exec("CREATE DATABASE `$db`");
    // directoryTestBindPdodb() names the application's database from this,
    // and SchemaReconciler reads the constraints of the database it names.
    putenv('FOG_DIRECTORY_TEST_DB=' . $db);
    register_shutdown_function(static function () use ($admin, $db) {
        try {
            $admin->exec("DROP DATABASE IF EXISTS `$db`");
        } catch (\Throwable $e) {
            fwrite(STDERR, 'cannot drop ' . $db . ': ' . $e->getMessage() . "\n");
        }
    });
    $pdo = new \PDO(
        directoryTestDsn($db),
        $user,
        $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true
        ]
    );
    $root = dirname(__DIR__, 2);
    $manifest = require $root . '/packages/web/commons/schema-expected.php';
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($manifest['tables'] as $table => $spec) {
        if (empty($spec['create'])) {
            continue;
        }
        $create = $spec['create'];
        if ('software' === $table) {
            // The pre-559 shape: no snapin columns and no keys on them.
            $create = preg_replace(
                '/ `swInstallSnapinID`.*?(?=PRIMARY KEY \(`swID`\))/',
                ' ',
                $create
            );
            $create = str_replace(
                ', KEY `swInstallSnapinID` (`swInstallSnapinID`), '
                . 'KEY `swUninstallSnapinID` (`swUninstallSnapinID`)',
                '',
                $create
            );
        }
        $pdo->exec(portableCreate($pdo, $create));
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $pdo->exec("SET SESSION sql_mode=''");
    return [$admin, $pdo, $db];
}

/**
 * Runs schema steps 559 and 560 against the scratch database.
 *
 * Call after directoryTestBindPdodb(): step 560 reaches the database through
 * SchemaReconciler, which uses the application's connection.
 *
 * @param PDO    $pdo the application connection
 * @param string $db  the scratch database name
 *
 * @return void
 */
function swSnapinRunSteps(\PDO $pdo, $db)
{
    $root = dirname(__DIR__, 2);
    $steps = fogCollectSchemaSteps(
        $root . '/packages/web/commons/schema.php',
        $db,
        560
    );
    $add = $steps[558] ?? null;
    if (!is_array($add)
        || false === strpos(implode("\n", $add), 'swInstallSnapinID')
        || !is_callable($steps[559] ?? null)
    ) {
        fwrite(STDERR, "FAIL: schema 559 must be the snapin columns, 560 the keys\n");
        exit(1);
    }
    foreach ($add as $sql) {
        $pdo->exec($sql);
    }
    $steps[559]();
}
