<?php
/**
 * A storage node pulls an image from its master over HTTPS (ADR 0046, step 2).
 *
 * FOG\Service\ImagePull is the root daemon's half: it signs and makes every
 * request and decides. packages/service/FOGSyncReplicator/imagepull.php is
 * the child: it runs as the storage account and is the only process that
 * opens a path under the node's ftppath. This test runs the REAL daemon class
 * with the REAL child as a subprocess, over a temporary ftppath. The outside
 * world is stubbed at the seams: the HTTP fetcher (a fake master that checks
 * each MAC), the clock, the eligibility rule, the database reads and writes,
 * and the child command (PHP_BINARY, without setpriv).
 *
 * Covered:
 *
 *  1. the request: the URL (a bracketed IPv6 host), the curl options (the
 *     pin, VERIFYPEER false, VERIFYHOST 0, the timeouts, no redirect) and
 *     the signed headers;
 *  2. fetch, re-fetch from the cached rows, keep, delete what the manifest
 *     does not name, keep a subfolder that holds a manifest path, repair a
 *     deleted and a corrupted file;
 *  3. the rows: Verified at the manifest generation, Failed with the message,
 *     the early failure at the image's generation;
 *  4. each refused path form; a symlinked image folder; a planted temp-file
 *     symlink; a symlinked .fog-pull;
 *  5. the HTTP and child failures: an HTTP error, a hash mismatch, short and
 *     long bodies, a low-speed abort, a crash, a line that is not JSON, a
 *     stall, slow hashing lines that are not a stall;
 *  6. the time bound and the sweep, the mid-pull eligibility flip, the
 *     run-as refusals, the temporary folder;
 *  7. the child in process: the chmod modes through the seam, the st_dev
 *     message, the protocol over raw pipes (a short stream, a mismatch),
 *     and 5000 files without a deadlock;
 *  8. the source rules: the daemon starts the child through setpriv, and
 *     the child has no database, no curl and no secret.
 *
 * Usage: php tests/image-pull-https.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-pull-https');

use FOG\Service\ImagePull;
use FOG\Service\ImagePullNodeSource;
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
class TestPull extends ImagePull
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

    public static $clock = 1800000000;
    public static $eligible = true;
    public static $master = null;
    public static $image = null;
    public static $imageIDs = [10];
    public static $hashes = [];
    public static $records = [];
    public static $command = null;
    public static $script = '';
    public static $secretText = 'lab-only-node-secret';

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
    protected function now(): int
    {
        return self::$clock;
    }
    protected function statSecond(): int
    {
        // Later than any file the test writes, so _store keeps their rows. Not
        // self::$clock: real files get real ctimes, which pass a fixed clock.
        return PHP_INT_MAX;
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
        return is_callable(self::$eligible) ? (bool)(self::$eligible)() : (bool)self::$eligible;
    }
    protected function masterRow(int $groupID): ?array
    {
        return self::$master;
    }
    protected function imageIDs(int $groupID): array
    {
        return self::$imageIDs;
    }
    protected function imageRow(int $imageID): ?array
    {
        return self::$image;
    }
    protected function secret(): string
    {
        return self::$secretText;
    }
    protected function lookupHash(int $nodeID, string $key): ?array
    {
        return self::$hashes[$key] ?? null;
    }
    protected function storeHash(int $nodeID, string $key, array $stat): void
    {
        self::$hashes[$key] = $stat + ['hashedAt' => '2026-01-01 00:00:00'];
    }
    /** @var \Throwable|null thrown by record(), as a database error */
    public static $recordThrows = null;
    protected function record(int $imageID, int $nodeID, array $values): void
    {
        if (null !== self::$recordThrows) {
            throw self::$recordThrows;
        }
        self::$records[] = [$imageID, $nodeID, $values];
    }
    protected function childCommand(): array
    {
        return self::$command ?? [PHP_BINARY, self::$script];
    }
}
TestPull::$script = $script;

// A unique folder: tempnam() reserves the name, the folder sits beside it.
$reserved = tempnam(sys_get_temp_dir(), 'fog-image-pull-');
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
$outside = $work . '/outside';
$filesBelow = function ($dir) {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $f) {
        $out[] = substr($f->getPathname(), strlen($dir) + 1) . ($f->isLink() ? '@' : ($f->isDir() ? '/' : ''));
    }
    sort($out);
    return $out;
};

// The fake master: its files, its manifest, and its answers.
$pin = str_repeat('P', 43) . '=';

/**
 * The fake master's state. The variables below are references to it, so
 * the fetcher and the checks share it.
 */
class FakeMaster
{
    /** @var array<string, string> path => bytes */
    public static $files = [];
    /** @var int the manifest generation */
    public static $gen = 4;
    /** @var array<int, array<string, mixed>> each request */
    public static $requests = [];
    /** @var array<string, callable> path or ':manifest' => fn(): [status, body, error] */
    public static $serve = [];
    /** @var callable|null fn(array $q) before an answer */
    public static $onRequest = null;
    /** @var string|null a manifest body in place of the built one */
    public static $manifestBody = null;
}
$masterFiles = &FakeMaster::$files;
$masterGen = &FakeMaster::$gen;
$requests = &FakeMaster::$requests;
$serve = &FakeMaster::$serve;
$onRequest = &FakeMaster::$onRequest;
$manifestBody = &FakeMaster::$manifestBody;
$setMaster = function (array $files) use (&$masterFiles) {
    $masterFiles = $files;
};
ImagePull::$fetcher = function (string $url, array $opt, callable $onBody) use (&$masterFiles, &$masterGen, &$requests, &$serve, &$onRequest, &$manifestBody) {
    $parts = parse_url($url);
    parse_str($parts['query'] ?? '', $q);
    $headers = [];
    foreach ($opt[CURLOPT_HTTPHEADER] as $h) {
        list($k, $v) = explode(': ', $h, 2);
        $headers[$k] = $v;
    }
    $requests[] = ['url' => $url, 'opt' => $opt, 'q' => $q, 'headers' => $headers];
    if ($onRequest) {
        ($onRequest)($q);
    }
    $mac = hash_hmac(
        'sha256',
        "content\n" . ($q['op'] ?? '') . "\n" . ($q['imageid'] ?? '') . "\n" . ($q['nodeid'] ?? '')
        . "\n" . ($q['path'] ?? '') . "\n" . $headers['X-FOG-Node-Id'] . "\n" . $headers['X-FOG-Node-Time'],
        TestPull::$secretText
    );
    if (!hash_equals($mac, $headers['X-FOG-Node-Mac'] ?? '')) {
        return ['status' => 401, 'error' => ''];
    }
    $key = 'manifest' === $q['op'] ? ':manifest' : (string)($q['path'] ?? '');
    $errno = 0;
    if (isset($serve[$key])) {
        $served = ($serve[$key])();
        list($status, $body, $error) = $served;
        // An optional fourth value: the curl error number.
        $errno = (int)($served[3] ?? 0);
    } elseif ('manifest' === $q['op']) {
        $files = [];
        foreach ($masterFiles as $p => $c) {
            $files[] = ['path' => (string)$p, 'size' => strlen($c), 'sha256' => hash('sha256', $c)];
        }
        list($status, $body, $error) = [200, $manifestBody ?? json_encode(['image' => 10, 'generation' => $masterGen, 'files' => $files]), ''];
    } elseif (isset($masterFiles[$q['path']])) {
        list($status, $body, $error) = [200, $masterFiles[$q['path']], ''];
    } else {
        list($status, $body, $error) = [404, 'Not found', ''];
    }
    // The body in pieces, as curl hands it over.
    foreach ('' === $body ? [] : str_split($body, 7) as $chunk) {
        if (!$onBody($chunk, $status)) {
            return ['status' => $status, 'error' => '' === $error ? 'Failure writing output to destination' : $error];
        }
    }
    return ['status' => $status, 'error' => $error, 'errno' => $errno];
};

$log = [];
// The per-file "downloaded whole: <reason>" lines (#2668) go to their own list,
// so the checks below that pin the other log lines stay as they are.
$wholeLog = [];
$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fogproject', 'dir' => '/home/fogproject'];
$newPull = function ($runAs = 'default', $setpriv = '/usr/bin/setpriv', $scriptPath = 'default') use (&$log, &$wholeLog, $account, $script) {
    return new TestPull(
        'default' === $runAs ? $account : $runAs,
        $setpriv,
        [],
        'default' === $scriptPath ? $script : $scriptPath,
        function ($line) use (&$log, &$wholeLog) {
            if (false !== strpos($line, ' downloaded whole: ')) {
                $wholeLog[] = $line;
                return;
            }
            $log[] = $line;
        }
    );
};
$node = (object)['id' => 7, 'name' => 'node7', 'ip' => ' 10.0.0.7 ', 'ftppath' => $root, 'storagegroupID' => 1];
$reset = function () use (&$log, &$wholeLog, &$requests, &$serve, &$onRequest, &$manifestBody, &$masterGen) {
    $log = $requests = $serve = $wholeLog = [];
    $onRequest = null;
    $manifestBody = null;
    $masterGen = 4;
    TestPull::$records = [];
    TestPull::$recordThrows = null;
    TestPull::$eligible = true;
    TestPull::$command = null;
    TestPull::$clock = 1800000000;
    TestPull::$image = ['name' => 'Win11', 'path' => 'win11', 'generation' => 4];
    TestPull::$master = ['ngmID' => 5, 'ngmHostname' => '10.0.0.5', 'ngmWebroot' => 'fog', 'ngmTlsPin' => str_repeat('P', 43) . '='];
};
$pass = function ($pull = null) use ($newPull, $node) {
    ($pull ?? $newPull())->run([$node]);
};
$state = function () {
    return array_map(function ($r) {
        return $r[2]['state'];
    }, TestPull::$records);
};
$lastRow = function () {
    $r = end(TestPull::$records);
    return false === $r ? [] : $r[2];
};
$fresh = function () use ($work, $root, $outside, $rmTree) {
    $rmTree($work);
    mkdir($root, 0755, true);
    mkdir($outside, 0755, true);
    file_put_contents($outside . '/keep.txt', 'outside');
    TestPull::$hashes = [];
};
$files = [
    'd1.mbr' => str_repeat('M', 512),
    'd1p1.img' => random_bytes(3000),
    'sub/d1p2.img' => random_bytes(70),
    'empty.img' => '',
];
$setMaster($files);
$same = function () use (&$masterFiles, $root) {
    foreach ($masterFiles as $p => $c) {
        clearstatcache();
        if (!is_file($root . '/win11/' . $p) || is_link($root . '/win11/' . $p)
            || $c !== file_get_contents($root . '/win11/' . $p)
        ) {
            return false;
        }
    }
    return true;
};

// ---------------------------------------------------------------------------
// 1 and 2. The first pull, the request, and the rows.
// ---------------------------------------------------------------------------
$fresh();
$reset();
$pass();
$t->check('first pull: every file of the manifest is written with its bytes', $same());
$t->check(
    'first pull: a Pulling row at the gate, then one Verified row',
    [ImageIntegrity::PULLING, ImageIntegrity::VERIFIED] === $state()
);
$row = $lastRow();
$t->check(
    'first pull: the Verified row is for image 10 on node 7 at the manifest generation',
    [10, 7] === array_slice(TestPull::$records[0], 0, 2) && 4 === $row['generation']
    && 4 === $row['lastSuccessGeneration'] && '' === $row['message']
    && null === $row['repairAt'] && 0 === $row['repairAttempts']
    && ImageIntegrity::encodeFailures([]) === $row['failures']
);
$t->check(
    'first pull: one log line with the counts',
    [' * Image Win11: pulled over HTTPS, 4 fetched, 0 kept'] === $log
);
$t->check(
    'first pull: each non-empty file that came whole logs why (no chunk index here), the empty one does not',
    3 === count($wholeLog)
    && 3 === count(preg_grep('/^ \* Image Win11: \S+ downloaded whole: this node has no usable local chunk index for it$/', $wholeLog))
);
$t->check(
    'first pull: one hash row for each file, by the remote key',
    [$root . '/win11/d1.mbr', $root . '/win11/d1p1.img', $root . '/win11/empty.img', $root . '/win11/sub/d1p2.img']
        === (function () {
            $k = array_keys(TestPull::$hashes);
            sort($k);
            return $k;
        })()
    && hash('sha256', $files['d1p1.img']) === TestPull::$hashes[$root . '/win11/d1p1.img']['sha256']
);
$t->check(
    'first pull: .fog-pull is outside the image folder and empty afterward',
    ['.fog-pull/', 'win11/', 'win11/d1.mbr', 'win11/d1p1.img', 'win11/empty.img', 'win11/sub/', 'win11/sub/d1p2.img']
        === $filesBelow($root)
);
$first = $requests[0];
$t->check(
    'the request: manifest first, then one request per file',
    ['manifest', 'file', 'file', 'file', 'file'] === array_column(array_column($requests, 'q'), 'op')
);
$t->check(
    'the request: the URL of the master content.php with op, imageid and nodeid',
    'https://10.0.0.5/fog/service/content.php?op=manifest&imageid=10&nodeid=5' === $first['url']
);
$t->check(
    'the request: a file path is in the query',
    1 === count(array_filter($requests, function ($r) {
        return 'https://10.0.0.5/fog/service/content.php?op=file&imageid=10&nodeid=5&path=sub%2Fd1p2.img' === $r['url'];
    }))
);
$o = $first['opt'];
$t->check(
    'the request: the pin of the master, and no CA check',
    'sha256//' . $pin === $o[CURLOPT_PINNEDPUBLICKEY]
    && false === $o[CURLOPT_SSL_VERIFYPEER] && 0 === $o[CURLOPT_SSL_VERIFYHOST]
);
$t->check(
    'the request: connect 30 s, abort below 1024 B/s for 300 s, no redirect',
    30 === $o[CURLOPT_CONNECTTIMEOUT] && 1024 === $o[CURLOPT_LOW_SPEED_LIMIT]
    && 300 === $o[CURLOPT_LOW_SPEED_TIME] && false === $o[CURLOPT_FOLLOWLOCATION]
);
$t->check(
    'the request: sent from the node record ip, the address the master compares',
    '10.0.0.7' === ($o[CURLOPT_INTERFACE] ?? null)
    && 5 === count(array_filter($requests, function ($r) {
        return '10.0.0.7' === ($r['opt'][CURLOPT_INTERFACE] ?? null);
    }))
);
$t->check(
    'the request: the node id and the time headers (the fake master checked each MAC)',
    '7' === $first['headers']['X-FOG-Node-Id'] && '1800000000' === $first['headers']['X-FOG-Node-Time']
    && 1 === preg_match('/^[0-9a-f]{64}$/', $first['headers']['X-FOG-Node-Mac'])
);

// Re-fetch: nothing changed, every file comes back as kept from its cached
// row, and no file is requested.
$reset();
$pass();
$t->check(
    're-pull: 0 fetched, 4 kept, and only the manifest is requested',
    [' * Image Win11: pulled over HTTPS, 0 fetched, 4 kept'] === $log
    && ['manifest'] === array_column(array_column($requests, 'q'), 'op')
);
$t->check(
    're-pull: Verified, with readAt from the cached rows',
    [ImageIntegrity::VERIFIED] === $state() && '2026-01-01 00:00:00' === $lastRow()['readAt']
);

// Repair: one file deleted, one corrupted at the same size; extra files and
// folders deleted; a subfolder that holds a manifest path kept.
unlink($root . '/win11/d1.mbr');
$bad = $files['d1p1.img'];
$bad[100] = chr(ord($bad[100]) ^ 1);
file_put_contents($root . '/win11/d1p1.img', $bad);
touch($root . '/win11/d1p1.img', time() - 5000);
file_put_contents($root . '/win11/extra.img', 'x');
file_put_contents($root . '/win11/sub/extra.img', 'x');
mkdir($root . '/win11/old/deep', 0755, true);
file_put_contents($root . '/win11/old/deep/x', 'x');
symlink($outside . '/keep.txt', $root . '/win11/link.img');
$reset();
$pass();
$t->check('repair: the deleted and the corrupted file are written again', $same());
$t->check(
    'repair: 2 fetched, 2 kept',
    [' * Image Win11: pulled over HTTPS, 2 fetched, 2 kept'] === $log
);
$t->check(
    'repair: every extra file, folder and link is deleted; sub/ holds a manifest path and stays',
    ['win11/', 'win11/d1.mbr', 'win11/d1p1.img', 'win11/empty.img', 'win11/sub/', 'win11/sub/d1p2.img']
        === array_values(array_filter($filesBelow($root), function ($p) {
            return 0 === strpos($p, 'win11');
        }))
    && 'outside' === file_get_contents($outside . '/keep.txt')
);

// A symlink in place of a manifest file is deleted, not followed.
unlink($root . '/win11/d1.mbr');
symlink($outside . '/keep.txt', $root . '/win11/d1.mbr');
$reset();
$pass();
$t->check(
    'a symlink where a manifest file belongs is replaced with the file; its target is untouched',
    $same() && 'outside' === file_get_contents($outside . '/keep.txt')
);

// ---------------------------------------------------------------------------
// 3. Failure rows.
// ---------------------------------------------------------------------------
$reset();
TestPull::$image['generation'] = 3;
$serve[':manifest'] = function () {
    return [503, 'Service unavailable', ''];
};
$pass();
$t->check(
    'early failure: Failed at the image generation, with the HTTP status',
    [ImageIntegrity::FAILED] === $state() && 3 === $lastRow()['generation']
    && 'The manifest request failed: HTTP 503' === $lastRow()['message']
);
$t->check(
    'early failure: one log line, and no file request',
    [' * Image Win11: pull failed: The manifest request failed: HTTP 503'] === $log
    && 1 === count($requests)
);
$reset();
$serve[':manifest'] = function () {
    return [0, '', 'Failed to connect to 10.0.0.5 port 443: Connection refused'];
};
$pass();
$t->check(
    'no connection: Failed with the curl error',
    'The manifest request failed: Failed to connect to 10.0.0.5 port 443: Connection refused' === $lastRow()['message']
);
$reset();
$serve[':manifest'] = function () {
    // What PHP's curl returns for a source address not on the machine.
    return [0, '', 'bind failed with errno 99: Cannot assign requested address', 45];
};
$pass();
$t->check(
    'the registered ip is not on this machine: Failed, and the message names the ip',
    'The manifest request failed: cannot send from 10.0.0.7, the registered address of this node, because it is not an address of this machine (bind failed with errno 99: Cannot assign requested address)' === $lastRow()['message']
);
$reset();
$serve[':manifest'] = function () {
    return [0, '', 'SSL: public key does not match pinned public key'];
};
$pass();
$t->check(
    'a wrong pin: Failed with the curl error',
    'The manifest request failed: SSL: public key does not match pinned public key' === $lastRow()['message']
);
$reset();
$manifestBody = 'not json';
$pass();
$t->check('a manifest that is not JSON: Failed', 'The manifest cannot be read' === $lastRow()['message']);

// ---------------------------------------------------------------------------
// 4. Refused paths.
// ---------------------------------------------------------------------------
$before = $filesBelow($root);
foreach ([
    'absolute' => '/etc/passwd',
    'dot-dot' => '../escape.img',
    'dot-dot inside' => 'sub/../../escape.img',
    'dot' => './d1.img',
    'empty segment' => 'sub//d1.img',
    'backslash' => 'sub\\d1.img',
    'a space' => 'd1 p1.img',
    'a NUL byte' => "d1\0.img",
    'a non-ASCII byte' => "d1\xc3\xa9.img",
    'empty' => '',
] as $label => $bad) {
    $reset();
    $manifestBody = json_encode(['image' => 10, 'generation' => 4, 'files' => [['path' => $bad, 'size' => 1, 'sha256' => str_repeat('a', 64)]]]);
    $pass();
    $t->check(
        "a manifest path that is $label is refused: Failed, no file request, nothing written",
        'The manifest names a path that is not safe' === $lastRow()['message']
        && 1 === count($requests) && $before === $filesBelow($root)
    );
}
$reset();
$manifestBody = json_encode(['image' => 10, 'generation' => 4, 'files' => [
    ['path' => 'a.img', 'size' => 1, 'sha256' => str_repeat('a', 64)],
    ['path' => 'a.img', 'size' => 1, 'sha256' => str_repeat('a', 64)],
]]);
$pass();
$t->check('a manifest that names a path twice is refused', 'The manifest names a path that is not safe' === $lastRow()['message']);
$t->check(
    'the child refuses an unsafe path too (the same rule)',
    !ImagePullChild::safePath('../x') && !ImagePullChild::safePath('a\\b') && !ImagePullChild::safePath('a//b')
    && ImagePullChild::safePath('sub/d1p2.img')
);

// A symlinked image folder that points outside the ftppath.
$fresh();
mkdir($outside . '/win11');
file_put_contents($outside . '/win11/keep.img', 'theirs');
symlink($outside . '/win11', $root . '/win11');
$reset();
$pass();
$t->check(
    'a symlinked image folder outside the ftppath: Failed, and the outside folder is untouched',
    'The image folder resolves outside the storage path' === $lastRow()['message']
    && ['keep.img'] === $filesBelow($outside . '/win11') && is_link($root . '/win11')
);
unlink($root . '/win11');

// A planted temp-file symlink pointing outside, and a symlinked .fog-pull.
mkdir($root . '/.fog-pull/10.7', 0700, true);
symlink($outside . '/keep.txt', $root . '/.fog-pull/10.7/' . hash('sha256', 'd1p1.img') . '.part');
$reset();
$pass();
$t->check(
    'a planted temp-file symlink is removed, not written through',
    $same() && 'outside' === file_get_contents($outside . '/keep.txt')
    && [ImageIntegrity::PULLING, ImageIntegrity::VERIFIED] === $state()
);
$rmTree($root . '/.fog-pull');
mkdir($outside . '/pull');
symlink($outside . '/pull', $root . '/.fog-pull');
unlink($root . '/win11/d1p1.img');
$reset();
$pass();
$t->check(
    'a symlinked .fog-pull is replaced with a folder; nothing is written where it pointed',
    $same() && [] === $filesBelow($outside . '/pull') && !is_link($root . '/.fog-pull')
    && is_dir($root . '/.fog-pull')
);
$t->check(
    '.fog-pull is 0700',
    0700 === (fileperms($root . '/.fog-pull') & 0777)
);

// ---------------------------------------------------------------------------
// 5. HTTP and child failures.
// ---------------------------------------------------------------------------
$fresh();
$reset();
$serve['d1p1.img'] = function () {
    return [404, 'Not found', ''];
};
$pass();
$t->check(
    'an HTTP error on a file: Failed with the path and the status',
    'The request for d1p1.img failed: HTTP 404' === $lastRow()['message']
    && 4 === $lastRow()['generation']
);
$t->check(
    'an HTTP error on a file: no .part file is left in the image folder or in .fog-pull',
    [] === preg_grep('/\.part$/', $filesBelow($root))
);

$reset();
$serve['d1p1.img'] = function () use ($files) {
    $b = $files['d1p1.img'];
    $b[5] = chr(ord($b[5]) ^ 1);
    return [200, $b, ''];
};
$pass();
$t->check(
    'a body that does not match the manifest sha256: Failed, the target is not written',
    'The file does not match the manifest' === $lastRow()['message']
    && !file_exists($root . '/win11/d1p1.img')
);
$t->check(
    'a hash mismatch leaves .fog-pull empty',
    ['.fog-pull/'] === preg_grep('#^\.fog-pull#', $filesBelow($root))
);

foreach ([
    'short' => [function () use ($files) {
        return [200, substr($files['d1p1.img'], 0, 100), ''];
    }, 'Image pull helper stopped: the HTTP body was short'],
    'long' => [function () use ($files) {
        return [200, $files['d1p1.img'] . 'xx', ''];
    }, 'Image pull helper stopped: the HTTP body was too long'],
    'low-speed abort' => [function () use ($files) {
        return [200, substr($files['d1p1.img'], 0, 100), 'Operation too slow. Less than 1024 bytes/sec transferred the last 300 seconds'];
    }, 'Image pull helper stopped: the HTTP body was short'],
] as $label => list($fn, $message)) {
    $fresh();
    $reset();
    $serve['d1p1.img'] = $fn;
    $pass();
    $t->check(
        "a $label body: Failed as a crash, the target is not written",
        $message === $lastRow()['message'] && !file_exists($root . '/win11/d1p1.img')
    );
    $t->check(
        "a $label body: the sweep empties .fog-pull after the killed child",
        ['.fog-pull/'] === preg_grep('#^\.fog-pull#', $filesBelow($root))
    );
}

// A fake child, for what the real one never does.
$fakeChild = function (string $code) {
    // The sweep after the image gets the real child's answer.
    return [PHP_BINARY, '-r', '$job = fgets(STDIN);'
        . ' if (isset(json_decode($job, true)["sweep"])) { echo "{\"done\":true}\n"; exit(0); }' . $code];
};
$crashCases = [
    'a crash' => ['exit(1);', 'Image pull helper stopped: it ended'],
    'a line that is not JSON' => ['echo "garbage\n"; sleep(5);', 'Image pull helper stopped: a line that is not JSON'],
    'a stall' => ['sleep(5);', 'Image pull helper stopped: no progress for 1 s'],
    'a listed count that is not the manifest' => ['echo json_encode(["listed" => 99]), "\n"; sleep(5);', 'Image pull helper stopped: an unexpected reply'],
    'an exit code that is not 0' => [
        '$j = json_decode($job, true)["job"]; foreach ($j["manifest"] as $f) { echo json_encode(["have" => $f["path"], "size" => $f["size"], "mtime" => 1, "ctime" => 1, "sha256" => $f["sha256"]]), "\n"; }'
        . ' echo json_encode(["listed" => count($j["manifest"])]), "\n", json_encode(["ready" => ["staged" => 0, "extra" => 0]]), "\n";'
        . ' fgets(STDIN); echo json_encode(["done" => true]), "\n"; exit(4);',
        'Image pull helper stopped: exit 4'
    ],
];
foreach ($crashCases as $label => list($code, $message)) {
    $fresh();
    $reset();
    $pull = $newPull();
    $pull->setStall(1);
    TestPull::$command = $fakeChild($code);
    $t0 = microtime(true);
    $pass($pull);
    $t->check(
        "$label: Failed with '$message'",
        [ImageIntegrity::FAILED] === $state() && $message === $lastRow()['message']
    );
    $t->check("$label: the pass did not wait for the child", microtime(true) - $t0 < 4);
}
// Slow hashing lines are progress, not a stall.
$fresh();
$reset();
$pull = $newPull();
$pull->setStall(1);
TestPull::$command = $fakeChild(
    '$j = json_decode($job, true)["job"];'
    . ' for ($i = 0; $i < 5; $i++) { echo json_encode(["hashing" => "d1p1.img"]), "\n"; usleep(400000); }'
    . ' foreach ($j["manifest"] as $f) { echo json_encode(["have" => $f["path"], "size" => $f["size"], "mtime" => 1, "ctime" => 1, "sha256" => $f["sha256"]]), "\n"; }'
    . ' echo json_encode(["listed" => count($j["manifest"])]), "\n", json_encode(["ready" => ["staged" => 0, "extra" => 0]]), "\n";'
    . ' fgets(STDIN); echo json_encode(["done" => true]), "\n";'
);
$pass($pull);
$t->check(
    'hashing lines for 2 s with a 1 s stall limit: not killed, Verified',
    [ImageIntegrity::VERIFIED] === $state()
    && [' * Image Win11: pulled over HTTPS, 0 fetched, 4 kept'] === $log
);

// ---------------------------------------------------------------------------
// 6. Time, eligibility, run-as, the sweep.
// ---------------------------------------------------------------------------
$fresh();
$reset();
$onRequest = function ($q) {
    if ('file' === $q['op']) {
        TestPull::$clock += 900;
    }
};
$pass();
$t->check(
    'the time bound: after 900 s the image pauses, writes no row and logs one line',
    [] === TestPull::$records && [' * Image Win11: pull paused, continues next cycle'] === $log
);
$t->check(
    'the time bound: one file was fetched and is staged (.ok and sidecar) in .fog-pull/10.7; nothing is live',
    1 === count(array_filter($requests, function ($r) {
        return 'file' === $r['q']['op'];
    }))
    && 4 === count(preg_grep('#^\.fog-pull#', $filesBelow($root)))
    && 2 === count(preg_grep('#^\.fog-pull/10\.7/[0-9a-f]{64}\.ok(\.json)?$#', $filesBelow($root)))
    && [] === preg_grep('/\.part$/', $filesBelow($root))
    && [] === preg_grep('#^win11/.#', $filesBelow($root))
);
$reset();
$pass();
$t->check(
    'the next cycle resumes: 3 file requests, 4 moved, Verified, and .fog-pull/10.7 is gone',
    [' * Image Win11: pulled over HTTPS, 4 fetched, 0 kept'] === $log && $same()
    && 3 === count(array_filter($requests, function ($r) {
        return 'file' === $r['q']['op'];
    }))
    && ['.fog-pull/'] === preg_grep('#^\.fog-pull#', $filesBelow($root))
);
$reset();
TestPull::$clock = 1800000000;
$pull = $newPull();
TestPull::$imageIDs = [10, 11];
$onRequest = function ($q) {
    TestPull::$clock += 900;
};
$pass($pull);
TestPull::$imageIDs = [10];
$t->check(
    'the time bound: the next image is not started',
    1 === count($requests)
);

// The sweep keeps only a paused id.
$fresh();
mkdir($root . '/.fog-pull/33/x', 0700, true);
file_put_contents($root . '/.fog-pull/33/x/a.part', 'x');
file_put_contents($root . '/.fog-pull/stray', 'x');
symlink($outside, $root . '/.fog-pull/44');
$reset();
$pull = $newPull();
$pull->sweep($node, [33]);
$t->check(
    'the sweep keeps the paused id and removes every other entry; a link is removed, not followed',
    ['.fog-pull/', '.fog-pull/33/', '.fog-pull/33/x/', '.fog-pull/33/x/a.part'] === preg_grep('#^\.fog-pull#', $filesBelow($root))
    && 'outside' === file_get_contents($outside . '/keep.txt')
);
$pull->sweep($node, []);
$t->check('the sweep with nothing kept empties .fog-pull', ['.fog-pull/'] === preg_grep('#^\.fog-pull#', $filesBelow($root)));

// The sweep does not run after an exception: the pass never made its keep
// list, so the sweep would delete the staged files of the images it did not
// reach. A short body kills the child inside a frame, which leaves its .part
// file; record() then throws, as a database error would. The next good pass
// cleans up.
$fresh();
mkdir($root . '/.fog-pull/11', 0700, true);
file_put_contents($root . '/.fog-pull/11/staged.ok', 'x');
$reset();
$serve['d1p1.img'] = function () use ($files) {
    return [200, substr($files['d1p1.img'], 0, 100), ''];
};
TestPull::$recordThrows = new \PDOException('database gone');
$thrown = null;
try {
    $pass();
} catch (\PDOException $e) {
    $thrown = $e->getMessage();
}
$t->check('an exception from record() reaches the caller', 'database gone' === $thrown);
$t->check(
    'an exception from record(): the staged files of an image the pass did not reach stay, and one line says so',
    is_file($root . '/.fog-pull/11/staged.ok')
    && [' * The image pull pass stopped early. The cleanup of the staged files was skipped.'] === $log
);
$reset();
$pass();
$t->check(
    'the next good pass pulls the image and empties .fog-pull',
    $same() && ['.fog-pull/'] === preg_grep('#^\.fog-pull#', $filesBelow($root))
);

// Mid-pull eligibility flip.
$fresh();
$reset();
$onRequest = function ($q) {
    if ('file' === $q['op']) {
        TestPull::$eligible = false;
    }
};
$pass();
$t->check(
    'the node stops pulling mid-image: no row, one log line',
    [] === TestPull::$records && [' * Image Win11: no longer eligible or changed on this server, pull stopped'] === $log
);
// The image stops being eligible after the last check of the pull and before
// the move (#3806). Only the source's own check in beforeMove() sees it.
$fresh();
$reset();
$pass();
$reset();
$masterGen = 5;
$setMaster(['d1.mbr' => 'the next generation'] + $files);
$asked = 0;
TestPull::$eligible = function () use (&$asked) {
    if (in_array('beforeMove', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
        $asked++;
        return false;
    }
    return true;
};
$pass();
$t->check('the source reads the state again before the move', 1 === $asked);
$t->check(
    'the image changed just before the move: no row, one log line',
    [] === TestPull::$records
    && [' * Image Win11: not replaced. A task uses it, it changed on this server, or its folder has the files of another image'] === $log
);
$t->check(
    'the image changed just before the move: the live copy stays',
    $files['d1.mbr'] === file_get_contents($root . '/win11/d1.mbr')
);
$setMaster($files);
$reset();
$serve[':manifest'] = function () {
    TestPull::$eligible = false;
    return [403, 'Forbidden', ''];
};
$pass();
$t->check(
    'a failure after the image stopped being eligible: no Failed row',
    [] === TestPull::$records && [' * Image Win11: no longer eligible or changed on this server, pull stopped'] === $log
);
$reset();
TestPull::$eligible = false;
$pass();
$t->check('an image that is not eligible is not requested', [] === $requests && [] === TestPull::$records);

// Run-as refusals: the lftp lines, a Failed row, no request, no child.
foreach ([
    'no account' => [null, '/usr/bin/setpriv', 'default', 'cannot run as the storage account, because the storage account "'],
    'a root account' => [['uid' => 0, 'gid' => 0, 'name' => 'root', 'dir' => '/root'], '/usr/bin/setpriv', 'default', 'because the storage account is root.'],
    'no setpriv' => ['default', null, 'default', 'because the setpriv command is not installed.'],
    'no helper script' => ['default', '/usr/bin/setpriv', null, 'the image pull helper is not installed.'],
] as $label => list($runAs, $setpriv, $scr, $needle)) {
    $fresh();
    $reset();
    $pass($newPull($runAs, $setpriv, $scr));
    $t->check(
        "$label: Failed, no request, nothing written",
        [ImageIntegrity::FAILED] === $state() && [] === $requests && [] === $filesBelow($root)
        && false !== strpos($lastRow()['message'], $needle)
        && 0 === strpos($lastRow()['message'], 'Not syncing Image Win11: ')
    );
}

// An IPv6 master is bracketed.
$fresh();
$reset();
TestPull::$master['ngmHostname'] = 'fd00::5';
$pass();
$t->check(
    'an IPv6 master: the URL host is bracketed',
    0 === strpos($requests[0]['url'], 'https://[fd00::5]/fog/service/content.php?')
);

// ---------------------------------------------------------------------------
// 7. The child in process and over raw pipes.
// ---------------------------------------------------------------------------
$runChild = function (array $job, string $tail = '', ?callable $setup = null) {
    $in = fopen('php://temp', 'w+');
    fwrite($in, json_encode(['job' => $job], JSON_UNESCAPED_SLASHES) . "\n" . $tail);
    rewind($in);
    $out = fopen('php://temp', 'w+');
    $child = new ImagePullChild($in, $out);
    $chmods = [];
    $child->chmod = function ($p, $m) use (&$chmods) {
        $chmods[] = [$p, $m];
        return chmod($p, $m);
    };
    if ($setup) {
        $setup($child);
    }
    $code = $child->run();
    rewind($out);
    $lines = array_map(function ($l) {
        return json_decode($l, true);
    }, array_filter(explode("\n", (string)stream_get_contents($out))));
    return [$code, array_values($lines), $chmods];
};
$entry = function ($path, $content) {
    return ['path' => $path, 'size' => strlen($content), 'sha256' => hash('sha256', $content)];
};
$fresh();
$frame = function ($path, $content) {
    return json_encode(['file' => $path, 'size' => strlen($content)]) . "\n" . $content;
};
list($code, $lines, $chmods) = $runChild(
    ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('a/b/c.img', 'abc')], 'cached' => []],
    $frame('a/b/c.img', 'abc') . "{\"move\":true}\n"
);
$t->check(
    'the child: need, listed, wrote, ready, moved, done',
    0 === $code && ['need', 'listed', 'wrote', 'ready', 'moved', 'done'] === array_map(function ($l) {
        return array_keys($l)[0];
    }, $lines)
    && ['staged' => 1, 'extra' => 0] === $lines[3]['ready']
);
$t->check(
    'the child: the file gets FILE_MODE in the temporary folder, and each folder it makes DIR_MODE at the move, through the seam',
    [
        [$root . '/img', ImagePullChild::DIR_MODE],
        [$root . '/.fog-pull', 0700],
        [$root . '/.fog-pull/10', 0700],
    ] === array_slice($chmods, 0, 3)
    && ImagePullChild::FILE_MODE === $chmods[3][1]
    && 0 === strpos($chmods[3][0], $root . '/.fog-pull/10/')
    && [
        [$root . '/img/a', ImagePullChild::DIR_MODE],
        [$root . '/img/a/b', ImagePullChild::DIR_MODE],
    ] === array_slice($chmods, 4)
);
$t->check(
    'the modes are the ones an FTP-pushed image has in the lab: files 0644, folders 0755',
    0644 === ImagePullChild::FILE_MODE && 0755 === ImagePullChild::DIR_MODE
);
list($code, $lines) = $runChild(
    ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('a/b/c.img', 'abc'), $entry('n.img', 'new')], 'cached' => []],
    '',
    function ($child) use ($root) {
        $child->devOf = function ($p) use ($root) {
            return 0 === strpos($p, $root . '/.fog-pull') ? 1 : 2;
        };
    }
);
$t->check(
    'the child: a temporary folder on another file system fails with the st_dev message',
    ['failed' => 'Image folder is on another file system than ' . $root . '; an HTTPS pull needs one file system'] === end($lines)
    && !file_exists($root . '/.fog-pull/10')
);
list($code, $lines) = $runChild(
    ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('a/b/c.img', 'abc')], 'cached' => []],
    '',
    function ($child) {
        $child->devOf = function ($p) {
            return 1 === preg_match('/fog-pull/', $p) ? 1 : 2;
        };
    }
);
$t->check(
    'the child: no need and nothing staged, no st_dev check: it is ready with nothing to move',
    ['ready' => ['staged' => 0, 'extra' => 0]] === end($lines)
);
list($code, $lines) = $runChild(
    ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('z.img', 'zzzz')], 'cached' => []],
    json_encode(['file' => 'z.img', 'size' => 4]) . "\nzz"
);
$t->check(
    'the child: input that ends inside a frame exits 3, with no reply after listed, and keeps the temporary folder',
    3 === $code && ['need', 'listed'] === array_map(function ($l) {
        return array_keys($l)[0];
    }, $lines)
    && !file_exists($root . '/img/z.img') && is_dir($root . '/.fog-pull/10')
    && [] === array_diff((array)scandir($root . '/.fog-pull/10'), ['.', '..'])
);
list($code, $lines) = $runChild(
    ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('z.img', 'zzzz')], 'cached' => []],
    json_encode(['file' => 'z.img', 'size' => 4]) . "\nyyyy"
);
$t->check(
    'the child: a mismatch sends error then failed, and writes no target',
    0 === $code && ['error' => 'z.img', 'message' => 'The file does not match the manifest'] === $lines[2]
    && ['failed' => 'The file does not match the manifest'] === $lines[3]
    && !file_exists($root . '/img/z.img')
);
list($code, $lines) = $runChild(
    ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('z.img', 'zzzz')], 'cached' => []],
    json_encode(['file' => 'other.img', 'size' => 4]) . "\nzzzz"
);
$t->check('the child: a frame it did not ask for fails', ['failed' => 'The image pull helper got a frame it did not ask for'] === end($lines));
list($code, $lines) = $runChild(
    ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('z.img', 'zzzz')], 'cached' => []]
);
$t->check('the child: end of input where a frame is due ends with no reply', 0 === $code && ['listed' => 1] === end($lines));

// An existing temporary folder must be 0700 and owned by the account.
$tmpRefused = 'The temporary folder cannot be used: it must be a folder of mode 0700 owned by the storage account';
$job = ['image' => 10, 'root' => $root, 'folder' => 'img', 'manifest' => [$entry('z.img', 'zzzz')], 'cached' => []];
foreach ([
    '.fog-pull is 0755' => ['.fog-pull', 0755, false],
    '.fog-pull/10 is 0750' => ['.fog-pull/10', 0750, false],
    '.fog-pull is owned by another uid' => ['.fog-pull', 0700, true],
] as $label => list($rel, $mode, $otherOwner)) {
    $fresh();
    mkdir($root . '/.fog-pull/10', 0700, true);
    chmod($root . '/.fog-pull', 0700);
    chmod($root . '/.fog-pull/10', 0700);
    chmod($root . '/' . $rel, $mode);
    list($code, $lines) = $runChild($job, '', function ($child) use ($otherOwner) {
        if ($otherOwner) {
            $child->uid = $child->uid + 1;
        }
    });
    $t->check(
        "the child: an existing temporary folder is refused when $label",
        ['failed' => $tmpRefused] === end($lines) && $mode === (fileperms($root . '/' . $rel) & 07777)
    );
}
$fresh();
mkdir($root . '/.fog-pull/10', 0700, true);
chmod($root . '/.fog-pull', 0700);
list($code, $lines) = $runChild($job);
$t->check('the child: an existing 0700 temporary folder of this uid is used', ['listed' => 1] === end($lines));
// Storage where no folder can be made, such as a read-only share (#4725). Root
// can write everywhere.
$noFolder = ['failed' => 'The temporary folder cannot be made: Permission denied'];
foreach (0 === posix_geteuid() ? [] : [
    'nothing to change: the image is right' => ['zzzz', [], ['done' => true]],
    'a file is needed: the reason is named' => ['old!', [], $noFolder],
    'a file is too much: the reason is named' => ['zzzz', ['more.img'], $noFolder],
] as $label => list($content, $more, $want)) {
    $fresh();
    exec('rm -rf ' . escapeshellarg($root . '/.fog-pull'));
    is_dir($root . '/img') || mkdir($root . '/img', 0755, true);
    file_put_contents($root . '/img/z.img', $content);
    foreach ($more as $name) {
        file_put_contents($root . '/img/' . $name, 'x');
    }
    chmod($root, 0555);
    list($code, $lines) = $runChild($job, json_encode(['move' => true]) . "\n");
    chmod($root, 0755);
    $last = end($lines);
    $t->check(
        "the child, no temporary folder can be made, $label: " . json_encode($last),
        $want === $last
    );
    $t->check("$label: the file stays", md5($content) === md5_file($root . '/img/z.img'));
}

// The daemon and the child check a path with the same rule, and name the
// temporary folder the same.
$parity = true;
foreach (['d1p1.img', 'sub/d1p2.img', '../x', 'a/../b', '/etc/passwd', 'a//b', './a', 'a/.', '', 'a\\b', "a\0b", 'a b', ".fog-pull/x"] as $p) {
    $parity = $parity && ImagePull::safePath($p) === ImagePullChild::safePath($p);
}
$t->check('ImagePull::safePath() and the child agree on every input', $parity);
$t->check(
    'the parity inputs include both answers',
    ImagePull::safePath('sub/d1p2.img') && !ImagePull::safePath('../x') && !ImagePull::safePath('a//b')
    && !ImagePull::safePath('/etc/passwd')
);
$t->check('ImagePull::PULL_DIR equals the child PULL_DIR', ImagePull::PULL_DIR === ImagePullChild::PULL_DIR);

// The real script over raw pipes, as the daemon runs it: 5000 files listed
// before the daemon writes anything, without a deadlock.
$fresh();
mkdir($root . '/big');
$manifest = [];
for ($i = 0; $i < 5000; $i++) {
    $c = "file $i";
    file_put_contents($root . '/big/f' . $i . '.img', $c);
    $manifest[] = $entry('f' . $i . '.img', $c);
}
$manifest[] = $entry('missing.img', 'gone');
$proc = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
fwrite($pipes[0], json_encode(['job' => ['image' => 12, 'root' => $root, 'folder' => 'big', 'manifest' => $manifest, 'cached' => []]]) . "\n");
$have = 0;
$need = [];
$t0 = microtime(true);
while (false !== ($l = fgets($pipes[1]))) {
    $m = json_decode($l, true);
    if (isset($m['have'])) {
        $have++;
    } elseif (isset($m['need'])) {
        $need[] = $m['need'];
    } elseif (isset($m['listed'])) {
        break;
    }
}
fwrite($pipes[0], json_encode(['file' => 'missing.img', 'size' => 4]) . "\ngone");
$tail = [];
while (false !== ($l = fgets($pipes[1]))) {
    $tail[] = json_decode($l, true);
    // The child waits for the move line after "ready".
    if (isset($tail[count($tail) - 1]['ready'])) {
        fwrite($pipes[0], "{\"move\":true}\n");
    }
}
fclose($pipes[0]);
fclose($pipes[1]);
$exit = proc_close($proc);
$t->check(
    'the script: 5000 have, 1 need, then wrote, ready, moved and done, exit 0, no deadlock',
    5000 === $have && ['missing.img'] === $need && 'missing.img' === ($tail[0]['wrote'] ?? null)
    && ['staged' => 1, 'extra' => 0] === ($tail[1]['ready'] ?? null) && 'missing.img' === ($tail[2]['moved'] ?? null)
    && ['done' => true] === ($tail[3] ?? null) && 0 === $exit && microtime(true) - $t0 < 60
);
$proc = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
fwrite($pipes[0], "not a job\n");
fclose($pipes[0]);
$reply = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$t->check(
    'the script: a first line that is not a job fails, exit 2',
    "{\"failed\":\"Image pull helper got no job\"}\n" === $reply && 2 === proc_close($proc)
);

// ---------------------------------------------------------------------------
// 8. Source rules.
// ---------------------------------------------------------------------------
$childSrc = (string)file_get_contents($script);
$code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $childSrc);
// The one require loads an installed class file that the daemon names,
// checked as chunk-index.php checks it (#2668). Three classes go through it:
// the chunker, and the two of the WIM reader (#3577). Nothing else is loaded.
preg_match_all('#\'(/src/[A-Za-z/]+\.php)\'#', $code, $loaded);
sort($loaded[1]);
$t->check(
    'imagepull.php has no database, no curl, no secret and no FOG boot',
    1 !== preg_match('/\b(PDO|mysqli|curl_\w+|FOG_STORAGENODE_MYSQLPASS|getSetting|include|fsockopen|stream_socket_client|file_get_contents\s*\(\s*[\'"]https?)/i', $code)
    && 1 === preg_match_all('/\brequire\b/', $code)
    && 1 === preg_match('/\$suffix !== substr\(\$classFile.*?is_link\(\$classFile\).*?require \$classFile;/s', $code)
    && ['/src/Router/HTTPResponseCodes.php', '/src/Util/ImageChunker.php', '/src/Util/WimFile.php'] === $loaded[1]
);
$t->check(
    'imagepull.php refuses to run as root',
    1 === preg_match('/0 === posix_geteuid\(\).*?exit\(1\)/s', $code)
);
$pull = new class(['uid' => 4242, 'gid' => 4343, 'name' => 'a', 'dir' => '/'], '/usr/bin/setpriv', [], '/opt/fog/service/FOGSyncReplicator/imagepull.php', function () {
}) extends ImagePull {
    public function argv(): array
    {
        return $this->childCommand();
    }
};
$t->check(
    'the daemon starts imagepull.php through setpriv as the storage account',
    ['/usr/bin/setpriv', '--reuid=4242', '--regid=4343', '--init-groups', '--', PHP_BINARY, '/opt/fog/service/FOGSyncReplicator/imagepull.php']
        === $pull->argv()
);
$svcSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/FOGService.php');
$t->check(
    'the pull pass finds imagepull.php beside the daemon script, never a link',
    1 === preg_match("#dirname\(\\\$self\) \. '/imagepull\.php'.*?!is_link\(\\\$script\) && is_file\(\\\$script\)#s", $svcSrc)
);

ImagePull::$fetcher = null;
/** Records the publication steps driven by the source callbacks. */
final class PullPublicationOrder
{
    /** @var string[] */
    private array $events = [];

    public function add(string $step): void
    {
        $this->events[] = $step;
    }

    public function take(): string
    {
        $order = implode(',', $this->events);
        $this->events = [];
        return $order;
    }
}

$moveEvents = new PullPublicationOrder();
$moveEligible = false;
$movePlacementMatches = false;
$source = new ImagePullNodeSource((object)['id' => 2], [], 3, [
    'eligible' => static function () use ($moveEvents, &$moveEligible): bool {
        $moveEvents->add('eligibility');
        return $moveEligible;
    },
    'record' => static function () use ($moveEvents): void {
        $moveEvents->add('record');
    }
]);
$source->setReceiverCheck(static function () use ($moveEvents, &$movePlacementMatches): bool {
    $moveEvents->add('placement');
    return $movePlacementMatches;
});
$t->check('an ineligible node pull refuses before resolving placement',
    !$source->beforeMove(true) && 'eligibility' === $moveEvents->take());
$moveEligible = true;
$t->check('an eligible node pull checks placement before recording a move',
    !$source->beforeMove(true) && 'eligibility,placement' === $moveEvents->take());
$movePlacementMatches = true;
$t->check('matching placement is checked after eligibility and before publication',
    $source->beforeMove(true) && 'eligibility,placement,record' === $moveEvents->take());
$movePlacementMatches = false;
$t->check('a moved pool is never marked verified',
    'stopped' === $source->done(1, [], []) && 'eligibility,placement' === $moveEvents->take());
// A pool that cannot be read now. A throw would end the pass for all images.
$source->setReceiverCheck(static function (): bool {
    throw new \RuntimeException('pool unmounted');
});
foreach ([
    'beforeMove' => [false, [true]],
    'done' => ['stopped', [1, [], []]],
    'failed' => ['stopped', ['why', 1, 0]],
    'cut' => ['stopped', ['why', 1, 0]]
] as $method => list($want, $args)) {
    try {
        $got = $source->$method(...$args);
    } catch (\RuntimeException $e) {
        $got = 'threw: ' . $e->getMessage();
    }
    $t->check(
        "a pool that cannot be read at $method(): it answers no, and no row is written",
        $want === $got && 'eligibility' === $moveEvents->take()
    );
}

$t->finish();
