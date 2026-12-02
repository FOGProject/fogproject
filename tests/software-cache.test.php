<?php
/**
 * The WinGet installer cache (FOGProject/fogproject#2236): MSZIP decoding,
 * versionData and manifest parsing, the manifest rewrite and pruning.
 *
 * Every decision lives in a pure function, so this file pins them against
 * real captures from the WinGet CDN (tests/fixtures/winget/), without a
 * database or a network. Each check names the failure it exists to catch.
 *
 * Usage: php tests/software-cache.test.php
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

// The store and work dirs live under FOG_BASE_DIR, which init.php defines
// only when nothing has yet (ADR 0040), so the test points it at a temp dir.
define('FOG_BASE_DIR', sys_get_temp_dir() . '/fog-software-cache-store-' . getmypid());

FogTestHarness::boot('software-cache');
FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * Equality with the actual value in the label.
 *
 * @param string $label what is being asserted
 * @param mixed  $want  the expected value
 * @param mixed  $got   the value under test
 *
 * @return bool
 */
$eq = function ($label, $want, $got) use ($t) {
    return $t->check(
        $label . ' [want ' . var_export($want, true)
            . ', got ' . var_export($got, true) . ']',
        $want === $got
    );
};

/**
 * Does the call throw a RuntimeException whose message holds $needle?
 *
 * @param callable $fn     the call
 * @param string   $needle text the message must hold
 *
 * @return bool
 */
$throws = function (callable $fn, $needle) {
    try {
        $fn();
    } catch (\Exception $e) {
        return false !== strpos($e->getMessage(), $needle);
    }
    return false;
};

use FOG\Agent\SoftwareCache;

$dir = __DIR__ . '/fixtures/winget/';
$zipVD = (string)file_get_contents($dir . '7zip.7zip.versionData.mszyml');
$ffVD = (string)file_get_contents($dir . 'Mozilla.Firefox.versionData.mszyml');
$manifest = (string)file_get_contents($dir . '7zip.7zip.26.05.merged.yaml');
$exe = 'https://github.com/ip7z/7zip/releases/download/26.05/7z2605-x64.exe';
$exeSha = 'fd99e86f57d8f429ef5ed045bf98315af962e2309b0f1ba87a147a44c71647d0';

// ------------------------------------------------------- the real captures

$eq(
    'the 7zip versionData fixture is the file the index pins',
    'a701c043b735d27c9141069e3f5c01b9d87bb004e06850ed7803abfdf144056c',
    hash('sha256', $zipVD)
);

$zipRows = SoftwareCache::parseVersionData(SoftwareCache::mszipDecode($zipVD));
$row = SoftwareCache::pickVersion($zipRows, '26.05', '26.06');
$eq('7zip lists 26.05', true, null !== $row);
$eq(
    '7zip 26.05 manifest path is read verbatim',
    'manifests/7/7zip/7zip/26.05/16cd',
    $row['path'] ?? null
);
$eq(
    'versionData s256H is the hash of the manifest fixture (the chain of trust)',
    hash('sha256', $manifest),
    $row['sha256'] ?? null
);
$eq(
    '7zip 26.05 s256H value',
    'bc27184578af6c499313935b88f5a53d8d41dbd849a0bdc5c3ed91361dd2d1d5',
    $row['sha256'] ?? null
);
$eq('7zip versionData lists several versions', true, count($zipRows) > 1);

$ffRows = SoftwareCache::parseVersionData(SoftwareCache::mszipDecode($ffVD));
$eq('the larger Firefox file decodes and lists versions', true, count($ffRows) > 1);
$eq(
    'every Firefox row has a version, a path and a 64-hex hash',
    true,
    count($ffRows) === count(array_filter($ffRows, function ($r) {
        return '' !== $r['version'] && '' !== $r['path']
            && 1 === preg_match('/^[0-9a-f]{64}$/', $r['sha256']);
    }))
);

// ------------------------------------------------------- MSZIP refusals

// Duplicate the real block record and double the header total: a well-formed
// two-block file. The decoder must refuse it, not guess the chaining.
$total = unpack('P', substr($zipVD, 8, 8))[1];
$twoBlocks = substr($zipVD, 0, 8) . pack('P', $total * 2)
    . substr($zipVD, 16) . substr($zipVD, 16);
$eq(
    'a two-block file is refused with the multi-block message',
    true,
    $throws(function () use ($twoBlocks) {
        SoftwareCache::mszipDecode($twoBlocks);
    }, 'multi-block MSZIP not supported')
);
$eq(
    'trailing bytes after the one block are refused, not ignored',
    true,
    $throws(function () use ($zipVD) {
        SoftwareCache::mszipDecode($zipVD . "\x00");
    }, 'multi-block')
);
$eq(
    'a wrong magic is refused',
    true,
    $throws(function () use ($zipVD) {
        SoftwareCache::mszipDecode("\x00" . substr($zipVD, 1));
    }, 'Not a WinGet MSZIP file')
);
$wrongTotal = substr($zipVD, 0, 8) . pack('P', $total + 1) . substr($zipVD, 16);
$eq(
    'a header total that differs from the block is refused',
    true,
    $throws(function () use ($wrongTotal) {
        SoftwareCache::mszipDecode($wrongTotal);
    }, 'multi-block')
);
$eq(
    'a truncated file is refused',
    true,
    $throws(function () use ($zipVD) {
        SoftwareCache::mszipDecode(substr($zipVD, 0, 40));
    }, 'MSZIP')
);

// ------------------------------------------------------- parseVersionData

$eq(
    'versionData with no entry throws',
    true,
    $throws(function () {
        SoftwareCache::parseVersionData("sV: 1.0\nvD:\n");
    }, 'no version')
);
$eq(
    'an entry without a hash throws',
    true,
    $throws(function () {
        SoftwareCache::parseVersionData("vD:\n- v: 1.0\n  rP: manifests/a/b\n");
    }, 'incomplete')
);
$eq(
    'a path that climbs out of the CDN base throws',
    true,
    $throws(function () {
        SoftwareCache::parseVersionData(
            "vD:\n- v: 1.0\n  rP: manifests/../x\n  s256H: " . str_repeat('a', 64) . "\n"
        );
    }, 'incomplete')
);

// ------------------------------------------------------- pickVersion

$eq(
    'latest picks the index latest_version',
    '26.06',
    SoftwareCache::pickVersion($zipRows, 'latest', '26.06')['version'] ?? null
);
$eq(
    'an empty version also means latest',
    '26.06',
    SoftwareCache::pickVersion($zipRows, '', '26.06')['version'] ?? null
);
$eq(
    'an exact version picks that row, not the latest',
    '26.05',
    SoftwareCache::pickVersion($zipRows, '26.05', '26.06')['version'] ?? null
);
$eq(
    'a version the file lacks is null',
    null,
    SoftwareCache::pickVersion($zipRows, '1.2.3', '26.06')
);
$eq(
    'a prefix is not an exact match',
    null,
    SoftwareCache::pickVersion($zipRows, '26.0', '26.06')
);

// ------------------------------------------------------- versionDataPath

$eq(
    'versionDataPath uses the first 8 hex of the lowercased hash',
    'packages/7zip.7zip/a701c043/versionData.mszyml',
    SoftwareCache::versionDataPath('7zip.7zip', 'A701C043B735D27C')
);
$eq(
    'an id with a slash is refused',
    true,
    $throws(function () {
        SoftwareCache::versionDataPath('a/../b', 'a701c043');
    }, 'package identifier')
);

// ------------------------------------------------------- parseInstallers

$pairs = SoftwareCache::parseInstallers($manifest);
$eq('the 7zip manifest has six installers', 6, count($pairs));
$eq(
    'the x64 exe pair is read, hash lowercased',
    true,
    in_array(['url' => $exe, 'sha256' => $exeSha], $pairs, true)
);
$eq(
    'every installer in the manifest has its own pair, in order',
    preg_match_all('/^  InstallerUrl:/m', $manifest),
    count($pairs)
);
$eq(
    'a URL with no hash throws',
    true,
    $throws(function () {
        SoftwareCache::parseInstallers("Installers:\n- Architecture: x64\n  InstallerUrl: http://a/b.exe\n");
    }, 'no valid SHA-256')
);
$eq(
    'a hash that is not 64 hex throws',
    true,
    $throws(function () {
        SoftwareCache::parseInstallers(
            "Installers:\n- InstallerSha256: abc\n  InstallerUrl: http://a/b.exe\n"
        );
    }, 'no valid SHA-256')
);
$eq(
    'a hash on the previous item is not borrowed by the next URL',
    true,
    $throws(function () {
        SoftwareCache::parseInstallers(
            "Installers:\n- InstallerSha256: " . str_repeat('a', 64)
            . "\n  InstallerUrl: http://a/1.exe\n- Architecture: x86\n  InstallerUrl: http://a/2.exe\n"
        );
    }, 'no valid SHA-256')
);
$eq(
    'quotes around the values are stripped',
    [['url' => 'http://a/b.exe', 'sha256' => str_repeat('a', 64)]],
    SoftwareCache::parseInstallers(
        "Installers:\n- InstallerUrl: \"http://a/b.exe\"\n  InstallerSha256: '" . str_repeat('A', 64) . "'\n"
    )
);

// ------------------------------------------------------- rewriteManifest

$base = 'http://fog.example/fog/softwarecache/';
$out = SoftwareCache::rewriteManifest($manifest, $base);
$eq('no github.com InstallerUrl remains', 0, preg_match('/InstallerUrl:.*github\.com/', $out));
$eq(
    'the x64 exe URL becomes the cached name on this server',
    1,
    preg_match(
        '/^  InstallerUrl: ' . preg_quote($base . $exeSha . '.exe', '/') . '\r?$/m',
        $out
    )
);
$in = explode("\n", $manifest);
$new = explode("\n", $out);
$changed = [];
foreach ($in as $i => $line) {
    if ($line !== ($new[$i] ?? null)) {
        $changed[] = $i;
    }
}
$eq(
    'only the InstallerUrl lines differ, and every one of them does',
    count($pairs),
    count($changed)
);
$eq(
    'every changed line is an InstallerUrl line',
    true,
    count($changed) === count(array_filter($changed, function ($i) use ($in) {
        return 1 === preg_match('/^  InstallerUrl:/', $in[$i]);
    }))
);
$eq('the line count is unchanged', count($in), count($new));
$eq('CRLF line endings are kept', substr_count($manifest, "\r"), substr_count($out, "\r"));
$eq(
    'the rewritten manifest still pairs every URL with the same hash',
    array_column($pairs, 'sha256'),
    array_column(SoftwareCache::parseInstallers($out), 'sha256')
);

// ------------------------------------------------------- hasDependencies

$eq('the 7zip manifest has no dependencies', false, SoftwareCache::hasDependencies($manifest));
$with = str_replace(
    "ElevationRequirement: elevatesSelf\r\n",
    "ElevationRequirement: elevatesSelf\r\nDependencies:\r\n  PackageDependencies:\r\n"
        . "  - PackageIdentifier: Microsoft.VCRedist.2015+.x64\r\n",
    $manifest
);
$eq('the fixture really changed', true, $with !== $manifest);
$eq('a Dependencies block with PackageDependencies is seen', true, SoftwareCache::hasDependencies($with));
$eq(
    'WindowsFeatures dependencies alone do not count',
    false,
    SoftwareCache::hasDependencies("Dependencies:\n  WindowsFeatures:\n  - NetFx3\nInstallers:\n")
);
$eq(
    'a PackageDependencies key outside Dependencies does not count',
    false,
    SoftwareCache::hasDependencies("Dependencies:\n  WindowsFeatures:\n  - x\nPackageDependencies: no\n")
);

// ------------------------------------------------------- cachedName

$eq('cachedName keeps the extension', $exeSha . '.exe', SoftwareCache::cachedName($exe, strtoupper($exeSha)));
$eq(
    'a query string is not part of the extension',
    $exeSha . '.msi',
    SoftwareCache::cachedName('https://h/p/Setup.MSI?x=1.zzzzzzzzzz', $exeSha)
);
$eq('no extension means none', $exeSha, SoftwareCache::cachedName('https://h/download', $exeSha));
$eq(
    'an odd extension is dropped',
    $exeSha,
    SoftwareCache::cachedName('https://h/a.b%2Fc-d_e', $exeSha)
);
foreach (['exe', 'msi', 'msix', 'msixbundle', 'appx', 'appxbundle', 'zip'] as $ext) {
    $eq(
        "the $ext extension is kept, lowercased",
        $exeSha . '.' . $ext,
        SoftwareCache::cachedName('https://h/p/Setup.' . strtoupper($ext), $exeSha)
    );
}
foreach (['php', 'phtml', 'phar', 'html', 'js'] as $ext) {
    $eq(
        "a .$ext URL gets no extension, so the web tier cannot run or render it",
        $exeSha,
        SoftwareCache::cachedName('https://h/p/evil.' . $ext, $exeSha)
    );
}

// ------------------------------------------------------- the store, behaviorally

/**
 * Stands in for FOGURLRequests::process(), with the real signature. When it
 * is given a file handle it writes the bytes it was told to serve to it, as
 * the real one streams the body into the handle.
 */
class StubUrlRequests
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
$store = $base . '/softwarecache';
$work = $base . '/softwarecache-work';
mkdir($store, 0755, true);
mkdir($work . '/manifests', 0755, true);
$eq('the store is under FOG_BASE_DIR', $store, SoftwareCache::storeDir());
$eq('the work dir is under FOG_BASE_DIR', $work, SoftwareCache::workDir());
$stub = new StubUrlRequests();
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $stub);
register_shutdown_function(function () use ($base) {
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($base);
});
$fetch = function (array $args) {
    return FogTestHarness::callStatic('FOG\Agent\SoftwareCache', '_fetch', $args);
};
$names = function ($dir) {
    $out = array_values(array_diff((array)scandir($dir), ['.', '..']));
    sort($out);
    return $out;
};

$body = 'the installer bytes';
$sha = hash('sha256', $body);
$url = 'https://h.example/p/Setup.exe';
$stub->serve[$url] = 'DIFFERENT bytes';
$part = $work . '/' . $sha . '.exe.part';
$final = $store . '/' . $sha . '.exe';
$eq(
    'a download whose hash does not match throws',
    true,
    $throws(function () use ($fetch, $url, $part, $sha, $final) {
        $fetch([$url, $part, 5, $sha, $final]);
    }, 'does not match')
);
$eq('a hash mismatch leaves nothing in the served dir', [], $names($store));
$eq('a hash mismatch leaves no .part behind either', ['manifests'], $names($work));

$stub->serve[$url] = $body;
$eq('a matching download reports it downloaded', true, $fetch([$url, $part, 5, $sha, $final]));
$eq('a match lands as <sha>.<ext>', [$sha . '.exe'], $names($store));
$eq('the landed file is 0644', '0644', substr(sprintf('%o', fileperms($final)), -4));
$eq('the landed file holds the verified bytes', $body, file_get_contents($final));
$eq('the work file was renamed away', false, file_exists($part));

$asked = count($stub->asked);
$eq('a sha-named file already in the store is taken as present', false, $fetch([$url, $part, 5, $sha, $final]));
$eq('and nothing was downloaded for it', $asked, count($stub->asked));

foreach (['ftp://h/a.exe', 'file:///etc/passwd', 'gopher://h/a', '//h/a.exe', 'h/a.exe'] as $bad) {
    $eq(
        "the URL $bad is refused before any request",
        true,
        $throws(function () use ($fetch, $bad, $work, $store) {
            $fetch([$bad, $work . '/x.part', 5, str_repeat('b', 64), $store . '/' . str_repeat('b', 64)]);
        }, 'Only http and https')
    );
}
$eq('no request was made for a refused scheme', $asked, count($stub->asked));
$stub->serve['http://h.example/a.exe'] = 'x';
$eq(
    'plain http is allowed',
    true,
    $fetch(['http://h.example/a.exe', $work . '/y.part', 5, hash('sha256', 'x'), $store . '/' . hash('sha256', 'x')])
);
@unlink($store . '/' . hash('sha256', 'x'));

// _forget refuses a path outside the directory it is given.
$outside = $base . '/outside.txt';
file_put_contents($outside, 'keep me');
$forget = function ($dir, $path) {
    return FogTestHarness::callStatic('FOG\Agent\SoftwareCache', '_forget', [$dir, $path]);
};
$eq('_forget refuses a file outside the store', false, $forget($store, $outside));
$eq('and the outside file is still there', true, is_file($outside));
$eq(
    '_forget refuses a ../ path that climbs out of the store',
    false,
    $forget($store, $store . '/../outside.txt')
);
$eq('and it is still there after that', true, is_file($outside));
$eq('_forget deletes a file inside the store', true, $forget($store, $final));
$eq('and the file is gone', false, file_exists($final));

// prune: keeps every file a kept row references, removes the rest.
$hex = function ($c) {
    return str_repeat($c, 64);
};
$mf = function ($c, $ext) use ($hex) {
    return "Installers:\n- InstallerUrl: https://h/p/s.$ext\n  InstallerSha256: " . $hex($c) . "\n";
};
file_put_contents($work . '/manifests/1.yaml', $mf('a', 'exe'));   // cached row
file_put_contents($work . '/manifests/2.yaml', $mf('b', 'msi'));   // failed row, last good manifest kept
file_put_contents($work . '/manifests/3.yaml', $mf('c', 'exe'));   // entry no longer qualifies
foreach (['a.exe', 'b.msi', 'c.exe', 'd.exe', 'e.msixbundle'] as $f) {
    file_put_contents($store . '/' . $hex($f[0]) . substr($f, 1), 'x');
}
file_put_contents($store . '/notes.txt', 'not a cache file');
file_put_contents($work . '/stale.part', 'x');
file_put_contents($work . '/index.db.tmp', 'x');
$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'FROM `softwareCache`') && false !== strpos($sql, 'scSoftwareID`, `scState`')) {
        return [
            ['scSoftwareID' => '1', 'scState' => 'cached'],
            ['scSoftwareID' => '2', 'scState' => 'failed'],
            ['scSoftwareID' => '3', 'scState' => 'cached'],
        ];
    }
    return null;
};
$say = function ($line) {
};
$removed = FogTestHarness::callStatic('FOG\Agent\SoftwareCache', '_prune', [[1, 2], $say]);
$eq(
    'prune keeps the files of the cached row and of the failed row, removes the rest',
    [$hex('a') . '.exe', $hex('b') . '.msi', 'notes.txt'],
    $names($store)
);
$eq(
    'prune keeps both kept manifests and removes the one that no longer qualifies',
    ['1.yaml', '2.yaml'],
    $names($work . '/manifests')
);
$eq('prune removes the stale .part and tmp files of the work dir', ['manifests'], $names($work));
$eq('prune counts what it removed (c, d, the .msixbundle, 3.yaml, 2 work files)', 6, $removed);
$deletes = array_filter($db->log, function ($sql) {
    return 0 === strpos($sql, 'DELETE FROM `softwareCache`');
});
$eq('prune deletes only the row that no longer qualifies', 1, count($deletes));

// wanted(): after a delete the FK cascade has removed the row, not the files.
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'COUNT(*)')) {
        return [['n' => '0']];
    }
    if (false !== strpos($sql, 'scSoftwareID`, `scState`')) {
        return [];
    }
    return null;
};
// The manifests go first, so the first check sees ONLY the served files.
@unlink($work . '/manifests/1.yaml');
@unlink($work . '/manifests/2.yaml');
$eq(
    'wanted is true when only a served installer file is left over',
    true,
    SoftwareCache::wanted([])
);
@unlink($store . '/' . $hex('a') . '.exe');
@unlink($store . '/' . $hex('b') . '.msi');
file_put_contents($work . '/manifests/1.yaml', $mf('a', 'exe'));
$eq(
    'wanted is true when only a manifest file is left over',
    true,
    SoftwareCache::wanted([])
);
@unlink($work . '/manifests/1.yaml');
$eq('wanted is false when nothing is left and nothing asks', false, SoftwareCache::wanted([]));
$eq(
    'wanted is true when an entry asks',
    true,
    SoftwareCache::wanted([['id' => 1, 'package' => 'a.b', 'version' => '']])
);

// payloadFor(): the manifest with its URLs rewritten, or the reason it is not ready.
// The row the stub DB hands statusFor(); each case below sets it.
$row = [
    'scPackage' => '7zip.7zip', 'scState' => 'cached', 'scVersion' => '26.05', 'scMessage' => '',
    'scCheckedAt' => '2026-11-30 07:00:00', 'scCachedAt' => '2026-11-30 07:00:00'
];
$db->responder = function ($sql, $params) use (&$row) {
    if (false !== strpos($sql, 'globalSettings')) {
        return [
            ['settingKey' => 'FOG_WEB_HOST', 'settingValue' => 'fog.example'],
            ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog'],
        ];
    }
    if (false !== strpos($sql, 'FROM `softwareCache` WHERE')) {
        return [$row];
    }
    return null;
};
$rewritten = SoftwareCache::rewriteManifest($manifest, 'http://fog.example/fog/softwarecache/');
file_put_contents(SoftwareCache::manifestFile(7), $manifest);
$payload = SoftwareCache::payloadFor(['id' => 7, 'package' => '7zip.7zip', 'version' => '']);
$eq(
    'payloadFor of a cached entry carries the manifest, rewritten to this server',
    $rewritten,
    $payload['manifest'] ?? null
);
$eq('and has no message key', ['manifest'], array_keys($payload));

$row['scState'] = 'failed';
$row['scMessage'] = 'index unreachable';
$payload = SoftwareCache::payloadFor(['id' => 7, 'package' => '7zip.7zip', 'version' => '']);
$eq('after a failed pass the host still gets the last good manifest', $rewritten, $payload['manifest'] ?? null);
$eq(
    'and a warning that it may be out of date, so it never sits on an old version silently',
    'The FOG server could not check for a newer version, so this is the last version it cached: index unreachable',
    $payload['message'] ?? null
);
$payload = SoftwareCache::payloadFor(['id' => 7, 'package' => 'Other.Package', 'version' => '']);
$eq(
    'after the admin changes the package, a failed pass never serves the old package\'s manifest',
    ['manifest' => '', 'message' => 'index unreachable'],
    $payload
);
$row['scState'] = 'cached';
$row['scMessage'] = '';

// The failed upsert must not overwrite scPackage, or the check above has
// nothing to compare against.
$db->log = [];
FogTestHarness::callStatic(
    'FOG\Agent\SoftwareCache',
    '_record',
    [['id' => 7, 'package' => 'Other.Package', 'version' => ''], 'failed', 'x', [], '2026-11-30 08:00:00']
);
$upsert = (string)end($db->log);
$eq('a failed upsert writes a row', 0, strpos($upsert, 'INSERT INTO `softwareCache`'));
$eq(
    'a failed upsert never rewrites scPackage of an existing row',
    false,
    strpos(substr($upsert, (int)strpos($upsert, 'ON DUPLICATE KEY UPDATE')), 'scPackage')
);

// The cached upsert sets scCheckedAt and scCachedAt to the same time. It
// once bound :now twice: HY093 under native prepares, swallowed by
// PDODB::query(), so no row was stored and _prune() then deleted every
// installer just downloaded. The stub DB refuses what a native prepare does.
$db->log = [];
try {
    FogTestHarness::callStatic(
        'FOG\Agent\SoftwareCache',
        '_record',
        [
            ['id' => 7, 'package' => '7zip.7zip', 'version' => ''],
            'cached',
            '',
            ['version' => '26.06', 'sha256' => str_repeat('a', 64), 'path' => 'x'],
            '2026-11-30 08:00:00'
        ]
    );
    $bound = true;
} catch (\LogicException $e) {
    $bound = $e->getMessage();
}
$eq('a cached upsert binds every placeholder once', true, $bound);

@unlink(SoftwareCache::manifestFile(7));
$payload = SoftwareCache::payloadFor(['id' => 7, 'package' => '7zip.7zip', 'version' => '']);
$eq(
    'payloadFor of a cached entry whose manifest file is gone is not ready, with a message',
    ['manifest' => '', 'message' => 'The cached manifest is missing on the FOG server'],
    $payload
);
$payload = SoftwareCache::payloadFor(['id' => 7, 'package' => '7zip.7zip', 'version' => '26.04']);
$eq(
    'payloadFor of a pinned version the cache does not hold is pending',
    ['manifest' => '', 'message' => 'Waiting for the FOG server to cache this package'],
    $payload
);

// ------------------------------------------------------- the payload

$eq(
    'baseUrl follows the webroot setting, with or without slashes',
    'http://fog.example/fog/softwarecache/',
    SoftwareCache::baseUrl('fog.example', '/fog/')
);
$eq(
    'baseUrl with no webroot has no empty segment',
    'http://10.0.0.5/softwarecache/',
    SoftwareCache::baseUrl('10.0.0.5', '/')
);

$pendingText = 'Waiting for the FOG server to cache this package';
$pkg = '7zip.7zip';
$cached = [
    'scPackage' => $pkg, 'scState' => 'cached', 'scVersion' => '26.05', 'scMessage' => '',
    'scCachedAt' => '2026-11-30 07:00:00'
];
$failedHeld = ['scState' => 'failed', 'scMessage' => 'index unreachable'] + $cached;
$ok = ['ready' => true, 'message' => ''];
$wait = ['ready' => false, 'message' => $pendingText];
$eq('no row yet is pending', $wait, SoftwareCache::cacheDecision(['package' => $pkg, 'version' => ''], null));
$eq('a cached row satisfies an empty version', $ok, SoftwareCache::cacheDecision(['package' => $pkg, 'version' => ''], $cached));
$eq('a cached row satisfies latest', $ok, SoftwareCache::cacheDecision(['package' => $pkg, 'version' => 'Latest'], $cached));
$eq('a cached row satisfies its exact version', $ok, SoftwareCache::cacheDecision(['package' => $pkg, 'version' => '26.05'], $cached));
$eq(
    'a cached row of another version does NOT satisfy a pinned version',
    $wait,
    SoftwareCache::cacheDecision(['package' => $pkg, 'version' => '26.04'], $cached)
);
$eq(
    'a cached row of another package is never ready',
    $wait,
    SoftwareCache::cacheDecision(['package' => 'Other.Package', 'version' => ''], $cached)
);
$eq(
    'a failed pass keeps hosts on the last good version, with the warning',
    [
        'ready' => true,
        'message' => 'The FOG server could not check for a newer version, so this is the last version it cached: index unreachable'
    ],
    SoftwareCache::cacheDecision(['package' => $pkg, 'version' => ''], $failedHeld)
);
$eq(
    'a failed row held for another package is not ready, and says why',
    ['ready' => false, 'message' => 'index unreachable'],
    SoftwareCache::cacheDecision(['package' => 'Other.Package', 'version' => ''], $failedHeld)
);
$eq(
    'a failed row that never cached anything carries its message to the agent',
    ['ready' => false, 'message' => 'not in the winget source'],
    SoftwareCache::cacheDecision(
        ['package' => $pkg, 'version' => ''],
        ['scPackage' => $pkg, 'scState' => 'failed', 'scVersion' => '', 'scMessage' => 'not in the winget source', 'scCachedAt' => null]
    )
);
$eq(
    'a failed row with no message and nothing cached is pending, never ready',
    $wait,
    SoftwareCache::cacheDecision(
        ['package' => $pkg, 'version' => ''],
        ['scPackage' => $pkg, 'scState' => 'failed', 'scVersion' => '', 'scMessage' => '', 'scCachedAt' => null]
    )
);

// The free-space floor: a new download starts only with 5 GiB or more free.
$eq('room above the floor', true, SoftwareCache::hasRoom(SoftwareCache::MIN_FREE_BYTES + 1));
$eq('room at the floor', true, SoftwareCache::hasRoom(SoftwareCache::MIN_FREE_BYTES));
$eq('no room below the floor', false, SoftwareCache::hasRoom(SoftwareCache::MIN_FREE_BYTES - 1));
$eq('a free space that cannot be read is no room', false, SoftwareCache::hasRoom(false));

// The gate SoftwareSet::desired() asks: only a WinGet entry with its cache
// on carries the 'cache' key. Choco/flatpak/snap never do, cache flag or not.
$eq('a choco entry with cache on gets no cache key', null, SoftwareCache::entryCache(['backend' => 'choco', 'id' => 7, 'package' => $pkg, 'version' => ''], 1));
$eq('a winget entry with cache off gets no cache key', null, SoftwareCache::entryCache(['backend' => 'winget', 'id' => 7, 'package' => $pkg, 'version' => ''], 0));
$eq(
    'a winget entry with cache on gets the payload',
    ['manifest' => '', 'message' => $pendingText],
    SoftwareCache::entryCache(['backend' => 'winget', 'id' => 7, 'package' => $pkg, 'version' => '26.04'], 1)
);
$eq(
    'a winget entry on Source "winget" with cache on gets the payload',
    ['manifest' => '', 'message' => $pendingText],
    SoftwareCache::entryCache(
        ['backend' => 'winget', 'id' => 7, 'package' => $pkg, 'version' => '26.04', 'source' => 'WinGet'],
        1
    )
);
$eq(
    'a winget entry on a private source keeps its own source, uncached',
    null,
    SoftwareCache::entryCache(
        ['backend' => 'winget', 'id' => 7, 'package' => $pkg, 'version' => '', 'source' => 'contoso-rest'],
        1
    )
);

// qualifying(): the cache pass reads only entries on the public source, so a
// private-source package is never looked up in Microsoft's public index.
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'FROM `software`')) {
        return [
            ['swID' => '3', 'swPackage' => 'Public.One', 'swVersion' => '', 'swSource' => ''],
            ['swID' => '4', 'swPackage' => 'Public.Two', 'swVersion' => '1.0', 'swSource' => ' winget '],
            ['swID' => '5', 'swPackage' => 'Private.Pkg', 'swVersion' => '', 'swSource' => 'contoso-rest'],
        ];
    }
    return null;
};
$eq(
    'qualifying skips an entry on a private source',
    [3, 4],
    array_column(SoftwareCache::qualifying(), 'id')
);

// blockedReason(): the edit page names why a checked cache box does nothing.
$eq('blockedReason: public source, service on', '', SoftwareCache::blockedReason('winget', '', '1'));
$eq('blockedReason: not winget', '', SoftwareCache::blockedReason('choco', 'x', '0'));
$eq(
    'blockedReason: a private source',
    'Not cached: the cache reads only the public winget source.',
    SoftwareCache::blockedReason('winget', 'contoso-rest', '1')
);
$eq(
    'blockedReason: a private source wins over the service being off',
    'Not cached: the cache reads only the public winget source.',
    SoftwareCache::blockedReason('winget', 'contoso-rest', '0')
);
$eq(
    'blockedReason: the sync service is off',
    'Not cached: the FOG Agent Release Sync service fills the cache, '
    . 'and it is turned off (AGENTRELEASESYNCGLOBALENABLED).',
    SoftwareCache::blockedReason('winget', 'winget', '0')
);

$t->finish();
