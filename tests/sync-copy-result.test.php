<?php
/**
 * The sync log and the sync state say how a copy ended (#4453).
 *
 * The replication service wrote "Sync finished" for every copy that ended,
 * also for one that failed, and the state stayed "copying" until the next
 * pass. Now cleanupProcList() logs one of three texts, and writes the state
 * of the newest copy of a sync item or a snapin: failed for a copy that did
 * not end with exit code 0, else copying with a message. Only a comparison
 * writes insync.
 *
 * The first part runs the REAL replicateItems(), _transferRunning() and
 * cleanupProcList(), lifted by tests/lib/replicate-items-harness.php. Each
 * copy is a real short-lived child in the place of lftp. The harness has an
 * empty killTasking(), so the second part runs the real one, on a subclass of
 * the real FOGService.
 *
 * Before PHP 8.3, proc_get_status() gives the exit code once and then -1. The
 * double of getProcStatus() does the same on every PHP.
 *
 * Usage: php tests/sync-copy-result.test.php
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

if (!function_exists('proc_open') || !function_exists('posix_kill')
    || !defined('SIGTERM') || !defined('SIGKILL') || !is_dir('/proc/self')
) {
    fwrite(STDERR, "SKIP: proc_open, ext-posix, ext-pcntl or /proc unavailable\n");
    exit(0);
}

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('sync-copy-result');

/**
 * Answers ftp:// for the compare: every file of the target is $data.
 */
class CopyResultFtp
{
    /** @var string The content of the target's file. */
    public static $data = '';
    /** @var resource|null Set by PHP when the wrapper is used with a context. */
    public $context;
    /** @var int The read position. */
    private $_pos = 0;

    /**
     * Opens the file.
     *
     * @return bool
     */
    public function stream_open()
    {
        return true;
    }

    /**
     * Reads a chunk.
     *
     * @param int $n The chunk size.
     *
     * @return string
     */
    public function stream_read($n)
    {
        $chunk = (string)substr(self::$data, $this->_pos, $n);
        $this->_pos += strlen($chunk);
        return $chunk;
    }

    /**
     * Whether the read is at the end.
     *
     * @return bool
     */
    public function stream_eof()
    {
        return $this->_pos >= strlen(self::$data);
    }

    /**
     * The stat of the open file.
     *
     * @return array
     */
    public function stream_stat()
    {
        return ['mode' => 0100644, 'size' => strlen(self::$data)];
    }
}
stream_wrapper_unregister('ftp');
stream_wrapper_register('ftp', 'CopyResultFtp');

/**
 * Real children, with an exit code that is read once.
 */
trait RealChildren
{
    /** @var array The processes whose exit code was read, by resource id. */
    private $_spent = [];

    /**
     * Starts a shell script at a place in the process table.
     *
     * @param string $script The script.
     * @param string $type   The item type.
     * @param string $key    The item's key.
     * @param int    $i      The index.
     *
     * @return void
     */
    public function child($script, $type, $key, $i)
    {
        $this->procRef[$type][$key][$i] = proc_open(
            ['sh', '-c', $script],
            [0 => ['pipe', 'r'], 2 => ['file', '/dev/null', 'a']],
            $pipes
        );
        $this->procPipes[$type][$key][$i] = $pipes;
    }

    /**
     * The status, as PHP before 8.3 gives it.
     *
     * @param resource $procRef The process.
     *
     * @return array|bool
     */
    public function getProcStatus($procRef)
    {
        if (!is_resource($procRef)) {
            return false;
        }
        $status = proc_get_status($procRef);
        if (!$status['running']) {
            if (isset($this->_spent[(int)$procRef])) {
                $status['exitcode'] = -1;
                $status['signaled'] = false;
            }
            $this->_spent[(int)$procRef] = true;
        }
        return $status;
    }
}

// The FTP side: every target holds the files in $has, name => size.
ReplicateItemsHarness::load(
    <<<'PHP'
    public $_link;
    public static $has = [];
    private $_cwd = '';
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { return self::$has[basename($p)] ?? 0; }
    public function delete($p) { }
    public function chdirStub($p) { $this->_cwd = $p; return true; }
    public function pwdStub() { return $this->_cwd; }
    public function rawlist($arg) {
        $path = 0 === strpos($arg, '-a ') ? substr($arg, 3) : $arg;
        $dir = 'drwxr-xr-x    1 0        0            4096 Dec 02 12:00 ';
        $lines = [$dir . '.', $dir . '..'];
        if ('/images' === $path) {
            return array_merge($lines, [$dir . 'item']);
        }
        foreach (self::$has as $name => $size) {
            $lines[] = sprintf('-rw-r--r--    1 0        0        %8d Dec 02 12:00 %s', $size, $name);
        }
        return $lines;
    }
PHP
    ,
    true
);

// The lifted service, whose lftp is the shell script $script.
eval(<<<'PHP'
class CopyResultSvc extends \FOGTest\Svc
{
    use RealChildren;
    public $script = 'exit 0';
    public function startTasking($cmd, $log, $i, $t, $n, $runAs = null, $stdin = null)
    {
        $this->child($this->script, $t, $n, $i);
        return true;
    }
}
PHP
);

$body = "#!/bin/bash\n";
CopyResultFtp::$data = $body;
// tempnam() gives a unique name. The folder takes the place of its file.
$work = (string)tempnam(sys_get_temp_dir(), 'fog-scr-');
if ('' === $work || !unlink($work) || !mkdir($work . '/item', 0777, true)) {
    fwrite(STDERR, "cannot create a work folder\n");
    exit(1);
}
file_put_contents($work . '/item/file', $body);
register_shutdown_function(function () use ($work) {
    @unlink($work . '/item/file');
    @unlink($work . '/log');
    @rmdir($work . '/item');
    @rmdir($work);
});

/**
 * One pass of the real replicateItems(): item 3 from node 1 to node 5.
 *
 * @param CopyResultSvc $svc  The service.
 * @param string        $type SyncPath, Snapin or Image.
 * @param bool          $has  Does the target hold the file?
 *
 * @return void
 */
function copyPass($svc, $type, $has)
{
    global $work, $body;
    foreach ([1, 5] as $id) {
        \FOGTest\Route::$nodes[$id] = (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => 1 === $id, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => 1 === $id ? $work : '/images',
            'snapinpath' => 1 === $id ? $work . '/item' : '/snaps'
        ];
    }
    \FOGTest\Ftp::$has = $has ? ['file' => strlen($body)] : [];
    \FOGTest\Svc::$FOGFTP = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    $item = new \FOGTest\Item(
        $type,
        ['id' => 3, 'name' => 'Item', 'path' => 'item', 'file' => 'file', 'storagegroups' => [1]]
    );
    // Silenced as in tests/replicate-items-sync-state.test.php.
    @$svc->replicateItems(1, 1, $item, false, false);
}

/**
 * Repeats a step until it answers true, for 20 seconds at most.
 *
 * @param callable $step The step.
 *
 * @return bool false when it never did
 */
function copyUntil(callable $step)
{
    $end = microtime(true) + 20;
    do {
        if ($step()) {
            return true;
        }
        usleep(20000);
    } while (microtime(true) < $end);
    return false;
}

/**
 * Housekeeping until every child is reaped, as waitUntilDue() runs it.
 *
 * @param object $svc The service.
 *
 * @return bool false when a child is still there at the time limit
 */
function copyReap($svc)
{
    return copyUntil(function () use ($svc) {
        $svc->cleanupProcList();
        return !$svc->procRef;
    });
}

/**
 * The log lines about the end of a copy.
 *
 * @param array $out The log.
 *
 * @return array The lines, with the number of the resource as #N.
 */
function copyEnds(array $out)
{
    return array_values(
        preg_replace(
            '/#\d+$/',
            '#N',
            preg_grep('/^ \| (Copy (finished|failed|ended)|Sync finished)/', $out)
        )
    );
}

/**
 * Starts a copy of an item with the real pass, and empties the log.
 *
 * @param string $script What the copy runs.
 * @param string $type   SyncPath, Snapin or Image.
 *
 * @return CopyResultSvc
 */
function startCopy($script, $type = 'SyncPath')
{
    $svc = new CopyResultSvc();
    $svc->script = $script;
    \FOGTest\SyncStateManager::$rows = [];
    copyPass($svc, $type, false);
    \FOGTest\Svc::$out = [];
    \FOGTest\SyncStateManager::$calls = [];
    return $svc;
}

$finished = ' | Copy finished, the next check compares the files - Resource id #N';
$failed7 = ' | Copy failed with exit code 7 - Resource id #N';
$noResult = ' | Copy ended without a result - Resource id #N';
$compares = 'The copy ended. The next check compares the files.';
$t = new FogChecks();

// ---------------------------------------------------------------------------
// Housekeeping sees the end.
// ---------------------------------------------------------------------------
foreach ([
    'exit 0' => [$finished, 'copying', $compares],
    'exit 7' => [$failed7, 'failed', 'Copy failed with exit code 7'],
    'kill -TERM $$' => [$noResult, 'failed', 'Copy ended without a result']
] as $script => list($line, $state, $message)) {
    foreach (['SyncPath' => 'syncpath', 'Snapin' => 'snapin'] as $type => $kind) {
        $svc = startCopy($script, $type);
        $before = \FOGTest\SyncStateManager::$rows["$kind|3|5"] ?? null;
        $done = copyReap($svc);
        $svc->cleanupProcList();
        $t->check(
            "$type, '$script': the row was copying with no message",
            ['copying', ''] === $before
        );
        $t->check(
            "$type, '$script': one line in the log says how the copy ended",
            $done && [$line] === copyEnds(\FOGTest\Svc::$out)
        );
        $t->check(
            "$type, '$script': one write, and the row is $state",
            [[$kind, 3, 5, $state, $message]] === \FOGTest\SyncStateManager::$calls
        );
    }
}

// An image has no row. Its result goes to $imageCopies.
$svc = startCopy('exit 7', 'Image');
$t->check(
    "Image, 'exit 7': the line, no write, and the exit code is in \$imageCopies",
    copyReap($svc)
        && [$failed7] === copyEnds(\FOGTest\Svc::$out)
        && [] === \FOGTest\SyncStateManager::$rows
        && [] === \FOGTest\SyncStateManager::$calls
        && ['3|5' => 7] === \FOGTest\Svc::$imageCopies
);

// The signaled flag decides, also beside an exit code. A real child has none.
$svc = new \FOGTest\Svc();
$svc->procRef = ['node' => ['SyncPath:Item' => [0 => 'tag']]];
\FOGTest\Svc::$exits = ['tag' => ['signaled' => true, 'exitcode' => 0]];
\FOGTest\Svc::$out = [];
$svc->cleanupProcList();
$t->check(
    'the signaled flag with exit code 0 is no finished copy',
    [' | Copy ended without a result - tag'] === \FOGTest\Svc::$out
);

// ---------------------------------------------------------------------------
// The guard of the next pass sees the end first, and the pass compares.
// ---------------------------------------------------------------------------
foreach (['exit 0' => $finished, 'exit 7' => $failed7] as $script => $line) {
    $svc = startCopy($script);
    // A pass that still finds the child running records running.
    $seen = copyUntil(function () use ($svc) {
        copyPass($svc, 'SyncPath', true);
        return 'running' !== \FOGTest\SyncStateManager::$rows['syncpath|3|5'][0];
    });
    // The guard looks again, and gets no exit code any more.
    copyPass($svc, 'SyncPath', true);
    $before = copyEnds(\FOGTest\Svc::$out);
    $calls = \FOGTest\SyncStateManager::$calls;
    $done = copyReap($svc);
    $t->check(
        "the pass sees the end of '$script' first: the comparison writes insync, and it stays",
        $seen && $done
            && ['insync', ''] === \FOGTest\SyncStateManager::$rows['syncpath|3|5']
            && $calls === \FOGTest\SyncStateManager::$calls
    );
    $t->check(
        "the pass sees the end of '$script' first: housekeeping logs the real exit code, once",
        [] === $before && [$line] === copyEnds(\FOGTest\Svc::$out)
    );
}

// ---------------------------------------------------------------------------
// A write that throws.
// ---------------------------------------------------------------------------
$svc = startCopy('exit 7');
\FOGTest\SyncStateManager::$fail = true;
$done = copyReap($svc);
\FOGTest\SyncStateManager::$fail = false;
$t->check(
    'a write that throws is logged once, and housekeeping goes on',
    $done
        && [' * Could not record the sync state of node 5: state table is gone']
            === array_values(preg_grep('/Could not record/', \FOGTest\Svc::$out))
);

// ---------------------------------------------------------------------------
// The real killTasking(), on FOGService itself.
// ---------------------------------------------------------------------------
/**
 * What the double of SyncStateManager got, and what it answers.
 */
class CopyResultWrites
{
    /** @var array Each record() call. */
    public static $calls = [];
    /** @var int|false The answer. */
    public static $answer = 1;
}
eval(<<<'PHP'
namespace FOG\Managers;
class SyncStateManager
{
    public function record(...$row)
    {
        \CopyResultWrites::$calls[] = $row;
        return \CopyResultWrites::$answer;
    }
}
PHP
);

/**
 * Concrete handle on the abstract service.
 */
class CopyResultService extends \FOG\Service\FOGService
{
    use RealChildren;

    /** @var string The log file. */
    public static $log = '';

    /**
     * The lines of the log, without the time.
     *
     * @return array
     */
    public static function lines()
    {
        return (array)preg_replace(
            '/^\[[^]]*\] /',
            '',
            (array)file(self::$log, FILE_IGNORE_NEW_LINES)
        );
    }
}
CopyResultService::$log = $work . '/log';

// The log reads its size limit from the settings.
FogTestHarness::fakeDb();
$copies = new \ReflectionProperty(\FOG\Service\FOGService::class, '_syncCopies');
$kept = new \ReflectionProperty(\FOG\Service\FOGService::class, '_endStatuses');
$guard = new \ReflectionMethod(\FOG\Service\FOGService::class, '_transferRunning');
// Needed before PHP 8.1, and deprecated in PHP 8.5.
if (PHP_VERSION_ID < 80100) {
    $copies->setAccessible(true);
    $kept->setAccessible(true);
    $guard->setAccessible(true);
}
$key = 'SyncPath:Item';

/**
 * A service with an empty log that runs one script at place 0 of the item.
 *
 * @param string $script  The script.
 * @param array  $entries The copies that the service remembers.
 *
 * @return CopyResultService
 */
function serviceWith($script, array $entries)
{
    global $copies, $key;
    $svc = (new \ReflectionClass('CopyResultService'))->newInstanceWithoutConstructor();
    $svc->child($script, 'node', $key, 0);
    $copies->setValue(null, $entries);
    file_put_contents(CopyResultService::$log, '');
    CopyResultWrites::$calls = [];
    return $svc;
}

// A copy that runs, and then FOG stops it.
$svc = serviceWith(
    'exec sleep 30',
    ['syncpath|3|5' => ['node', $key, 0], 'syncpath|3|6' => ['node', $key, 1]]
);
$svc->cleanupProcList();
$t->check(
    'a child that still runs: no line, no write, and the copy stays known',
    [] === CopyResultService::lines()
        && [] === CopyResultWrites::$calls
        && isset($svc->procRef['node'][$key][0], $copies->getValue()['syncpath|3|5'])
);
$gone = $svc->killTasking(0, 'node', $key);
$t->check(
    'a copy that killTasking() stops leaves no entry, and the copy to another node stays',
    $gone && ['syncpath|3|6' => ['node', $key, 1]] === $copies->getValue()
);
$svc->cleanupProcList();
$t->check(
    'and it writes no state and no line',
    [] === CopyResultService::lines() && [] === CopyResultWrites::$calls
);

// The guard sees exit code 7, FOG clears the place, and a new copy starts.
$svc = serviceWith('exit 7', ['syncpath|3|5' => ['node', $key, 0]]);
$seen = copyUntil(function () use ($guard, $svc, $key) {
    return null === $guard->invoke($svc, 'node', $key, 0);
});
$t->check(
    'the guard that sees the end keeps the status, forgets the copy, and writes no state',
    $seen
        && [7] === array_column($kept->getValue($svc), 'exitcode')
        && [] === $copies->getValue()
        && [] === CopyResultWrites::$calls
);
$svc->killTasking(0, 'node', $key);
$svc->child('exit 0', 'node', $key, 0);
$copies->setValue(null, ['syncpath|3|5' => ['node', $key, 0]]);
$t->check(
    'the new copy at the same place gets its own result, not the one of the old copy',
    copyReap($svc)
        && [$finished] === copyEnds(CopyResultService::lines())
        && [['syncpath', 3, 5, 'copying', $compares]] === CopyResultWrites::$calls
);

// Housekeeping reaps a place whose status the guard kept.
$svc = serviceWith('exit 7', []);
copyUntil(function () use ($guard, $svc, $key) {
    return null === $guard->invoke($svc, 'node', $key, 0);
});
$t->check(
    'housekeeping logs the kept exit code, and removes it',
    copyReap($svc)
        && [$failed7] === copyEnds(CopyResultService::lines())
        && [] === $kept->getValue($svc)
);

// The list of nodes changed: the newest copy to node 5 is at another place.
$svc = serviceWith('exit 7', ['syncpath|3|5' => ['node', $key, 1]]);
$t->check(
    'a process that is not the newest copy of its key writes no state',
    copyReap($svc)
        && [$failed7] === copyEnds(CopyResultService::lines())
        && [] === CopyResultWrites::$calls
        && ['syncpath|3|5' => ['node', $key, 1]] === $copies->getValue()
);

// record() answers false when the write failed, and 0 on a storage node.
foreach ([
    'false' => [false, [' * Could not record the sync state of node 5: the database refused the write']],
    'zero' => [0, []]
] as $label => list($answer, $lines)) {
    CopyResultWrites::$answer = $answer;
    $svc = serviceWith('exit 7', ['syncpath|3|5' => ['node', $key, 0]]);
    $t->check(
        "a write that answers $label is " . ($lines ? 'logged' : 'normal, and not logged'),
        copyReap($svc)
            && 1 === count(CopyResultWrites::$calls)
            && $lines === array_values(preg_grep('/Could not record/', CopyResultService::lines()))
    );
}

$t->finish();
