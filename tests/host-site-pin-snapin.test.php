<?php
/**
 * The snapin paths follow a host's site scope pin (#2959).
 *
 * Snapins::siteNodes() takes the host when the caller knows it and hands it
 * to the siteNodeIDs seam, whose default picks the pinned scope's set for a
 * valid host and the address's set otherwise. Driven through the seams of
 * Snapins::siteNodes(), source(), _node() and SnapinClient::siteNode(), plus
 * the real NetworkScopes::scopeForHost() rule over scope rows, so it needs
 * no database. It checks:
 *
 *  - siteNodes() passes the host to the seam, and passes null with no host;
 *  - siteNodes() with a pinned host returns the pinned scope's nodes, not the
 *    address's;
 *  - SnapinClient::siteNode() reads the pinned set;
 *  - source() takes the pinned set, and a SNAPIN_NODE hook still wins;
 *  - _node() takes the pinned local site node;
 *  - an older seam, fn($ip), still works;
 *  - NetworkScopes::scopeForHost() prefers the pin, even a disabled scope,
 *    and falls back to the address for no pin or a pin with no row.
 *
 * Usage: php tests/host-site-pin-snapin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('host-site-pin-snapin');
$db = FogTestHarness::fakeDb();

use FOG\Agent\Snapins;
use FOG\Client\SnapinClient;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Net\NetworkScopes;

/**
 * A storage node that answers get() from an array, with no database.
 */
class PinNode extends StorageNode
{
    public $row;
    public function __construct(array $row)
    {
        $this->row = $row + [
            'serveHttps' => 1,
            'tlsPin' => str_repeat('A', 43) . '=',
            'webroot' => 'fog',
            'ip' => '10.0.0.' . ($row['id'] ?? 0),
        ];
    }
    public function get($key = '')
    {
        return $this->row[$key] ?? '';
    }
    public function isValid()
    {
        return true;
    }
}

/**
 * A host that answers get() from an array, with no database.
 */
class PinHost extends Host
{
    public $row;
    public function __construct(array $row)
    {
        $this->row = $row;
    }
    public function get($key = '')
    {
        return $this->row[$key] ?? '';
    }
    public function isValid()
    {
        return !empty($this->row['id']);
    }
}

$t = new FogChecks();
$snapin = (new \ReflectionClass(Snapin::class))->newInstanceWithoutConstructor();
$pinned = new PinHost(['id' => 7, 'siteScopeID' => 2]);
$plain = new PinHost(['id' => 8]);

$n3 = new PinNode(['id' => 3]);
$n5 = new PinNode(['id' => 5]);
$n9 = new PinNode(['id' => 9]);
$all = [3 => $n3, 5 => $n5, 9 => $n9];

// The address is in scope A (node 3); scope 2 (the pin) holds node 5.
/**
 * Records the host each seam call received, in order.
 */
class PinSnapinSeamLog
{
    private $_hosts = [];

    public function add($Host)
    {
        $this->_hosts[] = $Host;
    }

    public function reset()
    {
        $this->_hosts = [];
    }

    public function all()
    {
        return $this->_hosts;
    }
}
$seen = new PinSnapinSeamLog();
$io = function (array $local = []) use ($all, $seen): array {
    return [
        // Like the default seam: a valid host picks its pinned scope's set.
        'siteNodeIDs' => function (string $ip, $Host = null) use ($seen): array {
            $seen->add($Host);
            return null !== $Host && 2 === (int)$Host->get('siteScopeID')
                ? [5]
                : [3];
        },
        'groupNodeIDs' => function ($Snapin): array {
            return [3, 5, 9];
        },
        'node' => function (int $id) use ($all) {
            return $all[$id] ?? null;
        },
        'isLocal' => function (string $h) use ($local): bool {
            return in_array($h, $local, true);
        },
    ];
};

// siteNodes(): the host reaches the seam.
$seen->reset();
$got = Snapins::siteNodes($snapin, '10.1.1.1', $io(), $pinned);
$t->check('siteNodes passes the host to the seam', [$pinned] === $seen->all());
$t->check('siteNodes: a pinned host gets the pinned set', [5] === array_keys($got));
$seen->reset();
$got = Snapins::siteNodes($snapin, '10.1.1.1', $io());
$t->check('siteNodes with no host passes null', [null] === $seen->all());
$t->check('siteNodes with no host gets the address set', [3] === array_keys($got));
$got = Snapins::siteNodes($snapin, '10.1.1.1', $io(), $plain);
$t->check('siteNodes: an unpinned host gets the address set', [3] === array_keys($got));

// An older seam, fn($ip), still works (PHP drops the extra argument).
$old = $io();
$old['siteNodeIDs'] = function (string $ip): array {
    return [9];
};
$t->check(
    'an older seam, fn($ip), still works with a host',
    [9] === array_keys(Snapins::siteNodes($snapin, '10.1.1.1', $old, $pinned))
);

// SnapinClient::siteNode(): the pinned set decides.
$pick = SnapinClient::siteNode($snapin, '10.1.1.1', true, $io(), $pinned);
$t->check('client: a pinned host is sent to the pinned scope node', $pick === $n5);
$pick = SnapinClient::siteNode($snapin, '10.1.1.1', true, $io());
$t->check('client: no host keeps the address node', $pick === $n3);

// The legacy client loop (SnapinClient::json) needs a database, so the call
// that hands over the client's host is pinned by its text.
$clientSrc = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Client/SnapinClient.php'
);
$t->check(
    'client: the legacy loop passes the client host to siteNode',
    1 === preg_match(
        '/self::siteNode\(\s*\$Snapin,\s*\(string\)self::\$remoteaddr,\s*\'https\' === self::\$httpproto,\s*\[\],\s*self::\$Host\s*\)/',
        $clientSrc
    )
);

// source(): the candidates come from the pinned set; a hook still wins.
$ioSrc = $io();
$ioSrc['hook'] = function ($Host, $Snapin) {
    return null;
};
$ioSrc['secret'] = function (): string {
    return str_repeat('s', 32);
};
$src = Snapins::source($pinned, $snapin, 1, '10.1.1.1', $ioSrc);
$t->check(
    'source: a pinned host is offered the pinned scope node',
    is_array($src) && false !== strpos((string)$src['url'], '10.0.0.5')
);
$src = Snapins::source($plain, $snapin, 1, '10.1.1.1', $ioSrc);
$t->check(
    'source: an unpinned host is offered the address node',
    is_array($src) && false !== strpos((string)$src['url'], '10.0.0.3')
);
$ioHook = $ioSrc;
$ioHook['hook'] = function ($Host, $Snapin) use ($n9) {
    return $n9;
};
$src = Snapins::source($pinned, $snapin, 1, '10.1.1.1', $ioHook);
$t->check(
    'source: a SNAPIN_NODE hook node beats the pin',
    is_array($src) && false !== strpos((string)$src['url'], '10.0.0.9')
);

// _node(): the pinned local site node is taken; a hook's node still wins.
$group = new class extends StorageGroup {
    public $master;
    public function __construct()
    {
    }
    public function isValid()
    {
        return true;
    }
    public function getMasterStorageNode()
    {
        return $this->master;
    }
};
$group->master = $n9;
$snapinG = new class extends Snapin {
    public $grp;
    public function __construct()
    {
    }
    public function getStorageGroup()
    {
        return $this->grp;
    }
};
$snapinG->grp = $group;

/**
 * Calls _node() with a hook seam answering $answers[event].
 */
function pinNode($host, $snapinG, string $ip, array $io, array $answers = [])
{
    $io['hook'] = function (string $event, array $args, string $key) use ($answers) {
        return $answers[$event] ?? null;
    };
    return FogTestHarness::callStatic(Snapins::class, '_node', [$host, $snapinG, $ip, $io]);
}

$local = [$n5->get('ip')];
$t->check(
    '_node: a pinned host takes the pinned scope node that is this machine',
    pinNode($pinned, $snapinG, '10.1.1.1', $io($local)) === $n5
);
$t->check(
    '_node: an unpinned host does not (its address node is another machine)',
    pinNode($plain, $snapinG, '10.1.1.1', $io($local)) === $n9
);
$t->check(
    '_node: a hook node beats the pinned local node',
    pinNode($pinned, $snapinG, '10.1.1.1', $io($local), ['SNAPIN_NODE' => $n3]) === $n3
);

// The default siteNodeIDs seam, over scope rows from the fake database: a
// valid host takes its pinned scope's set, no host takes the address's.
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
$db->responder = function ($sql, $params) use ($scopeRow) {
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        return [$scopeRow(1, '10.0.0.0', 24), $scopeRow(2, '10.9.0.0', 16)];
    }
    if (false !== strpos($sql, 'FROM `networkScopeNodes`')) {
        return [
            ['nsnScopeID' => 1, 'nsnNodeID' => 3],
            ['nsnScopeID' => 2, 'nsnNodeID' => 5],
        ];
    }
    return null;
};
$default = FogTestHarness::callStatic(Snapins::class, '_sourceIo', [])['siteNodeIDs'];
$t->check('default seam: a pinned valid host gets the pinned set', [5] === $default('10.0.0.50', $pinned));
$t->check('default seam: an unpinned host gets the address set', [3] === $default('10.0.0.50', $plain));
$t->check('default seam: no host gets the address set', [3] === $default('10.0.0.50'));
$noRow = new PinHost(['id' => 9, 'siteScopeID' => 99]);
$t->check('default seam: a pin with no row gets the address set', [3] === $default('10.0.0.50', $noRow));
$invalid = new PinHost(['siteScopeID' => 2]);
$t->check('default seam: an invalid host gets the address set', [3] === $default('10.0.0.50', $invalid));

// NetworkScopes::scopeForHost(): the rule over rows, no database.
$rows = [
    ['id' => 1, 'network' => '172.16.2.0', 'prefix' => 24, 'enabled' => true],
    ['id' => 2, 'network' => '10.9.0.0', 'prefix' => 16, 'enabled' => false],
];
$byHost = function ($Host, string $ip) use ($rows) {
    $scope = NetworkScopes::scopeForHost($Host, $ip, $rows);
    return null === $scope ? null : $scope['id'];
};
$t->check('scopeForHost: a pin wins over the address', 2 === $byHost($pinned, '172.16.2.40'));
$t->check('scopeForHost: a pin names a disabled scope', 2 === $byHost($pinned, '192.168.9.9'));
$t->check('scopeForHost: no pin takes the address scope', 1 === $byHost($plain, '172.16.2.40'));
$t->check('scopeForHost: no pin and an unknown address is null', null === $byHost($plain, '192.168.9.9'));
$gone = new PinHost(['id' => 9, 'siteScopeID' => 99]);
$t->check('scopeForHost: a pin with no row takes the address scope', 1 === $byHost($gone, '172.16.2.40'));
$zero = new PinHost(['id' => 9, 'siteScopeID' => 0]);
$t->check('scopeForHost: a pin of 0 takes the address scope', 1 === $byHost($zero, '172.16.2.40'));
// A null or invalid host is the address result, for all three host-aware functions.
$t->check('scopeForHost: null host is the address result', 1 === $byHost(null, '172.16.2.40') && null === $byHost(null, '192.168.9.9'));
$t->check('scopeForHost: an invalid pinned host is the address result', 1 === $byHost($invalid, '172.16.2.40') && null === $byHost($invalid, '192.168.9.9'));
foreach (['null host' => null, 'invalid host' => $invalid] as $label => $H) {
    $t->check(
        "siteNodeIDsForHost: $label equals siteNodeIDsForAddress",
        NetworkScopes::siteNodeIDsForAddress('10.0.0.50') === NetworkScopes::siteNodeIDsForHost($H, '10.0.0.50')
    );
    $io = [
        'siteNodeIDs' => null,
        'node' => function (int $id) use ($all) {
            return $all[$id] ?? null;
        },
        'isLocal' => function (string $host): bool {
            return false;
        },
    ];
    unset($io['siteNodeIDs']);
    $t->check(
        "siteNodesForHost: $label equals siteNodesFor",
        array_keys(NetworkScopes::siteNodesFor('10.0.0.50', $io))
            === array_keys(NetworkScopes::siteNodesForHost($H, '10.0.0.50', $io))
    );
}

$t->finish();
