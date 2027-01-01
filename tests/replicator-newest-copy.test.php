<?php
/**
 * Replication copies an image from the group that holds the newest copy
 * (#2961, ADR 0060).
 *
 * THE RISK. A capture can land on the master of a group that is not the
 * image's primary group. If the primary group's master keeps copying out, it
 * overwrites that capture with the old files. If the new source copies into a
 * group a capture is pending into, or an old transfer keeps running, old files
 * land in the folder of the new capture. This runs the REAL _replicateGroup()
 * of FOGReplicator, the REAL image descriptor of SyncReplicator and the REAL
 * replicateItems() of FOGService, lifted into one class by
 * tests/lib/replicate-items-harness.php, on real files. The outside world is
 * faked: the FTP server (the files are local folders), the lftp launch and the
 * newest-copy answers (their SQL runs in tests/image-source-db.test.php).
 *
 * The world: group 1 (primary) has master 11 and node 12; group 2 has master
 * 51 and node 52; group 3 has master 81. Node 11 holds the old image, node 51
 * the new one. The cases:
 *
 *  1. no flag: the group 1 master copies to 51 and 81, as today
 *  2. flag on group 2, daemon on node 11: no group pass, no lftp to 51 or 81,
 *     the log names group 2 and stops a running group transfer
 *  3. flag on group 2, daemon on node 51: lftp opens node 11 and node 81, the
 *     file only the target has is deleted, the other node pass still runs
 *  4. no flag, a capture pending into group 2: lftp to group 3 only
 *  5. a transfer into node 51 runs when the pending capture appears: stopped
 *  6. the source flips between the compare and the launch: no lftp, no more
 *     delete
 *  7. the node pass of the group that holds the newest copy still runs
 *
 * Usage: php tests/replicator-newest-copy.test.php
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

require_once __DIR__ . '/lib/replicate-items-harness.php';

// The key of this node, which signs the question about a managed copy.
$pki = sys_get_temp_dir() . '/fog-rnew-pki-' . bin2hex(random_bytes(6));
define('FOG_PKI_DIR', $pki);

FogTestHarness::boot('replicator-newest-copy');
register_shutdown_function(static function () use ($pki) {
    exec('rm -rf ' . escapeshellarg($pki));
});
\FOG\Net\NodeIdentity::ensureKey();

ReplicateItemsHarness::load(
    <<<'PHP'
    public $deleted = [];
    public $_link;
    private $cwd;
    public function chdirStub($path) { $this->cwd = realpath($path); return false !== $this->cwd; }
    public function pwdStub() { return $this->cwd; }
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    // When $unlink is on, a delete really removes the file, as the FTP server
    // does. A stub that only records the call leaves the file there, and the
    // compare after a delete then reads a file that is still present. Off,
    // the other cases keep their fixtures between runs, because the stub
    // never copies the file back as lftp does.
    public static $unlink = false;
    public function delete($p) { $this->deleted[] = $p; if (self::$unlink && is_file($p)) { unlink($p); } }
    public function rawlist($arg) {
        // As vsftpd: -a shows . and .., and a folder that is not there has no line.
        $all = 0 === strpos($arg, '-a ');
        $arg = $all ? substr($arg, 3) : $arg;
        $lines = [];
        foreach (is_dir($arg) ? scandir($arg) : [] as $name) {
            if (!$all && ('.' === $name || '..' === $name)) { continue; }
            $full = $arg . '/' . $name;
            $lines[] = sprintf(
                '%s    1 0        0        %8d Dec 02 12:00 %s',
                is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--',
                is_file($full) ? filesize($full) : 4096,
                $name
            );
        }
        return $lines;
    }
PHP
    ,
    true
);

if (!defined('DS')) {
    define('DS', DIRECTORY_SEPARATOR);
}

$replicator = dirname(__DIR__) . '/packages/web/src/Service/FOGReplicator.php';
$sync = dirname(__DIR__) . '/packages/web/src/Service/SyncReplicator.php';

// The Image model of the newest-copy rules, as the replicator asks it. The
// answers are the test's; the SQL is image-source-db's.
eval(
    'namespace FOGTest;'
    . 'use FOG\\Service\\FileHashCache;'
    . 'class ImageModel {'
    . '  public static $primary = 1; public static $flag = 0;'
    . '  public static function source() { return self::$flag ?: self::$primary; }'
    . '  public static function getPrimaryGroup($g, $i) { return (int)$g === self::$primary; }'
    . '  public static function isReplicationSource($g, $i) { return (int)$g === self::source(); }'
    . '  public static function replicationSourceGroupID($i) { return self::source(); }'
    . '}'
    . 'class Rep extends Svc {'
    . '  const IMAGE_TRANSFER_LOG = "fogreplicator.log";'
    . '  public $_current = null;'
    . '  public static $gen = 3;'
    . '  public static $path = "img1";'
    . '  public static $nodeFields = [];'
    . '  public static function wlog($s, $p) { }'
    . '  protected function _modelClass() { return "FOGTest\\\\ImageModel"; }'
    . '  public function _newItem($id) { return new Item("Image", ["id" => 7, "generation" => self::$gen, "name" => "img1", "path" => self::$path, "storagegroups" => [1, 2, 3]]); }'
    . '  public function _itemsToReplicate($g) { return [7]; }'
    . '  public function _enabledItemIDs() { return [7]; }'
    . '  public function pullingNodeIDs($g, $o) { return []; }'
    . FogTestHarness::liftMethod($sync, 'descriptor')
    . FogTestHarness::liftMethod($sync, 'descriptors')
    . FogTestHarness::liftMethod($replicator, '_d')
    . FogTestHarness::liftMethod($replicator, '_replicateGroup')
    . FogTestHarness::liftMethod($replicator, '_pushCycle')
    . FogTestHarness::liftMethod($replicator, 'kindOn')
    . '  public static $log = "/nowhere/log";'
    . '  public function pinOwnMasters(array $n) { }'
    . '  private function _stampCycle(array $n, $c) { }'
    . FogTestHarness::liftMethod($replicator, 'beforeItem')
    . FogTestHarness::liftMethod($replicator, '_banner')
    . FogTestHarness::liftMethod($replicator, '_deleteTargetOnlyFiles')
    . '}'
);

$work = sys_get_temp_dir() . '/fog-rnew-' . getmypid();
$nodes = [11 => 1, 12 => 1, 51 => 2, 52 => 2, 81 => 3];
$masters = [11, 51, 81];
$offline = [];
$keep = null;
foreach ($nodes as $id => $group) {
    if (!mkdir("$work/n$id/img1", 0777, true)) {
        fwrite(STDERR, "cannot create $work\n");
        exit(1);
    }
}
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($work);
});
$old = time() - 7200;
// The new copy on 51, the old copy on 11. The others hold an older one, and a
// file the source lacks.
file_put_contents("$work/n11/img1/disk.img", str_repeat('O', 4096));
file_put_contents("$work/n51/img1/disk.img", str_repeat('N', 8192));
foreach ([12, 52, 81] as $id) {
    file_put_contents("$work/n$id/img1/disk.img", str_repeat('x', 1024));
    file_put_contents("$work/n$id/img1/gone.bin", 'orphan');
    touch("$work/n$id/img1/disk.img", $old);
    touch("$work/n$id/img1/gone.bin", $old);
}
// A file only the old copy has: the new source's pass deletes it on node 11.
file_put_contents("$work/n11/img1/only-old.bin", 'old');
touch("$work/n11/img1/only-old.bin", $old);
touch("$work/n11/img1/disk.img", $old);
touch("$work/n51/img1/disk.img", $old);
clearstatcache();

/**
 * One group pass of the real replicator for a daemon on one node.
 *
 * @param int   $daemon  The node id the daemon masters (11, 51 or 81).
 * @param int   $flag    The group that holds the newest copy, 0 for none.
 * @param array $pending The groups a capture is pending into.
 * @param array $queue   pushAllowed() answers, in order, before the real rule.
 * @param array $running procRef entries: node index => true.
 * @param bool  $cycle   Run the whole push cycle, not one group pass.
 *
 * @return array [the Rep, its FTP stub]
 */
function runPass($daemon, $flag = 0, array $pending = [], array $queue = [], array $running = [], $cycle = false)
{
    global $work, $nodes, $masters, $offline, $keep;
    foreach ($nodes as $id => $group) {
        \FOGTest\Route::$nodes[$id] = (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => !in_array($id, $offline, true), 'isMaster' => in_array($id, $masters, true),
            'storagegroupID' => $group, 'ftpport' => 0, 'bandwidth' => 0,
            'user' => 'u', 'pass' => 'p', 'ftppath' => "$work/n$id",
            'snapinpath' => "$work/n$id", 'webroot' => 'fog',
            'tlsPin' => ReplicateItemsHarness::PIN,
        ];
        foreach (\FOGTest\Rep::$nodeFields[$id] ?? [] as $field => $value) {
            \FOGTest\Route::$nodes[$id]->$field = $value;
        }
    }
    \FOGTest\Route::$filter = true;
    \FOGTest\Route::$items = [(object)['id' => 7, 'name' => 'img1']];
    \FOGTest\ImageModel::$flag = $flag;
    \FOGTest\ImageSource::$pending = [7 => $pending];
    \FOGTest\ImageSource::$source = [7 => \FOGTest\ImageModel::source()];
    \FOGTest\ImageSource::$queue = $queue;
    \FOGTest\ImageSource::$primary = 1;
    \FOGTest\ImageSource::$handBacks = [];
    \FOGTest\ImageSource::$asked = [];
    $ftp = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGFTP = $ftp;
    // The target's gethash.php: the sha256 of the file it is asked about. A
    // file above 10 MiB answers nothing, as a target that has not hashed it.
    \FOGTest\Svc::$FOGURLRequests = new class () {
        public function isAvailable()
        {
            return [true];
        }
        public function process($url, $method = 'GET', $data = [])
        {
            $file = base64_decode((string)($data['file'] ?? ''));
            if (!is_file($file) || filesize($file) >= 10485760) {
                return [''];
            }
            return [hash_file('sha256', $file)];
        }
    };
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$settings = [];
    \FOGTest\Svc::$syncCalls = 0;
    $rep = $keep ?? new \FOGTest\Rep();
    $rep->started = $rep->stopped = [];
    foreach ($running as $index => $on) {
        $rep->procRef['group']['Image:img1'][$index] = 'stub';
    }
    // The image pass of SyncReplicator: the third descriptor.
    $rep->_current = $rep->descriptors()[2];
    try {
        if ($cycle) {
            \FOGTest\Svc::$settings = ['SYNCREPLICATORIMAGESENABLED' => '1'];
            $push = new \ReflectionMethod($rep, '_pushCycle');
            $push->setAccessible(true);
            @$push->invoke($rep, [\FOGTest\Route::$nodes[$daemon]]);
        } else {
            @$rep->_replicateGroup(\FOGTest\Route::$nodes[$daemon]);
        }
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$rep, $ftp];
}

/**
 * The node ids lftp was started for, in order.
 *
 * @param object $rep The Rep.
 *
 * @return int[]
 */
function lftpNodes($rep)
{
    $out = [];
    foreach ($rep->started as $one) {
        if (preg_match('/open -u [^\n]* -p \d+ "?10\.0\.0\.(\d+)/', $one, $m)) {
            $out[] = (int)$m[1];
        }
    }
    return $out;
}

/**
 * The node ids of the group to group pass: lftp targets that are masters.
 *
 * @param object $rep The Rep.
 *
 * @return int[]
 */
function groupPass($rep)
{
    return array_values(array_intersect(lftpNodes($rep), [11, 51, 81]));
}

/**
 * Whether a log line matches.
 *
 * @param string $pattern The pattern.
 *
 * @return bool
 */
function logHas($pattern)
{
    return [] !== preg_grep($pattern, \FOGTest\Svc::$out);
}

$t = new FogChecks();

// --- 1. no flag: today's group pass -----------------------------------------
list($rep, $ftp) = runPass(11);
$t->check(
    '1: no flag, daemon on the primary master: lftp opens group 2 and group 3 masters (' . json_encode(lftpNodes($rep)) . ')',
    [51, 81] === groupPass($rep)
);
$t->check(
    '1b: nothing was stopped, and the log has no newest-copy line',
    [] === $rep->stopped && !logHas('/holds the newest copy/')
);
list($rep, $ftp) = runPass(51);
$t->check(
    '1c: no flag, daemon on a group 2 master: no group pass, the old log lines',
    [] === array_diff(lftpNodes($rep), [52]) && logHas('/This is not the primary group/')
        && !logHas('/holds the newest copy/')
);

// --- 2. the flag is on group 2; the primary master stops copying out ------
list($rep, $ftp) = runPass(11, 2, [], [], [1 => true]);
$t->check(
    '2: flag on group 2, daemon on the primary master: no lftp to group 2 or group 3 (' . json_encode(lftpNodes($rep)) . ')',
    [] === array_intersect(lftpNodes($rep), [51, 81])
);
$t->check(
    '2b: the log names group 2 as the holder, and not the old primary line',
    logHas('/Group Group2 holds the newest copy/') && !logHas('/This is not the primary group/')
);
$t->check(
    '2c: the running group transfer of the item is stopped (' . json_encode($rep->stopped) . ')',
    [['group', 'Image:img1', null]] === $rep->stopped
);
$t->check(
    '2d: no file was deleted on a target by the primary master',
    [] === array_filter($ftp->deleted, function ($p) {
        return false !== strpos($p, '/n51/') || false !== strpos($p, '/n81/');
    })
);

// --- 3. the daemon is on the node that holds the newest copy ---------------
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '3: flag on group 2, daemon on node 51: the group pass opens the primary master only, not group 3 (' . json_encode(lftpNodes($rep)) . ')',
    [11] === groupPass($rep)
);
$t->check(
    '3a: the log says the newest copy goes to the primary group first, and nothing was deleted on node 81',
    logHas('/img1: the newest copy goes to the primary group first; not copying to node81/')
        && [] === array_filter($ftp->deleted, function ($p) {
            return false !== strpos($p, '/n81/');
        })
);
$t->check('3e: the primary master\'s copy differs: no hand-back', [] === \FOGTest\ImageSource::$handBacks);
$mirrorIntoPrimary = false;
foreach ($rep->started as $one) {
    if (false !== strpos($one, '10.0.0.11') && false !== strpos($one, 'mirror')
        && false !== strpos($one, '/n51/img1') && false !== strpos($one, '/n11/img1')
    ) {
        $mirrorIntoPrimary = true;
    }
}
$t->check('3b: the lftp script mirrors node 51\'s folder into node 11\'s', $mirrorIntoPrimary);
$t->check(
    '3c: a file that exists only on the primary master is deleted, as for any target',
    in_array($work . '/n11/img1/only-old.bin', $ftp->deleted, true)
);
$t->check(
    '3d: the log says nothing about newest copy for the source itself',
    !logHas('/holds the newest copy/') && [] === $rep->stopped
);

// --- 3e. the source folder is there and holds no file -----------------------
rename("$work/n11/img1", "$work/n11/img1.kept");
mkdir("$work/n11/img1");
clearstatcache();
list($rep, $ftp) = runPass(11);
$t->check(
    '3e: an empty image folder on the source: no delete and no lftp, and the log says that the copies stay',
    [] === $ftp->deleted && [] === lftpNodes($rep)
        && logHas('/img1: the folder on this node holds no file; the copy on node51 stays as it is/')
);
mkdir("$work/n11/img1/sub");
clearstatcache();
list($rep, $ftp) = runPass(11);
$t->check(
    '3e2: a source folder that holds only an empty subfolder: the same',
    [] === $ftp->deleted && [] === lftpNodes($rep)
        && logHas('/img1: the folder on this node holds no file; the copy on node51 stays as it is/')
);
rmdir("$work/n11/img1/sub");
rmdir("$work/n11/img1");
rename("$work/n11/img1.kept", "$work/n11/img1");
clearstatcache();

// --- 3f. a verified copy is not replaced from one that is not ---------------
/**
 * One pass of node 11 with these rows; every other copy is not verified.
 *
 * @param array $rows node id => [state, requested, last success generation,
 *                    whether the row has the problems of a check].
 * @param int   $gen  The generation of the image.
 * @param int   $row  The generation of the rows.
 *
 * @return array [node ids that lftp opens, node ids with a delete]
 */
function verifiedPass(array $rows, $gen = 3, $row = 3)
{
    global $nodes;
    $ivm = '\FOGTest\ImageVerificationManager';
    foreach ($nodes as $id => $group) {
        $ivm::$rows["7|$id"] = $rows[$id][0] ?? 'notverified';
        $ivm::$requested["7|$id"] = $rows[$id][1] ?? 0;
        $ivm::$lastSuccess["7|$id"] = $rows[$id][2] ?? 0;
        if ($rows[$id][3] ?? false) {
            $ivm::$failed["7|$id"] = $row;
        }
    }
    $ivm::$generation = $row;
    \FOGTest\Rep::$gen = $gen;
    list($rep, $ftp) = runPass(11);
    $ivm::$rows = $ivm::$requested = $ivm::$lastSuccess = $ivm::$failed = [];
    $ivm::$generation = 3;
    \FOGTest\Rep::$gen = 3;
    $deleted = [];
    foreach ($ftp->deleted as $path) {
        if (preg_match('#/n(\d+)/#', $path, $m)) {
            $deleted[(int)$m[1]] = (int)$m[1];
        }
    }
    return [lftpNodes($rep), $deleted];
}
$due = \FOG\Util\ImageIntegrity::DUE;
$waits = function ($node) {
    return logHas("/img1: the copy on node$node is verified and the copy on node11 is not; nothing is sent to node$node until Image Verify has checked the copy on node11/");
};
list($sent, $gone) = verifiedPass([51 => ['verified'], 12 => ['verified']]);
$t->check(
    '3f: the copies on 51 (group pass) and 12 (node pass) are verified and the source is not: no lftp, no delete, one line names both nodes; 81 still gets it (' . json_encode([$sent, $gone]) . ')',
    !array_intersect([51, 12], $sent) && !isset($gone[51]) && !isset($gone[12])
        && in_array(81, $sent, true) && $waits(51) && $waits(12) && !$waits(81)
);
list($sent, $gone) = verifiedPass([11 => ['verified', $due], 51 => ['verified']]);
$t->check(
    '3g: a verified source with a check due is not confirmed: 51 is kept',
    !in_array(51, $sent, true) && !isset($gone[51]) && $waits(51)
);
// "Verify now" (ImageIntegrity::request()): every copy is Pending and
// REQUESTED. The source was stale (never verified here) or Failed.
$asked = \FOG\Util\ImageIntegrity::REQUESTED;
$wasGood = ['pending', $asked, 3];
foreach ([
    'stale' => ['pending', $asked, 2],
    'Failed, and verified before that' => $wasGood,
    'checked, and a check is due' => ['verified', $due, 3],
] as $what => $source) {
    list($sent, $gone) = verifiedPass([11 => $source, 51 => $wasGood, 12 => $wasGood]);
    $t->check(
        "3m: after Verify now the source was $what: the targets that were verified are kept (" . json_encode($sent) . ')',
        !array_intersect([51, 12], $sent) && !isset($gone[51]) && !isset($gone[12]) && $waits(51) && $waits(12)
    );
}
// A target that Image Verify cannot read now: its last good result counts.
$noRead = ['unavailable', 0, 3];
list($sent, $gone) = verifiedPass([51 => $noRead, 12 => $noRead]);
$t->check(
    '3s: a target that was verified cannot be read now, and the source is not verified: it is kept (' . json_encode($sent) . ')',
    !array_intersect([51, 12], $sent) && !isset($gone[51]) && !isset($gone[12]) && $waits(51) && $waits(12)
);
foreach ([
    '3t: the target cannot be read now and the source is verified' => [[11 => ['verified', 0, 3], 51 => $noRead, 12 => $noRead]],
    '3u: the target cannot be read now and a check is due' => [[51 => ['unavailable', $due, 3], 12 => ['unavailable', $due, 3]]],
    '3v: the target cannot be read now and was never verified at this generation' => [[51 => ['unavailable', 0, 2], 12 => ['unavailable', 0, 2]]],
    '3w: after Verify now a target that was verified, and then a check found problems (#4341)' => [[51 => ['pending', $asked, 3, true], 12 => ['pending', $asked, 3, true]]],
    '3x: the target cannot be read now, was verified, and then a check found problems (#4341)' => [[51 => ['unavailable', 0, 3, true], 12 => ['unavailable', 0, 3, true]]],
    '3n: after Verify now the target reads Failed' => [[11 => $wasGood, 51 => ['failed', 0, 3], 12 => ['failed', 0, 3]]],
    '3o: after Verify now the source has verified' => [[11 => ['verified', 0, 3], 51 => $wasGood, 12 => $wasGood]],
    '3p: a new capture after Verify now' => [[11 => ['pending', $asked, 2], 51 => ['pending', $asked, 2], 12 => ['pending', $asked, 2]], 3, 2],
    '3q: after Verify now a target that was never verified at this generation' => [[11 => $wasGood, 51 => ['pending', $asked, 2], 12 => ['pending', $asked, 2]]],
    '3r: a Pending target with a check due (a repair that was cut)' => [[11 => $wasGood, 51 => ['pending', $due, 3], 12 => ['pending', $due, 3]]],
    '3h: the source and the target are verified' => [[11 => ['verified'], 51 => ['verified'], 12 => ['verified']]],
    '3i: neither is verified (a new capture)' => [[]],
    '3j: the target is verified and a check is due: a cut transfer goes on' => [[51 => ['verified', $due], 12 => ['verified', $due]]],
    '3k: the target is verified at an older generation' => [[51 => ['verified'], 12 => ['verified']], 3, 2],
    '3l: an image with generation 0' => [[51 => ['verified'], 12 => ['verified']], 0, 0],
] as $why => $args) {
    list($sent) = verifiedPass(...$args);
    $t->check("$why: it is sent (" . json_encode($sent) . ')', [] === array_diff([51, 12], $sent) && !$waits(51));
}

// --- 4. a capture is pending into group 2 -----------------------------------
list($rep, $ftp) = runPass(11, 0, [2]);
$t->check(
    '4: capture pending into group 2: lftp opens group 3 only (' . json_encode(lftpNodes($rep)) . ')',
    [81] === groupPass($rep)
);
$t->check(
    '4b: nothing was deleted on node 51, and the log says why',
    [] === array_filter($ftp->deleted, function ($p) {
        return false !== strpos($p, '/n51/');
    }) && logHas('/img1: a capture into storage group 2 is pending; not copying to node51/')
);
$t->check(
    '4c: the transfer to node 51 is stopped (' . json_encode($rep->stopped) . ')',
    [['group', 'Image:img1', 1]] === $rep->stopped
);

// --- 5. a transfer into node 51 is already running --------------------------
list($rep, $ftp) = runPass(11, 0, [2], [], [1 => true]);
$t->check(
    '5: a running transfer into node 51 and a pending capture: it is stopped before the running skip',
    [['group', 'Image:img1', 1]] === $rep->stopped
        && !logHas('/Replication already running/')
);
list($rep, $ftp) = runPass(11, 0, [], [], [1 => true]);
$t->check(
    '5b: control, no pending capture: the running transfer is left alone and skipped',
    [] === $rep->stopped && logHas('/Replication already running/')
);

// --- 6. the source flips between the compare and the launch ----------------
list($rep, $ftp) = runPass(11, 0, [], [false]);
$t->check(
    '6: pushAllowed() turns false at the first delete: no delete on that target, and its lftp does not start',
    [] === array_filter($ftp->deleted, function ($p) {
        return false !== strpos($p, '/n51/');
    }) && !in_array(51, lftpNodes($rep), true)
        && logHas('/the source or a pending capture changed; not copying to node51 now/')
);
// The answers a clean run asks for, to turn only the launch check of node 51
// false: every check before it stays true.
runPass(11);
$asked = \FOGTest\ImageSource::$asked;
$lastFor51 = -1;
foreach ($asked as $at => $call) {
    if (2 === $call[1]) {
        $lastFor51 = $at;
    }
}
list($rep, $ftp) = runPass(11, 0, [], array_merge(array_fill(0, max(0, $lastFor51), true), [false]));
$t->check(
    '6b: pushAllowed() turns false only at the launch of node 51 (check ' . $lastFor51 . '): its files were deleted, its lftp does not start, group 3 still copies',
    $lastFor51 > 0 && [] !== array_filter($ftp->deleted, function ($p) {
        return false !== strpos($p, '/n51/');
    }) && !in_array(51, lftpNodes($rep), true) && in_array(81, lftpNodes($rep), true)
        && logHas('/the source or a pending capture changed; not copying to node51 now/')
);
list($rep, $ftp) = runPass(11, 0, [], array_fill(0, 40, false));
$t->check(
    '6c: a source that is gone for every target: no group lftp and no delete on a master',
    [] === groupPass($rep) && [] === array_filter($ftp->deleted, function ($p) {
        return false !== strpos($p, '/n51/') || false !== strpos($p, '/n81/');
    })
);

// --- 7. the node pass of the group that holds the newest copy -------------
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '7: the group to node pass still copies to node 52, whatever the flag (' . json_encode(lftpNodes($rep)) . ')',
    in_array(52, lftpNodes($rep), true)
);
list($rep, $ftp) = runPass(11, 2);
$t->check(
    '7b: the primary group still copies to its own node 12 when it is not the source',
    in_array(12, lftpNodes($rep), true)
);

// --- 8. the hand-back (D6) -------------------------------------------------
// Node 11 now holds the same files as node 51: same bytes, same size.
copy("$work/n51/img1/disk.img", "$work/n11/img1/disk.img");
unlink("$work/n11/img1/only-old.bin");
touch("$work/n11/img1/disk.img", $old);
clearstatcache();
$handBackLine = '/img1: the primary group holds the newest copy again/';

list($rep, $ftp) = runPass(51, 2);
$t->check(
    '8: every file of the primary master is confirmed equal: handBack(image 7, group 2, generation 3) is called once (' . json_encode(\FOGTest\ImageSource::$handBacks) . ')',
    [[7, 2, 3]] === \FOGTest\ImageSource::$handBacks
);
$t->check(
    '8b: the log says the primary group holds the newest copy again; no lftp and no delete on node 11',
    logHas($handBackLine) && [] === groupPass($rep)
        && [] === array_filter($ftp->deleted, function ($p) {
            return false !== strpos($p, '/n11/');
        })
);

if (0 !== posix_geteuid()) {
    $lockedFolder = "$work/n51/img1/locked";
    mkdir($lockedFolder);
    chmod($lockedFolder, 0000);
    clearstatcache(true, $lockedFolder);
    // A Windows-mounted checkout may not enforce POSIX modes.
    if (!is_readable($lockedFolder)) {
        list($rep, $ftp) = runPass(51, 2);
        $t->check(
            '8b2: a subfolder of the source cannot be read: not in sync, no hand-back',
            [] === \FOGTest\ImageSource::$handBacks && !logHas('/All files synced/')
                && logHas('/img1: a part of the folder on this node could not be read; no file that exists only on node11 is deleted in this pass/')
        );
    }
    chmod($lockedFolder, 0755);
    rmdir($lockedFolder);
}

\FOGTest\ImageSource::$handBackResult = false;
list($rep, $ftp) = runPass(51, 2);
\FOGTest\ImageSource::$handBackResult = true;
$t->check(
    '8c: handBack() refuses (the generation moved, or a capture is pending): no "holds again" line',
    !logHas($handBackLine)
);

// The branch master is a storage node: it writes nothing (ADR 0062). The main
// server decides (ImageSource::handBackVerified(), image-source-db "19").
\FOGTest\Svc::$isNode = true;
list($rep, $ftp) = runPass(51, 2);
\FOGTest\Svc::$isNode = false;
$t->check(
    '8c2: on a storage node the pass never calls handBack(), says what the primary group waits for, and starts no lftp',
    [] === \FOGTest\ImageSource::$handBacks && !logHas($handBackLine)
        && logHas('/img1: the primary group becomes the source again when Image Verify has verified/')
        && [] === groupPass($rep)
);

// The delete really removes the file here: the compare that follows it must
// not read the two missing files as equal (two sizes of 0, two missing
// hashes).
file_put_contents("$work/n11/img1/extra.bin", 'extra');
\FOGTest\Ftp::$unlink = true;
list($rep, $ftp) = runPass(51, 2);
\FOGTest\Ftp::$unlink = false;
$t->check(
    '8d: a file only the primary master has: no hand-back, and it is deleted there',
    [] === \FOGTest\ImageSource::$handBacks
        && in_array($work . '/n11/img1/extra.bin', $ftp->deleted, true)
        && !is_file("$work/n11/img1/extra.bin")
);
@unlink("$work/n11/img1/extra.bin");

// The capture that flagged group 2 is still landing (flag 2): the primary
// master's copy is the old one, equal to node 51's only because the capture's
// files have not moved yet. The pass asks handBack(), which refuses a 2, and
// the branch stays the source. This is a caller-wiring check only: the refusal
// here comes from the harness stub. The real SQL rule is pinned by
// image-source-db "17-landing".
\FOGTest\ImageSource::$landing = [7 => true];
list($rep, $ftp) = runPass(51, 2);
\FOGTest\ImageSource::$landing = [];
$t->check(
    '8l (wiring): a pass while the capture is landing calls handBack() and, refused, logs no "holds again" line and starts no lftp',
    [[7, 2, 3]] === \FOGTest\ImageSource::$handBacks
        && !logHas($handBackLine) && [] === groupPass($rep)
);

// A landing that never confirmed (#2961): stuckLanding() answers a row, the
// pass logs the warning once, and still does not hand back. The 15 minute
// rule is the SQL of image-source-db; a landing inside 15 minutes answers
// null here and logs nothing.
$stuckLine = '/img1: the capture into group Group2 never confirmed landing \(since 2026-12-16 10:00:00\)\. Group2 stays the only sender and the image is not copied to the other groups\. Check the image folder on node51, then use Confirm branch copy or Use primary copy/';
\FOGTest\ImageSource::$landing = [7 => true];
\FOGTest\ImageSource::$stuck = [7 => ['group' => 2, 'name' => 'Group2', 'node' => 'node51', 'ip' => '10.0.0.51', 'since' => '2026-12-16 10:00:00']];
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '8m (*): a stuck landing logs the warning once and still does not hand back',
    1 === count(preg_grep($stuckLine, \FOGTest\Svc::$out))
        && !logHas($handBackLine) && [] === groupPass($rep)
);
\FOGTest\ImageSource::$stuck = [];
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '8n (*): a fresh landing (not stuck) logs nothing and does not hand back',
    !logHas('/never confirmed landing/') && !logHas($handBackLine) && [] === groupPass($rep)
);
\FOGTest\ImageSource::$stuck = [7 => ['group' => 2, 'name' => 'Group2', 'node' => 'node51', 'ip' => '10.0.0.51', 'since' => '2026-12-16 10:00:00']];
list($rep, $ftp) = runPass(11, 2);
$t->check(
    '8o: the primary master, which is not the stuck group, does not log it',
    !logHas('/never confirmed landing/')
);
\FOGTest\ImageSource::$stuck = [];
\FOGTest\ImageSource::$landing = [];

file_put_contents("$work/n51/img1/second.bin", 'second');
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '8e: a file the primary master lacks: no hand-back, and lftp copies it',
    [] === \FOGTest\ImageSource::$handBacks && [11] === groupPass($rep)
);
unlink("$work/n51/img1/second.bin");

file_put_contents("$work/n11/img1/disk.img", str_repeat('Z', 8192));
touch("$work/n11/img1/disk.img", $old);
clearstatcache();
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '8f: a file of the same size and other bytes: no hand-back',
    [] === \FOGTest\ImageSource::$handBacks && in_array($work . '/n11/img1/disk.img', $ftp->deleted, true)
);
copy("$work/n51/img1/disk.img", "$work/n11/img1/disk.img");
touch("$work/n11/img1/disk.img", $old);
clearstatcache();

// A file above the 10 MiB the partial compare covers, with no hash from the
// target: it is only unconfirmed, and the branch stays the source.
foreach ([51, 11] as $big) {
    $fh = fopen("$work/n$big/img1/big.bin", 'wb');
    ftruncate($fh, 11 * 1024 * 1024);
    fclose($fh);
    touch("$work/n$big/img1/big.bin", $old);
}
clearstatcache();
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '8g: a file only the compared parts of which match (no whole-file hash): no hand-back',
    [] === \FOGTest\ImageSource::$handBacks
);
unlink("$work/n51/img1/big.bin");
unlink("$work/n11/img1/big.bin");

list($rep, $ftp) = runPass(51, 2, [1]);
$t->check(
    '8h: a capture is pending into the primary group: nothing is copied and nothing handed back',
    [] === \FOGTest\ImageSource::$handBacks && [] === groupPass($rep)
);
list($rep, $ftp) = runPass(51, 2, [], [], [0 => true]);
$t->check(
    '8i: a transfer into the primary master is running: no hand-back',
    [] === \FOGTest\ImageSource::$handBacks
);
list($rep, $ftp) = runPass(11, 0);
$t->check(
    '8j: the primary master as the source never hands back, even when it is equal everywhere',
    [] === \FOGTest\ImageSource::$handBacks
);
list($rep, $ftp) = runPass(51, 2);
$t->check(
    '8k: control: the same equal copy hands back again',
    [[7, 2, 3]] === \FOGTest\ImageSource::$handBacks
);

// Both copies have the same size, but they differ beyond the partial window.
$managedMaster = "$work/n11";
file_put_contents("$managedMaster/.mntcheck", '');
$large = str_repeat('a', 24 * 1024 * 1024);
$changed = substr_replace($large, 'b', 12 * 1024 * 1024, 1);
file_put_contents("$work/n51/img1/disk.img", $large);
file_put_contents("$managedMaster/img1/disk.img", $changed);
@unlink("$managedMaster/img1/only-old.bin");
\FOGTest\Svc::$replicaPools = [
    11 => ['path' => $managedMaster, 'ftppath' => $managedMaster, 'managed' => true]
];
\FOGTest\Svc::$replicaManifest = ['disk.img' => ['size' => strlen($large), 'sha256' => hash('sha256', $large)]];
touch("$work/n51/img1/disk.img", $old);
// What the target answers: about the file that is there, unless a case says so.
$pathOf = static function (string $path) use ($managedMaster): string {
    return $managedMaster . ('.' === $path ? '/single.img' : "/img1/$path");
};
/** @var array<string, array{int, string}> $answers */
$answers = [];
ReplicateItemsHarness::serveReplicas(static function (int $node, string $path) use (&$answers, $pathOf) {
    return $answers[$path] ?? $answers['*'] ?? $pathOf($path);
});
$pendingWith = static function (int $size): array {
    return [202, (string)json_encode(['state' => 'pending', 'size' => $size])];
};
// One managed pass, and the files that it asked about.
$pass = static function (array $queue = []): array {
    clearstatcache();
    ReplicateItemsHarness::$asked = [];
    \FOGTest\ImageCopyWaitManager::$calls = [];
    FileHashFakes::resetCounters();
    return runPass(51, 2, [], $queue);
};
// What the pass did with the row of a node: a code stores it, null removes it.
$waited = static function (int $node = 11): array {
    $codes = [];
    foreach (\FOGTest\ImageCopyWaitManager::$calls as [$imageID, $nodeID, $code]) {
        if (7 === $imageID && $node === $nodeID) {
            $codes[] = $code;
        }
    }
    return $codes;
};
$askedFiles = static function (): array {
    return array_column(ReplicateItemsHarness::$asked, 'path');
};
$untouched = static function ($rep, $ftp): bool {
    return [] === $ftp->deleted && [] === groupPass($rep) && [] === \FOGTest\ImageSource::$handBacks;
};
[$rep, $ftp] = $pass();
$t->check(
    'the managed full hash notices different middle bytes and starts a replacement with no hand-back',
    in_array("$managedMaster/img1/disk.img", $ftp->deleted, true) && [11] === groupPass($rep)
        && [] === \FOGTest\ImageSource::$handBacks
);
file_put_contents("$managedMaster/img1/disk.img", $large);
[$rep, $ftp] = $pass();
$t->check(
    'a confirmed identical managed copy permits hand-back: ' . json_encode(\FOGTest\Svc::$out),
    [[7, 2, 3]] === \FOGTest\ImageSource::$handBacks && [] === groupPass($rep) && [] === $ftp->deleted
);
$curl = ReplicateItemsHarness::$asked[0]['curl'];
$t->check(
    'the request goes to the pinned key of the target only, from the registered address',
    'sha256//' . ReplicateItemsHarness::PIN === ($curl[CURLOPT_PINNEDPUBLICKEY] ?? '')
        && false === $curl[CURLOPT_FOLLOWLOCATION] && '10.0.0.51' === $curl[CURLOPT_INTERFACE]
);
[$rep, $ftp] = $pass([false]);
$t->check(
    'a placement or a capture that changed since the compare: no hand-back, though every file is equal',
    $untouched($rep, $ftp) && !logHas('/All files synced/')
);

// A file that only the target has.
file_put_contents("$managedMaster/img1/aaa-only.bin", 'old');
$answers = ['disk.img' => $pendingWith(strlen($large))];
[$rep, $ftp] = $pass();
$unconfirmed = '/^ \| img1: the copy on node11 is not confirmed: /';
$t->check(
    'a still-pending hash preserves target-only files and blocks hand-back for this image',
    $untouched($rep, $ftp) && 1 === count(preg_grep($unconfirmed, \FOGTest\Svc::$out))
        && logHas('/is not confirmed: the target is still reading/')
);
$answers = [];
[$rep, $ftp] = $pass();
$t->check(
    'a file that only the target has is deleted with no hash of it (' . json_encode($askedFiles()) . ')',
    ['disk.img'] === $askedFiles() && ["$managedMaster/img1/aaa-only.bin"] === array_values(preg_grep('#/n11/#', $ftp->deleted))
        && [] === \FOGTest\ImageSource::$handBacks
);
unlink("$managedMaster/img1/aaa-only.bin");
file_put_contents("$managedMaster/img1/aaa.srvprivate", 'kept');
[$rep, $ftp] = $pass();
$t->check(
    'a target-only file that FOG keeps on purpose does not hold the image back',
    [[7, 2, 3]] === \FOGTest\ImageSource::$handBacks && [] === preg_grep('#/n11/#', $ftp->deleted)
);
unlink("$managedMaster/img1/aaa.srvprivate");

// A file with another size waits for the answer about the others (#4183).
$small = "$work/n51/img1/small.bin";
file_put_contents($small, 'four');
touch($small, $old);
file_put_contents("$managedMaster/img1/small.bin", 'fives');
file_put_contents("$managedMaster/img1/aaa-only.bin", 'old');
$answers = ['disk.img' => $pendingWith(strlen($large)), 'small.bin' => $pendingWith(5)];
[$rep, $ftp] = $pass();
$t->check(
    'another size is not sent while another file waits; the target-only file stays too (' . json_encode($ftp->deleted) . ')',
    $untouched($rep, $ftp) && 1 === count(preg_grep($unconfirmed, \FOGTest\Svc::$out))
        && !logHas('/All files synced/') && 0 === FileHashFakes::$stores
);
$answers = ['disk.img' => [500, ''], 'small.bin' => $pendingWith(5)];
[$rep, $ftp] = $pass();
$t->check(
    'with one file of unknown size nothing is sent',
    $untouched($rep, $ftp)
);
$answers = ['disk.img' => [200, (string)json_encode(['size' => strlen($large), 'sha256' => hash('sha256', $large)])], 'small.bin' => $pendingWith(5)];
[$rep, $ftp] = $pass();
$replaced = array_values(preg_grep('#/n11/#', $ftp->deleted));
sort($replaced);
$t->check(
    'a size that differs needs no hash: once the others are confirmed, that file is replaced (' . json_encode($replaced) . ')',
    ["$managedMaster/img1/aaa-only.bin", "$managedMaster/img1/small.bin"] === $replaced
        && [11] === groupPass($rep) && logHas('/No need to sync disk.img file to node11/')
);
unlink("$managedMaster/img1/aaa-only.bin");

// A file that no manifest covers.
file_put_contents("$managedMaster/img1/small.bin", 'four');
$answers = ['disk.img' => $pendingWith(strlen($large))];
[$rep, $ftp] = $pass();
$t->check(
    'the source is not read while an answer is pending',
    $untouched($rep, $ftp) && 0 === FileHashFakes::$stores
);
$answers = [];
[$rep, $ftp] = $pass();
$stores = FileHashFakes::$stores;
$first = \FOGTest\ImageSource::$handBacks;
[$rep, $ftp] = $pass();
$t->check(
    "then the source is read once and the hash is kept ($stores, " . FileHashFakes::$stores . ')',
    [[7, 2, 3]] === $first && 1 === $stores && 0 === FileHashFakes::$stores
        && [[7, 2, 3]] === \FOGTest\ImageSource::$handBacks
);
touch($small);
file_put_contents("$managedMaster/img1/small.bin", 'FOUR');
[$rep, $ftp] = $pass();
$t->check(
    'a source file with no hash of its own decides nothing',
    $untouched($rep, $ftp) && logHas('/is not confirmed: a file on this node/') && ['source'] === $waited()
);
unlink($small);
unlink("$managedMaster/img1/small.bin");

// A new version of an image reaches the pool in one cycle (#4183): new data of
// another size, and a new partition table of the same size.
$versions = [
    'd1p2.img' => ['the new and longer data', 'the old data'],
    'd1.mbr' => ['NEW-TABLE', 'OLD-TABLE'],
    'd1.fixed_size_partitions' => ['1:2', '1:2']
];
foreach ($versions as $file => [$new, $oldBytes]) {
    file_put_contents("$work/n51/img1/$file", $new);
    touch("$work/n51/img1/$file", $old);
    file_put_contents("$managedMaster/img1/$file", $oldBytes);
}
$answers = ['d1.mbr' => $pendingWith(9)];
[$rep, $ftp] = $pass();
$t->check(
    'cycle 1: no hash of d1.mbr, so the new d1p2.img is not sent either (' . json_encode($ftp->deleted) . ')',
    $untouched($rep, $ftp) && 1 === count(preg_grep($unconfirmed, \FOGTest\Svc::$out)) && !logHas('/All files synced/')
        && ['reading'] === $waited()
);
\FOGTest\ImageVerificationManager::$rows['7|11'] = \FOGTest\ImageVerificationManager::$rows['7|51'] = 'verified';
[$rep, $ftp] = $pass();
$t->check(
    'a Verified copy with a file of another size is not the newest one: its wait has a row, got ' . json_encode($waited()),
    $untouched($rep, $ftp) && ['reading'] === $waited()
);
unset(\FOGTest\ImageVerificationManager::$rows['7|11'], \FOGTest\ImageVerificationManager::$rows['7|51']);
rename("$managedMaster/img1/d1.fixed_size_partitions", "$work/moved");
[$rep, $ftp] = $pass();
$t->check('a file that the target lacks waits too', $untouched($rep, $ftp) && logHas($unconfirmed));
rename("$work/moved", "$managedMaster/img1/d1.fixed_size_partitions");
$answers = [];
touch("$work/n51/img1/d1.mbr");
[$rep, $ftp] = $pass();
$t->check(
    'a hash of the source that cannot be read stops the file with another size too',
    $untouched($rep, $ftp) && logHas('/is not confirmed: a file on this node/') && ['source'] === $waited()
);
touch("$work/n51/img1/d1.mbr", $old);
\FOGTest\Svc::$accountUnreadable = ['d1.mbr'];
\FOGTest\ImageVerificationManager::$rows['7|11'] = \FOGTest\ImageVerificationManager::$rows['7|51'] = 'verified';
[$rep, $ftp] = $pass();
$t->check(
    'a changed file that the storage account cannot read stops the others too, and the wait has a row: ' . json_encode($waited()),
    $untouched($rep, $ftp) && ['source'] === $waited()
        && logHas('/is not confirmed: the storage account cannot read d1\.mbr on this node$/')
);
unset(\FOGTest\ImageVerificationManager::$rows['7|11'], \FOGTest\ImageVerificationManager::$rows['7|51']);
\FOGTest\Svc::$accountUnreadable = ['d1.fixed_size_partitions'];
[$rep, $ftp] = $pass();
$t->check(
    'an equal file that the storage account cannot read stops nothing',
    [11] === groupPass($rep) && [null] === $waited() && !logHas($unconfirmed)
);
\FOGTest\Svc::$accountUnreadable = [];
if (0 !== posix_geteuid()) {
    // Root reads a file of any mode.
    chmod("$work/n51/img1/d1p2.img", 0);
    [$rep, $ftp] = $pass();
    $t->check(
        'a file with another size that this node cannot read stops the others too',
        $untouched($rep, $ftp) && logHas('/is not confirmed: a file on this node/') && ['source'] === $waited()
    );
    chmod("$work/n51/img1/d1p2.img", 0644);
}
[$rep, $ftp] = $pass();
$replaced = array_values(preg_grep('#/n11/#', $ftp->deleted));
sort($replaced);
$t->check(
    'cycle 2: every hash is there: both files are replaced in one transfer, and the equal files stay (' . json_encode($replaced) . ')',
    ["$managedMaster/img1/d1.mbr", "$managedMaster/img1/d1p2.img"] === $replaced && [11] === groupPass($rep)
        && logHas('/No need to sync d1.fixed_size_partitions file to node11/') && !logHas($unconfirmed)
        && [null] === $waited()
);
foreach (array_keys($versions) as $file) {
    unlink("$work/n51/img1/$file");
    unlink("$managedMaster/img1/$file");
}
rename("$managedMaster/img1", "$work/moved");
mkdir("$managedMaster/img1");
[$rep, $ftp] = $pass();
$t->check(
    'a target with no file of the image gets it in the first cycle, and is asked nothing',
    [] === $askedFiles() && [11] === groupPass($rep) && [] === preg_grep('#/n11/#', $ftp->deleted)
);
rmdir("$managedMaster/img1");
rename("$work/moved", "$managedMaster/img1");

// The source file is not the one its manifest names.
$manifest = \FOGTest\Svc::$replicaManifest;
$line = '/img1: disk\.img on this node does not match the manifest of the image/';
\FOGTest\Svc::$replicaManifest['disk.img']['size']--;
$answers = ['disk.img' => [200, (string)json_encode(['size' => strlen($large) - 1, 'sha256' => $manifest['disk.img']['sha256']])]];
[$rep, $ftp] = $pass();
$t->check('a source of another size than its manifest leaves the good copy alone', $untouched($rep, $ftp) && logHas($line));
file_put_contents("$managedMaster/img1/aaa-only.bin", 'old');
\FOGTest\Svc::$replicaManifest = ['disk.img' => ['size' => strlen($large), 'sha256' => hash('sha256', $changed)]];
$answers = ['disk.img' => [200, (string)json_encode(['size' => strlen($large), 'sha256' => str_repeat('0', 64)])]];
[$rep, $ftp] = $pass();
$t->check('a source with other bytes than its manifest leaves the target alone', $untouched($rep, $ftp) && logHas($line));
unlink("$managedMaster/img1/aaa-only.bin");
\FOGTest\Svc::$replicaManifest = $manifest;

// Why a file is not confirmed: one line, and no second request where the
// reason holds for every file.
file_put_contents($small, 'four');
touch($small, $old);
file_put_contents("$managedMaster/img1/small.bin", 'four');
$body = (string)json_encode(['size' => strlen($large), 'sha256' => hash('sha256', $large)]);
$because = static function (string $label, string $reason, int $requests, string $code) use ($t, $pass, $untouched, $unconfirmed, $askedFiles, $waited): void {
    [$rep, $ftp] = $pass();
    $t->check(
        "$label: the log says so once, and nothing changes: " . json_encode(array_values(preg_grep($unconfirmed, \FOGTest\Svc::$out))),
        $untouched($rep, $ftp) && 1 === count(preg_grep($unconfirmed, \FOGTest\Svc::$out)) && logHas("/$reason/")
            && $requests === count($askedFiles())
    );
    $t->check("$label: the row has the code $code, got " . json_encode($waited()), [$code] === $waited());
};
$keyFile = \FOG\Net\NodeIdentity::keyFile();
rename($keyFile, $keyFile . '.away');
$because('no key', 'this server has no node key', 0, 'key');
rename($keyFile . '.away', $keyFile);
\FOGTest\Rep::$nodeFields = [51 => ['ip' => 'fog.example.org']];
$because('no address', 'this node is not registered by an IP address', 0, 'address');
\FOGTest\Rep::$nodeFields = [11 => ['tlsPin' => '']];
$because('no pin', 'the target has no TLS pin', 0, 'pin');
\FOGTest\Rep::$nodeFields = [];
foreach ([
    404 => ['the target runs an older FOG version \(HTTP 404\)', 'older'],
    400 => ['the target runs an older FOG version \(HTTP 400\)', 'older'],
    401 => ['the target refused the request, or runs an older FOG version \(HTTP 401\)', 'refused'],
    403 => ['the target refused the request, or runs an older FOG version \(HTTP 403\)', 'refused'],
    0 => ['the target did not answer', 'silent']
] as $status => [$reason, $code]) {
    $answers = ['*' => [$status, $body]];
    $because("status $status", $reason, 1, $code);
}
foreach ([500, 206, 503] as $status) {
    $answers = ['*' => [$status, $body]];
    $because("status $status with a good body", "the target could not answer \\(HTTP $status\\)", 2, 'unable');
}
foreach ([
    'a size that is text' => ['size' => (string)strlen($large), 'sha256' => hash('sha256', $large)],
    'no hash' => ['size' => strlen($large)],
    'no size' => ['sha256' => hash('sha256', $large)]
] as $label => $row) {
    $answers = ['disk.img' => [200, (string)json_encode($row)]];
    $because($label, 'the target could not answer \(HTTP 200\)', 2, 'unable');
}
$answers = [];
foreach (["$work/n51", $managedMaster] as $top) {
    file_put_contents("$top/img1/a\x01b.bin", 'four');
    touch("$top/img1/a\x01b.bin", $old);
}
$because('a name that the request cannot carry', 'the name of a file has a character that cannot be sent', 2, 'name');
foreach (["$work/n51", $managedMaster] as $top) {
    unlink("$top/img1/a\x01b.bin");
}
$answers = ['disk.img' => [202, '{"state":"pending","size":"5"}']];
$because('pending with a size that is text', 'the target is still reading', 2, 'reading');

// The row that says since when the copy waits, and why (#4190).
$waiting = ['disk.img' => $pendingWith(strlen($large)), 'small.bin' => [500, '']];
$answers = $waiting;
$pass();
$t->check('two reasons: the row has the first one, got ' . json_encode($waited()), ['reading'] === $waited());
$t->check('a node whose copy is in the default pool loses its row', [null] === $waited(52));
$answers = [];
$pass();
$t->check('a confirmed copy loses its row, got ' . json_encode($waited()), [null] === $waited());

// Another file has another size, and its copy waits or stops.
file_put_contents("$managedMaster/img1/small.bin", 'fives');
$answers = ['disk.img' => $pendingWith(strlen($large)), 'small.bin' => $pendingWith(5)];
[$rep, $ftp] = $pass();
$t->check('a file of another size beside one that waits: the row is stored', ['reading'] === $waited() && [] === groupPass($rep));
$answers = [];
\FOGTest\Svc::$space = static function (int $nodeID): ?array {
    return 11 === $nodeID ? ['text' => 'short', 'log' => 'too full', 'isNews' => true] : null;
};
[$rep, $ftp] = $pass();
$t->check(
    'every answer is there and the disk is full: nothing is copied, and the row goes',
    [null] === $waited() && [] === groupPass($rep) && logHas('/not copying to node11: too full/')
);
\FOGTest\Svc::$space = null;
file_put_contents("$managedMaster/img1/small.bin", 'four');

// A Verified copy at this generation is the newest one.
$answers = $waiting;
\FOGTest\ImageVerificationManager::$rows['7|11'] = \FOGTest\ImageVerificationManager::$rows['7|51'] = 'verified';
[$rep, $ftp] = $pass();
$t->check(
    'a wait on a Verified copy stores no row and removes an old one, and the log still says that it waits',
    [null] === $waited() && logHas($unconfirmed)
);
\FOGTest\ImageVerificationManager::$generation = 2;
$pass();
$t->check('a Verified copy of an older generation waits', ['reading'] === $waited());
\FOGTest\ImageVerificationManager::$generation = 3;
unset(\FOGTest\ImageVerificationManager::$rows['7|51']);
$pass();
$t->check(
    'a Verified copy whose source is not Verified loses its row, got ' . json_encode($waited()),
    [null] === $waited() && logHas('/the copy on node11 is verified and the copy on /')
);
unset(\FOGTest\ImageVerificationManager::$rows['7|11']);

// Each exit that says nothing about the wait leaves the row as it is.
\FOGTest\Svc::$replicaManifest['small.bin'] = ['size' => 5, 'sha256' => str_repeat('0', 64)];
$pass();
$t->check('a source that is not in its manifest: the row stays as it is', [] === $waited() && logHas('/does not match the manifest/'));
\FOGTest\Svc::$replicaManifest = $manifest;
\FOGTest\Rep::$nodeFields = [11 => ['online' => false]];
$pass();
$t->check('a node that is offline: the row stays as it is', [] === $waited() && [null] === $waited(52));
\FOGTest\Rep::$nodeFields = [];
\FOGTest\Svc::$replicaPools[11] = false;
$pass();
$t->check('a pool that is not available: the row stays as it is', [] === $waited() && logHas('/pool refused/'));
\FOGTest\Svc::$replicaPools[11] = ['path' => $managedMaster, 'ftppath' => $managedMaster, 'managed' => true];
\FOGTest\Image::$refusal = static function (object $node): ?string {
    return 11 === (int)$node->id ? 'deleted' : null;
};
$pass();
$t->check('a copy that Recently Deleted refuses: the row stays as it is', [] === $waited() && [null] === $waited(52));
\FOGTest\Image::$refusal = null;

// A write that does not reach the database.
file_put_contents("$managedMaster/img1/small.bin", 'fives');
$answers = [];
foreach (['is refused' => [false, 'the write failed'], 'throws' => [new \RuntimeException("no\ntable"), 'no\\\\ntable']] as $label => [$fail, $text]) {
    \FOGTest\ImageCopyWaitManager::$fail = $fail;
    [$rep, $ftp] = $pass();
    $t->check(
        "a write that $label is one line in the log, and the pass goes on: " . json_encode(preg_grep('/could not record/', \FOGTest\Svc::$out)),
        1 === count(preg_grep('/^ \* img1: could not record whether the copy on node 11 waits: ' . $text . '$/', \FOGTest\Svc::$out))
            && [11] === groupPass($rep) && !logHas('/EXCEPTION/')
    );
}
\FOGTest\ImageCopyWaitManager::$fail = null;
$answers = $waiting;
\FOGTest\Svc::$replicaPools = [];
$pass();
$t->check('an image that left the extra pool loses its row', [null] === $waited());
\FOGTest\Svc::$replicaPools = [
    11 => ['path' => $managedMaster, 'ftppath' => $managedMaster, 'managed' => true]
];
$answers = [];
unlink($small);
unlink("$managedMaster/img1/small.bin");

// An image whose path is one file.
file_put_contents("$work/n51/single.img", 'single');
touch("$work/n51/single.img", $old);
file_put_contents("$managedMaster/single.img", 'SINGLE');
\FOGTest\Svc::$replicaManifest = [];
\FOGTest\Rep::$path = 'single.img';
[$rep, $ftp] = $pass();
$t->check(
    'an image that is one file: other bytes are found and sent again (' . json_encode($askedFiles()) . ')',
    ['.'] === $askedFiles() && in_array("$managedMaster/single.img", $ftp->deleted, true) && [11] === groupPass($rep)
        && [] === \FOGTest\ImageSource::$handBacks
);
file_put_contents("$managedMaster/single.img", 'single');
[$rep, $ftp] = $pass();
$t->check('and an equal copy is confirmed', [[7, 2, 3]] === \FOGTest\ImageSource::$handBacks && [] === $ftp->deleted);
\FOGTest\Rep::$path = 'img1';
\FOGTest\Svc::$replicaPools = [];
\FOG\Service\ImagePull::$fetcher = null;

// --- two enabled masters in one group (#4582) -------------------------------
// Group 1 has the masters 11 and 12 and the plain node 13.
$nodes[13] = 1;
$masters = [11, 12, 51, 81];
\FOGTest\Ftp::$unlink = true;
/**
 * Give the nodes a copy each: node id => content, null for no folder.
 *
 * @param array $copies The copies.
 *
 * @return void
 */
function copies(array $copies)
{
    global $work;
    foreach ($copies as $id => $content) {
        $dir = "$work/n$id/img1";
        if (is_dir($dir)) {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
        if (null !== $content) {
            mkdir($dir, 0777, true);
            file_put_contents("$dir/disk.img", $content);
            touch("$dir/disk.img", time() - 7200);
        }
    }
    clearstatcache();
}
/**
 * What each node holds.
 *
 * @return array node id => content
 */
function held()
{
    global $work, $nodes;
    $out = [];
    clearstatcache();
    foreach (array_keys($nodes) as $id) {
        $out[$id] = is_file("$work/n$id/img1/disk.img") ? file_get_contents("$work/n$id/img1/disk.img") : null;
    }
    ksort($out);
    return $out;
}
/**
 * One whole push cycle, and then what lftp does: the copy lands.
 *
 * @param int         $daemon  The master whose daemon runs.
 * @param object|null $rep     The daemon of an earlier cycle, null after a restart.
 * @param array       $running See runPass().
 * @param int         $flag    See runPass().
 * @param array       $pending See runPass().
 *
 * @return array [node ids that lftp opened, the Rep]
 */
function cycle($daemon, $rep = null, array $running = [], $flag = 0, array $pending = [])
{
    global $work, $keep;
    $keep = $rep;
    list($rep) = runPass($daemon, $flag, $pending, [], $running, true);
    $keep = null;
    $sent = lftpNodes($rep);
    sort($sent);
    foreach ($sent as $id) {
        copies([$id => file_get_contents("$work/n$daemon/img1/disk.img")]);
    }
    // Each copy ends.
    foreach ($rep->procRef as $type => $items) {
        unset($rep->procRef[$type]);
    }
    return [$sent, $rep];
}
$line = static function ($pattern) {
    return count(preg_grep($pattern, \FOGTest\Svc::$out));
};
$oldImg = 'OLD-OLD';
$newImg = 'NEW-NEW-NEW';
$part = 'NEW';

// The capture went to 12: 11 was off, or it has Max Clients 0. 11 is back with
// its old copy. Neither replaces or deletes a copy, in any cycle.
$start = [11 => $oldImg, 12 => $newImg, 13 => $newImg, 51 => $oldImg, 52 => $oldImg, 81 => null];
foreach ([11, 12] as $daemon) {
    copies($start);
    list($sent, $rep) = cycle($daemon);
    $first = $line('/img1: not copied to node(11|12), node13\. A storage group has more than one master node \(node11, node12\).*Keep only the master node/');
    list($again) = cycle($daemon, $rep);
    $t->check("two masters that differ: node $daemon sends and deletes nothing in two cycles " . json_encode([$sent, $again]), [] === $sent && [] === $again && $start === held());
    $t->check("two masters that differ: one line names the nodes and says what to do ($daemon)", 1 === $first);
}

// The way out: one of them becomes a normal node. The other replaces every
// different copy, a partial one too, in its group and in the other groups.
foreach ([12 => [11, $newImg], 11 => [12, $oldImg]] as $kept => list($normal, $wins)) {
    $masters = [11, 12, 51, 81];
    copies([13 => $part, 81 => $part] + $start);
    list(, $rep) = cycle($kept);
    $masters = [$kept, 51, 81];
    $before = held();
    list($sent) = cycle($kept, $rep);
    $after = held();
    $want = [];
    foreach ([$normal, 13, 51, 81] as $id) {
        if ($wins !== $before[$id]) {
            $want[] = $id;
        }
    }
    sort($want);
    $t->check(
        "the way out: node $kept stays the master and replaces what differs " . json_encode([$sent, $after]),
        $want === $sent && $wins === $after[$normal] && $wins === $after[13] && $wins === $after[51] && $wins === $after[81]
            && 0 === $line('/more than one master/')
    );
}

// The same with Image Verify on. With two masters no copy is verified
// (tests/image-verify-two-masters-db.test.php). When one is left it records
// the manifest: its copy is Verified and each different copy is Failed.
$ivm = '\FOGTest\ImageVerificationManager';
foreach ([12 => [11, $newImg], 11 => [12, $oldImg]] as $kept => list($normal, $wins)) {
    foreach (['before' => 'notverified', 'after' => 'failed'] as $when => $other) {
        $masters = [$kept, 51, 81];
        copies([13 => $part, 81 => $part] + $start);
        foreach (held() as $id => $copy) {
            $ivm::$rows["7|$id"] = 'after' === $when && $wins === $copy ? 'verified' : $other;
            $ivm::$lastSuccess["7|$id"] = 'after' === $when && $wins === $copy ? 3 : 0;
        }
        cycle($kept);
        $after = held();
        $ivm::$rows = $ivm::$lastSuccess = [];
        $t->check(
            "the way out with Image Verify, $when its pass: node $kept replaces what differs " . json_encode($after),
            $wins === $after[$normal] && $wins === $after[13] && $wins === $after[51] && $wins === $after[81]
        );
    }
}
$masters = [11, 12, 51, 81];

// The second master has no copy, so it gets one.
copies([11 => $newImg, 12 => null, 13 => null, 51 => null, 52 => null, 81 => $newImg]);
list($sent, $rep) = cycle(11);
$t->check('two masters: a new image goes to the other master and to the normal node ' . json_encode($sent), [12, 13] === $sent && $newImg === held()[12]);
$t->check('two masters: the group pass that waits for the node pass logs no refusal', 0 === $line('/more than one master/'));
list($sent) = cycle(11, $rep);
$t->check('two masters: the next cycle sends it to the other groups ' . json_encode($sent), [51] === $sent);
copies([51 => null, 13 => null]);
list(, $rep) = cycle(12);
list($sent) = cycle(12, $rep);
$t->check('two masters, equal copies: the second by name sends nothing ' . json_encode($sent), [] === $sent);
list($sent) = cycle(11);
$t->check('two masters, equal copies: the first by name sends ' . json_encode($sent), [13] === $sent);
copies([13 => $oldImg]);
list($sent) = cycle(11);
$t->check('two masters, equal copies: a different copy on a normal node stays ' . json_encode($sent), [] === $sent && $oldImg === held()[13]);

// A copy of an image that stopped part way does not go on: the folder can be the
// one of a capture that just landed. The part stays, and the log names it.
copies([11 => $newImg, 12 => null, 13 => null, 51 => $newImg]);
list(, $rep) = cycle(11);
foreach (['a part' => $part, 'a capture that lands now, with the old generation' => 'NEW-CAP'] as $what => $has) {
    copies([12 => $has, 13 => $has]);
    foreach (['the same process' => $rep, 'a restart' => null] as $when => $daemon) {
        list($sent) = cycle(11, $daemon);
        $t->check(
            "two masters: $what stays ($when), and the log names it " . json_encode($sent),
            [] === $sent && $has === held()[12] && $has === held()[13] && 1 === $line('/img1: not copied to node12, node13\./')
        );
    }
}

// It began with one master in the group, and then there are two that differ.
$masters = [11, 51, 81];
copies([11 => $newImg, 12 => $newImg, 13 => null, 51 => $newImg, 81 => $newImg]);
list(, $rep) = cycle(11);
$masters = [11, 12, 51, 81];
copies([12 => $oldImg, 13 => $part]);
list($sent) = cycle(11, $rep);
$t->check('two masters: a part from before stays, and the other master keeps its copy ' . json_encode($sent), [] === $sent && $part === held()[13] && $oldImg === held()[12]);

// A capture that is queued, or that lands, while the pass runs: no copy into the
// folder that was not there starts.
$queue = static function () {
    \FOGTest\ImageSource::$pending = [7 => [1]];
};
$land = static function () {
    \FOGTest\ImageSource::$generation = 4;
};
foreach ([['is queued', $queue, 12], ['lands', $land, 12], ['lands', $land, 51]] as list($what, $capture, $id)) {
    copies([11 => $newImg, 12 => $newImg, 13 => $newImg, 51 => $newImg, 52 => $newImg, 81 => $newImg]);
    list(, $rep) = cycle(11);
    copies([$id => null]);
    \FOGTest\ImageSource::$onFill = $capture;
    list($sent) = cycle(11, $rep);
    \FOGTest\ImageSource::$onFill = null;
    \FOGTest\ImageSource::$generation = 3;
    $t->check(
        "two masters: a capture $what while the pass runs: nothing is sent to node $id " . json_encode($sent),
        [] === $sent && logHas('/the source or a pending capture changed; not copying to node' . $id . ' now/')
    );
}

// The pending captures cannot be read: that is not "none pending". Nothing is
// deleted or sent, with one master too. At the start, and before the write.
$break = static function () {
    \FOGTest\ImageSource::$broken = true;
};
foreach ([[11, 12, 51, 81], [11, 51, 81]] as $masters) {
    foreach (['at the start' => null, 'before the write' => $break] as $when => $later) {
        $start = [11 => $newImg, 12 => $newImg, 13 => $newImg, 51 => $oldImg, 52 => $newImg, 81 => null];
        copies($start);
        list(, $rep) = cycle(11, null, [1 => true, 2 => true, 3 => true]);
        copies($start);
        \FOGTest\ImageSource::$broken = null === $later;
        \FOGTest\ImageSource::$onFill = $later;
        list($sent) = cycle(11, $rep);
        \FOGTest\ImageSource::$onFill = null;
        \FOGTest\ImageSource::$broken = false;
        $t->check(
            "the pending captures cannot be read $when, masters " . json_encode($masters) . ' ' . json_encode($sent),
            [] === $sent && $start === held() && logHas('/img1: (nothing is deleted or copied in this pass|not copying to node\d+ now): could not check whether a capture is pending: tasks table is gone/')
                && !logHas('/EXCEPTION/')
        );
    }
}
$masters = [11, 12, 51, 81];

// A copy that runs is not stopped.
copies([11 => $oldImg, 12 => $newImg, 13 => $oldImg, 51 => $newImg]);
list(, $rep) = cycle(11, null, [1 => true, 2 => true, 3 => true]);
$t->check('two masters: no running copy is stopped ' . json_encode($rep->stopped), [] === $rep->stopped);

// The other master does not answer: it is not known what it has.
copies([13 => null]);
$offline = [12];
list($sent) = cycle(11);
$t->check('two masters: the other one does not answer: nothing is sent ' . json_encode($sent), [] === $sent);
$offline = [];

// A capture into this group is pending: it can land on the other master.
copies([12 => null]);
list($sent) = cycle(11, null, [], 0, [1]);
$t->check('two masters: a capture into the group is pending: nothing is sent into it ' . json_encode($sent), [] === $sent && logHas('/a capture into storage group 1 is pending; not copying to node12/'));

// The group pass into a group with two masters.
$masters = [11, 51, 52, 81];
copies([11 => $newImg, 12 => $newImg, 13 => $newImg, 51 => $oldImg, 52 => null, 81 => $oldImg]);
list($sent) = cycle(11);
$t->check('two masters in the target group: the one with no copy gets it, the other keeps its copy, and a group with one master is as before ' . json_encode($sent), [52, 81] === $sent && $oldImg === held()[51]);
$t->check('two masters in the target group: the line names them', 1 === $line('/img1: not copied to node51\. .*\(node51, node52\)/'));

// The source goes back only when each group has one master.
foreach ([[[11, 12, 51, 81], 0], [[11, 51, 52, 81], 0], [[11, 51, 81], 1]] as list($masters, $back)) {
    copies([11 => $newImg, 12 => $newImg, 13 => $newImg, 51 => $newImg, 52 => $newImg, 81 => $newImg]);
    list(, $rep) = cycle(51, null, [], 2);
    cycle(51, $rep, [], 2);
    $t->check('hand back with the masters ' . json_encode($masters), $back === count(\FOGTest\ImageSource::$handBacks) && (0 === $back) === (0 < $line('/the primary group does not become the source again/')));
}

// IMAGEVERIFYREPAIR: only a verified copy is sent, so a node with no copy waits
// too. With two masters the line names the cause.
foreach ([[[11, 12, 51, 81], 1], [[11, 51, 81], 0]] as list($masters, $named)) {
    copies([11 => $newImg, 12 => null, 13 => null]);
    runPass(11);
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$settings = ['IMAGEVERIFYREPAIR' => '1'];
    $rep = new \FOGTest\Rep();
    $send = new \ReflectionMethod($rep, 'replicateItems');
    $send->setAccessible(true);
    @$send->invoke($rep, 1, 11, $rep->_newItem(7), false);
    \FOGTest\Svc::$settings = [];
    $t->check(
        'repair on, the copy is not verified, masters ' . json_encode($masters) . ': nothing is sent ' . json_encode(\FOGTest\Svc::$out),
        [] === lftpNodes($rep) && $named === $line('/img1: the copy on this node is not verified; .*more than one master node/')
            && 1 === $line('/img1: the copy on this node is not verified; /')
    );
}

// Snapins: missing is sent, different is sent to nobody. $rows: the stored
// states, 'snapin|4|<node>' => [state, message]. $rep: the daemon of an
// earlier pass, null after a restart.
$masters = [11, 12, 51, 81];
$snapin = static function ($daemon, array $files, array $rows = [], $hash = 'h', $rep = null) use ($work, $nodes, &$snapinRep) {
    foreach (array_keys($nodes) as $id) {
        @unlink("$work/n$id/app.msi");
        if (isset($files[$id])) {
            file_put_contents("$work/n$id/app.msi", $files[$id]);
        }
    }
    clearstatcache();
    runPass($daemon);
    \FOGTest\Svc::$out = [];
    \FOGTest\SyncStateManager::$rows = $rows;
    $rep = $snapinRep = $rep ?? new \FOGTest\Rep();
    $rep->started = $rep->procRef = [];
    $send = new \ReflectionMethod($rep, 'replicateItems');
    $send->setAccessible(true);
    $item = new \FOGTest\Item('Snapin', ['id' => 4, 'name' => 'app', 'file' => 'app.msi', 'hash' => $hash, 'storagegroups' => [1, 2, 3]]);
    @$send->invoke($rep, 1, $daemon, $item, false);
    return lftpNodes($rep);
};
$state = static function ($node) {
    return \FOGTest\SyncStateManager::$rows["snapin|4|$node"][0] ?? '';
};
$sent = $snapin(11, [11 => 'one', 13 => null]);
$t->check('two masters, a snapin that the others lack is sent ' . json_encode($sent), [12, 13] === $sent);
foreach ([11, 12] as $daemon) {
    $sent = $snapin($daemon, [11 => 'one', 12 => 'two!', 13 => 'two!']);
    $other = 23 - $daemon;
    $t->check(
        "two masters, a snapin that differs is sent to nobody ($daemon) " . json_encode($sent),
        [] === $sent && is_file("$work/n$other/app.msi") && 'refused' === $state($other) && 'refused' === $state(13)
    );
}
$sent = $snapin(11, [11 => 'one', 12 => 'one', 13 => 'two!']);
$t->check('two masters, equal: a snapin that differs on a normal node stays ' . json_encode($sent), [] === $sent);
// The replicator restarted while 11 filled 12 and 13: what is there stays, also
// a new snapin file that is smaller than the one that 11 has.
$cut = ['snapin|4|12' => ['copying', ''], 'snapin|4|13' => ['running', '']];
foreach (['the parts' => [12 => 'com', 13 => 'comp'], 'a smaller new file' => [12 => 'new', 13 => 'new']] as $what => $files) {
    $sent = $snapin(11, [11 => 'complete'] + $files, $cut);
    $t->check(
        "a restart during a snapin copy: $what stay, and the state says so " . json_encode($sent),
        [] === $sent && $files[12] === @file_get_contents("$work/n12/app.msi") && $files[13] === @file_get_contents("$work/n13/app.msi")
            && 'refused' === $state(12) && 'refused' === $state(13)
    );
}
// The same in one process, also when the snapin file did not change.
$snapin(11, [11 => 'complete'], [], 'h');
$sent = $snapin(11, [11 => 'complete', 12 => 'com', 13 => 'com'], $cut, 'h', $snapinRep);
$t->check(
    'a snapin copy that stopped does not go on ' . json_encode($sent),
    [] === $sent && 'com' === @file_get_contents("$work/n12/app.msi")
);

// One master in each group is as before: it replaces.
$masters = [11, 51, 81];
copies([11 => $newImg, 12 => $oldImg, 13 => $newImg, 51 => $oldImg, 81 => null]);
list($sent) = cycle(11);
$t->check('one master in each group: every node gets the copy, as before ' . json_encode($sent), [12, 51, 81] === $sent && !logHas('/more than one master/'));

// A target with no room keeps no other node waiting: it is known to lack the image.
$masters = [11, 12, 51, 81];
copies([11 => $newImg, 12 => null, 13 => null, 51 => $newImg, 52 => $newImg, 81 => $newImg]);
\FOGTest\Svc::$space = static function (int $node): ?array {
    return 12 === $node ? ['text' => 'too full', 'log' => 'too full', 'isNews' => true] : null;
};
list($sent) = cycle(11);
\FOGTest\Svc::$space = null;
$t->check('two masters: the other one has no room: the normal node gets its copy ' . json_encode($sent), [13] === $sent);

// A copy in an extra pool: a different one is held with two masters, and is
// replaced with one.
\FOGTest\Svc::$replicaPools = [12 => ['path' => "$work/n12", 'ftppath' => "$work/n12", 'managed' => true]];
file_put_contents("$work/n12/.mntcheck", '');
\FOGTest\Svc::$replicaManifest = ['disk.img' => ['size' => strlen($newImg), 'sha256' => hash('sha256', $newImg)]];
ReplicateItemsHarness::serveReplicas(static function (int $node, string $path) use ($work): string {
    return "$work/n$node/img1/$path";
});
foreach ([[[11, 12, 51, 81], []], [[11, 51, 81], [12]]] as list($masters, $want)) {
    copies([11 => $newImg, 12 => $oldImg, 13 => $newImg, 51 => $newImg, 52 => $newImg, 81 => $newImg]);
    \FOGTest\ImageCopyWaitManager::$calls = [];
    list($sent) = cycle(11);
    $t->check(
        'a different copy in an extra pool, masters ' . json_encode($masters) . ' ' . json_encode($sent),
        $want === $sent && ([] === $want ? $oldImg : $newImg) === held()[12]
            && ([] === $want ? 1 : 0) === $line('/img1: not copied to node12, node13\. /')
            && [null] === array_values(array_unique($waited(12)))
    );
}
\FOGTest\Svc::$replicaPools = [];
\FOGTest\Svc::$replicaManifest = [];
\FOG\Service\ImagePull::$fetcher = null;

$t->finish();
