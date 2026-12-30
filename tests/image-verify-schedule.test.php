<?php
/**
 * IMAGEVERIFYSCHEDULE: the scheduled re-read (#2429, phase 3).
 *
 * The hourly full pass does not read a file again when its size and times
 * are unchanged, so a schedule is worth something only if it forces a read.
 * Each node's service looks every 60 seconds. When a minute of the cron value
 * fell in the window since the last look, it sets the durable flag
 * ImageIntegrity::SCHEDULED on the images of its nodes. The next look serves
 * the flag as a forced re-read. This runs the REAL code and pins:
 *
 *  1. The window fires once for each matching minute, with 60 second ticks,
 *     with ticks of other lengths, and not at all for a minute that never
 *     comes. The first look covers the last 60 seconds. A long gap is cut to
 *     the catch-up limit.
 *  2. markScheduled() is ONE statement. It creates the rows a node lacks,
 *     never lowers a REQUESTED (1) and never writes ivState (a Pending row
 *     would make Require Verified refuse the copy for the whole check).
 *  3. The look serves a 1 before a 3 before a 2, and a 3 stays work for seven
 *     days, not for ever.
 *  4. serveImage() with flag 3 reads every file again (force reaches hashFor),
 *     records a failure even from the look (unlike DUE), and clears the flag.
 *  5. An invalid cron is refused on save (normalizeSchedule(), which the
 *     settings page calls), and the service logs a bad value once. The
 *     settings page itself is pinned by its source: settingsPost() needs a
 *     session, CSRF and a JSON exit, so it cannot be driven here.
 *  6. The real look (waitUntilDue) marks the schedule before it looks for
 *     requests, and an administrator's request that arrives during a long
 *     scheduled list is served next. A scheduled pass withholds a young file
 *     (Unavailable) from the look and keeps the flag, and a recopy keeps a 3.
 *  7. A look 2 hours after the cron minute still fires; one 8 days after
 *     does not.
 *
 * Usage: php tests/image-verify-schedule.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/file-hash-fakes.php';
require_once __DIR__ . '/lib/current-row-fake.php';

FileHashFakes::install();
FogTestHarness::boot('image-verify-schedule');

use FOG\Managers\ImageVerificationManager;
use FOG\Service\FileHashCache;
use FOG\Service\ImageVerify;
use FOG\Util\ImageIntegrity;

/**
 * A statement that records what it was run with.
 */
class SchedFakeStatement
{
    /** @var array */
    public $args = [];
    /** @var SchedFakePdo */
    private $_pdo;

    public function __construct($pdo)
    {
        $this->_pdo = $pdo;
    }

    public function execute($args = [])
    {
        $this->args = $args;
        $this->_pdo->executed[] = $args;
        return true;
    }

    public function rowCount()
    {
        return 1;
    }

    public function fetchAll($mode = null)
    {
        return [];
    }

    public function fetchColumn()
    {
        return false;
    }
}

/**
 * A PDO handle that records every statement.
 */
class SchedFakePdo
{
    /** @var string[] statements run by exec() */
    public $exec = [];
    /** @var string[] statements prepared */
    public $prepared = [];
    /** @var string[] statements run by query() */
    public $queried = [];
    /** @var array the bound arguments of each execute() */
    public $executed = [];

    /** @var string[] every statement in the order it ran: "kind: start of sql" */
    public $events = [];

    public function exec($sql)
    {
        $this->exec[] = $sql;
        $this->events[] = 'exec: ' . substr($sql, 0, 60);
        return 1;
    }

    /**
     * How many statements exec() ran.
     *
     * @return int
     */
    public function execCount()
    {
        return count($this->exec);
    }

    /**
     * Forgets the statements exec() ran.
     *
     * @return void
     */
    public function resetExec()
    {
        $this->exec = [];
    }

    public function prepare($sql)
    {
        $this->prepared[] = $sql;
        return new SchedFakeStatement($this);
    }

    public function query($sql)
    {
        $this->queried[] = $sql;
        $this->events[] = 'query: ' . substr($sql, 0, 60);
        return new SchedFakeStatement($this);
    }
}

/**
 * The service with the node table, the DNS and the image serving stood in
 * for, so the REAL look (waitUntilDue) and the REAL ordered serving run.
 */
class SchedLookService extends ImageVerify
{
    /** @var array<int, int|string> what _verifyImage() was asked to serve, and each look */
    public $served = [];
    /** @var callable|null fn(int $id) run after each image is served */
    public $afterServe = null;
    /** @var bool true to put 'look' in $served in place of a real look */
    public $countLooks = false;

    protected function _myNodes()
    {
        if ($this->noNodes) {
            return [];
        }
        $nodes = [(object)['id' => 7, 'storagegroupID' => 1]];
        if ($this->countLooks) {
            $nodes[] = (object)['id' => 8, 'storagegroupID' => 2];
        }
        return $nodes;
    }

    /** @var bool true when the read of the nodes gives nothing */
    public $noNodes = false;
    /** @var callable|null fn() run after each look for a deploy */
    public $onDeploy = null;
    /** @var callable|null fn() run in place of a reap, when set */
    public $onReap = null;

    protected function reapChunkIndex()
    {
        if (null === $this->onReap) {
            parent::reapChunkIndex();
            return;
        }
        $this->served[] = 'reap';
        ($this->onReap)();
    }

    public function child(?array $child)
    {
        $this->chunkIndexProc = $child;
    }

    public function lookDeploys()
    {
        $this->lookForDeploys();
    }

    protected function _checkDeployments(array $nodes): void
    {
        if (!$this->countLooks) {
            parent::_checkDeployments($nodes);
            return;
        }
        $ids = array_map(function ($node) {
            return $node->id;
        }, $nodes);
        $this->served[] = 'deploy ' . implode(',', $ids);
        if (null !== $this->onDeploy) {
            ($this->onDeploy)();
        }
    }

    protected function enabledImageIDs(array $ids)
    {
        return array_map('intval', $ids);
    }

    protected function _verifyImage($StorageNode, $imageID, $tick = false)
    {
        $this->served[] = (int)$imageID;
        if (null !== $this->afterServe) {
            return ($this->afterServe)((int)$imageID);
        }
        return true;
    }

    /** @var int[] how many images were served at each serveReplicaHashes() */
    public $hashedAfter = [];

    protected function serveReplicaHashes()
    {
        $this->hashedAfter[] = count($this->served);
    }

    public function look()
    {
        // A time already past: the wait before the look is the short one.
        $this->waitUntilDue(new \DateTime('-1 hour'));
    }

    protected function _serveRequests()
    {
        if (!$this->countLooks) {
            parent::_serveRequests();
            return;
        }
        $this->served[] = 'look';
        throw new \RuntimeException('db gone');
    }

    public function pass(array $ids)
    {
        $this->verifyImages($this->_myNodes()[0], $ids);
    }

    public function serveFor($verifications)
    {
        $this->serveNodeRequests($verifications, $this->_myNodes()[0], 3600);
    }
}

/**
 * A manager with a list of open flags the test changes while images are
 * served. The order is the real one: 1, then 3, then 2.
 */
class SchedLookManager
{
    /** @var array image id => flag */
    public $open = [];

    public function requestedImageIDs($nodeID, $dueSeconds)
    {
        $order = [1 => 0, 3 => 1, 2 => 2];
        $ids = array_keys($this->open);
        usort($ids, function ($a, $b) use ($order) {
            return [$order[$this->open[$a]], $a] <=> [$order[$this->open[$b]], $b];
        });
        return $ids;
    }

    public function clear($id)
    {
        unset($this->open[$id]);
    }

    public function requestedFlag($imageID, $nodeID)
    {
        return (int)($this->open[$imageID] ?? 0);
    }
}

/**
 * A database that hands out the recording handle.
 */
class SchedFakeDb
{
    /** @var SchedFakePdo */
    public $pdo;

    /** @var FogFakeDb answers the settings reads of the log writer */
    private $_plain;

    public function __construct()
    {
        $this->pdo = new SchedFakePdo();
        $this->_plain = new FogFakeDb();
    }

    public function link()
    {
        return $this->pdo;
    }

    /** @var int how often the connection was tested */
    public $pings = 0;

    public function ping()
    {
        $this->pings++;
        return true;
    }

    public function query($sql, $a = [], $params = [])
    {
        return $this->_plain->query($sql, $a, $params);
    }
}

/**
 * An in-memory ImageManifestFileManager.
 */
class SchedFakeManifests
{
    /** @var array "imageID|generation" => relative path => [size, sha256] */
    public $sets = [];

    public function hasGeneration($imageID, $generation)
    {
        return isset($this->sets[$imageID . '|' . $generation]);
    }

    public function forGeneration($imageID, $generation)
    {
        return $this->sets[$imageID . '|' . $generation] ?? [];
    }

    public function replace($imageID, $generation, array $files)
    {
        $this->sets[$imageID . '|' . $generation] = $files;
    }
}

/**
 * An in-memory ImageVerificationManager for one image on one node.
 */
class SchedFakeVerifications
{
    use CurrentRowFake;

    /** @var array<string, mixed> The row. */
    public $row = ['state' => 'verified', 'requested' => 0, 'readAt' => null];
    /** @var int how many times record() ran */
    public $records = 0;

    /**
     * One field of the row, read now (a test cannot hold it in a variable:
     * the row changes inside serveImage()).
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key)
    {
        return $this->row[$key];
    }

    /**
     * How many times record() ran.
     *
     * @return int
     */
    public function recordCount()
    {
        return $this->records;
    }

    public function dbNow()
    {
        return date('Y-m-d H:i:s');
    }

    public function requestedFlag($imageID, $nodeID)
    {
        return (int)$this->row['requested'];
    }

    public function record($imageID, $nodeID, array $values, $unlessRepairedAfter = null)
    {
        // The guard of the real upsert (its SQL runs in the DB test): no
        // write when the row was marked repairing at or after that time.
        if (null !== $unlessRepairedAfter && $this->repairedAfter($imageID, $nodeID, $unlessRepairedAfter)) {
            return;
        }
        $this->records++;
        foreach ($values as $k => $v) {
            $this->row[$k] = $v;
        }
    }

    public function repairedAfter($imageID, $nodeID, $time)
    {
        $at = $this->row['repairAt'] ?? null;
        return null !== $at
            && max((string)$at, (string)($this->row['requestedAt'] ?? '')) >= (string)$time;
    }

    public function clearRequested($imageID, $nodeID, $passStart)
    {
        $this->row['requested'] = 0;
    }

    public function demoteScheduled($imageID, $nodeID)
    {
        if (ImageIntegrity::SCHEDULED === (int)$this->row['requested']) {
            $this->row['requested'] = ImageIntegrity::DUE;
        }
    }

    /** @var bool the answer of repairWindowOpen(); its SQL runs in the DB test */
    public $window = false;
    /** @var int[] the seconds repairWindowOpen() was asked for */
    public $windowAsked = [];

    public function repairWindowOpen($imageID, $nodeID, $seconds)
    {
        $this->windowAsked[] = $seconds;
        return $this->window;
    }

    /**
     * The windows repairWindowOpen() was asked for, read now (a method, so a
     * check does not read a property the analyzer thinks it knows).
     *
     * @return int[]
     */
    public function askedWindows()
    {
        return $this->windowAsked;
    }

    /**
     * Forgets the windows asked for.
     *
     * @return void
     */
    public function resetAsked()
    {
        $this->windowAsked = [];
    }
}

$t = new FogChecks();

// ---- 1. The window ---------------------------------------------------------
/**
 * Ticks the real window code and returns the ticks at which the cron fired.
 *
 * @param string $cron    The cron value.
 * @param int    $base    The first tick.
 * @param int    $seconds How long to tick for.
 * @param callable $step  fn(int $i): int, the seconds to the next tick.
 *
 * @return int[]
 */
function schedFires($cron, $base, $seconds, callable $step)
{
    $fires = [];
    $last = null;
    $now = $base;
    for ($i = 0; $now <= $base + $seconds; $i++) {
        list($since, $until) = ImageVerify::scheduleWindow($last, $now);
        $last = $now;
        if (ImageVerify::scheduleFired($cron, $since, $until)) {
            $fires[] = $now;
        }
        $now += $step($i);
    }
    return $fires;
}

$base = strtotime('2030-01-01 00:00:20 UTC');
$exact = schedFires('30 * * * *', $base, 3 * 3600, function ($i) {
    return 60;
});
$t->check(
    'a minute 30 schedule fires once an hour on 60 second ticks, in the tick that holds it',
    [$base + 1800, $base + 5400, $base + 9000] === $exact
);
$t->check(
    'a schedule for a minute that does not come in the span never fires',
    [] === schedFires('45 23 * * *', $base, 3 * 3600, function ($i) {
        return 60;
    })
);
// Ticks that are not 60 seconds long (a look that ran late) still see every
// matching minute exactly once: the windows join.
$jitter = schedFires('*/5 * * * *', $base, 3 * 3600, function ($i) {
    return 45 + ($i * 37) % 61;
});
// The matches the span holds: every fifth minute from the first window's end
// to the last tick, counted by brute force.
$lastTick = $base;
$tick = $base;
for ($i = 0; $tick <= $base + 3 * 3600; $i++) {
    $lastTick = $tick;
    $tick += 45 + ($i * 37) % 61;
}
$expected = 0;
for ($m = $base - $base % 60 - 60 + 60; $m <= $lastTick; $m += 60) {
    if (0 === (int)gmdate('i', $m) % 5) {
        $expected++;
    }
}
$t->check(
    'ticks of uneven length see each matching minute exactly once (no miss, no double)',
    $expected === count($jitter) && $expected > 30
);
$t->check(
    'the first look covers the last 60 seconds',
    [1000 - 60, 1000] === ImageVerify::scheduleWindow(null, 1000)
);
$t->check(
    'after the first look the window starts where the last one ended',
    [1000, 1060] === ImageVerify::scheduleWindow(1000, 1060)
);
$t->check(
    'a window longer than the catch-up limit (7 days) is cut',
    [1000000 - 7 * 86400, 1000000]
        === ImageVerify::scheduleWindow(1000000 - 8 * 86400, 1000000)
        && [1000000 - 7200, 1000000]
        === ImageVerify::scheduleWindow(1000000 - 7200, 1000000)
);
// A look that was blocked (a long pass) still marks a minute it missed, once.
// The cron minute is 02:00 on 1 January. The look before it ended at 01:59:30.
$minute = \FOG\Util\FOGCron::parse(
    '0 2 1 1 *',
    false,
    strtotime('2030-12-30 12:00:00 UTC')
);
$fireOn = function ($last, $now) {
    list($since, $until) = ImageVerify::scheduleWindow($last, $now);
    return ImageVerify::scheduleFired('0 2 1 1 *', $since, $until);
};
$t->check(
    'a look 2 hours after the cron minute (a pass ran long) still fires, once',
    $fireOn($minute - 30, $minute + 7200)
        && !$fireOn($minute + 7200, $minute + 7260)
);
$t->check(
    'a look 8 days after the cron minute does not fire: the flag could not have lived so long',
    !$fireOn($minute - 30, $minute + 8 * 86400)
);

// ---- 2. markScheduled(): the statement -------------------------------------
$db = new SchedFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
$mgr = new ImageVerificationManager();
$mgr->markScheduled([7, 8, 7]);
$sql = $db->pdo->exec[0] ?? '';
$t->check(
    'markScheduled() is one statement for all the nodes, with each id once',
    1 === $db->pdo->execCount() && false !== strpos($sql, '`ngmID` IN (7,8)')
);
$t->check(
    'it creates the row a copy lacks (INSERT ... SELECT, one row for each image and node)',
    0 === strpos($sql, 'INSERT INTO `imageVerifications`')
        && false !== strpos($sql, ' SELECT `images`.`imageID`, `nfsGroupMembers`.`ngmID`, 3, NOW()')
        && false !== strpos($sql, 'GROUP BY `images`.`imageID`, `nfsGroupMembers`.`ngmID`')
);
$t->check(
    'it takes only the enabled images of the node\'s own storage group',
    false !== strpos($sql, "`images`.`imageEnabled` = '1'")
        && false !== strpos($sql, '`imageGroupAssoc`.`igaStorageGroupID` = `nfsGroupMembers`.`ngmGroupID`')
);
$t->check(
    'it never lowers a REQUESTED: the update keeps a 1 and sets a 3 on anything else',
    false !== strpos(
        $sql,
        'ON DUPLICATE KEY UPDATE `ivRequestedAt` = NOW(), '
        . '`ivRequested` = IF(`ivRequested` = 1, 1, 3)'
    )
);
$t->check(
    'it never writes ivState, so a copy keeps Verified while the files are read again',
    false === strpos($sql, 'ivState')
);
$db->pdo->resetExec();
$mgr->markScheduled([]);
$t->check('no node means no statement', 0 === $db->pdo->execCount());

// ---- 3. The look: order and expiry ------------------------------------------
$mgr->requestedImageIDs(5, 3600);
$ids = $db->pdo->prepared[count($db->pdo->prepared) - 1];
$t->check(
    'the look serves a request (1) before a scheduled one (3) before a due one (2)',
    false !== strpos($ids, 'ORDER BY FIELD(`ivRequested`, 1, 3, 2)')
);
$t->check(
    'a scheduled flag is work for seven days after it was set, and no longer',
    false !== strpos(
        $ids,
        '(`ivRequested` = 3 AND `ivRequestedAt` > NOW() - INTERVAL 7 DAY)'
    )
);
$mgr->anyRequested(3600);
$any = $db->pdo->queried[count($db->pdo->queried) - 1];
$t->check(
    'the cheap "is anything open" look sees a scheduled flag too, with the same expiry',
    false !== strpos($any, '`ivRequested` = 3 AND `ivRequestedAt` > NOW() - INTERVAL 7 DAY')
);

// A recopy (markDue) during a scheduled check keeps the 3, so the forced
// re-read is not lost; it keeps a 1 too, and lowers nothing else.
$mgr->markDue(10, 2);
$due = $db->pdo->prepared[count($db->pdo->prepared) - 1];
$t->check(
    'markDue() keeps a REQUESTED (1) and a SCHEDULED (3), and sets a DUE (2) on anything else',
    false !== strpos(
        $due,
        '`ivRequested` = IF(`ivRequested` IN (1, 3), `ivRequested`, 2)'
    )
);

// ---- 4. serveImage() with flag 3 -------------------------------------------
$work = sys_get_temp_dir() . '/fog-ivsch-' . getmypid();
$root = $work . '/ftp';
$folder = $root . '/img1';
mkdir($folder . '/sub', 0777, true);
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        ($entry->isDir() && !$entry->isLink())
            ? @rmdir($entry->getPathname())
            : @unlink($entry->getPathname());
    }
    @rmdir($work);
});
ImageVerify::$log = $work . '/iv.log';
FogTestHarness::setStatic('FOGBase', 'DB', new FogFakeDb());
// verifyFolder() reads this setting for the hash; 0 is the plain read.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

$old = time() - 7200;
foreach ([$folder . '/d1.img' => 'A', $folder . '/sub/d2.img' => 'B'] as $path => $c) {
    file_put_contents($path, str_repeat($c, 4000));
    touch($path, $old);
}
$manifests = new SchedFakeManifests();
$iv = new SchedFakeVerifications();
$current = function () {
    return true;
};

/**
 * One pass of the real code on this image and node.
 *
 * @param bool $tick True for the 60 second look.
 *
 * @return bool serveImage()'s answer: a row was written
 */
function schedPass($tick)
{
    global $iv, $manifests, $folder, $root, $current;
    return ImageVerify::serveImage(
        $iv,
        $manifests,
        2,
        10,
        'img1',
        1,
        $folder,
        $root,
        true,
        $current,
        $tick,
        'node2'
    );
}

FileHashFakes::$now = '2030-01-01 10:00:00';
$t->check(
    'premise: the first pass hashes both files and records Verified',
    schedPass(false) && 'verified' === $iv->row['state']
);
FileHashFakes::$now = '2030-01-02 10:00:00';
FileHashFakes::resetCounters();
$t->check(
    'premise: with no flag a second pass reads nothing again',
    schedPass(true) && 0 === FileHashFakes::$stores
);
$iv->row['requested'] = ImageIntegrity::SCHEDULED;
FileHashFakes::$now = '2030-01-03 10:00:00';
FileHashFakes::resetCounters();
$ok = schedPass(true);
$t->check(
    'a scheduled flag forces a read of every file (force reaches hashFor), served by the look',
    $ok && 2 === FileHashFakes::$stores
        && '2030-01-03 10:00:00' === $iv->get('readAt')
);
$t->check(
    'the pass clears the scheduled flag and the row kept Verified, never Pending',
    0 === $iv->get('requested') && 'verified' === $iv->get('state')
);
// A scheduled pass records a failure, from the look as well.
file_put_contents($folder . '/d1.img', str_repeat('C', 4000));
touch($folder . '/d1.img', $old);
$iv->row['requested'] = ImageIntegrity::SCHEDULED;
$iv->records = 0;
FileHashFakes::$now = '2030-01-04 10:00:00';
$ok = schedPass(true);
$t->check(
    'a scheduled pass records a Failed result, even from the look',
    $ok && 1 === $iv->recordCount() && 'failed' === $iv->get('state')
);
// The control: a DUE flag from the look does not record the same failure.
$iv->row['state'] = 'verified';
$iv->row['requested'] = ImageIntegrity::DUE;
$iv->records = 0;
$ok = schedPass(true);
$t->check(
    'control: a due flag from the look writes no failure, so the scheduled case above is not a trivial pass',
    !$ok && 0 === $iv->recordCount() && 'verified' === $iv->get('state')
);

// A young file (still being written, or just recopied) gives Unavailable. From
// the look, a scheduled pass withholds that result and keeps the flag, as a
// due pass does; the full pass records it.
touch($folder . '/d1.img', time());
$iv->row['state'] = 'verified';
$iv->row['requested'] = ImageIntegrity::SCHEDULED;
$iv->records = 0;
$ok = schedPass(true);
$t->check(
    'a scheduled pass from the look withholds an Unavailable result (a young file): no row, and the flag drops to due',
    !$ok && 0 === $iv->recordCount() && 'verified' === $iv->get('state')
        && ImageIntegrity::DUE === $iv->get('requested')
);
// Its forced read is done, so the next look reads only what changed: the
// old file comes from the cache, not from a second full read.
FileHashFakes::resetCounters();
schedPass(true);
$t->check(
    'the next look after a withheld scheduled pass does not read the whole image again',
    0 === FileHashFakes::$stores
);
// The file settles (back to its manifest content, and old): the due look
// records Verified, and the read time is the scheduled read of the other
// file, not an older one, so the copy is not Expired.
file_put_contents($folder . '/d1.img', str_repeat('A', 4000));
touch($folder . '/d1.img', $old);
// What the replicator does after a recopy. The test runs inside one second,
// so the ctime alone would not tell the cache the file changed.
FileHashCache::forget(2, FileHashCache::remoteKey($folder, '', 'd1.img'));
FileHashFakes::$now = '2030-01-05 10:00:00';
$ok = schedPass(true);
$t->check(
    'once the young file settles, the due look records Verified with the fresh read time',
    $ok && 'verified' === $iv->get('state') && 0 === $iv->get('requested')
        && '2030-01-04 10:00:00' === $iv->get('readAt')
);
// A scheduled pass that read nothing (the folder cannot be read) keeps its
// flag, so the forced read still happens once the folder is back.
$realFolder = $folder;
$folder = $root . '/no-such-image';
$iv->row['requested'] = ImageIntegrity::SCHEDULED;
$iv->records = 0;
$ok = schedPass(true);
$folder = $realFolder;
$t->check(
    'a scheduled look that read no file (the folder is unreadable) keeps the scheduled flag',
    !$ok && 0 === $iv->recordCount()
        && ImageIntegrity::SCHEDULED === $iv->get('requested')
);
touch($folder . '/d1.img', time());
$iv->row['requested'] = ImageIntegrity::SCHEDULED;
$ok = schedPass(false);
$t->check(
    'the full pass records that Unavailable result and clears the flag',
    $ok && 'unavailable' === $iv->get('state') && 0 === $iv->get('requested')
);
touch($folder . '/d1.img', $old);

// A generation 0 image has no manifest. The schedule forces a read like an
// administrator's request does, but it must not baseline: the copy may
// already be corrupt. Only REQUESTED records the first manifest.
$mf0 = new SchedFakeManifests();
$iv0 = new SchedFakeVerifications();
$iv0->row = ['state' => 'notverified', 'requested' => ImageIntegrity::SCHEDULED, 'readAt' => null];
ImageVerify::serveImage($iv0, $mf0, 2, 20, 'img0', 0, $folder, $root, true, $current, false, 'node2');
$t->check(
    'generation 0, scheduled pass: no manifest is recorded and the row stays Not Verified',
    [] === $mf0->sets && 'notverified' === $iv0->get('state')
);
$iv0->row['requested'] = ImageIntegrity::REQUESTED;
ImageVerify::serveImage($iv0, $mf0, 2, 20, 'img0', 0, $folder, $root, true, $current, false, 'node2');
$t->check(
    'generation 0, requested pass: the manifest is recorded and the row is Verified',
    isset($mf0->sets['20|0']) && 'verified' === $iv0->get('state')
);

// ---- 4b. The repair window (#2429 phase 4, #4321) --------------------------
// After the replicator recopied a file, any pass inside the window records
// only a Verified result. The window is the full pass interval. A Verified
// result clears ivRepairAt and the attempts.
$settingsRestore = ['IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()]];
$repairSettings = function ($on, $sleep = '3600') {
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        [
            'IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()],
            'IMAGEVERIFYREPAIR' => ['value' => $on ? '1' : '0', 'ts' => time()],
            'IMAGEVERIFYSLEEPTIME' => ['value' => $sleep, 'ts' => time()],
        ]
    );
};
$repairSettings(true);
// The row is Verified with a recopy under way; the file is now wrong.
file_put_contents($folder . '/d1.img', str_repeat('C', 4000));
touch($folder . '/d1.img', $old);
$iv->row['state'] = 'verified';
$iv->row['requested'] = ImageIntegrity::SCHEDULED;
$iv->row['repairAt'] = '2030-02-01 10:00:00';
$iv->row['repairAttempts'] = 2;
$iv->window = true;
$iv->resetAsked();
$iv->records = 0;
FileHashFakes::$now = '2030-02-01 10:30:00';
$ok = schedPass(false);
$t->check(
    'inside the repair window a scheduled pass withholds a Failed result: no row written, the state stays, and the flag drops to DUE (no full read on every look)',
    !$ok && 0 === $iv->recordCount() && 'verified' === $iv->get('state')
        && ImageIntegrity::DUE === $iv->get('requested')
);
$t->check(
    'the window asked of the manager is the full pass interval, IMAGEVERIFYSLEEPTIME',
    [3600] === $iv->askedWindows()
);
$iv->window = false;
$iv->records = 0;
$ok = schedPass(false);
$t->check(
    'outside the window the same Failed result is recorded; it clears the window (ivRepairAt) and keeps the attempts, so the cap holds',
    $ok && 1 === $iv->recordCount() && 'failed' === $iv->get('state')
        && null === $iv->get('repairAt') && 2 === $iv->get('repairAttempts')
);
// The file is right again. Inside the window a Verified result is recorded,
// and it clears the window and the attempts.
file_put_contents($folder . '/d1.img', str_repeat('A', 4000));
touch($folder . '/d1.img', $old);
$iv->row['requested'] = ImageIntegrity::SCHEDULED;
// The mark was before this pass began (the fake clock is the real one).
$iv->row['repairAt'] = date('Y-m-d H:i:s', time() - 3600);
$iv->window = true;
$iv->records = 0;
FileHashFakes::$now = '2030-02-01 11:00:00';
$ok = schedPass(false);
$t->check(
    'inside the window a Verified result is recorded and clears ivRepairAt and the attempts',
    $ok && 1 === $iv->recordCount() && 'verified' === $iv->get('state')
        && null === $iv->get('repairAt') && 0 === $iv->get('repairAttempts')
);
// A pass that began before the replicator marked the copy as repairing: its
// Verified result comes from a read of a file that may be deleted since. The
// mark is later than the pass start, so nothing is written, the repair
// fields stay, and the row stays Pending and DUE.
file_put_contents($folder . '/d1.img', str_repeat('A', 4000));
touch($folder . '/d1.img', $old);
$iv->row['state'] = 'pending';
$iv->row['requested'] = ImageIntegrity::DUE;
$iv->row['repairAt'] = date('Y-m-d H:i:s', time() + 3600);
$iv->row['repairAttempts'] = 1;
$iv->window = true;
$iv->records = 0;
FileHashFakes::$now = '2030-02-01 11:15:00';
$ok = schedPass(true);
$t->check(
    'a Verified result from a pass that began before the repair mark is withheld: no write, the repair fields stay, the row stays Pending and DUE',
    !$ok && 0 === $iv->recordCount() && 'pending' === $iv->get('state')
        && null !== $iv->get('repairAt') && 1 === $iv->get('repairAttempts')
        && ImageIntegrity::DUE === $iv->get('requested')
);
$iv->row['repairAt'] = date('Y-m-d H:i:s', time() - 3600);
$ok = schedPass(true);
$t->check(
    'the same Verified result with the repair mark before the pass began is written and clears the repair fields',
    $ok && 'verified' === $iv->get('state') && null === $iv->get('repairAt')
        && 0 === $iv->get('repairAttempts')
);
$iv->row['repairAt'] = null;
// An administrator's request is exempt from the window: it records its real
// result, from the look as well.
file_put_contents($folder . '/d1.img', str_repeat('C', 4000));
touch($folder . '/d1.img', $old);
$iv->row['requested'] = ImageIntegrity::REQUESTED;
$iv->records = 0;
FileHashFakes::$now = '2030-02-01 11:30:00';
$ok = schedPass(true);
$t->check(
    'inside the window a requested pass (administrator Verify) records its Failed result',
    $ok && 1 === $iv->recordCount() && 'failed' === $iv->get('state')
);
// A DUE look stays withheld in the window (it is cheap: it uses the cache).
$iv->row['state'] = 'verified';
$iv->row['requested'] = ImageIntegrity::DUE;
$iv->records = 0;
$ok = schedPass(true);
$t->check(
    'inside the window a due look still withholds a Failed result and keeps its flag',
    !$ok && 0 === $iv->recordCount() && ImageIntegrity::DUE === $iv->get('requested')
);
// The setting off (#4321): the row alone decides, so the same rules hold. The
// replicator marked the copy Pending an hour ago and counts no attempt.
$repairSettings(false);
$offMark = function ($requested) {
    global $iv;
    $iv->row['state'] = 'pending';
    $iv->row['requested'] = $requested;
    $iv->row['repairAt'] = date('Y-m-d H:i:s', time() - 3600);
    $iv->row['requestedAt'] = $iv->row['repairAt'];
    $iv->row['repairAttempts'] = 0;
    $iv->window = true;
    $iv->resetAsked();
    $iv->records = 0;
};
$offMark(ImageIntegrity::DUE);
FileHashFakes::$now = '2030-02-01 12:00:00';
$ok = schedPass(false);
$t->check(
    'setting off, inside the window: the full pass writes no Failed result and the row stays Pending',
    !$ok && 0 === $iv->recordCount() && 'pending' === $iv->get('state')
        && [3600] === $iv->askedWindows()
);
$offMark(ImageIntegrity::REQUESTED);
$ok = schedPass(true);
$t->check(
    'setting off, inside the window: an administrator\'s request records its Failed result and keeps the window',
    $ok && 1 === $iv->recordCount() && 'failed' === $iv->get('state')
        && null !== $iv->get('repairAt')
);
$offMark(ImageIntegrity::DUE);
$iv->window = false;
$ok = schedPass(false);
$t->check(
    'setting off, after the window: the Failed result is recorded and clears the window',
    $ok && 1 === $iv->recordCount() && 'failed' === $iv->get('state')
        && null === $iv->get('repairAt')
);
file_put_contents($folder . '/d1.img', str_repeat('A', 4000));
touch($folder . '/d1.img', $old);
FileHashCache::forget(2, FileHashCache::remoteKey($folder, '', 'd1.img'));
$offMark(ImageIntegrity::DUE);
$ok = schedPass(true);
$t->check(
    'setting off, inside the window: a Verified result is recorded and closes the window',
    $ok && 1 === $iv->recordCount() && 'verified' === $iv->get('state')
        && null === $iv->get('repairAt')
);
// The replicator marks the copy while the pass runs. $current runs after the
// files are read and before the result is written.
$offMark(ImageIntegrity::DUE);
$iv->row['state'] = 'verified';
$iv->row['repairAt'] = null;
$iv->row['requestedAt'] = null;
$current = function () {
    global $iv;
    $iv->row['state'] = 'pending';
    $iv->row['repairAt'] = $iv->row['requestedAt'] = $iv->dbNow();
    return true;
};
$ok = schedPass(true);
$t->check(
    'setting off: a pass that began before the first mark writes no Verified result',
    !$ok && 0 === $iv->recordCount() && 'pending' === $iv->get('state')
        && ImageIntegrity::DUE === $iv->get('requested')
);
// The second mark in one window moves ivRequestedAt only.
$offMark(ImageIntegrity::DUE);
$current = function () {
    global $iv;
    $iv->row['requestedAt'] = $iv->dbNow();
    return true;
};
$ok = schedPass(true);
$t->check(
    'setting off: a pass that began before the second mark in one window writes no Verified result',
    !$ok && 0 === $iv->recordCount() && 'pending' === $iv->get('state')
        && null !== $iv->get('repairAt') && ImageIntegrity::DUE === $iv->get('requested')
);
$current = function () {
    return true;
};
$iv->row['repairAt'] = null;
// Restore the file and the settings for the sections below.
file_put_contents($folder . '/d1.img', str_repeat('A', 4000));
touch($folder . '/d1.img', $old);
FogTestHarness::setStatic('FOGBase', '_settingsCache', $settingsRestore);

// ---- 5. The setting: refused on save, logged once in the service -----------
$bad = ['bad', '* * * *', '* * * * * *', '99 * * * *', '0 25 * * *',
    '0 2 * * x', '0 0 30 2 *', '*/0 * * * *', '0 2 * * 0; rm'];
$refused = [];
foreach ($bad as $value) {
    try {
        ImageIntegrity::normalizeSchedule($value);
    } catch (\Exception $e) {
        $refused[] = $value;
    }
}
$t->check(
    'an invalid cron is refused: ' . implode(' | ', $bad),
    $bad === $refused
);
$t->check(
    'an empty value is allowed and means off',
    '' === ImageIntegrity::normalizeSchedule('') && '' === ImageIntegrity::normalizeSchedule("  \n ")
);
$t->check(
    'a valid cron is accepted and its spaces are made single',
    '0 2 * * 0' === ImageIntegrity::normalizeSchedule("  0   2 *\t* 0 ")
        && '*/15 1-5 * 1,6 1-5' === ImageIntegrity::normalizeSchedule('*/15 1-5 * 1,6 1-5')
);
$src = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/FOGConfigurationPage.php'
);
$post = substr($src, (int)strpos($src, 'public function settingsPost()'));
$post = substr($post, 0, (int)strpos($post, "\n    public function ", 10));
$case = (int)strpos($post, "case 'IMAGEVERIFYSCHEDULE':");
$t->check(
    'the settings page runs the value through normalizeSchedule() in its per-key switch',
    $case > 0
        && false !== strpos(
            substr($post, $case, 400),
            '$set = ImageIntegrity::normalizeSchedule($set ?? \'\')'
        )
);
// The service: a bad value is off, and is logged once for each distinct value.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [
        'IMAGEVERIFYGLOBALENABLED' => ['value' => '1', 'ts' => time()],
        'IMAGEVERIFYSCHEDULE' => ['value' => '99 * * * *', 'ts' => time()]
    ]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$svc = (new \ReflectionClass(ImageVerify::class))->newInstanceWithoutConstructor();
$look = new \ReflectionMethod($svc, '_markSchedule');
$look->setAccessible(true);
@unlink(ImageVerify::$log);
$dbs = new SchedFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $dbs);
$look->invoke($svc);
$look->invoke($svc);
$logged = is_file(ImageVerify::$log) ? (string)file_get_contents(ImageVerify::$log) : '';
$t->check(
    'a bad value is logged once, not at every look, and marks nothing',
    1 === substr_count($logged, 'is not valid and is off') && 0 === $dbs->pdo->execCount()
);
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [
        'IMAGEVERIFYGLOBALENABLED' => ['value' => '1', 'ts' => time()],
        'IMAGEVERIFYSCHEDULE' => ['value' => '1 2 3', 'ts' => time()]
    ]
);
$look->invoke($svc);
$logged = (string)file_get_contents(ImageVerify::$log);
$t->check(
    'a different bad value is logged again',
    2 === substr_count($logged, 'is not valid and is off')
);

// ---- 6. The real look (waitUntilDue) ---------------------------------------
// The schedule is `* * * * *`, so the first look's window always holds a
// matching minute and no clock stub is needed. The database records every
// statement in order; the node table and the serving of one image are stood
// in for by SchedLookService.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [
        'IMAGEVERIFYGLOBALENABLED' => ['value' => '1', 'ts' => time()],
        'IMAGEVERIFYSCHEDULE' => ['value' => '* * * * *', 'ts' => time()],
        'IMAGEVERIFYSLEEPTIME' => ['value' => '3600', 'ts' => time()]
    ]
);
$lookDb = new SchedFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $lookDb);
$svc2 = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
$svc2->look();
$ev = $lookDb->pdo->events;
$markAt = -1;
$anyAt = -1;
foreach ($ev as $i => $e) {
    if (0 === strpos($e, 'exec: INSERT INTO `imageVerifications`') && $markAt < 0) {
        $markAt = $i;
    }
    if (0 === strpos($e, 'query: SELECT 1 FROM `imageVerifications`') && $anyAt < 0) {
        $anyAt = $i;
    }
}
$t->check(
    'the look marks the schedule first (markScheduled on its node), then looks for requests',
    $markAt >= 0 && $anyAt > $markAt
        && false !== strpos($lookDb->pdo->exec[0], '`ngmID` IN (7)')
);
// Nothing is open, so a look with the schedule off marks nothing and still looks.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [
        'IMAGEVERIFYGLOBALENABLED' => ['value' => '1', 'ts' => time()],
        'IMAGEVERIFYSCHEDULE' => ['value' => '', 'ts' => time()],
        'IMAGEVERIFYSLEEPTIME' => ['value' => '3600', 'ts' => time()]
    ]
);
$lookDb2 = new SchedFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $lookDb2);
$svc3 = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
$svc3->look();
$t->check(
    'with the schedule empty (off) the look marks nothing',
    0 === $lookDb2->pdo->execCount() && count($lookDb2->pdo->events) >= 1
);

// An administrator's Verify that arrives during a long scheduled list is
// served next, not after the list: the list is read again after each image.
$lm = new SchedLookManager();
$lm->open = [11 => 3, 12 => 3, 13 => 3, 14 => 3];
$svc4 = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
$svc4->afterServe = function ($id) use ($lm) {
    $lm->clear($id);
    // The first scheduled image is done; an administrator clicks Verify.
    if (11 === $id) {
        $lm->open[99] = 1;
    }
};
$svc4->serveFor($lm);
$t->check(
    'a request (1) that appears after the first scheduled image (3) is served next, before the other 3s',
    [11, 99, 12, 13, 14] === $svc4->served
);
$t->check(
    'the replica files that a group master waits for are hashed after each image, not only after the list',
    [1, 2, 3, 4, 5] === $svc4->hashedAfter
);
// A flag that stays after its image was served (a young file kept for a
// retry) is not served again in the same look.
$lm2 = new SchedLookManager();
$lm2->open = [21 => 3, 22 => 2];
$svc5 = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
$svc5->serveFor($lm2);
$t->check(
    'an image whose flag stays is served once for the look, so the look ends',
    [21, 22] === $svc5->served
);
// An administrator's Verify on an image this look already served is served
// again, next, and only once: a request the pass cannot serve keeps its flag
// and must not make the look loop.
$lm3 = new SchedLookManager();
$lm3->open = [31 => 3, 32 => 3, 33 => 3];
$svc6 = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
$svc6->afterServe = function ($id) use ($lm3) {
    // 31 is never cleared after its second serve: a request it cannot serve.
    if (31 === $id && 1 === $lm3->requestedFlag(31, 7)) {
        return;
    }
    $lm3->clear($id);
    if (31 === $id) {
        $lm3->open[31] = 1;
    }
};
$svc6->serveFor($lm3);
$t->check(
    'a Verify pressed on an already served image is served next, once, and the look ends',
    [31, 31, 32, 33] === $svc6->served
);
// An error keeps the flag of a request. The image is not read a second time
// in the same look, and the next image is served (#3469).
$lm4 = new SchedLookManager();
$lm4->open = [41 => 1, 42 => 1];
$svc7 = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
$svc7->afterServe = function ($id) use ($lm4) {
    if (41 === $id) {
        return false;
    }
    $lm4->clear($id);
};
$svc7->serveFor($lm4);
$t->check(
    'a request that ends in an error is served once for the look, and the next one follows',
    [41, 42] === $svc7->served
);

// A full pass takes hours, so it looks for requests between two images: once,
// and again when REQUEST_TICK is over.
$svc8 = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
$svc8->countLooks = true;
$tick = new \ReflectionProperty(ImageVerify::class, '_nextRequestTick');
$tick->setAccessible(true);
$svc8->afterServe = function ($id) use ($svc8, $tick) {
    if (53 === $id) {
        $tick->setValue($svc8, time() - 1);
    }
};
$svc8->pass([51, 52, 53, 54]);
// Between the same images it looks for a waiting deploy of an archived
// generation on any node, with its own tick (#4367).
$look = ['look'];
$t->check(
    'a full pass looks for requests between two images, at most once for each tick, and an error in it does not end the pass',
    [51, 'look', 52, 53, 'look', 54] === array_values(array_diff($svc8->served, ['deploy 7,8']))
        && $tick->getValue($svc8) > time()
);
$t->check(
    'a full pass looks for a waiting deploy on every node after the first image, once for each tick',
    [51, 'deploy 7,8', 'look', 52, 53, 'look', 54] === $svc8->served
);
$deployTick = new \ReflectionProperty(ImageVerify::class, '_nextDeployTick');
$deployTick->setAccessible(true);
$result = new \ReflectionProperty(ImageVerify::class, 'deploymentResult');
$result->setAccessible(true);
$newService = function () {
    $svc = (new \ReflectionClass(SchedLookService::class))->newInstanceWithoutConstructor();
    $svc->countLooks = true;
    return $svc;
};
// A list of requested images takes as long as a full pass.
$lm5 = new SchedLookManager();
$lm5->open = [61 => 1, 62 => 1, 63 => 1];
$svc9 = $newService();
$svc9->afterServe = function ($id) use ($lm5, $svc9, $deployTick) {
    $lm5->clear($id);
    if (62 === $id) {
        $deployTick->setValue($svc9, time() - 1);
    }
};
$svc9->serveFor($lm5);
$t->check(
    'the serving of requests looks for a waiting deploy too, once for each tick',
    ['deploy 7,8', 'deploy 7,8'] === array_values(array_filter($svc9->served, 'is_string'))
        && 5 === count($svc9->served)
        && is_int($svc9->served[0]) && is_int($svc9->served[2])
);
// A preparation that ends soon is recorded in the same look.
$svc10 = $newService();
$svc10->child(['job' => ['kind' => 'deploy-prepare', 'id' => 4]]);
$svc10->onReap = function () use ($svc10, $result) {
    if (count($svc10->served) > 2) {
        $svc10->child(null);
        $result->setValue($svc10, ['id' => 4]);
    }
};
$svc10->onDeploy = function () use ($svc10, $result) {
    $result->setValue($svc10, null);
};
$svc10->lookDeploys();
$t->check(
    'a preparation that ends within the tick is recorded by the look that started it',
    ['deploy 7,8', 'reap', 'reap', 'deploy 7,8'] === $svc10->served
);
// Two computers wait: the look prepares and records both.
$svc13 = $newService();
$svc13->onDeploy = function () use ($svc13, $result) {
    $result->setValue($svc13, null);
    $left = 3 - count(array_keys($svc13->served, 'deploy 7,8', true));
    $svc13->child($left > 0 ? ['job' => ['kind' => 'deploy-prepare', 'id' => $left]] : null);
};
$svc13->onReap = function () use ($svc13, $result) {
    $svc13->child(null);
    $result->setValue($svc13, ['id' => 1]);
};
$svc13->lookDeploys();
$t->check(
    'a second waiting deploy is prepared and recorded in the same look',
    ['deploy 7,8', 'reap', 'deploy 7,8', 'reap', 'deploy 7,8'] === $svc13->served
);
// A result that cannot be recorded does not make the look run in a circle.
$svc14 = $newService();
$result->setValue($svc14, ['id' => 5]);
$svc14->lookDeploys();
$t->check(
    'a result that is not recorded ends the look, and the tick is set',
    ['deploy 7,8'] === $svc14->served && $deployTick->getValue($svc14) > time()
);
// No nodes is a read that failed: nothing is stopped or recorded.
$svc15 = $newService();
$svc15->noNodes = true;
$svc15->lookDeploys();
$t->check(
    'with no node read, the look does nothing until the next tick',
    [] === $svc15->served && $deployTick->getValue($svc15) > time()
);
// The lock of the image files of an index child is not kept for an image.
$svc11 = $newService();
$svc11->child(['free' => function () {
}]);
$svc11->onReap = function () use ($svc11) {
    $svc11->child(['free' => null]);
};
$svc11->lookDeploys();
// Any other child runs on, and the pass does not wait for it.
$svc12 = $newService();
$svc12->child(['job' => ['kind' => 'restore']]);
$svc12->onReap = function () {
};
$svc12->lookDeploys();
$t->check(
    'the look waits until a file lock is free, and does not wait for a restore',
    ['deploy 7,8', 'reap'] === $svc11->served && ['deploy 7,8'] === $svc12->served
);

// The schedule window starts when the service starts, so a minute that falls
// inside the first full pass (which runs before the first look) still fires.
$lastLook = new \ReflectionProperty(ImageVerify::class, '_lastScheduleLook');
$lastLook->setAccessible(true);
$started = (new \ReflectionClass(ImageVerify::class))->newInstanceWithoutConstructor();
$ctor = new \ReflectionMethod(ImageVerify::class, '__construct');
$before = time();
// The real constructor: under the harness it reads its settings from the
// cache, so it runs whole.
$ctor->invoke($started);
$t->check(
    'service start sets the schedule window start',
    is_int($lastLook->getValue($started)) && $lastLook->getValue($started) >= $before
);

$t->finish();
