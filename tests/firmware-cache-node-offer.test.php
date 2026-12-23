<?php
/**
 * FirmwareCache::hostinfoFields(): the storage node a host may take firmware
 * CAB files from (#2874, slice 5c).
 *
 * THE RISK. FOS flashes the CAB bytes it downloads. The node is a new source
 * of those bytes. FOS checks each CAB against the SHA-256 in metadata that
 * only the FOG server sends, so a wrong node costs availability. This still
 * must hold: the offer is empty unless the task is a firmware task, the
 * switch is on, and a node is enabled, is not this machine, serves HTTPS and
 * has a valid pin. The pin and the URL must be the node's own.
 *
 * Most checks run on the seams `switch`, `nodes`, `url` and `isLocal`. The
 * last group leaves the production `url` default (ContentToken::serviceUrl)
 * in place. The `nodes` default needs the network scope tables and a node
 * record, and hostinfoFields() passes no seams to it, so it has no check
 * here: tests/software-cache-node-offer.test.php drives
 * NetworkScopes::siteNodesFor() on its own seams. It needs no database.
 *
 *  - who asks: a plain deploy, a capture and an inventory task get nothing;
 *    a Firmware Update task, a firmware-first deploy and a dbx task get the
 *    node;
 *  - two nodes at once: the lowest id wins, whatever the order of the list;
 *    a local node and a remote node give the remote one; a lower id that
 *    does not serve HTTPS gives way to a higher one that does;
 *  - errors: a nodes seam that throws gives nothing; a missing or 0 switch
 *    gives nothing;
 *  - edges: an empty address, a disabled node, an empty, a 44-character and
 *    a no-`=` pin, and an address with no node give nothing; the URL shape
 *    for IPv4 and IPv6; the pin is the node's own.
 *
 * SHARED FIXTURE NOTE. The fos repository pins the same two URLs in
 * tests/checks/firmware-update.sh. Keep them equal.
 *
 * Usage: php tests/firmware-cache-node-offer.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/firmware-node-fixture.php';

use FOG\Items\TaskType;
use FOG\Net\FirmwareCache;

FogTestHarness::boot('firmware-cache-node-offer');
FogTestHarness::fakeDb();
$t = new FogChecks();

const FWN_URL4 = 'https://10.0.0.5/fog/service/firmware-cache.php';
const FWN_URL6 = 'https://[fd00::5]/fog/service/firmware-cache.php';
const FWN_PIN = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=';
const FWN_PIN2 = 'ZyXwVuTsRqPoNmLkJiHgFeDcBa9876543210+/ZyXwv=';

// A task with the two fields the predicate reads.
$taskOf = function ($type, $flag = '0') {
    return new class($type, $flag) {
        private $_type;
        private $_flag;

        public function __construct($type, $flag)
        {
            $this->_type = $type;
            $this->_flag = $flag;
        }

        public function get($key = '')
        {
            $values = ['typeID' => $this->_type, 'firmwareFirst' => $this->_flag];
            return $values[$key] ?? '';
        }
    };
};
// A node with the fields the offer reads.
// (The node stub and the URL builder are shared with the render harness.)
$nodeOf = function (array $fields = []) {
    return fwNodeStub($fields);
};
// The seams. `url` is the contract's shape, built without the helper of the
// node cache slice.
$urlOf = function (string $ip, string $webroot) {
    return fwNodeUrl($ip, $webroot);
};
$io = function (array $nodes, array $more = []) use ($urlOf) {
    return $more + [
        'switch' => function () {
            return '1';
        },
        'nodes' => function ($ip) use ($nodes) {
            return $nodes;
        },
        'url' => $urlOf,
        'isLocal' => function ($host) {
            return false;
        },
    ];
};
$none = ['fwcacheurl' => '', 'fwcachepin' => ''];
$FW = TaskType::FIRMWARE_UPDATE;
$DBX = TaskType::DBX_UPDATE;
$offer = $nodeOf();
$want = ['fwcacheurl' => FWN_URL4, 'fwcachepin' => FWN_PIN];

// Who asks.
foreach ([
    'a plain deploy' => $taskOf(1, '0'),
    'a capture' => $taskOf(2),
    'a Hardware Inventory task' => $taskOf(10),
    'a Firmware Inventory task' => $taskOf(29),
    'a flag on a capture' => $taskOf(2, '1'),
    'no task' => null,
] as $what => $task) {
    $t->check(
        "$what gets no node",
        $none === FirmwareCache::hostinfoFields($task, '10.1.1.9', $io([1 => $offer]))
    );
}
foreach ([
    'a Firmware Update task' => $taskOf($FW),
    'a firmware-first deploy' => $taskOf(1, '1'),
    'a dbx Update task' => $taskOf($DBX),
] as $what => $task) {
    $t->check(
        "$what gets the node",
        $want === FirmwareCache::hostinfoFields($task, '10.1.1.9', $io([1 => $offer]))
    );
}
$t->check(
    'isCacheTask is the same rule: firmware, firmware-first and dbx only',
    FirmwareCache::isCacheTask($taskOf($FW))
    && FirmwareCache::isCacheTask($taskOf(1, '1'))
    && FirmwareCache::isCacheTask($taskOf($DBX))
    && !FirmwareCache::isCacheTask($taskOf(1, '0'))
    && !FirmwareCache::isCacheTask(null)
);

// The switch.
foreach (['' => 'empty', '0' => '0', 'yes' => 'yes', '2' => '2'] as $value => $what) {
    $t->check(
        "the switch $what gives no node",
        $none === FirmwareCache::hostinfoFields(
            $taskOf($FW),
            '10.1.1.9',
            $io([1 => $offer], ['switch' => function () use ($value) {
                return (string)$value;
            }])
        )
    );
}
// The default switch reads the setting by its name.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [FirmwareCache::NODE_SETTING => ['value' => '1']]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$noSwitch = $io([1 => $offer]);
unset($noSwitch['switch']);
$t->check(
    'the default switch reads FOG_FIRMWARECACHE_NODES',
    $want === FirmwareCache::hostinfoFields($taskOf($FW), '10.1.1.9', $noSwitch)
);
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [
        FirmwareCache::NODE_SETTING => ['value' => '1'],
        FirmwareCache::OFFLINE_SETTING => ['value' => '1'],
    ]
);
$t->check(
    'offline mode does not offer a remote storage node to FOS',
    $none === FirmwareCache::hostinfoFields($taskOf($FW), '10.1.1.9', $noSwitch)
);
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [FirmwareCache::NODE_SETTING => ['value' => '0']]
);
$t->check(
    'the default switch at 0 gives no node',
    $none === FirmwareCache::hostinfoFields($taskOf($FW), '10.1.1.9', $noSwitch)
);

// Two nodes at once.
$low = $nodeOf(['ip' => '10.0.0.5']);
$high = $nodeOf(['ip' => '10.0.0.6', 'tlsPin' => FWN_PIN2]);
$got = FirmwareCache::hostinfoFields($taskOf($FW), '10.1.1.9', $io([7 => $high, 3 => $low]));
$t->check(
    'two eligible nodes give the lowest id, whatever the list order',
    FWN_URL4 === $got['fwcacheurl'] && FWN_PIN === $got['fwcachepin']
);
$got = FirmwareCache::hostinfoFields(
    $taskOf($FW),
    '10.1.1.9',
    $io([3 => $low, 7 => $high])
);
$t->check(
    'the answer is stable for the same list',
    FWN_URL4 === $got['fwcacheurl'] && FWN_PIN === $got['fwcachepin']
);
$got = FirmwareCache::hostinfoFields(
    $taskOf($FW),
    '10.1.1.9',
    $io([3 => $low, 7 => $high], ['isLocal' => function ($host) {
        return '10.0.0.5' === $host;
    }])
);
$t->check(
    'a local node and a remote node give the remote one',
    'https://10.0.0.6/fog/service/firmware-cache.php' === $got['fwcacheurl']
    && FWN_PIN2 === $got['fwcachepin']
);
$got = FirmwareCache::hostinfoFields(
    $taskOf($FW),
    '10.1.1.9',
    $io([3 => $nodeOf(['serveHttps' => '0']), 7 => $high])
);
$t->check(
    'a lower id without serveHttps gives way to a higher one with it',
    'https://10.0.0.6/fog/service/firmware-cache.php' === $got['fwcacheurl']
    && FWN_PIN2 === $got['fwcachepin']
);
$got = FirmwareCache::hostinfoFields(
    $taskOf($FW),
    '10.1.1.9',
    $io([3 => $nodeOf(['isEnabled' => '0']), 7 => $high])
);
$t->check(
    'a lower id that is disabled gives way to a higher one',
    'https://10.0.0.6/fog/service/firmware-cache.php' === $got['fwcacheurl']
);

// Errors.
$t->check(
    'a nodes seam that throws gives no node',
    $none === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([], ['nodes' => function ($ip) {
            throw new \RuntimeException('db down');
        }])
    )
);
$t->check(
    'a switch seam that throws gives no node',
    $none === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $offer], ['switch' => function () {
            throw new \RuntimeException('no row');
        }])
    )
);

// Edges.
$t->check(
    'an empty address gives no node',
    $none === FirmwareCache::hostinfoFields($taskOf($FW), '', $io([1 => $offer]))
);
$t->check(
    'an address with no site node gives no node',
    $none === FirmwareCache::hostinfoFields($taskOf($FW), '10.1.1.9', $io([]))
);
$t->check(
    'a disabled node gives no node',
    $none === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $nodeOf(['isEnabled' => '0'])])
    )
);
$t->check(
    'a node with serveHttps 0 gives no node',
    $none === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $nodeOf(['serveHttps' => '0'])])
    )
);
$t->check(
    'a node with no address gives no node',
    $none === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $nodeOf(['ip' => ''])])
    )
);
$t->check(
    'a node that is this machine gives no node',
    $none === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $offer], ['isLocal' => function ($host) {
            return true;
        }])
    )
);
foreach ([
    'an empty pin' => '',
    'a 44-character pin' => substr(FWN_PIN, 0, 43) . 'A=',
    'a pin with no equals sign' => substr(FWN_PIN, 0, 43) . 'A',
    'a pin with a space' => substr(FWN_PIN, 0, 20) . ' ' . substr(FWN_PIN, 21),
] as $what => $pin) {
    $t->check(
        "$what gives no node",
        $none === FirmwareCache::hostinfoFields(
            $taskOf($FW),
            '10.1.1.9',
            $io([1 => $nodeOf(['tlsPin' => $pin])])
        )
    );
}
$t->check(
    'the pin is the node pin, not the other node pin',
    FWN_PIN2 === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $nodeOf(['tlsPin' => FWN_PIN2])])
    )['fwcachepin']
);
$t->check(
    'an IPv6 node address gives the bracketed URL',
    FWN_URL6 === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $nodeOf(['ip' => 'fd00::5'])])
    )['fwcacheurl']
);
$t->check(
    'the node webroot is in the URL',
    'https://10.0.0.5/imaging/service/firmware-cache.php' === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $nodeOf(['webroot' => '/imaging/'])])
    )['fwcacheurl']
);
// A URL that FOS refuses turns the node off with no error, so the offer
// skips such a node and takes the next eligible one.
$good = $nodeOf(['ip' => '10.0.0.6', 'tlsPin' => FWN_PIN2]);
foreach ([
    'a web root with a space' => ['webroot' => 'my fog'],
    'a web root with an empty segment' => ['webroot' => 'a//b'],
    'a web root with a percent escape' => ['webroot' => 'fog%20x'],
    'a web root with a dot segment' => ['webroot' => './fog'],
    'a web root with a dot-dot segment' => ['webroot' => 'a/../fog'],
    'a host name with an underscore' => ['ip' => 'my_node.example'],
    'an IPv6 zone' => ['ip' => 'fe80::1%eth0'],
] as $what => $fields) {
    $bad = $nodeOf($fields);
    $t->check(
        "$what gives no node",
        $none === FirmwareCache::hostinfoFields($taskOf($FW), '10.1.1.9', $io([1 => $bad]))
    );
    $got = FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([3 => $bad, 7 => $good])
    );
    $t->check(
        "$what on a lower id gives the higher node",
        'https://10.0.0.6/fog/service/firmware-cache.php' === $got['fwcacheurl']
        && FWN_PIN2 === $got['fwcachepin']
    );
}
$t->check(
    'a host name with a hyphen and dots, and a nested web root, are accepted',
    'https://node-1.example.org/a/b/service/firmware-cache.php' === FirmwareCache::hostinfoFields(
        $taskOf($FW),
        '10.1.1.9',
        $io([1 => $nodeOf(['ip' => 'node-1.example.org', 'webroot' => 'a/b'])])
    )['fwcacheurl']
);
$t->check(
    'the answer always holds both names',
    ['fwcacheurl', 'fwcachepin'] === array_keys(
        FirmwareCache::hostinfoFields($taskOf(1), '', $io([]))
    )
);
// The production `url` default (ContentToken::serviceUrl), with
// FOG_WEB_ROOT from the settings cache. Every result must also pass the
// rule FOS applies (FirmwareCache::NODE_URL).
$webrootIs = function (string $value) {
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        ['FOG_WEB_ROOT' => ['value' => $value]]
    );
};
$realUrl = function (array $fields, string $root) use ($io, $taskOf, $FW, $nodeOf, $webrootIs) {
    $webrootIs($root);
    $seams = $io([1 => $nodeOf($fields)]);
    unset($seams['url']);
    return FirmwareCache::hostinfoFields($taskOf($FW), '10.1.1.9', $seams)['fwcacheurl'];
};
$got = $realUrl(['webroot' => ''], 'imaging');
$t->check(
    'an empty node web root takes FOG_WEB_ROOT',
    'https://10.0.0.5/imaging/service/firmware-cache.php' === $got
    && 1 === preg_match(FirmwareCache::NODE_URL, $got)
);
$got = $realUrl(['webroot' => ''], '');
$t->check(
    'an empty node web root and an empty FOG_WEB_ROOT give fog',
    FWN_URL4 === $got && 1 === preg_match(FirmwareCache::NODE_URL, $got)
);
$got = $realUrl(['webroot' => '/node-root/'], 'imaging');
$t->check(
    'a node web root wins over FOG_WEB_ROOT',
    'https://10.0.0.5/node-root/service/firmware-cache.php' === $got
);
$got = $realUrl(['ip' => 'fd00::5'], 'imaging');
$t->check(
    'an IPv6 node address is in brackets and passes the FOS rule',
    FWN_URL6 === $got && 1 === preg_match(FirmwareCache::NODE_URL, $got)
);
$got = $realUrl(['ip' => ' fd00::5 '], 'imaging');
$t->check(
    'a padded node address is trimmed (FOGBase::urlHost), not refused',
    FWN_URL6 === $got
);

$t->finish();
