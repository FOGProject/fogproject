<?php
/**
 * PDODB::transaction() and the fault line for a refused statement, on a
 * real server.
 *
 * query() reports a refused statement on ->error and carries on, and its
 * error log ships off, so a caller that did not read ->error failed with
 * no trace (the WinGet cache deleting its own downloads, closed user
 * sessions never stored). This checks:
 *   - a refused statement writes one fault line naming the caller, the
 *     server's code, and the statement with quoted literals blanked;
 *   - the same failure from the same line is written once, not per call;
 *   - outside transaction() nothing throws, as before, and ->error is set;
 *   - transaction() commits, and rolls back on a refused statement or any
 *     exception, rethrowing THAT exception (not one from the logger);
 *   - a successful single-row read with no match keeps its empty result
 *     even when the logging settings are present;
 *   - a transaction() inside another is part of the outer one;
 *   - throwOnQueryError is back to its old value however a call ends.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_pdodb_tx_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/pdodb-transaction-and-faults-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP PDODB transaction DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

use FOG\Db\PDODB;

FogTestHarness::boot('pdodb-transaction-and-faults-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_pdodb_tx_test_' . getmypid();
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
// PDODB's own settings: native prepares, which is what refuses a repeated
// placeholder, and unbuffered.
$pdo = new \PDO(
    directoryTestDsn($db),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
$pdo->exec('CREATE TABLE tx (id INT PRIMARY KEY) ENGINE=InnoDB');
directoryTestBindPdodb($pdo);
$DB = FogTestHarness::getStatic('FOGBase', 'DB');

$faultDir = rtrim(FOG_LOG_DIR, '/') . '/faults';
@mkdir($faultDir, 0777, true);
$faults = function () use ($faultDir) {
    $text = '';
    foreach ((array)glob($faultDir . '/*.log') as $file) {
        $text .= (string)file_get_contents($file);
    }
    return $text;
};
$rows = function () use ($admin, $db) {
    return (int)$admin->query("SELECT COUNT(*) FROM `$db`.tx")->fetchColumn();
};

$t = new FogChecks();

// An empty locking read during administrative maintenance release (#3146).
$pdo->exec('CREATE TABLE globalSettings (settingKey VARCHAR(64) PRIMARY KEY, settingValue VARCHAR(64))');
$pdo->exec("INSERT INTO globalSettings VALUES ('FOG_LOG_ERROR', '0')");
FogTestHarness::setStatic('FOGBase', '_schemaCurrent', true);
$noRow = $DB->transaction(static function () use ($DB) {
    return $DB->query('SELECT id FROM tx WHERE id = 42 FOR UPDATE')->fetch()->get();
});
FogTestHarness::setStatic('FOGBase', '_schemaCurrent', null);
$t->check('an empty locking read returns false with logging configured', false === $noRow);

// ------------------------------------------------------- the fault line

/**
 * A caller the fault line must name.
 *
 * @param PDODB $DB the database
 *
 * @return PDODB
 */
function refusesARepeatedPlaceholder($DB)
{
    return $DB->query("SELECT :a, :a, 'hunter2'", [], [':a' => 1]);
}

for ($i = 0; $i < 3; $i++) {
    $res = refusesARepeatedPlaceholder($DB);
}
$t->check('outside transaction(), a refused statement still does not throw', true);
$t->check('and ->error says it failed', false !== $res->error);
$log = $faults();
$lines = array_values(array_filter(
    explode("\n", $log),
    function ($l) {
        return false !== strpos($l, 'refusesARepeatedPlaceholder');
    }
));
$t->check('a refused statement writes a fault line naming its caller', 1 <= count($lines));
$t->check('the same failure from the same line is written once, not per call', 1 === count($lines));
$line = $lines[0] ?? '';
$t->check('the line names the file and line it came from', 1 === preg_match('/Query failed at \S+\.php:\d+ /', $line));
$t->check('the line carries the server\'s message', false !== strpos($line, 'HY093'));
$t->check('the line shows the statement', false !== strpos($line, 'SELECT :a, :a'));
$t->check('a quoted literal in the statement is blanked', false === strpos($log, 'hunter2'));

// ------------------------------------------------------- transaction()

$DB->transaction(function () use ($DB) {
    $DB->query('INSERT INTO tx VALUES (1)');
});
$t->check('transaction() commits', 1 === $rows());

$thrown = null;
try {
    $DB->transaction(function () use ($DB) {
        $DB->query('INSERT INTO tx VALUES (2)');
        $DB->query('INSERT INTO tx VALUES (1)');
    });
} catch (\PDOException $e) {
    $thrown = $e;
}
$t->check('a refused statement inside transaction() throws', null !== $thrown);
$t->check(
    'the exception is the refused statement\'s, not a logger query\'s',
    null !== $thrown && false !== strpos($thrown->getMessage(), 'Duplicate entry')
);
$t->check('and everything before it is rolled back', 1 === $rows());

$thrown = null;
try {
    $DB->transaction(function () use ($DB) {
        $DB->query('INSERT INTO tx VALUES (3)');
        $DB->transaction(function () use ($DB) {
            $DB->query('INSERT INTO tx VALUES (4)');
        });
        throw new \RuntimeException('after the inner call');
    });
} catch (\RuntimeException $e) {
    $thrown = $e;
}
$t->check('any exception rolls back, and is rethrown as it was', null !== $thrown && 'after the inner call' === $thrown->getMessage());
$t->check('an inner transaction() is part of the outer one', 1 === $rows());

$t->check('throwOnQueryError is back to false afterward', false === PDODB::$throwOnQueryError);
$res = $DB->query('INSERT INTO tx VALUES (1)');
$t->check('and a refused statement after a transaction is swallowed again', false !== $res->error);

$t->check(
    'transaction() returns what its work returns',
    'done' === $DB->transaction(function () {
        return 'done';
    })
);

// ------------------------------------------------------- afterRollback()
// Audit::record() holds every DENIED row it writes inside a transaction, so
// the rollback that a refusal causes does not erase the record of it.

$has = function ($id) use ($admin, $db) {
    return 1 === (int)$admin->query("SELECT COUNT(*) FROM `$db`.tx WHERE id = " . (int)$id)->fetchColumn();
};
$t->check('afterRollback() outside a transaction holds nothing', false === PDODB::afterRollback(function () {
}));

$ran = 0;
$DB->transaction(function () use ($DB, &$ran) {
    PDODB::afterRollback(function () use (&$ran) {
        $ran++;
    });
    $DB->query('INSERT INTO tx VALUES (10)');
});
$t->check('a COMMIT drops the held work', 0 === $ran && $has(10));

$heldInside = null;
$thrown = null;
try {
    $DB->transaction(function () use ($DB, &$heldInside) {
        $DB->query('INSERT INTO tx VALUES (11)');
        PDODB::afterRollback(function () use ($DB, &$heldInside) {
            $DB->query('INSERT INTO tx VALUES (12)');
            // A row the replay writes is outside any transaction, so it
            // is not held a second time.
            $heldInside = PDODB::afterRollback(function () {
            });
        });
        throw new \RuntimeException('refused');
    });
} catch (\RuntimeException $e) {
    $thrown = $e;
}
$t->check('a ROLLBACK rethrows the original exception', null !== $thrown && 'refused' === $thrown->getMessage());
$t->check('a ROLLBACK runs the held work after it, and its write stays', !$has(11) && $has(12));
$t->check('the held work runs outside any transaction', false === $heldInside);

// Nested: only the outermost call commits, rolls back, or runs the work.
$ran = 0;
try {
    $DB->transaction(function () use ($DB, &$ran) {
        $DB->transaction(function () use (&$ran) {
            PDODB::afterRollback(function () use (&$ran) {
                $ran++;
            });
        });
        throw new \RuntimeException('outer, after the inner call ran ' . $ran);
    });
} catch (\RuntimeException $e) {
    $thrown = $e;
}
$t->check(
    'work held in an inner call does not run when the inner call returns, and runs once when the outer rolls back',
    1 === $ran && 'outer, after the inner call ran 0' === $thrown->getMessage()
);
$ran = 0;
$DB->transaction(function () use ($DB, &$ran) {
    $DB->transaction(function () use (&$ran) {
        PDODB::afterRollback(function () use (&$ran) {
            $ran++;
        });
    });
});
$t->check('work held in an inner call is dropped when the outer commits', 0 === $ran);

// A daemon keeps one connection for weeks: work from one transaction never
// runs at the end of the next one.
$ran = [];
$DB->transaction(function () use (&$ran) {
    PDODB::afterRollback(function () use (&$ran) {
        $ran[] = 'first';
    });
});
try {
    $DB->transaction(function () use (&$ran) {
        PDODB::afterRollback(function () use (&$ran) {
            $ran[] = 'second';
        });
        throw new \RuntimeException('second refused');
    });
} catch (\RuntimeException $e) {
}
try {
    $DB->transaction(function () {
        throw new \RuntimeException('third refused');
    });
} catch (\RuntimeException $e) {
}
$t->check(
    'two transactions on one connection: only the one that rolled back runs its own work, once [' . json_encode($ran) . ']',
    ['second'] === $ran
);

// A held write that fails must not replace the refusal, nor stop the rest.
$thrown = null;
try {
    $DB->transaction(function () use ($DB) {
        PDODB::afterRollback(function () {
            throw new \PDOException('MySQL server has gone away');
        });
        PDODB::afterRollback(function () use ($DB) {
            $DB->query('INSERT INTO tx VALUES (13)');
        });
        throw new \RuntimeException('the refusal');
    });
} catch (\Throwable $e) {
    $thrown = $e;
}
$t->check('a held write that throws does not mask the original exception', $thrown instanceof \RuntimeException && 'the refusal' === $thrown->getMessage());
$t->check('and the held work after it still runs', $has(13));
$t->check('throwOnQueryError is back to false after the replay', false === PDODB::$throwOnQueryError);

// ------------------------------------------------------- afterCommit()
// A side effect a ROLLBACK cannot undo waits for the COMMIT (#3402).

$t->check('afterCommit() outside a transaction holds nothing', false === PDODB::afterCommit(function () {
}));

$seen = [];
$result = $DB->transaction(function () use ($DB, $has, &$seen) {
    $DB->query('INSERT INTO tx VALUES (20)');
    $DB->transaction(function () use ($DB, $has, &$seen) {
        PDODB::afterCommit(function () use ($DB, $has, &$seen) {
            $seen['runs'] = ($seen['runs'] ?? 0) + 1;
            $seen['committed'] = $has(20);
            $seen['outside'] = false === PDODB::afterCommit(function () {
            });
            $seen['throwing'] = FogTestHarness::getStatic('PDODB', 'throwOnQueryError');
            // Its own transaction is a real one: it rolls back on its own.
            try {
                $DB->transaction(function () use ($DB) {
                    $DB->query('INSERT INTO tx VALUES (21)');
                    throw new \RuntimeException('inner refusal');
                });
            } catch (\RuntimeException $e) {
            }
        });
    });
    $seen['early'] = isset($seen['committed']);
    return 'result';
});
$t->check(
    'afterCommit() work runs once, after the outer COMMIT, outside any transaction [' . json_encode($seen) . ']',
    'result' === $result && 1 === ($seen['runs'] ?? 0) && false === $seen['early'] && true === ($seen['committed'] ?? null)
    && true === ($seen['outside'] ?? null) && false === ($seen['throwing'] ?? null)
);
$t->check('and a transaction it opens rolls back on its own', !$has(21));

$ran = 0;
try {
    $DB->transaction(function () use (&$ran) {
        PDODB::afterCommit(function () use (&$ran) {
            $ran++;
        });
        throw new \RuntimeException('refused');
    });
} catch (\RuntimeException $e) {
}
$DB->transaction(function () {
});
$t->check('a ROLLBACK drops the afterCommit() work, and no later COMMIT runs it', 0 === $ran);

$escaped = null;
$result = null;
$ran = 0;
try {
    $result = $DB->transaction(function () use (&$ran) {
        PDODB::afterCommit(function () {
            throw new \RuntimeException('held effect failed');
        });
        PDODB::afterCommit(function () use (&$ran) {
            $ran++;
        });
        return 'kept';
    });
} catch (\Throwable $e) {
    $escaped = $e;
}
$t->check('an afterCommit() failure changes no result and stops nothing', null === $escaped && 'kept' === $result && 1 === $ran);
$t->check('and it is logged', false !== strpos($faults(), 'held effect failed'));

$DB->query('START TRANSACTION');
FogTestHarness::setStatic('PDODB', '_txDepth', 1);
FogTestHarness::setStatic('PDODB', '_txPriorThrow', false);
$ran = 0;
PDODB::afterCommit(function () use (&$ran) {
    $ran++;
});
$DB->rollBackOpen();
$DB->transaction(function () {
});
$t->check('rollBackOpen() drops the afterCommit() work', 0 === $ran);

// rollBackOpen(): a refusal that ends the request with exit leaves the
// transaction open, and the router rolls it back before it answers. Open
// one the way transaction() does and stop there, as exit would.
$DB->query('START TRANSACTION');
FogTestHarness::setStatic('PDODB', '_txDepth', 1);
FogTestHarness::setStatic('PDODB', '_txPriorThrow', false);
PDODB::$throwOnQueryError = true;
$DB->query('INSERT INTO tx VALUES (14)');
$ran = 0;
PDODB::afterRollback(function () use ($DB, &$ran) {
    $ran++;
    $DB->query('INSERT INTO tx VALUES (15)');
});
PDODB::afterRollback(function () {
    throw new \PDOException('MySQL server has gone away');
});
$escaped = null;
try {
    $t->check('rollBackOpen() reports the open transaction', true === $DB->rollBackOpen());
} catch (\Throwable $e) {
    $escaped = $e;
}
$t->check('rollBackOpen() rolls back the open work', !$has(14));
$t->check('rollBackOpen() runs the held work once, and its write stays', 1 === $ran && $has(15));
$t->check('a held write that throws does not escape rollBackOpen()', null === $escaped);
$t->check('rollBackOpen() leaves no transaction open and throwOnQueryError false', false === PDODB::afterRollback(function () {
}) && false === FogTestHarness::getStatic('PDODB', 'throwOnQueryError'));
$t->check('a second rollBackOpen() has nothing to do, and runs nothing again', false === $DB->rollBackOpen() && 1 === $ran);

// A connection lost in the middle of the work: the ROLLBACK and the held
// write both fail, and the exception the caller sees is still the work's.
// Last, because the connection does not come back.
$thrown = null;
$conn = (int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
try {
    $DB->transaction(function () use ($DB, $admin, $conn) {
        PDODB::afterRollback(function () use ($DB) {
            $DB->query('INSERT INTO tx VALUES (16)');
        });
        $admin->exec("KILL $conn");
        throw new \RuntimeException('refused, then the connection dropped');
    });
} catch (\Throwable $e) {
    $thrown = $e;
}
$t->check(
    'a connection lost before the replay does not mask the original exception [' . ($thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : 'none') . ']',
    $thrown instanceof \RuntimeException && 'refused, then the connection dropped' === $thrown->getMessage()
);

$admin->exec("DROP DATABASE IF EXISTS `$db`");
$t->finish();
