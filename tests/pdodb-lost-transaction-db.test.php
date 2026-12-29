<?php
/**
 * PDODB::transaction() when the server ends the transaction before its
 * COMMIT, on a real server.
 *
 * A deadlock (1213) rolls the whole transaction back. Code that catches that
 * error and goes on would then write outside any transaction: each later
 * statement commits by itself, and the caller reports success for a change
 * whose first half is gone. This checks:
 *   - a real deadlock that the work caught: no later statement runs,
 *     transaction() throws the deadlock, and nothing is stored;
 *   - the same in a nested call, with throwing off, and when nothing runs
 *     after the caught error;
 *   - a transaction ended by a statement (an implicit commit), by code that
 *     uses link() directly, by a killed or a replaced connection;
 *   - an error that does not end the transaction (a duplicate key, a lock
 *     wait timeout) can still be caught, and the rest commits;
 *   - savepoints of the work survive the watch, through query() and link();
 *   - link() keeps the insert ID of the statement before it;
 *   - a ROLLBACK the server refuses drops the connection, so the next
 *     transaction cannot commit the failed rows;
 *   - a server (ProxySQL) that accepts SET TRANSACTION, or an interrupted
 *     answer (1317), is not taken for a loss, and a real loss is still found;
 *   - afterTransaction() work runs once, and the next transaction is clean.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_pdodb_lost_test_<pid>.
 *
 * FOG_TEST_SERIAL: deliberately creates InnoDB deadlocks between two connections.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/pdodb-lost-transaction-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP PDODB lost transaction DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

use FOG\Db\PDODB;

$connect = function ($database, $buffered = true, $class = \PDO::class) {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    return new $class(
        '' === $database
            ? preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'))
            : directoryTestDsn($database),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => $buffered
        ]
    );
};

// The second connection of a deadlock. It holds row 2 and many others, so it
// is the heavier transaction and InnoDB rolls back the parent, whichever of
// the two closes the cycle.
if ('holder' === ($argv[1] ?? '')) {
    $pdo = $connect((string)$argv[2]);
    $pdo->beginTransaction();
    for ($i = 100; $i < 200; $i++) {
        $pdo->exec('UPDATE locks SET n = n + 1 WHERE id = ' . $i);
    }
    $pdo->exec('UPDATE locks SET n = n + 1 WHERE id = 2');
    echo "ready\n";
    $pdo->exec('UPDATE locks SET n = n + 1 WHERE id = 1');
    $pdo->rollBack();
    exit(0);
}

FogTestHarness::boot('pdodb-lost-transaction-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_pdodb_lost_test_' . getmypid();
$admin = $connect('');
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
// PDODB's own settings: native prepares, unbuffered.
$pdo = $connect($db, false);
$pdo->exec('CREATE TABLE tx (id INT PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE locks (id INT PRIMARY KEY, n INT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE timeouts (id INT) ENGINE=InnoDB');
// Fails as a lock wait timeout does.
$pdo->exec(
    'CREATE TRIGGER timeouts_bi BEFORE INSERT ON timeouts FOR EACH ROW'
    . " SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1205, MESSAGE_TEXT = 'forced timeout'"
);
$ids = array_merge([1, 2], range(100, 199));
$pdo->exec('INSERT INTO locks (id) VALUES (' . implode('),(', $ids) . ')');
directoryTestBindPdodb($pdo);
$DB = FogTestHarness::getStatic('FOGBase', 'DB');
// What PDODB needs to open a connection of its own.
preg_match('/host=([^;]*)/i', (string)getenv('FOG_TEST_DSN'), $host);
preg_match('/port=(\d+)/i', (string)getenv('FOG_TEST_DSN'), $port);
define('DATABASE_TYPE', 'mysql');
define('DATABASE_HOST', ($host[1] ?? 'localhost') . (isset($port[1]) ? ';port=' . $port[1] : ''));
define('DATABASE_USERNAME', false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'));
define('DATABASE_PASSWORD', (string)getenv('FOG_TEST_PASS'));
FogTestHarness::setStatic(PDODB::class, '_dbName', $db);

$t = new FogChecks();

$stored = function () use ($admin, $db) {
    $list = $admin->query("SELECT id FROM `$db`.tx ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    $admin->exec("DELETE FROM `$db`.tx");
    return implode(',', $list);
};
// Runs $work in a transaction: what it threw (or null), and its result.
$run = function (callable $work) use ($DB) {
    try {
        return [null, $DB->transaction($work)];
    } catch (\Throwable $e) {
        return [$e, null];
    }
};
$codeOf = function ($e) {
    return $e instanceof \PDOException ? (int)($e->errorInfo[1] ?? 0) : null;
};
// Runs $statement, reads its rows, and returns the server's code. An
// unbuffered read can fail while its rows are read, after query() succeeded.
$caught = function ($statement) use ($DB, $codeOf) {
    try {
        $res = $DB->query($statement);
        if (false === $res->error && 0 === stripos($statement, 'SELECT')) {
            $res = $res->fetch('', 'fetch_all');
        }
        return false === $res->error ? 0 : (int)$res->errorCode;
    } catch (\PDOException $e) {
        return $codeOf($e);
    }
};
// Loses the open transaction to a real deadlock, and catches the error.
$deadlock = function ($statement = 'UPDATE locks SET n = n + 1 WHERE id = 2') use ($DB, $db, $caught) {
    $DB->query('UPDATE locks SET n = n + 1 WHERE id = 1');
    $process = proc_open(
        [PHP_BINARY, '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', __FILE__, 'holder', $db],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('cannot start the second connection');
    }
    if ("ready\n" !== fgets($pipes[1])) {
        throw new \RuntimeException('the second connection holds no lock');
    }
    $code = $caught($statement);
    fclose($pipes[1]);
    proc_close($process);
    return $code;
};

// ------------------------------------------------------- a caught deadlock

$code = null;
$after = 0;
list($e) = $run(function () use ($DB, $deadlock, $caught, &$code, &$after, &$refused) {
    PDODB::afterTransaction(function () use (&$after) {
        $after++;
    });
    $DB->query('INSERT INTO tx VALUES (1)');
    $code = $deadlock();
    $refused = $caught('INSERT INTO tx VALUES (2)');
    return 'done';
});
$t->check('the server ended the transaction with a deadlock', 1213 === $code);
$t->check('a statement after the caught deadlock is refused with its code', 1213 === $refused);
$t->check('transaction() throws the deadlock and reports no commit', 1213 === $codeOf($e));
$t->check('nothing is stored', '' === $stored());
$t->check('afterTransaction() work ran once', 1 === $after);
$t->check('throwOnQueryError is back to false', false === PDODB::$throwOnQueryError);
$t->check('no transaction is open', !$DB->hasActiveTransaction());

list($e, $result) = $run(function () use ($DB) {
    $DB->query('INSERT INTO tx VALUES (3)');
    return 'done';
});
$t->check('the next transaction() commits', null === $e && 'done' === $result && '3' === $stored());

list($e) = $run(function () use ($DB, $deadlock) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $deadlock();
});
$t->check('it throws too when nothing runs after the caught deadlock', 1213 === $codeOf($e) && '' === $stored());

list($e) = $run(function () use ($DB, $deadlock, $caught, &$code, &$refused) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $code = $deadlock('SELECT n FROM locks WHERE id BETWEEN 2 AND 3 FOR UPDATE');
    $refused = $caught('INSERT INTO tx VALUES (2)');
});
$t->check(
    'a deadlock met while reading rows ends the transaction as well',
    1213 === $code && 1213 === $refused && 1213 === $codeOf($e) && '' === $stored()
);

list($e) = $run(function () use ($DB, $deadlock, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    try {
        $DB->transaction(function () use ($deadlock) {
            $deadlock();
            throw new \RuntimeException('the inner call failed');
        });
    } catch (\RuntimeException $ignored) {
        $caught('INSERT INTO tx VALUES (2)');
    }
});
$t->check('a deadlock in a nested call ends the outer one', 1213 === $codeOf($e) && '' === $stored());

list($e) = $run(function () use ($DB, $deadlock) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $deadlock();
    throw new \RuntimeException('own error');
});
$t->check('an exception of the work itself is still the one thrown', $e instanceof \RuntimeException && 'own error' === $e->getMessage());
$t->check('and nothing is stored then', '' === $stored());

$error = false;
list($e) = $run(function () use ($DB, $deadlock, &$error) {
    // Route::deletemass() turns throwing off for its work.
    PDODB::$throwOnQueryError = false;
    try {
        $DB->query('INSERT INTO tx VALUES (1)');
        $deadlock();
        $error = $DB->query('INSERT INTO tx VALUES (2)')->error;
        // A read is refused as well: an empty answer would look like no rows.
        $read = $DB->query('SELECT id FROM locks')->fetch('', 'fetch_all')->error;
        $error = false !== $read ? $error : false;
    } finally {
        PDODB::$throwOnQueryError = true;
    }
});
$t->check('with throwing off, later statements fail on ->error', false !== $error);
$t->check('and transaction() still throws, with nothing stored', 1213 === $codeOf($e) && '' === $stored());

// A request that ends inside the work: sendResponse() calls rollBackOpen().
list($e) = $run(function () use ($DB, $deadlock, &$rolledBack, &$audit) {
    $deadlock();
    $rolledBack = $DB->rollBackOpen();
    $audit = $DB->query('INSERT INTO tx VALUES (4)')->error;
});
$t->check('rollBackOpen() after a loss lets the audit row through', $rolledBack && false === $audit && '4' === $stored());
$t->check('and work that goes on after it is not reported as committed', $e instanceof \PDOException);
$held = false;
$run(function () use (&$held) {
    $held = PDODB::afterTransaction(function () {
    });
});
$t->check('the next transaction() still holds afterTransaction() work', $held);

// ------------------------------------------- errors that end nothing

list($e) = $run(function () use ($DB, $caught, &$code) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $code = $caught('INSERT INTO tx VALUES (1)');
    $DB->query('INSERT INTO tx VALUES (2)');
});
$t->check('a caught duplicate key does not end the transaction', 1062 === $code && null === $e && '1,2' === $stored());

$onTimeout = (int)$admin->query('SELECT @@innodb_rollback_on_timeout')->fetchColumn();
$holder = $connect($db);
$holder->beginTransaction();
$holder->exec('UPDATE locks SET n = n + 1 WHERE id = 1');
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
list($e) = $run(function () use ($DB, $caught, &$code) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $code = $caught('UPDATE locks SET n = n + 1 WHERE id = 1');
    $caught('INSERT INTO tx VALUES (2)');
});
$holder->rollBack();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');
$t->check('the lock wait timed out', 1205 === $code);
$t->check(
    $onTimeout
        ? 'a lock wait timeout ends the transaction on this server'
        : 'a caught lock wait timeout does not end the transaction',
    $onTimeout ? 1205 === $codeOf($e) && '' === $stored() : null === $e && '1,2' === $stored()
);

// innodb_rollback_on_timeout is read-only, so the rollback it does is made
// here by hand, before a statement that fails with the same code.
list($e) = $run(function () use ($DB, $pdo, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $pdo->exec('ROLLBACK');
    $caught('INSERT INTO timeouts VALUES (1)');
    $caught('INSERT INTO tx VALUES (2)');
});
$t->check('a timeout that rolled the transaction back ends it', 1205 === $codeOf($e) && '' === $stored());

// ------------------------------------------- ended by a statement

list($e) = $run(function () use ($DB, &$code, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $DB->query('CREATE TABLE implicit (id INT)');
    $code = $caught('INSERT INTO tx VALUES (2)');
});
$t->check('a statement that commits implicitly ends the transaction', $e instanceof \PDOException && 1305 === $code);
$t->check('and only what it committed is stored', '1' === $stored());

list($e) = $run(function () use ($DB) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $DB->query('CREATE TEMPORARY TABLE scratch (id INT)');
    $DB->query('INSERT INTO tx VALUES (2)');
});
$t->check('a temporary table commits nothing and ends nothing', null === $e && '1,2' === $stored());

$DB->query('CREATE TABLE outside (id INT)');
$res = $DB->query('INSERT INTO outside VALUES (1)');
$t->check('outside transaction() a schema step works as before', false === $res->error);

// ------------------------------------------- savepoints of the work

list($e) = $run(function () use ($DB, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $DB->query('SAVEPOINT outer_one');
    $DB->query('INSERT INTO tx VALUES (2)');
    $DB->query('SAVEPOINT inner_one');
    // An error, a statement of an unknown kind, and link(): each of them
    // makes the watch look.
    $caught('INSERT INTO tx VALUES (1)');
    $DB->query('CREATE TEMPORARY TABLE scratch2 (id INT)');
    $DB->link()->exec('INSERT INTO tx VALUES (3)');
    $DB->query('INSERT INTO tx VALUES (4)');
    $DB->query('ROLLBACK TO SAVEPOINT inner_one');
    $DB->query('INSERT INTO tx VALUES (5)');
    $DB->query('RELEASE SAVEPOINT inner_one');
    $DB->query('INSERT INTO tx VALUES (6)');
    $caught('INSERT INTO tx VALUES (1)');
    $DB->query('ROLLBACK TO SAVEPOINT outer_one');
    $DB->query('INSERT INTO tx VALUES (7)');
});
$t->check('nested savepoints of the work survive the watch', null === $e && '1,7' === $stored());

list($e) = $run(function () use ($DB) {
    foreach ([1, 2, 3] as $id) {
        $DB->query('SAVEPOINT one_setting');
        $DB->query('INSERT INTO tx VALUES (' . $id . ')');
        if (2 === $id) {
            $DB->query('ROLLBACK TO SAVEPOINT one_setting');
        }
        $DB->query('RELEASE SAVEPOINT one_setting');
    }
});
$t->check('one savepoint per item, one item undone', null === $e && '1,3' === $stored());

list($e) = $run(function () use ($DB, $caught) {
    $raw = $DB->link();
    $DB->query('INSERT INTO tx VALUES (1)');
    $raw->exec('SAVEPOINT raw_one');
    $DB->query('INSERT INTO tx VALUES (2)');
    $caught('INSERT INTO tx VALUES (1)');
    $DB->link()->exec('ROLLBACK TO SAVEPOINT raw_one');
    $DB->query('INSERT INTO tx VALUES (3)');
});
$t->check('a savepoint set on link() survives an error in query()', null === $e && '1,3' === $stored());

list($e) = $run(function () use ($DB, $deadlock, $caught, &$code) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $DB->query('SAVEPOINT s');
    $deadlock();
    $code = $caught('ROLLBACK TO SAVEPOINT s');
});
$t->check('a savepoint does not hide a deadlock', 1213 === $code && 1213 === $codeOf($e) && '' === $stored());

// The transaction the raw code opened is not the one transaction() opened.
list($e) = $run(function () use ($DB) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $raw = $DB->link();
    $raw->exec('ROLLBACK');
    $raw->exec('START TRANSACTION');
    $DB->query('INSERT INTO tx VALUES (2)');
});
$t->check('a transaction reopened behind it stops the COMMIT', $e instanceof \PDOException && '' === $stored());

// ------------------------------------------- the insert ID

$admin->exec("CREATE TABLE `$db`.auto (id INT AUTO_INCREMENT PRIMARY KEY, n INT) ENGINE=InnoDB");
$admin->exec("ALTER TABLE `$db`.auto AUTO_INCREMENT = 41");
$insertIds = [];
list($e) = $run(function () use ($DB, &$insertIds) {
    // As StoragePaths::addPool() does: link() again to read the ID.
    $DB->link()->prepare('INSERT INTO auto (n) VALUES (?)')->execute([1]);
    $insertIds[] = (int)$DB->link()->lastInsertId();
    $DB->link();
    $insertIds[] = $DB->insertId();
    $DB->query('INSERT INTO auto (n) VALUES (2)');
    $DB->link();
    $insertIds[] = (int)$DB->link()->lastInsertId();
});
$t->check('link() keeps the insert ID', null === $e && [41, 41, 42] === $insertIds);

// ------------------------------------------- behind PDODB's back

list($e) = $run(function () use ($DB, $caught, &$code) {
    $DB->query('INSERT INTO tx VALUES (1)');
    // As a deadlock that code using link() caught.
    $DB->link()->exec('ROLLBACK');
    $code = $caught('INSERT INTO tx VALUES (2)');
});
$t->check('a transaction lost through link() is noticed at the next statement', 0 !== $code);
$t->check('and transaction() throws, with nothing stored', $e instanceof \PDOException && '' === $stored());

$raw = null;
list($e) = $run(function () use ($DB, &$raw) {
    $DB->link()->exec('ROLLBACK');
    try {
        $DB->link()->exec('INSERT INTO tx VALUES (2)');
        $raw = 'ran';
    } catch (\PDOException $ex) {
        $raw = 'refused';
    }
});
$t->check('link() refuses as well', 'refused' === $raw && $e instanceof \PDOException && '' === $stored());

list($e) = $run(function () use ($DB, $pdo) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $pdo->exec('ROLLBACK');
});
$t->check('a loss that nothing noticed stops the COMMIT', $e instanceof \PDOException && '' === $stored());

$other = $connect($db, false);
list($e) = $run(function () use ($DB, $other, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    directoryTestBindPdodb($other);
    $caught('INSERT INTO tx VALUES (2)');
});
$pdo->exec('ROLLBACK');
$t->check('a new connection is not in the transaction', $e instanceof \PDOException && '' === $stored());

$DB = FogTestHarness::getStatic('FOGBase', 'DB');
$id = (int)$DB->query('SELECT CONNECTION_ID() AS id')->fetch()->get('id');
list($e) = $run(function () use ($DB, $admin, $id, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $admin->exec('KILL ' . $id);
    @$caught('INSERT INTO tx VALUES (2)');
});
$t->check('a killed connection fails the transaction', $e instanceof \PDOException && '' === $stored());

// ------------------------------------------- a ROLLBACK that is refused

// A result that is still being read on link(): the server is asked nothing
// more, so COMMIT and ROLLBACK both fail (2014).
foreach (['transaction()', 'rollBackOpen()'] as $how) {
    $pdo = $connect($db, false);
    // A PDODB that goes away closes the shared connection.
    $replaced[] = $DB;
    directoryTestBindPdodb($pdo);
    FogTestHarness::setStatic(PDODB::class, '_dbName', $db);
    $DB = FogTestHarness::getStatic('FOGBase', 'DB');
    $pdo->query("SELECT GET_LOCK('$db', 0)")->fetchAll();
    $cursor = null;
    $rolledBack = null;
    list($e) = $run(function () use ($DB, $how, &$cursor, &$rolledBack) {
        $DB->query('INSERT INTO tx VALUES (1)');
        $cursor = $DB->link()->query('SELECT id FROM locks');
        $cursor->fetch();
        if ('rollBackOpen()' === $how) {
            // Throwing may be off when the request ends.
            PDODB::$throwOnQueryError = false;
            $rolledBack = $DB->rollBackOpen();
        }
    });
    $t->check("$how: the open result fails the transaction", $e instanceof \PDOException);
    $t->check("$how: rollBackOpen() answers", 'transaction()' === $how || true === $rolledBack);
    // The result is closed, so the old connection would take a statement.
    $cursor->closeCursor();
    list($e, $result) = $run(function () use ($DB) {
        $DB->query('INSERT INTO tx VALUES (2)');
        return 'done';
    });
    $t->check("$how: the next transaction commits", null === $e && 'done' === $result);
    $t->check(
        "$how: on a new connection, in the same database",
        $pdo !== $DB->link()
        && $db === (string)$DB->query('SELECT DATABASE() AS d')->fetch()->get('d')
    );
    $cursor = null;
    $pdo = null;
    // The old connection, and the locks it holds, end with its last handle.
    // The server needs a moment.
    $free = $admin->query("SELECT GET_LOCK('$db', 10)")->fetchColumn();
    $t->check("$how: the old connection's GET_LOCK() is released", 1 === (int)$free);
    $admin->query("SELECT RELEASE_LOCK('$db')")->fetchAll();
    $t->check("$how: only its own row is stored", '2' === $stored());
}

// ------------------------------------------- a server that answers otherwise

/**
 * A connection whose answers to some statements are replaced.
 */
class LostTxStandIn extends \PDO
{
    /** @var array statement prefix => the codes to answer, 0 for OK */
    public $answers = [];

    /** @var array the statements asked through exec() */
    public $asked = [];

    #[\ReturnTypeWillChange]
    public function exec($statement)
    {
        $this->asked[] = $statement;
        foreach ($this->answers as $prefix => $codes) {
            if (0 !== strpos($statement, $prefix) || !$codes) {
                continue;
            }
            $code = array_shift($this->answers[$prefix]);
            if (0 === $code) {
                return 0;
            }
            $e = new \PDOException('stand-in ' . $code);
            $e->errorInfo = ['70100', $code, 'stand-in'];
            throw $e;
        }
        return parent::exec($statement);
    }
}

$standIn = $connect($db, false, LostTxStandIn::class);
$replaced[] = $DB;
directoryTestBindPdodb($standIn);
FogTestHarness::setStatic(PDODB::class, '_dbName', $db);
$DB = FogTestHarness::getStatic('FOGBase', 'DB');
$proxy = ['SET TRANSACTION' => array_fill(0, 20, 0)];

// ProxySQL answers SET TRANSACTION itself, with OK, whatever is open.
$standIn->answers = $proxy;
list($e) = $run(function () use ($DB, $caught, &$code) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $code = $caught('INSERT INTO tx VALUES (1)');
    $DB->query('INSERT INTO tx VALUES (2)');
    // The savepoint was set again, so a second look works as well.
    $caught('INSERT INTO tx VALUES (1)');
    $DB->link()->exec('INSERT INTO tx VALUES (3)');
    $DB->query('INSERT INTO tx VALUES (4)');
});
$t->check('SET TRANSACTION answers OK: a caught error ends nothing', 1062 === $code && null === $e && '1,2,3,4' === $stored());

$standIn->answers = $proxy;
list($e) = $run(function () use ($DB, $deadlock, $caught, &$code) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $deadlock();
    $code = $caught('INSERT INTO tx VALUES (2)');
});
$t->check('SET TRANSACTION answers OK: a deadlock still ends it', 1213 === $code && 1213 === $codeOf($e) && '' === $stored());

$standIn->answers = $proxy;
list($e) = $run(function () use ($DB, $caught, &$code) {
    $DB->link()->exec('ROLLBACK');
    $code = $caught('INSERT INTO tx VALUES (2)');
});
$t->check('SET TRANSACTION answers OK: a loss behind PDODB is found', 1305 === $code && 1305 === $codeOf($e) && '' === $stored());

// KILL QUERY interrupts the watch itself.
$standIn->answers = ['SET TRANSACTION' => [1317]];
list($e) = $run(function () use ($DB, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $caught('INSERT INTO tx VALUES (1)');
    $DB->query('INSERT INTO tx VALUES (2)');
});
$t->check('an interrupted SET TRANSACTION is not a loss', null === $e && '1,2' === $stored());

$standIn->answers = ['SET TRANSACTION' => [1317], 'RELEASE SAVEPOINT' => [1317]];
$standIn->asked = [];
list($e) = $run(function () use ($DB, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $caught('INSERT INTO tx VALUES (1)');
    $DB->query('INSERT INTO tx VALUES (2)');
});
$t->check('nor is an interrupted RELEASE SAVEPOINT', null === $e && '1,2' === $stored());
$t->check(
    'the next statement asks again',
    2 === count(array_keys($standIn->asked, 'SET TRANSACTION READ WRITE', true))
);

$standIn->answers = ['RELEASE SAVEPOINT' => [1317]];
list($e) = $run(function () use ($DB) {
    $DB->query('INSERT INTO tx VALUES (1)');
});
$t->check('one interrupted answer at the COMMIT is asked again', null === $e && '1' === $stored());

$standIn->answers = ['RELEASE SAVEPOINT' => [1317, 1317]];
list($e) = $run(function () use ($DB) {
    $DB->query('INSERT INTO tx VALUES (1)');
});
$t->check('without a yes there is no COMMIT', $e instanceof \PDOException && '' === $stored());

// On a server that answers 1568 the savepoint is not touched early.
$standIn->answers = [];
$standIn->asked = [];
list($e) = $run(function () use ($DB, $caught) {
    $DB->query('INSERT INTO tx VALUES (1)');
    $caught('INSERT INTO tx VALUES (1)');
    $DB->link();
});
$t->check(
    'a server that answers 1568 keeps the savepoint until the COMMIT',
    null === $e && '1' === $stored() && 1 === count(array_keys($standIn->asked, 'RELEASE SAVEPOINT fog_transaction', true))
);

$t->finish();
