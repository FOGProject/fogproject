<?php
/**
 * PDODB knows if a request committed a change (#4158).
 *
 * Idempotency asks it before it deletes a key. Each case starts the record,
 * does its work on a real server and compares hasChanged() with the answer.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_pdodb_watched_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/pdodb-watched-changes-db.test.php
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

use FOG\Db\PDODB;
use FOG\Db\WatchedConnection;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP PDODB watched changes DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('pdodb-watched-changes-db');
FogTestHarness::fakeDb();

$db = 'fog_pdodb_watched_' . getmypid();
$connect = static function ($database, $class) {
    $user = getenv('FOG_TEST_USER');
    return new $class(
        '' === $database
            ? preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'))
            : directoryTestDsn($database),
        false === $user ? 'root' : $user,
        (string)getenv('FOG_TEST_PASS'),
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true
        ]
    );
};
$admin = $connect('', \PDO::class);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(static function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
$pdo = $connect($db, WatchedConnection::class);
$pdo->exec('CREATE TABLE `things` (`id` INT PRIMARY KEY, `n` INT NOT NULL DEFAULT 0) ENGINE=InnoDB');
foreach (array_merge(['names'], PDODB::UNWATCHED_TABLES) as $table) {
    $pdo->exec("CREATE TABLE `$table` (`id` INT PRIMARY KEY, `n` INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
}
directoryTestBindPdodb($pdo);
$DB = FogTestHarness::getStatic('FOGBase', 'DB');
$t = new FogChecks();

$id = 0;
$insert = static function () use (&$id) {
    return 'INSERT INTO `things` (`id`) VALUES (' . ++$id . ')';
};
/** Whether $work committed a change, by PDODB. */
$asks = static function (callable $work) use ($pdo) {
    $pdo->exec('DELETE FROM `things`');
    $pdo->exec('INSERT INTO `things` (`id`) VALUES (0)');
    PDODB::watchChanges();
    try {
        $work();
    } catch (\Exception $ignored) {
        // Some cases fail on purpose.
    }

    return PDODB::hasChanged();
};
$query = static function (...$list) use ($DB) {
    return static function () use ($DB, $list) {
        foreach ($list as $sql) {
            $DB->query($sql);
        }
    };
};
$raw = static function ($sql) use ($pdo) {
    return static function () use ($pdo, $sql) {
        $pdo->prepare($sql)->execute();
    };
};
$fail = static function () {
    throw new \RuntimeException('the work failed');
};

// name => [the answer, the work]
$cases = [
    'a read' => [false, $query('SELECT * FROM `things`')],
    'an insert' => [true, $query($insert())],
    'an update that changes a row' => [true, $query('UPDATE `things` SET `n` = 1')],
    'an update that changes no row' => [false, $query('UPDATE `things` SET `n` = 0')],
    'a delete of no row' => [false, $query('DELETE FROM `things` WHERE `id` = -1')],
    'an insert that the server refuses' => [false, $query('INSERT INTO `things` (`id`) VALUES (0)')],
    'a comment before the write' => [true, $query('/* a note */ UPDATE `things` SET `n` = 1')],
    'a write that is not on the list of forms' => [
        true, $query('UPDATE `auditLog` RIGHT JOIN `things` ON `auditLog`.`id` = `things`.`id` SET `things`.`n` = 1')
    ],
    'a table made' => [true, $query('CREATE TABLE IF NOT EXISTS `made` (`id` INT)')],
    'a statement prepared on the raw link' => [true, $raw($insert())],
    'exec() on the raw link' => [true, static function () use ($pdo, $insert) {
        $pdo->exec($insert());
    }],
    'a transaction that commits' => [true, static function () use ($DB, $insert) {
        $DB->transaction(static function () use ($DB, $insert) {
            $DB->query($insert());
        });
    }],
    'a transaction that commits a read' => [false, static function () use ($DB) {
        $DB->transaction(static function () use ($DB) {
            $DB->query('SELECT 1');
        });
    }],
    'a transaction that fails' => [false, static function () use ($DB, $insert, $fail) {
        $DB->transaction(static function () use ($DB, $insert, $fail) {
            $DB->query($insert());
            $fail();
        });
    }],
    'a transaction that the answer rolls back' => [false, static function () use ($DB, $insert) {
        $DB->transaction(static function () use ($DB, $insert) {
            $DB->query($insert());
            $DB->rollBackOpen();
        });
    }],
    'a write before a transaction that fails' => [true, static function () use ($DB, $insert, $fail) {
        $DB->query($insert());
        $DB->transaction($fail);
    }],
    'a raw transaction that commits' => [true, static function () use ($pdo, $insert) {
        $pdo->beginTransaction();
        $pdo->exec($insert());
        $pdo->commit();
    }],
    'a raw transaction that rolls back' => [false, static function () use ($pdo, $insert) {
        $pdo->beginTransaction();
        $pdo->exec($insert());
        $pdo->rollBack();
    }],
    'START TRANSACTION and ROLLBACK as text' => [false, $query('START TRANSACTION', $insert(), 'ROLLBACK')],
    'START TRANSACTION and COMMIT as text' => [true, $query('START TRANSACTION', $insert(), 'COMMIT')],
    'a transaction that a request left open' => [false, static function () use ($DB, $query, $insert) {
        $query('START TRANSACTION', $insert())();
        $DB->rollBackAbandoned();
    }],
    'a rollback to a savepoint' => [
        false, $query('START TRANSACTION', 'SAVEPOINT `one`', $insert(), 'ROLLBACK TO SAVEPOINT `one`', 'COMMIT')
    ],
    'a change before the savepoint' => [
        true, $query('START TRANSACTION', $insert(), 'SAVEPOINT `one`', $insert(), 'ROLLBACK TO SAVEPOINT `one`', 'COMMIT')
    ],
];
$cases['a name that FOG writes by itself'] = [false, static function () use ($query) {
    PDODB::unwatched('names', $query('INSERT INTO `names` (`id`) VALUES (1)', 'DELETE FROM `names`'));
}];
$cases['a write to another table during that'] = [true, static function () use ($query, $insert) {
    PDODB::unwatched('names', $query($insert()));
}];
$cases['the same row that a request asked for'] = [true, static function () use ($query, $fail) {
    try {
        PDODB::unwatched('names', $fail);
    } catch (\RuntimeException $ignored) {
        // It ends the exception for the table too.
    }
    $query('INSERT INTO `names` (`id`) VALUES (1)', 'DELETE FROM `names`')();
}];
foreach (PDODB::UNWATCHED_TABLES as $table) {
    $cases["a row in $table"] = [
        false,
        $query("INSERT IGNORE INTO `$table` (`id`) VALUES (1)", "UPDATE `$table` SET `n` = 1", "DELETE FROM `$table` WHERE `id` = 1")
    ];
}
foreach ($cases as $what => list($expected, $work)) {
    $t->check($what . ($expected ? ' is a change' : ' is no change'), $expected === $asks($work));
}

// The work after a commit can end the request, so the record is there before.
$during = null;
$asks(static function () use ($DB, $insert, &$during) {
    $DB->transaction(static function () use ($DB, $insert, &$during) {
        $DB->query($insert());
        PDODB::afterCommit(static function () use (&$during) {
            $during = PDODB::hasChanged();
        });
    });
});
$t->check('the change is recorded before the work after the commit', true === $during);
$during = null;
$asks(static function () use ($DB, $insert, &$during) {
    $DB->transaction(static function () use ($DB, $insert, &$during) {
        $DB->query($insert());
        $during = PDODB::hasChanged();
    });
});
$t->check('an open transaction is no change yet', false === $during);

// The connection that PDODB opens itself is watched too. A new one ends the
// transaction of the old one.
preg_match('/host=([^;]*)/i', (string)getenv('FOG_TEST_DSN'), $host);
preg_match('/port=(\d+)/i', (string)getenv('FOG_TEST_DSN'), $port);
define('DATABASE_TYPE', 'mysql');
define('DATABASE_HOST', ($host[1] ?? 'localhost') . (isset($port[1]) ? ';port=' . $port[1] : ''));
define('DATABASE_USERNAME', false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'));
define('DATABASE_PASSWORD', (string)getenv('FOG_TEST_PASS'));
FogTestHarness::setStatic(PDODB::class, '_dbName', $db);
$new = null;
$changed = $asks(static function () use ($DB, $pdo, $query, $insert, &$new) {
    $query('START TRANSACTION', $insert())();
    PDODB::disconnect();
    $new = $DB->link();
    // $pdo still holds the old connection, and so its locks.
    $pdo->exec('ROLLBACK');
});
$t->check('a transaction that its connection lost is no change', false === $changed);
$t->check('the new connection is another one, and it is watched', $new instanceof WatchedConnection && $new !== $pdo);
$DB->query($insert());
$t->check('a write on it is a change', PDODB::hasChanged());
$t->finish();
