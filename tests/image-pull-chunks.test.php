<?php
/**
 * A storage node builds a file of an HTTPS pull from chunks it holds
 * (#2668, phase A2 of #2331).
 *
 * The REAL FOG\Service\ImagePull loop runs with the REAL child
 * (packages/service/FOGSyncReplicator/imagepull.php) as a subprocess, over a
 * temporary ftppath with real chunk indexes (ImageChunker). Only the HTTP is
 * stubbed, at the fetcher seam: a fake master that checks each MAC, serves
 * op=index and answers Range requests.
 *
 * Covered:
 *
 *  1. a generation 2 pull takes most chunks locally and downloads only the
 *     changed ones, by Range requests (bytes asserted);
 *  2. chunks from another image of the node, in order after this image's;
 *  3. each fallback ends as a correct whole file or the existing failure,
 *     never a wrong file: no master index, other chunk parameters, a stale
 *     local index, a malformed master index (gap, overlap, oversize chunk,
 *     wrong sum, wrong header size or sha256, over the byte cap), a 200 to a
 *     Range request, a wrong Content-Range, a short range body, a FIFO and a
 *     symlink as a source, a corrupt local chunk, a final hash mismatch;
 *  4. keepalives: a slow scan under a clock seam, with the real child and the
 *     daemon's stall timer at 1 s; and the child in process;
 *  5. the child's frame checks;
 *  6. memory: the daemon never holds the master index whole; the child
 *     raises memory_limit into free RAM for a large need-set, and refuses
 *     (whole download) when neither fits.
 *
 * Each whole download asserts its one reason line, including "nolocal" for
 * a current local index that shares no chunk.
 *
 * Usage: php tests/image-pull-chunks.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-pull-chunks');

use FOG\Service\ImagePull;
use FOG\Util\ImageChunker;
use FOG\Util\ImageIntegrity;

$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) {
    return [];
};

$t = new FogChecks();
$script = dirname(__DIR__) . '/packages/service/FOGSyncReplicator/imagepull.php';
require_once $script;

/**
 * The daemon with every seam the test drives.
 */
class ChunkPull extends ImagePull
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

    public static $images = [];
    public static $ids = [10];
    public static $records = [];
    public static $command = null;
    public static $script = '';
    public static $max = null;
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
        return 10 === $imageID;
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
        return self::$images[$imageID] ?? null;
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
    }
    protected function record(int $imageID, int $nodeID, array $values): void
    {
        self::$records[] = $values;
    }
    protected function indexMax(): int
    {
        return self::$max ?? parent::indexMax();
    }
    protected function childCommand(): array
    {
        return self::$command ?? [PHP_BINARY, self::$script];
    }
}
ChunkPull::$script = $script;

$reserved = tempnam(sys_get_temp_dir(), 'fog-image-chunks-');
$work = $reserved . '.d';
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
register_shutdown_function(function () use ($work, $rmTree, $reserved) {
    $rmTree($work);
    @unlink($reserved);
});
$root = $work . '/images';
$masterRoot = $work . '/master';

/**
 * The fake master.
 */
class ChunkMaster
{
    /** @var array<string, string> path => bytes */
    public static $files = [];
    /** @var array<string, string> path => the .idx bytes the master serves */
    public static $idx = [];
    /** @var array each request: op, path, range */
    public static $requests = [];
    /** @var callable|null fn(string $path, int $s, int $e, string $full): ?array [status, body, headers] */
    public static $rangeHook = null;
    /** @var int how many body pieces a refused 200 was handed before the abort */
    public static $piecesOf200 = 0;
}
ImagePull::$fetcher = function (string $url, array $opt, callable $onBody) {
    parse_str((string)(parse_url($url)['query'] ?? ''), $q);
    $headers = [];
    foreach ($opt[CURLOPT_HTTPHEADER] as $h) {
        list($k, $v) = explode(': ', $h, 2);
        $headers[$k] = $v;
    }
    $range = $opt[CURLOPT_RANGE] ?? null;
    ChunkMaster::$requests[] = ['op' => $q['op'], 'path' => $q['path'] ?? '', 'range' => $range];
    $mac = hash_hmac(
        'sha256',
        "content\n" . $q['op'] . "\n" . $q['imageid'] . "\n" . $q['nodeid'] . "\n" . ($q['path'] ?? '')
        . "\n" . $headers['X-FOG-Node-Id'] . "\n" . $headers['X-FOG-Node-Time'],
        'lab-only-node-secret'
    );
    if (!hash_equals($mac, $headers['X-FOG-Node-Mac'] ?? '')) {
        return ['status' => 401, 'error' => ''];
    }
    $out = [404, 'Not found', []];
    $path = (string)($q['path'] ?? '');
    if ('manifest' === $q['op']) {
        $files = [];
        foreach (ChunkMaster::$files as $p => $c) {
            $files[] = ['path' => (string)$p, 'size' => strlen($c), 'sha256' => hash('sha256', $c)];
        }
        $out = [200, json_encode(['image' => 10, 'generation' => 4, 'files' => $files]), []];
    } elseif ('index' === $q['op']) {
        if (isset(ChunkMaster::$idx[$path])) {
            $out = [200, ChunkMaster::$idx[$path], []];
        }
    } elseif (isset(ChunkMaster::$files[$path])) {
        $full = ChunkMaster::$files[$path];
        if (null === $range) {
            $out = [200, $full, []];
        } else {
            list($s, $e) = array_map('intval', explode('-', $range));
            $out = (ChunkMaster::$rangeHook ? (ChunkMaster::$rangeHook)($path, $s, $e, $full) : null)
                ?? [206, substr($full, $s, $e - $s + 1), ['content-range' => "bytes $s-$e/" . strlen($full)]];
        }
    }
    list($status, $body, $respHeaders) = $out;
    // Piece by piece, never a copy of the body, so a large index stays one string.
    for ($at = 0; $at < strlen($body); $at += 4096) {
        $piece = substr($body, $at, 4096);
        if (!$onBody($piece, $status)) {
            if (200 === $status && null !== $range) {
                ChunkMaster::$piecesOf200++;
            }
            return ['status' => $status, 'error' => 'Failure writing output to destination', 'headers' => $respHeaders];
        }
        if (200 === $status && null !== $range) {
            ChunkMaster::$piecesOf200++;
        }
    }
    return ['status' => $status, 'error' => '', 'headers' => $respHeaders];
};

// Deterministic bytes: the same seed gives the same file.
$bytes = function (string $seed, int $n) {
    $out = '';
    for ($i = 0; strlen($out) < $n; $i++) {
        $out .= hash('sha256', $seed . $i, true);
    }
    return substr($out, 0, $n);
};
$gen1 = $bytes('gen1', 1536 * 1024);
$gen2 = substr($gen1, 0, 700000) . $bytes('changed', 60000) . substr($gen1, 760000);
$indexOf = function (string $rootDir, string $folder, string $path) {
    (new ImageChunker($rootDir))->indexFile($folder, $path);
    return (string)file_get_contents($rootDir . '/.chunks/index/' . $folder . '/' . $path . '.idx');
};
$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fogproject', 'dir' => '/home/fogproject'];
$log = [];
$newPull = function () use (&$log, $account, $script) {
    return new ChunkPull($account, '/usr/bin/setpriv', [], $script, function ($line) use (&$log) {
        $log[] = $line;
    });
};
$node = (object)['id' => 7, 'name' => 'node7', 'ip' => '10.0.0.7', 'ftppath' => $root, 'storagegroupID' => 1];
/**
 * A clean scene: an empty node, a master holding $masterFiles with real
 * indexes, no hooks.
 */
$scene = function (array $masterFiles) use ($rmTree, $work, $root, $masterRoot, $indexOf, &$log) {
    $rmTree($work);
    mkdir($root, 0755, true);
    mkdir($masterRoot . '/img', 0755, true);
    $log = [];
    ChunkMaster::$files = $masterFiles;
    ChunkMaster::$idx = [];
    ChunkMaster::$requests = [];
    ChunkMaster::$rangeHook = null;
    ChunkMaster::$piecesOf200 = 0;
    foreach ($masterFiles as $p => $c) {
        file_put_contents($masterRoot . '/img/' . $p, $c);
        ChunkMaster::$idx[$p] = $indexOf($masterRoot, 'img', $p);
    }
    ChunkPull::$records = [];
    ChunkPull::$command = null;
    ChunkPull::$max = null;
    ChunkPull::$ids = [10];
    ChunkPull::$images = [
        10 => ['name' => 'Win11', 'path' => 'win11', 'generation' => 4],
        11 => ['name' => 'Win10', 'path' => 'win10', 'generation' => 1]
    ];
};
/** A node file, with its index. */
$nodeFile = function (string $folder, string $path, string $content, bool $index = true) use ($root, $indexOf) {
    @mkdir(dirname($root . '/' . $folder . '/' . $path), 0755, true);
    file_put_contents($root . '/' . $folder . '/' . $path, $content);
    if ($index) {
        $indexOf($root, $folder, $path);
    }
};
$pass = function ($pull = null) use ($newPull, $node) {
    ($pull ?? $newPull())->run([$node]);
};
$last = function () {
    $r = end(ChunkPull::$records);
    return false === $r ? [] : $r;
};
$ranges = function () {
    return array_values(array_filter(ChunkMaster::$requests, function ($r) {
        return 'file' === $r['op'] && null !== $r['range'];
    }));
};
$wholes = function () {
    return array_values(array_filter(ChunkMaster::$requests, function ($r) {
        return 'file' === $r['op'] && null === $r['range'];
    }));
};
$rangeBytes = function () use ($ranges) {
    $n = 0;
    foreach ($ranges() as $r) {
        list($s, $e) = array_map('intval', explode('-', $r['range']));
        $n += $e - $s + 1;
    }
    return $n;
};
$onDisk = function (string $path) use ($root) {
    clearstatcache();
    $f = $root . '/win11/' . $path;
    return is_file($f) && !is_link($f) ? (string)file_get_contents($f) : null;
};
$chunkLine = function () use (&$log) {
    foreach ($log as $l) {
        if (1 === preg_match('/^ \* Image Win11: (\S+) built from chunks: (\d+) taken locally, (\d+) downloaded, (\d+) of (\d+) bytes downloaded$/', $l, $m)) {
            return array_map('intval', array_slice($m, 2));
        }
    }
    return null;
};
$verified = function () use ($last) {
    return ImageIntegrity::VERIFIED === ($last()['state'] ?? null);
};
// The one log line that names why chunk mode was skipped, by reason.
$reasons = [
    'nolocal' => 'this node has no usable local chunk index for it',
    'noindex' => 'the master has no usable chunk index for it',
    'refused' => 'the chunk index of the master was refused',
    'abandoned' => 'a Range answer could not be used',
    'mismatch' => 'the copy built from chunks did not match',
];
$whyLines = function () use (&$log) {
    return array_values(preg_grep('/^ \* Image Win11: d1p1\.img downloaded whole: /', $log));
};
$whyIs = function (string $reason) use ($reasons, $whyLines) {
    return [' * Image Win11: d1p1.img downloaded whole: ' . $reasons[$reason]] === $whyLines();
};

// ---------------------------------------------------------------------------
// 1. Generation 2 over generation 1.
// ---------------------------------------------------------------------------
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
$pass();
$line = $chunkLine();
$t->check('gen 2: the file is the master file, Verified', $gen2 === $onDisk('d1p1.img') && $verified());
$t->check(
    'gen 2: most chunks are local, and only a few are downloaded',
    null !== $line && $line[0] > 10 && $line[1] >= 1 && $line[1] <= 6
);
$t->check(
    'gen 2: the bytes downloaded are the bytes of the Range requests, a fraction of the file',
    null !== $line && $line[2] === $rangeBytes() && $line[3] === strlen($gen2)
    && $rangeBytes() > 0 && $rangeBytes() < strlen($gen2) / 4
);
$t->check(
    'gen 2: the master got the manifest, one index request and Range requests only, never a whole file',
    ['manifest', 'index'] === array_column(array_slice(ChunkMaster::$requests, 0, 2), 'op')
    && [] === $wholes() && count($ranges()) >= 1
);
$t->check(
    'gen 2: one log line for the file, and the pass summary',
    1 === count(preg_grep('/built from chunks/', $log))
    && ' * Image Win11: pulled over HTTPS, 1 fetched, 0 kept' === end($log)
);
$t->check('gen 2: chunk mode worked, so no line says why a file came whole', [] === $whyLines());
$t->check('gen 2: .fog-pull is empty afterward', [] === array_diff((array)scandir($root . '/.fog-pull'), ['.', '..']));

// ---------------------------------------------------------------------------
// 2. A source from another image.
// ---------------------------------------------------------------------------
$scene(['d1p1.img' => $gen2]);
$nodeFile('win10', 'd1p1.img', $gen1);
ChunkPull::$ids = [10, 11];
$pass();
$line = $chunkLine();
$t->check(
    'another image: chunks come from it, the file is the master file',
    $gen2 === $onDisk('d1p1.img') && $verified() && null !== $line && $line[0] > 10 && [] === $wholes()
);
$t->check('another image: its own file is untouched', $gen1 === file_get_contents($root . '/win10/d1p1.img'));
// This image's own earlier copy comes first, and a file of the same image
// with another name comes before another image's file.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'other.img', $gen1);
$nodeFile('win10', 'd1p1.img', $bytes('unrelated', 400000));
ChunkPull::$ids = [10, 11];
$pass();
$line = $chunkLine();
$t->check(
    'another file of the same image is a source; an unrelated image adds nothing',
    $gen2 === $onDisk('d1p1.img') && null !== $line && $line[0] > 10
);
$t->check('the other file of the image is deleted (the manifest does not name it, the pull ends)', null === $onDisk('other.img'));

// ---------------------------------------------------------------------------
// 3. Fallbacks.
// ---------------------------------------------------------------------------
$whole = function (string $label, string $reason) use ($t, $gen2, $onDisk, $verified, $wholes, $ranges, $chunkLine, $whyIs) {
    $t->check(
        "$label: the file is the master file, Verified, and it came whole",
        $gen2 === $onDisk('d1p1.img') && $verified() && 1 === count($wholes()) && [] === $ranges()
        && null === $chunkLine()
    );
    $t->check("$label: one log line says why ($reason)", $whyIs($reason));
};
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
unset(ChunkMaster::$idx['d1p1.img']);
$pass();
$whole('no master index', 'noindex');

// The master's index is valid and the node has a current index, but no
// local chunk is shared: the line names the node, not the master's index.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', str_repeat("\x5a", strlen($gen1)));
$pass();
$whole('a current local index that shares no chunk', 'nolocal');

$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
ChunkMaster::$idx['d1p1.img'] = str_replace('"mask_bits":16', '"mask_bits":15', ChunkMaster::$idx['d1p1.img']);
$pass();
$whole('other chunk parameters on the master', 'refused');

$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
touch($root . '/win11/d1p1.img', time() - 9999);
$pass();
$whole('a stale local index', 'nolocal');
$t->check(
    'a stale local index: no index request is made',
    [] === array_filter(ChunkMaster::$requests, function ($r) {
        return 'index' === $r['op'];
    })
);

// A malformed master index. The child must refuse it before any Range
// request: the final hash would also catch most of them, so no Range request
// is the check that the index guard itself ran.
$idxLines = function (string $idx) {
    return explode("\n", rtrim($idx, "\n"));
};
$bad = [
    'a gap' => function ($l) {
        unset($l[2]);
        return array_values($l);
    },
    'an overlap' => function ($l) {
        $f = explode(' ', $l[2]);
        $f[0] = (string)((int)$f[0] - 1);
        $l[2] = implode(' ', $f);
        return $l;
    },
    'an oversize chunk' => function ($l) {
        $f = explode(' ', $l[1]);
        $f[1] = (string)(ImageChunker::MAX_SIZE + 1);
        $l[1] = implode(' ', $f);
        return $l;
    },
    'a zero length chunk' => function ($l) {
        $f = explode(' ', $l[1]);
        $f[1] = '0';
        $l[1] = implode(' ', $f);
        return $l;
    },
    // Contiguous, and the sum is right: only the length bound refuses these.
    'a merged chunk over MAX_SIZE, contiguous and summing right' => function ($l) {
        $head = array_shift($l);
        $off = null;
        $len = 0;
        $n = 0;
        while ($len <= ImageChunker::MAX_SIZE && $n < count($l)) {
            $f = explode(' ', $l[$n]);
            $off = $off ?? $f[0];
            $len += (int)$f[1];
            $n++;
        }
        return array_merge([$head, $off . ' ' . $len . ' ' . str_repeat('c', 64)], array_slice($l, $n));
    },
    'an empty chunk inserted, contiguous and summing right' => function ($l) {
        $f = explode(' ', $l[2]);
        array_splice($l, 2, 0, [$f[0] . ' 0 ' . str_repeat('c', 64)]);
        return $l;
    },
    'a wrong sum (one chunk short)' => function ($l) {
        array_pop($l);
        return $l;
    },
    'a line that is not a chunk line' => function ($l) {
        $l[3] = 'junk';
        return $l;
    },
    'another header size' => function ($l) {
        $l[0] = preg_replace('/"size":\d+/', '"size":1', $l[0]);
        return $l;
    },
    'another header sha256' => function ($l) {
        $l[0] = preg_replace('/"sha256":"[0-9a-f]{64}"/', '"sha256":"' . str_repeat('a', 64) . '"', $l[0]);
        return $l;
    },
    'another header format' => function ($l) {
        $l[0] = str_replace('"format":1', '"format":2', $l[0]);
        return $l;
    },
];
foreach ($bad as $label => $mutate) {
    $scene(['d1p1.img' => $gen2]);
    $nodeFile('win11', 'd1p1.img', $gen1);
    ChunkMaster::$idx['d1p1.img'] = implode("\n", $mutate($idxLines(ChunkMaster::$idx['d1p1.img']))) . "\n";
    $pass();
    $t->check(
        "a master index with $label: refused, no Range request, the file comes whole and right",
        $gen2 === $onDisk('d1p1.img') && $verified() && [] === $ranges() && 1 === count($wholes())
        && null === $chunkLine() && $whyIs('refused')
    );
}
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
ChunkPull::$max = 200;
$pass();
$whole('a master index over the byte cap', 'noindex');

// A 200 to a Range request: aborted at its first body piece.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
ChunkMaster::$rangeHook = function ($path, $s, $e, $full) {
    return [200, $full, []];
};
$pass();
$t->check(
    'a 200 to a Range request: aborted at the first body piece, the file comes whole and right',
    1 === ChunkMaster::$piecesOf200 && $gen2 === $onDisk('d1p1.img') && $verified()
    && 1 === count($ranges()) && 1 === count($wholes()) && null === $chunkLine() && $whyIs('abandoned')
);
// A wrong Content-Range, a short body, a 206 with another start.
foreach ([
    'a Content-Range of other bytes' => function ($path, $s, $e, $full) {
        return [206, substr($full, $s, $e - $s + 1), ['content-range' => 'bytes ' . ($s + 1) . '-' . ($e + 1) . '/' . strlen($full)]];
    },
    'a Content-Range of another total' => function ($path, $s, $e, $full) {
        return [206, substr($full, $s, $e - $s + 1), ['content-range' => "bytes $s-$e/" . (strlen($full) + 1)]];
    },
    'no Content-Range' => function ($path, $s, $e, $full) {
        return [206, substr($full, $s, $e - $s + 1), []];
    },
    'a short range body' => function ($path, $s, $e, $full) {
        return [206, substr($full, $s, $e - $s), ['content-range' => "bytes $s-$e/" . strlen($full)]];
    },
    'a long range body' => function ($path, $s, $e, $full) {
        return [206, substr($full, $s, $e - $s + 2) . 'x', ['content-range' => "bytes $s-$e/" . strlen($full)]];
    },
    'a 416' => function ($path, $s, $e, $full) {
        return [416, 'range', []];
    },
] as $label => $hook) {
    $scene(['d1p1.img' => $gen2]);
    $nodeFile('win11', 'd1p1.img', $gen1);
    ChunkMaster::$rangeHook = $hook;
    $pass();
    $t->check(
        "$label: abandoned after one Range request, the file comes whole and right",
        $gen2 === $onDisk('d1p1.img') && $verified() && 1 === count($ranges()) && 1 === count($wholes())
        && null === $chunkLine() && $whyIs('abandoned')
    );
}

// A final hash mismatch: a 206 with right headers and wrong bytes. The whole
// retry is once; a second mismatch is the existing failure.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
ChunkMaster::$rangeHook = function ($path, $s, $e, $full) {
    $b = substr($full, $s, $e - $s + 1);
    $b[0] = chr(ord($b[0]) ^ 1);
    return [206, $b, ['content-range' => "bytes $s-$e/" . strlen($full)]];
};
$pass();
$t->check(
    'a final hash mismatch: no wrong file; one whole retry gives the right file',
    $gen2 === $onDisk('d1p1.img') && $verified() && 1 === count($wholes()) && null === $chunkLine()
    && $whyIs('mismatch')
);
$t->check(
    'a final hash mismatch: the range was asked, once for each run, before the retry',
    count($ranges()) >= 1 && 'file' === end(ChunkMaster::$requests)['op'] && null === end(ChunkMaster::$requests)['range']
);
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
$wholeBad = $gen2;
$wholeBad[5] = chr(ord($wholeBad[5]) ^ 1);
ChunkMaster::$rangeHook = function ($path, $s, $e, $full) {
    $b = substr($full, $s, $e - $s + 1);
    $b[0] = chr(ord($b[0]) ^ 1);
    return [206, $b, ['content-range' => "bytes $s-$e/" . strlen($full)]];
};
$pull = $newPull();
$realFetcher = ImagePull::$fetcher;
ImagePull::$fetcher = (function ($inner) use ($wholeBad) {
    return function (string $url, array $opt, callable $onBody) use ($inner, $wholeBad) {
        parse_str((string)(parse_url($url)['query'] ?? ''), $q);
        if ('file' === $q['op'] && !isset($opt[CURLOPT_RANGE])) {
            // The whole retry is corrupt too.
            ChunkMaster::$requests[] = ['op' => 'file', 'path' => $q['path'], 'range' => null];
            foreach (str_split($wholeBad, 4096) as $p) {
                $onBody($p, 200);
            }
            return ['status' => 200, 'error' => '', 'headers' => []];
        }
        return $inner($url, $opt, $onBody);
    };
})(ImagePull::$fetcher);
$pass($pull);
ImagePull::$fetcher = $realFetcher;
$t->check(
    'a second mismatch (the whole retry too): Failed with the existing message; the old file stays, no wrong file',
    ImageIntegrity::FAILED === ($last()['state'] ?? null)
    && 'The file does not match the manifest' === ($last()['message'] ?? null)
    && $gen1 === $onDisk('d1p1.img') && 1 === count($wholes())
);

// A source that cannot be used safely.
$scene(['d1p1.img' => $gen2]);
mkdir($root . '/win10', 0755, true);
$nodeFile('win10', 'real.img', $gen1);
posix_mkfifo($root . '/win10/fifo.img', 0644);
copy($root . '/.chunks/index/win10/real.img.idx', $root . '/.chunks/index/win10/fifo.img.idx');
unlink($root . '/win10/real.img');
unlink($root . '/.chunks/index/win10/real.img.idx');
ChunkPull::$ids = [10, 11];
$t0 = microtime(true);
$pass();
$t->check(
    'a FIFO as the only source: skipped without blocking, the file comes whole and right',
    microtime(true) - $t0 < 20 && $gen2 === $onDisk('d1p1.img') && $verified() && [] === $ranges()
    && 1 === count($wholes())
);
$scene(['d1p1.img' => $gen2]);
mkdir($root . '/win10', 0755, true);
// The index is current for the link's target, so only the refusal to follow
// the link keeps it out.
$nodeFile('win10', 'seed.img', $gen1);
rename($root . '/win10/seed.img', $work . '/outside.img');
rename($root . '/.chunks/index/win10/seed.img.idx', $root . '/.chunks/index/win10/link.img.idx');
symlink($work . '/outside.img', $root . '/win10/link.img');
ChunkPull::$ids = [10, 11];
$pass();
$t->check(
    'a symlink as the only source: skipped and left in place, the file comes whole and right',
    is_link($root . '/win10/link.img') && $gen2 === $onDisk('d1p1.img') && $verified() && [] === $ranges()
    && 1 === count($wholes())
);

// A corrupt local chunk: the index looks fresh (the size and the mtime of the
// file are kept), so only the chunk's own sha256 catches it.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
$mtime = filemtime($root . '/win11/d1p1.img');
$fh = fopen($root . '/win11/d1p1.img', 'r+');
fseek($fh, 100000);
fwrite($fh, 'CORRUPT-LOCAL-BYTES');
fclose($fh);
touch($root . '/win11/d1p1.img', $mtime);
$pass();
$line = $chunkLine();
$t->check(
    'a corrupt local chunk: that chunk is downloaded, the file is right, and it was not a mismatch retry',
    $gen2 === $onDisk('d1p1.img') && $verified() && null !== $line && [] === $wholes()
    && $line[2] === $rangeBytes() && $line[2] > 0
);
$t->check(
    'a corrupt local chunk: a Range request covers the corrupt offset',
    1 <= count(array_filter($ranges(), function ($r) {
        list($s, $e) = array_map('intval', explode('-', $r['range']));
        return $s <= 100000 && $e >= 100000;
    }))
);

// ---------------------------------------------------------------------------
// 4. Keepalives.
// ---------------------------------------------------------------------------
// The real child in a wrapper that sets the clock seam: each clock read takes
// 40 ms and counts as 20 s, so a scan of this file is minutes on the clock
// and seconds on the wall. The daemon's stall timer is 1 s.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
$pull = $newPull();
$pull->setStall(1);
ChunkPull::$command = [PHP_BINARY, '-r',
    'require ' . var_export($script, true) . ';'
    . ' $c = new ImagePullChild(STDIN, STDOUT); $t = 0;'
    . ' $c->clock = function () use (&$t) { usleep(40000); $t += 20; return $t; };'
    . ' exit($c->run());'];
$t0 = microtime(true);
$pass($pull);
$t->check(
    'a slow scan with keepalives: not killed at a 1 s stall limit, the file is right, Verified',
    microtime(true) - $t0 > 1.5 && $gen2 === $onDisk('d1p1.img') && $verified() && null !== $chunkLine()
);
// The child in process: hashing lines at least every 60 clock seconds.
$runChild = function (array $job, string $tail, callable $setup) {
    $in = fopen('php://temp', 'w+');
    fwrite($in, json_encode(['job' => $job], JSON_UNESCAPED_SLASHES) . "\n" . $tail);
    rewind($in);
    $out = fopen('php://temp', 'w+');
    $child = new ImagePullChild($in, $out);
    $setup($child);
    $code = $child->run();
    rewind($out);
    $lines = array_map(function ($l) {
        return json_decode($l, true);
    }, array_values(array_filter(explode("\n", (string)stream_get_contents($out)))));
    return [$code, $lines];
};
$entry = function ($path, $c) {
    return ['path' => $path, 'size' => strlen($c), 'sha256' => hash('sha256', $c)];
};
$classFile = (string)realpath((new \ReflectionClass(ImageChunker::class))->getFileName());
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
$job = [
    'image' => 10, 'root' => $root, 'folder' => 'win11', 'manifest' => [$entry('d1p1.img', $gen2)], 'cached' => [],
    'sources' => [['folder' => 'win11']], 'class' => $classFile
];
list($code, $lines) = $runChild($job, '', function ($child) {
    $now = 1000;
    $child->clock = function () use (&$now) {
        return $now += 30;
    };
});
$hashing = array_filter($lines, function ($l) {
    return isset($l['hashing']);
});
$listed = array_values(array_filter($lines, function ($l) {
    return isset($l['listed']);
}));
$t->check(
    'the child lists a chunked path and sends hashing lines while it scans (clock +30 s a read)',
    0 === $code && count($hashing) >= 2 && ['d1p1.img'] === ($listed[0]['chunked'] ?? null)
);
list($code, $lines) = $runChild(
    ['sources' => []] + $job,
    '',
    function ($child) {
    }
);
$t->check(
    'the child with no sources: no chunked key in listed (the plain protocol)',
    ['listed' => 1] === end($lines)
);
// The class check needs a process with no ImageChunker loaded.
$proc = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
fwrite($pipes[0], json_encode(['job' => ['class' => '/etc/passwd'] + $job]) . "\n");
fclose($pipes[0]);
$replyLines = array_filter(explode("\n", (string)stream_get_contents($pipes[1])));
fclose($pipes[1]);
proc_close($proc);
$t->check(
    'the child ignores a class file that is not ImageChunker.php: no chunked key, no crash',
    [] !== $replyLines && ['listed' => 1] === json_decode((string)end($replyLines), true)
);

// ---------------------------------------------------------------------------
// 5. The child's frame checks.
// ---------------------------------------------------------------------------
$frameCases = [
    'a chunked frame for a path that was not announced' => json_encode(['chunked' => 'zz.img', 'size' => 5, 'index' => 3]) . "\nabc",
    'a chunked frame with another size' => json_encode(['chunked' => 'd1p1.img', 'size' => 5, 'index' => 3]) . "\nabc",
    'a chunked frame over the index cap' => json_encode(['chunked' => 'd1p1.img', 'size' => strlen($gen2), 'index' => ImageChunker::INDEX_MAX + 1]) . "\n",
    'a chunked frame with no index bytes' => json_encode(['chunked' => 'd1p1.img', 'size' => strlen($gen2), 'index' => 0]) . "\n",
];
foreach ($frameCases as $label => $tail) {
    list($code, $lines) = $runChild($job, $tail, function ($child) {
    });
    $t->check(
        "the child: $label fails the job",
        ['failed' => 'The image pull helper got a frame it did not ask for'] === end($lines)
    );
}
// A second chunked frame for one path, after a refusal, is refused.
$one = json_encode(['chunked' => 'd1p1.img', 'size' => strlen($gen2), 'index' => 1]) . "\nx";
list($code, $lines) = $runChild($job, $one . $one, function ($child) {
});
$t->check(
    'the child: an index that is not valid is refused, and a second chunked frame for the path fails',
    1 === count(array_filter($lines, function ($l) {
        return ['refused' => 'd1p1.img'] === $l;
    }))
    && ['failed' => 'The image pull helper got a frame it did not ask for'] === end($lines)
);
list($code, $lines) = $runChild(
    $job,
    json_encode(['chunked' => 'd1p1.img', 'size' => strlen($gen2), 'index' => 100]) . "\nshort",
    function ($child) {
    }
);
$t->check('the child: an index that ends inside its frame exits 3', 3 === $code);
$tmpLeft = glob($root . '/.fog-pull/10/*');
$t->check('the child: nothing is left in the temporary folder after that', [] === $tmpLeft || false === $tmpLeft);

// ---------------------------------------------------------------------------
// 6. Memory: a large index is never held whole (PHP CLI's memory_limit is
//    128M); the child raises memory_limit into free RAM for a large need-set,
//    and a need-set that fits in neither means the whole download.
// ---------------------------------------------------------------------------
// The daemon spools the index to a stream and copies it to the child in
// pieces. A 16 MiB index (not a valid one: the child refuses it, so the file
// comes whole) must not raise the daemon's peak memory by anything near its
// size. A copy held as a string, and joined to the frame header, raises it by
// twice the size.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
ChunkMaster::$idx['d1p1.img'] = str_repeat('J', 16 * 1048576);
$base = memory_get_usage();
$pass();
$rise = memory_get_peak_usage() - $base;
$t->check(
    'a 16 MiB master index: the daemon peak memory rises by less than 8 MiB (the index is never held whole)',
    $rise < 8 * 1048576
);
$whole('a 16 MiB master index the child refuses', 'refused');

// The child: a need-set that does not fit in the headroom is refused, with no
// Range request, and the file still arrives whole and right.
$scene(['d1p1.img' => $gen2]);
$nodeFile('win11', 'd1p1.img', $gen1);
$idx = ChunkMaster::$idx['d1p1.img'];
$idxLineCount = substr_count($idx, "\n");
$idxFrame = json_encode(['chunked' => 'd1p1.img', 'size' => strlen($gen2), 'index' => strlen($idx)]) . "\n" . $idx;
$need = (int)ceil($idxLineCount * ImagePullChild::NEED_ENTRY_BYTES / ImagePullChild::HEADROOM_USABLE);
$fetches = function (array $lines) {
    return array_filter($lines, function ($l) {
        return isset($l['fetch']);
    });
};
list($code, $lines) = $runChild($job, $idxFrame, function ($child) {
});
$t->check(
    'the child with the real headroom: the need-set is built, and a Range is asked for',
    [] !== $fetches($lines)
);
list($code, $lines) = $runChild($job, $idxFrame, function ($child) use ($need) {
    $child->headroom = function () use ($need) {
        return $need + 1;
    };
});
$t->check('the child: a headroom just over the estimate builds the need-set', [] !== $fetches($lines));
list($code, $lines) = $runChild($job, $idxFrame, function ($child) use ($need) {
    $child->headroom = function () use ($need) {
        return $need - 2;
    };
    $child->memAvailable = function () {
        return 0;
    };
});
$t->check(
    'the child: a headroom just under the estimate, and no free RAM to raise into, refuses the file, with no Range request',
    in_array(['refused' => 'd1p1.img'], $lines, true) && [] === $fetches($lines)
);
// Runs $fn under a memory_limit of $limit, and always puts the old one back.
$withLimit = function (string $limit, callable $fn) {
    $was = (string)ini_get('memory_limit');
    ini_set('memory_limit', $limit);
    try {
        return $fn();
    } finally {
        ini_set('memory_limit', $was);
    }
};
// Over the headroom but well inside the free RAM: the file is still built
// from chunks. Without the raise, every image file over about 35 GB would
// come whole on a stock 128M CLI.
list($lines, $keptAt) = $withLimit('512M', function () use ($runChild, $job, $idxFrame, $need) {
    list(, $lines) = $runChild($job, $idxFrame, function ($child) use ($need) {
        $child->headroom = function () use ($need) {
            return $need - 2;
        };
        $child->memAvailable = function () use ($need) {
            return (int)ceil($need / ImagePullChild::MEM_AVAILABLE_SHARE) + 1;
        };
    });
    return [$lines, ini_get('memory_limit')];
});
$t->check(
    'the child: over the headroom but inside the free RAM, the need-set is built, and a limit above the target is never lowered',
    [] !== $fetches($lines) && '512M' === $keptAt
);
// A real raise, with a real need-set over the start limit: 120000 chunks of a
// valid (synthetic) master index, a start limit 4 MiB above the memory in
// use. Those entries hold about 12 MB for real, so without the raise the
// child refuses or dies. With it, the need-set is built and no local chunk
// matches (nolocal), in a process whose limit was raised past the start.
$bigLines = 120000;
$bigSize = $bigLines * 16384;
$bigSha = hash('sha256', 'synthetic');
$bigIdx = json_encode([
    'format' => 1, 'params' => ImageChunker::params(), 'file' => 'd1p1.img',
    'size' => $bigSize, 'mtime' => 1, 'sha256' => $bigSha,
]) . "\n";
for ($i = 0; $i < $bigLines; $i++) {
    $bigIdx .= ($i * 16384) . ' 16384 ' . hash('sha256', 'c' . $i) . "\n";
}
$bigJob = ['manifest' => [['path' => 'd1p1.img', 'size' => $bigSize, 'sha256' => $bigSha]]] + $job;
// A fresh process: in this one, the allocator still holds pools freed by the
// sections above, so a need-set can fit without growing real usage. The
// frame is read from a file, so the index is never a string in that process.
$bigIn = (string)tempnam(sys_get_temp_dir(), 'fog-2668-big-');
file_put_contents(
    $bigIn,
    json_encode(['job' => $bigJob], JSON_UNESCAPED_SLASHES) . "\n"
    . json_encode(['chunked' => 'd1p1.img', 'size' => $bigSize, 'index' => strlen($bigIdx)]) . "\n" . $bigIdx
);
unset($bigIdx);
$bigOut = (string)shell_exec(
    escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
        'require ' . var_export($script, true) . ';'
        . ' $in = fopen(' . var_export($bigIn, true) . ', "rb");'
        . ' $out = fopen("php://temp", "w+");'
        . ' $start = memory_get_usage(true) + (4 << 20);'
        . ' ini_set("memory_limit", (string)$start);'
        . ' $c = new ImagePullChild($in, $out);'
        . ' $c->memAvailable = function () { return 1 << 30; };'
        . ' $c->run();'
        . ' rewind($out);'
        . ' echo json_encode(["start" => $start, "after" => (int)ini_get("memory_limit"),'
        . ' "nolocal" => false !== strpos((string)stream_get_contents($out), "\"nolocal\"")]);'
    ) . ' 2>/dev/null'
);
@unlink($bigIn);
$big = json_decode($bigOut, true);
$t->check(
    'the child: a real need-set over the start limit is built (nolocal) after a real raise of memory_limit',
    is_array($big) && true === $big['nolocal'] && $big['after'] > $big['start']
);
// The raise itself: a limit 8 MiB above the memory in use, and a need-set
// estimate of 12 MB (60000 lines), which needs 16 MB with the margin. Only
// the decision runs here; no need-set is allocated.
$gate = new \ReflectionMethod(ImagePullChild::class, '_reserveNeed');
$gate->setAccessible(true);
$low = memory_get_usage(true) + (8 << 20);
list($fits, $raisedTo) = $withLimit((string)$low, function () use ($gate) {
    $raiser = new ImagePullChild(STDIN, STDOUT);
    $raiser->memAvailable = function () {
        return 1 << 30;
    };
    return [$gate->invoke($raiser, 60000), (int)ini_get('memory_limit')];
});
$t->check(
    'the child: a need-set over memory_limit but inside the free RAM raises memory_limit above the old one',
    true === $fits && $raisedTo > $low
);
list($fits, $stayed) = $withLimit((string)$low, function () use ($gate) {
    $raiser = new ImagePullChild(STDIN, STDOUT);
    $raiser->memAvailable = function () {
        return 0;
    };
    return [$gate->invoke($raiser, 60000), (int)ini_get('memory_limit')];
});
$t->check(
    'the child: with no free RAM to raise into, the need-set does not fit and memory_limit is unchanged',
    false === $fits && $stayed === $low
);
// The real pass: the child is told it has 1000 bytes and no free RAM.
ChunkPull::$command = [PHP_BINARY, '-r',
    'require ' . var_export($script, true) . ';'
    . ' $c = new ImagePullChild(STDIN, STDOUT);'
    . ' $c->headroom = function () { return 1000; };'
    . ' $c->memAvailable = function () { return 0; };'
    . ' exit($c->run());'];
$pass();
$whole('a need-set over the memory headroom and the free RAM', 'refused');
// The default headroom reads the memory_limit the process started with, so a
// later raise does not widen it.
$unlimited = $withLimit('-1', function () {
    return ((new ImagePullChild(STDIN, STDOUT))->headroom)();
});
list($limited, $afterRaise) = $withLimit('256M', function () {
    $probe = new ImagePullChild(STDIN, STDOUT);
    $limited = ($probe->headroom)();
    ini_set('memory_limit', '1G');
    return [$limited, ($probe->headroom)()];
});
$t->check(
    'the default headroom: no limit is PHP_INT_MAX; 256M is 256M less the memory in use',
    PHP_INT_MAX === $unlimited && $limited > 0 && $limited < 256 * 1048576
    && $limited > 200 * 1048576
);
$t->check('the default headroom: a raise after start does not widen it', $afterRaise < 256 * 1048576);

ImagePull::$fetcher = null;
$t->finish();
