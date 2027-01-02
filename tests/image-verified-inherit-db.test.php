<?php
/**
 * A node takes the Verified result of its master, while others write (#4248).
 *
 * THE RISK. A node on the image store of its master takes the Verified result
 * of the master. A check that finds a bad file, or the mark of a repair, can
 * come between the checks of that and its write. Then a bad copy shows Verified.
 *
 * The real ImagePull::_takeVerified() runs. Its database link calls the test
 * directly before a statement. The other writers are the real ones, on a second
 * connection. They run in the window before the locks, where the result must
 * see them, and while the locks are held, where they must wait: the second
 * connection waits one second at the most, so the server answers 1205.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * FOG_TEST_SERIAL: it forces lock waits between two connections, and fails at
 * random beside other tests.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-verified-inherit-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image verified inherit DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Db\PDODB;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\NodeReportOps;
use FOG\Service\ImagePull;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\Util\ImageIntegrity;

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('inherit');
// The rows of the setup name only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();
NodeWrites::useForTest(null, false);

/** The link of FOG. It calls the test once, before a statement is prepared. */
class InheritLink extends \PDO
{
    /** @var string the pattern of the statement, '' for none */
    public static $at = '';
    /** @var callable|null */
    public static $work = null;

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        if ('' !== self::$at && 1 === preg_match(self::$at, $query)) {
            self::$at = '';
            (self::$work)();
        }
        return parent::prepare($query, $options);
    }
}

/** The main server, as a storage node with the key of node 2 reaches it. */
class InheritClient extends NodeReportClient
{
    /** @var array[] */
    public static $ops = [];

    /** How many operations were sent. */
    public static function count(): int
    {
        return count(self::$ops);
    }
    public function send(array $ops, array $ok = []): ?array
    {
        self::$ops = array_merge(self::$ops, $ops);
        NodeWrites::useForTest(null, false);
        $said = array_map(static function (array $op): ?array {
            return NodeReportOps::run($op, [2]);
        }, $ops);
        NodeWrites::useForTest($this, true);
        return $said;
    }
}

const READ = '2026-12-20 01:02:03';
const PROBLEMS = '{"count":1,"items":[{"path":"d1.img","reason":"wrong hash"}]}';
const FAILED = ['generation' => 3, 'state' => ImageIntegrity::FAILED, 'failures' => PROBLEMS, 'message' => 'one file is wrong'];
// Before the locks are taken. Without them: directly before the write.
const WINDOW = '/LOCK IN SHARE MODE|^INSERT INTO `imageVerifications`/';
// The locks are held, and the row is not written.
const HELD = '/^INSERT INTO `imageVerifications`/';

$database = (string)FogTestHarness::getStatic(PDODB::class, '_dbName');
$connect = static function () use ($database): InheritLink {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $link = new InheritLink(
        rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $database . ';charset=utf8',
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
        ]
    );
    $link->exec('SET SESSION innodb_lock_wait_timeout = 1');
    return $link;
};
$link = $connect();
FogTestHarness::setStatic(PDODB::class, '_link', $link);
$second = efdConnect($database);
$second->exec('SET SESSION innodb_lock_wait_timeout = 1');

// Node 1 is the master of group 1, and node 3 that of group 2.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'A'), (2, 'B')");
foreach ([1 => [1, 1], 2 => [1, 0], 3 => [2, 1], 4 => [1, 0]] as $id => list($group, $isMaster)) {
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
        . ' `ngmIsEnabled`, `ngmHostname`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$id, "node$id", $group, (string)$isMaster, '/images', '/images', '1', "10.9.0.$id"]);
}
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`) VALUES (1, 'Everything')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (9, 'Windows 10')");
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageGeneration`)'
    . " VALUES (10, 'win11', 'win11', 1, 1, 9, 3)"
);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1)');

$rows = new ImageVerificationManager();
/** Runs a writer on the second connection: 0, or the error of the server. */
$other = static function (callable $work) use ($second): int {
    $own = ['_link' => $second, '_txDepth' => 0, '_txOpen' => false, '_txLink' => null, '_txLost' => null, '_txLinkUsed' => false];
    $kept = [];
    foreach ($own as $name => $value) {
        $kept[$name] = FogTestHarness::getStatic(PDODB::class, $name);
        FogTestHarness::setStatic(PDODB::class, $name, $value);
    }
    try {
        $work();
        return 0;
    } catch (\PDOException $e) {
        return (int)($e->errorInfo[1] ?? -1);
    } finally {
        foreach ($kept as $name => $value) {
            FogTestHarness::setStatic(PDODB::class, $name, $value);
        }
    }
};
/** The master is Verified. The node has these values, or no row. */
$reset = static function (?array $node = null) use ($pdo, $rows): void {
    $pdo->exec('DELETE FROM `imageVerifications`');
    $pdo->exec('UPDATE `images` SET `imageGeneration` = 3');
    foreach ([1, 3] as $id) {
        $rows->record(10, $id, [
            'generation' => 3, 'state' => ImageIntegrity::VERIFIED, 'failures' => '[]', 'message' => '', 'readAt' => READ, 'requested' => 0
        ]);
    }
    null === $node || $rows->record(10, 2, $node);
};
/** One try of the node. Answers what it logged. */
$take = static function (int $node = 2, int $master = 1, int $generation = 3): string {
    $log = '';
    $pull = new ImagePull(['uid' => 1, 'gid' => 1, 'name' => 'f', 'dir' => '/'], '/bin/false', [], '', static function ($line) use (&$log): void {
        $log .= $line . "\n";
    });
    $method = new \ReflectionMethod(ImagePull::class, '_takeVerified');
    $method->setAccessible(true);
    $method->invoke($pull, 10, $node, $master, time(), $generation);
    InheritLink::$at = '';
    return $log;
};
/** One try, with a writer of the second connection at a statement. */
$race = static function (string $at, callable $work) use ($take, $other): array {
    $codes = [];
    InheritLink::$at = $at;
    InheritLink::$work = static function () use ($work, $other, &$codes): void {
        foreach ((array)$work() as $name => $writer) {
            $codes[$name] = $other($writer);
        }
    };
    return ['log' => $take(), 'codes' => $codes];
};
/** The row of a node: [state, generation, read time, problems], null for none. */
$row = static function (int $node = 2) use ($pdo): ?array {
    $found = $pdo->query("SELECT `ivState`, `ivGeneration`, `ivReadAt`, `ivFailures` FROM `imageVerifications` WHERE `ivNodeID` = $node")
        ->fetchAll(\PDO::FETCH_NUM);
    return $found ? [$found[0][0], (int)$found[0][1], $found[0][2], $found[0][3]] : null;
};
$verified = [ImageIntegrity::VERIFIED, 3, READ, null];
$old = ['generation' => 2, 'state' => ImageIntegrity::NOT_VERIFIED];
/** Names one writer. */
$one = static function (callable $writer): callable {
    return static function () use ($writer): array {
        return ['it' => $writer];
    };
};
$fails = static function (int $node) use ($rows): callable {
    return static function () use ($rows, $node): void {
        $rows->record(10, $node, FAILED);
    };
};
$marks = static function () use ($rows): void {
    $rows->markRepairing(10, 2, 3);
};

// ---- nobody else writes --------------------------------------------------------------------------------------
foreach (['no row' => null, 'a row of an older generation' => $old] as $label => $node) {
    $reset($node);
    $log = $take();
    $t->check("$label: the node is Verified, with the read time of the master: " . json_encode([$row(), $log]), $verified === $row() && '' === $log);
}
$reset();
$marks();
$pdo->exec('UPDATE `imageVerifications` SET `ivRepairAt` = NOW() - INTERVAL 1 HOUR, `ivRequestedAt` = NOW() - INTERVAL 1 HOUR WHERE `ivNodeID` = 2');
$take();
$t->check('a repair mark from before the pull does not stop it, as in record(): ' . json_encode($row()), $verified === $row());

// ---- a writer between the first look and the write -------------------------------------------------------------
foreach (['a row' => $old, 'no row' => null] as $label => $node) {
    $reset($node);
    $got = $race(WINDOW, $one($fails(2)));
    $t->check("$label: a check finds a problem on the node: it stays: " . json_encode([$row(), $got]), ['it' => 0] === $got['codes']
        && [ImageIntegrity::FAILED, 3, null, PROBLEMS] === $row());
    $reset($node);
    $got = $race(WINDOW, $one($marks));
    $t->check("$label: the replicator marks the node: it stays: " . json_encode([$row(), $got]), ['it' => 0] === $got['codes']
        && ImageIntegrity::PENDING === $row()[0]
        && null !== $pdo->query('SELECT `ivRepairAt` FROM `imageVerifications` WHERE `ivNodeID` = 2')->fetchColumn());
}
foreach ([
    'the master turns Failed' => $fails(1),
    'a file of the master was replaced' => static function () use ($rows): void {
        $rows->markDue(10, 1);
    },
    'the image has a new generation' => static function () use ($second): void {
        $second->exec('UPDATE `images` SET `imageGeneration` = 4 WHERE `imageID` = 10');
    }
] as $label => $writer) {
    $reset();
    $got = $race(WINDOW, $one($writer));
    $t->check("$label: nothing is taken: " . json_encode([$row(), $got]), ['it' => 0] === $got['codes'] && null === $row() && '' === $got['log']);
}
$reset($old);
$got = $race(WINDOW, $one(static function (): void {
    ImageIntegrity::request(10);
}));
$t->check('an administrator asks for a check: both copies wait for it: ' . json_encode([$row(), $got]), ['it' => 0] === $got['codes']
    && ImageIntegrity::PENDING === $row()[0] && ImageIntegrity::PENDING === $row(1)[0]);

// ---- a writer while the locks are held ---------------------------------------------------------------------------
$writers = static function () use ($fails, $marks, $rows, $second): array {
    return [
        'check' => $fails(2),
        'repair' => $marks,
        'due' => static function () use ($rows): void {
            $rows->markDue(10, 2);
        },
        'scheduled' => static function () use ($rows): void {
            $rows->markScheduled([2]);
        },
        'refused' => static function () use ($rows): void {
            $rows->markRefused(10, 2, 'deleted');
        },
        'request' => static function (): void {
            ImageIntegrity::request(10);
        },
        'check of the master' => $fails(1),
        'generation' => static function () use ($second): void {
            $second->exec('UPDATE `images` SET `imageGeneration` = 4 WHERE `imageID` = 10');
        }
    ];
};
foreach (['a row' => $old, 'no row' => null] as $label => $node) {
    $reset($node);
    $got = $race(HELD, $writers);
    $t->check("$label: every other writer waits, and the result is written: " . json_encode([$row(), $got]), 8 === count($got['codes'])
        && [1205] === array_values(array_unique($got['codes'])) && $verified === $row() && '' === $got['log']);
    $fails(2)();
    $t->check("$label: a check that comes after it stays", ImageIntegrity::FAILED === $row()[0]);
}

// ---- READ COMMITTED: a lock on a missing row stops no insert --------------------------------------------------------
// A new table: MySQL keeps a deleted row until its purge, and a lock on that
// row makes the other writer wait.
$pdo->exec('TRUNCATE TABLE `imageVerifications`');
$reset();
$link->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$got = $race(HELD, $one($fails(2)));
$link->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$t->check('READ COMMITTED: the failure of another writer stays: ' . json_encode([$row(), $got]), ['it' => 0] === $got['codes']
    && ImageIntegrity::FAILED === $row()[0]);

// ---- what ends the transaction -------------------------------------------------------------------------------------
$reset($old);
$before = $row();
$second->exec('START TRANSACTION');
$second->exec('UPDATE `imageVerifications` SET `ivMessage` = \'x\' WHERE `ivNodeID` = 2');
$log = $take();
$second->exec('ROLLBACK');
$t->check("the lock does not come: nothing is written, and it is logged: $log", $before === $row() && false !== strpos($log, '1205')
    && 1 === substr_count($log, "\n"));
$t->check('and the next try works', '' === $take() && $verified === $row());

$reset();
$new = $connect();
InheritLink::$at = '/FOR UPDATE/';
InheritLink::$work = static function () use ($new): void {
    FogTestHarness::setStatic(PDODB::class, '_link', $new);
};
$log = $take();
$link->exec('ROLLBACK');
$t->check("the connection is replaced while the locks are held: nothing is written, and it is logged: $log", null === $row() && '' !== $log);
$link = $new;
$t->check('and the next try works on the new one', '' === $take() && $verified === $row());

$reset();
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function () use ($take): void {
        $take();
        throw new \LogicException('the outer work fails');
    });
} catch (\LogicException $e) {
}
$t->check('inside another transaction it is a part of that one', null === $row());

// ---- a storage node: the main server decides --------------------------------------------------------------------------
NodeWrites::useForTest(new InheritClient([]), true);
/** A try of the node. The setup is that of the main server. */
$asNode = static function (?array $start, callable $try) use ($reset) {
    NodeWrites::useForTest(null, false);
    $reset($start);
    NodeWrites::useForTest(new InheritClient([]), true);
    InheritClient::$ops = [];
    return $try();
};
$log = $asNode(null, $take);
$op = InheritClient::$ops[0] ?? [];
$t->check('the node sends ids, a duration and a time, and the main server writes: ' . json_encode([$row(), $op, $log]), $verified === $row()
    && '' === $log && 1 === count(InheritClient::$ops)
    && ['op', 'kind', 'image', 'node', 'master', 'generation', 'duration', 'since'] === array_keys($op) && 'inherit' === $op['kind']);
InheritClient::$ops = [];
$take();
$t->check('a node that is Verified sends nothing', 0 === InheritClient::count());
$log = $asNode(null, static function () use ($take): string {
    return $take(2, 3);
});
$t->check("the master of another storage group is refused: $log", null === $row() && '' !== $log);
$log = $asNode(null, static function () use ($take, $pdo): string {
    $pdo->exec('UPDATE `imageVerifications` SET `ivNodeID` = 4 WHERE `ivNodeID` = 3');
    return $take(2, 4);
});
$t->check("a node of the own group that is not its master is refused: $log", null === $row() && '' !== $log);
$log = $asNode(null, static function () use ($take): string {
    return $take(4, 1);
});
$t->check("the row of another node is refused: $log", null === $row(4) && '' !== $log && 1 === InheritClient::count());
NodeWrites::useForTest(null, false);
$good = ['op' => 'verify', 'kind' => 'inherit', 'image' => 10, 'node' => 2, 'master' => 1, 'generation' => 3, 'duration' => 1, 'since' => READ];
foreach ([
    'the values of a row' => ['values' => ['state' => 'verified']],
    'a read time' => ['readAt' => '2030-01-01 00:00:00'],
    'a time that is none' => ['since' => 'now'],
    'no master' => ['master' => 0]
] as $label => $more) {
    $reset();
    $t->check("$label: refused", false === NodeReportOps::run($more + $good, [2])['ok'] && null === $row());
}
$reset();
$rows->markRepairing(10, 2, 3);
$said = NodeReportOps::run($good, [2]);
$t->check('the main server sees a mark that the node did not: ' . json_encode($said), true === $said['ok'] && false === $said['changed']
    && ImageIntegrity::PENDING === $row()[0]);

$t->finish();
