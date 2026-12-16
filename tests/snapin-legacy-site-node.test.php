<?php
/**
 * The legacy snapin paths read the network scope (#2892 phase 3).
 *
 * A legacy client asks SnapinClient where to fetch a snapin; the node it is
 * sent to then runs Snapins::_node() to stream the file. Both now prefer a
 * site node of the client's address that is in the snapin's groups. Driven
 * through the seams of Snapins::siteNodes(), SnapinClient::siteNode() and
 * _node(), so it needs no database. It checks:
 *
 *  - siteNodes() keeps only nodes in the snapin's groups, ascending by id;
 *  - SnapinClient picks the lowest-id site node in the snapin's groups;
 *  - a site node outside the snapin's groups is ignored (master, null here);
 *  - an https request skips a node without serveHttps or a proved pin;
 *  - an http request does not need the pin;
 *  - _node(): a hook's node or group wins over a site node;
 *  - _node(): a site node that is another machine falls to the master;
 *  - _node(): a site node that is this machine is taken;
 *  - _node(): no address (REST without one) keeps the master.
 *
 * Needs no database.
 *
 * Usage: php tests/snapin-legacy-site-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('snapin-legacy-site-node');
$db = FogTestHarness::fakeDb();

use FOG\Agent\Snapins;
use FOG\Client\SnapinClient;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;

/**
 * A storage node that answers get() from an array, with no database.
 */
class LegacyNode extends StorageNode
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

$t = new FogChecks();
$snapin = (new \ReflectionClass(Snapin::class))->newInstanceWithoutConstructor();
$host = (new \ReflectionClass(Host::class))->newInstanceWithoutConstructor();

/**
 * Seams: scope nodes $site, snapin group nodes $group, nodes by id $nodes.
 */
function legacyIo(array $site, array $group, array $nodes, array $local = []): array
{
    return [
        'siteNodeIDs' => function (string $ip) use ($site): array {
            return $site;
        },
        'groupNodeIDs' => function ($Snapin) use ($group): array {
            return $group;
        },
        'node' => function (int $id) use ($nodes) {
            return $nodes[$id] ?? null;
        },
        'isLocal' => function (string $h) use ($local): bool {
            return in_array($h, $local, true);
        },
    ];
}

$n3 = new LegacyNode(['id' => 3]);
$n5 = new LegacyNode(['id' => 5]);
$n9 = new LegacyNode(['id' => 9]);
$all = [3 => $n3, 5 => $n5, 9 => $n9];

// siteNodes(): intersect with the groups, sorted by id.
$got = Snapins::siteNodes($snapin, '10.1.1.1', legacyIo([9, 5, 3], [5, 9], $all));
$t->check('siteNodes keeps only group nodes, ascending', [5, 9] === array_keys($got));

// SnapinClient: lowest id site node in the group wins.
$pick = SnapinClient::siteNode($snapin, '10.1.1.1', true, legacyIo([9, 5], [5, 9], $all));
$t->check('client: site node in group is picked, lowest id', $pick === $n5);
// The pick names the node in the URL the client downloads from. json()
// never builds one (StorageNode declares $location_url, so its
// property_exists() guard is always true): without this the client gets ''
// and downloads from the server, and the site pick does nothing.
// Read through get_object_vars(): other test files declare stub
// FOG\Items\StorageNode classes, and the tests phpstan pass resolves the name
// to one without the property.
$urlOf = function ($node) {
    return get_object_vars($node)['location_url'] ?? null;
};
$t->check(
    'client: the site pick carries the node URL',
    'https://10.0.0.5/fog' === $urlOf($pick)
);
$t->check(
    'client: an http pick carries an http URL',
    'http://10.0.0.5/fog' === $urlOf(SnapinClient::siteNode(
        $snapin,
        '10.1.1.1',
        false,
        legacyIo([5], [5], $all)
    ))
);

// A site node outside the snapin's groups is ignored.
$pick = SnapinClient::siteNode($snapin, '10.1.1.1', true, legacyIo([3], [5, 9], $all));
$t->check('client: site node outside the groups is ignored', null === $pick);

// https without serveHttps or a pin falls through to the next, then to none.
$noTls = new LegacyNode(['id' => 2, 'serveHttps' => 0]);
$noPin = new LegacyNode(['id' => 4, 'tlsPin' => '']);
$io = legacyIo([2, 4, 5], [2, 4, 5], [2 => $noTls, 4 => $noPin, 5 => $n5]);
$t->check(
    'client: https skips nodes without serveHttps or a pin',
    SnapinClient::siteNode($snapin, '10.1.1.1', true, $io) === $n5
);
$io = legacyIo([2, 4], [2, 4], [2 => $noTls, 4 => $noPin]);
$t->check(
    'client: https with no proved node gives null (master)',
    null === SnapinClient::siteNode($snapin, '10.1.1.1', true, $io)
);
$t->check(
    'client: http needs no pin, lowest id wins',
    SnapinClient::siteNode($snapin, '10.1.1.1', false, $io) === $noTls
);
$t->check(
    'client: an empty address gives null',
    null === SnapinClient::siteNode($snapin, '', true, legacyIo([5], [5], $all))
);

// _node(): hooks answer by filling a slot; a seam stands in for the hook.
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
function legacyNode($host, $snapinG, string $ip, array $io, array $answers = [])
{
    $io['hook'] = function (string $event, array $args, string $key) use ($answers) {
        return $answers[$event] ?? null;
    };
    return FogTestHarness::callStatic(Snapins::class, '_node', [$host, $snapinG, $ip, $io]);
}

// The master here is $n9; a local site node is $n5.
$io = legacyIo([5], [5, 9], $all, [$n5->get('ip')]);
$t->check(
    '_node: a site node that is this machine is taken',
    legacyNode($host, $snapinG, '10.1.1.1', $io) === $n5
);
$io = legacyIo([5], [5, 9], $all, []);
$t->check(
    '_node: a site node on another machine falls to the master',
    legacyNode($host, $snapinG, '10.1.1.1', $io) === $n9
);
$io = legacyIo([5], [5, 9], $all, [$n5->get('ip')]);
$t->check(
    '_node: no address keeps the master',
    legacyNode($host, $snapinG, '', $io) === $n9
);
$t->check(
    '_node: a hook node wins over a local site node',
    legacyNode($host, $snapinG, '10.1.1.1', $io, ['SNAPIN_NODE' => $n3]) === $n3
);
$hookGroup = new class extends StorageGroup {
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
$hookGroup->master = $n3;
$t->check(
    '_node: a hook group wins over a local site node',
    legacyNode($host, $snapinG, '10.1.1.1', $io, ['SNAPIN_GROUP' => $hookGroup]) === $n3
);

$t->finish();
