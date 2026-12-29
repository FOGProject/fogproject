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
 *    generation, and markDue() never.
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
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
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
}

/**
 * Runs the real method for the item.
 *
 * @param string $type Image or Snapin.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runRepairItem($type = 'Image')
{
    global $mdir, $t2dir, $t3dir;
    $mk = function ($id, $master, $ftp) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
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
    $svc = new \FOGTest\Svc();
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
list($pendStarted) = runRepairItem();
$t->check(
    'at the cap with the last attempt still Pending: no image.repair.failed row yet, and no transfer to target 2',
    [] === auditOfType('image.repair.failed')
        && [] === preg_grep('/10\.0\.0\.2/', array_map('json_encode', $pendStarted))
);
\FOGTest\ImageVerificationManager::$rows = [];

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
