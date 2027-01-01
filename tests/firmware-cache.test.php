<?php
/**
 * The LVFS firmware cache: FirmwareCache::resolve(), its production fetcher,
 * and the schema step that seeds the Firmware Update task (#2465).
 *
 * THE RISK. service/firmware-cache.php has no credential: FOS cannot present
 * one. What stops a stranger making this server fetch from the LVFS is the
 * task gate in resolve(). What stops a bad download reaching a later request
 * is the SHA-256 and size check before a CAB is stored. What keeps the
 * metadata and its signature in step is that the two refresh together.
 *
 * WHAT THIS PINS, by driving the real resolve() with a temp directory, a stub
 * fetcher that counts calls, a stub free-space reader and a 1024 byte cap.
 * The fake database answers the host, MAC and task lookups the real code
 * sends:
 *   - the gate: no MAC, an unknown MAC, no task, another task type, a
 *     Firmware Update task that is not in progress: null, no fetch. A
 *     Secure Boot dbx Update task (ttID 32) in progress passes the same
 *     gate; a queued one does not (#2489).
 *   - a bad file name or a bad SHA-256: null, no fetch.
 *   - a CAB is kept only for status 200, a size up to the cap and a SHA-256
 *     match; a cached match is served with no fetch.
 *   - a failed CAB download is logged and retried after 15 minutes.
 *   - below the disk floor, or with the free space unreadable, no fetch.
 *   - the metadata pair: fetched together, again only after 24 hours, kept
 *     old when either fetch fails, and not retried for 15 minutes.
 *   - the production fetcher, through a real `php -S`: the whole body lands
 *     in the file and none of it on standard output, a 302 is followed, a
 *     404 is a 404, and a body over the cap is a transport error.
 *   - the schema step seeds task type 30.
 *
 * Usage: php tests/firmware-cache.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Agent\SoftwareCache;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\FirmwareCache;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/firmware-task-fixture.php';

// System's constructor defines this at boot; the harness does not boot it.
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '0.0.0-test');
}

FogTestHarness::boot('firmware-cache');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

const FWC_MAC = '52:54:00:24:57:01';

// What the stubs see and do, in one object the closures share:
//   state       the task the database holds; each case sets the one it needs
//   macLookups  how many times the host was looked up by MAC
//   answers     URL => [status, body] for the fetcher; a null body writes
//               nothing
//   calls       the URLs the fetcher was called with, in order
//   free        what the free-space reader returns
$spy = new class {
    /** @var array */
    public $state = [];
    /** @var int */
    public $macLookups = 0;
    /** @var array */
    public $answers = [];
    /** @var array */
    public $calls = [];
    /** @var int|float|false */
    public $free = 0;
    /** @var string the FOG_FIRMWARE_APPROVAL value */
    public $mode = 'off';
    /** @var string whether outgoing firmware downloads are disabled */
    public $offline = '0';
    /** @var array firmwareDecision rows: fdCab, fdSha256, fdState */
    public $decisions = [];
    /** @var int how many times firmwareDecision was read */
    public $decisionQueries = 0;
};
// The checks read the counters through these. PHPStan keeps the value it
// last saw assigned to a property, and the stubs change it out of its sight.
$calls = function () use ($spy) {
    return $spy->calls;
};
$lookups = function () use ($spy) {
    return $spy->macLookups;
};
$updating = function (array $over = []) {
    return array_merge(
        [
            'hasTask' => true,
            'type' => TaskType::FIRMWARE_UPDATE,
            'state' => TaskState::getProgressState(),
        ],
        $over
    );
};

// ---------------------------------------------------------------------------
// The fake database: one host, 12, with the MAC above and one task.
// ---------------------------------------------------------------------------
$taskResponder = firmwareTaskResponder(
    FWC_MAC,
    function () use ($spy) {
        return $spy->state;
    },
    function () use ($spy) {
        $spy->macLookups++;
    }
);
// The approval setting and the decision rows (#2457, phase 3). Every section
// before 8 runs with FOG_FIRMWARE_APPROVAL off and no decision row, which is
// today's behavior. The cache of settings is off, so a section changes the
// mode by setting $spy->mode.
\FOG\Base\FOGBase::$settingsCacheTTL = 0;
// Read and reset through closures, as $calls and $lookups are: PHPStan keeps
// the value it last saw assigned to a property, and the stubs change it out
// of its sight.
$decisionRows = function () use ($spy) {
    return $spy->decisions;
};
$decisionQueries = function () use ($spy) {
    return $spy->decisionQueries;
};
$resetQueries = function () use ($spy) {
    $spy->decisionQueries = 0;
};
$db->responder = function ($sql, $params) use ($taskResponder, $spy, $decisionRows) {
    // $spy is still used below for the mode and the query count.
    $flat = (string)preg_replace('/\s+/', ' ', $sql);
    if (false !== strpos($flat, 'FROM `globalSettings`')) {
        return [
            ['settingKey' => 'FOG_FIRMWARE_APPROVAL', 'settingValue' => $spy->mode],
            ['settingKey' => FirmwareCache::OFFLINE_SETTING, 'settingValue' => $spy->offline],
        ];
    }
    if (false !== strpos($flat, 'FROM `firmwareDecision`')) {
        $spy->decisionQueries++;
        return array_values(array_filter(
            $decisionRows(),
            function ($row) use ($params) {
                return $row['fdSha256'] === ($params[':sha'] ?? null);
            }
        ));
    }
    return $taskResponder($sql, $params);
};

// ---------------------------------------------------------------------------
// The stubs: a fetcher that counts its calls, and a free-space reader.
// ---------------------------------------------------------------------------
$root = sys_get_temp_dir() . '/fwc-' . getmypid();
register_shutdown_function(function () use ($root) {
    foreach ((array)glob($root . '/*/{,.}*', GLOB_BRACE) as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    foreach ((array)glob($root . '/*/www/*') as $f) {
        @unlink($f);
    }
    foreach ((array)glob($root . '/*', GLOB_ONLYDIR) as $d) {
        @rmdir($d . '/www');
        @rmdir($d);
    }
    @rmdir($root);
});
@mkdir($root, 0700, true);
$n = 0;
$freshDir = function () use ($root, &$n) {
    $dir = $root . '/c' . (++$n);
    mkdir($dir, 0700);
    return $dir;
};

$fetch = function (string $url, string $dest) use ($spy) {
    $spy->calls[] = $url;
    list($status, $body) = $spy->answers[$url] ?? [404, null];
    if (null !== $body) {
        file_put_contents($dest, $body);
    }
    return $status;
};
$freeBytes = function (string $dir) use ($spy) {
    return $spy->free;
};
$cacheFor = function (string $dir) use ($fetch, $freeBytes) {
    return new FirmwareCache($dir, $fetch, $freeBytes, 1024);
};
$parts = function (string $dir) {
    return array_values(array_filter(
        (array)scandir($dir),
        function ($f) {
            return '.part' === substr((string)$f, -5);
        }
    ));
};

$spy->state = $updating();
$spy->free = 10 * SoftwareCache::MIN_FREE_BYTES;

if (($argv[1] ?? '') === '--inventory-worker') {
    $workerDir = $argv[2];
    $failure = ($argv[3] ?? '') === 'fail';
    $spy->state = $updating(['type' => TaskType::FIRMWARE_INVENTORY,
        'reportTokenHash' => hash('sha256', str_repeat('a', 64))]);
    $worker = new FirmwareCache($workerDir, static function (string $url, string $dest) use ($workerDir, $failure): int {
        file_put_contents($workerDir . '/downloads', basename($url) . "\n", FILE_APPEND | LOCK_EX);
        usleep(100000);
        if ($failure) {
            return 503;
        }
        file_put_contents($dest, 'synthetic catalog');
        return 200;
    }, $freeBytes, 1024);
    $file = $worker->openInventoryMetadata(FWC_MAC, FirmwareCache::METADATA[0], str_repeat('a', 64), 7);
    $t->check('the Inventory worker gets the expected metadata response', is_resource($file) !== $failure);
    if (is_resource($file)) {
        fclose($file);
    }
    $t->finish();
    exit;
}

$inventoryChecks = function () use ($spy, $updating, $freshDir, $cacheFor, $t, $calls): void {
    $spy->state = $updating(['type' => TaskType::FIRMWARE_INVENTORY,
        'reportTokenHash' => hash('sha256', str_repeat('a', 64))]);
    $dir = $freshDir();
    $cache = $cacheFor($dir);
    $token = str_repeat('a', 64);
    $spy->calls = [];
    $t->check('Inventory metadata refuses another task, a wrong token, CABs and the legacy GET',
        $cache->openInventoryMetadata(FWC_MAC, FirmwareCache::METADATA[0], $token, 8) === null
        && $cache->openInventoryMetadata(FWC_MAC, FirmwareCache::METADATA[0], str_repeat('b', 64), 7) === null
        && $cache->openInventoryMetadata(FWC_MAC, 'sample.cab', $token, 7) === null
        && $cache->resolve(FWC_MAC, FirmwareCache::METADATA[0], '') === null
        && $calls() === []);
    foreach ([
        '' => FirmwareCache::METADATA,
        'fail' => [FirmwareCache::METADATA[0]],
    ] as $mode => $expected) {
        $dir = $freshDir();
        $workers = [];
        foreach (range(1, 4) as $index) {
            $log = $dir . '/inventory-' . $index . '.log';
            $workers[] = proc_open([PHP_BINARY, __FILE__, '--inventory-worker', $dir, $mode], [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $log, 'a'],
                2 => ['file', $log, 'a'],
            ], $pipes);
        }
        $exits = [];
        foreach ($workers as $worker) {
            $exits[] = is_resource($worker) ? proc_close($worker) : 1;
        }
        $t->check($mode === ''
            ? 'four simultaneous Inventory reads start exactly one catalog-pair download'
            : 'four simultaneous Inventory reads share the failed refresh backoff',
            $exits === [0, 0, 0, 0] && @file($dir . '/downloads', FILE_IGNORE_NEW_LINES) === $expected);
    }
};
if (($argv[1] ?? '') === '--inventory-only') {
    $inventoryChecks();
    $t->finish();
    exit;
}

// The fault log FOGBase::logFault() writes, under the harness's log
// directory. The directory is the installer's in production, so it is made
// here.
$faultDir = rtrim(FOG_LOG_DIR, '/') . '/'
    . (new \ReflectionClassConstant(\FOG\Base\FOGBase::class, 'FAULT_LOG_SUBDIR'))->getValue();
@mkdir($faultDir, 0700, true);
$faults = function () use ($faultDir) {
    $text = '';
    foreach ((array)glob($faultDir . '/*') as $file) {
        $text .= (string)file_get_contents($file);
    }
    return $text;
};
$clearFaults = function () use ($faultDir) {
    foreach ((array)glob($faultDir . '/*') as $file) {
        @unlink($file);
    }
};

$cdn = 'https://cdn.fwupd.org/downloads/';
$cab = '3f1c9e-KIOXIA_AGGA4104.cab';
$body = str_repeat("CAB\x00##  \r\n\t", 50);
$sha = hash('sha256', $body);
$xml = 'firmware.xml.zst';
$jcat = 'firmware.xml.zst.jcat';

// A second request in its own PHP process shares the first request's cache.
if ('--parallel-cab' === ($argv[1] ?? '')) {
    $peerDir = $argv[2];
    $start = $peerDir . '/peer.start';
    for ($i = 0; $i < 2000 && !is_file($start); $i++) {
        usleep(10000);
        clearstatcache(true, $start);
    }
    $lock = @fopen($peerDir . '/' . $cab . '.lock', 'r+');
    if (false === $lock || flock($lock, LOCK_EX | LOCK_NB)) {
        exit(1);
    }
    fclose($lock);
    fwrite(STDOUT, "CAB lock held\n");
    $got = $cacheFor($peerDir)->resolve(FWC_MAC, $cab, $sha);
    FogTestHarness::verdict(null === $got && [] === $calls() && '' === $faults() ? 0 : 1);
}

// ---------------------------------------------------------------------------
// 1. The task gate.
// ---------------------------------------------------------------------------
$dir = $freshDir();
$cache = $cacheFor($dir);
$spy->answers = [$cdn . $cab => [200, $body]];
$refusedBy = [
    'no MAC' => [[], ''],
    'an unknown MAC' => [[], '52:54:00:99:99:99'],
    'a host with no task' => [['hasTask' => false], FWC_MAC],
    'a Firmware Inventory task in progress' => [
        ['type' => TaskType::FIRMWARE_INVENTORY],
        FWC_MAC,
    ],
    'a Disk Diagnostics task in progress' => [
        ['type' => TaskType::DISK_DIAGNOSTICS],
        FWC_MAC,
    ],
    'a queued Firmware Update task' => [
        ['state' => TaskState::getQueuedState()],
        FWC_MAC,
    ],
    'a complete Firmware Update task' => [
        ['state' => TaskState::getCompleteState()],
        FWC_MAC,
    ],
    'a queued Secure Boot dbx Update task' => [
        ['type' => TaskType::DBX_UPDATE, 'state' => TaskState::getQueuedState()],
        FWC_MAC,
    ],
];
foreach ($refusedBy as $what => list($over, $mac)) {
    $spy->state = $updating($over);
    $spy->calls = [];
    $t->check(
        "$what: a CAB gives null and no fetch",
        null === $cache->resolve($mac, $cab, $sha) && [] === $calls()
    );
    $t->check(
        "$what: the metadata gives null and no fetch",
        null === $cache->resolve($mac, $xml, '') && [] === $calls()
    );
}
$spy->state = $updating();
$spy->macLookups = 0;
$cache->resolve('  ', $cab, $sha);
$t->check('a blank MAC costs no host lookup', 0 === $lookups());
$spy->calls = [];
$got = $cache->resolve(FWC_MAC, $cab, $sha);
$t->check(
    'a Firmware Update task in progress: the CAB is fetched from the LVFS, stored and served',
    $dir . '/' . $cab === $got
        && [$cdn . $cab] === $calls()
        && $body === file_get_contents($got)
);
$t->check('the download left no part file', [] === $parts($dir));
// A Secure Boot dbx Update task passes the same gate (#2489). A new CAB name
// and body, so the answer must come from a fetch and not from the cache.
$dbxCab = '7a2d51-UEFI_DBX.cab';
$dbxBody = str_repeat("DBX\x00##  \r\n\t", 40);
$spy->answers[$cdn . $dbxCab] = [200, $dbxBody];
$spy->state = $updating(['type' => TaskType::DBX_UPDATE]);
$spy->calls = [];
$got = $cache->resolve(FWC_MAC, $dbxCab, hash('sha256', $dbxBody));
$t->check(
    'a Secure Boot dbx Update task in progress: the CAB is fetched from the LVFS, stored and served',
    $dir . '/' . $dbxCab === $got
        && [$cdn . $dbxCab] === $calls()
        && $dbxBody === file_get_contents((string)$got)
);
// Later sections expect the Firmware Update task.
$spy->state = $updating();

// ---------------------------------------------------------------------------
// 2. Bad names and bad hashes never reach the database or the fetcher.
// ---------------------------------------------------------------------------
$badNames = [
    '../x', 'a.cab?x', 'http://evil/x.cab', 'x.CAB.php', 'x.CAB', "x.cab\n",
    '.x.cab', '-x.cab', 'x.cab/', '/etc/x.cab', 'a/../b.cab', 'x cab.cab',
    'x.cab.lock', 'metadata.lock', '', '.cab', str_repeat('a', 202) . '.cab',
];
$badShas = [
    '', strtoupper($sha), substr($sha, 1), $sha . '0', $sha . "\n",
    str_repeat('g', 64), str_repeat('a', 63) . ' ',
];
$spy->macLookups = 0;
$spy->calls = [];
$allNull = true;
foreach ($badNames as $name) {
    $allNull = $allNull && null === $cache->resolve(FWC_MAC, $name, $sha);
}
$t->check('a bad file name gives null', $allNull);
$allNull = true;
foreach ($badShas as $bad) {
    $allNull = $allNull && null === $cache->resolve(FWC_MAC, 'new.cab', $bad);
}
$t->check('a bad SHA-256 gives null', $allNull);
$t->check(
    'and neither looks the host up or calls the fetcher',
    0 === $lookups() && [] === $calls()
);
$t->check(
    'the longest name the pattern allows is accepted',
    1 === preg_match(FirmwareCache::CAB_NAME, str_repeat('a', 201) . '.cab')
        && 0 === preg_match(FirmwareCache::CAB_NAME, str_repeat('a', 202) . '.cab')
);

// ---------------------------------------------------------------------------
// 3. A CAB is kept only when it is whole and matches.
// ---------------------------------------------------------------------------
$spy->calls = [];
$t->check(
    'a cached CAB that matches is served with no fetch',
    $dir . '/' . $cab === $cache->resolve(FWC_MAC, $cab, $sha) && [] === $calls()
);
$refusedCab = [
    'status 404' => [404, null],
    'status 0, a transport error' => [0, 'partial'],
    'status 302 with the right bytes' => [302, 'RIGHT'],
    'status 500 with the right bytes' => [500, 'RIGHT'],
    'status 200 with wrong bytes' => [200, 'wrong bytes'],
    'status 200 with nothing written' => [200, null],
];
foreach ($refusedCab as $what => list($status, $bytes)) {
    $name = 'r' . md5($what) . '.cab';
    $right = null === $bytes ? 'never written' : 'RIGHT';
    $spy->answers = [$cdn . $name => [$status, $bytes]];
    $spy->calls = [];
    $t->check(
        "$what: null, the fetcher was called once, nothing is stored",
        null === $cache->resolve(FWC_MAC, $name, hash('sha256', $right))
            && [$cdn . $name] === $calls()
            && !file_exists($dir . '/' . $name)
            && [] === $parts($dir)
    );
}
$exact = str_repeat('e', 1024);
$over = str_repeat('o', 1025);
$spy->answers = [
    $cdn . 'exact.cab' => [200, $exact],
    $cdn . 'over.cab' => [200, $over],
];
$t->check(
    'a body of exactly the cap is stored',
    $dir . '/exact.cab' === $cache->resolve(FWC_MAC, 'exact.cab', hash('sha256', $exact))
);
$t->check(
    'a body one byte over the cap is not stored, though its SHA-256 matches',
    null === $cache->resolve(FWC_MAC, 'over.cab', hash('sha256', $over))
        && !file_exists($dir . '/over.cab')
        && [] === $parts($dir)
);
// A request names another hash for a cached name: the download does not
// match, so the good file stays.
$spy->answers = [$cdn . $cab => [200, 'not the cab']];
$spy->calls = [];
$t->check(
    'a request with another SHA-256 fetches again, and a mismatch keeps the cached file',
    null === $cache->resolve(FWC_MAC, $cab, hash('sha256', 'something else'))
        && [$cdn . $cab] === $calls()
        && $body === file_get_contents($dir . '/' . $cab)
);
// A fetcher that throws leaves no part file behind.
$boom = new FirmwareCache(
    $dir,
    function (string $url, string $dest) {
        file_put_contents($dest, 'half');
        throw new \RuntimeException('the network went away');
    },
    $freeBytes,
    1024
);
$threw = false;
try {
    $boom->resolve(FWC_MAC, 'boom.cab', $sha);
} catch (\RuntimeException $e) {
    $threw = true;
}
$t->check(
    'a fetcher that throws: the error reaches the caller, and no part file is left',
    $threw && [] === $parts($dir) && !file_exists($dir . '/boom.cab')
);

// ---------------------------------------------------------------------------
// 3b. A failed CAB download is retried only after the cooldown.
// ---------------------------------------------------------------------------
$retryDir = $freshDir();
$clearFaults();
$spy->answers = [$cdn . $cab => [0, 'partial']];
$spy->calls = [];
$first = $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $sha);
$second = $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $sha);
$t->check(
    'a failed CAB returns null and another cache instance does not retry it',
    null === $first && null === $second && [$cdn . $cab] === $calls()
);
$t->check(
    'the failed attempt is logged once, including across requests',
    1 === substr_count($faults(), "FOG: firmware cache: {$cdn}{$cab}: no HTTP answer")
);
$markers = glob($retryDir . '/.cab-*.attempt') ?: [];
$t->check('the CAB failure leaves a persistent marker', 1 === count($markers));
$spy->answers = [
    $cdn . $cab => [200, $body],
    $cdn . 'other.cab' => [200, $body],
];
$spy->calls = [];
$t->check(
    'a failed download does not block another CAB with the same expected hash',
    $retryDir . '/other.cab' === $cacheFor($retryDir)->resolve(FWC_MAC, 'other.cab', $sha)
        && [$cdn . 'other.cab'] === $calls()
);
$spy->calls = [];
file_put_contents($retryDir . '/' . $cab, $body);
$t->check(
    'a valid cached CAB is served even with a recent attempt marker',
    $retryDir . '/' . $cab === $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $sha)
        && [] === $calls()
);
unlink($retryDir . '/' . $cab);
if (isset($markers[0])) {
    file_put_contents($markers[0], (string)(time() - 840));
}
$t->check(
    '14 minutes after failure, a missing CAB still returns null without a fetch',
    null === $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $sha) && [] === $calls()
);
if (isset($markers[0])) {
    file_put_contents($markers[0], (string)(time() - 900));
}
$t->check(
    'after 900 seconds, a successful retry serves the CAB and clears its marker',
    $retryDir . '/' . $cab === $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $sha)
        && [$cdn . $cab] === $calls()
        && [] === (glob($retryDir . '/.cab-*.attempt') ?: [])
);
$retryDir = $freshDir();
$wrongSha = hash('sha256', 'wrong expected content');
$spy->calls = [];
$t->check(
    'a failed hash check does not block a request for the same CAB with the right hash',
    null === $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $wrongSha)
        && $retryDir . '/' . $cab === $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $sha)
        && [$cdn . $cab, $cdn . $cab] === $calls()
);
$spy->calls = [];
$t->check(
    'the same wrong hash still returns null without another fetch',
    null === $cacheFor($retryDir)->resolve(FWC_MAC, $cab, $wrongSha) && [] === $calls()
);

// The first request holds the lock while the peer starts. The peer must
// leave the download and fault log alone after the first request fails.
$retryDir = $freshDir();
$clearFaults();
// Spawn before opening the lock so the peer cannot inherit its descriptor.
$peer = proc_open(
    [PHP_BINARY, __FILE__, '--parallel-cab', $retryDir],
    [1 => ['pipe', 'w'], 2 => ['file', $retryDir . '/peer.stderr', 'w']],
    $pipes
);
$cacheWithPeer = new FirmwareCache(
    $retryDir,
    function (string $url, string $dest) use ($retryDir, $peer, $pipes) {
        if (is_resource($peer)) {
            touch($retryDir . '/peer.start');
            fgets($pipes[1]);
        }
        return 503;
    },
    $freeBytes,
    1024
);
$got = $cacheWithPeer->resolve(FWC_MAC, $cab, $sha);
$peerOk = false;
if (is_resource($peer)) {
    fclose($pipes[1]);
    $peerOk = 0 === proc_close($peer);
}
$t->check(
    'a request that finds a CAB fetch in progress honors its failure marker',
    null === $got
        && $peerOk
        && 1 === substr_count($faults(), "FOG: firmware cache: {$cdn}{$cab}: HTTP 503")
);

// ---------------------------------------------------------------------------
// 4. The disk floor.
// ---------------------------------------------------------------------------
$spy->answers = [$cdn . 'floor.cab' => [200, $exact]];
foreach ([
    'one byte under the floor' => SoftwareCache::MIN_FREE_BYTES - 1,
    'no free space' => 0,
    'free space that cannot be read' => false,
] as $what => $value) {
    $spy->free = $value;
    $spy->calls = [];
    $t->check(
        "$what: a CAB is not fetched",
        null === $cache->resolve(FWC_MAC, 'floor.cab', hash('sha256', $exact))
            && [] === $calls()
    );
}
$spy->free = SoftwareCache::MIN_FREE_BYTES;
$spy->calls = [];
$t->check(
    'exactly the floor: the CAB is fetched',
    null !== $cache->resolve(FWC_MAC, 'floor.cab', hash('sha256', $exact))
        && 1 === count($calls())
);
$spy->free = SoftwareCache::MIN_FREE_BYTES - 1;
$spy->calls = [];
$t->check(
    'below the floor, a cached CAB is still served',
    $dir . '/' . $cab === $cache->resolve(FWC_MAC, $cab, $sha) && [] === $calls()
);
$spy->free = 10 * SoftwareCache::MIN_FREE_BYTES;

// ---------------------------------------------------------------------------
// 5. The metadata pair.
// ---------------------------------------------------------------------------
$dir = $freshDir();
$cache = $cacheFor($dir);
$pair = function ($x, $j) use ($cdn, $xml, $jcat) {
    return [$cdn . $xml => [200, $x], $cdn . $jcat => [200, $j]];
};
$contents = function () use (&$dir, $xml, $jcat) {
    return [
        (string)@file_get_contents($dir . '/' . $xml),
        (string)@file_get_contents($dir . '/' . $jcat),
    ];
};
$age = function ($seconds) use (&$dir, $xml, $jcat) {
    foreach ([$xml, $jcat] as $name) {
        touch($dir . '/' . $name, time() - $seconds);
    }
    clearstatcache();
};
$spy->answers = $pair('XML-1', 'JCAT-1');
$spy->calls = [];
$got = $cache->resolve(FWC_MAC, $xml, '');
$t->check(
    'an empty cache: one request for the metadata fetches BOTH files',
    $dir . '/' . $xml === $got
        && [$cdn . $xml, $cdn . $jcat] === $calls()
        && ['XML-1', 'JCAT-1'] === $contents()
        && [] === $parts($dir)
);
$spy->calls = [];
$t->check(
    'the signature is then served from the cache, with no fetch',
    $dir . '/' . $jcat === $cache->resolve(FWC_MAC, $jcat, '') && [] === $calls()
);
$t->check(
    'a successful refresh leaves no attempt mark',
    !file_exists($dir . '/metadata.attempt')
);
$age(86400 - 60);
$spy->answers = $pair('XML-2', 'JCAT-2');
$spy->calls = [];
$t->check(
    'a pair just under 24 hours old is served with no fetch',
    $dir . '/' . $xml === $cache->resolve(FWC_MAC, $xml, '')
        && [] === $calls()
        && ['XML-1', 'JCAT-1'] === $contents()
);
$age(86400 + 1);
$spy->calls = [];
$t->check(
    'a pair over 24 hours old: a request for the SIGNATURE refreshes both',
    $dir . '/' . $jcat === $cache->resolve(FWC_MAC, $jcat, '')
        && 2 === count($calls())
        && ['XML-2', 'JCAT-2'] === $contents()
);
// One file missing: both refresh.
unlink($dir . '/' . $jcat);
$spy->answers = $pair('XML-3', 'JCAT-3');
$spy->calls = [];
$t->check(
    'with one file missing, a request for the other refreshes both',
    $dir . '/' . $xml === $cache->resolve(FWC_MAC, $xml, '')
        && 2 === count($calls())
        && ['XML-3', 'JCAT-3'] === $contents()
);
// A failed refresh: the signature fetch fails, the metadata fetch did not.
$age(86400 + 1);
$spy->answers = [$cdn . $xml => [200, 'XML-4'], $cdn . $jcat => [503, null]];
$spy->calls = [];
$got = $cache->resolve(FWC_MAC, $xml, '');
$t->check(
    'a refresh whose second fetch fails keeps the OLDER pair, both files',
    $dir . '/' . $xml === $got
        && ['XML-3', 'JCAT-3'] === $contents()
        && [] === $parts($dir)
);
$t->check(
    'and records the attempt in metadata.attempt',
    is_file($dir . '/metadata.attempt')
        && abs(time() - (int)file_get_contents($dir . '/metadata.attempt')) < 5
);
$spy->answers = $pair('XML-5', 'JCAT-5');
$spy->calls = [];
$t->check(
    'the next request within 15 minutes does not fetch, and serves the older pair',
    $dir . '/' . $jcat === $cache->resolve(FWC_MAC, $jcat, '')
        && [] === $calls()
        && ['XML-3', 'JCAT-3'] === $contents()
);
file_put_contents($dir . '/metadata.attempt', (string)(time() - 14 * 60));
$spy->calls = [];
$cache->resolve(FWC_MAC, $xml, '');
$t->check('14 minutes after the failure: still no fetch', [] === $calls());
file_put_contents($dir . '/metadata.attempt', (string)(time() - 16 * 60));
$spy->calls = [];
$t->check(
    '16 minutes after the failure: the pair refreshes',
    $dir . '/' . $xml === $cache->resolve(FWC_MAC, $xml, '')
        && 2 === count($calls())
        && ['XML-5', 'JCAT-5'] === $contents()
        && !file_exists($dir . '/metadata.attempt')
);
// The first fetch fails: the second is not tried.
$age(86400 + 1);
$spy->answers = [$cdn . $xml => [0, null], $cdn . $jcat => [200, 'JCAT-6']];
$spy->calls = [];
$t->check(
    'a refresh whose first fetch fails does not fetch the second, and keeps the older pair',
    $dir . '/' . $xml === $cache->resolve(FWC_MAC, $xml, '')
        && [$cdn . $xml] === $calls()
        && ['XML-5', 'JCAT-5'] === $contents()
);
// No pair at all, and the fetch fails: nothing to serve.
$dir = $freshDir();
$cache = $cacheFor($dir);
$spy->answers = [$cdn . $xml => [200, 'XML'], $cdn . $jcat => [404, null]];
$spy->calls = [];
$t->check(
    'no pair and a failed refresh: null, and the half that came is not kept',
    null === $cache->resolve(FWC_MAC, $xml, '')
        && 2 === count($calls())
        && !file_exists($dir . '/' . $xml)
        && [] === $parts($dir)
);
$spy->calls = [];
$t->check(
    'and the signature, asked for next, is not fetched within 15 minutes either',
    null === $cache->resolve(FWC_MAC, $jcat, '') && [] === $calls()
);
// An empty 200 is not a metadata file.
$dir = $freshDir();
$cache = $cacheFor($dir);
$spy->answers = $pair('', 'JCAT');
$t->check(
    'an empty body with status 200 is not stored',
    null === $cache->resolve(FWC_MAC, $xml, '') && !file_exists($dir . '/' . $xml)
);
// The disk floor holds for the metadata too, and the old pair is served.
$dir = $freshDir();
$cache = $cacheFor($dir);
$spy->answers = $pair('XML-A', 'JCAT-A');
$cache->resolve(FWC_MAC, $xml, '');
$age(86400 + 1);
$spy->free = false;
$spy->answers = $pair('XML-B', 'JCAT-B');
$spy->calls = [];
$t->check(
    'below the disk floor, a stale pair is not refreshed and is still served',
    $dir . '/' . $xml === $cache->resolve(FWC_MAC, $xml, '')
        && [] === $calls()
        && ['XML-A', 'JCAT-A'] === $contents()
);
$spy->free = 10 * SoftwareCache::MIN_FREE_BYTES;

// ---------------------------------------------------------------------------
// 5b. A failure after the gate is in the fault log; a refusal is not.
// ---------------------------------------------------------------------------
$dir = $freshDir();
$cache = $cacheFor($dir);
$clearFaults();
$spy->state = $updating();
$spy->answers = [
    $cdn . 'f404.cab' => [404, null],
    $cdn . 'f0.cab' => [0, null],
    $cdn . 'fsha.cab' => [200, 'wrong bytes'],
    $cdn . 'fbig.cab' => [200, $over],
];
$cache->resolve(FWC_MAC, 'f404.cab', $sha);
$cache->resolve(FWC_MAC, 'f0.cab', $sha);
$cache->resolve(FWC_MAC, 'fsha.cab', $sha);
$cache->resolve(FWC_MAC, 'fbig.cab', hash('sha256', $over));
$log = $faults();
$t->check(
    'a failed CAB fetch logs its URL and the reason: an HTTP status',
    false !== strpos($log, "FOG: firmware cache: {$cdn}f404.cab: HTTP 404; not stored")
);
$t->check(
    'a transport error, a SHA-256 mismatch and a body over the cap each log a reason',
    false !== strpos($log, "{$cdn}f0.cab: no HTTP answer")
        && false !== strpos($log, "{$cdn}fsha.cab: the SHA-256 does not match; not stored")
        && false !== strpos($log, "{$cdn}fbig.cab: 1025 bytes, outside 1 to 1024; not stored")
);
$clearFaults();
$spy->free = SoftwareCache::MIN_FREE_BYTES - 1;
$cache->resolve(FWC_MAC, 'floor2.cab', $sha);
$spy->free = 10 * SoftwareCache::MIN_FREE_BYTES;
$t->check(
    'below the disk floor, the refusal to fetch is logged',
    false !== strpos($faults(), "FOG: firmware cache: $dir is below the free space floor")
);
$clearFaults();
$spy->answers = [$cdn . $cab => [200, $body]];
$cache->resolve('52:54:00:99:99:99', $cab, $sha);
$spy->state = $updating(['hasTask' => false]);
$cache->resolve(FWC_MAC, $cab, $sha);
$spy->state = $updating();
$cache->resolve(FWC_MAC, '../x.cab', $sha);
$cache->resolve(FWC_MAC, $cab, 'not-a-sha');
$cache->resolve(FWC_MAC, $cab, $sha);
$cache->resolve(FWC_MAC, $cab, $sha);
$t->check(
    'a gate refusal, a bad name, a bad SHA-256, a good fetch and a cache hit log nothing',
    '' === $faults()
);

// ---------------------------------------------------------------------------
// 5c. A part file a killed process left is removed by the next fetch of its
// name, and only its name.
// ---------------------------------------------------------------------------
$dir = $freshDir();
$cache = $cacheFor($dir);
$hex = '0123456789abcdef';
$stale = ".$cab.$hex.part";
$keep = [
    // A longer name that starts with the CAB's name.
    ".$cab.x.cab.$hex.part",
    // Another CAB, and the metadata.
    ".other.cab.$hex.part",
    ".$xml.$hex.part",
    // Not the shape _partPath() writes.
    ".$cab.0123.part",
];
foreach (array_merge([$stale], $keep) as $f) {
    file_put_contents($dir . '/' . $f, 'left over');
}
$spy->answers = [$cdn . $cab => [200, $body]];
$cache->resolve(FWC_MAC, $cab, $sha);
clearstatcache();
$t->check(
    'a CAB fetch removes the part file a killed fetch of that CAB left',
    !file_exists($dir . '/' . $stale)
);
$kept = true;
foreach ($keep as $f) {
    $kept = $kept && file_exists($dir . '/' . $f);
}
$t->check(
    'and keeps the part files of every other name, and of any other shape',
    $kept
);
foreach ([".$xml.$hex.part", ".$jcat.fedcba9876543210.part"] as $f) {
    file_put_contents($dir . '/' . $f, 'left over');
}
$spy->answers = $pair('XML', 'JCAT');
$cache->resolve(FWC_MAC, $xml, '');
clearstatcache();
$t->check(
    'a metadata refresh removes the part files of both metadata files',
    !file_exists("$dir/.$xml.$hex.part")
        && !file_exists("$dir/.$jcat.fedcba9876543210.part")
        && file_exists("$dir/.other.cab.$hex.part")
);

// ---------------------------------------------------------------------------
// 6. The production fetcher, through a real web server.
// ---------------------------------------------------------------------------
$srv = $freshDir();
mkdir($srv . '/www', 0700);
$blob = random_bytes(3 * 1024 * 1024);
file_put_contents($srv . '/www/blob.bin', $blob);
file_put_contents($srv . '/www/router.php', <<<'PHP'
<?php
$uri = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$blob = __DIR__ . '/blob.bin';
if ('/downloads/blob.cab' === $uri) {
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($blob));
    readfile($blob);
} elseif ('/redirect/blob.cab' === $uri) {
    header('Location: /downloads/blob.cab', true, 302);
} elseif ('/sized' === $uri) {
    header('Content-Length: 4096');
    echo str_repeat('s', 4096);
} elseif ('/ua.cab' === $uri) {
    // The LVFS refuses an empty or a browser User-Agent; echo what came.
    echo (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
} elseif ('/stream' === $uri) {
    for ($i = 0; $i < 64; $i++) {
        echo str_repeat('c', 1024);
        flush();
    }
} else {
    http_response_code(404);
    echo 'missing';
}
PHP
);
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, $srv . '/www/router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes
);
register_shutdown_function(function () use ($server) {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
});
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($c) {
        fclose($c);
        $up = true;
    } else {
        usleep(100000);
    }
}
$t->check('the test web server started', $up);
$base = 'http://127.0.0.1:' . $port;
$dest = $srv . '/dest.bin';
$fetchQuietly = function ($url, $max) use ($dest) {
    @unlink($dest);
    ob_start();
    $status = FirmwareCache::download($url, $dest, $max);
    $printed = (string)ob_get_clean();
    clearstatcache();
    return [$status, $printed, is_file($dest) ? (string)file_get_contents($dest) : null];
};
list($status, $printed, $got) = $fetchQuietly($base . '/downloads/blob.cab', 8 * 1024 * 1024);
$t->check(
    'a 3 MiB download is 200 and lands in the file whole',
    200 === $status && null !== $got && hash('sha256', $blob) === hash('sha256', $got)
);
$t->check(
    'and none of it reaches standard output (RETURNTRANSFER comes before FILE)',
    '' === $printed
);
list($status, $printed, $got) = $fetchQuietly($base . '/redirect/blob.cab', 8 * 1024 * 1024);
$t->check(
    'a 302 is followed, and the status is the final 200',
    200 === $status && '' === $printed && $blob === $got
);
list($status, $printed, $got) = $fetchQuietly($base . '/ua.cab', 1024);
$t->check(
    'the fetcher names itself FOG/<version>, which the LVFS answers (no name is 429)',
    200 === $status && 'FOG/' . FOG_VERSION === $got
);
list($status) = $fetchQuietly($base . '/missing.cab', 1024);
$t->check('a 404 is status 404', 404 === $status);
list($status, $printed, $got) = $fetchQuietly($base . '/sized', 1024);
$t->check(
    'a Content-Length over the cap is a transport error, status 0',
    0 === $status && '' === $printed && strlen((string)$got) <= 4096
);
list($status, $printed, $got) = $fetchQuietly($base . '/stream', 1024);
$t->check(
    'a body with no Content-Length that passes the cap is a transport error, status 0',
    0 === $status && '' === $printed
);
list($status) = $fetchQuietly('http://127.0.0.1:1/x.cab', 1024);
$t->check('no server is status 0', 0 === $status);
$t->check(
    'a file that cannot be written is status 0',
    0 === FirmwareCache::download($base . '/downloads/blob.cab', $srv . '/no/such/dir/x', 1024)
);

// ---------------------------------------------------------------------------
// 7. The schema step and the task type.
// ---------------------------------------------------------------------------
$schema = (string)file_get_contents($web . '/commons/schema.php');
$start = strpos($schema, "// 526\n");
$step = false === $start ? '' : substr($schema, $start);
$t->check('schema.php carries a step 526', '' !== $step);
$joined = (string)preg_replace('/"\s*\.\s*"/', '', $step);
$t->check(
    'the step seeds task type 30 as an Advanced Firmware Update task, mode=fwupdate',
    false !== strpos(
        $joined,
        "(30,'Firmware Update','Install the firmware updates fwupd offers for "
        . "the devices of this host. BIOS/UEFI capsule and Secure Boot dbx updates "
        . "are not included.','microchip','','mode=fwupdate','fog','1','both')"
    )
        && false !== strpos($joined, 'INSERT IGNORE INTO `taskTypes`')
);
$t->check(
    'TaskType::FIRMWARE_UPDATE is 30',
    30 === (new \ReflectionClassConstant(TaskType::class, 'FIRMWARE_UPDATE'))->getValue()
);
$t->check(
    'the cache directory is FOG_BASE_DIR/firmware',
    FOG_BASE_DIR . DIRECTORY_SEPARATOR . 'firmware' === FirmwareCache::storeDir()
);
$t->check(
    'FirmwareApproval::FIRMWARE_UPDATE_TASK equals TaskType::FIRMWARE_UPDATE',
    (new \ReflectionClassConstant(TaskType::class, 'FIRMWARE_UPDATE'))->getValue()
        === (new \ReflectionClassConstant(\FOG\Util\FirmwareApproval::class, 'FIRMWARE_UPDATE_TASK'))->getValue()
);

// ---------------------------------------------------------------------------
// 8. Firmware approval (#2457, phase 3): the CAB gate reads the host's active
// task row and the decision rows, and never an offer row.
// ---------------------------------------------------------------------------
$apN = 0;
// One request: the answer of resolve() for a fresh CAB, under a mode, with
// decision rows for it, for a task type.
$probe = function (string $mode, array $states, int $type, array $over = [], ?string $policy = null, int $manual = 0)
use ($spy, $freshDir, $cacheFor, $cdn, $calls, &$apN) {
    $apN++;
    $name = "ap$apN.cab";
    $bytes = "approval body $apN";
    $sha = hash('sha256', $bytes);
    $spy->mode = $mode;
    // 'firmwarePolicy' is the policy of the host's hardware model (#2651,
    // ADR 0057), null for no model. 'manual' says the host was pinned; the
    // policy read must not depend on it.
    $spy->state = [
        'hasTask' => true,
        'type' => $type,
        'state' => TaskState::getProgressState(),
        'firmwarePolicy' => $policy,
        'manual' => $manual,
    ];
    $spy->decisions = [];
    foreach ($states as $state) {
        $spy->decisions[] = array_merge(
            ['fdCab' => $name, 'fdSha256' => $sha, 'fdState' => $state],
            $over
        );
    }
    $spy->answers = [$cdn . $name => [200, $bytes]];
    $spy->calls = [];
    $dir = $freshDir();
    $got = $cacheFor($dir)->resolve(FWC_MAC, $name, $sha);
    return [null === $got ? null : basename($got), $name, count($calls())];
};
$fw = TaskType::FIRMWARE_UPDATE;
$cases = [
    // [mode, decision states, served?]
    ['off', [], true],
    ['off', ['approved'], true],
    ['off', ['excluded'], false],
    ['off', ['approved', 'excluded'], false],
    ['required', [], false],
    ['required', ['approved'], true],
    ['required', ['excluded'], false],
    ['required', ['approved', 'excluded'], false],
    // Any stored value other than off reads as required, an empty one too.
    ['', [], false],
    ['', ['approved'], true],
    ['garbage', [], false],
    ['REQUIRED', [], false],
    ['OFF', [], true],
];
foreach ($cases as list($mode, $states, $served)) {
    list($got, $name, $fetches) = $probe($mode, $states, $fw);
    $t->check(
        sprintf(
            'a Firmware Update task, setting "%s", decisions [%s]: the CAB is %s',
            $mode,
            implode(',', $states),
            $served ? 'served' : 'refused (null)'
        ),
        $served ? $name === $got : null === $got
    );
    if (!$served) {
        $t->check(
            sprintf('and a refused CAB ("%s", [%s]) is never fetched', $mode, implode(',', $states)),
            0 === $fetches
        );
    }
}
// The firmware policy of the hardware model of the host (#2651, ADR 0057). It
// only tightens, for a pinned host (manual 1) and an automatic one (manual 0)
// alike: the manual flag is not read.
foreach ([0, 1] as $manual) {
    $kind = $manual ? 'a pinned host' : 'an automatic host';
    list($got) = $probe('off', ['approved'], $fw, [], 'none', $manual);
    $t->check("$kind, model policy none, setting off, approved: the CAB is refused (404)", null === $got);
    list($got) = $probe('required', ['approved'], $fw, [], 'none', $manual);
    $t->check("$kind, model policy none, setting required, approved: the CAB is refused (404)", null === $got);
    list($got) = $probe('off', ['approved'], $fw, [], 'required', $manual);
    $t->check("$kind, model policy required, setting off, approved: the CAB is served", null !== $got);
    list($got) = $probe('off', [], $fw, [], 'required', $manual);
    $t->check("$kind, model policy required, setting off, no decision: the CAB is refused", null === $got);
    list($got) = $probe('required', ['approved'], $fw, [], 'off', $manual);
    $t->check("$kind, model policy off, setting required, approved: the CAB is served", null !== $got);
    list($got) = $probe('required', [], $fw, [], 'off', $manual);
    $t->check("$kind, model policy off cannot loosen setting required: no decision, refused", null === $got);
    list($got) = $probe('off', ['excluded'], $fw, [], 'off', $manual);
    $t->check("$kind, an excluded CAB is refused at every level", null === $got);
    list($got, $name) = $probe('off', [], $fw, [], 'bogus', $manual);
    $t->check("$kind, an unknown policy reads as required: no decision, refused", null === $got);
    list($got, $name) = $probe('off', ['excluded'], TaskType::DBX_UPDATE, [], 'none', $manual);
    $t->check("$kind, policy none: a dbx task is still served (dbx is outside approval)", $name === $got);
}
// The decision must match the CAB name and the SHA-256 exactly.
$resetQueries();
list($got) = $probe('required', ['approved'], $fw, ['fdCab' => 'other.cab']);
$t->check('required: an approved row for another CAB name does not approve this CAB', null === $got);
list($got) = $probe('required', ['approved'], $fw, ['fdCab' => 'AP' . ($apN + 1) . '.CAB']);
$t->check('required: the CAB name is compared exactly, so a case change does not approve it', null === $got);
list($got) = $probe('required', ['approved'], $fw, ['fdSha256' => str_repeat('0', 64)]);
$t->check('required: an approved row for another SHA-256 does not approve this CAB', null === $got);
list($got) = $probe('off', ['excluded'], $fw, ['fdCab' => 'other.cab']);
$t->check('off: an excluded row for another CAB name does not refuse this CAB', null !== $got);
list($got) = $probe('off', ['excluded'], $fw, ['fdSha256' => str_repeat('0', 64)]);
$t->check('off: an excluded row for another SHA-256 does not refuse this CAB', null !== $got);
// The dbx task is not checked, in either setting, even for an excluded CAB.
foreach (['off', 'required'] as $mode) {
    list($got, $name) = $probe($mode, ['excluded'], TaskType::DBX_UPDATE);
    $t->check("a dbx task, setting $mode, excluded: the CAB is served with no approval check", $name === $got);
    list($got, $name) = $probe($mode, [], TaskType::DBX_UPDATE);
    $t->check("a dbx task, setting $mode, no decision: the CAB is served", $name === $got);
}
$resetQueries();
$probe('required', [], TaskType::DBX_UPDATE);
$t->check('a dbx task reads no decision row', 0 === $decisionQueries());
// The metadata is never checked.
$spy->mode = 'required';
$spy->state = $updating();
$spy->decisions = [['fdCab' => $xml, 'fdSha256' => '', 'fdState' => 'excluded']];
$resetQueries();
$dir = $freshDir();
$spy->answers = [
    $cdn . $xml => [200, 'XML'],
    $cdn . $jcat => [200, 'JCAT'],
];
$t->check(
    'required: the metadata is served, and no decision row is read',
    null !== $cacheFor($dir)->resolve(FWC_MAC, $xml, '') && 0 === $decisionQueries()
);
// A task that is not in progress is refused first, with no decision read.
$resetQueries();
$spy->state = $updating(['state' => TaskState::getQueuedState()]);
$spy->mode = 'off';
$cacheFor($freshDir())->resolve(FWC_MAC, 'x1.cab', $sha);
$t->check('a task that has not checked in is refused before any decision is read', 0 === $decisionQueries());
$spy->mode = 'off';
$spy->decisions = [];
$spy->state = $updating();

$dir = $freshDir();
$cache = new FirmwareCache($dir, $fetch, static function () {
    return 2 * SoftwareCache::MIN_FREE_BYTES;
});
$spy->mode = 'off';
$spy->state = $updating();
$body = 'firmware package';
$hash = hash('sha256', $body);
$approved = [
    ['state' => 'approved', 'cab' => 'available.cab', 'sha256' => $hash],
    ['state' => 'approved', 'cab' => 'download.cab', 'sha256' => $hash],
    ['state' => 'approved', 'cab' => 'failed.cab', 'sha256' => $hash],
    ['state' => 'excluded', 'cab' => 'excluded.cab', 'sha256' => $hash],
    ['state' => 'cleared', 'cab' => 'cleared.cab', 'sha256' => $hash],
];
file_put_contents($dir . '/available.cab', $body);
file_put_contents($dir . '/download.cab', 'bad local bytes');
$spy->answers = [
    FirmwareCache::CDN . 'download.cab' => [200, $body],
    FirmwareCache::CDN . 'failed.cab' => [200, 'bad vendor response'],
];
$spy->calls = [];
$spy->offline = '1';
$t->check('offline FOS still gets an approved cached CAB', $cache->resolve(FWC_MAC, 'available.cab', $hash) === $dir . '/available.cab');
$t->check('offline FOS reports a missing CAB', $cache->resolve(FWC_MAC, 'failed.cab', $hash) === null);
$t->check('offline FOS reports a missing CAB on a repeated request', $cache->resolve(FWC_MAC, 'failed.cab', $hash) === null);
$t->check('offline FOS cannot fetch missing metadata', $cache->resolve(FWC_MAC, FirmwareCache::METADATA[0], '') === null);
foreach (FirmwareCache::METADATA as $name) {
    file_put_contents($dir . '/' . $name, 'local metadata fixture');
    touch($dir . '/' . $name, time() - FirmwareCache::MAX_AGE - 1);
}
$t->check('offline FOS can use old local metadata', $cache->resolve(FWC_MAC, FirmwareCache::METADATA[0], '') === $dir . '/' . FirmwareCache::METADATA[0]);
$t->check('offline prefetch detects the cache hit and skips egress', $cache->fetchApproved($approved) === ['fetched' => 0, 'available' => 1, 'failed' => 0, 'offline' => 2]);
$t->check('offline task and prefetch made no LVFS requests', $calls() === []);
$t->check('one marker covers the repeated offline miss', count((array)glob($dir . '/.cab-*.offline')) === 1);
$t->check('a CAB with the wrong SHA-256 is invalid', $cache->cabState('download.cab', $hash) === 'invalid');
$spy->offline = '0';
$t->check('prefetch downloads the approved repair, reports failure and skips excluded or cleared rows', $cache->fetchApproved($approved) === ['fetched' => 1, 'available' => 1, 'failed' => 1, 'offline' => 0]);
$t->check('prefetch downloads only approved cache misses', $calls() === [FirmwareCache::CDN . 'download.cab', FirmwareCache::CDN . 'failed.cab']);
$t->check('prefetch repairs the invalid CAB and keeps a bad download out', $cache->cabState('download.cab', $hash) === 'available' && $cache->cabState('failed.cab', $hash) === 'missing');
$t->check('the next prefetch reuses valid CABs and shares the CAB retry window', $cache->fetchApproved($approved) === ['fetched' => 0, 'available' => 2, 'failed' => 1, 'offline' => 0] && count($calls()) === 2);
$t->check('FOS shares the retry window after a failed prefetch', $cache->resolve(FWC_MAC, 'failed.cab', $hash) === null && count($calls()) === 2);

$inventoryChecks();

$t->finish();
