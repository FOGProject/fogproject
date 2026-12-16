<?php
/**
 * The main server offers a storage node to a host (#2874, slice 5b): which
 * nodes may serve a host, and which one the manifest names.
 *
 * THE RISK. A manifest that names a node which does not hold its installers
 * fails on the host with no fallback (winget reads one manifest and never
 * tries a second URL). So a node is named only when it holds THIS manifest:
 * a 'held' row with its SHA-256, fresh, and the node is one the host's
 * network scope names, enabled, with an address, and not this machine. Every
 * other case keeps today's URL, the main server.
 *
 * WHAT THIS DRIVES. SoftwareCache::payloadFor(), entryCache() and
 * nodeCandidates(), NetworkScopes::siteNodesFor() and ContentToken::
 * serviceUrl()/urlFor(), through their real code with the seams the code
 * documents (the holder query, the scope, the node records, the setting).
 * The holder query itself is in tests/software-cache-node-offer-db.test.php.
 *
 * Usage: php tests/software-cache-node-offer.test.php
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

define('FOG_BASE_DIR', sys_get_temp_dir() . '/fog-software-cache-offer-' . getmypid());

FogTestHarness::boot('software-cache-node-offer');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$eq = function ($label, $want, $got) use ($t) {
    return $t->check(
        $label . ' [want ' . var_export($want, true)
            . ', got ' . var_export($got, true) . ']',
        $want === $got
    );
};

use FOG\Agent\SoftwareCache;
use FOG\Net\ContentToken;
use FOG\Net\NetworkScopes;

/**
 * A storage node record with the two fields the offer reads.
 */
class OfferFakeNode
{
    /** @var array */
    private $_f;

    public function __construct(array $fields)
    {
        $this->_f = $fields;
    }

    public function get($key)
    {
        return $this->_f[$key] ?? '';
    }
}

register_shutdown_function(function () {
    $base = FOG_BASE_DIR;
    if (!is_dir($base)) {
        return;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($base);
});

// The settings the code reads. FOG_WEB_ROOT is changed per case below, with
// the settings cache cleared.
$settings = ['FOG_WEB_HOST' => 'fog.example', 'FOG_WEB_ROOT' => '/fog'];
$row = [
    'scPackage' => '7zip.7zip', 'scState' => 'cached', 'scVersion' => '26.05', 'scMessage' => '',
    'scCheckedAt' => '2026-11-30 07:00:00', 'scCachedAt' => '2026-11-30 07:00:00'
];
$holderRows = [];
// The network scopes and their explicit site nodes (#2959): rows as the
// tables hold them. Empty unless a case below fills them.
$scopeRows = [];
$scopeNodeRows = [];
$db->responder = function ($sql, $params) use (&$settings, &$row, &$holderRows, &$scopeRows, &$scopeNodeRows) {
    if (false !== strpos($sql, 'FROM `softwareCacheNodes`')) {
        return $holderRows;
    }
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        return $scopeRows;
    }
    if (false !== strpos($sql, 'FROM `networkScopeNodes`')) {
        return $scopeNodeRows;
    }
    if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
        return [];
    }
    if (false !== strpos($sql, 'globalSettings')) {
        $out = [];
        foreach ($settings as $k => $v) {
            $out[] = ['settingKey' => $k, 'settingValue' => $v];
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `softwareCache` WHERE')) {
        return [$row];
    }
    return null;
};
$resetSettings = function () {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
};

// ------------------------------------------------ the URL helpers

$eq(
    'serviceUrl brackets an IPv6 address and trims the web root',
    'http://[fd00::5]/fog/softwarecache/',
    ContentToken::serviceUrl('http', 'fd00::5', '/fog/', 'softwarecache/')
);
$eq(
    'urlFor is the https content.php URL, byte for byte as before (IPv4)',
    'https://10.0.0.5/web/service/content.php',
    ContentToken::urlFor('10.0.0.5', '/web/')
);
$eq(
    'urlFor brackets IPv6, as before',
    'https://[fd00::5]/web/service/content.php',
    ContentToken::urlFor('fd00::5', 'web')
);
$eq(
    'urlFor with an empty node web root takes FOG_WEB_ROOT',
    'https://10.0.0.5/fog/service/content.php',
    ContentToken::urlFor('10.0.0.5', '')
);
$settings['FOG_WEB_ROOT'] = '';
$resetSettings();
$eq(
    'and with no FOG_WEB_ROOT either, fog',
    'https://node1/fog/service/content.php',
    ContentToken::urlFor('node1', '/')
);
$eq(
    'nodeBaseUrl with no web root anywhere is fog',
    'http://node1/fog/softwarecache/',
    SoftwareCache::nodeBaseUrl('node1', '')
);
$settings['FOG_WEB_ROOT'] = '/fog';
$resetSettings();
$eq(
    'nodeBaseUrl with an empty node web root takes FOG_WEB_ROOT',
    'http://node1/fog/softwarecache/',
    SoftwareCache::nodeBaseUrl('node1', '')
);
$eq(
    'nodeBaseUrl uses the node web root when it has one',
    'http://10.0.0.5/other/softwarecache/',
    SoftwareCache::nodeBaseUrl('10.0.0.5', '/other/')
);
$eq(
    'nodeBaseUrl brackets an IPv6 node',
    'http://[fd00::5]/fog/softwarecache/',
    SoftwareCache::nodeBaseUrl('fd00::5', '')
);
$eq(
    'baseUrl brackets an IPv6 FOG_WEB_HOST',
    'http://[fd00::1]/fog/softwarecache/',
    SoftwareCache::baseUrl('fd00::1', '/fog/')
);
$eq(
    'baseUrl is unchanged for a name',
    'http://fog.example/fog/softwarecache/',
    SoftwareCache::baseUrl('fog.example', '/fog/')
);

// ------------------------------------------------ siteNodesFor

$records = [
    1 => new OfferFakeNode(['ip' => '10.0.0.11', 'isEnabled' => '1', 'webroot' => '/fog']),
    2 => new OfferFakeNode(['ip' => '10.0.0.12', 'isEnabled' => '0', 'webroot' => '/fog']),
    3 => new OfferFakeNode(['ip' => '', 'isEnabled' => '1', 'webroot' => '/fog']),
    4 => new OfferFakeNode(['ip' => '10.0.0.14', 'isEnabled' => '1', 'webroot' => '/fog']),
    5 => new OfferFakeNode(['ip' => 'fd00::5', 'isEnabled' => '1', 'webroot' => '']),
    6 => new OfferFakeNode(['ip' => '10.0.0.16', 'isEnabled' => '1', 'webroot' => '/w6']),
];
$io = function (array $ids) use ($records) {
    return [
        'siteNodeIDs' => function ($ip) use ($ids) {
            return $ids;
        },
        'node' => function ($id) use ($records) {
            return $records[$id] ?? null;
        },
        // Node 4 is on the main server's own machine.
        'isLocal' => function ($host) {
            return '10.0.0.14' === $host;
        },
    ];
};
$eq(
    'siteNodesFor keeps only valid, enabled nodes with an address that are not this machine, ascending',
    [1, 5, 6],
    array_keys(NetworkScopes::siteNodesFor('10.0.0.50', $io([6, 5, 4, 3, 2, 1, 99])))
);
$eq(
    'siteNodesFor of a scope with no nodes is empty',
    [],
    NetworkScopes::siteNodesFor('10.0.0.50', $io([]))
);

// ------------------------------------------------ nodeCandidates

$eq(
    'with the switch off no node is a candidate',
    [],
    SoftwareCache::nodeCandidates('10.0.0.50', ['switch' => function () {
        return false;
    }] + $io([1, 6]))
);
$on = ['switch' => function () {
    return true;
}];
$eq(
    'with no host address no node is a candidate',
    [],
    SoftwareCache::nodeCandidates('', $on + $io([1, 6]))
);
$eq(
    'with the switch on, each node maps to its own store URL, ascending by id',
    [
        1 => 'http://10.0.0.11/fog/softwarecache/',
        5 => 'http://[fd00::5]/fog/softwarecache/',
        6 => 'http://10.0.0.16/w6/softwarecache/'
    ],
    SoftwareCache::nodeCandidates('10.0.0.50', $on + $io([6, 5, 4, 3, 2, 1]))
);
$settings['FOG_SOFTWARECACHE_NODES'] = '0';
$resetSettings();
$eq(
    'the default switch reads FOG_SOFTWARECACHE_NODES, and 0 is off',
    [],
    SoftwareCache::nodeCandidates('10.0.0.50', $io([1, 6]))
);
unset($settings['FOG_SOFTWARECACHE_NODES']);
$resetSettings();
$eq(
    'a missing FOG_SOFTWARECACHE_NODES row is off',
    [],
    SoftwareCache::nodeCandidates('10.0.0.50', $io([1, 6]))
);
$settings['FOG_SOFTWARECACHE_NODES'] = '1';
$resetSettings();
$eq(
    'FOG_SOFTWARECACHE_NODES 1 turns it on',
    [1, 6],
    array_keys(SoftwareCache::nodeCandidates('10.0.0.50', $io([6, 1])))
);

// A host pinned to a site scope takes that scope's nodes (#2959). The scope
// and node seams are the real rule over the scope rows below; only the node
// records and isLocal stay seams. The siteNodeIDs seam is left out, so the
// default of each path runs.
$scopeRow = function (int $id, string $network, int $prefix) {
    return [
        'nsID' => $id, 'nsName' => 'S' . $id, 'nsDescription' => '', 'nsVLAN' => null,
        'nsKind' => 'dhcp', 'nsInterface' => '', 'nsNetwork' => $network,
        'nsPrefix' => $prefix, 'nsRangeStart' => '', 'nsRangeEnd' => '',
        'nsRouter' => '', 'nsDNS' => '', 'nsLeaseTime' => null, 'nsEnabled' => 1,
        'nsState' => '', 'nsMessage' => '', 'nsUpdatedAt' => null,
        'nsRegProfileID' => null, 'nsFamily' => 'v4', 'nsBootFiles' => 0,
    ];
};
// Scope 1 holds the host's address and names node 1. Scope 2 is elsewhere
// and names node 6. Scope 3 names no node.
$scopeRows = [
    $scopeRow(1, '10.0.0.0', 24),
    $scopeRow(2, '10.9.0.0', 16),
    $scopeRow(3, '10.7.0.0', 16),
];
$scopeNodeRows = [
    ['nsnScopeID' => 1, 'nsnNodeID' => 1],
    ['nsnScopeID' => 2, 'nsnNodeID' => 6],
];
$noIDs = function () use ($io) {
    return array_diff_key($io([]), ['siteNodeIDs' => true]);
};
$hostOf = function ($pin) {
    return new class($pin) extends \FOG\Items\Host {
        private $_pin;
        public function __construct($pin)
        {
            $this->_pin = $pin;
        }
        public function get($key = '')
        {
            return 'siteScopeID' === $key ? $this->_pin : 5;
        }
        public function isValid()
        {
            return true;
        }
    };
};
$candidates = function ($host) use ($on, $noIDs) {
    return array_keys(
        SoftwareCache::nodeCandidates('10.0.0.50', $on + $noIDs(), $host)
    );
};
$eq('no host: the address scope node', [1], $candidates(null));
$eq('a host with no pin: the address scope node', [1], $candidates($hostOf(null)));
$eq('a host pinned to scope 2: its node, not the address scope\'s', [6], $candidates($hostOf(2)));
$eq('a host pinned to a scope with no node: none', [], $candidates($hostOf(3)));
$eq('a pin with no scope row: the address scope node', [1], $candidates($hostOf(99)));
$eq(
    'a pinned host with the siteNodeIDs seam given: the seam wins',
    [1, 6],
    array_keys(SoftwareCache::nodeCandidates('10.0.0.50', $on + $io([6, 1]), $hostOf(2)))
);
$eq(
    'a pinned host with an empty address: no candidate',
    [],
    SoftwareCache::nodeCandidates('', $on + $noIDs(), $hostOf(2))
);
// The one caller, SoftwareSet::desired(), hands over the host it was given.
// Its own tests reach no node (the switch is off), so the call text is pinned.
$eq(
    'SoftwareSet::desired passes the host to nodeCandidates',
    1,
    preg_match(
        '/SoftwareCache::nodeCandidates\(\$ip, \[\], \$Host\)/',
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Agent/SoftwareSet.php')
    )
);
$scopeRows = [];
$scopeNodeRows = [];
unset($settings['FOG_SOFTWARECACHE_NODES']);
$resetSettings();

// ------------------------------------------------ payloadFor

$dir = __DIR__ . '/fixtures/winget/';
$manifest = (string)file_get_contents($dir . '7zip.7zip.26.05.merged.yaml');
$entry = ['id' => 7, 'package' => '7zip.7zip', 'version' => ''];
mkdir(dirname(SoftwareCache::manifestFile(7)), 0755, true);
file_put_contents(SoftwareCache::manifestFile(7), $manifest);
$mainBase = 'http://fog.example/fog/softwarecache/';
$today = SoftwareCache::rewriteManifest($manifest, $mainBase);
$cands = [
    2 => 'http://10.0.0.12/fog/softwarecache/',
    5 => 'http://[fd00::5]/fog/softwarecache/'
];
$manifestSha = hash('sha256', $manifest);

$asked = [];
$holder = function ($answer) use (&$asked) {
    return ['holder' => function ($id, $sha, $ids) use ($answer, &$asked) {
        $asked[] = [$id, $sha, $ids];
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return $answer;
    }];
};
$eq(
    'no candidates: payloadFor is today\'s payload, byte for byte',
    ['manifest' => $today],
    SoftwareCache::payloadFor($entry)
);
$eq(
    'no candidates: the holder is never asked',
    [],
    (function () use (&$asked, $entry, $holder) {
        $asked = [];
        SoftwareCache::payloadFor($entry, [], $holder(2));
        return $asked;
    })()
);
$asked = [];
$p = SoftwareCache::payloadFor($entry, $cands, $holder(5));
$eq(
    'a holder in scope: the manifest points at that node',
    ['manifest' => SoftwareCache::rewriteManifest($manifest, $cands[5])],
    $p
);
$eq(
    'the holder is asked the entry, the SHA-256 of the manifest file text, and the ids ascending',
    [[7, $manifestSha, [2, 5]]],
    $asked
);
$eq(
    'two calls pick the same node, so the revision does not move',
    SoftwareCache::payloadFor($entry, $cands, $holder(5)),
    SoftwareCache::payloadFor($entry, $cands, $holder(5))
);
$eq(
    'a holder row for a node not in scope: the main server',
    ['manifest' => $today],
    SoftwareCache::payloadFor($entry, $cands, $holder(9))
);
$eq(
    'no holder (old hash, stale or failed row): the main server',
    ['manifest' => $today],
    SoftwareCache::payloadFor($entry, $cands, $holder(null))
);
$eq(
    'a holder query that throws: the main server',
    ['manifest' => $today],
    SoftwareCache::payloadFor($entry, $cands, $holder(new \RuntimeException('boom')))
);
$eq(
    'a node name with a different host in the manifest changes only InstallerUrl lines',
    count(explode("\n", $manifest)),
    count(explode("\n", $p['manifest']))
);
$rawLines = explode("\n", $manifest);
$newLines = explode("\n", $p['manifest']);
$diff = [];
foreach ($rawLines as $i => $line) {
    if ($line !== $newLines[$i]) {
        $diff[] = $i;
    }
}
$onlyUrls = true;
foreach ($diff as $i) {
    $onlyUrls = $onlyUrls && 1 === preg_match('/^ *(?:- )?InstallerUrl:/', $newLines[$i]);
}
$eq('every changed line is an InstallerUrl line', true, $onlyUrls && [] !== $diff);
$eq(
    'the installer SHA-256 values are identical to the raw manifest',
    array_column(SoftwareCache::parseInstallers($manifest), 'sha256'),
    array_column(SoftwareCache::parseInstallers($p['manifest']), 'sha256')
);
$eq(
    'a manifest file that is missing keeps today\'s message with candidates',
    ['manifest' => '', 'message' => 'The cached manifest is missing on the FOG server'],
    (function () use ($entry, $cands, $holder) {
        $file = SoftwareCache::manifestFile(7);
        rename($file, $file . '.bak');
        $out = SoftwareCache::payloadFor($entry, $cands, $holder(5));
        rename($file . '.bak', $file);
        return $out;
    })()
);
$eq(
    'the pending message is unchanged with candidates',
    ['manifest' => '', 'message' => 'Waiting for the FOG server to cache this package'],
    SoftwareCache::payloadFor(
        ['id' => 7, 'package' => '7zip.7zip', 'version' => '26.04'],
        $cands,
        $holder(5)
    )
);

// entryCache passes the candidates down; a non-winget entry gets none.
$winget = $entry + ['backend' => 'winget', 'source' => ''];
$holderRows = [['scnNodeID' => '2']];
$mark = count($db->log);
$eq(
    'entryCache hands the candidates to payloadFor, and the default holder reads softwareCacheNodes',
    ['manifest' => SoftwareCache::rewriteManifest($manifest, $cands[2])],
    SoftwareCache::entryCache($winget, 1, $cands)
);
$q = '';
foreach (array_slice($db->log, $mark) as $sql) {
    if (false !== strpos($sql, 'softwareCacheNodes')) {
        $q = $sql;
    }
}
$eq(
    'the default holder asks for held rows with this hash, fresh, ordered by node id',
    [true, true, true, true],
    [
        false !== strpos($q, '`scnState`=:state'),
        false !== strpos($q, '`scnManifestSHA256`=:sha'),
        false !== strpos($q, '`scnCheckedAt` >= UTC_TIMESTAMP() - INTERVAL :win SECOND'),
        false !== strpos($q, 'ORDER BY `scnNodeID` LIMIT 1')
    ]
);
$holderRows = [];
$eq(
    'the default holder with no row: the main server',
    ['manifest' => $today],
    SoftwareCache::entryCache($winget, 1, $cands)
);
$eq('entryCache of a non-winget entry is null', null, SoftwareCache::entryCache(['backend' => 'choco'] + $winget, 1, $cands));
$eq('entryCache with the cache off is null', null, SoftwareCache::entryCache($winget, 0, $cands));

// ------------------------------------------------ T3: the hash the node checks

// _cacheOne writes the verified manifest text and returns the hash it was
// checked against. The node compares the CDN bytes with that value, and the
// main server hashes the file it wrote. Those must be the same bytes.
$vd = (string)file_get_contents($dir . '7zip.7zip.versionData.mszyml');
$decoded = SoftwareCache::parseVersionData(SoftwareCache::mszipDecode($vd));
$pick = SoftwareCache::pickVersion($decoded, '26.05', '26.05');
$exe = 'https://github.com/ip7z/7zip/releases/download/26.05/7z2605-x64.exe';
$exeSha = 'fd99e86f57d8f429ef5ed045bf98315af962e2309b0f1ba87a147a44c71647d0';
$say = function ($line) {
};

class OfferStubUrlRequests
{
    /** @var array url => bytes */
    public $serve = [];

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
        $bytes = $this->serve[$urls] ?? '';
        if (is_resource($file)) {
            fwrite($file, $bytes);
            return [true];
        }
        return [$bytes];
    }
}

$stub = new OfferStubUrlRequests();
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $stub);
$store = SoftwareCache::storeDir();
mkdir($store, 0755, true);
// Every installer is already in the store, so no download is needed.
foreach (SoftwareCache::parseInstallers($manifest) as $item) {
    file_put_contents($store . '/' . SoftwareCache::cachedName($item['url'], $item['sha256']), 'x');
}
if (null === $pick || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
    $t->check('the 7zip fixture resolves to a version, and pdo_sqlite is here', false);
} else {
    $vdHash = hash('sha256', $vd);
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE packages (id TEXT, latest_version TEXT, hash BLOB)');
    $ins = $pdo->prepare('INSERT INTO packages VALUES (?, ?, ?)');
    $ins->execute(['7zip.7zip', '26.05', hex2bin($vdHash)]);
    $stub->serve[SoftwareCache::CDN . SoftwareCache::versionDataPath('7zip.7zip', $vdHash)] = $vd;
    $stub->serve[SoftwareCache::CDN . $pick['path']] = $manifest;
    $count = 0;
    $good = FogTestHarness::callStatic(
        'FOG\Agent\SoftwareCache',
        '_cacheOne',
        [['id' => 31, 'package' => '7zip.7zip', 'version' => ''], $pdo, $say, &$count]
    );
    $eq(
        'T3: the SHA-256 _cacheOne records is the SHA-256 of the manifest file it wrote',
        $good['sha256'],
        hash_file('sha256', SoftwareCache::manifestFile(31))
    );
    $eq('T3: and of the CDN bytes the node will check', $good['sha256'], hash('sha256', $manifest));
}

$t->finish();
