<?php
/**
 * IMAGEVERIFYREPAIR: the replicator's trusted-source guard and the repair
 * mark (#2429, phase 4, slices 1 and 2).
 *
 * This runs the REAL replicateItems() and the real helpers around it (lifted
 * by tests/lib/replicate-items-harness.php), on real files. The master has
 * disk.img. Each of two targets holds a disk.img of another size (a mismatch:
 * delete and recopy) and gone.bin, which the master lacks. An unguarded pass
 * deletes both files on both targets, starts one lftp for each, and marks each
 * target. Only the answers of the outside world are faked: the verified state
 * of the source, a queued capture, a deploy in progress, and the attempt
 * count. Their SQL and task queries run in tests/image-integrity-db.test.php.
 *
 * With the setting ON:
 *  - a source copy that is not Verified: no delete, no lftp, no mark, one line;
 *  - a capture queued or running: nothing, one line;
 *  - a deploy in progress on target 2: that target is skipped, target 3 is
 *    replicated as usual;
 *  - ivRepairAttempts of target 2 at 3: that target is not deleted or
 *    recopied, target 3 is, one line;
 *  - a recopy calls markRepairing() once for each target, with the image's
 *    generation, and markDue() never;
 *  - the mark says whether the last copy ended by itself, with any exit code
 *    (#4439), and three attempts stop only a repair that is over.
 * With the setting OFF, whatever those answers are:
 *  - the transcript is today's;
 *  - with Image Verify on, each target is marked once in a cycle, before its
 *    first delete or transfer, with markRepairing(..., false) (#4321);
 *  - with Image Verify off, markDue() is called as before.
 * A snapin is never guarded and never marked.
 *
 * Usage: php tests/replicator-repair.test.php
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

FogTestHarness::boot('replicator-repair');

ReplicateItemsHarness::load(
    <<<'PHP'
    public $deleted = [];
    public $_link;
    public static $down = [];
    public function connect() { $this->_link = $this; return !isset(self::$down[$this->host]); }
    public function lastFailure() { return self::$down[$this->host] ?? ''; }
    public function size($p) { return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { $this->deleted[] = $p; \FOGTest\ImageVerificationManager::$events[] = 'delete'; }
    public function rawlist($arg) {
        $lines = [];
        foreach ((array)scandir($arg) as $name) {
            if ('.' === $name || '..' === $name) { continue; }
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
    // The real _transferRunning(): it notes how a copy ended (#4439).
    true
);

$work = sys_get_temp_dir() . '/fog-rrep-' . getmypid();
$mdir = $work . '/m-ftp';
$t2dir = $work . '/t2-ftp';
$t3dir = $work . '/t3-ftp';
foreach ([$mdir, $t2dir, $t3dir] as $d) {
    if (!mkdir($d . '/img1', 0777, true)) {
        fwrite(STDERR, "cannot create $d\n");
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
file_put_contents($mdir . '/img1/disk.img', str_repeat('M', 4096));
foreach ([$t2dir, $t3dir] as $d) {
    file_put_contents($d . '/img1/disk.img', str_repeat('T', 2048));
    file_put_contents($d . '/img1/gone.bin', 'orphan');
    touch($d . '/img1/disk.img', $old);
    touch($d . '/img1/gone.bin', $old);
}
touch($mdir . '/img1/disk.img', $old);
clearstatcache();

/**
 * Resets every fake answer, so a test sets only what it needs.
 *
 * @param bool $on     True for IMAGEVERIFYREPAIR = 1.
 * @param bool $verify True for IMAGEVERIFYGLOBALENABLED = 1.
 *
 * @return void
 */
function repairReset($on, $verify = true)
{
    global $auditRows;
    // The audit rows the replicator writes (#2429, ADR 0021), kept by the
    // sink the service reads. The once-only memo starts empty, as for a new
    // daemon process.
    $auditRows = [];
    \FOGTest\Svc::$auditSink = function (array $row) {
        global $auditRows;
        $auditRows[] = $row;
    };
    \FOGTest\Svc::resetAuditMemo();
    \FOGTest\Svc::$settings = [
        'IMAGEVERIFYREPAIR' => $on ? '1' : '0',
        'IMAGEVERIFYGLOBALENABLED' => $verify ? '1' : '0'
    ];
    \FOGTest\DeployPolicy::$verified = ['7|1' => true];
    \FOGTest\ImageIntegrity::$capturing = [];
    \FOGTest\ImageIntegrity::$deploying = [];
    \FOGTest\ImageVerificationManager::$failed = [];
    \FOGTest\ImageVerificationManager::$due = [];
    \FOGTest\ImageVerificationManager::$repairing = [];
    \FOGTest\ImageVerificationManager::$counted = [];
    \FOGTest\ImageVerificationManager::$distribute = [];
    \FOGTest\ImageVerificationManager::$attempts = [];
    \FOGTest\ImageVerificationManager::$rows = [];
    \FOGTest\ImageVerificationManager::$events = [];
    \FOGTest\ImageVerificationManager::$ended = [];
    \FOGTest\ImageVerificationManager::$repairAt = [];
    \FOGTest\Svc::$imageCopies = [];
    \FOGTest\Svc::$exits = [];
    targetAway('');
}

/**
 * Makes target 2 unreachable, or reachable again.
 *
 * @param string $how offline (the node does not answer), net (no FTP
 *                    connection), login (FTP refuses the login), or '' for
 *                    reachable.
 *
 * @return void
 */
function targetAway($how)
{
    global $offline;
    $offline = 'offline' === $how ? [2] : [];
    \FOGTest\Ftp::$down = in_array($how, ['net', 'login'], true) ? ['10.0.0.2' => $how] : [];
}

/**
 * Runs the real method for the item.
 *
 * @param string            $type Image or Snapin.
 * @param \FOGTest\Svc|null $svc  The service of an earlier cycle, with its
 *                                process table; null makes a new one.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runRepairItem($type = 'Image', $svc = null)
{
    global $mdir, $t2dir, $t3dir, $offline;
    $mk = function ($id, $master, $ftp) use ($offline) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => !in_array($id, (array)$offline, true),
            'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => $ftp
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, $mdir),
        2 => $mk(2, false, $t2dir),
        3 => $mk(3, false, $t3dir)
    ];
    $ftp = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    $svc = $svc ?? new \FOGTest\Svc();
    $svc->started = [];
    \FOGTest\Svc::$syncCalls = 0;
    $fields = 'Image' === $type
        ? ['id' => 7, 'generation' => 3, 'name' => 'img1', 'path' => 'img1']
        : ['id' => 7, 'generation' => 3, 'name' => 'snap1', 'file' => 'disk.img'];
    $item = new \FOGTest\Item($type, $fields);
    try {
        @$svc->replicateItems(1, 1, $item, false, true);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

/**
 * Which target directories a list of deleted paths touched.
 *
 * @param array $deleted The FTP stub's deleted paths.
 *
 * @return array The sorted, unique names: t2, t3.
 */
function repairTargets(array $deleted)
{
    $out = [];
    foreach ($deleted as $path) {
        if (false !== strpos($path, '/t2-ftp/')) {
            $out['t2'] = 't2';
        }
        if (false !== strpos($path, '/t3-ftp/')) {
            $out['t3'] = 't3';
        }
    }
    ksort($out);
    return array_values($out);
}

$t = new FogChecks();
$auditRows = [];
$notVerifiedLine = '/img1: the copy on this node is not verified; it is not replicated until it verifies/';
$captureLine = '/img1: a capture is queued or running; it is not replicated until the capture ends/';
$deployLine = '/node2: a deploy is running; replication waits/';
$capLine = '/node2: repair stopped after 3 attempts/';

// ---------------------------------------------------------------------------
// The baseline, setting OFF. Today's transcript, and the premise that the
// setup deletes, starts lftp for both targets, and marks each one.
// ---------------------------------------------------------------------------
repairReset(false, false);
list($baseStarted, $baseOut, $baseFtp) = runRepairItem();
$baseDue = \FOGTest\ImageVerificationManager::$due;
$baseEvents = \FOGTest\ImageVerificationManager::$events;
$t->check(
    'setting off, Image Verify off: markDue() comes before each FTP delete',
    1 === preg_match('/^mark,delete(,mark,delete)*$/', implode(',', $baseEvents))
);
$t->check(
    'premise: with the setting off and Image Verify off both targets are deleted from and recopied, each file marks the image due (more than once for a target), and nothing is marked Pending',
    ['t2', 't3'] === repairTargets($baseFtp->deleted)
        && 2 === count($baseStarted)
        && count($baseDue) >= 4
        && [] === \FOGTest\ImageVerificationManager::$repairing
);
repairReset(false);
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting off, Image Verify on: markRepairing(..., false) once for each target (several files each), with the generation, and markDue() never',
    [[7, 2, 3], [7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
        && [false, false] === \FOGTest\ImageVerificationManager::$counted
        && [] === \FOGTest\ImageVerificationManager::$due
);
$t->check(
    'setting off, Image Verify on: the mark comes before the first FTP delete on each target',
    1 === preg_match(
        '/^mark(,delete)+,mark(,delete)+$/',
        implode(',', \FOGTest\ImageVerificationManager::$events)
    )
);
$t->check(
    'setting off, Image Verify on: what is deleted, sent and logged is the same',
    $baseOut === $out && $baseStarted === $started && $baseFtp->deleted === $ftp->deleted
);

// ---------------------------------------------------------------------------
// Setting OFF, every answer the worst: the transcript is today's.
// ---------------------------------------------------------------------------
repairReset(false);
\FOGTest\DeployPolicy::$verified = [];
\FOGTest\ImageIntegrity::$capturing = [7 => true];
\FOGTest\ImageIntegrity::$deploying = ['7|2' => true, '7|3' => true];
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 9, '7|3' => 9];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting off: an unverified source, a capture, a deploy and attempts at 9 change nothing; the transcript is today\'s',
    $baseOut === $out && $baseStarted === $started && $baseFtp->deleted === $ftp->deleted
);
$t->check(
    'setting off: those answers do not change the marks',
    [[7, 2, 3], [7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
        && [false, false] === \FOGTest\ImageVerificationManager::$counted
);

// ---------------------------------------------------------------------------
// Setting ON, everything fine: a recopy marks each target as repairing, once.
// ---------------------------------------------------------------------------
repairReset(true);
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, a verified source: both targets are replicated as today',
    ['t2', 't3'] === repairTargets($ftp->deleted) && 2 === count($started)
        && [] === preg_grep($notVerifiedLine, $out)
);
$t->check(
    'setting on: a recopy calls markRepairing() once for each target (several files each), with the generation, and markDue() never',
    [[7, 2, 3], [7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
        && [] === \FOGTest\ImageVerificationManager::$due
);
$t->check(
    'setting on: the mark comes before the first FTP delete on each target',
    1 === preg_match(
        '/^mark(,delete)+,mark(,delete)+$/',
        implode(',', \FOGTest\ImageVerificationManager::$events)
    )
);

// ---------------------------------------------------------------------------
// Setting ON, the source is not Verified.
// ---------------------------------------------------------------------------
repairReset(true);
\FOGTest\DeployPolicy::$verified = [];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, source not verified: no delete (the file the master lacks included), no lftp, no mark',
    [] === $ftp->deleted && [] === $started
        && [] === \FOGTest\ImageVerificationManager::$repairing
        && [] === \FOGTest\ImageVerificationManager::$due
);
$t->check(
    'setting on, source not verified: one log line says the copy is not replicated until it verifies',
    1 === count(preg_grep($notVerifiedLine, $out))
);
// A verified copy of ANOTHER node does not make this node a source.
\FOGTest\DeployPolicy::$verified = ['7|2' => true];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on: a verified copy on a target does not make the source verified',
    [] === $ftp->deleted && [] === $started
);

// ---------------------------------------------------------------------------
// Setting ON, a capture queued or running.
// ---------------------------------------------------------------------------
repairReset(true);
\FOGTest\ImageIntegrity::$capturing = [7 => true];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, a capture queued or running: no delete, no lftp, one log line',
    [] === $ftp->deleted && [] === $started
        && 1 === count(preg_grep($captureLine, $out))
);
\FOGTest\ImageIntegrity::$capturing = [8 => true];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, a capture of another image: the image replicates',
    ['t2', 't3'] === repairTargets($ftp->deleted)
);

// ---------------------------------------------------------------------------
// Setting ON, a deploy in progress on target 2 only.
// ---------------------------------------------------------------------------
repairReset(true);
\FOGTest\ImageIntegrity::$deploying = ['7|2' => true];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, a deploy in progress on target 2: only target 3 is deleted from and recopied',
    ['t3'] === repairTargets($ftp->deleted) && 1 === count($started)
);
$t->check(
    'setting on, a deploy on target 2: one log line names it, and only target 3 is marked',
    1 === count(preg_grep($deployLine, $out))
        && [[7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
);

// ---------------------------------------------------------------------------
// Setting ON, target 2 has used its three attempts at this generation.
// ---------------------------------------------------------------------------
repairReset(true);
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 3];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, attempts >= 3 on target 2: it is not deleted from or recopied; target 3 is',
    ['t3'] === repairTargets($ftp->deleted) && 1 === count($started)
);
$t->check(
    'setting on, attempts >= 3: one log line, and only target 3 is marked',
    1 === count(preg_grep($capLine, $out))
        && [[7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
);
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 2];
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, 2 attempts: the target is still repaired (the cap is 3)',
    ['t2', 't3'] === repairTargets($ftp->deleted)
);

// ---------------------------------------------------------------------------
// The audit rows (#2429, ADR 0021). The sink is the service's own injection
// point; nothing here touches a database.
// ---------------------------------------------------------------------------
/**
 * Every audit row kept so far (the sink of repairReset() fills it).
 *
 * @return array
 */
function auditAllRows()
{
    global $auditRows;
    return $auditRows;
}

/**
 * The audit rows of one type kept so far.
 *
 * @param string $type The row type.
 *
 * @return array The rows, in order.
 */
function auditOfType($type)
{
    return array_values(
        array_filter(
            auditAllRows(),
            function ($r) use ($type) {
                return $type === $r['type'];
            }
        )
    );
}

repairReset(false);
runRepairItem();
$t->check(
    'setting off, a recopy: no image.repair.started row (the setting off writes nothing new)',
    [] === auditOfType('image.repair.started')
);

repairReset(true);
runRepairItem();
$started = auditOfType('image.repair.started');
$t->check(
    'setting on, a recopy: one image.repair.started row for each target (several files each), as the server, naming the target node',
    2 === count($started)
        && 7 === $started[0]['subjectID'] && 'image' === $started[0]['subjectType']
        && 'img1' === $started[0]['subjectLabel']
        && '(system)' === $started[0]['createdBy']
        && 'replicator' === $started[0]['authSource']
        && 'allowed' === $started[0]['outcome']
        && !isset($started[0]['permission'])
        && false !== strpos($started[0]['text'], 'node2')
        && false !== strpos($started[1]['text'], 'node3')
);
$t->check(
    'setting on, a recopy writes no row of the other image.repair types',
    [] === auditOfType('image.repair.failed') && [] === auditOfType('image.repair.nosource')
);
$t->check(
    'a deploy on target 2: only target 3 gets a started row',
    (function () {
        repairReset(true);
        \FOGTest\ImageIntegrity::$deploying = ['7|2' => true];
        runRepairItem();
        $rows = auditOfType('image.repair.started');
        return 1 === count($rows) && false !== strpos($rows[0]['text'], 'node3');
    })()
);

// A recapture: the row of target 2 is at an older generation, so its mark is
// the distribution of the new generation, not a repair (the manager answers
// which; its SQL runs in tests/image-integrity-db.test.php).
repairReset(true);
\FOGTest\ImageVerificationManager::$distribute = ['7|2' => true];
runRepairItem();
$started = auditOfType('image.repair.started');
$t->check(
    'a recapture (target 2 row at an older generation): target 2 is still marked (Pending, before its deletes) but writes no repair.started row; target 3, a same-generation mismatch, writes one',
    [[7, 2, 3], [7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
        && 1 === count($started) && false !== strpos($started[0]['text'], 'node3')
);
\FOGTest\ImageVerificationManager::$distribute = [];

// A file missing on the target (not a differing one): the copy is incomplete
// and the mark comes before the transfer.
$aside = $t3dir . '-aside';
mkdir($aside . '/img1', 0777, true);
rename($t3dir . '/img1/disk.img', $aside . '/img1/disk.img');
rename($t3dir . '/img1/gone.bin', $aside . '/img1/gone.bin');
clearstatcache();
repairReset(true);
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting on, target 3 lacks the file: target 3 is marked (once) before its transfer, nothing of it is deleted, and lftp starts for it',
    in_array([7, 3, 3], \FOGTest\ImageVerificationManager::$repairing, true)
        && 1 === count(array_filter(
            \FOGTest\ImageVerificationManager::$repairing,
            function ($m) {
                return 3 === $m[1];
            }
        ))
        && !in_array('t3', repairTargets($ftp->deleted), true)
        && 2 === count($started)
);
$t->check(
    'setting on, target 3 lacks the file: the mark is a repair mark (a started row for node3), and markDue() never',
    1 === count(array_filter(
        auditOfType('image.repair.started'),
        function ($r) {
            return false !== strpos($r['text'], 'node3');
        }
    ))
        && [] === \FOGTest\ImageVerificationManager::$due
);
repairReset(false);
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'setting off, target 3 only lacks the file: it is marked once, uncounted, and lftp starts for it',
    [[7, 2, 3], [7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
        && [false, false] === \FOGTest\ImageVerificationManager::$counted
        && [] === \FOGTest\ImageVerificationManager::$due
        && !in_array('t3', repairTargets($ftp->deleted), true)
        && 2 === count($started)
);
repairReset(false, false);
runRepairItem();
$t->check(
    'setting off, Image Verify off, target 3 only lacks the file: nothing is marked there, as before',
    [] === \FOGTest\ImageVerificationManager::$repairing
        && [] === array_filter(
            \FOGTest\ImageVerificationManager::$due,
            function ($d) {
                return 3 === $d[1];
            }
        )
);
rename($aside . '/img1/disk.img', $t3dir . '/img1/disk.img');
rename($aside . '/img1/gone.bin', $t3dir . '/img1/gone.bin');
rmdir($aside . '/img1');
rmdir($aside);
clearstatcache();

// A sink that throws (a test's own) is not swallowed by the best-effort catch.
repairReset(true);
\FOGTest\Svc::$auditSink = function (array $row) {
    throw new \RuntimeException('sink says no');
};
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'an exception of the test sink reaches the caller (production stays best-effort)',
    1 === count(preg_grep('/EXCEPTION: sink says no/', $out))
);

// image.repair.failed waits until the last attempt has a Failed result: it
// may still verify (a slow transfer, a large image still hashing). The
// target is skipped all the same.
repairReset(true);
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 3];
\FOGTest\ImageVerificationManager::$rows = ['7|2' => 'pending'];
\FOGTest\ImageVerificationManager::$repairAt = ['7|2' => '2026-12-30 08:00:00'];
\FOGTest\Svc::$imageCopies = ['7|2' => 0];
list($pendStarted) = runRepairItem();
$t->check(
    'at the cap with the last attempt still Pending: no image.repair.failed row yet, and no transfer to target 2',
    [] === auditOfType('image.repair.failed')
        && [] === preg_grep('/10\.0\.0\.2/', array_map('json_encode', $pendStarted))
);
\FOGTest\ImageVerificationManager::$rows = [];

// ---------------------------------------------------------------------------
// An interrupted copy uses up no attempt (#4439). The row of a target after a
// repair mark is Pending, with a window. The count itself is the SQL's.
// ---------------------------------------------------------------------------
/**
 * The rows of both targets after a repair mark: open repairs.
 *
 * @param int $attempts The attempts of each.
 *
 * @return void
 */
function repairsOpen($attempts)
{
    \FOGTest\ImageVerificationManager::$attempts = ['7|2' => $attempts, '7|3' => $attempts];
    \FOGTest\ImageVerificationManager::$rows = ['7|2' => 'pending', '7|3' => 'pending'];
    \FOGTest\ImageVerificationManager::$repairAt = [
        '7|2' => '2026-12-30 08:00:00',
        '7|3' => '2026-12-30 08:00:00'
    ];
    \FOGTest\ImageVerificationManager::$repairing = [];
    \FOGTest\ImageVerificationManager::$ended = [];
}

/**
 * Ends the running copies of a service.
 *
 * @param \FOGTest\Svc $svc   The service.
 * @param int|array    $two   The exit code of the copy to node 2, or its
 *                            process status.
 * @param int|array    $three The same for node 3.
 *
 * @return void
 */
function copiesEnd($svc, $two, $three)
{
    foreach ($svc->procRef as $type => $items) {
        foreach ($items as $key => $byIndex) {
            foreach (array_keys($byIndex) as $n => $index) {
                $svc->procRef[$type][$key][$index] = 'copy' . $n;
            }
        }
    }
    \FOGTest\Svc::$exits = ['copy0' => $two, 'copy1' => $three];
}

/**
 * Writes the marks of the last cycle to the rows, as the SQL does: a mark
 * counts unless it is on an open repair and says that no copy ended.
 *
 * @return void
 */
function marksToRows()
{
    foreach (\FOGTest\ImageVerificationManager::$repairing as $i => $mark) {
        $key = $mark[0] . '|' . $mark[1];
        $open = \FOGTest\ImageVerificationManager::isOpenRepair(
            \FOGTest\ImageVerificationManager::$rows[$key] ?? 'failed',
            \FOGTest\ImageVerificationManager::$repairAt[$key] ?? null,
            3,
            3
        );
        if (!$open || \FOGTest\ImageVerificationManager::$ended[$i]) {
            \FOGTest\ImageVerificationManager::$attempts[$key]
                = (\FOGTest\ImageVerificationManager::$attempts[$key] ?? 0) + 1;
        }
        \FOGTest\ImageVerificationManager::$rows[$key] = 'pending';
        \FOGTest\ImageVerificationManager::$repairAt[$key] = '2026-12-30 08:00:00';
    }
    \FOGTest\ImageVerificationManager::$repairing = [];
    \FOGTest\ImageVerificationManager::$ended = [];
}

// Image Verify off, and on with nothing that records a result
// (FOGImageVerify is stopped): the replicator alone bounds the copies.
foreach ([false, true] as $verify) {
    $with = 'Image Verify ' . ($verify ? 'on, and nothing recorded' : 'off');
    foreach ([1, 3] as $attempts) {
        repairReset(true, $verify);
        runRepairItem();
        repairsOpen($attempts);
        // The restart: a new process, with nothing in its memory.
        \FOGTest\Svc::$imageCopies = [];
        list($started, $out, $ftp) = runRepairItem();
        $t->check(
            "$with, a restart during attempt $attempts: both copies start again, the marks say that no copy ended, and nothing is stopped",
            2 === count($started) && ['t2', 't3'] === repairTargets($ftp->deleted)
                && [false, false] === \FOGTest\ImageVerificationManager::$ended
                && [] === preg_grep($capLine, $out)
                && [] === auditOfType('image.repair.failed')
        );
    }
    // A full disk: each copy exits with 1, on every cycle.
    repairReset(true, $verify);
    $svc = new \FOGTest\Svc();
    $starts = [];
    $counts = [];
    for ($cycle = 0; $cycle < 6; $cycle++) {
        \FOGTest\Svc::$exits = [];
        list($started, $out) = runRepairItem('Image', $svc);
        $starts[] = count($started);
        marksToRows();
        $counts[] = \FOGTest\ImageVerificationManager::$attempts['7|2'];
        copiesEnd($svc, 1, 1);
        $svc->cleanupProcList();
    }
    $t->check(
        "$with, a copy that exits with 1 on every cycle: each one counts, and it stops after 3",
        [2, 2, 2, 0, 0, 0] === $starts && [1, 2, 3, 3, 3, 3] === $counts
            && 1 === count(preg_grep($capLine, $out))
    );
}
// A full pass recorded Unavailable, because the copy ran longer than the
// window: the repair is still open after a restart. With no window it is not.
foreach ([1, 3] as $attempts) {
    repairReset(true);
    repairsOpen($attempts);
    \FOGTest\ImageVerificationManager::$rows = ['7|2' => 'unavailable', '7|3' => 'unavailable'];
    list($started, $out) = runRepairItem();
    $t->check(
        "Unavailable during attempt $attempts, then a restart: both copies start again, and no copy ended",
        2 === count($started) && [false, false] === \FOGTest\ImageVerificationManager::$ended
            && [] === preg_grep($capLine, $out)
    );
}
// The two ways the daemon sees the end of a copy: housekeeping between the
// passes, and the guard in the next pass.
foreach ([true, false] as $housekeeping) {
    $by = $housekeeping ? 'housekeeping' : 'the next pass';
    $ends = function ($svc, $two, $three) use ($housekeeping) {
        copiesEnd($svc, $two, $three);
        if ($housekeeping) {
            $svc->cleanupProcList();
        }
    };
    repairReset(true);
    $svc = new \FOGTest\Svc();
    runRepairItem('Image', $svc);
    repairsOpen(1);
    list($started) = runRepairItem('Image', $svc);
    $t->check(
        "a copy that runs is not marked again ($by)",
        [] === $started && [] === \FOGTest\ImageVerificationManager::$repairing
    );
    $ends($svc, 0, 1);
    list($started) = runRepairItem('Image', $svc);
    $t->check(
        "two targets, seen by $by: exit code 0 with a copy that is still wrong counts, and exit code 1 counts too",
        2 === count($started)
            && [[7, 2, 3], [7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
            && [true, true] === \FOGTest\ImageVerificationManager::$ended
    );
    // How a signal shows: no exit code, 128 and more, or the signaled flag. A
    // crash can end every copy of the same file, so it counts.
    foreach ([
        'an unknown exit code' => -1,
        'exit code 143' => 143,
        'the signaled flag' => ['signaled' => true, 'exitcode' => 15]
    ] as $label => $signal) {
        \FOGTest\Svc::$exits = [];
        repairsOpen(2);
        $ends($svc, $signal, 1);
        runRepairItem('Image', $svc);
        $t->check(
            "$label counts, seen by $by",
            [true, true] === \FOGTest\ImageVerificationManager::$ended
        );
    }
    // The third attempt: node 2's copy ended, node 3's was stopped by FOG.
    foreach ([0, 1, -1] as $code) {
        repairReset(true);
        $svc = new \FOGTest\Svc();
        runRepairItem('Image', $svc);
        repairsOpen(3);
        unset(\FOGTest\Svc::$imageCopies['7|3']);
        $ends($svc, $code, -1);
        list($started, $out, $ftp) = runRepairItem('Image', $svc);
        $t->check(
            "the third attempt, seen by $by: exit code $code stops the repair, and a copy that FOG stopped goes on",
            1 === count($started) && ['t3'] === repairTargets($ftp->deleted)
                && [[7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
                && [false] === \FOGTest\ImageVerificationManager::$ended
                && 1 === count(preg_grep($capLine, $out))
        );
    }
    // Target 2 cannot be reached on the pass after the copy ended, and is
    // back on the next one.
    foreach (['offline', 'net', 'login'] as $how) {
        foreach ([1 => false, 0 => true] as $code => $counts) {
            repairReset(true);
            $svc = new \FOGTest\Svc();
            runRepairItem('Image', $svc);
            repairsOpen(1);
            $ends($svc, $code, 0);
            targetAway($how);
            runRepairItem('Image', $svc);
            $away = \FOGTest\ImageVerificationManager::$ended;
            repairsOpen(1);
            targetAway('');
            runRepairItem('Image', $svc);
            $t->check(
                "exit code $code, seen by $by, then target 2 is away ($how): "
                    . ($counts ? 'counts' : 'does not count'),
                [true] === $away
                    && [[7, 2, 3]] === \FOGTest\ImageVerificationManager::$repairing
                    && [$counts] === \FOGTest\ImageVerificationManager::$ended
            );
        }
    }
    // The third attempt fails, and the target is offline on the next pass.
    repairReset(true);
    $svc = new \FOGTest\Svc();
    runRepairItem('Image', $svc);
    repairsOpen(3);
    $ends($svc, 1, 1);
    targetAway('offline');
    runRepairItem('Image', $svc);
    targetAway('');
    list($started, $out, $ftp) = runRepairItem('Image', $svc);
    $t->check(
        "the third attempt exits with 1, seen by $by, and target 2 went offline: it goes on, and target 3 stops",
        1 === count($started) && ['t2'] === repairTargets($ftp->deleted)
            && [false] === \FOGTest\ImageVerificationManager::$ended
            && 1 === count(preg_grep('/node3: repair stopped after 3 attempts/', $out))
    );
}
// A target that is offline while its copy runs: the copy stays known.
repairReset(true);
$svc = new \FOGTest\Svc();
runRepairItem('Image', $svc);
$running = \FOGTest\Svc::$imageCopies;
targetAway('offline');
runRepairItem('Image', $svc);
$t->check(
    'an offline target does not forget a copy that runs',
    is_array($running['7|2'] ?? null) && $running === \FOGTest\Svc::$imageCopies
);
// A snapin with the ID of the image.
repairReset(true);
\FOGTest\Svc::$imageCopies = ['7|2' => 1];
targetAway('offline');
runRepairItem('Snapin');
$t->check(
    'a snapin whose target is offline does not forget the copy of an image',
    ['7|2' => 1] === \FOGTest\Svc::$imageCopies
);
// A mark whose copy did not start: the end of the copy before it, which the
// guard has seen and housekeeping sees again, says nothing about it.
repairReset(true);
$svc = new \FOGTest\Svc();
runRepairItem('Image', $svc);
repairsOpen(1);
copiesEnd($svc, 0, 0);
$svc->startReturn = false;
runRepairItem('Image', $svc);
$svc->cleanupProcList();
$svc->startReturn = null;
runRepairItem('Image', $svc);
$t->check(
    'a mark whose copy did not start is no copy that ended',
    [true, true, false, false] === \FOGTest\ImageVerificationManager::$ended
);
// At the limit with no open repair, the restart changes nothing: Failed, or
// Pending or Unavailable with no window (Verify Image).
foreach (['failed' => '2026-12-30 08:00:00', 'pending' => null, 'unavailable' => null] as $state => $at) {
    repairReset(true);
    repairsOpen(3);
    \FOGTest\ImageVerificationManager::$rows['7|2'] = $state;
    \FOGTest\ImageVerificationManager::$repairAt['7|2'] = $at;
    list(, $out, $ftp) = runRepairItem();
    $t->check(
        "3 attempts, the row $state and no open repair: stopped, also with nothing in memory",
        ['t3'] === repairTargets($ftp->deleted) && 1 === count(preg_grep($capLine, $out))
    );
}
// A third attempt that did finish before the restart: the copy is in sync.
repairReset(true);
repairsOpen(3);
rename($t2dir . '/img1', $work . '/t2-aside');
mkdir($t2dir . '/img1');
copy($mdir . '/img1/disk.img', $t2dir . '/img1/disk.img');
clearstatcache();
list($started, $out, $ftp) = runRepairItem();
$t->check(
    'an open third attempt whose copy is in sync is compared and left alone',
    1 === count($started) && ['t3'] === repairTargets($ftp->deleted)
        && [[7, 3, 3]] === \FOGTest\ImageVerificationManager::$repairing
        && [] === preg_grep($capLine, $out)
);
unlink($t2dir . '/img1/disk.img');
rmdir($t2dir . '/img1');
rename($work . '/t2-aside', $t2dir . '/img1');
clearstatcache();

// image.repair.failed: the first cycle that meets the cap, then silence.
repairReset(true);
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 3];
runRepairItem();
$failed = auditOfType('image.repair.failed');
$t->check(
    'attempts at the cap: one image.repair.failed row, naming the target node and the cap, as the server',
    1 === count($failed)
        && '(system)' === $failed[0]['createdBy'] && 'replicator' === $failed[0]['authSource']
        && false !== strpos($failed[0]['text'], 'node2')
        && false !== strpos($failed[0]['text'], '3 attempts')
        && 'failed' === $failed[0]['outcome']
);
runRepairItem();
runRepairItem();
$t->check(
    'the next cycles at the cap write no second image.repair.failed row',
    1 === count(auditOfType('image.repair.failed'))
);
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 0];
runRepairItem();
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 3];
runRepairItem();
$t->check(
    'a cycle below the cap (the count was cleared) ends the condition: reaching the cap again writes a new row',
    2 === count(auditOfType('image.repair.failed'))
);

// image.repair.nosource: a source that is not Verified, once per condition,
// and only after it has stayed unverified for one verify pass interval. A
// new capture waits for its own verify, so the first sightings are only
// the log line. That covers a new image (Not Verified) as well as a
// recapture (Stale), and does not read the capture or deploy time.
repairReset(true);
\FOGTest\DeployPolicy::$verified = [];
list($newStarted, $newOut) = runRepairItem();
\FOGTest\Svc::ageAuditMemo(1800);
runRepairItem();
$t->check(
    'a source unverified for less than one verify pass interval: skipped with the log line, and no nosource row',
    [] === auditOfType('image.repair.nosource')
        && [] === $newStarted
        && false !== strpos(implode("\n", $newOut), 'is not verified')
);
\FOGTest\Svc::ageAuditMemo(1800);
runRepairItem();
$none = auditOfType('image.repair.nosource');
$t->check(
    'a source still not verified one full interval after it was first seen: one image.repair.nosource row, naming the source node, as the server',
    1 === count($none)
        && 7 === $none[0]['subjectID'] && '(system)' === $none[0]['createdBy']
        && 'replicator' === $none[0]['authSource']
        && false !== strpos($none[0]['text'], 'node1')
        && false !== strpos($none[0]['text'], 'not verified')
        && 'failed' === $none[0]['outcome']
);
runRepairItem();
runRepairItem();
$t->check(
    'two more cycles with the source still not verified: still one nosource row (written once, not every cycle)',
    1 === count(auditOfType('image.repair.nosource'))
        && [] === auditOfType('image.repair.started')
);
\FOGTest\DeployPolicy::$verified = ['7|1' => true];
runRepairItem();
\FOGTest\DeployPolicy::$verified = [];
runRepairItem();
$t->check(
    'the source verifies and later is not verified again: the clock starts over, no second row yet',
    1 === count(auditOfType('image.repair.nosource'))
);
\FOGTest\Svc::ageAuditMemo(3600);
runRepairItem();
$t->check(
    '...and one full interval later it is a new condition: a second row',
    2 === count(auditOfType('image.repair.nosource'))
);

// A Failed source (#2474's guard) writes the row too, with either setting.
foreach ([false, true] as $on) {
    repairReset($on);
    \FOGTest\ImageVerificationManager::$failed = ['7|1' => 3];
    runRepairItem();
    runRepairItem();
    $none = auditOfType('image.repair.nosource');
    $t->check(
        'a Failed source, setting ' . ($on ? 'on' : 'off') . ': one nosource row over two cycles, saying it failed verification',
        1 === count($none) && false !== strpos($none[0]['text'], 'failed verification')
    );
}

// ---------------------------------------------------------------------------
// A snapin is never guarded, with the setting on.
// ---------------------------------------------------------------------------
repairReset(false);
list($snapStarted, $snapOut, $snapFtp) = runRepairItem('Snapin');
repairReset(true);
\FOGTest\DeployPolicy::$verified = [];
\FOGTest\ImageIntegrity::$capturing = [7 => true];
\FOGTest\ImageIntegrity::$deploying = ['7|2' => true];
\FOGTest\ImageVerificationManager::$attempts = ['7|2' => 9];
list($started, $out, $ftp) = runRepairItem('Snapin');
$t->check(
    'a snapin with the setting on: the transcript is the one with the setting off, and nothing is marked',
    $snapOut === $out && $snapStarted === $started && $snapFtp->deleted === $ftp->deleted
        && [] === preg_grep('/not verified|capture is queued|deploy of this image/', $out)
        && [] === \FOGTest\ImageVerificationManager::$repairing
);
$t->check(
    'a snapin writes no audit row, whatever the answers',
    [] === auditAllRows()
);

$t->finish();
