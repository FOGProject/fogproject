<?php
/**
 * The staged swap of an HTTPS image pull (ADR 0055 D8 amended, #2810).
 *
 * The child (packages/service/FOGSyncReplicator/imagepull.php) fetches each
 * missing or changed file into <root>/.fog-pull/<id>/ and puts nothing in the
 * live image folder until every file is staged and the daemon says "move".
 * This test runs the REAL child as a subprocess, once with this test as the
 * daemon over raw pipes, and once under the REAL step-2 daemon
 * (FOG\Service\ImagePull) with a fake master. A tiny launcher script starts
 * the child so the test can set its free-space seam and kill it after its
 * first "moved" line, with no seam in the shipped file.
 *
 * Covered:
 *
 *  1. the live folder is untouched until "move" (at each file request and at
 *     the gate), under the step-2 daemon;
 *  2. EOF at the gate keeps the staged files; the next job lists them as
 *     "staged", needs no frame and moves them;
 *  3. a tampered staged file (same size, mtime put back, same second) is
 *     fetched again: every staged file is hashed at listing;
 *  4. the free-space refusal, at the child and at the daemon;
 *  5. a kill after the first "moved" line, then a re-run that finishes;
 *  6. the extra files are deleted after the moves, not before;
 *  7. a chunked file is built from the old live file, which stays in place;
 *  8. the "moved" line carries the ctime read after the rename;
 *  9. a cut pull keeps its staged files and its id in the sweep; a failed
 *     pull does not;
 * 10. the folder of another image inside the image folder: nothing in it is
 *     deleted, counted or written, also when the manifest names its files; a
 *     failed read of the images changes nothing (#3549).
 *
 * FOG_TEST_PULL_CHILD names another child script (a red proof against the
 * child before the staged swap).
 *
 * Usage: php tests/image-pull-staged.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-pull-staged');

use FOG\Items\Image;
use FOG\Service\ImagePull;
use FOG\Util\ImageChunker;
use FOG\Util\ImageIntegrity;

$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) {
    return [];
};

$t = new FogChecks();
/**
 * Hands an array back as a plain array: a variable or a property that a
 * closure fills must not be typed as the literal [] it was reset to.
 */
$plain = function (array $a): array {
    return $a;
};
$script =dirname(__DIR__) . '/packages/service/FOGSyncReplicator/imagepull.php';
$childFile = (string)(getenv('FOG_TEST_PULL_CHILD') ?: $script);

$reserved = tempnam(sys_get_temp_dir(), 'fog-image-staged-');
$work = $reserved . '.d';
$launcher = $reserved . '.launch.php';
$rmTree = function ($dir) use (&$rmTree) {
    $st = @lstat($dir);
    if (false === $st) {
        return;
    }
    if (0040000 !== ($st['mode'] & 0170000)) {
        @unlink($dir);
        return;
    }
    @chmod($dir, 0700);
    foreach ((array)@scandir($dir) as $n) {
        if ('.' !== $n && '..' !== $n) {
            $rmTree($dir . '/' . $n);
        }
    }
    @rmdir($dir);
};
register_shutdown_function(function () use ($work, $rmTree, $reserved, $launcher) {
    $rmTree($work);
    @unlink($reserved);
    @unlink($launcher);
});
$root = $work . '/images';
$masterRoot = $work . '/master';

// The launcher: argv = child file, free bytes or '-', 'kill' or '-'. 'kill'
// makes the child's output stream end the process with SIGKILL right after it
// writes its first "moved" line.
file_put_contents(
    $launcher,
    <<<'PHP'
<?php
require $argv[1];
class KillOut
{
    public $context;
    private $_o;
    public function stream_open($path, $mode, $options, &$opened)
    {
        $this->_o = fopen('php://stdout', 'w');
        return true;
    }
    public function stream_write($data)
    {
        fwrite($this->_o, $data);
        fflush($this->_o);
        if (false !== strpos($data, '"moved"')) {
            posix_kill(posix_getpid(), SIGKILL);
        }
        return strlen($data);
    }
    public function stream_flush()
    {
        return true;
    }
}
stream_wrapper_register('killout', 'KillOut');
$out = 'kill' === $argv[3] ? fopen('killout://out', 'w') : STDOUT;
$child = new ImagePullChild(STDIN, $out);
if ('-' !== $argv[2]) {
    $free = (int)$argv[2];
    $child->freeOf = function () use ($free) {
        return $free;
    };
}
exit($child->run());
PHP
);

/**
 * The daemon with every seam the test drives.
 */
class StagedPull extends ImagePull
{
    // Another disk than the master. The question needs a database: see
    // tests/image-pull-same-store-db.test.php.
    protected function askMaster($target, \FOG\Service\ImagePullSource $src, int $imageID, string $folder): array
    {
        return [\FOG\Util\StoreProof::UNSEEN, ''];
    }

    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return null;
    }

    public function receiverRoot($node, int $imageID): string
    {
        return (string)$node->ftppath;
    }

    public static $records = [];
    public static $hashes = [];
    public static $onRecord = null;
    public static $command = null;
    public static $ids = [10];
    public function setStall(int $s): void
    {
        $this->stallSeconds = $s;
    }
    // The remote pass (ADR 0055) has its own tests; this one is the node pull.
    protected function remotePass(): void
    {
    }
    protected function remoteKeep(string $root): array
    {
        return [];
    }
    public static function fmt($n): string
    {
        return self::formatByteSize($n);
    }
    protected function now(): int
    {
        // A constant clock: pullNode() called alone has no pass start.
        return 0;
    }
    // Recently Deleted (#3834) needs a database: see
    // tests/node-copy-keeps-deleted-items-db.test.php.
    protected function folderRefusal($node, int $imageID, string $path, array $nested): ?string
    {
        return null;
    }
    protected function showRefused(int $imageID, int $nodeID, int $generation, ?string $why): void
    {
    }
    protected function eligible(int $nodeID, int $imageID): bool
    {
        return true;
    }
    protected function masterRow(int $groupID): ?array
    {
        return ['ngmID' => 5, 'ngmHostname' => '10.0.0.5', 'ngmWebroot' => 'fog', 'ngmTlsPin' => str_repeat('P', 43) . '='];
    }
    protected function imageIDs(int $groupID): array
    {
        return self::$ids;
    }
    protected function imageRow(int $imageID): ?array
    {
        return ['name' => 'Win11', 'path' => 'win11', 'generation' => 4];
    }
    /** @var string[]|null the folders of other images; null for a failed read */
    public static $nested = [];
    protected function nestedFolders(int $imageID, string $path): array
    {
        if (null === self::$nested) {
            throw new \RuntimeException('images table is gone');
        }
        return self::$nested;
    }
    protected function secret(): string
    {
        return 'lab-only-node-secret';
    }
    protected function lookupHash(int $nodeID, string $key): ?array
    {
        return null;
    }
    protected function storeHash(int $nodeID, string $key, array $stat): void
    {
        self::$hashes[$key] = $stat;
    }
    protected function record(int $imageID, int $nodeID, array $values): void
    {
        self::$records[] = $values;
        if (self::$onRecord) {
            (self::$onRecord)($values);
        }
    }
    protected function childCommand(): array
    {
        return self::$command ?? [PHP_BINARY, $GLOBALS['launcher'], $GLOBALS['childFile'], '-', '-'];
    }
}

/**
 * The fake master: its files, its chunk indexes, its answers.
 */
class StagedMaster
{
    /** @var array<string, string> path => bytes */
    public static $files = [];
    /** @var array<string, string> path => the .idx bytes */
    public static $idx = [];
    /** @var array<string, callable> path => fn(): [status, body, error, errno] */
    public static $serve = [];
    /** @var callable|null fn(array $q) before an answer */
    public static $onRequest = null;
    /** @var array each request: op, path */
    public static $requests = [];
}
ImagePull::$fetcher = function (string $url, array $opt, callable $onBody) {
    parse_str((string)(parse_url($url)['query'] ?? ''), $q);
    $headers = [];
    foreach ($opt[CURLOPT_HTTPHEADER] as $h) {
        list($k, $v) = explode(': ', $h, 2);
        $headers[$k] = $v;
    }
    $path = (string)($q['path'] ?? '');
    $range = $opt[CURLOPT_RANGE] ?? null;
    StagedMaster::$requests[] = ['op' => $q['op'], 'path' => $path, 'range' => $range];
    if (StagedMaster::$onRequest) {
        (StagedMaster::$onRequest)($q);
    }
    $mac = hash_hmac(
        'sha256',
        "content\n" . $q['op'] . "\n" . $q['imageid'] . "\n" . $q['nodeid'] . "\n" . $path
        . "\n" . $headers['X-FOG-Node-Id'] . "\n" . $headers['X-FOG-Node-Time'],
        'lab-only-node-secret'
    );
    if (!hash_equals($mac, $headers['X-FOG-Node-Mac'] ?? '')) {
        return ['status' => 401, 'error' => ''];
    }
    $respHeaders = [];
    $errno = 0;
    $error = '';
    if ('file' === $q['op'] && isset(StagedMaster::$serve[$path]) && null === $range) {
        $served = (StagedMaster::$serve[$path])();
        list($status, $body, $error) = $served;
        $errno = (int)($served[3] ?? 0);
    } elseif ('manifest' === $q['op']) {
        $files = [];
        foreach (StagedMaster::$files as $p => $c) {
            $files[] = ['path' => (string)$p, 'size' => strlen($c), 'sha256' => hash('sha256', $c)];
        }
        list($status, $body) = [200, json_encode(['image' => 10, 'generation' => 4, 'files' => $files])];
    } elseif ('index' === $q['op']) {
        list($status, $body) = isset(StagedMaster::$idx[$path]) ? [200, StagedMaster::$idx[$path]] : [404, ''];
    } elseif (isset(StagedMaster::$files[$path])) {
        $full = StagedMaster::$files[$path];
        if (null === $range) {
            list($status, $body) = [200, $full];
        } else {
            list($s, $e) = array_map('intval', explode('-', $range));
            list($status, $body) = [206, substr($full, $s, $e - $s + 1)];
            $respHeaders['content-range'] = "bytes $s-$e/" . strlen($full);
        }
    } else {
        list($status, $body) = [404, 'Not found'];
    }
    for ($at = 0; $at < strlen($body); $at += 4096) {
        if (!$onBody(substr($body, $at, 4096), $status)) {
            return ['status' => $status, 'error' => '' === $error ? 'Failure writing output to destination' : $error, 'errno' => $errno, 'headers' => $respHeaders];
        }
    }
    return ['status' => $status, 'error' => $error, 'errno' => $errno, 'headers' => $respHeaders];
};

/**
 * The child over raw pipes, with this test as the daemon.
 */
class RawChild
{
    private $_proc;
    private $_pipes;
    private $_buf = '';
    private $_stdinOpen = true;
    public function __construct(array $cmd)
    {
        $this->_proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $this->_pipes);
    }
    public function send(string $data): void
    {
        @fwrite($this->_pipes[0], $data);
        @fflush($this->_pipes[0]);
    }
    /** The next message that is not a hashing line; null at the end or after 15 s. */
    public function read(): ?array
    {
        for (;;) {
            $pos = strpos($this->_buf, "\n");
            if (false !== $pos) {
                $line = substr($this->_buf, 0, $pos);
                $this->_buf = substr($this->_buf, $pos + 1);
                $m = json_decode($line, true);
                if (is_array($m) && isset($m['hashing'])) {
                    continue;
                }
                return is_array($m) ? $m : null;
            }
            $r = [$this->_pipes[1]];
            $w = $e = null;
            if (1 !== @stream_select($r, $w, $e, 15)) {
                return null;
            }
            $chunk = fread($this->_pipes[1], 65536);
            if (false === $chunk || ('' === $chunk && feof($this->_pipes[1]))) {
                return null;
            }
            $this->_buf .= $chunk;
        }
    }
    public function closeInput(): void
    {
        if ($this->_stdinOpen) {
            fclose($this->_pipes[0]);
            $this->_stdinOpen = false;
        }
    }
    /** @return array [exit code, killed by a signal] */
    public function finish(): array
    {
        $this->closeInput();
        $code = -1;
        $signaled = false;
        for ($i = 0; $i < 100; $i++) {
            $st = proc_get_status($this->_proc);
            if (!$st['running']) {
                $code = (int)$st['exitcode'];
                $signaled = (bool)$st['signaled'];
                break;
            }
            usleep(50000);
        }
        fclose($this->_pipes[1]);
        proc_close($this->_proc);
        return [$code, $signaled];
    }
}

$entry = function (string $path, string $content) {
    return ['path' => $path, 'size' => strlen($content), 'sha256' => hash('sha256', $content)];
};
$entries = function (array $files) use ($entry) {
    $out = [];
    foreach ($files as $p => $c) {
        $out[] = $entry((string)$p, $c);
    }
    return $out;
};
/** path => sha1 of every file below a folder, folders as 'path/'. */
$snap = function (string $dir) {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        $out[$rel . ($f->isDir() ? '/' : '')] = $f->isDir() ? '' : sha1((string)file_get_contents($f->getPathname()));
    }
    ksort($out);
    return $out;
};
$snapOf = function (array $files) {
    $out = [];
    foreach ($files as $p => $c) {
        $out[$p] = sha1($c);
        for ($d = dirname((string)$p); '.' !== $d; $d = dirname($d)) {
            $out[$d . '/'] = '';
        }
    }
    ksort($out);
    return $out;
};
// A job of this test has no node in the name of its folder, and a pass of node 7 has.
$stagingFiles = function () use ($root) {
    return array_map('basename', glob($root . '/.fog-pull/{10,10.7}/*', GLOB_BRACE));
};

// The two generations of the small scene.
$old = ['a.img' => 'OLD-AAAA', 'b.img' => 'SAME-B', 'extra.img' => 'x'];
$new = ['a.img' => 'NEW-A-LONGER-CONTENT', 'b.img' => 'SAME-B', 'sub/c.img' => 'NEW-C'];
$scene = function (array $live, array $master) use ($rmTree, $work, $root) {
    $rmTree($work);
    mkdir($root . '/win11', 0755, true);
    foreach ($live as $p => $c) {
        @mkdir(dirname($root . '/win11/' . $p), 0755, true);
        file_put_contents($root . '/win11/' . $p, $c);
    }
    StagedMaster::$files = $master;
    StagedMaster::$idx = [];
    StagedMaster::$serve = [];
    StagedMaster::$onRequest = null;
    StagedMaster::$requests = [];
    StagedPull::$records = [];
    StagedPull::$hashes = [];
    StagedPull::$onRecord = null;
    StagedPull::$command = null;
};
$job = function (array $manifestFiles) use ($root, $entries) {
    return ['image' => 10, 'root' => $root, 'folder' => 'win11', 'manifest' => $entries($manifestFiles), 'cached' => [], 'unlink' => true];
};
$frame = function (string $content, string $path) {
    return json_encode(['file' => $path, 'size' => strlen($content)]) . "\n" . $content;
};
/**
 * Plays the daemon against the child: sends a frame for each need, reads to
 * "ready", then answers $atReady ('move', 'eof', or fn($child, $msgs): string).
 *
 * @return array msgs, code, signaled
 */
$drive = function (array $jobMsg, array $send, $atReady = 'move', ?callable $onMoved = null, string $free = '-', string $kill = '-') use ($launcher, $childFile, $frame) {
    $c = new RawChild([PHP_BINARY, $launcher, $childFile, $free, $kill]);
    $c->send(json_encode(['job' => $jobMsg], JSON_UNESCAPED_SLASHES) . "\n");
    $msgs = [];
    $needs = [];
    $listed = false;
    while (null !== ($m = $c->read())) {
        $msgs[] = $m;
        if (isset($m['need'])) {
            $needs[] = $m['need'];
        }
        if (isset($m['listed'])) {
            $listed = true;
            break;
        }
        if (isset($m['nospace']) || isset($m['failed'])) {
            break;
        }
    }
    $ready = false;
    if ($listed) {
        foreach ($needs as $path) {
            $c->send($frame($send[$path], $path));
            $m = $c->read();
            if (null !== $m) {
                $msgs[] = $m;
            }
        }
        $m = $c->read();
        if (null !== $m) {
            $msgs[] = $m;
            $ready = isset($m['ready']);
        }
    }
    if ($ready) {
        $act = is_callable($atReady) ? $atReady($c, $msgs) : $atReady;
        if ('move' === $act) {
            $c->send("{\"move\":true}\n");
            while (null !== ($m = $c->read())) {
                $msgs[] = $m;
                if (isset($m['moved']) && $onMoved) {
                    $onMoved($m);
                }
                if (isset($m['done']) || isset($m['failed'])) {
                    break;
                }
            }
        } else {
            $c->closeInput();
            while (null !== ($m = $c->read())) {
                $msgs[] = $m;
            }
        }
    }
    list($code, $signaled) = $c->finish();
    // The child changed files. PHP would answer is_link() from its cache.
    clearstatcache();
    return ['msgs' => $msgs, 'code' => $code, 'signaled' => $signaled];
};
$kinds = function (array $msgs, string $kind) {
    return array_values(array_map(function ($m) use ($kind) {
        return $m[$kind];
    }, array_filter($msgs, function ($m) use ($kind) {
        return isset($m[$kind]);
    })));
};
$live = function () use ($snap, $root) {
    return $snap($root . '/win11');
};

// ---------------------------------------------------------------------------
// 1 and 8. The step-2 daemon: nothing is live until the move.
// ---------------------------------------------------------------------------
$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fogproject', 'dir' => '/home/fogproject'];
$log = [];
$newPull = function () use (&$log, $account, $script) {
    return new StagedPull($account, '/usr/bin/setpriv', [], $script, function ($line) use (&$log) {
        $log[] = $line;
    });
};
$node = (object)['id' => 7, 'name' => 'node7', 'ip' => '10.0.0.7', 'ftppath' => $root, 'storagegroupID' => 1];
$scene($old, $new);
$original = $live();
$atFetch = [];
$atGate = null;
StagedMaster::$onRequest = function ($q) use (&$atFetch, $live) {
    if ('file' === $q['op']) {
        $atFetch[] = $live();
    }
};
StagedPull::$onRecord = function ($values) use (&$atGate, $live) {
    if (ImageIntegrity::PULLING === $values['state']) {
        $atGate = $live();
    }
};
$newPull()->run([$node]);
$t->check(
    'live untouched until move: at every file request the live folder is the old generation',
    2 === count($atFetch) && [$original, $original] === $atFetch
);
$t->check(
    'live untouched until move: at the gate (the Pulling row) the live folder is still the old generation',
    $original === $atGate
);
$t->check(
    'the pull: after the move the live folder is the new generation and the extra file is gone',
    $snapOf($new) === $live() && [] === array_diff(['pulling', 'verified'], array_column(StagedPull::$records, 'state'))
    && ['pulling', 'verified'] === array_column(StagedPull::$records, 'state')
);
$t->check('the pull: .fog-pull/10.7 is gone', !file_exists($root . '/.fog-pull/10.7'));
$bad = [];
foreach (['a.img', 'b.img', 'sub/c.img'] as $p) {
    clearstatcache();
    $row = StagedPull::$hashes[$root . '/win11/' . $p] ?? null;
    $st = lstat($root . '/win11/' . $p);
    // A file moved in the current second gets no row (see _store): the next
    // pass hashes it. Any row that exists must match the file.
    if (null !== $row && ($row['ctime'] !== (int)$st['ctime'] || $row['mtime'] !== (int)$st['mtime']
        || $row['sha256'] !== hash('sha256', $new[$p]))
    ) {
        $bad[] = $p;
    }
}
$t->check('the hash rows of the pull match the live files lstat() (daemon)', [] === $bad);
// _store: a stat from the current second stores no row, an older one does.
$store = new \ReflectionMethod(StagedPull::class, '_store');
$store->setAccessible(true);
$storer = $newPull();
$now = time();
$store->invoke($storer, $node, 'win11', 'young.img', ['size' => 3, 'mtime' => $now - 100, 'ctime' => $now, 'sha256' => 'aa']);
$store->invoke($storer, $node, 'win11', 'young2.img', ['size' => 3, 'mtime' => $now, 'ctime' => $now - 100, 'sha256' => 'aa']);
$store->invoke($storer, $node, 'win11', 'old.img', ['size' => 3, 'mtime' => $now - 100, 'ctime' => $now - 100, 'sha256' => 'aa']);
$t->check(
    'a move in the current second stores no hash row; an older stat does',
    [false, false, true] === array_map(function ($p) {
        return array_key_exists(\FOG\Service\FileHashCache::remoteKey('win11', '', $p), StagedPull::$hashes);
    }, ['young.img', 'young2.img', 'old.img'])
);
$oldRow = StagedPull::$hashes[\FOG\Service\FileHashCache::remoteKey('win11', '', 'old.img')] ?? [];
$t->check(
    'the stored row carries the stat it was given',
    3 === ($oldRow['size'] ?? null) && $now - 100 === ($oldRow['mtime'] ?? null)
    && $now - 100 === ($oldRow['ctime'] ?? null) && 'aa' === ($oldRow['sha256'] ?? null)
);

// ---------------------------------------------------------------------------
// 2, 6 and 8. The child over raw pipes: EOF at the gate, resume, the move.
// ---------------------------------------------------------------------------
$scene($old, $new);
$original = $live();
$r1 = $drive($job($new), $new, 'eof');
$t->check(
    'EOF at the gate: no move, no done, exit 0, the child reported 2 staged and 1 extra',
    [['staged' => 2, 'extra' => 1]] === $kinds($r1['msgs'], 'ready') && [] === $kinds($r1['msgs'], 'done')
    && [] === $kinds($r1['msgs'], 'moved') && 0 === $r1['code']
);
$t->check('EOF at the gate: the live folder is untouched', $original === $live());
$t->check(
    'EOF at the gate: the staged files stay (.ok and sidecar of 2 files, no .part)',
    4 === count($stagingFiles()) && [] === preg_grep('/\.part$/', $stagingFiles())
);
$sidecarCtime = [];
foreach (['a.img', 'sub/c.img'] as $p) {
    $side = json_decode((string)@file_get_contents($root . '/.fog-pull/10/' . hash('sha256', $p) . '.ok.json'), true);
    $sidecarCtime[$p] = (int)($side['ctime'] ?? 0);
}
$extraAtGate = null;
$moved = [];
$r2 = $drive(
    $job($new),
    [],
    function ($c, $msgs) use (&$extraAtGate, $root) {
        $extraAtGate = file_exists($root . '/win11/extra.img');
        // The daemon waits, so a rename moves the ctime to a later second.
        sleep(1);
        return 'move';
    },
    function ($m) use (&$moved) {
        $moved[$m['moved']] = $m;
    }
);
$t->check(
    'resume: the next job lists the 2 files as staged and 1 as have, and needs no frame',
    ['a.img', 'sub/c.img'] === $kinds($r2['msgs'], 'staged') && ['b.img'] === $kinds($r2['msgs'], 'have')
    && [] === $kinds($r2['msgs'], 'need') && [] === $kinds($r2['msgs'], 'wrote')
);
$t->check(
    'resume: both staged files move, then done, exit 0',
    ['a.img', 'sub/c.img'] === $kinds($r2['msgs'], 'moved') && [['done' => true]] === array_values(array_filter($r2['msgs'], function ($m) {
        return isset($m['done']);
    })) && 0 === $r2['code']
);
$t->check(
    'extras deleted after the moves, not before: extra.img still existed at the gate, is gone at the end',
    true === $extraAtGate && !file_exists($root . '/win11/extra.img') && $snapOf($new) === $live()
);
$ctimeOk = 2 === count($moved);
foreach ($moved as $p => $m) {
    clearstatcache();
    $st = lstat($root . '/win11/' . $p);
    $ctimeOk = $ctimeOk && $m['ctime'] === (int)$st['ctime'] && $m['mtime'] === (int)$st['mtime']
        && $m['size'] === (int)$st['size'] && $m['ctime'] > $sidecarCtime[$p]
        && $m['sha256'] === hash('sha256', $new[$p]);
}
$t->check('the moved line carries the ctime read after the rename, later than the staged file ctime', $ctimeOk);
$t->check('resume: .fog-pull/10 is removed at the end', !file_exists($root . '/.fog-pull/10'));

// ---------------------------------------------------------------------------
// 3. A tampered staged file is fetched again.
// ---------------------------------------------------------------------------
$scene($old, $new);
$drive($job($new), $new, 'eof');
$okA = $root . '/.fog-pull/10/' . hash('sha256', 'a.img') . '.ok';
$sideA = json_decode((string)file_get_contents($okA . '.json'), true);
// The tamper is in the same second as the staging: lstat() has 1 s
// resolution, so the child must hash the file, not trust its stat.
file_put_contents($okA,str_repeat('Z', strlen($new['a.img'])));
touch($okA, (int)$sideA['mtime']);
$r3 = $drive($job($new), $new);
$t->check(
    'a tampered staged file (same size, mtime put back) is a need again; the untouched one stays staged',
    ['a.img'] === $kinds($r3['msgs'], 'need') && ['sub/c.img'] === $kinds($r3['msgs'], 'staged')
);
$t->check('the tampered file is fetched again: the live file is the master file', $snapOf($new) === $live());

// ---------------------------------------------------------------------------
// 4. The free-space refusal.
// ---------------------------------------------------------------------------
$scene($old, $new);
$needBytes = strlen($new['a.img']) + strlen($new['sub/c.img']);
$r4 = $drive($job($new), $new, 'move', null, '1000');
$t->check(
    'nospace: the child sends nospace with the need and the free bytes, no listed, exit 0',
    [['need' => $needBytes, 'free' => 1000]] === $kinds($r4['msgs'], 'nospace') && [] === $kinds($r4['msgs'], 'listed')
    && 0 === $r4['code'] && $snapOf($old) === $live() && is_dir($root . '/.fog-pull/10')
);
$r4b = $drive($job($new), $new, 'move', null, (string)($needBytes + ImagePull::FREE_RESERVE));
$t->check(
    'nospace: free equal to the need and the 256 MiB reserve is enough',
    [] === $kinds($r4b['msgs'], 'nospace') && $snapOf($new) === $live()
);
$scene($old, $new);
StagedPull::$command = [PHP_BINARY, $launcher, $childFile, '1000', '-'];
$newPull()->run([$node]);
$row = end(StagedPull::$records);
$t->check(
    'nospace: the daemon fails the image with the free-space sentence',
    ImageIntegrity::FAILED === ($row['state'] ?? null) && sprintf(
        'Not enough free space on %1$s for the pull: it needs %2$s and %3$s is free',
        $root,
        StagedPull::fmt($needBytes + ImagePull::FREE_RESERVE),
        StagedPull::fmt(1000)
    ) === ($row['message'] ?? null) && $snapOf($old) === $live() && [] === array_filter(StagedMaster::$requests, function ($r) {
        return 'file' === $r['op'];
    })
);
StagedPull::$command = null;

// ---------------------------------------------------------------------------
// 5. A kill after the first moved line, then a re-run.
// ---------------------------------------------------------------------------
$scene($old, $new);
$r5 = $drive($job($new), $new, 'move', null, '-', 'kill');
$t->check(
    'kill after the first moved: the child died by a signal after one moved line, no done',
    $r5['signaled'] && ['a.img'] === $kinds($r5['msgs'], 'moved') && [] === $kinds($r5['msgs'], 'done')
);
$t->check(
    'kill after the first moved: one file is live, the other is not, and the extra file is still there',
    'NEW-A-LONGER-CONTENT' === @file_get_contents($root . '/win11/a.img') && !file_exists($root . '/win11/sub/c.img')
    && file_exists($root . '/win11/extra.img')
);
$r6 = $drive($job($new), []);
$t->check(
    'the re-run finishes the moves: the moved file is have, the other is staged, then done',
    ['a.img', 'b.img'] === $kinds($r6['msgs'], 'have') && ['sub/c.img'] === $kinds($r6['msgs'], 'staged')
    && ['sub/c.img'] === $kinds($r6['msgs'], 'moved') && $snapOf($new) === $live()
    && !file_exists($root . '/.fog-pull/10')
);

// ---------------------------------------------------------------------------
// 7. A chunked file is built from the old live file.
// ---------------------------------------------------------------------------
$bytes = function (string $seed, int $n) {
    $out = '';
    for ($i = 0; strlen($out) < $n; $i++) {
        $out .= hash('sha256', $seed . $i, true);
    }
    return substr($out, 0, $n);
};
$gen1 = $bytes('gen1', 1536 * 1024);
$gen2 = substr($gen1, 0, 700000) . $bytes('changed', 60000) . substr($gen1, 760000);
$scene(['d1p1.img' => $gen1], ['d1p1.img' => $gen2]);
mkdir($masterRoot . '/img', 0755, true);
file_put_contents($masterRoot . '/img/d1p1.img', $gen2);
(new ImageChunker($masterRoot))->indexFile('img', 'd1p1.img');
StagedMaster::$idx['d1p1.img'] = (string)file_get_contents($masterRoot . '/.chunks/index/img/d1p1.img.idx');
(new ImageChunker($root))->indexFile('win11', 'd1p1.img');
$originalChunk = $live();
$atGate = null;
StagedPull::$onRecord = function ($values) use (&$atGate, $live) {
    if (ImageIntegrity::PULLING === $values['state']) {
        $atGate = $live();
    }
};
$log = $plain([]);
$newPull()->run([$node]);
$chunkLine = null;
foreach ($log as $l) {
    if (1 === preg_match('/built from chunks: (\d+) taken locally, (\d+) downloaded, (\d+) of (\d+) bytes downloaded$/', $l, $m)) {
        $chunkLine = array_map('intval', array_slice($m, 1));
    }
}
$t->check(
    'chunk: the new file is built from chunks of the old live file (most chunks local, few bytes downloaded)',
    null !== $chunkLine && $chunkLine[0] > 0 && $chunkLine[2] < $chunkLine[3] / 2
);
$t->check(
    'chunk: the old live file stays in place until the move, then the live file is the master file',
    $originalChunk === $atGate && $gen2 === file_get_contents($root . '/win11/d1p1.img')
);

// ---------------------------------------------------------------------------
// 9. A cut keeps its staged files and its id in the sweep; a failure does not.
// ---------------------------------------------------------------------------
$scene($old, $new);
$original = $live();
StagedMaster::$serve['sub/c.img'] = function () {
    return [0, '', 'Connection reset by peer', 56];
};
$pull = $newPull();
$keep = $pull->pullNode($node);
$row = end(StagedPull::$records);
$t->check(
    'a cut: the node row is Failed with the request message, the result keeps the id, the live folder is untouched',
    [10] === $keep && ImageIntegrity::FAILED === ($row['state'] ?? null)
    && 'The request for sub/c.img failed: Connection reset by peer' === ($row['message'] ?? null)
    && $original === $live() && 2 === count($stagingFiles())
);
StagedMaster::$requests = $plain([]);
StagedMaster::$serve = $plain([]);
$log = $plain([]);
$pull = $newPull();
$pull->run([$node]);
$t->check(
    'a cut: the next pass fetches only the file that was not staged, and finishes',
    [['file', 'sub/c.img']] === array_map(function ($r) {
        return [$r['op'], $r['path']];
    }, array_values(array_filter(StagedMaster::$requests, function ($r) {
        return 'file' === $r['op'];
    }))) && $snapOf($new) === $live() && !file_exists($root . '/.fog-pull/10.7')
);
$scene($old, $new);
StagedMaster::$serve['sub/c.img'] = function () {
    return [0, '', 'Connection reset by peer', 56];
};
$newPull()->run([$node]);
$t->check(
    'the sweep keeps a cut id: .fog-pull/10.7 still holds the staged file after run()',
    2 === count($stagingFiles()) && $snapOf($old) === $live()
);
$scene($old, $new);
StagedMaster::$serve['sub/c.img'] = function () {
    return [403, 'Forbidden', ''];
};
$pull = $newPull();
$keep = $pull->pullNode($node);
$t->check('a 403 is a failed pull, not a cut: the id is not kept', [] === $keep);
$pull->run([$node]);
$t->check('a failed pull: the sweep removes .fog-pull/10.7 with its staged file', !file_exists($root . '/.fog-pull/10.7'));

// ---------------------------------------------------------------------------
// 10. The folders of other images inside the image folder (#3549).
// ---------------------------------------------------------------------------
$inner = ['lab/i.img' => 'INNER', 'lab/deep/j.img' => 'INNER-2', 'a/b/k.img' => 'INNER-3'];
$gone = ['lab-old/gone.img' => 'x', 'a/gone.img' => 'x'];
$keptNew = ['lab-old/n.img' => 'NEW-N'];
$nestedJob = ['nested' => ['lab', 'a/b'], 'foreign' => Image::foreignPatterns(['lab', 'a/b'])];
$scene($old + $inner + $gone, $new + $keptNew);
$r = $drive($job($new + $keptNew) + $nestedJob, $new + $keptNew);
$t->check(
    'the child: the folders of other images stay, one and two levels down; the extra files beside them go',
    $snapOf($new + $keptNew + $inner) === $live()
);
$t->check(
    'the child: their files are not counted as extra: ' . json_encode($kinds($r['msgs'], 'ready')),
    [3] === array_column($kinds($r['msgs'], 'ready'), 'extra')
);
$scene($new + ['LAB/i.img' => 'INNER'], $new);
mkdir($root . '/elsewhere/b', 0755, true);
file_put_contents($root . '/elsewhere/b/k.img', 'INNER-3');
symlink($root . '/elsewhere', $root . '/win11/a');
symlink($root . '/elsewhere', $root . '/win11/z');
$drive($job($new) + $nestedJob, []);
$t->check(
    'the child: letter case does not matter, and only the symlink on the way to an inner image stays',
    is_file($root . '/win11/LAB/i.img') && is_link($root . '/win11/a') && !is_link($root . '/win11/z')
    && is_file($root . '/elsewhere/b/k.img')
);

// The two ID files of an image store in the folder (#4177). The manifest never
// has them.
$ids = ['.fog-store-id' => 'MINE', 'sub/.fog-store-id' => 'MINE', '.fog-store-id.copy' => 'MINE', 'sub/.fog-store-id.copy' => 'MINE'];
$scene($old + $ids, $new);
$drive($job($new) + ['nested' => [], 'foreign' => Image::foreignPatterns([])], $new);
$t->check('the child: the ID file of an image store is not deleted', $snapOf($new + $ids) === $live());

// A symlink on the way to an inner image, and the pull has a file behind it,
// or in its place.
foreach (['a/own.img' => 'OWN', 'A/own.img' => 'OWN', 'a' => 'OWN'] as $path => $content) {
    $way = explode('/', (string)$path)[0];
    $scene($new, $new);
    mkdir($root . '/elsewhere/b', 0755, true);
    file_put_contents($root . '/elsewhere/b/k.img', 'INNER-3');
    symlink($root . '/elsewhere', $root . '/win11/' . $way);
    $r = $drive($job($new + [$path => $content]) + $nestedJob, $new + [$path => $content]);
    $t->check(
        "the child: $path would delete the symlink to the folder of an inner image, so the pull fails and the symlink stays: "
        . json_encode($r['msgs']),
        is_link($root . '/win11/' . $way) && is_file($root . '/elsewhere/b/k.img')
        && 1 === count($r['msgs']) && false !== strpos((string)($r['msgs'][0]['failed'] ?? ''), "/win11/$way is a symlink")
    );
}
$r = $drive($job($new + ['a' => 'OWN']), $new + ['a' => 'OWN']);
$t->check(
    'the child: with no inner image, a file replaces the symlink as before',
    !is_link($root . '/win11/a') && 'OWN' === @file_get_contents($root . '/win11/a')
);
// The image folder itself is a symlink, also one to a disk that is not there.
foreach (['/other' => true, '/no-disk' => false] as $to => $there) {
    $scene([], $new);
    rmdir($root . '/win11');
    $there && mkdir($root . $to . '/lab', 0755, true);
    symlink($root . $to, $root . '/win11');
    $r = $drive($job($new) + $nestedJob, $new);
    $t->check(
        "the child: the image folder is a symlink to $to: with an inner image the pull fails and the symlink stays",
        is_link($root . '/win11') && $there === is_dir($root . $to . '/lab')
        && 1 === count($r['msgs']) && false !== strpos((string)($r['msgs'][0]['failed'] ?? ''), '/win11 is a symlink')
    );
    $drive($job($new), $new);
    $t->check(
        "the child: the image folder is a symlink to $to: with no inner image, a folder replaces it as before",
        !is_link($root . '/win11') && $snapOf($new) === $live()
    );
}

// The copies that a capture kept (Image::keptName()).
$copies = [
    'lab.movetmp.img11.gen3/i.img' => 'K3',
    'lab.movetmp.img11.gen12.2/deep/j.img' => 'K12',
    'a/b.movetmp.img12.gen1.drop/k.img' => 'K1',
    // The copy while a new one lands: it names no image.
    'lab.movetmp/deep/j.img' => 'K5',
    'a/b.movetmp.drop/k.img' => 'K6',
    // Copies of images that have another path now.
    'lab.movetmp.img12.gen3/o.img' => 'K7',
    'x/y/old.movetmp.img7.gen3/o.img' => 'K8'
];
$alike = [
    'lab.movetmp.img7.txt' => 'O1',
    'lab.movetmp.img11.gen3x/o.img' => 'O2',
    'lab.movetmp.txt' => 'O3',
    'x/lab.movetmp/o.img' => 'O4'
];
$scene($new + $copies + $alike, $new);
mkdir($root . '/win11/lab.movetmp.img11.gen9', 0755);
$r = $drive($job($new) + $nestedJob, []);
$t->check(
    'the child: the kept copies of inner images stay, an empty one too; names that only look alike go',
    is_dir($root . '/win11/lab.movetmp.img11.gen9') && rmdir($root . '/win11/lab.movetmp.img11.gen9')
    && $snapOf($new + $copies) === $live()
);
$t->check(
    'the child: only the names that look alike are counted as extra: ' . json_encode($kinds($r['msgs'], 'ready')),
    [4] === array_column($kinds($r['msgs'], 'ready'), 'extra')
);
StagedPull::$nested = [];
$here = ['lab.movetmp.img7.gen3/i.img' => 'K3', 'x/y/old.movetmp.img8.gen1.drop/i.img' => 'K4'];
$scene($old + $here + ['lab.movetmp/o.img' => 'x'], $new + ['z/lab.movetmp.img7.gen2/i.img' => 'FROM-THE-MASTER'] + $alike);
$newPull()->run([$node]);
$t->check(
    'the pull, no inner image: a kept copy with an ID is neither deleted nor written, at any depth; the rest is as before',
    $snapOf($new + $here + $alike) === $live()
);
$scene($old, ['lab.movetmp.img7.gen3/i.img' => 'FROM-THE-MASTER']);
$original = $live();
$newPull()->run([$node]);
$t->check(
    'the pull, no inner image: a manifest with only kept copies fails, and the live folder is untouched',
    $original === $live() && ['failed'] === array_column(StagedPull::$records, 'state')
);
StagedPull::$nested = ['lab'];
$here = ['lab.movetmp.img11.gen3/i.img' => 'K3', 'lab.movetmp/i.img' => 'K5'];
$scene($old + $here, $new + [
    'lab.movetmp.img11.gen2/i.img' => 'FROM-THE-MASTER',
    'lab.movetmp/more.img' => 'FROM-THE-MASTER',
    'lab.movetmp.drop/i.img' => 'FROM-THE-MASTER'
] + $alike);
$newPull()->run([$node]);
$t->check(
    'the pull: the kept copies of the inner image are neither deleted nor written; names that only look alike are pulled',
    $snapOf($new + $here + $alike) === $live()
);

// The daemon: a manifest that names files of the inner image.
$named = ['lab/i.img' => 'FROM-THE-MASTER', 'lab/only-master.img' => 'M'];
$scene($old + $inner, $new + $named);
$log = $plain([]);
$newPull()->run([$node]);
$t->check(
    'the pull: the inner image is neither deleted nor written, and a folder that is no other image\'s is cleaned',
    $snapOf($new + array_diff_key($inner, ['a/b/k.img' => 1])) === $live()
);
$t->check(
    'the pull: no file of the inner image is asked for',
    [] === preg_grep('#^lab/#', array_column(StagedMaster::$requests, 'path'))
);
$t->check(
    'the pull: the copy is recorded as verified, and the log names the folder',
    ['pulling', 'verified'] === array_column(StagedPull::$records, 'state')
    && 1 === count(preg_grep('/Image Win11: these folders .* are left out: lab$/', $log))
);
StagedPull::$records = $plain([]);
StagedMaster::$requests = $plain([]);
$newPull()->run([$node]);
$t->check(
    'the pull: the next pass finds nothing to do, so it does not loop',
    ['verified'] === array_column(StagedPull::$records, 'state')
    && ['manifest'] === array_column(StagedMaster::$requests, 'op')
);
$scene($old + $inner, $named);
$original = $live();
$newPull()->run([$node]);
$t->check(
    'the pull: a manifest with only files of the inner image fails, and the live folder is untouched',
    $original === $live() && ['failed'] === array_column(StagedPull::$records, 'state')
);
StagedPull::$nested = null;
$scene($old + $inner, $new);
$original = $live();
$log = $plain([]);
$keep = $newPull()->pullNode($node);
$t->check(
    'the pull: the images cannot be read: nothing is asked, recorded or changed, and the log says why',
    [10] === $keep && $original === $live() && [] === StagedMaster::$requests && [] === StagedPull::$records
    && 1 === count(preg_grep('/Image Win11: Waiting: could not check /', $log))
    && 1 === count(preg_grep('/Image Win11: .*images table is gone/', $log))
);

ImagePull::$fetcher = null;
$t->finish();
