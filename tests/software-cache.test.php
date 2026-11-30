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

// ------------------------------------------------------- prunable

$eq(
    'prunable lists the files nothing references',
    ['b', 'd'],
    SoftwareCache::prunable(['a', 'b', 'c', 'd'], ['a', 'c', 'x'])
);
$eq('prunable keeps everything when all are referenced', [], SoftwareCache::prunable(['a'], ['a']));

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
$cached = ['scState' => 'cached', 'scVersion' => '26.05', 'scMessage' => ''];
$ok = ['ready' => true, 'message' => ''];
$wait = ['ready' => false, 'message' => $pendingText];
$eq('no row yet is pending', $wait, SoftwareCache::cacheDecision('', null));
$eq('a cached row satisfies an empty version', $ok, SoftwareCache::cacheDecision('', $cached));
$eq('a cached row satisfies latest', $ok, SoftwareCache::cacheDecision('Latest', $cached));
$eq('a cached row satisfies its exact version', $ok, SoftwareCache::cacheDecision('26.05', $cached));
$eq(
    'a cached row of another version does NOT satisfy a pinned version',
    $wait,
    SoftwareCache::cacheDecision('26.04', $cached)
);
$eq(
    'a failed row carries its message to the agent',
    ['ready' => false, 'message' => 'not in the winget source'],
    SoftwareCache::cacheDecision(
        '',
        ['scState' => 'failed', 'scVersion' => '26.05', 'scMessage' => 'not in the winget source']
    )
);
$eq(
    'a failed row with no message is pending, never ready',
    $wait,
    SoftwareCache::cacheDecision('', ['scState' => 'failed', 'scVersion' => '', 'scMessage' => ''])
);

// The payload key lives in desired(): pin its shape and its gates, as the
// other software tests do, because desired() needs a database.
$set = (string)file_get_contents(__DIR__ . '/../packages/web/src/Agent/SoftwareSet.php');
$eq(
    'desired() adds the cache key for a winget entry that asks for it',
    1,
    preg_match(
        "/'winget' === \\\$entry\\['backend'\\] && \\\$Software->get\\('cache'\\)\\)\\s*\\{\\s*"
        . "\\\$entry\\['cache'\\] = SoftwareCache::payloadFor\\(/",
        $set
    )
);
$cache = (string)file_get_contents(__DIR__ . '/../packages/web/src/Agent/SoftwareCache.php');
$eq(
    'the payload is manifest, plus message when it is not ready',
    1,
    preg_match("/\\['manifest' => '', 'message' => \\\$decision\\['message'\\]\\]/", $cache)
);

$t->finish();
