<?php
/**
 * replicateItems() records what it decided for each sync item and snapin on
 * each target node (schema step 533, the Storage Sync overview).
 *
 * The overview reads the syncStates rows, so every outcome of a pass for a
 * (sync item or snapin, target node) pair must leave one row with the right
 * state:
 *  - insync     only at "All files synced for this item";
 *  - copying    only after "Started sync for" (lftp starts in the background
 *               and the pass does not wait for it);
 *  - running    the node's transfer is still going;
 *  - offline    the node does not answer;
 *  - failed     FTP login rejected, cannot connect, "File or path cannot be
 *               reached", and the three lftp start failures;
 *  - refused    a rule refuses the node, or the item for every node (the run
 *               as the storage account, rule A and D on the master), and the
 *               late symlink check, which names no node in its log line but
 *               refuses the current node only;
 *  - pending    the sizes match and the full hash is not known yet.
 * "There are no members to sync to" has no target and writes no row. The image
 * pass writes none either: images keep imageVerifications. A write that fails
 * is logged and never ends the pass, and nothing the pass copies, deletes or
 * refuses changes.
 *
 * This runs the REAL replicateItems(), lifted by
 * tests/lib/replicate-items-harness.php. Only the outside world is stubbed:
 * the FTP connection (a stream wrapper answers ftp:// for the file compare),
 * the HTTP probes, the route lookups, the lftp launch and SyncStateManager.
 * The SQL of the manager runs in tests/sync-state-manager.test.php.
 *
 * Usage: php tests/replicate-items-sync-state.test.php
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

FogTestHarness::boot('replicate-items-sync-state');

/**
 * Answers ftp:// for the compare: the files of each target node by host and
 * path. hash_file() on an ftp:// URL reads from here.
 */
class StateFtpWrap
{
    /** @var array host => [absolute path => content] */
    public static $files = [];
    /** @var resource|null Set by PHP when the wrapper is used with a context. */
    public $context;
    /** @var string The content being read. */
    private $_data = '';
    /** @var int The read position. */
    private $_pos = 0;

    /**
     * Looks a URL up in $files.
     *
     * @param string $url The ftp:// URL.
     *
     * @return string|null The content, or null when there is no such file.
     */
    private static function _find($url)
    {
        $p = parse_url($url);
        return self::$files[$p['host'] ?? ''][$p['path'] ?? ''] ?? null;
    }

    /**
     * Opens a file for hash_file().
     *
     * @param string $url    The URL.
     * @param string $mode   Unused.
     * @param int    $opts   Unused.
     * @param string $opened Unused.
     *
     * @return bool
     */
    public function stream_open($url, $mode, $opts, &$opened)
    {
        $data = self::_find($url);
        if (null === $data) {
            return false;
        }
        $this->_data = $data;
        $this->_pos = 0;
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
        $chunk = substr($this->_data, $this->_pos, $n);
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
        return $this->_pos >= strlen($this->_data);
    }

    /**
     * The stat of the open file.
     *
     * @return array
     */
    public function stream_stat()
    {
        return ['mode' => 0100644, 'size' => strlen($this->_data)];
    }
}
stream_wrapper_unregister('ftp');
stream_wrapper_register('ftp', 'StateFtpWrap');

ReplicateItemsHarness::load(
    <<<'PHP'
    public $trees = [];
    public $real = [];
    // host => 'login' or 'net': connect() fails, and lastFailure() says why.
    public $down = [];
    public $connected = [];
    public $_link;
    public $cwd = '';
    public function connect() {
        $this->_link = $this;
        $this->connected[] = $this->host;
        return !isset($this->down[$this->host]);
    }
    public function lastFailure() { return $this->down[$this->host] ?? ''; }
    public function size($p) { return strlen(\StateFtpWrap::$files[$this->host][$p] ?? ''); }
    public function delete($p) { }
    public function chdirStub($p) {
        $r = $this->real[$this->host][$p] ?? $p;
        if (false === $r) { return false; }
        $this->cwd = $r;
        return true;
    }
    public function pwdStub() { return $this->cwd; }
    public $onList = null;
    public function rawlist($arg) {
        if ($this->onList) { ($this->onList)($arg); }
        $path = 0 === strpos($arg, '-a ') ? substr($arg, 3) : $arg;
        $entries = $this->trees[$this->host][$path] ?? [];
        array_unshift($entries, ['.', 'd', 4096], ['..', 'd', 4096]);
        $perms = ['-' => '-rw-r--r--', 'd' => 'drwxr-xr-x', 'l' => 'lrwxrwxrwx'];
        $lines = [];
        foreach ($entries as $e) {
            $shown = 'l' === $e[1] ? $e[0] . ' -> /etc' : $e[0];
            $lines[] = sprintf('%s    1 0        0        %8d Dec 02 12:00 %s', $perms[$e[1]], $e[2], $shown);
        }
        return $lines;
    }
PHP
    ,
    // Real _transferRunning(): a second pass on the same object finds the
    // first pass's lftp still running.
    true
);

// The master side, in the system temp directory: a sync item folder, a
// snapin folder, an image folder, and the folders of the refusal cases.
$work = sys_get_temp_dir() . '/fog-risst-' . getmypid();
$mftp = $work . '/m/ftp';
$msn = $work . '/m/snap';
foreach ([
    $mftp . '/postdownloadscripts',
    $mftp . '/bigitem',
    $mftp . '/img',
    $msn,
    $work . '/outside',
] as $d) {
    if (!is_dir($d) && !mkdir($d, 0777, true)) {
        fwrite(STDERR, "cannot create $d\n");
        exit(1);
    }
}
$body = "#!/bin/bash\n";
$snapBody = "snapin\n";
// Above the 10 MiB the partial hash covers. The target node has not stored
// its full hash yet, so the compare cannot say the file is equal.
$bigSize = 10485760 + 16;
file_put_contents($mftp . '/postdownloadscripts/fog.postdownload', $body);
file_put_contents($mftp . '/bigitem/big.bin', str_repeat('a', $bigSize));
file_put_contents($mftp . '/img/disk.img', 'image');
file_put_contents($msn . '/fog.snap', $snapBody);
file_put_contents($work . '/outside/secret', 'x');
symlink($work . '/outside', $mftp . '/linked');
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        if ($entry->isLink() || $entry->isFile()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($work);
});

/**
 * Swap the master's postdownloadscripts for a symlink, in another process, as
 * the storage account would: PHP's own rename() clears the realpath cache.
 *
 * @return void
 */
function swapToSymlink()
{
    global $mftp, $work;
    shell_exec(
        'mv ' . escapeshellarg($mftp . '/postdownloadscripts')
        . ' ' . escapeshellarg($mftp . '/postdownloadscripts.bak')
        . ' && ln -s ' . escapeshellarg($work . '/outside')
        . ' ' . escapeshellarg($mftp . '/postdownloadscripts')
    );
}

/**
 * Undo swapToSymlink(), only if the swap happened.
 *
 * @return void
 */
function restoreSwap()
{
    global $mftp;
    if (is_link($mftp . '/postdownloadscripts')) {
        unlink($mftp . '/postdownloadscripts');
        rename(
            $mftp . '/postdownloadscripts.bak',
            $mftp . '/postdownloadscripts'
        );
    }
}

/**
 * Puts one file on a target node, for the listing, the probes and the compare.
 *
 * @param array  $trees   The trees by host, changed in place.
 * @param string $host    The node's address.
 * @param string $base    The storage path, /images or /snaps.
 * @param string $dir     The item folder under the base, '' for a snapin.
 * @param string $name    The file.
 * @param mixed  $content The bytes, or null for a node without the file.
 *
 * @return void
 */
function putRemote(array &$trees, $host, $base, $dir, $name, $content)
{
    $folder = '' === $dir ? $base : "$base/$dir";
    if ('' !== $dir) {
        $trees[$host][$base] = [[$dir, 'd', 4096]];
    }
    $trees[$host][$folder] = null === $content
        ? []
        : [[$name, '-', strlen($content)]];
    if (null !== $content) {
        \StateFtpWrap::$files[$host]["$folder/$name"] = $content;
    }
}

/**
 * The recorded rows of the last run, node id => [state, message].
 *
 * @param string $kind The ssKind.
 * @param int    $item The item id.
 *
 * @return array
 */
function rows($kind, $item)
{
    $out = [];
    foreach (\FOGTest\SyncStateManager::$rows as $key => $row) {
        $p = explode('|', $key);
        if ($p[0] === $kind && (int)$p[1] === $item) {
            $out[(int)$p[2]] = $row;
        }
    }
    ksort($out);
    return $out;
}

/**
 * The state of each node, node id => state.
 *
 * @param string $kind The ssKind.
 * @param int    $item The item id.
 *
 * @return array
 */
function states($kind, $item)
{
    return array_map(function ($row) {
        return $row[0];
    }, rows($kind, $item));
}

/**
 * Runs the real method for one item, with one master and two targets.
 *
 * @param string $type    SyncPath, Snapin or Image.
 * @param array  $fields  The item's fields.
 * @param array  $trees   The target trees by host.
 * @param array  $opt     online: node id => false to take it offline;
 *                        down: host => login|net; passes: how many passes on
 *                        one object; onList: callable($host, $arg); alone: a
 *                        group of one node; startFail: a START_FAILED_* value
 *                        that makes startTasking() refuse.
 *
 * @return array [log lines, the service object, the FTP stub]
 */
function syncRun($type, array $fields, array $trees = [], array $opt = [])
{
    global $mftp, $msn;
    $mk = function ($id, $master) use ($mftp, $msn, $opt) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => $opt['online'][$id] ?? true,
            'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $master ? $mftp : '/images',
            'snapinpath' => $master ? $msn : '/snaps'
        ];
    };
    \FOGTest\Route::$nodes = [1 => $mk(1, true)];
    if (empty($opt['alone'])) {
        \FOGTest\Route::$nodes[2] = $mk(2, false);
        \FOGTest\Route::$nodes[3] = $mk(3, false);
    }
    $ftp = new \FOGTest\Ftp();
    $ftp->trees = $trees;
    $ftp->down = $opt['down'] ?? [];
    if (isset($opt['onList'])) {
        $cb = $opt['onList'];
        $ftp->onList = function ($arg) use ($ftp, $cb) {
            $cb($ftp->host, $arg);
        };
    }
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    \FOGTest\SyncStateManager::$calls = [];
    \FOGTest\SyncStateManager::$rows = [];
    $svc = new \FOGTest\Svc();
    if (isset($opt['startFail'])) {
        $svc->startReturn = false;
        $svc->startReason = $opt['startFail'];
    }
    $item = new \FOGTest\Item($type, $fields);
    for ($pass = 0; $pass < ($opt['passes'] ?? 1); $pass++) {
        try {
            @$svc->replicateItems(1, 1, $item, false, false);
        } catch (\Throwable $e) {
            \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
        }
    }
    return [\FOGTest\Svc::$out, $svc, $ftp];
}

$sync = ['id' => 7, 'name' => 'Item', 'path' => 'postdownloadscripts', 'storagegroups' => [1]];
$snap = ['id' => 3, 'name' => 'App', 'file' => 'fog.snap', 'storagegroups' => [1]];
$t = new FogChecks();

// ---------------------------------------------------------------------------
// A sync item: node2 holds the same file, node3 holds none.
// ---------------------------------------------------------------------------
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'postdownloadscripts', 'fog.postdownload', $body);
putRemote($trees, '10.0.0.3', '/images', 'postdownloadscripts', 'fog.postdownload', null);
list($out, $svc) = syncRun('SyncPath', $sync, $trees);
$t->check(
    'sync item: all files synced on node2 is insync, the copy started on node3 is copying',
    [2 => 'insync', 3 => 'copying'] === states('syncpath', 7)
);
$t->check(
    'sync item: one decision for each pair, and lftp started for node3 only',
    2 === count(\FOGTest\SyncStateManager::$calls)
        && 1 === count($svc->started)
        && 1 === count(preg_grep('/All files synced for this item/', $out))
        && 1 === count(preg_grep('/Started sync for/', $out))
);
$t->check(
    'sync item: the rows carry the kind syncpath and the item id, with no message for insync and copying',
    [['syncpath', 7, 2, 'insync', ''], ['syncpath', 7, 3, 'copying', '']]
        === \FOGTest\SyncStateManager::$calls
);

// A node that has the file with other bytes of the same size is a mismatch:
// deleted, copied again, so copying and never insync.
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'postdownloadscripts', 'fog.postdownload', '#!/bin/bash!');
putRemote($trees, '10.0.0.3', '/images', 'postdownloadscripts', 'fog.postdownload', $body);
list($out) = syncRun('SyncPath', $sync, $trees);
$t->check(
    'sync item: a same-size file with other bytes is copying, an equal file is insync',
    [2 => 'copying', 3 => 'insync'] === states('syncpath', 7)
        && 1 === count(preg_grep('/File hash mismatch/', $out))
);

// ---------------------------------------------------------------------------
// Pending: the sizes match, and the target node has no full hash row yet.
// ---------------------------------------------------------------------------
\StateFtpWrap::$files = [];
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'bigitem', 'big.bin', str_repeat('a', $bigSize));
putRemote($trees, '10.0.0.3', '/images', 'bigitem', 'big.bin', str_repeat('b', $bigSize));
list($out, $svc) = syncRun(
    'SyncPath',
    ['id' => 8, 'name' => 'Big', 'path' => 'bigitem', 'storagegroups' => [1]],
    $trees
);
$pending = rows('syncpath', 8);
$t->check(
    'a file above 10 MiB with no full hash is pending on both nodes, with the unconfirmed line as the message',
    [2 => 'pending', 3 => 'pending'] === states('syncpath', 8)
        && 1 === count(preg_grep('/ \| Big: 1 file not yet confirmed by a full hash on node2$/', $out))
        && '1 file not yet confirmed by a full hash on node2' === $pending[2][1]
        && [] === $svc->started
        && [] === preg_grep('/All files synced/', $out)
);
\StateFtpWrap::$files = [];

// ---------------------------------------------------------------------------
// Offline, running, failed.
// ---------------------------------------------------------------------------
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'postdownloadscripts', 'fog.postdownload', null);
putRemote($trees, '10.0.0.3', '/images', 'postdownloadscripts', 'fog.postdownload', null);
list($out, $svc) = syncRun('SyncPath', $sync, $trees, ['online' => [2 => false]]);
$t->check(
    'offline: the node that does not answer is offline with the log text, the other node copies',
    [2 => 'offline', 3 => 'copying'] === states('syncpath', 7)
        && 'server does not appear to be online' === rows('syncpath', 7)[2][1]
        && 1 === count($svc->started)
);

list($out, $svc) = syncRun('SyncPath', $sync, $trees, ['passes' => 2]);
$t->check(
    'running: the second pass finds the transfer of each node still going',
    [2 => 'running', 3 => 'running'] === states('syncpath', 7)
        && 2 === count($svc->started)
        && 2 === count(preg_grep('/Replication already running with PID/', $out))
        && '' === rows('syncpath', 7)[2][1]
);

list($out, $svc, $ftp) = syncRun('SyncPath', $sync, $trees, ['down' => ['10.0.0.2' => 'login', '10.0.0.3' => 'net']]);
$rows = rows('syncpath', 7);
$t->check(
    'failed: a rejected FTP login and a failed connection each fail their node, with the log text',
    [2 => 'failed', 3 => 'failed'] === states('syncpath', 7)
        && 'FTP login rejected by node2' === $rows[2][1]
        && 'Cannot connect to node3' === $rows[3][1]
        && [] === $svc->started
);

list($out, $svc) = syncRun('SyncPath', ['id' => 7, 'name' => 'Item', 'path' => 'nosuchfolder', 'storagegroups' => [1]], $trees);
$t->check(
    'failed: a path the master cannot reach fails every target node',
    [2 => 'failed', 3 => 'failed'] === states('syncpath', 7)
        && 'File or path cannot be reached' === rows('syncpath', 7)[3][1]
        && [] === $svc->started
);

foreach ([
    'lftp could not be started.' => \FOGTest\Svc::START_FAILED_LAUNCH,
    'lftp did not accept its commands.' => \FOGTest\Svc::START_FAILED_STDIN,
    'cannot give the transfer log to the storage account.' => \FOGTest\Svc::START_FAILED_LOG,
] as $text => $why) {
    list($out) = syncRun('SyncPath', $sync, $trees, ['startFail' => $why]);
    $rows = rows('syncpath', 7);
    $t->check(
        "failed: lftp refused to start ($text) fails the node with that text, and it is never copying",
        [2 => 'failed', 3 => 'failed'] === states('syncpath', 7)
            && 'Not syncing SyncPath Item to node2: ' . $text === $rows[2][1]
            && [] === preg_grep('/Started sync for/', $out)
    );
}

// ---------------------------------------------------------------------------
// Refused.
// ---------------------------------------------------------------------------
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'postdownloadscripts', 'fog.postdownload', null);
putRemote($trees, '10.0.0.3', '/images', 'postdownloadscripts', 'fog.postdownload', null);
$trees['10.0.0.2']['/images'] = [['postdownloadscripts', 'l', 7]];
list($out, $svc) = syncRun('SyncPath', $sync, $trees);
$t->check(
    'refused: a symlink on one target refuses that node, with the reason as the message, and the other copies',
    [2 => 'refused', 3 => 'copying'] === states('syncpath', 7)
        && 'A folder in the path postdownloadscripts, or something below it, is a symlink.' === rows('syncpath', 7)[2][1]
);

list($out, $svc) = syncRun('SyncPath', ['id' => 7, 'name' => 'Item', 'path' => 'linked', 'storagegroups' => [1]], $trees);
$t->check(
    'refused: a refusal on the master (no node in the log line) refuses the item for every target node',
    [2 => 'refused', 3 => 'refused'] === states('syncpath', 7)
        && 'A folder in the path linked is a symlink.' === rows('syncpath', 7)[3][1]
        && [] === $svc->started
);

\FOGTest\Svc::$account = null;
list($out, $svc) = syncRun('SyncPath', $sync, $trees);
\FOGTest\Svc::$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fakeacct', 'dir' => '/home/fakeacct'];
$t->check(
    'refused: no storage account refuses the item for every target node, before any copy',
    [2 => 'refused', 3 => 'refused'] === states('syncpath', 7)
        && false !== strpos(rows('syncpath', 7)[2][1], 'cannot run as the storage account')
        && [] === $svc->started
);

// The late symlink check names no node in its log line, and records the node
// it refuses only: node2 had started its copy when the folder was swapped.
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'postdownloadscripts', 'fog.postdownload', null);
putRemote($trees, '10.0.0.3', '/images', 'postdownloadscripts', 'fog.postdownload', null);
$swapped = false;
list($out, $svc) = syncRun('SyncPath', $sync, $trees, [
    'onList' => function ($host) use (&$swapped) {
        if (!$swapped && '10.0.0.3' === $host) {
            $swapped = true;
            swapToSymlink();
        }
    },
]);
restoreSwap();
$t->check(
    'refused: the late symlink check refuses the current node only; the node that started keeps copying',
    $swapped
        && [2 => 'copying', 3 => 'refused'] === states('syncpath', 7)
        && 2 === count(\FOGTest\SyncStateManager::$calls)
        && 1 === count(preg_grep('/^ \* Not syncing sync path Item \(id 7\): /', $out))
);

// ---------------------------------------------------------------------------
// No members: no target, no row.
// ---------------------------------------------------------------------------
list($out, $svc) = syncRun('SyncPath', $sync, [], ['alone' => true]);
$t->check(
    'no members to sync to: no row is written',
    [] === \FOGTest\SyncStateManager::$calls
        && 1 === count(preg_grep('/There are no members to sync to/', $out))
);

// ---------------------------------------------------------------------------
// A snapin.
// ---------------------------------------------------------------------------
$trees = [];
putRemote($trees, '10.0.0.2', '/snaps', '', 'fog.snap', $snapBody);
putRemote($trees, '10.0.0.3', '/snaps', '', 'fog.snap', null);
list($out, $svc) = syncRun('Snapin', $snap, $trees);
$t->check(
    'snapin: insync on the node that holds the file, copying on the node that does not, kind snapin',
    [2 => 'insync', 3 => 'copying'] === states('snapin', 3)
        && [] === states('syncpath', 3)
        && 1 === count($svc->started)
);
list($out, $svc) = syncRun('Snapin', $snap, $trees, ['online' => [2 => false]]);
$t->check(
    'snapin: offline',
    [2 => 'offline', 3 => 'copying'] === states('snapin', 3)
);
list($out, $svc) = syncRun('Snapin', $snap, $trees, ['passes' => 2, 'online' => [2 => false]]);
$t->check(
    'snapin: running on the second pass',
    'running' === (states('snapin', 3)[3] ?? '')
);
list($out, $svc) = syncRun('Snapin', $snap, $trees, ['down' => ['10.0.0.3' => 'net']]);
$t->check(
    'snapin: failed when the node cannot be connected',
    'failed' === (states('snapin', 3)[3] ?? '')
);
list($out, $svc) = syncRun('Snapin', ['id' => 3, 'name' => 'App', 'file' => '../evil', 'storagegroups' => [1]], $trees);
$t->check(
    'snapin: a file name that leaves the folder is refused for every target node',
    [2 => 'refused', 3 => 'refused'] === states('snapin', 3)
        && [] === $svc->started
);
// Copies of sync items and snapins started above. They have no verification
// row, so no repair asks how they ended (#4439).
$t->check(
    'the copies of sync items and snapins are not remembered',
    [] === \FOGTest\Svc::$imageCopies
);

// ---------------------------------------------------------------------------
// The image pass writes no row, in any outcome.
// ---------------------------------------------------------------------------
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'img', 'disk.img', null);
putRemote($trees, '10.0.0.3', '/images', 'img', 'disk.img', null);
$image = ['id' => 4, 'name' => 'Img', 'path' => 'img', 'storagegroups' => [1]];
list($out, $svc) = syncRun('Image', $image, $trees);
$copied = count($svc->started);
$t->check(
    'the copies of an image are remembered, one for each target',
    ['4|2', '4|3'] === array_keys(\FOGTest\Svc::$imageCopies)
);
list($out2) = syncRun('Image', $image, $trees, ['online' => [2 => false]]);
list($out3) = syncRun('Image', $image, $trees, ['down' => ['10.0.0.3' => 'net']]);
list($out4) = syncRun('Image', ['id' => 5, 'name' => 'Gone', 'path' => 'nosuchimage', 'storagegroups' => [1]], $trees);
$t->check(
    'image: the pass copies, goes offline, fails to connect and cannot reach a path, and writes no row',
    2 === $copied
        && [] === \FOGTest\SyncStateManager::$calls
        && [] === \FOGTest\SyncStateManager::$rows
        && 2 === count(preg_grep('/File or path cannot be reached/', $out4))
);

// ---------------------------------------------------------------------------
// A write that fails is logged and never ends the pass.
// ---------------------------------------------------------------------------
$trees = [];
putRemote($trees, '10.0.0.2', '/images', 'postdownloadscripts', 'fog.postdownload', null);
putRemote($trees, '10.0.0.3', '/images', 'postdownloadscripts', 'fog.postdownload', null);
\FOGTest\SyncStateManager::$fail = true;
list($out, $svc) = syncRun('SyncPath', $sync, $trees);
\FOGTest\SyncStateManager::$fail = false;
$t->check(
    'a failed write is logged for each node, and lftp still starts for both nodes',
    2 === count($svc->started)
        && 2 === count(preg_grep('/Could not record the sync state of node [23]: state table is gone/', $out))
        && [] === preg_grep('/^EXCEPTION/', $out)
);

$t->finish();
