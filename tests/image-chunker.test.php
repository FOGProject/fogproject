<?php
/**
 * The chunk index of each stored image file (#2487, phase A1 of #2331).
 *
 * FOG\Util\ImageChunker cuts an image file, as stored, into content-defined
 * chunks and records them in <ftppath>/.chunks/index/<image path>/<file>.idx:
 * a JSON header line, then one "<offset> <length> <sha256>" line per chunk.
 * chunk-index.php runs it as the storage account, never as root, and
 * FOGImageVerify starts that script in the background through setpriv. This
 * pins:
 *
 *  1. The chunker: a golden vector, equal to a plain per-byte reading of the
 *     spec; an insert changes at most 3 chunks; the size limits.
 *  2. The index: the line format, the tiling and the read-back by offset,
 *     the rebuild of a stale header, no chunk object, the skip of an
 *     unchanged file (no open), the stat rule, the sweep, the three symlink
 *     refusals, a streaming reader that holds no whole index, and a FIFO in
 *     place of a file (no blocking open).
 *  3. chunk-index.php: run as a plain process with no FOG config, the class
 *     path check, and A19 (a): the root guard and its place in the file.
 *  4. FOGImageVerify: the real startChunkIndex(), reapChunkIndex(),
 *     _chunkIndexNode(), _chunkIndexSweep() and _commonOutput(), lifted into
 *     a test class: A19 (b) (setpriv as the storage account), the refusals,
 *     one child at a time, the reap, escaped log lines, the sweep at the end
 *     of the pass and in turn by node, an end-to-end launch of the real
 *     script, the real _chunkIndexScript(); the choice of the image; and
 *     source checks of where the hook is and is not.
 *  5. The reserved name .chunks in Image::save().
 *
 * Two cases are regression pins that passed before this change, and say so:
 * SyncPathRules::normalize() refuses .chunks, and getFilesize() and walk() of
 * an image folder are unchanged when <ftppath>/.chunks exists.
 *
 * Usage: php tests/image-chunker.test.php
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

// The memory case runs in a fresh process: the peak of this one is already
// high from the 16 MiB inputs, so it could not show the reader's growth.
if ('--memory-case' === ($argv[1] ?? '')) {
    require $argv[2];
    $chunker = new \FOG\Util\ImageChunker($argv[3]);
    $before = memory_get_peak_usage();
    $count = 0;
    $sum = 0;
    foreach ($chunker->entries('mem', 'big.img') as $entry) {
        $count++;
        $sum += $entry[1];
    }
    echo $count . ' ' . $sum . ' ' . (memory_get_peak_usage() - $before) . "\n";
    exit(0);
}
// The FIFO case runs in its own process too: a blocking open would hang it,
// and the parent kills it at a deadline.
if ('--fifo-case' === ($argv[1] ?? '')) {
    require $argv[2];
    $chunker = new \FOG\Util\ImageChunker(dirname($argv[3]), function ($line) {
    });
    try {
        foreach ($chunker->chunks($argv[3]) as $chunk) {
        }
        echo "read\n";
    } catch (\RuntimeException $e) {
        echo "refused\n";
    }
    exit(0);
}
// The same for the public header read: a FIFO in place of the .idx.
if ('--idx-fifo-case' === ($argv[1] ?? '')) {
    require $argv[2];
    $header = \FOG\Util\ImageChunker::readIndexHeader($argv[3], 'img', 'f.img');
    echo null === $header ? "null\n" : "read\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-chunker');
$db = FogTestHarness::fakeDb();

use FOG\Service\ImageVerify;
use FOG\Util\ImageChunker;

$t = new FogChecks();
$repo = dirname(__DIR__);
$classFile = $repo . '/packages/web/src/Util/ImageChunker.php';
$script = $repo . '/packages/service/lib/chunk-index.php';
$verifySrc = $repo . '/packages/web/src/Service/ImageVerify.php';
$asRoot = function_exists('posix_geteuid') && 0 === posix_geteuid();

// Not the harness's own fog-image-chunker-<pid>, which boot() made.
$work = sys_get_temp_dir() . '/fog-chunk-work-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($work, 0700, true)) {
    fwrite(STDERR, "cannot create $work\n");
    exit(1);
}
$work = realpath($work);
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($work);
});
FogTestHarness::setStatic('ImageVerify', 'log', $work . '/imageverify.log');

/**
 * The test input of the brief: sha256($prefix . $n), raw, for n = 0, 1, ...
 */
function seeded(string $prefix, int $bytes): string
{
    $out = '';
    for ($n = 0; strlen($out) < $bytes; $n++) {
        $out .= hash('sha256', $prefix . $n, true);
    }
    return substr($out, 0, $bytes);
}

/**
 * Writes a file, making its folder.
 */
function put(string $path, string $data): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    file_put_contents($path, $data);
}

/**
 * The chunks as the brief words them, one byte at a time with no shortcut,
 * so the optimized loop of the class is checked against the text.
 */
function referenceChunks(string $data): array
{
    $gear = [];
    for ($i = 0; $i < 256; $i++) {
        $gear[$i] = unpack('N', substr(hash('sha256', 'fog-cdc-v1-' . $i, true), 0, 4))[1];
    }
    $out = [];
    $start = 0;
    $h = 0;
    $n = strlen($data);
    for ($i = 0; $i < $n; $i++) {
        $len = $i - $start + 1;
        if ($len < 16384) {
            continue;
        }
        $h = (($h << 1) + $gear[ord($data[$i])]) & 0xffffffff;
        if (0 === ($h & 0xffff) || 262144 === $len) {
            $out[] = [$start, $len, hash('sha256', substr($data, $start, $len))];
            $start = $i + 1;
            $h = 0;
        }
    }
    if ($start < $n) {
        $out[] = [$start, $n - $start, hash('sha256', substr($data, $start))];
    }
    return $out;
}

/**
 * Every chunk of a file, and the whole-file sha256 the generator returns.
 */
function chunksOf(ImageChunker $chunker, string $path): array
{
    $gen = $chunker->chunks($path);
    $list = iterator_to_array($gen, false);
    return [$list, $gen->getReturn()];
}

/**
 * The files below a folder, relative, sorted; links listed, not followed.
 *
 * @phpstan-impure
 */
function filesBelow(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            $out[] = substr($entry->getPathname(), strlen($dir) + 1);
        }
    }
    sort($out);
    return $out;
}

/**
 * A chunker whose log lines are kept, and whose opens are counted.
 */
class CountingChunker extends ImageChunker
{
    /** @var int */
    public $opens = 0;
    /** @var string[] */
    public $lines = [];

    public function __construct(string $root)
    {
        parent::__construct(
            $root,
            function ($line) {
                $this->lines[] = $line;
            }
        );
    }

    protected function openFile(string $path)
    {
        $this->opens++;
        return parent::openFile($path);
    }
}

/**
 * A chunker that changes the file at the one point between the two stats.
 */
class ChangingChunker extends CountingChunker
{
    /** @var string 'touch' or 'append' */
    public $how = 'touch';

    protected function afterChunking(string $path): void
    {
        if ('touch' === $this->how) {
            touch($path, filemtime($path) - 100);
        } else {
            file_put_contents($path, 'x', FILE_APPEND);
        }
    }
}

/**
 * Rewrites the header line of an index, keeping the chunk lines.
 */
function rewriteHeader(string $idx, callable $change): void
{
    $lines = explode("\n", (string)file_get_contents($idx));
    $header = json_decode($lines[0], true);
    $lines[0] = json_encode($change($header), JSON_UNESCAPED_SLASHES);
    file_put_contents($idx, implode("\n", $lines));
}

$params = ['seed' => 'fog-cdc-v1-', 'mask_bits' => 16, 'min' => 16384, 'max' => 262144];

// ---------------------------------------------------------------------------
// 1. The chunker.
// ---------------------------------------------------------------------------
$plain = new CountingChunker($work);
$golden = seeded('fog-cdc-test-', 1048576);
put($work . '/in/golden.bin', $golden);
// Pinned from the first correct run. The boundaries and the hashes are the
// on-disk format: any change here needs a new FORMAT.
$goldenChunks = [
    [0, 54309, '243c7c4b80214ad2822f95513906a220fc89785c31242708c01e57f68c41551d'],
    [54309, 107398, 'bf915a75c6465b3df52fffad8ad70ceecca0a6f2f8fe8ce9aa05cb3a8099b606'],
    [161707, 72952, '6d057605c6d8925e30786041605c839f76ec1cdfd69b2d22bd35ad5fbf84741d'],
    [234659, 63276, 'd425263b6a9a49b646b795f4084998bd88992ab3e695542f94d442665287f1b5'],
    [297935, 90468, '06d8f7a5cf6373c453e4b93b9692f04afd3516ab86534e20bfdb329b034868b9'],
    [388403, 118574, 'fa244ca64594a5a77767f2a1becdfe12e0028de31c69a8d3bea0ac3315b96eb4'],
    [506977, 217828, '15fc98ab5d0072ba68d6426c5004f20f352024e0e2fee9d4754f083ffff76262'],
    [724805, 262144, '6706dfcaa279c170593bc875ad0212eedc438b3ea3dc1b42f3d6c1033832d4a0'],
    [986949, 35126, 'afc0e28caea4abc3ff4fcb1455595ca3574a344589dd05edb284eb1b5b91543e'],
    [1022075, 26501, '9a1c0a53be776038c923aec334613875fb3d2164124deeedf2908aed2ec14b89'],
];
list($got, $whole) = chunksOf($plain, $work . '/in/golden.bin');
$t->check('golden vector: the pinned boundaries and sha256 values', $goldenChunks === $got);
$t->check('golden vector: the generator returns the whole-file sha256', hash('sha256', $golden) === $whole);
$t->check('golden vector: the class equals a per-byte reading of the spec', referenceChunks($golden) === $got);

// Across a block boundary (1 MiB): a run of zeros gives 256 KiB chunks, and
// one of them crosses the boundary at 2 MiB.
$mixed = seeded('fog-cdc-mixed-', 1150000) . str_repeat("\0", 1250000) . seeded('fog-cdc-tail-', 200000);
put($work . '/in/mixed.bin', $mixed);
list($mixedChunks) = chunksOf($plain, $work . '/in/mixed.bin');
$t->check('a file over the 1 MiB read size: the class equals the per-byte reading', referenceChunks($mixed) === $mixedChunks);
$t->check(
    'a run of zeros cuts at the 256 KiB limit',
    count(array_filter($mixedChunks, function ($c) {
        return 262144 === $c[1];
    })) >= 4
);
put($work . '/in/zero.bin', str_repeat("\0", 1048576));
list($zeroChunks) = chunksOf($plain, $work . '/in/zero.bin');
$t->check(
    'a 1 MiB file of zeros is four 256 KiB chunks',
    [0, 262144, 524288, 786432] === array_column($zeroChunks, 0)
        && [262144] === array_values(array_unique(array_column($zeroChunks, 1)))
);

$big = seeded('fog-cdc-test-', 16 * 1048576);
$inserted = substr($big, 0, 8 * 1048576) . seeded('fog-cdc-insert-', 4096) . substr($big, 8 * 1048576);
put($work . '/in/big.bin', $big);
put($work . '/in/inserted.bin', $inserted);
list($bigChunks) = chunksOf($plain, $work . '/in/big.bin');
list($insChunks) = chunksOf($plain, $work . '/in/inserted.bin');
unset($big, $inserted);
$oldShas = array_column($bigChunks, 2);
$newShas = array_column($insChunks, 2);
$t->check(
    'insert 4 KiB at 8 MiB of 16 MiB: at most 3 chunks change, and every other chunk keeps its sha256',
    count($bigChunks) > 100
        && count(array_diff($newShas, $oldShas)) >= 1
        && count(array_diff($newShas, $oldShas)) <= 3
        && count(array_diff($oldShas, $newShas)) <= 3
);

$sizesOk = true;
foreach ([$got, $mixedChunks, $zeroChunks, $bigChunks, $insChunks] as $list) {
    foreach ($list as $i => $c) {
        if ($c[1] > 262144 || ($c[1] < 16384 && $i !== count($list) - 1)) {
            $sizesOk = false;
        }
    }
}
$t->check('no chunk is shorter than 16 KiB but the last, and none is longer than 256 KiB', $sizesOk);
$t->check('isSupported() is true on 64-bit PHP only', (8 === PHP_INT_SIZE) === ImageChunker::isSupported());

// ---------------------------------------------------------------------------
// 2. The index.
// ---------------------------------------------------------------------------
$root = $work . '/root1';
put($root . '/imgA/d1p1.img', $mixed);
put($root . '/imgA/d1.mbr', seeded('fog-cdc-mbr-', 512));
put($root . '/imgA/empty.img', '');
$chunker = new CountingChunker($root);
$headers = [];
foreach (['d1p1.img', 'd1.mbr', 'empty.img'] as $file) {
    $headers[$file] = $chunker->indexFile('imgA', $file);
}
$idx = $root . '/.chunks/index/imgA/d1p1.img.idx';
$lines = explode("\n", rtrim((string)file_get_contents($idx), "\n"));
$header = json_decode($lines[0], true);
clearstatcache();
$t->check(
    'the index is .chunks/index/<image path>/<file>.idx, and indexFile() returns its header',
    is_file($idx) && $header === $headers['d1p1.img']
);
$t->check(
    'the header line: format 1, the chunker params, file, size, mtime and the whole-file sha256',
    1 === $header['format'] && $params === $header['params']
        && 'd1p1.img' === $header['file']
        && filesize($root . '/imgA/d1p1.img') === $header['size']
        && filemtime($root . '/imgA/d1p1.img') === $header['mtime']
        && hash_file('sha256', $root . '/imgA/d1p1.img') === $header['sha256']
        && ['format', 'params', 'file', 'size', 'mtime', 'sha256'] === array_keys($header)
);
$t->check(
    'every next line is "<offset> <length> <sha256hex>"',
    count($lines) === count($mixedChunks) + 1
        && count(preg_grep('/^\d+ \d+ [0-9a-f]{64}$/D', array_slice($lines, 1))) === count($mixedChunks)
        && implode(' ', $mixedChunks[0]) === $lines[1]
);
$entries = iterator_to_array($chunker->entries('imgA', 'd1p1.img'), false);
$tiles = count($entries) > 0;
$expect = 0;
$fh = fopen($root . '/imgA/d1p1.img', 'rb');
foreach ($entries as $e) {
    fseek($fh, $e[0]);
    if ($e[0] !== $expect || hash('sha256', (string)fread($fh, $e[1])) !== $e[2]) {
        $tiles = false;
    }
    $expect += $e[1];
}
fclose($fh);
$t->check(
    'the index tiles the file: contiguous from 0, the lengths sum to size, and each range read by offset has its sha256',
    $tiles && $expect === $header['size']
);
$t->check(
    'a file below the minimum is one chunk; an empty file has a header and no chunk',
    1 === count(iterator_to_array($chunker->entries('imgA', 'd1.mbr'), false))
        && 512 === $headers['d1.mbr']['size']
        && [] === iterator_to_array($chunker->entries('imgA', 'empty.img'), false)
        && hash('sha256', '') === $headers['empty.img']['sha256']
);

// An index longer than one write buffer, as every image above about 60 MiB
// has: the chunk lines go out in more than one write, each line once.
$bigRoot = $work . '/root-big';
$bigFile = $bigRoot . '/imgB/d1p1.img';
mkdir(dirname($bigFile), 0755, true);
$bigOut = fopen($bigFile, 'wb');
for ($n = 0, $block = ''; $n < 80 * 32768; $n++) {
    $block .= hash('sha256', 'fog-cdc-big-' . $n, true);
    if (strlen($block) >= 1048576) {
        fwrite($bigOut, $block);
        $block = '';
    }
}
fclose($bigOut);
$bigHeader = (new ImageChunker($bigRoot))->indexFile('imgB', 'd1p1.img');
$bigNext = 0;
$bigTiles = true;
foreach ((new ImageChunker($bigRoot))->entries('imgB', 'd1p1.img') as $e) {
    $bigTiles = $bigTiles && $e[0] === $bigNext;
    $bigNext += $e[1];
}
clearstatcache();
$t->check(
    'an index longer than one write buffer tiles an 80 MiB file: each chunk line once, in order, and the whole-file sha256',
    is_array($bigHeader) && $bigTiles && 80 * 1048576 === $bigNext
        && filesize($bigRoot . '/.chunks/index/imgB/d1p1.img.idx') > ImageChunker::WRITE_BUFFER + 512
        && hash_file('sha256', $bigFile) === $bigHeader['sha256']
);
// The tree is RAM on some boxes: free it now, not at the end.
unlink($bigFile);

// An unchanged file: the header line answers, the file is not opened.
$opens = $chunker->opens;
$again = $chunker->indexFile('imgA', 'd1p1.img');
$t->check(
    'indexFile() on an unchanged file returns the index and does not call openFile()',
    $opens === $chunker->opens && $again === $header && 3 === $opens
);
$t->check('needsIndex() is false for a current index', false === $chunker->needsIndex('imgA', 'd1p1.img'));

// A stale header is rebuilt, and opens the file once.
$stale = [
    'params differ' => function ($h) {
        $h['params']['min'] = 16385;
        return $h;
    },
    'format differs' => function ($h) {
        $h['format'] = 2;
        return $h;
    },
    'sha256 all zeros' => function ($h) {
        $h['sha256'] = str_repeat('0', 64);
        return $h;
    },
    'size differs' => function ($h) {
        $h['size']++;
        return $h;
    },
    'mtime differs' => function ($h) {
        $h['mtime']--;
        return $h;
    },
];
foreach ($stale as $why => $change) {
    rewriteHeader($idx, $change);
    $needs = $chunker->needsIndex('imgA', 'd1p1.img');
    $opens = $chunker->opens;
    $rebuilt = $chunker->indexFile('imgA', 'd1p1.img');
    $t->check(
        "an index whose $why is stale: needsIndex() says so, and indexFile() rebuilds it",
        $needs && $opens + 1 === $chunker->opens && $header === $rebuilt
            && $header === json_decode((string)fgets(fopen($idx, 'rb')), true)
    );
}
$t->check('none of that logged an error', 0 === $chunker->errorCount());

// The stat rule: a change between the two stats writes nothing.
foreach (['touch', 'append'] as $how) {
    $statRoot = $work . '/stat-' . $how;
    put($statRoot . '/img/d1p2.img', seeded('fog-cdc-stat-', 300000));
    $changing = new ChangingChunker($statRoot);
    $changing->how = $how;
    $result = $changing->indexFile('img', 'd1p2.img');
    $t->check(
        "stat rule ($how): a file that changes during the read gets no index, no .idx and no .tmp, and returns null",
        null === $result && [] === filesBelow($statRoot . '/.chunks/index/img')
            && 0 === $changing->errorCount() && 1 === count($changing->lines)
    );
    $later = (new CountingChunker($statRoot))->indexFile('img', 'd1p2.img');
    $t->check(
        "stat rule ($how): the next call on the unchanged file writes the index",
        is_array($later) && ['d1p2.img.idx'] === filesBelow($statRoot . '/.chunks/index/img')
            && filesize($statRoot . '/img/d1p2.img') === $later['size']
    );
}

// The sweep.
$sweepRoot = $work . '/root-sweep';
put($sweepRoot . '/imgS/a.img', seeded('fog-cdc-a-', 40000));
put($sweepRoot . '/imgS/b.img', seeded('fog-cdc-b-', 40000));
put($work . '/outside-sweep/target.idx', 'not an index');
$sweeper = new CountingChunker($sweepRoot);
$sweeper->indexFile('imgS', 'a.img');
$sweeper->indexFile('imgS', 'b.img');
unlink($sweepRoot . '/imgS/b.img');
$ix = $sweepRoot . '/.chunks/index';
$old = time() - 7200;
foreach ([
    'imgS/a.img.idx.999.tmp' => $old,
    'imgS/a.img.idx.998.tmp' => time(),
    'imgS/notes.txt' => $old,
    'x.bak' => $old,
    'gone/ghost.img.idx' => $old,
] as $name => $mtime) {
    put($ix . '/' . $name, 'x');
    touch($ix . '/' . $name, $mtime);
}
symlink($work . '/outside-sweep/target.idx', $ix . '/imgS/evil.idx');
symlink($work . '/outside-sweep', $ix . '/linked');
$deleted = $sweeper->sweep();
$t->check(
    'sweep() deletes the index of a gone file, a .tmp older than an hour, and nothing else',
    3 === $deleted
        && [
            'imgS/a.img.idx',
            'imgS/a.img.idx.998.tmp',
            'imgS/evil.idx',
            'imgS/notes.txt',
            'linked',
            'x.bak',
        ] === filesBelow($ix)
);
$t->check(
    'sweep() follows no link: the target of a linked .idx and a linked folder stays, and a link is passed over, not refused',
    is_file($work . '/outside-sweep/target.idx') && is_link($ix . '/imgS/evil.idx')
        && 0 === $sweeper->errorCount()
);
$all = filesBelow($sweepRoot . '/.chunks');
$t->check(
    'no chunk object: after indexFile() and sweep() every file under .chunks is index/**/*.idx (the test planted the rest)',
    [] === array_values(array_filter(
        filesBelow($root . '/.chunks'),
        function ($f) {
            return 1 !== preg_match('#^index/.+\.idx$#', $f);
        }
    ))
        && in_array('index/imgS/a.img.idx', $all, true)
);

// The three symlink refusals: .chunks, index, and a folder below index.
$links = [
    '.chunks' => '.chunks',
    'index' => '.chunks/index',
    'an index subfolder' => '.chunks/index/img',
];
foreach ($links as $what => $at) {
    $lroot = $work . '/link-' . md5($at);
    $outside = $work . '/outside-' . md5($at);
    put($lroot . '/img/f.img', seeded('fog-cdc-link-', 30000));
    // The planted index of a gone file, which a followed link would delete.
    $planted = $outside . ('.chunks' === $at ? '/index/img' : ('.chunks/index' === $at ? '/img' : '')) . '/gone.img.idx';
    put($planted, 'x');
    if (!is_dir(dirname($lroot . '/' . $at))) {
        mkdir(dirname($lroot . '/' . $at), 0755, true);
    }
    symlink($outside, $lroot . '/' . $at);
    $before = filesBelow($outside);
    $lc = new CountingChunker($lroot);
    $made = $lc->indexFile('img', 'f.img');
    $swept = $lc->sweep();
    $t->check(
        "a $what that is a symlink is refused: nothing is written or deleted through it",
        null === $made && 0 === $swept && $before === filesBelow($outside)
            && is_file($planted) && 0 === $lc->opens && $lc->errorCount() > 0
            && count(preg_grep('/^Chunk index path refused: /', $lc->lines)) > 0
    );
}

// A link that stays inside .chunks passes the realpath() check of the parent,
// so only the is_link() check refuses it.
$inRoot = $work . '/link-inside';
put($inRoot . '/img/f.img', seeded('fog-cdc-link-', 30000));
mkdir($inRoot . '/.chunks/index/real', 0755, true);
symlink($inRoot . '/.chunks/index/real', $inRoot . '/.chunks/index/img');
$ic = new CountingChunker($inRoot);
$t->check(
    'an index subfolder that is a link to another folder inside .chunks is refused too',
    null === $ic->indexFile('img', 'f.img') && [] === filesBelow($inRoot . '/.chunks/index/real')
        && 1 === $ic->errorCount()
);

// A path that is not valid is refused: empty, a .. part, the index itself.
$pc = new CountingChunker($root);
$t->check(
    'an image path or a file that is empty, holds .., or starts with .chunks is refused',
    null === $pc->indexFile('', 'd1p1.img')
        && null === $pc->indexFile('imgA/../imgA', 'd1p1.img')
        && null === $pc->indexFile('imgA', '../imgA/d1p1.img')
        && null === $pc->indexFile('.chunks/index', 'x.idx')
        && 0 === $pc->opens && 4 === $pc->errorCount()
);

// The streaming reader, in its own process (see the top of this file).
$memRoot = $work . '/root-mem';
$memIdx = $memRoot . '/.chunks/index/mem/big.img.idx';
put($memIdx, '');
$out = fopen($memIdx, 'wb');
fwrite($out, json_encode([
    'format' => 1, 'params' => $params, 'file' => 'big.img',
    'size' => 200000 * 65536, 'mtime' => 1, 'sha256' => str_repeat('a', 64),
], JSON_UNESCAPED_SLASHES) . "\n");
$batch = '';
for ($i = 0; $i < 200000; $i++) {
    $batch .= ($i * 65536) . ' 65536 ' . hash('sha256', (string)$i) . "\n";
    if (0 === $i % 5000) {
        fwrite($out, $batch);
        $batch = '';
    }
}
fwrite($out, $batch);
fclose($out);
$memOut = [];
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --memory-case '
    . escapeshellarg($classFile) . ' ' . escapeshellarg($memRoot),
    $memOut,
    $memRc
);
$mem = explode(' ', (string)($memOut[0] ?? ''));
$t->check(
    'the streaming reader reads a 200,000-line index with less than 8 MiB of peak growth',
    0 === $memRc && '200000' === $mem[0] && (string)(200000 * 65536) === ($mem[1] ?? '')
        && (int)($mem[2] ?? PHP_INT_MAX) < 8 * 1048576
);

// A FIFO in place of a file (the account owns the tree, so it can swap one
// in after a stat): the open does not block, and the read refuses it.
$fifoDir = $work . '/root-fifo';
mkdir($fifoDir);
$fifo = $fifoDir . '/d1p1.img';
exec('mkfifo ' . escapeshellarg($fifo), $mkOut, $mkRc);
$fifoProc = proc_open(
    [PHP_BINARY, __FILE__, '--fifo-case', $classFile, $fifo],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $fifoPipes
);
$fifoEnded = false;
for ($i = 0; $i < 200; $i++) {
    if (!proc_get_status($fifoProc)['running']) {
        $fifoEnded = true;
        break;
    }
    usleep(50000);
}
if (!$fifoEnded) {
    proc_terminate($fifoProc, 9);
}
$fifoOut = (string)stream_get_contents($fifoPipes[1]);
fclose($fifoPipes[1]);
proc_close($fifoProc);
$t->check(
    'a FIFO in place of an image file: the chunker neither blocks on the open nor reads it',
    0 === $mkRc && $fifoEnded && "refused\n" === $fifoOut
);

// The public header read and path (ContentEndpoint op=index uses them).
$pubRoot = $work . '/root-public';
put($pubRoot . '/img/sub/f.img', seeded('fog-cdc-pub-', 70000));
$pubMade = (new CountingChunker($pubRoot))->indexFile('img/', 'sub/f.img');
$pubIdx = realpath($pubRoot) . '/.chunks/index/img/sub/f.img.idx';
$pubHeader = ImageChunker::readIndexHeader($pubRoot, 'img', 'sub/f.img');
$t->check(
    'indexPath() and readIndexHeader() give the path and header indexFile() wrote',
    null !== $pubMade && $pubIdx === ImageChunker::indexPath($pubRoot, 'img', 'sub/f.img')
        && $pubHeader === $pubMade
);
$t->check(
    'readIndexHeader() is null when there is no index, and indexPath() still names the path',
    null === ImageChunker::readIndexHeader($pubRoot, 'img', 'sub/none.img')
        && null === ImageChunker::readIndexHeader($pubRoot, 'nope', 'f.img')
        && null === ImageChunker::indexPath($pubRoot, 'nope', 'f.img')
);
$t->check(
    'indexPath() and readIndexHeader() refuse a path that is empty, holds .., or starts with .chunks',
    null === ImageChunker::indexPath($pubRoot, '', 'f.img')
        && null === ImageChunker::indexPath($pubRoot, 'img', '../img/sub/f.img')
        && null === ImageChunker::readIndexHeader($pubRoot, 'img/../img', 'sub/f.img')
        && null === ImageChunker::readIndexHeader($pubRoot, '.chunks/index', 'x')
);
// The same three symlink refusals as indexFile(): .chunks, index, a subfolder.
foreach ($links as $what => $at) {
    $lroot = $work . '/pub-link-' . md5($at);
    $outside = $work . '/pub-outside-' . md5($at);
    // A valid index sits behind the link, so only the link check can refuse.
    put($outside . '/img/f.img', seeded('fog-cdc-publink-', 30000));
    $made = (new CountingChunker($outside))->indexFile('img', 'f.img');
    mkdir(dirname($lroot . '/' . $at), 0755, true);
    // The link target holds a full index tree below it, as the real root would.
    $target = '.chunks' === $at ? $outside . '/.chunks' : ('.chunks/index' === $at
        ? $outside . '/.chunks/index' : $outside . '/.chunks/index/img');
    symlink($target, $lroot . '/' . $at);
    $ok = null !== $made && null === ImageChunker::readIndexHeader($lroot, 'img', 'f.img')
        && null === ImageChunker::indexPath($lroot, 'img', 'f.img');
    $t->check("readIndexHeader() and indexPath() refuse $what that is a symlink", $ok);
}
// A link that stays inside .chunks passes the parent check: only is_link() refuses it.
$inLink = $work . '/pub-link-inside';
put($inLink . '/img/f.img', seeded('fog-cdc-publink-', 30000));
(new CountingChunker($inLink))->indexFile('img', 'f.img');
$inReal = realpath($inLink) . '/.chunks/index';
rename($inReal . '/img', $inReal . '/real');
symlink($inReal . '/real', $inReal . '/img');
$t->check(
    'readIndexHeader() and indexPath() refuse an index subfolder that links to another folder inside .chunks',
    null === ImageChunker::readIndexHeader($inLink, 'img', 'f.img')
        && null === ImageChunker::indexPath($inLink, 'img', 'f.img')
);
$linkFile = $work . '/pub-link-file';
put($linkFile . '/img/f.img', seeded('fog-cdc-publink-', 30000));
(new CountingChunker($linkFile))->indexFile('img', 'f.img');
$linkIdx = realpath($linkFile) . '/.chunks/index/img/f.img.idx';
rename($linkIdx, $linkIdx . '.real');
symlink($linkIdx . '.real', $linkIdx);
$t->check(
    'readIndexHeader() and indexPath() refuse an .idx that is a symlink',
    null === ImageChunker::readIndexHeader($linkFile, 'img', 'f.img')
        && null === ImageChunker::indexPath($linkFile, 'img', 'f.img')
);
// A FIFO in place of the .idx, in its own process: a blocking open would hang.
$idxFifoRoot = $work . '/root-idx-fifo';
mkdir($idxFifoRoot . '/.chunks/index/img', 0755, true);
exec('mkfifo ' . escapeshellarg($idxFifoRoot . '/.chunks/index/img/f.img.idx'), $mkOut2, $mkRc2);
$idxFifoProc = proc_open(
    [PHP_BINARY, __FILE__, '--idx-fifo-case', $classFile, $idxFifoRoot],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $idxFifoPipes
);
$idxFifoEnded = false;
for ($i = 0; $i < 200; $i++) {
    if (!proc_get_status($idxFifoProc)['running']) {
        $idxFifoEnded = true;
        break;
    }
    usleep(50000);
}
if (!$idxFifoEnded) {
    proc_terminate($idxFifoProc, 9);
}
$idxFifoOut = (string)stream_get_contents($idxFifoPipes[1]);
fclose($idxFifoPipes[1]);
proc_close($idxFifoProc);
$t->check(
    'readIndexHeader() with a FIFO in place of the .idx returns null and does not block',
    0 === $mkRc2 && $idxFifoEnded && "null\n" === $idxFifoOut
);

// Source checks of the class.
$cls = (string)file_get_contents($classFile);
$t->check(
    'ImageChunker.php: one json_decode(), of the header line from a bounded fgets(), and no file() or file_get_contents()',
    1 === preg_match_all('/\bjson_decode\s*\(/', $cls)
        && false !== strpos(FogTestHarness::liftMethod($classFile, '_decodeHeader'), 'json_decode($line, true)')
        && 0 === preg_match('/(?<![\w>:$\\\\])file\(|\bfile_get_contents\(/', $cls)
        && 0 === preg_match('/\bfgets\s*\(\s*\$\w+\s*\)/', $cls)
);
$t->check(
    'ImageChunker.php: strict types, no mt_rand()/mt_srand(), and it requires no other file',
    1 === preg_match('/^<\?php\s+\/\*\*.*?\*\/\s*declare\(strict_types=1\);/s', $cls)
        && 0 === preg_match('/\bmt_s?rand\s*\(/', $cls)
        && 0 === preg_match('/^\s*(require|include)(_once)?[\s(]/m', $cls)
);

// ---------------------------------------------------------------------------
// 3. chunk-index.php as a plain process, with no FOG config in reach.
// ---------------------------------------------------------------------------
/**
 * Runs chunk-index.php with a clean environment; returns [exit, stderr].
 */
function runScript(string $script, array $args, string $cwd): array
{
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'ic-err-');
    $proc = proc_open(
        array_merge([PHP_BINARY, $script], $args),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        $cwd,
        ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C']
    );
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($proc);
    $stderr = (string)file_get_contents($errFile);
    @unlink($errFile);
    return [$status, $stdout . $stderr];
}

$procRoot = $work . '/root-proc';
put($procRoot . '/imgP/d1p1.img', seeded('fog-cdc-proc-', 200000));
put($procRoot . '/imgP/d1.mbr', seeded('fog-cdc-mbr-', 512));
list($rc, $err) = runScript($script, [$classFile, $procRoot, 'index', 'imgP', 'd1p1.img', 'd1.mbr'], $work);
if ($asRoot) {
    $t->check(
        'chunk-index.php as root (A19 a): exits non-zero with the refusal, and writes nothing',
        0 !== $rc && false !== strpos($err, 'Chunk index refuses to run as root')
            && !file_exists($procRoot . '/.chunks')
    );
} else {
    $t->check(
        'chunk-index.php runs as a plain process with the class path as argv 1 and no FOG config: index',
        0 === $rc && '' === $err
            && ['d1.mbr.idx', 'd1p1.img.idx'] === filesBelow($procRoot . '/.chunks/index/imgP')
    );
    unlink($procRoot . '/imgP/d1.mbr');
    list($rc, $err) = runScript($script, [$classFile, $procRoot, 'sweep'], $work);
    $t->check(
        'chunk-index.php: sweep',
        0 === $rc && '' === $err && ['d1p1.img.idx'] === filesBelow($procRoot . '/.chunks/index/imgP')
    );
    list($rc, $err) = runScript($script, [$classFile, $procRoot, 'index', 'imgP', '../etc/passwd'], $work);
    $t->check(
        'chunk-index.php: a refusal is one line on stderr and a non-zero exit',
        1 === $rc && 1 === preg_match('/^Chunk index path refused: [^\n]*\n$/D', $err)
    );
}
$freshRoot = $work . '/root-fresh';
put($freshRoot . '/imgP/d1p1.img', 'x');
copy($classFile, $work . '/Other.php');
put($work . '/fake/src/Util/.keep', '');
symlink($classFile, $work . '/fake/src/Util/ImageChunker.php');
foreach ([
    'a class path not ending in /src/Util/ImageChunker.php' => $work . '/Other.php',
    'a class path that is a link' => $work . '/fake/src/Util/ImageChunker.php',
    'a relative class path' => 'packages/web/src/Util/ImageChunker.php',
] as $what => $path) {
    list($rc, $err) = runScript($script, [$path, $freshRoot, 'index', 'imgP', 'd1p1.img'], $repo);
    $t->check(
        "chunk-index.php refuses $what and writes nothing",
        2 === $rc && false !== strpos($err, 'Chunk index class file refused')
            && !file_exists($freshRoot . '/.chunks')
    );
}
list($rc) = runScript($script, [$classFile, $freshRoot, 'mkdir'], $work);
$t->check('chunk-index.php refuses an unknown command', 2 === $rc && !file_exists($freshRoot . '/.chunks'));

$t->check('A19 (a): isRoot() is true for euid 0 and false for 1000', ImageChunker::isRoot(0) && !ImageChunker::isRoot(1000));
$src = (string)file_get_contents($script);
$guard = strpos($src, '\FOG\Util\ImageChunker::isRoot(');
$firstWrite = preg_match('/\b(mkdir|fopen|file_put_contents|rename|unlink)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)
    ? $m[0][1] : PHP_INT_MAX;
$t->check(
    'A19 (a): the root guard is the first statement after the require, before any mkdir, fopen, file_put_contents, rename or unlink',
    false !== $guard && $guard < $firstWrite
        && 1 === preg_match('/\nrequire \$classFile;\n(?:\/\/[^\n]*\n)*if \(\\\\FOG\\\\Util\\\\ImageChunker::isRoot\(/', $src)
);
$t->check(
    'chunk-index.php requires no file but the class file and, beside it, ImageArchiveStore.php for an archive mode or CaptureLeftovers.php for capture-drop (so it reads no FOG config)',
    3 === preg_match_all('/^\s*(require|include)(_once)?[\s(]/m', $src)
        && 1 === preg_match('/\n    require \$leftoversFile;\n/', $src)
        && 1 === preg_match('/\$leftoversFile = dirname\(\$classFile\) \. \'\/CaptureLeftovers\.php\';/', $src)
        && 1 === preg_match('/\nrequire \$classFile;\n/', $src)
        && 1 === preg_match('/\n    require \$archiveFile;\n/', $src)
        && 1 === preg_match('/\$archiveFile = dirname\(\$classFile\) \. \'\/ImageArchiveStore\.php\';/', $src)
);

// ---------------------------------------------------------------------------
// 4. FOGImageVerify: the real startChunkIndex(), reapChunkIndex(),
//    _chunkIndexNode(), _chunkIndexSweep() and _commonOutput().
// ---------------------------------------------------------------------------
$serviceSrc = $repo . '/packages/web/src/Service/FOGService.php';
eval(
    "namespace FOGTestChunk;\n"
    . "use FOG\\Util\\CaptureLeftovers;\n"
    . "use FOG\\Util\\ImageChunker;\n"
    . "class Image { public function __construct(\$id) {} public static function foldersInside(\$path, \$id) { return []; } }\n"
    . "class StorageNode { public static function lockImageFiles(...\$args) { return static function () {}; } }\n"
    . "class PDODB { public static function isConnected() { return true; } }\n"
    . "class ImageVerificationManager { public function dbNow() { return ''; } }\n"
    // The sweep of a pool: tests/image-archive-pool-sweep-db.test.php.
    . "class StoragePaths { public static function archivePools(array \$ids) { return ['own' => [], 'extra' => []]; } }\n"
    . "class Svc {\n"
    . "    const IDLE_TICK_CAP = 5;\n"
    . "    public function waitDbReady() {}\n"
    . "    public \$chunkIndexProc = null;\n"
    . "    private \$startingIndex = null;\n"
    . "    private \$verifiedPlacements = [];\n"
    . "    public \$chunkIndexFailed = [];\n"
    . "    public \$restoreFollow = null;\n"
    . "    public \$_chunkSweepDue = [];\n"
    . "    public \$_chunkSweepLast = [0, 0];\n"
    . "    public \$_chunk32Logged = false;\n"
    . "    public static \$log = [];\n"
    . "    public static \$runAs = null;\n"
    . "    public static \$setpriv = null;\n"
    . "    public static \$script = '';\n"
    . "    public static \$nodes = [];\n"
    . "    public static \$targets = [];\n"
    . "    public static \$settings = ['IMAGEVERIFYGLOBALENABLED' => 1, 'IMAGECHUNKINDEX' => 1];\n"
    . "    public static function outall(\$s) { self::\$log[] = \$s; }\n"
    . "    public static function getSetting(\$k) { return self::\$settings[\$k] ?? 0; }\n"
    . "    protected static function _runAsAccount() { return self::\$runAs; }\n"
    . "    protected static function _setprivPath() { return self::\$setpriv; }\n"
    . "    protected static function _chunkIndexScript() { return self::\$script; }\n"
    // The pass: every node this machine is, and for each the hook of
    // _verifyNode() after its image loop (pinned in the source checks).
    . "    protected function _myNodes() { return self::\$nodes; }\n"
    . "    private function _captureSweep(array \$nodes) {}\n"
    . "    private function _checkDeployments(array \$nodes) {}\n"
    . "    protected function serveReplicaHashes() {}\n"
    . "    private function _verifyNode(\$n) { \$this->_chunkIndexNode(\$n, [1]); }\n"
    // The archive step (#2331) has its own test, image-archive-ingest.
    . "    private function _archivePass(array \$n) { }\n"
    . "    protected function chunkIndexImages(\$nodeID, array \$ids) { foreach (self::\$nodes as \$n) { if (\$n->id === \$nodeID && isset(self::\$targets[\$n->ftppath])) { \$target = self::\$targets[\$n->ftppath]; return [\$target['id'] => ['path' => \$target['path'], 'generation' => 1]]; } } return []; }\n"
    . "    protected function imageWorkPlacement(\$image, \$node) { \$path = self::\$targets[\$node->ftppath]['path']; return ['root' => \$node->ftppath, 'folder' => \$node->ftppath . '/' . \$path, 'path' => \$path, 'managed' => false, 'generation' => 1, 'uuid' => null]; }\n"
    . "    public static function chunkIndexTarget(\$ftppath, array \$images) { return self::\$targets[\$ftppath] ?? null; }\n"
    . "    public static function logFor(...\$a) { return self::_chunkIndexLog(...\$a); }\n"
    . "    public function pass() { \$this->_commonOutput(); }\n"
    . "    public function dropCapture(\$root, \$name, \$uuid) { return \$this->_captureDrop(\$root, \$name, \$uuid); }\n"
    . FogTestHarness::liftMethod($verifySrc, '_captureDrop') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_chunkIndexLaunch') . "\n"
    . FogTestHarness::liftMethod($serviceSrc, '_runAsEnv') . "\n"
    . FogTestHarness::liftMethod($serviceSrc, '_nodeLabel') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_chunkerClassFile') . "\n"
    . FogTestHarness::liftMethod($verifySrc, 'startChunkIndex') . "\n"
    . FogTestHarness::liftMethod($verifySrc, 'reapChunkIndex') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_answerIndexChild') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_indexAnswer') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_chunkIndexLog') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_chunkIndexNode') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_chunkIndexSweep') . "\n"
    . FogTestHarness::liftMethod($verifySrc, '_commonOutput') . "\n"
    . "}\n"
    . "class ScriptPath {\n"
    . "    public static function find() { return self::_chunkIndexScript(); }\n"
    . FogTestHarness::liftMethod($verifySrc, '_chunkIndexScript') . "\n"
    . "}\n"
);

/**
 * A setpriv stand-in: it records its argv (one per line, then --end--) and
 * its environment, writes one stderr line, sleeps, and exits.
 */
function stubSetpriv(
    string $dir,
    string $name,
    int $sleep,
    int $code,
    string $err = 'stub stderr line'
): string {
    $path = $dir . '/' . $name;
    file_put_contents(
        $path,
        "#!/bin/sh\n"
        . "{ for a in \"\$@\"; do printf '%s\\n' \"\$a\"; done; echo --end--; } >> '$dir/$name.argv'\n"
        . "env > '$dir/$name.env'\n"
        . "printf '%s\\n' '$err' >&2\n"
        . "sleep $sleep\n"
        . "echo done >> '$dir/$name.done'\n"
        . "exit $code\n"
    );
    chmod($path, 0755);
    return $path;
}

/**
 * A setpriv stand-in that drops its options and runs the command after --,
 * as the caller: the real chunk-index.php, end to end.
 */
function execSetpriv(string $dir): string
{
    $path = $dir . '/exec';
    file_put_contents(
        $path,
        "#!/bin/sh\n"
        . "while [ \"\$1\" != '--' ]; do shift; done\n"
        . "shift\n"
        . "exec \"\$@\"\n"
    );
    chmod($path, 0755);
    return $path;
}

/**
 * The ftppath argument of each launch a stub recorded, in order.
 */
function launchedRoots(string $argvFile): array
{
    $roots = [];
    $launch = [];
    foreach (explode("\n", (string)@file_get_contents($argvFile)) as $arg) {
        if ('--end--' === $arg) {
            // --reuid --regid --init-groups -- php script class <ftppath>
            $roots[] = $launch[7] ?? '';
            $launch = [];
            continue;
        }
        $launch[] = $arg;
    }
    return $roots;
}

/**
 * Reaps until the child is gone, for up to $seconds.
 */
function reapUntilGone(\FOGTestChunk\Svc $svc, int $seconds = 15): bool
{
    for ($i = 0; $i < $seconds * 20; $i++) {
        $svc->reapChunkIndex();
        if (null === $svc->chunkIndexProc) {
            return true;
        }
        usleep(50000);
    }
    return false;
}

$stubs = $work . '/stubs';
mkdir($stubs);
$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fogstore', 'dir' => '/home/fogstore'];
\FOGTestChunk\Svc::$script = $script;
\FOGTestChunk\Svc::$runAs = $account;
putenv('FOG_CHUNK_TEST_LEAK=1');

// A19 (b): setpriv, as the storage account, with --init-groups, then the call.
\FOGTestChunk\Svc::$setpriv = stubSetpriv($stubs, 'record', 0, 0);
$svc = new \FOGTestChunk\Svc();
$sweepLog = \FOGTestChunk\Svc::logFor('test');
$started = $svc->startChunkIndex($procRoot, ['sweep'], $sweepLog, 9, 0);
$gone = reapUntilGone($svc);
$argvRec = explode("\n", rtrim((string)@file_get_contents($stubs . '/record.argv'), "\n"));
$sep = array_search('--', $argvRec, true);
$t->check(
    'A19 (b): setpriv gets --reuid=<uid> --regid=<gid> --init-groups before --, then php chunk-index.php <class file> <ftppath> sweep',
    $started && $gone && 3 === $sep
        && ['--reuid=4242', '--regid=4343', '--init-groups'] === array_slice($argvRec, 0, 3)
        && [PHP_BINARY, $script, realpath($classFile), $procRoot, 'sweep', '--end--'] === array_slice($argvRec, 4)
);
$env = (string)@file_get_contents($stubs . '/record.env');
$t->check(
    'the child gets the clean environment: the account HOME, USER, LOGNAME, a fixed PATH, LANG=C, and nothing of the daemon',
    false !== strpos($env, "HOME=/home/fogstore\n") && false !== strpos($env, "USER=fogstore\n")
        && false !== strpos($env, "LOGNAME=fogstore\n") && false !== strpos($env, "LANG=C\n")
        && false !== strpos($env, "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n")
        && false === strpos($env, 'FOG_CHUNK_TEST_LEAK')
);
$t->check(
    'the start, each stderr line of the child, and the end are whole log lines',
    [
        ' * Chunk index started for the sweep on node test',
        ' | sweep on node test: stub stderr line',
        ' * Chunk index done for the sweep on node test',
    ] === \FOGTestChunk\Svc::$log
);

// The delete of a failed capture has the same launch. The stand-in records it
// and deletes nothing.
\FOGTestChunk\Svc::$setpriv = stubSetpriv($stubs, 'drop', 0, 0, '');
$svc = new \FOGTestChunk\Svc();
$why = $svc->dropCapture($procRoot, '0a1b2c3d4e5f', 'abcd-1234');
$t->check(
    'A19 (b): the delete of a failed capture gets the same setpriv options, then php chunk-index.php <class file> <ftppath> capture-drop <MAC>',
    '' === $why
        && ['--reuid=4242', '--regid=4343', '--init-groups', '--', PHP_BINARY, $script, realpath($classFile), $procRoot, 'capture-drop', '0a1b2c3d4e5f', '--end--']
            === explode("\n", rtrim((string)@file_get_contents($stubs . '/drop.argv'), "\n"))
);
$env = (string)@file_get_contents($stubs . '/drop.env');
$t->check(
    '...and the same clean environment, with the disk of the pool and the pid of the service',
    false !== strpos($env, "HOME=/home/fogstore\n") && false !== strpos($env, "USER=fogstore\n")
        && false !== strpos($env, "LOGNAME=fogstore\n") && false !== strpos($env, "LANG=C\n")
        && false !== strpos($env, "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n")
        && false !== strpos($env, "FOG_POOL_UUID=abcd-1234\n") && false !== strpos($env, 'FOG_CHUNK_PARENT=' . getmypid() . "\n")
        && false === strpos($env, 'FOG_CHUNK_TEST_LEAK')
);
\FOGTestChunk\Svc::$setpriv = $stubs . '/record';

// The refusals: no account, uid 0, gid 0, no setpriv. Nothing starts.
$refusals = [
    'the storage account does not resolve' => [null, $stubs . '/record'],
    'its uid is 0' => [['uid' => 0] + $account, $stubs . '/record'],
    'its gid is 0' => [['gid' => 0] + $account, $stubs . '/record'],
    'setpriv is missing' => [$account, null],
];
foreach ($refusals as $why => $case) {
    \FOGTestChunk\Svc::$runAs = $case[0];
    \FOGTestChunk\Svc::$setpriv = $case[1];
    \FOGTestChunk\Svc::$log = [];
    $launches = substr_count((string)@file_get_contents($stubs . '/record.argv'), "--end--\n");
    $svc = new \FOGTestChunk\Svc();
    $ok = $svc->startChunkIndex($procRoot, ['sweep'], $sweepLog, 9, 0);
    usleep(100000);
    $t->check(
        "when $why, chunk-index.php is not started and the skip line is logged",
        false === $ok && null === $svc->chunkIndexProc
            && $launches === substr_count((string)@file_get_contents($stubs . '/record.argv'), "--end--\n")
            && [' * Chunk index skipped: no storage account'] === \FOGTestChunk\Svc::$log
    );
    $why2 = $svc->dropCapture($procRoot, '0a1b2c3d4e5f', null);
    $t->check(
        "when $why, the delete of a failed capture is not started either: $why2",
        'no storage account' === $why2
            && $launches === substr_count((string)@file_get_contents($stubs . '/record.argv'), "--end--\n")
    );
}
\FOGTestChunk\Svc::$runAs = $account;

// One child at a time, never waited for, and reaped before the next.
\FOGTestChunk\Svc::$setpriv = stubSetpriv($stubs, 'slow', 2, 0);
$svc = new \FOGTestChunk\Svc();
$t0 = microtime(true);
$imgLog = \FOGTestChunk\Svc::logFor('n', 'imgP', 3);
$first = $svc->startChunkIndex($procRoot, ['index', 'imgP', 'd1p1.img'], $imgLog, 7, 3);
$quick = microtime(true) - $t0 < 1.5;
$second = $svc->startChunkIndex($procRoot, ['sweep'], $sweepLog, 9, 0);
usleep(300000);
$t->check(
    'a second start while the child runs returns false, and the first start did not wait for the child',
    $first && $quick && false === $second
        && 1 === substr_count((string)@file_get_contents($stubs . '/slow.argv'), "--end--\n")
);
for ($i = 0; $i < 200 && !is_file($stubs . '/slow.done'); $i++) {
    usleep(50000);
}
usleep(300000);
$t->check(
    'after the child exits, with no reapChunkIndex() yet, a start still returns false',
    is_file($stubs . '/slow.done') && null !== $svc->chunkIndexProc
        && false === $svc->startChunkIndex($procRoot, ['sweep'], $sweepLog, 9, 0)
);
$t->check('reapChunkIndex() clears the ended child', reapUntilGone($svc));
$next = $svc->startChunkIndex($procRoot, ['sweep'], $sweepLog, 9, 0);
// The stub records its argv as it starts; give it the moment it needs.
for ($i = 0; $i < 100
    && 2 > substr_count((string)@file_get_contents($stubs . '/slow.argv'), "--end--\n"); $i++
) {
    usleep(50000);
}
$t->check(
    'after the reap the next start launches',
    $next && 2 === substr_count((string)@file_get_contents($stubs . '/slow.argv'), "--end--\n")
);
reapUntilGone($svc);

// A non-zero exit: the "failed" line with the image and the exit code, and
// the image is remembered so the choice skips it. A control character in a
// child line is escaped: the child cannot forge a line of the root log.
\FOGTestChunk\Svc::$setpriv = stubSetpriv($stubs, 'fails', 0, 3, "evil\033[2K * Chunk index done");
\FOGTestChunk\Svc::$log = [];
$svc = new \FOGTestChunk\Svc();
$svc->startChunkIndex($procRoot, ['index', 'imgP', 'd1p1.img'], $imgLog, 7, 3);
reapUntilGone($svc);
$t->check(
    'a non-zero exit logs the "failed" line with the image and the exit code, and marks the image',
    ' * Chunk index failed for image imgP (ID 3) on node n (3)' === end(\FOGTestChunk\Svc::$log)
        && [7 => [3 => true]] === $svc->chunkIndexFailed
);
$t->check(
    'a control character in a child stderr line reaches the log escaped',
    in_array(' | image imgP (ID 3) on node n: evil\\033[2K * Chunk index done', \FOGTestChunk\Svc::$log, true)
        && 0 === count(preg_grep('/[\x00-\x1f\x7f]/', \FOGTestChunk\Svc::$log))
);
\FOGTestChunk\Svc::$log = [];
$svc = new \FOGTestChunk\Svc();
$svc->startChunkIndex($procRoot, ['sweep'], $sweepLog, 9, 0);
reapUntilGone($svc);
$t->check(
    'a failed sweep logs "Chunk index failed" for the sweep with the exit code, and marks no image',
    ' * Chunk index failed for the sweep on node test (3)' === end(\FOGTestChunk\Svc::$log)
        && [] === $svc->chunkIndexFailed
);

// The pass (_commonOutput()): an index child for one node is never kept
// from it by the sweep of another; the sweep starts at the end of the pass.
$rootN1 = $work . '/root-n1';
$rootN2 = $work . '/root-n2';
$rootN3 = $work . '/root-n3';
foreach ([$rootN1, $rootN2, $rootN3] as $dir) {
    mkdir($dir);
}
$node = function ($id, $root, $name) {
    return (object)['id' => $id, 'ftppath' => $root, 'name' => $name, 'ip' => '127.0.0.1'];
};
\FOGTestChunk\Svc::$setpriv = stubSetpriv($stubs, 'pass', 2, 0);
\FOGTestChunk\Svc::$log = [];
\FOGTestChunk\Svc::$nodes = [$node(1, $rootN1, 'n1'), $node(2, $rootN2, 'n2')];
\FOGTestChunk\Svc::$targets = [$rootN2 => ['id' => 5, 'path' => 'imgQ', 'files' => ['d1p1.img']]];
$svc = new \FOGTestChunk\Svc();
$svc->chunkIndexFailed = [1 => [4 => true], 2 => [6 => true]];
$svc->pass();
for ($i = 0; $i < 100 && [] === launchedRoots($stubs . '/pass.argv'); $i++) {
    usleep(50000);
}
$t->check(
    'a pass with node 1 current and node 2 not: node 2 gets its index child, and no sweep starts while it runs',
    [$rootN2] === launchedRoots($stubs . '/pass.argv')
        && in_array(' * Chunk index started for image imgQ (ID 5) on node n2', \FOGTestChunk\Svc::$log, true)
        && 0 === count(preg_grep('/started for the sweep/', \FOGTestChunk\Svc::$log))
        && [] === $svc->_chunkSweepDue
);
$t->check(
    'a node with nothing to index forgets its failed images; another node keeps its own',
    [2 => [6 => true]] === $svc->chunkIndexFailed
);
reapUntilGone($svc);

// Every index current on three nodes: one sweep per pass, the nodes in
// turn by id.
\FOGTestChunk\Svc::$setpriv = stubSetpriv($stubs, 'turns', 0, 0);
\FOGTestChunk\Svc::$targets = [];
\FOGTestChunk\Svc::$nodes = [$node(3, $rootN3, 'n3'), $node(1, $rootN1, 'n1'), $node(2, $rootN2, 'n2')];
$svc = new \FOGTestChunk\Svc();
for ($p = 0; $p < 4; $p++) {
    $svc->pass();
    reapUntilGone($svc);
}
$t->check(
    'with every index current, the sweep goes to the nodes in turn by id, one per pass',
    [$rootN1, $rootN2, $rootN3, $rootN1] === launchedRoots($stubs . '/turns.argv')
);

// IMAGECHUNKINDEX at 0: a pass with one node to index and one due a sweep
// starts nothing and logs nothing of the chunk index.
\FOGTestChunk\Svc::$setpriv = stubSetpriv($stubs, 'off', 0, 0);
\FOGTestChunk\Svc::$settings['IMAGECHUNKINDEX'] = 0;
\FOGTestChunk\Svc::$log = [];
\FOGTestChunk\Svc::$nodes = [$node(1, $rootN1, 'n1'), $node(2, $rootN2, 'n2')];
\FOGTestChunk\Svc::$targets = [$rootN2 => ['id' => 5, 'path' => 'imgQ', 'files' => ['d1p1.img']]];
$svc = new \FOGTestChunk\Svc();
$svc->pass();
usleep(300000);
\FOGTestChunk\Svc::$settings['IMAGECHUNKINDEX'] = 1;
$t->check(
    'with IMAGECHUNKINDEX at 0, a full pass starts no child, index or sweep, and logs no chunk index line',
    null === $svc->chunkIndexProc
        && [] === launchedRoots($stubs . '/off.argv')
        && [' * Completed.'] === \FOGTestChunk\Svc::$log
);

// A node name with a control character is escaped in every line.
\FOGTestChunk\Svc::$log = [];
\FOGTestChunk\Svc::$nodes = [$node(1, $rootN1, "n1\n * forged")];
\FOGTestChunk\Svc::$targets = [$rootN1 => ['id' => 5, 'path' => "img\033Q", 'files' => ['d1p1.img']]];
$svc = new \FOGTestChunk\Svc();
$svc->pass();
reapUntilGone($svc);
$t->check(
    'a control character in a node name or an image path reaches the log escaped',
    in_array(' * Chunk index started for image img\\033Q (ID 5) on node n1\\n * forged', \FOGTestChunk\Svc::$log, true)
        && 0 === count(preg_grep('/[\x00-\x1f\x7f]/', \FOGTestChunk\Svc::$log))
);

// End to end: setpriv runs the real chunk-index.php with the real class
// file, through the real start and reap.
\FOGTestChunk\Svc::$setpriv = execSetpriv($stubs);
\FOGTestChunk\Svc::$log = [];
$e2eRoot = $work . '/root-e2e';
put($e2eRoot . '/imgE/d1p1.img', seeded('fog-cdc-e2e-', 100000));
$svc = new \FOGTestChunk\Svc();
$e2eStarted = $svc->startChunkIndex(
    $e2eRoot,
    ['index', 'imgE', 'd1p1.img'],
    \FOGTestChunk\Svc::logFor('n', 'imgE', 8),
    7,
    8
);
$e2eGone = reapUntilGone($svc, 30);
if ($asRoot) {
    $t->check(
        'end to end as root: chunk-index.php refuses, the image is marked failed, and nothing is written',
        $e2eStarted && $e2eGone
            && in_array(' | image imgE (ID 8) on node n: Chunk index refuses to run as root', \FOGTestChunk\Svc::$log, true)
            && ' * Chunk index failed for image imgE (ID 8) on node n (1)' === end(\FOGTestChunk\Svc::$log)
            && [7 => [8 => true]] === $svc->chunkIndexFailed
            && !file_exists($e2eRoot . '/.chunks')
    );
} else {
    $e2eEntries = iterator_to_array((new ImageChunker($e2eRoot))->entries('imgE', 'd1p1.img'), false);
    $t->check(
        'end to end: chunk-index.php writes the index of the image, and the reap logs it done',
        $e2eStarted && $e2eGone
            && [
                ' * Chunk index started for image imgE (ID 8) on node n',
                ' * Chunk index done for image imgE (ID 8) on node n',
            ] === \FOGTestChunk\Svc::$log
            && [] === $svc->chunkIndexFailed
            && count($e2eEntries) > 0
            && chunksOf(new ImageChunker($e2eRoot), $e2eRoot . '/imgE/d1p1.img')[0] === $e2eEntries
    );
}

// The real child and parent exchange a placement check before publication.
if (!$asRoot) {
    $guardRoot = $work . '/root-guard-protocol';
    put($guardRoot . '/imgGuard/d1p1.img', seeded('fog-guard-protocol-', 100000));
    $guardNode = $node(7, $guardRoot, 'node');
    \FOGTestChunk\Svc::$nodes = [$guardNode];
    \FOGTestChunk\Svc::$targets = [
        $guardRoot => ['id' => 8, 'path' => 'imgGuard', 'files' => ['d1p1.img']]
    ];
    $guardedService = new \FOGTestChunk\Svc();
    $guardedService->pass();
    $t->check(
        'the checked worker publishes after the parent confirms its placement',
        reapUntilGone($guardedService, 30)
            && is_file($guardRoot . '/.chunks/index/imgGuard/d1p1.img.idx')
    );

    unlink($guardRoot . '/.chunks/index/imgGuard/d1p1.img.idx');
    $guardedService = new \FOGTestChunk\Svc();
    $guardedService->pass();
    \FOGTestChunk\Svc::$targets[$guardRoot]['path'] = 'moved';
    $t->check(
        'the checked worker leaves no index when the parent reports a changed placement',
        reapUntilGone($guardedService, 30)
            && !file_exists($guardRoot . '/.chunks/index/imgGuard/d1p1.img.idx')
    );
}

// The real _chunkIndexScript(): <service dir>/lib/chunk-index.php, from the
// daemon's own path; never a link.
$svcDir = $work . '/svc';
put($svcDir . '/FOGImageVerify/FOGImageVerify', "#!/usr/bin/php\n");
put($svcDir . '/lib/chunk-index.php', "<?php\n");
$savedScript = $_SERVER['SCRIPT_FILENAME'] ?? null;
$_SERVER['SCRIPT_FILENAME'] = $svcDir . '/FOGImageVerify/FOGImageVerify';
$found = \FOGTestChunk\ScriptPath::find();
rename($svcDir . '/lib/chunk-index.php', $svcDir . '/lib/real.php');
symlink($svcDir . '/lib/real.php', $svcDir . '/lib/chunk-index.php');
$linked = \FOGTestChunk\ScriptPath::find();
unlink($svcDir . '/lib/chunk-index.php');
$missing = \FOGTestChunk\ScriptPath::find();
$_SERVER['SCRIPT_FILENAME'] = $savedScript;
$t->check(
    '_chunkIndexScript() finds lib/chunk-index.php beside the daemon folder, and refuses a link or no file',
    $svcDir . '/lib/chunk-index.php' === $found && null === $linked && null === $missing
);

// The parent can refuse an index publication after the read.
$guarded = $work . '/guarded-index';
put($guarded . '/imgG/d1p1.img', seeded('guarded-index', 50000));
$checked = new ImageChunker($guarded);
$t->check(
    'an index stays unpublished after a stale placement, with no file left, and a retry publishes it',
    null === $checked->indexFile('imgG', 'd1p1.img', static function () {
        return false;
    })
        && [] === filesBelow($guarded . '/.chunks')
        && is_array($checked->indexFile('imgG', 'd1p1.img', static function () {
            return true;
        }))
        && ['index/imgG/d1p1.img.idx'] === filesBelow($guarded . '/.chunks')
);
put($guarded . '/single.img', seeded('single-index', 50000));
$t->check(
    'an image whose path is one file gets no index: nothing reads it',
    null === ImageVerify::chunkIndexTarget($guarded, [5 => 'single.img'])
);

// The choice of the image (the root daemon reads only header lines).
$selRoot = $work . '/root-sel';
put($selRoot . '/selA/d1p1.img', seeded('fog-cdc-selA-', 50000));
put($selRoot . '/selA/d1.mbr', seeded('fog-cdc-selA-mbr-', 512));
put($selRoot . '/selB/d1p1.img', seeded('fog-cdc-selB-', 50000));
symlink($selRoot . '/selA', $selRoot . '/selC');
$selChunker = new CountingChunker($selRoot);
$selChunker->indexFile('selA', 'd1p1.img');
$selChunker->indexFile('selA', 'd1.mbr');
$images = [3 => 'selC', 2 => 'selB', 1 => 'selA'];
$pick = ImageVerify::chunkIndexTarget($selRoot, $images);
$t->check(
    'the choice: A (index current) and B (no index) gives B, with every file of B',
    ['id' => 2, 'path' => 'selB', 'files' => ['d1p1.img']] === $pick
);
$selChunker->indexFile('selB', 'd1p1.img');
$t->check(
    'the choice: with every index current there is no image (the pass sweeps)',
    null === ImageVerify::chunkIndexTarget($selRoot, $images)
);
// StoreProof makes it, with no text (#4248). With a text a file always needs an index.
put($selRoot . '/selB/' . \FOG\Util\StoreId::probeName(), 'x');
put($selRoot . '/selB/sub/' . \FOG\Util\StoreId::probeName(), 'x');
$t->check(
    'the choice: a probe file is no new file of an image',
    null === ImageVerify::chunkIndexTarget($selRoot, $images)
);
put($selRoot . '/selB/.fogstore-x', 'x');
$t->check(
    'the choice: another name that starts like a probe file is one',
    2 === (ImageVerify::chunkIndexTarget($selRoot, $images)['id'] ?? null)
);
unlink($selRoot . '/selB/.fogstore-x');
touch($selRoot . '/selB/d1p1.img', time() - 500);
touch($selRoot . '/selA/d1.mbr', time() - 500);
$pick = ImageVerify::chunkIndexTarget($selRoot, $images);
$t->check(
    'the choice: a stale mtime makes an image chosen, the first by image id',
    is_array($pick) && 1 === $pick['id'] && ['d1.mbr', 'd1p1.img'] === $pick['files']
);
$selChunker->indexFile('selA', 'd1.mbr');
$selChunker->indexFile('selB', 'd1p1.img');
rewriteHeader($selRoot . '/.chunks/index/selB/d1p1.img.idx', function ($h) {
    $h['sha256'] = str_repeat('0', 64);
    return $h;
});
$pick = ImageVerify::chunkIndexTarget($selRoot, $images);
$t->check('the choice: an all-zero sha256 makes an image chosen', is_array($pick) && 2 === $pick['id']);
rewriteHeader($selRoot . '/.chunks/index/selA/d1p1.img.idx', function ($h) {
    $h['params']['mask_bits'] = 17;
    return $h;
});
$pick = ImageVerify::chunkIndexTarget($selRoot, $images);
$t->check(
    'the choice: other params make an image stale, and with two stale images the lower id goes first',
    is_array($pick) && 1 === $pick['id']
);
$t->check(
    'the choice writes nothing and skips a folder that is a link (chunk-index.php would refuse it)',
    ['index/selA/d1.mbr.idx', 'index/selA/d1p1.img.idx', 'index/selB/d1p1.img.idx']
        === filesBelow($selRoot . '/.chunks')
);

put($selRoot . '/parent/owned-by-other/disk.img', seeded('nested-owner', 50000));
put($selRoot . '/parent/own.img', seeded('parent-owner', 50000));
$selChunker->indexFile('parent', 'own.img');
$t->check(
    'the parent does not queue indexing for files in a nested image it does not own',
    null === ImageVerify::chunkIndexTarget($selRoot, [4 => 'parent'], ['owned-by-other'])
);

// Source checks: where the hook is, and where it is not.
$iv = (string)file_get_contents($verifySrc);
$body = function ($name) use ($verifySrc) {
    return FogTestHarness::liftMethod($verifySrc, $name);
};
$start = $body('startChunkIndex');
$drop = $body('_captureDrop');
$launch = $body('_chunkIndexLaunch');
$t->check(
    '_chunkIndexLaunch(): an argv array through setpriv --init-groups, the clean environment of _runAsEnv(), via _runAsAccount() and _setprivPath()',
    1 === preg_match('/\'cmd\' => array_merge\(\s*\[\s*\$setpriv,\s*\'--reuid=\' \. \$runAs\[\'uid\'\],\s*\'--regid=\' \. \$runAs\[\'gid\'\],\s*\'--init-groups\',\s*\'--\',/', $launch)
        // The clean environment, plus only the pool and the worker's pid
        // (#2331, S3).
        && 1 === preg_match('/\'env\' => \(null === \$poolUuid \? \[\] : \[\'FOG_POOL_UUID\' => \$poolUuid\]\)\s*\+\s*static::_runAsEnv\(\$runAs\)\s*\+\s*\[\'FOG_CHUNK_PARENT\' => \(string\)getmypid\(\)\]\s*\];/', $launch)
        && false !== strpos($launch, 'static::_runAsAccount()')
        && false !== strpos($launch, 'static::_setprivPath()')
);
$t->check(
    '_chunkIndexLaunch(): its first check refuses no account, uid 0, gid 0 and no setpriv, with no command',
    1 === preg_match('/if \(!\$runAs \|\| 0 === \$runAs\[\'uid\'\] \|\| 0 === \$runAs\[\'gid\'\] \|\| !\$setpriv\) \{\s*return \[\'refusal\' => \'account\', \'cmd\' => \[\], \'env\' => \[\]\];/', $launch)
        && 1 === substr_count(substr($launch, 0, (int)strpos($launch, "'refusal' => 'account'")), 'if (')
);
foreach (['startChunkIndex' => $start, '_captureDrop' => $drop] as $name => $code) {
    $t->check(
        "$name() runs the command of _chunkIndexLaunch() in its environment and nothing else, after its refusal",
        1 === preg_match('/\$launch = self::_chunkIndexLaunch\([^;]*;\s*if \(\'\' !== \$launch\[\'refusal\'\]\) \{[^}]*return [^}]*\}/', $code)
            && strpos($code, "\$launch['refusal']") < strpos($code, 'proc_open(')
            && 1 === substr_count($code, 'proc_open(')
            && 1 === preg_match('/proc_open\(\s*\$launch\[\'cmd\'\],[^;]*null,\s*\$launch\[\'env\'\]\s*\);/', $code)
            && 1 === substr_count($code, '$launch =')
            && 0 === preg_match('/\$launch\[[^]]*\](\[[^]]*\])?\s*=[^=]/', $code)
            && 0 === preg_match('/setpriv|_runAs|FOG_CHUNK_PARENT/i', $code)
    );
}
$t->check(
    'the lftp start of the replicator and the chunk-index start share one clean environment: _runAsEnv()',
    1 === preg_match('/\$env = self::_runAsEnv\(\$runAs\);/', FogTestHarness::liftMethod($serviceSrc, 'startTasking'))
        && 0 === preg_match('/\'HOME\' =>/', FogTestHarness::liftMethod($serviceSrc, 'startTasking') . $launch . $start . $drop)
);
$t->check(
    'startChunkIndex(): the one-child guard is its first check, and it never waits',
    1 === preg_match('/\{\s*(?:\/\/[^\n]*\n\s*)*if \(null !== \$this->chunkIndexProc\) \{\s*return false;/', $start)
        && 0 === preg_match('/proc_close|proc_get_status|pcntl_waitpid|\bsleep\(|usleep\(/', $start)
);
$indexing = '';
foreach (['startChunkIndex', 'reapChunkIndex', '_chunkIndexNode', '_chunkIndexSweep', 'chunkIndexImages', 'chunkIndexTarget'] as $name) {
    $indexing .= $body($name);
}
$t->check(
    'the indexing code takes no VerifySlots lock, is not counted in IMAGEVERIFYMAXJOBS, and keeps no handle in procRef',
    0 === preg_match('/VerifySlots|withSlot|acquire\(|release\(|IMAGEVERIFYMAXJOBS|procRef/', $indexing)
        && 1 === preg_match('/\$this->chunkIndexProc = \[\s*\'proc\' => \$proc,/', $start)
);
$t->check(
    'the child runs only when IMAGECHUNKINDEX is 1: the first check of _chunkIndexNode(), and a check of _chunkIndexSweep()',
    1 === preg_match('/\{\s*if \(\(int\)self::getSetting\(\'IMAGECHUNKINDEX\'\) < 1\) \{\s*return;/', $body('_chunkIndexNode'))
        && 1 === preg_match('/\|\| \(int\)self::getSetting\(\'IMAGECHUNKINDEX\'\) < 1\s*\) \{\s*return;/', $body('_chunkIndexSweep'))
);
$t->check(
    'deployment work comes first, then the old files of failed captures, per-node verification (replica hashes after each image) and indexing, archive work, and the index sweep',
    1 === preg_match('/\$this->verifyImages\(\$StorageNode, \$imageIDs\);\s*(?:\/\/[^\n]*\n\s*)*\$this->_chunkIndexNode\(\$StorageNode, \$imageIDs\);/', $body('_verifyNode'))
        && 1 === preg_match('/\$this->_verifyImage\(\$StorageNode, \(int\)\$imageID\);\s*\$this->serveReplicaHashes\(\);/', $body('verifyImages'))
        && 1 === preg_match('/foreach \(\$nodes as \$StorageNode\) \{\s*\$this->_verifyNode\(\$StorageNode\);\s*\}\s*(?:\/\/[^\n]*\n\s*)*\$this->_archivePass\(\$nodes\);\s*(?:\/\/[^\n]*\n\s*)*\$this->_chunkIndexSweep\(\);/', $body('_commonOutput'))
        && 1 === substr_count($iv, '->_chunkIndexNode(')
        && 1 === substr_count($iv, '->_chunkIndexSweep(')
        && 1 === preg_match('/\$this->_checkDeployments\(\$nodes\);\s*(?:\/\/[^\n]*\n\s*)*\$this->_captureSweep\(\$nodes\);\s*foreach \(\$nodes as \$StorageNode\)/', $body('_commonOutput'))
        && 1 === substr_count($iv, '->_captureSweep(')
        && 11 === substr_count($iv, '->startChunkIndex(')
        && 2 === substr_count($body('_deploymentPass'), '->startChunkIndex(')
        // The claim ahead of the capture hand-off (#2857), called by _archivePass().
        && 1 === substr_count($body('_archiveClaim'), '->startChunkIndex(')
        && 1 === substr_count($body('_chunkIndexNode'), '->startChunkIndex(')
        && 1 === substr_count($body('_chunkIndexSweep'), '->startChunkIndex(')
        && 2 === substr_count($body('_archiveStart'), '->startChunkIndex(')
        // Archive moves share the slot after managed restores and before the per-store archive work.
        && 1 === preg_match('/->_managedRestores\(.*->_archiveMovePass\(.*->_archiveStores\(/s', $body('_archivePass'))
        && 1 === substr_count($body('_archiveMovePass'), '->startChunkIndex(')
        // The restore's Start, Place and the Place again of a `placing` row
        // with no placed list (#2331, S3), called by _archiveStart().
        && 3 === substr_count($body('_restoreStart'), '->startChunkIndex(')
);
$look = $body('waitUntilDue') . $body('serveNodeRequests') . $body('_serveRequests')
    . $body('serveImage') . $body('_verifyImage') . $body('verifyImages');
$t->check(
    'the tick can dispatch a deployment but ordinary verification still cannot start a child',
    0 === preg_match('/startChunkIndex|_chunkIndexNode|_chunkIndexSweep/', $look)
        && false !== strpos($body('waitUntilDue'), '$this->reapChunkIndex();')
        && false !== strpos($body('waitUntilDue'), '$this->_checkDeployments(')
);
$t->check(
    'the root daemon opens an index without blocking, and refuses a handle that is not a regular file',
    false !== strpos(FogTestHarness::liftMethod($classFile, '_openIndex'), "@fopen(\$idx, 'rbn')")
        && false !== strpos(FogTestHarness::liftMethod($classFile, '_openIndex'), 'self::_isRegular($fh)')
);
// chunk-index.php has two launch sites in packages/: startChunkIndex() and
// _captureDrop(). Both take the command from _chunkIndexLaunch().
$sites = [];
$tree = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($repo . '/packages', \FilesystemIterator::SKIP_DOTS)
);
foreach ($tree as $f) {
    // The script itself names itself in its usage line: not a launch.
    if ($f->isLink() || !$f->isFile() || $f->getSize() > 4 * 1048576
        || false !== strpos($f->getPathname(), '/vendor/')
        || $f->getPathname() === $script
    ) {
        continue;
    }
    foreach (file($f->getPathname()) as $n => $line) {
        if (false !== strpos($line, 'chunk-index.php')
            && 1 !== preg_match('/^\s*(\*|\/\/|#)/', $line)
        ) {
            $sites[] = substr($f->getPathname(), strlen($repo) + 1) . ':' . trim($line);
        }
    }
}
$t->check(
    'chunk-index.php has no launch site in packages/ but startChunkIndex() and _captureDrop() (through _chunkIndexLaunch())',
    ['packages/web/src/Service/ImageVerify.php:$script = dirname($self, 2) . \'/lib/chunk-index.php\';'] === $sites
        && 1 === substr_count($iv, '::_chunkIndexScript()')
        && false !== strpos($launch, 'static::_chunkIndexScript()')
        && 2 === substr_count($iv, '::_chunkIndexLaunch(')
        && 1 === substr_count($start, '::_chunkIndexLaunch(')
        && 1 === substr_count($drop, '::_chunkIndexLaunch(')
);

// ---------------------------------------------------------------------------
// 5. The reserved name, and the two regression pins.
// ---------------------------------------------------------------------------
$columnsOf = function ($class) {
    $ref = new \ReflectionProperty($class, 'databaseFields');
    $ref->setAccessible(true);
    $obj = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    return $ref->getValue($obj);
};
$imageRow = ['imageID' => 5, 'imageName' => 'Legacy', 'imagePath' => 'legacy',
    'imageTypeID' => 1, 'imageOSID' => 9];
foreach (['Image', 'OS', 'ImagePartitionType', 'ImageType', 'Architecture'] as $class) {
    $imageRow += array_fill_keys(array_values($columnsOf('FOG\Items\\' . $class)), '');
}
$db->responder = function ($sql, $params) use (&$imageRow) {
    if (preg_match('/FROM `images`.*WHERE `imageID`/s', $sql)) {
        return $imageRow;
    }
    return null;
};
$save = function (callable $build) use ($db) {
    $db->log = [];
    try {
        $build()->save();
        $message = '';
    } catch (\InvalidArgumentException $e) {
        $message = $e->getMessage();
    }
    $wrote = (bool)preg_grep('/^\s*(INSERT|UPDATE|REPLACE)\b.*`images`/is', $db->log);
    return $wrote ? 'wrote' : $message;
};
$reserved = 'The image path .chunks is reserved for the chunk index';
foreach (['.chunks', '.chunks/win10', '/.chunks/win10', '.chunks/'] as $path) {
    $t->check(
        "Image::save() refuses a new image at $path (UI create, REST create)",
        $reserved === $save(function () use ($path) {
            return (new FOG\Items\Image())->set('name', 'New image')->set('path', $path)
                ->set('imageTypeID', 1)->set('osID', 9);
        })
    );
}
$t->check(
    'Image::save() refuses a stored image moved to .chunks (UI edit, REST update)',
    $reserved === $save(function () {
        return (new FOG\Items\Image(5))->set('path', '.chunks/legacy');
    })
);
// .fog-pull holds a storage node's temp files of an HTTPS pull (ADR 0046,
// step 2), so it is reserved the same way.
$pullReserved = 'The image path .fog-pull is reserved for image replication';
foreach (['.fog-pull', '.fog-pull/x', '/.fog-pull/x', '.fog-pull/'] as $path) {
    $t->check(
        "Image::save() refuses a new image at $path",
        $pullReserved === $save(function () use ($path) {
            return (new FOG\Items\Image())->set('name', 'New image')->set('path', $path)
                ->set('imageTypeID', 1)->set('osID', 9);
        })
    );
}
$t->check(
    'Image::save() refuses a stored image moved to .fog-pull',
    $pullReserved === $save(function () {
        return (new FOG\Items\Image(5))->set('path', '.fog-pull/legacy');
    })
);
// The disk of a node can ignore letter case, and a delete reads the path as
// StorageNode::plainPath() does. So save() refuses the same names (#3643).
foreach (
    [
        '.CHUNKS' => $reserved, ' .chunks' => $reserved, '.chunks\\x' => $reserved,
        '.Fog-Pull' => $pullReserved, ' .fog-pull' => $pullReserved, '.fog-pull\\x' => $pullReserved
    ] as $path => $message
) {
    $t->check(
        "Image::save() refuses a new image at '$path'",
        $message === $save(function () use ($path) {
            return (new FOG\Items\Image())->set('name', 'New image')->set('path', $path)
                ->set('imageTypeID', 1)->set('osID', 9);
        })
    );
}
// A capture keeps replaced copies beside the image under these names (#3494).
foreach (['win10.movetmp', 'win10.movetmp.img5.gen3', 'win10.MOVETMP.img5.gen3.2.drop', 'lab/win10.movetmp.drop', 'win10.movetmp/x'] as $path) {
    $t->check(
        "Image::save() refuses a new image at $path",
        0 === strpos(
            $save(function () use ($path) {
                return (new FOG\Items\Image())->set('name', 'New image')->set('path', $path)
                    ->set('imageTypeID', 1)->set('osID', 9);
            }),
            "The image path $path has a folder name that FOG gives to replaced copies"
        )
    );
}
foreach (
    ['win10/.chunks', 'chunks', '.chunksx', 'win10/.fog-pull', 'fog-pull', '.fog-pullx', 'win10.movetmpx', 'win10.movetmp.genx'] as $path
) {
    $t->check(
        "Image::save() takes $path: only the reserved names are refused",
        'wrote' === $save(function () use ($path) {
            return (new FOG\Items\Image())->set('name', 'New image')->set('path', $path)
                ->set('imageTypeID', 1)->set('osID', 9);
        })
    );
}

// The longest name of a replaced copy must fit in the last folder name (#3494).
$longest = strlen('.movetmp.img2147483647.gen4294967295.999.drop');
foreach (['x' => 1, 'é' => 2] as $char => $bytes) {
    $fits = str_repeat($char, intdiv(255 - $longest, $bytes));
    foreach (['wrote' => $fits, 'The last folder name of the image path' => $fits . $char] as $want => $name) {
        $got = $save(function () use ($name) {
            return (new FOG\Items\Image())->set('name', 'New image')->set('path', 'lab/' . $name)
                ->set('imageTypeID', 1)->set('osID', 9);
        });
        $t->check(
            'Image::save(), a last folder name of ' . strlen($name) . ' bytes: ' . ('wrote' === $want ? 'taken' : 'refused'),
            0 === strpos($got, $want)
        );
    }
}
$imageRow['imagePath'] = str_repeat('x', 250);
$t->check(
    'Image::save() takes a stored image with a longer name when its path does not change',
    'wrote' === $save(function () {
        return (new FOG\Items\Image(5))->set('description', 'other');
    })
);
$imageRow['imagePath'] = 'legacy';

// Regression pin (passed before this change): the SEGMENT rule of
// SyncPathRules already refuses a folder that starts with a dot.
try {
    \FOG\Util\SyncPathRules::normalize('.chunks');
    $syncRefused = false;
} catch (\InvalidArgumentException $e) {
    $syncRefused = true;
}
$t->check('regression pin: SyncPathRules::normalize() refuses .chunks', $syncRefused);

// Regression pin (passed before this change): .chunks is a sibling of the
// image folders, so neither getFilesize() nor walk() of one sees it.
$pinRoot = $work . '/root-pin';
put($pinRoot . '/imgQ/d1p1.img', seeded('fog-cdc-pin-', 70000));
put($pinRoot . '/imgQ/d1.mbr', seeded('fog-cdc-pin-mbr-', 512));
$sizeBefore = \FOG\Base\FOGBase::getFilesize($pinRoot . '/imgQ');
$walkBefore = ImageVerify::walk($pinRoot . '/imgQ');
(new CountingChunker($pinRoot))->indexFile('imgQ', 'd1p1.img');
(new CountingChunker($pinRoot))->indexFile('imgQ', 'd1.mbr');
$t->check(
    'regression pin: getFilesize() and walk() of an image folder are unchanged when <ftppath>/.chunks exists',
    is_dir($pinRoot . '/.chunks/index/imgQ') && 70512 === $sizeBefore
        && $sizeBefore === \FOG\Base\FOGBase::getFilesize($pinRoot . '/imgQ')
        && $walkBefore === ImageVerify::walk($pinRoot . '/imgQ')
);

$t->finish();
