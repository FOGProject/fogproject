<?php
/**
 * A host pinned to a site scope boots from that scope's nodes (#2959).
 *
 * The pin is the host's `siteScopeID`. When it names a scope, that scope's
 * site node set replaces the set of the scope that holds the host's address.
 * A scope with an empty set is still the pinned scope: the host gets no site
 * node and the group pick runs. A pin with no row, or no pin, takes the
 * address. A node a plugin sets in the first hook still beats every scope.
 *
 * Each case renders the real IpxeBootMenu through the boot menu harness
 * (its stub host is aliased to FOG\Items\Host, so the real type hints pass):
 *
 *  - getTasking(): a host in scope A pinned to scope B deploys from B; a host
 *    in no scope pinned to B takes B; a pin to an empty scope takes the group
 *    pick, not A; a pin to an unknown id takes A; an unpinned host takes A;
 *  - falseTasking(): the same rule for a pending host;
 *  - a multicast client's site child comes from the pinned scope;
 *  - a plugin's node from the first hook beats the pin;
 *  - a capture and a debug boot are unchanged by the pin;
 *  - service/hostinfo.php (its own block, cut out by its anchors) uses the pin;
 *  - D3: boot files (iPXE and U-Boot) and the firmware cache node follow the
 *    pin for a known host, and the address for no host.
 *
 * The seams of SiteBootFiles::pick() and FirmwareCache::hostinfoFields()
 * are checked directly. The set rule is the real NetworkScopes over the
 * harness's scope rows.
 *
 * Usage: php tests/host-site-pin-boot.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';
require_once __DIR__ . '/lib/firmware-node-fixture.php';

use FOG\Items\Host;
use FOG\Items\TaskType;
use FOG\Net\FirmwareCache;
use FOG\Net\SiteBootFiles;

FogTestHarness::boot('host-site-pin-boot');
$t = new \FogChecks();

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function pinRender(array $scenario)
{
    global $renderer, $classFile;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg((string)json_encode($scenario)),
        escapeshellarg($classFile)
    );
    return (string)shell_exec($cmd);
}

$has = function ($out, $needle) {
    return false !== strpos($out, $needle);
};
$node = function ($id) {
    return [
        'id' => $id,
        'name' => 'Node' . $id,
        'ip' => '10.0.0.' . $id,
        'path' => '/images/',
        'isEnabled' => 1,
        'isMaster' => 0,
    ];
};
$deploy = [
    'id' => 1, 'imaging' => true, 'initneeded' => true, 'kernelArgs' => 'type=down',
];
$capture = [
    'id' => 2, 'imaging' => true, 'initneeded' => true, 'capture' => true,
    'kernelArgs' => 'type=up',
];
$debug = [
    'id' => 3, 'imaging' => false, 'initneeded' => true, 'debug' => true,
    'kernelArgs' => '',
];

/**
 * A host with a task of one type, pinned to a scope when $pin is not null.
 *
 * @param array    $tasktype the task type fields
 * @param int|null $pin      the host's siteScopeID
 *
 * @return array
 */
function pinHost(array $tasktype, $pin)
{
    return [
        'id' => 1,
        'name' => 'testhost',
        'siteScopeID' => $pin,
        'task' => [
            'id' => 1,
            'typeID' => $tasktype['id'],
            'storagenodeID' => 1,
            'storagegroupID' => 1,
            'tasktype' => $tasktype,
            'image' => [
                'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
                'imagetype' => 'mps', 'partitiontype' => 'all',
            ],
        ],
    ];
}

// Scope A (id 1) holds the client's address and has the automatic set {2, 3}.
// Scope B (id 2) has the explicit list {4}. Scope C (id 3) has an empty set.
$scopes = [
    ['id' => 1, 'network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []],
    ['id' => 2, 'network' => '172.16.3.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => [4]],
    ['id' => 3, 'network' => '172.16.9.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []],
];
$base = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'printTaskNode' => true,
    'extraStorageNodes' => [$node(2), $node(3), $node(4)],
    'scopes' => $scopes,
    'siteNodes' => [1 => '10.0.0.1', 2 => '172.16.2.5', 3 => '172.16.2.6', 4 => '172.16.3.7'],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3, 4]],
    'nodeLoads' => [2 => 0.5, 3 => 0.5, 4 => 0.5],
];

// --- getTasking() ---------------------------------------------------------
$out = pinRender($base + ['host' => pinHost($deploy, null)]);
$t->check(
    'unpinned: a host in scope A deploys from A (node 2)',
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2')
);
$out = pinRender($base + ['host' => pinHost($deploy, 0)]);
$t->check(
    'a pin of 0 is no pin',
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2')
);
$out = pinRender($base + ['host' => pinHost($deploy, 2)]);
$t->check(
    'a host in scope A pinned to scope B deploys from B (node 4)',
    $has($out, 'storage=10.0.0.4:/images/') && $has($out, '#harness-task-node 4')
        && $has($out, '#harness-task-group 1')
);
$out = pinRender(['remoteaddr' => '192.168.9.9'] + $base + ['host' => pinHost($deploy, 2)]);
$t->check(
    'a host in no scope pinned to scope B takes B',
    $has($out, 'storage=10.0.0.4:/images/') && $has($out, '#harness-task-node 4')
);
// Site D (id 4) has no network and names node 4 (#3688).
$siteD = ['scopes' => array_merge($scopes, [
    ['id' => 4, 'network' => '', 'prefix' => 0, 'family' => 'v4', 'storageNodeIDs' => [4]],
])];
foreach (['172.16.2.40', '192.168.9.9', '2001:db8::1'] as $from) {
    $out = pinRender(['remoteaddr' => $from] + $siteD + $base + ['host' => pinHost($deploy, 4)]);
    $t->check(
        "a host at $from pinned to a site with no network takes its node",
        $has($out, 'storage=10.0.0.4:/images/') && $has($out, '#harness-task-node 4')
    );
}
$out = pinRender(['remoteaddr' => '0.0.0.0'] + $siteD + $base + ['host' => pinHost($deploy, null)]);
$t->check(
    'an unpinned host at 0.0.0.0 does not take the site with no network',
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1')
);
$out = pinRender(['remoteaddr' => '192.168.9.9'] + $base + ['host' => pinHost($deploy, null)]);
$t->check(
    'unpinned and in no scope: the group pick (node 1)',
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1')
);
$out = pinRender($base + ['host' => pinHost($deploy, 3)]);
$t->check(
    'a pin to a scope with an empty set takes the group pick, not scope A',
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1')
        && !$has($out, 'storage=10.0.0.2:')
);
$out = pinRender($base + ['host' => pinHost($deploy, 99)]);
$t->check(
    'a pin to an unknown scope id takes the address scope (A)',
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2')
);
$out = pinRender(
    $base + [
        'host' => pinHost($deploy, 2),
        'nodeLoads' => [2 => 0.0, 3 => 0.0, 4 => 0.9],
    ]
);
$t->check(
    'the pinned set wins over a lighter node of the address scope',
    $has($out, 'storage=10.0.0.4:/images/')
);

// A plugin's node from the first hook beats the pin.
$hook = $base + [
    'host' => pinHost($deploy, 2),
    'hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 3]]],
];
$out = pinRender($hook);
$t->check(
    'a node a plugin sets in the first hook beats the pin',
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3')
);

// A capture and a debug boot do not take a site node, pinned or not.
$out = pinRender($base + ['host' => pinHost($capture, 2)]);
$t->check(
    'a pinned host\'s capture keeps the master',
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1')
);
$out = pinRender($base + ['host' => pinHost($debug, 2)]);
$t->check(
    'a pinned host\'s debug boot keeps today\'s node',
    !$has($out, 'storage=10.0.0.4:') && $has($out, '#harness-task-node 1')
);

// --- falseTasking() -------------------------------------------------------
$image = [
    'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
    'imagetype' => 'mps', 'partitiontype' => 'all', 'compress' => '3',
];
$false = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'extraStorageNodes' => [$node(2), $node(3), $node(4)],
    'scopes' => $scopes,
    'siteNodes' => $base['siteNodes'],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3, 4]],
    'nodeLoads' => [2 => 0.5, 3 => 0.5, 4 => 0.5],
    'falseTasking' => $image,
];
// The menu's own entries carry storage= lines too, so read the deploy kernel
// line only: the last `kernel` line of the render.
$deployKernel = function ($out) {
    $last = '';
    foreach (explode("\n", $out) as $line) {
        if (0 === strpos($line, 'kernel ')) {
            $last = $line;
        }
    }
    return $last;
};
$out = pinRender($false + ['host' => ['id' => 1, 'name' => 'testhost', 'siteScopeID' => 2]]);
$t->check(
    'falseTasking: a known host in scope A pinned to B takes B',
    $has($deployKernel($out), 'storage=10.0.0.4:/images/')
);
$out = pinRender($false + ['host' => ['id' => 1, 'name' => 'testhost', 'siteScopeID' => 3]]);
$t->check(
    'falseTasking: a pin to an empty scope takes the group pick',
    $has($deployKernel($out), 'storage=10.0.0.1:/images/')
);
$out = pinRender($false);
$t->check(
    'falseTasking: no known host takes the address scope (node 2)',
    $has($deployKernel($out), 'storage=10.0.0.2:/images/')
);
$out = pinRender($false + ['host' => ['id' => 1, 'name' => 'testhost']]);
$t->check(
    'falseTasking: a known unpinned host takes the address scope (node 2)',
    $has($deployKernel($out), 'storage=10.0.0.2:/images/')
);

// --- multicast: the site child --------------------------------------------
$assoc = [
    'id' => 1, 'taskID' => 1, 'msID' => 5, 'image' => 1,
    'port' => 53000, 'maxwait' => 7, 'storagegroupID' => 1,
];
$mc = [
    'extraStorageNodes' => [$node(2), $node(3), $node(4)],
    'scopes' => $scopes,
    'siteNodes' => $base['siteNodes'],
    'nodeLoads' => [2 => 0.5, 3 => 0.5, 4 => 0.5],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3, 4]],
    'printTaskNode' => true,
    'printSiteChild' => true,
    'settings' => ['FOG_MULTICAST_RENDEZVOUS' => '239.255.1.2'],
    'mcChild' => ['id' => 77, 'port' => 53100],
    'mcastAssoc' => [$assoc],
];
/**
 * Renders a multicast scenario.
 *
 * @param int|null $pin   the host's pin
 * @param array    $extra scenario keys that replace the base ones
 *
 * @return array [kernel variables, task node, childFor calls]
 */
function pinChild($pin, array $extra)
{
    global $mc;
    list($kernel, , $out) = renderParity(
        parityScenario(
            PARITY_MULTICAST,
            ['siteScopeID' => $pin],
            ['imageID' => 1],
            $extra + $mc
        )
    );
    return [
        kernelVars($kernel),
        preg_match('/^#harness-task-node (\S+)$/m', $out, $m) ? $m[1] : '?',
        preg_match('/^#harness-child-calls (.*)$/m', $out, $c) ? json_decode($c[1], true) : null,
    ];
}
list($vars, $recorded, $calls) = pinChild(null, []);
$t->check(
    'multicast, unpinned: the child is on the address scope node (node 2)',
    [[5, 2, 1]] === $calls && '10.0.0.2:/images/' === ($vars['storage'] ?? '')
);
list($vars, $recorded, $calls) = pinChild(2, []);
$t->check(
    'multicast, pinned to B: the child is on node 4 and the client mounts it',
    [[5, 4, 1]] === $calls && '10.0.0.4:/images/' === ($vars['storage'] ?? '')
        && '4' === $recorded && '53100' === ($vars['port'] ?? '')
);
list($vars, $recorded, $calls) = pinChild(3, []);
$t->check(
    'multicast, pinned to an empty scope: no child, the parent stays',
    [] === $calls && '10.0.0.1:/images/' === ($vars['storage'] ?? '')
        && '53000' === ($vars['port'] ?? '')
);
list($vars, $recorded, $calls) = pinChild(
    2,
    ['hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 1]]]]
);
$t->check(
    'multicast: a plugin node from the first hook beats the pin, no child',
    [] === $calls && '10.0.0.1:/images/' === ($vars['storage'] ?? '')
);

// --- service/hostinfo.php -------------------------------------------------
$hostinfo = [
    'extraStorageNodes' => [$node(2), $node(3), $node(4)],
    'scopes' => $scopes,
    'siteNodes' => $base['siteNodes'],
    'nodeLoads' => [2 => 0.5, 3 => 0.5, 4 => 0.5],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3, 4]],
    'printTaskNode' => true,
    'hostinfoTaskNode' => [1, 1],
];
/**
 * The reply's storage field and the node the task records.
 *
 * @param array    $type  the task type
 * @param int|null $pin   the host's pin
 * @param array    $extra scenario keys that replace the base ones
 *
 * @return array [storage, task node]
 */
function pinReply(array $type, $pin, array $extra = [])
{
    global $hostinfo;
    list(, $fields, $out) = renderParity(
        parityScenario($type, ['siteScopeID' => $pin], [], $extra + $hostinfo)
    );
    return [
        (string)($fields['storage'] ?? '(absent)'),
        preg_match('/^#harness-task-node (\S+)$/m', $out, $m) ? $m[1] : '?',
    ];
}
list($storage, $recorded) = pinReply(PARITY_DEPLOY, null);
$t->check(
    'hostinfo, unpinned: the address scope node (node 2)',
    '10.0.0.2:/images/' === $storage && '2' === $recorded
);
list($storage, $recorded) = pinReply(PARITY_DEPLOY, 2);
$t->check(
    'hostinfo, pinned to B: node 4 is mounted and recorded',
    '10.0.0.4:/images/' === $storage && '4' === $recorded
);
list($storage, $recorded) = pinReply(PARITY_DEPLOY, 3);
$t->check(
    'hostinfo, pinned to an empty scope: the fallback node, not A',
    '10.0.0.1:/images/' === $storage && '1' === $recorded
);
list($storage, $recorded) = pinReply(PARITY_CAPTURE, 2);
$t->check(
    'hostinfo, capture: the pin changes nothing',
    '10.0.0.1:/images/dev/' === $storage && '1' === $recorded
);

// --- D3: boot files follow the pin ----------------------------------------
$sbfRenderer = __DIR__ . '/lib/bootmenu-sbf-render.php';
$ipxe = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';
$uboot = dirname(__DIR__) . '/packages/web/src/Boot/UbootBootMenu.php';
/**
 * Renders a scenario with the fixed-answer SiteBootFiles and returns the
 * selector's calls.
 *
 * @param array  $scenario  the scenario
 * @param string $classFile the menu class file
 *
 * @return array[] one entry per pick() call
 */
function pinSbfCalls(array $scenario, $classFile)
{
    global $sbfRenderer;
    $log = tempnam(sys_get_temp_dir(), 'pinsbf');
    $scenario['sbfLog'] = $log;
    $proc = proc_open(
        [PHP_BINARY, $sbfRenderer, json_encode($scenario), $classFile],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (is_resource($proc)) {
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    $calls = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $calls[] = json_decode($line, true);
    }
    unlink($log);
    return $calls;
}
$sbfTask = [
    'id' => 1,
    'typeID' => 1,
    'tasktype' => $deploy,
    'image' => [
        'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
        'imagetype' => 'mps', 'partitiontype' => 'all',
    ],
];
foreach (['iPXE' => $ipxe, 'U-Boot' => $uboot] as $name => $file) {
    $scenario = [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'remoteaddr' => '172.30.0.9',
        'host' => ['id' => 1, 'name' => 'testhost', 'siteScopeID' => 2, 'task' => $sbfTask],
    ];
    $calls = pinSbfCalls($scenario + ['sbfLogHost' => true], $file);
    $t->check(
        "$name: the boot files selector gets the pinned host",
        1 === count($calls) && 2 === ($calls[0]['hostScope'] ?? null)
            && '172.30.0.9' === $calls[0]['ip']
    );
    $unpinned = ['host' => ['siteScopeID' => 0] + $scenario['host']] + $scenario;
    $calls = pinSbfCalls($unpinned + ['sbfLogHost' => true], $file);
    $t->check(
        "$name: an unpinned known host reaches the selector with no pin",
        1 === count($calls) && 0 === ($calls[0]['hostScope'] ?? null)
    );
}

// SiteBootFiles::pick() itself: the host reaches the scope and node seams, and
// a pinned host's scope switch decides.
/**
 * A host that answers get() from an array, with no database.
 */
class PinBootHost extends Host
{
    private $_row;

    public function __construct(array $row)
    {
        $this->_row = $row;
    }

    public function get($key = '')
    {
        return $this->_row[$key] ?? '';
    }

    public function isValid()
    {
        return !empty($this->_row['id']);
    }
}
$bootHost = new PinBootHost(['id' => 3, 'siteScopeID' => 2]);
/**
 * Records the host each seam call received, in order.
 */
class PinSeamLog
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
$scopeSeen = new PinSeamLog();
$nodesSeen = new PinSeamLog();
$io = [
    'scope' => function (string $ip, $Host = null) use ($scopeSeen) {
        $scopeSeen->add($Host);
        return ['id' => $Host ? (int)$Host->get('siteScopeID') : 1, 'bootFiles' => $Host ? 0 : 1];
    },
    'siteNodes' => function (string $ip, $Host = null) use ($nodesSeen) {
        $nodesSeen->add($Host);
        return [];
    },
    'log' => function (string $line): void {
    },
];
$t->check(
    'SiteBootFiles::pick: the scope seam gets the host, and its switch (off) decides',
    null === SiteBootFiles::pick('172.30.0.9', 'http', ['bzImage', 'init.xz'], $io, $bootHost)
        && [$bootHost] === $scopeSeen->all() && [] === $nodesSeen->all()
);
$scopeSeen->reset();
$t->check(
    'SiteBootFiles::pick: with no host the old seam call, the address scope (on)',
    null === SiteBootFiles::pick('172.30.0.9', 'http', ['bzImage', 'init.xz'], $io)
        && [null] === $scopeSeen->all() && [null] === $nodesSeen->all()
);
$nodesSeen->reset();
$on = ['scope' => function (string $ip, $Host = null) {
    return ['id' => 2, 'bootFiles' => 1];
}] + $io;
SiteBootFiles::pick('172.30.0.9', 'http', ['bzImage', 'init.xz'], $on, $bootHost);
$t->check(
    'SiteBootFiles::pick: with the switch on, the nodes seam gets the host',
    [$bootHost] === $nodesSeen->all()
);
$old = ['scope' => function (string $ip): array {
    return ['id' => 1, 'bootFiles' => 0];
}] + $io;
$t->check(
    'SiteBootFiles::pick: an older fn($ip) seam still works with a host',
    null === SiteBootFiles::pick('172.30.0.9', 'http', ['bzImage', 'init.xz'], $old, $bootHost)
);

// --- WinPE media from site nodes follows the pin too (#2914 + #2959) ------
$scopeSeen->reset();
$nodesSeen->reset();
$t->check(
    'SiteBootFiles::pickWinpe: the scope seam gets the host, and its switch (off) decides',
    null === SiteBootFiles::pickWinpe('172.30.0.9', 'http', 5, $io, $bootHost)
        && [$bootHost] === $scopeSeen->all() && [] === $nodesSeen->all()
);
SiteBootFiles::pickWinpe('172.30.0.9', 'http', 5, $on, $bootHost);
$t->check(
    'SiteBootFiles::pickWinpe: with the switch on, the nodes seam gets the host',
    [$bootHost] === $nodesSeen->all()
);
$winpeCall = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php');
$t->check(
    'IpxeBootMenu passes the host to pickWinpe, and its seams use the host-aware rule',
    1 === preg_match('/\$this->_winpeIo,\s*self::\$Host\s*\)/', $winpeCall)
        && false !== strpos($winpeCall, 'NetworkScopes::scopeForHost(')
        && false !== strpos($winpeCall, 'NetworkScopes::siteNodesForHost($Host, $ip)')
);

// --- D3: the firmware cache node follows the pin --------------------------
FogTestHarness::fakeDb();
$fwTask = new class (TaskType::FIRMWARE_UPDATE) {
    private $_type;

    public function __construct($type)
    {
        $this->_type = $type;
    }

    public function get($key = '')
    {
        return ['typeID' => $this->_type, 'firmwareFirst' => '0'][$key] ?? '';
    }
};
$fwNodes = [
    1 => fwNodeStub(['ip' => '10.0.0.5']),
    2 => fwNodeStub(['ip' => '10.0.0.6']),
];
$fwSeen = new PinSeamLog();
$fwIo = [
    'switch' => function () {
        return '1';
    },
    // Like the default seam: a valid host picks its pinned scope's node.
    'nodes' => function ($ip, $Host = null) use ($fwNodes, $fwSeen) {
        $fwSeen->add($Host);
        return null !== $Host ? [2 => $fwNodes[2]] : [1 => $fwNodes[1]];
    },
    'url' => 'fwNodeUrl',
    'isLocal' => function ($host) {
        return false;
    },
];
$fwHost = new PinBootHost(['id' => 3, 'siteScopeID' => 2]);
$t->check(
    'firmware: a known host reaches the nodes seam and its node is offered',
    'https://10.0.0.6/fog/service/firmware-cache.php'
        === FirmwareCache::hostinfoFields($fwTask, '10.1.1.9', $fwIo, $fwHost)['fwcacheurl']
        && [$fwHost] === $fwSeen->all()
);
$fwSeen->reset();
$t->check(
    'firmware: with no host the address node is offered',
    'https://10.0.0.5/fog/service/firmware-cache.php'
        === FirmwareCache::hostinfoFields($fwTask, '10.1.1.9', $fwIo)['fwcacheurl']
        && [null] === $fwSeen->all()
);
$t->check(
    'firmware: an older fn($ip) nodes seam still works with a host',
    'https://10.0.0.5/fog/service/firmware-cache.php'
        === FirmwareCache::hostinfoFields(
            $fwTask,
            '10.1.1.9',
            ['nodes' => function ($ip) use ($fwNodes) {
                return [1 => $fwNodes[1]];
            }] + $fwIo,
            $fwHost
        )['fwcacheurl']
);

// The hostinfo reply, through the default seams: node 4 is B's, node 2 is A's.
$pin = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=';
$tls = ['serveHttps' => 1, 'tlsPin' => $pin, 'webroot' => '/fog'];
$fw = [
    'settings' => [
        'FOG_FIRMWARE_APPROVAL' => 'required',
        'FOG_FIRMWARECACHE_NODES' => '1',
        'FOG_FIRMWARECACHE_OFFLINE' => '0',
    ],
    'extraStorageNodes' => [$node(2) + $tls, $node(3) + $tls, $node(4) + $tls],
    'scopes' => $scopes,
    'siteNodes' => $base['siteNodes'],
    'remoteaddr' => '172.16.2.40',
];
$fwType = [
    'id' => TaskType::FIRMWARE_UPDATE, 'imaging' => false, 'initneeded' => true,
    'kernelArgs' => '',
];
list(, $fields) = renderParity(parityScenario($fwType, ['siteScopeID' => null], [], $fw));
$t->check(
    'hostinfo firmware, unpinned: the address scope node (node 2)',
    'https://10.0.0.2/fog/service/firmware-cache.php' === ($fields['fwcacheurl'] ?? null)
);
list(, $fields) = renderParity(parityScenario($fwType, ['siteScopeID' => 2], [], $fw));
$t->check(
    'hostinfo firmware, pinned to B: the node of scope B (node 4)',
    'https://10.0.0.4/fog/service/firmware-cache.php' === ($fields['fwcacheurl'] ?? null)
);
list(, $fields) = renderParity(parityScenario($fwType, ['siteScopeID' => 3], [], $fw));
$t->check(
    'hostinfo firmware, pinned to an empty scope: no node is offered',
    '' === ($fields['fwcacheurl'] ?? null)
);

$t->finish();
