<?php
/**
 * A scheduled and a requested copy of one sync item never run together
 * (#3848). FOG\Service\SyncItemLock keeps them apart with named locks of the
 * database.
 *
 * Two connections stand for the main server and for a storage node, whose
 * database name ends in _node. The lock names have the name of the scratch
 * database in them, so two runs do not meet. It checks:
 *  - both sides use the same names;
 *  - while one side holds an item, the other side gets nothing, on any master,
 *    and it leaves no lock behind;
 *  - when both take their lock at the same moment, both step back;
 *  - two masters with the same kind of copy do not stop each other;
 *  - a second take needs no second release;
 *  - a lost connection takes the locks with it, and keep() takes them again,
 *    also when the server ended the connection and PDODB does not know it;
 *  - an error is no lock, and it leaves none.
 *
 * No FOG_TEST_SERIAL marker: each lock name has the database of this run in
 * it, a KILL names a connection of this run, and no check needs a short time.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The databases are
 * fog_nodereport_itemlock_<pid> and the same name with _node.
 *
 * Usage: php tests/sync-item-lock-db.test.php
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
    echo "SKIP sync item lock: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Service\NodeWrites;
use FOG\Service\SyncItemLock;

/**
 * One service process: its connection, its database and the locks it knows.
 */
class LockSide
{
    /** @var string */
    public $db;
    /** @var bool Is it a storage node install? */
    public $node;
    /** @var \PDO|null */
    public $link = null;
    /** @var array SyncItemLock::$_held of this process. */
    public $held = [];
    /** @var LockSide|null The side that runs now. */
    public static $now = null;

    public function __construct(string $db, bool $node)
    {
        $this->db = $db;
        $this->node = $node;
        $this->connect();
    }

    /** Opens a new connection. The old one ends, with its locks. */
    public function connect(): void
    {
        $this->link = null;
        if ($this === self::$now) {
            FogTestHarness::setStatic('FOG\Db\PDODB', '_link', null);
        }
        $user = getenv('FOG_TEST_USER');
        $pass = getenv('FOG_TEST_PASS');
        $this->link = new \PDO(
            directoryTestDsn($this->db),
            false === $user ? 'root' : $user,
            false === $pass ? '' : $pass,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]
        );
        if ($this === self::$now) {
            FogTestHarness::setStatic('FOG\Db\PDODB', '_link', $this->link);
        }
    }

    /**
     * Runs a function in this process.
     *
     * @return mixed
     */
    public function run(callable $work)
    {
        $other = self::$now;
        if (null !== $other) {
            $other->held = FogTestHarness::getStatic('FOG\Service\SyncItemLock', '_held');
        }
        $this->_enter();
        try {
            return $work();
        } finally {
            $this->held = FogTestHarness::getStatic('FOG\Service\SyncItemLock', '_held');
            // PDODB can have opened a new one.
            $this->link = FogTestHarness::getStatic('FOG\Db\PDODB', '_link');
            if (null !== $other) {
                $other->_enter();
            }
        }
    }

    private function _enter(): void
    {
        self::$now = $this;
        FogTestHarness::setStatic('FOG\Db\PDODB', '_link', $this->link);
        FogTestHarness::setStatic('FOG\Db\PDODB', '_dbName', $this->db);
        FogTestHarness::setStatic('FOG\Service\SyncItemLock', '_held', $this->held);
        NodeWrites::useForTest(null, $this->node);
    }

    public function take(string $kind, int $item, int $master): bool
    {
        return $this->run(static function () use ($kind, $item, $master): bool {
            return SyncItemLock::take($kind, $item, $master);
        });
    }

    public function release(string $kind, int $item, int $master): void
    {
        $this->run(static function () use ($kind, $item, $master): void {
            SyncItemLock::release($kind, $item, $master);
        });
    }

    public function holds(): bool
    {
        return $this->run(static function (): bool {
            return SyncItemLock::holds();
        });
    }
}

$pdo = nodeReportRigOpen('itemlock');
$t = new FogChecks();
$main = directoryTestDatabase();
$pdo->exec("DROP DATABASE IF EXISTS `{$main}_node`");
$pdo->exec("CREATE DATABASE `{$main}_node`");
register_shutdown_function(static function () use ($pdo, $main): void {
    $pdo->exec("DROP DATABASE IF EXISTS `{$main}_node`");
});
// The view of a storage node, as NodeReadSchema makes it.
$pdo->exec("CREATE VIEW `{$main}_node`.`nfsGroupMembers` AS SELECT `ngmID`, `ngmGroupID` FROM `$main`.`nfsGroupMembers`");
nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 4, 2, true, '10.0.0.4');

const SCHEDULED = SyncItemLock::SCHEDULED;
const MANUAL = SyncItemLock::MANUAL;
$server = new LockSide($main, false);
$node = new LockSide($main . '_node', true);

/** The name of a lock. */
$name = static function (string $kind, int $item, int $master) use ($main): string {
    return 'fog_sync_' . md5("$main|$kind|$item|$master");
};
/** Does any connection hold a lock? A third one asks. */
$used = static function (string $kind, int $item, int $master) use ($pdo, $name): bool {
    return null !== $pdo->query("SELECT IS_USED_LOCK('" . $name($kind, $item, $master) . "')")->fetchColumn();
};
$nameOn = static function (LockSide $side): string {
    return $side->run(static function (): string {
        return SyncItemLock::name(MANUAL, 5, 4);
    });
};
$t->check('the main server names a lock after its database', $name(MANUAL, 5, 4) === $nameOn($server));
$t->check('a storage node uses the same name, not the name of its own database', $name(MANUAL, 5, 4) === $nameOn($node));
$other = new LockSide($main . '_node', false);
$t->check('a main database whose own name ends in _node keeps its name', $name(MANUAL, 5, 4) !== $nameOn($other));

// ---- one side at a time ------------------------------------------------------
$t->check('the pass of the main server takes the item', $server->take(SCHEDULED, 5, 1) && $used(SCHEDULED, 5, 1) && $server->holds());
$t->check('a Sync now on another master gets nothing', !$node->take(MANUAL, 5, 4));
$t->check('and it holds nothing', !$used(MANUAL, 5, 4) && !$node->holds());
$t->check('a Sync now on the same machine gets nothing too', !$server->take(MANUAL, 5, 1) && !$used(MANUAL, 5, 1) && $used(SCHEDULED, 5, 1));
$t->check('a Sync now of another item runs', $node->take(MANUAL, 6, 4));
$node->release(MANUAL, 6, 4);
$t->check('the pass of another master runs beside it', $node->take(SCHEDULED, 5, 4) && $used(SCHEDULED, 5, 4));
$server->release(SCHEDULED, 5, 1);
$t->check('one of two scheduled copies ended: a Sync now still waits', !$server->take(MANUAL, 5, 1));
$node->release(SCHEDULED, 5, 4);
$t->check('both ended: the Sync now runs', $node->take(MANUAL, 5, 4) && !$server->holds());
$t->check('the pass then skips the item', !$server->take(SCHEDULED, 5, 1) && !$used(SCHEDULED, 5, 1) && !$server->holds());
$t->check('another Sync now of the item runs beside it', $server->take(MANUAL, 5, 1));
$server->release(MANUAL, 5, 1);

// ---- a second take, and a release --------------------------------------------
$t->check('a lock that is held can be taken again', $node->take(MANUAL, 5, 4));
/** Does a side still have its lock? */
$mine = static function (LockSide $side): bool {
    return $side->run(static function (): bool {
        return @SyncItemLock::mine(MANUAL, 5, 4);
    });
};
$t->check('mine(): this side has it, and the other one does not', $mine($node) && !$mine($server));
$node->release(MANUAL, 5, 4);
$t->check('and one release ends it', !$used(MANUAL, 5, 4) && !$node->holds() && !$mine($node));
$node->release(MANUAL, 5, 4);
$t->check('a release of a lock that is not held does nothing', !$node->holds());

// ---- both at the same moment -------------------------------------------------
$ask = new \ReflectionMethod(SyncItemLock::class, '_ask');
$ask->setAccessible(true);
/** The real lock call, from inside a test function. */
$real = static function (string $op, array $names) use ($ask): bool {
    $test = SyncItemLock::$lockFn;
    SyncItemLock::$lockFn = null;
    try {
        return $ask->invoke(null, $op, $names);
    } finally {
        SyncItemLock::$lockFn = $test;
    }
};
// The server has its lock. Before it looks for the other kind, the node takes
// its own lock and looks. Then the server looks, and only then the node gives
// its lock back.
$nodeGot = null;
$first = true;
SyncItemLock::$lockFn = static function (string $op, array $names) use ($real, $server, $node, &$first, &$nodeGot): bool {
    if ('any' !== $op || !$first) {
        return $real($op, $names);
    }
    $first = false;
    $serverSaw = null;
    $outer = SyncItemLock::$lockFn;
    SyncItemLock::$lockFn = static function (string $op, array $own) use ($real, $server, $names, &$serverSaw): bool {
        if ('release' === $op) {
            $serverSaw = $server->run(static function () use ($real, $names): bool {
                return $real('any', $names);
            });
        }
        return $real($op, $own);
    };
    $nodeGot = $node->take(MANUAL, 5, 4);
    SyncItemLock::$lockFn = $outer;
    return (bool)$serverSaw;
};
$serverGot = $server->take(SCHEDULED, 5, 1);
SyncItemLock::$lockFn = null;
$t->check('both sides take their lock at the same moment: both step back', false === $serverGot && false === $nodeGot);
$t->check('and no lock stays', !$used(SCHEDULED, 5, 1) && !$used(MANUAL, 5, 4) && !$server->holds() && !$node->holds());

// ---- a lost connection -------------------------------------------------------
$node->take(MANUAL, 5, 4);
$node->run(static function () use ($node): void {
    $node->connect();
});
// The server needs a moment to see that the old connection ended.
for ($i = 0; $i < 250 && $used(MANUAL, 5, 4); $i++) {
    usleep(20000);
}
$t->check('a lost connection takes the lock with it', !$used(MANUAL, 5, 4) && $node->holds());
$keep = static function () {
    SyncItemLock::keep();
};
$pdo->query("SELECT GET_LOCK('" . $name(MANUAL, 5, 4) . "', 0)")->fetchAll();
$node->run($keep);
$t->check('keep() does not wait for a lock that is not free', $node->holds());
$pdo->query("SELECT RELEASE_LOCK('" . $name(MANUAL, 5, 4) . "')")->fetchAll();
$node->run($keep);
$node->run($keep);
$t->check('the next keep() takes it again', $used(MANUAL, 5, 4) && !$server->take(SCHEDULED, 5, 1));
$node->release(MANUAL, 5, 4);
$t->check('two looks took it one time: one release ends it', !$used(MANUAL, 5, 4) && $server->take(SCHEDULED, 5, 1));

$server->release(SCHEDULED, 5, 1);

// The server ends the connection. The service still has the dead one.
$dsn = (string)getenv('FOG_TEST_DSN');
preg_match('/host=([^;]*)/i', $dsn, $host);
preg_match('/port=(\d+)/i', $dsn, $port);
define('DATABASE_TYPE', 'mysql');
define('DATABASE_HOST', ($host[1] ?? 'localhost') . (isset($port[1]) ? ';port=' . $port[1] : ''));
define('DATABASE_USERNAME', false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'));
define('DATABASE_PASSWORD', (string)getenv('FOG_TEST_PASS'));
$kill = static function (LockSide $side) use ($pdo, $used): void {
    $pdo->exec('KILL ' . (int)$side->link->query('SELECT CONNECTION_ID()')->fetchAll(\PDO::FETCH_COLUMN)[0]);
    for ($i = 0; $i < 250 && $used(MANUAL, 5, 4); $i++) {
        usleep(20000);
    }
};
$node->take(MANUAL, 5, 4);
$kill($node);
$t->check('the server ended the connection: the lock is gone', !$used(MANUAL, 5, 4) && $node->holds());
@$node->run($keep);
$t->check('keep() takes it again, on a new connection', $used(MANUAL, 5, 4) && !$server->take(SCHEDULED, 5, 1));
$kill($node);
$t->check('take() does so too', @$node->take(MANUAL, 5, 4) && $used(MANUAL, 5, 4));
$kill($node);
$t->check('the other side takes the item in between', $server->take(SCHEDULED, 5, 1));
$t->check('then take() gets nothing, and it gives back what it took', !@$node->take(MANUAL, 5, 4) && !$used(MANUAL, 5, 4) && !$mine($node));
$t->check('but the lock is still one to keep', $node->holds());
$node->release(MANUAL, 5, 4);

// ---- an error ----------------------------------------------------------------
$server->release(SCHEDULED, 5, 1);
SyncItemLock::$lockFn = static function (string $op, array $names) use ($real): bool {
    if ('any' === $op) {
        throw new \RuntimeException('the database did not answer');
    }
    return $real($op, $names);
};
$threw = false;
try {
    $server->take(SCHEDULED, 5, 1);
} catch (\RuntimeException $e) {
    $threw = true;
}
SyncItemLock::$lockFn = null;
$t->check('an error is not an answer: take() throws, and no lock stays', $threw && !$used(SCHEDULED, 5, 1) && !$server->holds());

$t->finish();
