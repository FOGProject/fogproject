<?php
/**
 * The snapin node source of the desired state (ADR 0046, step 5a).
 *
 * Snapins::source() picks a storage node that serves a snapin over HTTPS and
 * answers the `source` block {url, pin, token}. This drives it through its
 * seams (hook, site node ids, group node ids, node, isLocal, secret), so it
 * needs no database. It checks:
 *
 *  - null when the node does not serve HTTPS (serveHttps 0), has no address,
 *    is this machine, or has a bad pin, and when the secret is empty;
 *  - of two eligible nodes the lowest id wins, whatever order they are listed;
 *  - the hook's node is the candidate alone, even when a site node exists;
 *  - only a site node that is also in the snapin's groups counts;
 *  - the token is the same for the same inputs, and differs for any other
 *    task, host, snapin or secret (the revision depends on this);
 *  - the secret's setting name is one REST redacts;
 *  - contentSecret(false) writes nothing, and contentSecret(true) inserts the
 *    row with INSERT IGNORE;
 *  - an agent without the poll feature is not asked for a source.
 *
 * Needs no database.
 *
 * Usage: php tests/agent-snapin-node-source.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('agent-snapin-node-source');
$db = FogTestHarness::fakeDb();

use FOG\Agent\Snapins;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Router\Route;

/**
 * A storage node that answers get() from an array, with no database.
 */
class SourceNode
{
    public $row;
    public function __construct(array $row)
    {
        $this->row = $row + [
            'serveHttps' => 1,
            'tlsPin' => str_repeat('A', 43) . '=',
            'webroot' => 'fog',
        ];
    }
    public function get($key)
    {
        return $this->row[$key] ?? '';
    }
}

/**
 * The addresses the isLocal seam calls "this machine".
 */
class LocalAddresses
{
    /** @var string[] */
    public $hosts = [];
}

/**
 * How many times the secret seam was asked.
 */
class SecretAskCounter
{
    /** @var int */
    private $_asked = 0;
    public function ask(): void
    {
        $this->_asked++;
    }
    public function reset(): void
    {
        $this->_asked = 0;
    }
    public function seen(): int
    {
        return $this->_asked;
    }
}

$t = new FogChecks();
$Host = (new Host())->set('id', 1);
$Snapin = (new Snapin())->set('id', 2);
$secret = str_repeat('ab', 32);

$nodes = [
    3 => new SourceNode(['id' => 3, 'ip' => '10.0.0.3']),
    5 => new SourceNode(['id' => 5, 'ip' => '10.0.0.5']),
];
$siteIDs = [5, 3];
$groupIDs = [3, 5, 8];
$localHosts = new LocalAddresses();
$hookNode = null;
$asked = new SecretAskCounter();
$io = function (array $over = []) use (&$nodes, &$siteIDs, &$groupIDs, $localHosts, &$hookNode, $asked, $secret) {
    return $over + [
        'hook' => function ($H, $S) use (&$hookNode) {
            return $hookNode;
        },
        'siteNodeIDs' => function (string $ip) use (&$siteIDs): array {
            return $siteIDs;
        },
        'groupNodeIDs' => function ($S) use (&$groupIDs): array {
            return $groupIDs;
        },
        'node' => function (int $id) use (&$nodes) {
            return $nodes[$id] ?? null;
        },
        'isLocal' => function (string $host) use ($localHosts): bool {
            return in_array($host, $localHosts->hosts, true);
        },
        'secret' => function () use ($secret, $asked): string {
            $asked->ask();
            return $secret;
        },
    ];
};
$src = function (array $over = []) use ($Host, $Snapin, $io) {
    return Snapins::source($Host, $Snapin, 7, '10.9.9.9', $io($over));
};

// Two eligible nodes: the lowest id, not the first listed.
$r = $src();
$t->check(
    'two eligible nodes: the lowest id wins, whatever order they are listed',
    is_array($r) && 'https://10.0.0.3/fog/service/content.php?kind=snapin&task=7' === $r['url']
);
$t->check(
    'the block is url, pin and token',
    ['url', 'pin', 'token'] === array_keys($r)
    && $nodes[3]->get('tlsPin') === $r['pin']
    // The key of the node that serves it, not the root secret (#2998).
    && $r['token'] === Snapins::contentToken(7, 1, 2, Snapins::nodeContentKey(3, $secret))
    && $r['token'] !== Snapins::contentToken(7, 1, 2, $secret)
);

// Eligibility.
$nodes[3]->row['serveHttps'] = 0;
$t->check('serveHttps 0: that node is skipped, the next one serves', 'https://10.0.0.5/fog/service/content.php?kind=snapin&task=7' === ($src()['url'] ?? null));
$nodes[5]->row['serveHttps'] = 0;
$t->check('serveHttps 0 on every candidate: null', null === $src());
$nodes[3]->row['serveHttps'] = 1;
$nodes[5]->row['serveHttps'] = 1;
$nodes[3]->row['ip'] = '';
$t->check('an empty address: skipped', 'https://10.0.0.5/fog/service/content.php?kind=snapin&task=7' === ($src()['url'] ?? null));
$nodes[3]->row['ip'] = '10.0.0.3';
$localHosts->hosts = ['10.0.0.3'];
$t->check('a node on this machine is never offered', 'https://10.0.0.5/fog/service/content.php?kind=snapin&task=7' === ($src()['url'] ?? null));
$localHosts->hosts = ['10.0.0.3', '10.0.0.5'];
$t->check('every candidate on this machine: null', null === $src());
$localHosts->hosts = [];
$nodes[3]->row['tlsPin'] = 'not-a-pin';
$t->check('a bad pin: skipped', 'https://10.0.0.5/fog/service/content.php?kind=snapin&task=7' === ($src()['url'] ?? null));
$nodes[3]->row['tlsPin'] = '';
$t->check('an empty pin: skipped', 'https://10.0.0.5/fog/service/content.php?kind=snapin&task=7' === ($src()['url'] ?? null));
$nodes[3]->row['tlsPin'] = str_repeat('A', 43) . '=';

// Candidates: site nodes that are also in the snapin's groups.
$siteIDs = [5, 9];
$t->check('a site node outside the snapin\'s groups is not a candidate', 'https://10.0.0.5/fog/service/content.php?kind=snapin&task=7' === ($src()['url'] ?? null));
$siteIDs = [];
$t->check('no site node: null', null === $src());
$siteIDs = [5, 3];

// The hook's node is the candidate alone.
$hookNode = new SourceNode(['id' => 40, 'ip' => '10.0.0.40']);
$r = $src();
$t->check('the hook\'s node wins over a lower site node id', 'https://10.0.0.40/fog/service/content.php?kind=snapin&task=7' === ($r['url'] ?? null));
$hookNode->row['serveHttps'] = 0;
$t->check('an ineligible hook node: null, not a site node', null === $src());
$hookNode = null;

// The secret.
$t->check('an empty secret: null', null === $src(['secret' => function (): string {
    return '';
}]));
$asked->reset();
$siteIDs = [];
$src();
$t->check('no candidate: the secret is never asked for (so never created)', 0 === $asked->seen());
$siteIDs = [5, 3];

// The token.
$a = Snapins::contentToken(7, 1, 2, $secret);
$t->check('the token is 64 lowercase hex characters', 1 === preg_match('/^[0-9a-f]{64}$/', $a));
$t->check('the same inputs give the same token', $a === Snapins::contentToken(7, 1, 2, $secret));
$t->check('another task, host, snapin or secret gives another token',
    $a !== Snapins::contentToken(8, 1, 2, $secret)
    && $a !== Snapins::contentToken(7, 2, 2, $secret)
    && $a !== Snapins::contentToken(7, 1, 3, $secret)
    && $a !== Snapins::contentToken(7, 1, 2, str_repeat('cd', 32))
);
$t->check('the token is the documented HMAC', hash_hmac('sha256', 'snapin|7|1|2', $secret) === $a);
$t->check('two source() calls give the same block (the revision does not move)', $src() === $src());

// The setting name is one REST redacts.
$t->check(
    'FOG_AGENT_CONTENT_SECRET matches Route::SENSITIVE_SETTING_PATTERN',
    1 === preg_match(Route::SENSITIVE_SETTING_PATTERN, Snapins::SECRET_SETTING)
);

// contentSecret: false never writes, true inserts with INSERT IGNORE.
$sqlOf = function (FogFakeDb $d): array {
    return $d->log;
};
$db->log = [];
$t->check('contentSecret(false) answers the stored value, here none', '' === Snapins::contentSecret(false));
$t->check('contentSecret(false) writes nothing', [] === array_values(array_filter($sqlOf($db), function ($s) {
    return false !== stripos($s, 'INSERT');
})));
Snapins::contentSecret(true);
$inserts = array_values(array_filter($sqlOf($db), function ($s) {
    return false !== stripos($s, 'INSERT IGNORE INTO `globalSettings`')
        && false !== strpos($s, 'FOG_AGENT_CONTENT_SECRET');
}));
$t->check('contentSecret(true) inserts the row with INSERT IGNORE', 1 === count($inserts));

// The handshake: an agent that does not declare the feature is not asked.
$t->check('no features: not requested', false === Snapins::nodeSourceRequested([]));
$t->check('other features: not requested', false === Snapins::nodeSourceRequested(['features' => ['software-backends-v1']]));
$t->check('a string instead of a list: not requested', false === Snapins::nodeSourceRequested(['features' => 'snapin-node-v1x']));
$t->check('the feature: requested', true === Snapins::nodeSourceRequested(['features' => ['snapin-node-v1']]));

// queue() itself is driven against a real database in tests/agent-snapin-node-queue-db.test.php.

$t->finish();
