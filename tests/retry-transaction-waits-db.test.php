<?php
/**
 * PDODB::retryTransaction() waits before it runs a transaction again (#4747).
 *
 * Two requests that deadlock and run again at once can meet again each time.
 * So each new run comes after a random wait, with no transaction open. An
 * error that no new run can help goes to the caller with no wait.
 *
 * retryTransaction() calls usleep() unqualified, so PHP finds the function
 * below first. It records each wait and does not sleep.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_retry_waits_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/retry-transaction-waits-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

namespace FOG\Db {
    /**
     * Stands in for usleep() in FOG\Db.
     *
     * @param int $microseconds the wait that is recorded
     *
     * @return void
     */
    function usleep($microseconds)
    {
        $GLOBALS['waits'][] = [
            $microseconds,
            \FogTestHarness::getStatic('FOGBase', 'DB')->hasActiveTransaction()
        ];
    }
}

namespace {
    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP retry transaction waits DB: FOG_TEST_DSN not set\n";
        exit(0);
    }

    require __DIR__ . '/lib/directory-db-connect.php';

    /**
     * The waits since the last call, each as [microseconds, open transaction].
     *
     * @return array
     */
    function retryWaitsTaken()
    {
        $waits = $GLOBALS['waits'] ?? [];
        $GLOBALS['waits'] = [];
        return $waits;
    }

    FogTestHarness::boot('retry-transaction-waits-db');
    FogTestHarness::fakeDb();

    // Per-run name (#2532). directoryTestPdo() reads it from here.
    $db = 'fog_retry_waits_test_' . getmypid();
    putenv("FOG_DIRECTORY_TEST_DB=$db");
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $admin = new \PDO(
        preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
    $admin->exec("CREATE DATABASE `$db`");
    register_shutdown_function(static function () use ($admin, $db) {
        $admin->exec("DROP DATABASE IF EXISTS `$db`");
    });
    $admin->exec("CREATE TABLE `$db`.`tx` (`id` INT PRIMARY KEY) ENGINE=InnoDB");
    directoryTestBindPdodb(directoryTestPdo());
    $DB = FogTestHarness::getStatic('FOGBase', 'DB');

    /*
     * Runs work that writes a row and then fails with $errno on its first
     * $losses runs. Gives [value, error number, runs, waits, open]: $waits is
     * in microseconds, and $open says whether a transaction was open during
     * one of them.
     */
    $run = static function ($errno, $losses, $outer = false) use ($DB) {
        $runs = 0;
        $work = static function () use ($DB, $errno, $losses, &$runs) {
            $runs++;
            $DB->query('INSERT INTO `tx` (`id`) VALUES (1)');
            if ($runs <= $losses) {
                $e = new \PDOException("forced error $errno");
                $e->errorInfo = ['HY000', $errno, 'forced'];
                throw $e;
            }
            $DB->query('DELETE FROM `tx`');
            return 'done';
        };
        $value = $error = null;
        try {
            $value = $outer
                ? $DB->transaction(static function () use ($DB, $work) {
                    return $DB->retryTransaction($work);
                })
                : $DB->retryTransaction($work);
        } catch (\PDOException $e) {
            $error = $e->errorInfo[1] ?? $e->getMessage();
        }
        $waits = retryWaitsTaken();
        return [$value, $error, $runs, array_column($waits, 0), in_array(true, array_column($waits, 1), true)];
    };
    $inRange = static function (array $waits) {
        return 2 === count($waits)
            && $waits[0] >= 20000 && $waits[0] <= 100000
            && $waits[1] >= 40000 && $waits[1] <= 200000;
    };

    $t = new FogChecks();

    foreach ([1213, 1020] as $errno) {
        $first = $second = [];
        for ($i = 0; $i < 20; $i++) {
            $got = $run($errno, 2);
            list($value, $error, $runs, $waits, $open) = $got;
            $says = json_encode($got);
            $t->check("$errno twice: the third run gives its value: $says", ['done', null, 3] === [$value, $error, $runs]);
            $t->check("$errno twice: 20 to 100 ms, then 40 to 200 ms: $says", $inRange($waits));
            $t->check("$errno twice: no transaction is open during a wait: $says", !$open);
            $first[] = $waits[0] ?? null;
            $second[] = $waits[1] ?? null;
        }
        $t->check("$errno: the first wait is random: " . json_encode($first), count(array_unique($first)) > 1);
        $t->check("$errno: the second wait is random: " . json_encode($second), count(array_unique($second)) > 1);
    }

    $got = $run(1213, 99);
    $t->check(
        '1213 each time: three runs, two waits, and the error: ' . json_encode($got),
        [null, 1213, 3] === array_slice($got, 0, 3) && $inRange($got[3]) && !$got[4]
    );
    $got = $run(1062, 99);
    $t->check('1062: one run, no wait, and the error: ' . json_encode($got), [null, 1062, 1, [], false] === $got);
    $got = $run(1213, 99, true);
    $t->check(
        '1213 inside an open transaction: one run, no wait, and the error: ' . json_encode($got),
        [null, 1213, 1, [], false] === $got
    );

    $t->finish();
}
