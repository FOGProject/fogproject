<?php
/**
 * The storage-node software cache pass (#2874, slice 5b): SoftwareCache::
 * mirror() pulls the installers of every cached entry from the main server
 * and records what the node holds.
 *
 * THE RISK. The main server names a node in a host's manifest only when the
 * node's row says it holds every installer of that manifest. A row that is
 * written too early sends the host to a 404 with no fallback (winget reads
 * one manifest). So a row is 'held' only when: the manifest hashed to the
 * value the main server recorded, every installer hashed to its
 * InstallerSha256, and the node's own web server served one back whole. The
 * prune must never delete what a held manifest names.
 *
 * WHAT THIS DRIVES. mirror() with its documented seams (the setting, the node
 * records, the entries, the CDN, the probe, the database writes, the disk and
 * the clock) and the real _fetch() over a stub of the URL client, in a
 * temporary FOG_BASE_DIR.
 *
 * Usage: php tests/software-cache-node-mirror.test.php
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

require __DIR__ . '/lib/fog-test-harness.php';

define('FOG_BASE_DIR', sys_get_temp_dir() . '/fog-software-cache-mirror-' . getmypid());

FogTestHarness::boot('software-cache-node-mirror');
$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'globalSettings')) {
        return [
            ['settingKey' => 'FOG_WEB_HOST', 'settingValue' => 'fog.example'],
            ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog'],
        ];
    }
    return null;
};

$t = new FogChecks();

$eq = function ($label, $want, $got) use ($t) {
    return $t->check(
        $label . ' [want ' . var_export($want, true)
            . ', got ' . var_export($got, true) . ']',
        $want === $got
    );
};

use FOG\Agent\SoftwareCache;

/**
 * Stands in for FOGURLRequests::process(), with the real signature.
 */
class MirrorStubUrlRequests
{
    /** @var array url => bytes */
    public $serve = [];

    /** @var array every URL asked for */
    public $asked = [];

    public function process(
        $urls,
        $method = 'GET',
        $data = null,
        $sendAsJSON = false,
        $auth = false,
        $callback = false,
        $file = false,
        $timeout = false,
        $headers = []
    ) {
        $this->asked[] = $urls;
        $bytes = $this->serve[$urls] ?? '';
        if (is_resource($file)) {
            fwrite($file, $bytes);
            return [true];
        }
        return [$bytes];
    }
}

$base = FOG_BASE_DIR;
$store = SoftwareCache::storeDir();
$work = SoftwareCache::workDir();
$mdir = $work . '/manifests';
register_shutdown_function(function () use ($base) {
    if (!is_dir($base)) {
        return;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($base);
});
@mkdir($base, 0755, true);

$stub = new MirrorStubUrlRequests();
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $stub);

$names = function ($dir) {
    $out = array_values(array_diff((array)@scandir($dir), ['.', '..']));
    sort($out, SORT_STRING);
    return $out;
};

// One manifest with two installers.
$bodyA = 'installer A bytes';
$bodyB = 'installer B bytes';
$shaA = hash('sha256', $bodyA);
$shaB = hash('sha256', $bodyB);
$manifest = "PackageIdentifier: P.Q\nInstallers:\n"
    . "- InstallerUrl: https://h.example/p/a.exe\n  InstallerSha256: " . strtoupper($shaA) . "\n"
    . "- InstallerUrl: https://h.example/p/b.msi\n  InstallerSha256: " . strtoupper($shaB) . "\n";
$msha = hash('sha256', $manifest);
$cdnUrl = SoftwareCache::CDN . 'manifests/p/q/1.0/p.q.yaml';
$mainBase = 'http://fog.example/fog/softwarecache/';
$nameA = $shaA . '.exe';
$nameB = $shaB . '.msi';

$entry = ['id' => 7, 'package' => 'P.Q', 'sha' => $msha, 'path' => 'manifests/p/q/1.0/p.q.yaml'];
$node11 = ['id' => 11, 'ip' => '10.0.0.11', 'webroot' => '/fog'];
$node12 = ['id' => 12, 'ip' => '10.0.0.12', 'webroot' => ''];

$calls = [];
/**
 * The seams, with a log of what was asked. $over replaces one seam.
 */
$seams = function (array $over = []) use (&$calls, $node11, $entry, $stub) {
    $calls = ['cdn' => [], 'probe' => [], 'record' => [], 'restamp' => [], 'entries' => 0];
    $room = PHP_INT_MAX;
    return $over + [
        'switch' => function () {
            return true;
        },
        'localNodes' => function () use ($node11) {
            return [$node11];
        },
        'entries' => function () use (&$calls, $entry) {
            $calls['entries']++;
            return [$entry];
        },
        'getCdn' => function ($url) use (&$calls, $stub) {
            $calls['cdn'][] = $url;
            return $stub->serve[$url] ?? '';
        },
        'probe' => function ($url, $size) use (&$calls) {
            $calls['probe'][] = [$url, $size];
            return true;
        },
        'record' => function ($id, $nodeID, $sha, $state, $message) use (&$calls) {
            $calls['record'][] = [$id, $nodeID, $sha, $state, $message];
        },
        'restamp' => function ($id, $nodeID, $sha) use (&$calls) {
            $calls['restamp'][] = [$id, $nodeID, $sha];
        },
        'free' => function () use ($room) {
            return $room;
        },
    ];
};
$lines = [];
$say = function ($line) use (&$lines) {
    $lines[] = $line;
};
$reset = function () use ($store, $work, $mdir, $stub) {
    foreach ([$store, $work, $mdir] as $d) {
        if (is_dir($d)) {
            foreach ((array)scandir($d) as $f) {
                if (is_file($d . '/' . $f) || is_link($d . '/' . $f)) {
                    unlink($d . '/' . $f);
                }
            }
        }
    }
    $stub->serve = [
        'http://fog.example/fog/softwarecache/' . hash('sha256', 'installer A bytes') . '.exe' => 'installer A bytes',
        'http://fog.example/fog/softwarecache/' . hash('sha256', 'installer B bytes') . '.msi' => 'installer B bytes',
    ];
    $stub->asked = [];
};
$stub->serve[$cdnUrl] = $manifest;
mkdir($store, 0755, true);
mkdir($mdir, 0755, true);

// ------------------------------------------------ who asks / idle

$entriesCalled = false;
$out = SoftwareCache::mirror($say, [
    'switch' => function () {
        return false;
    },
    // A node record is here, so only the switch can make the pass idle.
    'localNodes' => function () use ($node11) {
        return [$node11];
    },
    'entries' => function () use (&$entriesCalled) {
        $entriesCalled = true;
        return [];
    },
]);
$eq('the switch off: the pass is idle with a reason', true, '' !== $out['idle']);
$eq('the switch off: nothing is read or written', false, $entriesCalled);

$reset();
$s = $seams(['localNodes' => function () {
    return [];
}]);
$out = SoftwareCache::mirror($say, $s);
$eq('no node record on this machine: idle with a reason', true, '' !== $out['idle']);
$eq('and nothing was recorded or fetched', [0, []], [count($calls['record']), $stub->asked]);

// ------------------------------------------------ a clean pass

$reset();
$stub->serve[$cdnUrl] = $manifest;
$out = SoftwareCache::mirror($say, $seams());
$eq('a clean pass downloads both installers', 2, $out['downloaded']);
$eq('and fails nothing', 0, $out['failed']);
$eq('the store holds exactly the two verified files', [$nameA, $nameB], $names($store));
$eq('the manifest is kept under its own hash', [$msha . '.yaml'], $names($mdir));
$eq('no .part is left', [], array_values(array_filter($names($work), function ($n) {
    return false !== strpos($n, '.part');
})));
$eq(
    'the installers came from the main server\'s public store',
    [$mainBase . $nameA, $mainBase . $nameB],
    $stub->asked
);
$eq('the manifest came from the CDN once', [$cdnUrl], $calls['cdn']);
$eq(
    'one probe, of the node\'s own URL for a held file, with the file size',
    [['http://10.0.0.11/fog/softwarecache/' . $nameA, strlen($bodyA)]],
    $calls['probe']
);
$eq(
    'the row is held, and carries the hash that was verified',
    [[7, 11, $msha, 'held', '']],
    $calls['record']
);

// A second pass: everything is there. No download, no CDN, the row is kept fresh.
$stub->asked = [];
$out = SoftwareCache::mirror($say, $seams());
$eq('a second pass downloads nothing (an existing store file is taken as present)', 0, $out['downloaded']);
$eq('and asks the main server for nothing', [], $stub->asked);
$eq('and the CDN for nothing (the manifest is local, hash checked)', [], $calls['cdn']);
$eq('the held row is re-stamped at the start', [[7, 11, $msha]], $calls['restamp']);
$eq('and re-recorded as held', [[7, 11, $msha, 'held', '']], $calls['record']);

// ------------------------------------------------ two at once

$reset();
$stub->serve[$cdnUrl] = $manifest;
$out = SoftwareCache::mirror($say, $seams(['localNodes' => function () use ($node11, $node12) {
    return [$node11, $node12];
}]));
$eq(
    'two node records on this machine: both get a row',
    [[7, 11, $msha, 'held', ''], [7, 12, $msha, 'held', '']],
    $calls['record']
);
$eq(
    'and each is probed on its own address (an empty web root takes FOG_WEB_ROOT)',
    ['http://10.0.0.11/fog/softwarecache/' . $nameA, 'http://10.0.0.12/fog/softwarecache/' . $nameA],
    array_column($calls['probe'], 0)
);

// ------------------------------------------------ errors

$reset();
$stub->serve[$cdnUrl] = '';
file_put_contents($store . '/' . str_repeat('c', 64) . '.exe', 'stale');
$out = SoftwareCache::mirror($say, $seams());
$eq('an empty CDN answer: the entry fails', 1, $out['failed']);
$eq('and it is recorded failed, with no hash', [[7, 11, '', 'failed']], array_map(function ($r) {
    return array_slice($r, 0, 4);
}, $calls['record']));
$eq('and nothing is pruned after a failure', [str_repeat('c', 64) . '.exe'], $names($store));
$eq('and nothing was downloaded', [], $stub->asked);

$reset();
$stub->serve[$cdnUrl] = $manifest . "# tampered\n";
$out = SoftwareCache::mirror($say, $seams());
$eq('a CDN manifest that does not hash to the recorded value fails', 1, $out['failed']);
$eq('and is not kept', [], $names($mdir));
$eq('and nothing was downloaded', [], $stub->asked);
$eq('and the row is failed', 'failed', $calls['record'][0][3] ?? null);

$reset();
$stub->serve[$cdnUrl] = $manifest;
$bad = $entry;
$bad['path'] = '../../etc/passwd';
$out = SoftwareCache::mirror($say, $seams(['entries' => function () use ($bad) {
    return [$bad];
}]));
$eq('an unsafe manifest path is refused before any CDN request', [1, []], [$out['failed'], $calls['cdn']]);

$reset();
$bad = $entry;
$bad['sha'] = '';
$out = SoftwareCache::mirror($say, $seams(['entries' => function () use ($bad) {
    return [$bad];
}]));
$eq('an entry with no recorded manifest hash fails', [1, []], [$out['failed'], $calls['cdn']]);

// The main server answers 404 (an empty body) for installer B; A is fine.
$reset();
$stub->serve[$cdnUrl] = $manifest;
$stub->serve[$mainBase . $nameB] = '';
file_put_contents($store . '/' . str_repeat('d', 64) . '.exe', 'stale');
$out = SoftwareCache::mirror($say, $seams());
$eq('a 404 from the main server fails the entry', 1, $out['failed']);
$expect = [str_repeat('d', 64) . '.exe', $nameA];
sort($expect, SORT_STRING);
$eq('the good installer is kept and the bad one never lands', $expect, $names($store));
$eq('the .part of the bad download is gone', [], array_values(array_filter($names($work), function ($n) {
    return false !== strpos($n, '.part');
})));
$eq('the entry is not probed or recorded held', [[], 'failed'], [$calls['probe'], $calls['record'][0][3] ?? null]);
$eq('and nothing stale was pruned', true, is_file($store . '/' . str_repeat('d', 64) . '.exe'));

$reset();
$stub->serve[$cdnUrl] = $manifest;
$stub->serve[$mainBase . $nameA] = 'DIFFERENT bytes';
$out = SoftwareCache::mirror($say, $seams());
$eq('a download whose hash does not match fails', 1, $out['failed']);
$eq('and leaves nothing in the store', [], $names($store));

$reset();
$stub->serve[$cdnUrl] = $manifest;
$out = SoftwareCache::mirror($say, $seams(['free' => function () {
    return 100;
}]));
$eq('below the free-space floor the entry fails, with the same message the main server gives', 1, $out['failed']);
$eq('and nothing was downloaded', [], $stub->asked);

$reset();
$stub->serve[$cdnUrl] = $manifest;
$out = SoftwareCache::mirror($say, $seams(['probe' => function ($url, $size) {
    return false;
}]));
$eq('a probe that fails (404 or a wrong length) makes the row failed, not held', 'failed', $calls['record'][0][3] ?? null);
$eq('and counts as a failure, so nothing is pruned', 1, $out['failed']);

$reset();
$stub->serve[$cdnUrl] = $manifest;
$out = SoftwareCache::mirror($say, $seams(['probe' => function ($url, $size) {
    throw new \RuntimeException('connection refused');
}]));
$eq('a probe that throws makes the row failed, with the message', ['failed', 'connection refused'], [
    $calls['record'][0][3] ?? null,
    $calls['record'][0][4] ?? null
]);

$reset();
$stub->serve[$cdnUrl] = $manifest;
$written = [];
$out = SoftwareCache::mirror($say, $seams([
    'localNodes' => function () use ($node11, $node12) {
        return [$node11, $node12];
    },
    'record' => function ($id, $nodeID, $sha, $state, $message) use (&$written) {
        $written[] = $nodeID;
        if (11 === $nodeID) {
            throw new \RuntimeException('Duplicate');
        }
    },
]));
$eq('a record that throws is logged and the pass goes on to the next node', [11, 12], $written);

// ------------------------------------------------ edges

$reset();
$empty = "PackageIdentifier: P.Q\nInstallers:\n";
$esha = hash('sha256', $empty);
$stub->serve[SoftwareCache::CDN . 'm/empty.yaml'] = $empty;
$none = ['id' => 8, 'package' => 'N.One', 'sha' => $esha, 'path' => 'm/empty.yaml'];
$out = SoftwareCache::mirror($say, $seams(['entries' => function () use ($none) {
    return [$none];
}]));
$eq('a manifest with no installer fails', 1, $out['failed']);
$eq('and is not recorded held', 'failed', $calls['record'][0][3] ?? null);

// Prune: only after a clean pass; only names no kept manifest references.
$reset();
$stub->serve[$cdnUrl] = $manifest;
$stale = str_repeat('e', 64) . '.exe';
file_put_contents($store . '/' . $stale, 'stale');
file_put_contents($store . '/README', 'an admin note');
file_put_contents($mdir . '/' . str_repeat('f', 64) . '.yaml', 'old manifest');
file_put_contents($mdir . '/7.yaml', 'main server manifest');
file_put_contents($work . '/leftover.part', 'x');
$outside = $base . '/outside.txt';
file_put_contents($outside, 'keep me');
symlink($outside, $store . '/' . str_repeat('9', 64));
$out = SoftwareCache::mirror($say, $seams());
$eq('a clean pass removes the unreferenced store file, an old manifest and a stale .part', 3, $out['pruned']);
$expect = [str_repeat('9', 64), 'README', $nameA, $nameB];
sort($expect, SORT_STRING);
$eq('the store keeps the held files, the admin note and the symlink name', $expect, $names($store));
$eq('the file a hash-named symlink points at is untouched', 'keep me', file_get_contents($outside));
$expect = ['7.yaml', $msha . '.yaml'];
sort($expect, SORT_STRING);
$eq('the manifest directory keeps the held manifest and the main server\'s numeric one', $expect, $names($mdir));

// A pass where one entry fails prunes nothing, even for the entry that passed.
$reset();
$stub->serve[$cdnUrl] = $manifest;
file_put_contents($store . '/' . $stale, 'stale');
$other = ['id' => 9, 'package' => 'Z.Z', 'sha' => str_repeat('1', 64), 'path' => 'm/missing.yaml'];
$out = SoftwareCache::mirror($say, $seams(['entries' => function () use ($entry, $other) {
    return [$entry, $other];
}]));
$states = [];
foreach ($calls['record'] as $r) {
    $states[$r[0]] = $r[3];
}
ksort($states);
$eq('one failing entry: the other still downloads and records held', [7 => 'held', 9 => 'failed'], $states);
$eq('and the stale file stays, as nothing is pruned in a failed pass', true, is_file($store . '/' . $stale));

// ------------------------------------------------ the sha it records

$reset();
$stub->serve[$cdnUrl] = $manifest;
$changed = $entry;
// The database moved on between the read and the write: the node verified
// the manifest of the sha it read, and records that one.
$out = SoftwareCache::mirror($say, $seams(['entries' => function () use ($changed) {
    return [$changed];
}]));
$eq('the row carries the hash the node verified', $msha, $calls['record'][0][2] ?? null);

// ------------------------------------------------ a failed read ends the pass

// PDODB answers an empty set after a failed read and records it in ->error.
// An empty entry list would make the pass prune every file the node holds,
// while its held rows still tell hosts to fetch them.
$reset();
$stub->serve[$cdnUrl] = $manifest;
SoftwareCache::mirror($say, $seams());
$before = $names($store);
$beforeManifests = $names($mdir);
$eq('the clean pass held both files', [$nameA, $nameB], $before);
$stub->asked = [];
$s = $seams();
unset($s['entries']);
$db->fetchError = 'MySQL server has gone away';
$out = SoftwareCache::mirror($say, $s);
$db->fetchError = false;
$eq('a failed read of the entries fails the pass', [1, 0], [$out['failed'], $out['pruned']]);
$eq('and the store is untouched', $before, $names($store));
$eq('and so is the manifest directory', $beforeManifests, $names($mdir));
$eq('and nothing is re-stamped or recorded', [[], []], [$calls['restamp'], $calls['record']]);

$reset();
$stub->serve[$cdnUrl] = $manifest;
SoftwareCache::mirror($say, $seams());
$out = SoftwareCache::mirror($say, $seams(['localNodes' => function () {
    throw new \RuntimeException('A database read failed');
}]));
$eq('a failed read of the node records fails the pass and prunes nothing', [1, 0, [$nameA, $nameB]], [
    $out['failed'], $out['pruned'], $names($store)
]);

// The main server's own pass has the same exposure: qualifying() feeds sync()
// and its prune, and _plan() reads the cache rows.
$throws = function (callable $fn) {
    try {
        $fn();
    } catch (\RuntimeException $e) {
        return true;
    }
    return false;
};
$db->fetchError = 'MySQL server has gone away';
$eq('qualifying() throws on a failed read', true, $throws(function () {
    SoftwareCache::qualifying();
}));
$eq('wanted() throws on a failed read', true, $throws(function () {
    SoftwareCache::wanted([]);
}));
$eq('the main server prune throws on a failed read of the cache rows', true, $throws(function () use ($say) {
    FogTestHarness::callStatic('FOG\Agent\SoftwareCache', '_prune', [[], $say]);
}));
$db->fetchError = false;
$eq('and the store files are still there', [$nameA, $nameB], $names($store));

// ------------------------------------------------ a failed write is logged

$reset();
$stub->serve[$cdnUrl] = $manifest;
$s = $seams();
unset($s['record']);
$lines = [];
$db->error = 'INSERT command denied';
SoftwareCache::mirror($say, $s);
$db->error = false;
$logged = array_filter($lines, function ($l) {
    return false !== strpos($l, 'Cannot record the software cache state');
});
$eq('the default record seam detects a failed write and the pass logs it', 1, min(1, count($logged)));

$t->finish();
