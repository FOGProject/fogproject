<?php
/**
 * The network discovery report: the parser, the refusal rules, the host tab
 * feed, and the schema step that seeds the task type (#2480).
 *
 * THE RISK. service/netdiscovery.php has no credential: FOS cannot present
 * one. What stops a stranger replacing a host's switch rows is
 * HostNetworkNeighbor::refusal() (a checked-in Network Discovery task on the
 * host the MAC names), and what stops a hostile body storing junk is
 * HostNetworkNeighbor::parse(). Both are static and need no database, so
 * this test drives the real code. The switch sends the LLDP text, so the
 * host tab must show it as text.
 *
 * WHAT THIS PINS:
 *   - parse(): the issue's example, invalid JSON and an Interfaces value
 *     that is not a list (null, so nothing changes), an empty list (empty
 *     array, so the rows clear), an interface with no Name or no Mac
 *     skipped, an interface with no neighbor as one row with empty switch
 *     fields, missing and null keys, the number rules, the Autoneg flag,
 *     column truncation, control characters stripped, and the interface
 *     and neighbor caps.
 *   - refusal(): an unknown host, no task, the wrong task type (Firmware
 *     Inventory, Firmware Update, deploy), a task that has not checked in,
 *     an oversize body, a body with no Interfaces list, and the accepted
 *     case with the host id the server resolved.
 *   - the labels: speed in Mbps, and the four VLAN cases.
 *   - getNetworkDiscovery(), run for real against a fake database: only the
 *     loaded host's rows, "No LLDP heard" for an interface with no
 *     neighbor, the speed and VLAN text, and a SysName passed through as
 *     data for the grid to escape.
 *   - the schema step seeds task type 31 (mode=netdiscovery) and the
 *     table, the manifest agrees, the service answers `##` from one
 *     shutdown function and checks MAX_RAW before it decodes, and the grid
 *     escapes every column.
 *
 * Usage: php tests/netdiscovery-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\HostNetworkNeighbor;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Pages\HostManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

/**
 * Answers the hostNetworkNeighbor statements getNetworkDiscovery() sends,
 * filtered by the host id the statement carries.
 */
class NetDiscoveryFakePdo extends FogFakePdo
{
    /** @var array hostNetworkNeighbor rows, keyed by column name */
    public $rows = [];
    /** @var array hostNetworkConnection rows, keyed by column name */
    public $history = [];

    public function prepare($sql)
    {
        $this->log[] = $sql;
        $isHistory = false !== strpos($sql, '`hostNetworkConnection`');
        if (!$isHistory && false === strpos($sql, '`hostNetworkNeighbor`')) {
            return parent::prepare($sql);
        }
        $rows = $isHistory ? $this->history : $this->rows;
        $hostColumn = $isHistory ? 'hncHostID' : 'hnnHostID';
        if (preg_match('/`' . $hostColumn . '` = (\d+)/', $sql, $m)) {
            $rows = array_filter(
                $rows,
                function ($r) use ($m, $hostColumn) {
                    return (int)$r[$hostColumn] === (int)$m[1];
                }
            );
        }
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            return new FogFakeStatement(
                [[0 => count($rows), 'cnt' => count($rows)]]
            );
        }
        return new FogFakeStatement(array_values($rows));
    }
}

/**
 * Serves php://input from a string, so the feed reads a DataTables body.
 */
class NetDiscoveryInputWrapper
{
    public static $body = '';
    public $context;
    private $_fp;
    private $_pos = 0;
    private $_fixed = false;

    public function stream_open($path, $mode, $options, &$opened)
    {
        if ('php://input' === $path) {
            $this->_fixed = true;
            return true;
        }
        stream_wrapper_restore('php');
        $this->_fp = fopen($path, $mode);
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', __CLASS__);
        return false !== $this->_fp;
    }

    public function stream_read($count)
    {
        if ($this->_fixed) {
            $chunk = substr(self::$body, $this->_pos, $count);
            $this->_pos += strlen($chunk);
            return $chunk;
        }
        return fread($this->_fp, $count);
    }

    public function stream_eof()
    {
        return $this->_fixed
            ? $this->_pos >= strlen(self::$body)
            : feof($this->_fp);
    }

    public function stream_stat()
    {
        return [];
    }
}

/**
 * The hostNetworkNeighbor rows the feed test runs against.
 *
 * @return array
 */
function netDiscoveryFixture()
{
    $row = function ($id, $host, array $over = []) {
        return array_merge(
            [
                'hnnID' => $id,
                'hnnHostID' => $host,
                'hnnInterface' => 'eth0',
                'hnnMAC' => '52:54:00:24:77:01',
                'hnnSpeed' => '1000',
                'hnnDuplex' => 'full',
                'hnnProtocol' => 'LLDP',
                'hnnChassisID' => '00:11:22:33:44:55',
                'hnnSysName' => 'SW-C0936',
                'hnnMgmtIP' => '10.0.30.2',
                'hnnPortID' => 'Gi1/0/1',
                'hnnPortDescr' => 'C0936-01',
                'hnnPVID' => '30',
                'hnnVLANs' => '30,40',
                'hnnAutoneg' => '1',
                'hnnDate' => '2026-12-05 10:00:00',
            ],
            $over
        );
    };
    $none = [
        'hnnProtocol' => '',
        'hnnChassisID' => '',
        'hnnSysName' => '',
        'hnnMgmtIP' => '',
        'hnnPortID' => '',
        'hnnPortDescr' => '',
        'hnnPVID' => null,
        'hnnVLANs' => '',
        'hnnAutoneg' => null,
    ];
    return [
        // The issue's example.
        $row(1, 12),
        // An interface that heard no LLDP, with no speed.
        $row(2, 12, array_merge($none, [
            'hnnInterface' => 'eth1',
            'hnnMAC' => '52:54:00:24:77:02',
            'hnnSpeed' => null,
            'hnnDuplex' => '',
        ])),
        // A neighbor with a PVID and no VLAN list, and a hostile name.
        $row(3, 12, [
            'hnnInterface' => 'eth2',
            'hnnSysName' => '<script>alert(1)</script>',
            'hnnVLANs' => '',
        ]),
        // A neighbor with a VLAN list and no PVID, auto-negotiation off.
        $row(4, 12, [
            'hnnInterface' => 'eth3',
            'hnnPVID' => null,
            'hnnAutoneg' => '0',
        ]),
        // A neighbor with neither, that sent only a chassis id.
        $row(5, 12, array_merge($none, [
            'hnnInterface' => 'eth4',
            'hnnChassisID' => 'aa:bb:cc:00:00:01',
        ])),
        // Another host's row, which host 12's tab must never show.
        $row(6, 13, ['hnnSysName' => 'OTHER HOST SWITCH']),
        // A neighbor that sent only Autoneg: heard, with no name and no
        // chassis id.
        $row(7, 12, array_merge($none, [
            'hnnInterface' => 'eth5',
            'hnnAutoneg' => '0',
        ])),
    ];
}

/**
 * Connection history rows for getNetworkConnectionHistory(), keyed by
 * column name: host 12's, and one of host 13.
 *
 * @return array
 */
function netHistoryFixture()
{
    $row = function ($id, $host, array $over = []) {
        return array_merge(
            [
                'hncID' => $id,
                'hncHostID' => $host,
                'hncInterface' => 'eth0',
                'hncMAC' => '52:54:00:24:77:01',
                'hncHeard' => '1',
                'hncChassisID' => '00:11:22:33:44:55',
                'hncSysName' => 'SW-C0936',
                'hncPortID' => 'Gi1/0/1',
                'hncPortDescr' => '',
                'hncPVID' => '30',
                'hncVLANs' => '',
                'hncSpeed' => '1000',
                'hncFirstSeen' => '2026-12-01 09:00:00',
                'hncLastSeen' => '2026-12-02 09:00:00',
            ],
            $over
        );
    };
    $blank = ['hncChassisID' => '', 'hncSysName' => '', 'hncPortID' => ''];
    return [
        $row(1, 12),
        // No LLDP heard.
        $row(2, 12, array_merge($blank, ['hncHeard' => '0'])),
        // Heard, with only a chassis id.
        $row(3, 12, ['hncSysName' => '', 'hncChassisID' => 'aa:bb:cc:00:00:01']),
        // Heard, with no name and no chassis id.
        $row(4, 12, $blank),
        $row(5, 13, ['hncSysName' => 'OTHER HOST SWITCH']),
    ];
}

// ---------------------------------------------------------------------------
// Child mode: run getNetworkDiscovery() for one host and print its JSON.
// ---------------------------------------------------------------------------
// 'history' runs getNetworkConnectionHistory() the same way.
if (in_array($argv[1] ?? '', ['child', 'history'], true)) {
    FogTestHarness::boot('netdiscovery-child');
    $db = FogTestHarness::fakeDb();
    $pdo = new NetDiscoveryFakePdo();
    $pdo->rows = netDiscoveryFixture();
    $pdo->history = netHistoryFixture();
    $db->pdo = $pdo;
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'NetDiscoveryInputWrapper');
    NetDiscoveryInputWrapper::$body = (string)($argv[3] ?? '');

    $page = new HostManagement();
    $host = new class((int)$argv[2]) {
        private $_id;

        public function __construct($id)
        {
            $this->_id = $id;
        }

        public function get($key)
        {
            return 'id' === $key ? $this->_id : null;
        }
    };
    $ref = new \ReflectionObject($page);
    while ($ref && !$ref->hasProperty('obj')) {
        $ref = $ref->getParentClass();
    }
    $prop = $ref->getProperty('obj');
    $prop->setAccessible(true);
    $prop->setValue($page, $host);
    // The endpoint ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    if ('history' === $argv[1]) {
        $page->getNetworkConnectionHistory();
    } else {
        $page->getNetworkDiscovery();
    }
    FogTestHarness::verdict(0);
}

FogTestHarness::boot('netdiscovery-endpoint');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$json = function (array $interfaces) {
    return json_encode(['Interfaces' => $interfaces]);
};
$neighbor = [
    'Protocol' => 'LLDP',
    'ChassisId' => '00:11:22:33:44:55',
    'SysName' => 'SW-C0936',
    'MgmtIp' => '10.0.30.2',
    'PortId' => 'Gi1/0/1',
    'PortDescr' => 'C0936-01',
    'Pvid' => 30,
    'Vlans' => '30,40',
    'Autoneg' => true,
];
$nic = [
    'Name' => 'eth0',
    'Mac' => '52:54:00:24:77:01',
    'SpeedMbps' => 1000,
    'Duplex' => 'full',
    'Neighbors' => [$neighbor],
];
// The empty switch fields of an interface that heard no LLDP.
$none = [
    'protocol' => '',
    'chassisID' => '',
    'sysName' => '',
    'mgmtIP' => '',
    'portID' => '',
    'portDescr' => '',
    'pvid' => null,
    'vlans' => '',
    'autoneg' => null,
];

// ---------------------------------------------------------------------------
// 1. parse()
// ---------------------------------------------------------------------------
// Read by reflection, so the check compares a value and not two literals.
$cap = function ($name) {
    return (new \ReflectionClassConstant(HostNetworkNeighbor::class, $name))->getValue();
};
$t->check(
    'the caps are the issue values: 256 KiB body, 64 interfaces, 8 neighbors',
    262144 === $cap('MAX_BODY')
        && 64 === $cap('MAX_INTERFACES')
        && 8 === $cap('MAX_NEIGHBORS')
);
// The example in the issue, byte for byte.
$example = '{"Interfaces":[{"Name":"eth0","Mac":"52:54:00:24:77:01",'
    . '"SpeedMbps":1000,"Duplex":"full","Neighbors":[{"Protocol":"LLDP",'
    . '"ChassisId":"00:11:22:33:44:55","SysName":"SW-C0936",'
    . '"MgmtIp":"10.0.30.2","PortId":"Gi1/0/1","PortDescr":"C0936-01",'
    . '"Pvid":30,"Vlans":"30,40","Autoneg":true}]}]}';
$rows = HostNetworkNeighbor::parse($example);
$t->check(
    'parse reads the example: one row with every field',
    [[
        'interface' => 'eth0',
        'mac' => '52:54:00:24:77:01',
        'speed' => 1000,
        'duplex' => 'full',
        'protocol' => 'LLDP',
        'chassisID' => '00:11:22:33:44:55',
        'sysName' => 'SW-C0936',
        'mgmtIP' => '10.0.30.2',
        'portID' => 'Gi1/0/1',
        'portDescr' => 'C0936-01',
        'pvid' => 30,
        'vlans' => '30,40',
        'autoneg' => 1,
    ]] === $rows
);
$t->check('parse returns null for invalid JSON', null === HostNetworkNeighbor::parse('{nope'));
$t->check('parse returns null for text that is not an object', null === HostNetworkNeighbor::parse('"x"'));
$t->check('parse returns null with no Interfaces', null === HostNetworkNeighbor::parse('{"Other":[]}'));
$t->check('parse returns null when Interfaces is null', null === HostNetworkNeighbor::parse('{"Interfaces":null}'));
$t->check('parse returns null when Interfaces is a string', null === HostNetworkNeighbor::parse('{"Interfaces":"x"}'));
$t->check(
    'parse returns null when Interfaces is an object, not a list',
    null === HostNetworkNeighbor::parse('{"Interfaces":{"a":' . json_encode($nic) . '}}')
);
$t->check(
    'parse returns null when Interfaces is an empty object, which is not a list either',
    null === HostNetworkNeighbor::parse('{"Interfaces":{}}')
);
// Keyed "0", an object reads like a list once decoded to a PHP array, so
// this JSON is written by hand: json_encode() would write a list.
$t->check(
    'parse returns null when Interfaces is an object keyed "0"',
    null === HostNetworkNeighbor::parse('{"Interfaces":{"0":' . json_encode($nic) . '}}')
);
$t->check(
    'parse returns null for a key that starts with NUL, which cannot be decoded as an object property',
    null === HostNetworkNeighbor::parse('{"Interfaces":[{"Name":"eth0","Mac":"m","\u0000x":1}]}')
);
$t->check('parse returns an empty list for no interfaces', [] === HostNetworkNeighbor::parse('{"Interfaces":[]}'));
$rows = HostNetworkNeighbor::parse($json([
    array_diff_key($nic, ['Name' => 1]),
    array_diff_key($nic, ['Mac' => 1]),
    array_merge($nic, ['Name' => '']),
    array_merge($nic, ['Mac' => '']),
    array_merge($nic, ['Name' => null]),
    array_merge($nic, ['Mac' => 5]),
    array_merge($nic, ['Name' => "\x01\x02"]),
    'not an interface',
    null,
]));
$t->check('parse skips an interface with no Name or no Mac, and a non-interface', [] === $rows);

$link = ['interface' => 'eth1', 'mac' => '52:54:00:24:77:02', 'speed' => 1000, 'duplex' => 'full'];
$t->check(
    'an interface with an empty Neighbors list gives one row with empty switch fields',
    [$link + $none] === HostNetworkNeighbor::parse($json([
        array_merge($nic, ['Name' => 'eth1', 'Mac' => '52:54:00:24:77:02', 'Neighbors' => []]),
    ]))
);
$t->check(
    'so does a missing, a null, and a non-list Neighbors',
    [$link + $none, $link + $none, $link + $none] === HostNetworkNeighbor::parse($json([
        array_diff_key(array_merge($nic, ['Name' => 'eth1', 'Mac' => '52:54:00:24:77:02']), ['Neighbors' => 1]),
        array_merge($nic, ['Name' => 'eth1', 'Mac' => '52:54:00:24:77:02', 'Neighbors' => null]),
        array_merge($nic, ['Name' => 'eth1', 'Mac' => '52:54:00:24:77:02', 'Neighbors' => ['a' => $neighbor]]),
    ]))
);
// Written by hand for the same reason as the Interfaces object keyed "0".
$t->check(
    'and so does a Neighbors object keyed "0", which is not a list either',
    [$link + $none] === HostNetworkNeighbor::parse(
        '{"Interfaces":[{"Name":"eth1","Mac":"52:54:00:24:77:02","SpeedMbps":1000,'
        . '"Duplex":"full","Neighbors":{"0":' . json_encode($neighbor) . '}}]}'
    )
);
$t->check(
    'a neighbor with no value at all is skipped, so the interface reads as no LLDP heard',
    [$link + $none] === HostNetworkNeighbor::parse($json([
        array_merge($nic, [
            'Name' => 'eth1',
            'Mac' => '52:54:00:24:77:02',
            'Neighbors' => [[], array_fill_keys(array_keys($neighbor), null), 'x'],
        ]),
    ]))
);
$t->check(
    'hasNeighbor is false for that row and true for the example row',
    false === HostNetworkNeighbor::hasNeighbor($link + $none)
        && true === HostNetworkNeighbor::hasNeighbor(HostNetworkNeighbor::parse($example)[0])
);
$rows = HostNetworkNeighbor::parse($json([
    ['Name' => 'eth0', 'Mac' => '52:54:00:24:77:01', 'Neighbors' => [['PortId' => 'Gi1/0/9']]],
]));
$t->check(
    'every key but Name and Mac may be missing: empty text, null numbers',
    1 === count($rows)
        && null === $rows[0]['speed']
        && '' === $rows[0]['duplex']
        && '' === $rows[0]['sysName']
        && 'Gi1/0/9' === $rows[0]['portID']
        && null === $rows[0]['pvid']
        && null === $rows[0]['autoneg']
        && HostNetworkNeighbor::hasNeighbor($rows[0])
);
$numbers = [
    'an integer' => [1000, 1000],
    'zero' => [0, 0],
    'a numeric string' => ['100', 100],
    'a float' => [2500.0, 2500],
    'a negative number' => [-1, null],
    'a negative string' => ['-10', null],
    'text' => ['fast', null],
    'a boolean' => [true, null],
    'null' => [null, null],
    'a list' => [[1], null],
    'more than an int(11) holds' => [3000000000, null],
];
foreach ($numbers as $what => list($in, $out)) {
    $rows = HostNetworkNeighbor::parse($json([array_merge($nic, [
        'SpeedMbps' => $in,
        'Neighbors' => [array_merge($neighbor, ['Pvid' => $in])],
    ])]));
    $t->check(
        "SpeedMbps and Pvid as $what are stored as " . var_export($out, true),
        $out === $rows[0]['speed'] && $out === $rows[0]['pvid']
    );
}
$rows = HostNetworkNeighbor::parse($json([array_merge($nic, ['Neighbors' => [
    array_merge($neighbor, ['Autoneg' => true]),
    array_merge($neighbor, ['Autoneg' => false]),
    array_merge($neighbor, ['Autoneg' => null]),
    array_merge($neighbor, ['Autoneg' => 'yes']),
    array_diff_key($neighbor, ['Autoneg' => 1]),
]])]));
$t->check(
    'Autoneg true is 1, false is 0, anything else is null',
    [1, 0, null, null, null] === array_column($rows, 'autoneg')
);
$rows = HostNetworkNeighbor::parse($json([array_merge($nic, [
    'Name' => str_repeat('i', 40),
    'Mac' => str_repeat('m', 30),
    'Duplex' => str_repeat('d', 20),
    'Neighbors' => [array_merge($neighbor, [
        'Protocol' => str_repeat('p', 30),
        'ChassisId' => str_repeat('c', 300),
        'SysName' => str_repeat("\xC3\xA9", 300),
        'MgmtIp' => str_repeat('1', 100),
        'PortId' => str_repeat('o', 300),
        'PortDescr' => str_repeat('r', 300),
        'Vlans' => str_repeat('9,', 200),
    ])],
])]));
$t->check(
    'parse truncates each string to its column width, multibyte safe',
    32 === strlen($rows[0]['interface'])
        && 17 === strlen($rows[0]['mac'])
        && 8 === strlen($rows[0]['duplex'])
        && 16 === strlen($rows[0]['protocol'])
        && 255 === strlen($rows[0]['chassisID'])
        && 255 === mb_strlen($rows[0]['sysName'], 'UTF-8')
        && 64 === strlen($rows[0]['mgmtIP'])
        && 255 === strlen($rows[0]['portID'])
        && 255 === strlen($rows[0]['portDescr'])
        && 255 === strlen($rows[0]['vlans'])
);
$rows = HostNetworkNeighbor::parse($json([array_merge($nic, [
    'Name' => "et\x00h0",
    'Neighbors' => [array_merge($neighbor, [
        'SysName' => "SW\x1b[31m-\x07A\n",
        'PortDescr' => "desk\r\n\t12",
    ])],
])]));
$t->check(
    'parse strips control characters',
    'eth0' === $rows[0]['interface']
        && 'SW[31m-A' === $rows[0]['sysName']
        && 'desk12' === $rows[0]['portDescr']
);
$t->check(
    'parse keeps markup as text: the grid escapes it',
    '<script>alert(1)</script>' === HostNetworkNeighbor::parse($json([array_merge($nic, [
        'Neighbors' => [array_merge($neighbor, ['SysName' => '<script>alert(1)</script>'])],
    ])]))[0]['sysName']
);
$many = [];
for ($i = 0; $i < 70; $i++) {
    $many[] = array_merge($nic, ['Name' => 'eth' . $i, 'Neighbors' => []]);
}
$rows = HostNetworkNeighbor::parse($json($many));
$t->check(
    'parse keeps MAX_INTERFACES interfaces and drops the rest',
    64 === count($rows)
        && 'eth63' === $rows[63]['interface']
);
$rows = HostNetworkNeighbor::parse($json([
    array_diff_key($nic, ['Name' => 1]),
    array_merge($nic, ['Name' => 'eth9', 'Neighbors' => []]),
]));
$t->check(
    'a skipped interface does not count toward the cap',
    1 === count($rows) && 'eth9' === $rows[0]['interface']
);
$lots = [];
for ($i = 0; $i < 12; $i++) {
    $lots[] = array_merge($neighbor, ['PortId' => 'Gi1/0/' . $i]);
}
$rows = HostNetworkNeighbor::parse($json([
    array_merge($nic, ['Neighbors' => $lots]),
    array_merge($nic, ['Name' => 'eth1', 'Neighbors' => [$neighbor, $neighbor]]),
]));
$t->check(
    'parse keeps MAX_NEIGHBORS neighbors per interface and drops the rest',
    10 === count($rows)
        && 'Gi1/0/7' === $rows[7]['portID']
        && 'eth1' === $rows[8]['interface']
        && 'eth1' === $rows[9]['interface']
);

// ---------------------------------------------------------------------------
// 2. refusal()
// ---------------------------------------------------------------------------
$stub = function ($valid, array $data = []) {
    return new class($valid, $data) {
        private $_valid;
        private $_data;

        public function __construct($valid, $data)
        {
            $this->_valid = $valid;
            $this->_data = $data;
        }

        public function isValid()
        {
            return $this->_valid;
        }

        public function get($key)
        {
            return $this->_data[$key] ?? null;
        }
    };
};
$progress = TaskState::getProgressState();
// Any state other than In-Progress: the task has not checked in.
$queued = (int)$progress + 1000;
$taskOf = function ($type, $state) use ($stub) {
    return $stub(true, ['id' => 77, 'typeID' => $type, 'stateID' => $state]);
};
$hostWith = function ($task) use ($stub) {
    return $stub(true, ['id' => 12, 'task' => $task]);
};
$body = $example;
$rows = [];
$t->check(
    'refusal accepts a checked-in Network Discovery task, with the resolved host id',
    '' === HostNetworkNeighbor::refusal(
        $hostWith($taskOf(TaskType::NETWORK_DISCOVERY, $progress)),
        $body,
        $rows
    )
        && 1 === count($rows)
        && 12 === $rows[0]['hostID']
        && 'SW-C0936' === $rows[0]['sysName']
);
$t->check(
    'refusal accepts the type id as a string, as the database returns it',
    '' === HostNetworkNeighbor::refusal(
        $hostWith($taskOf('31', $progress)),
        $body,
        $rows
    )
        && 1 === count($rows)
);
$t->check(
    'refusal accepts an empty interface list, so the rows clear',
    '' === HostNetworkNeighbor::refusal(
        $hostWith($taskOf(TaskType::NETWORK_DISCOVERY, $progress)),
        '{"Interfaces":[]}',
        $rows
    )
        && [] === $rows
);
$t->check(
    'refusal refuses a null host and an invalid host',
    'Unknown host' === HostNetworkNeighbor::refusal(null, $body, $rows)
        && 'Unknown host' === HostNetworkNeighbor::refusal(
            $stub(false, ['id' => 12, 'task' => $taskOf(31, $progress)]),
            $body,
            $rows
        )
        && [] === $rows
);
$t->check(
    'refusal refuses a host with no task and a host whose task is invalid',
    '' !== HostNetworkNeighbor::refusal($hostWith(null), $body, $rows)
        && '' !== HostNetworkNeighbor::refusal(
            $hostWith($stub(false, ['id' => 77, 'typeID' => 31, 'stateID' => $progress])),
            $body,
            $rows
        )
        && [] === $rows
);
foreach ([
    'Firmware Inventory (ttID 29)' => TaskType::FIRMWARE_INVENTORY,
    'Firmware Update (ttID 30)' => TaskType::FIRMWARE_UPDATE,
    'Disk Diagnostics' => TaskType::DISK_DIAGNOSTICS,
    'deploy' => TaskType::DEPLOY,
] as $what => $type) {
    $rows = ['stale'];
    $t->check(
        "refusal refuses a checked-in $what task",
        'The task type does not report network discovery' === HostNetworkNeighbor::refusal(
            $hostWith($taskOf($type, $progress)),
            $body,
            $rows
        )
            && [] === $rows
    );
}
$t->check(
    'refusal refuses a Network Discovery task that has not checked in',
    'The task has not checked in' === HostNetworkNeighbor::refusal(
        $hostWith($taskOf(TaskType::NETWORK_DISCOVERY, $queued)),
        $body,
        $rows
    )
        && [] === $rows
);
$big = $json([array_merge($nic, ['Duplex' => str_repeat('d', HostNetworkNeighbor::MAX_BODY)])]);
$t->check(
    'refusal refuses a body over MAX_BODY',
    strlen($big) > HostNetworkNeighbor::MAX_BODY
        && 'The report is too large' === HostNetworkNeighbor::refusal(
            $hostWith($taskOf(TaskType::NETWORK_DISCOVERY, $progress)),
            $big,
            $rows
        )
        && [] === $rows
);
$exact = $example . str_repeat(' ', HostNetworkNeighbor::MAX_BODY - strlen($example));
$t->check(
    'refusal accepts a body of exactly MAX_BODY bytes',
    '' === HostNetworkNeighbor::refusal(
        $hostWith($taskOf(TaskType::NETWORK_DISCOVERY, $progress)),
        $exact,
        $rows
    )
        && 1 === count($rows)
);
foreach ([
    'a body that is not JSON' => 'not json',
    'a body with no Interfaces list' => '{"Other":[]}',
    'a body whose Interfaces is not a list' => '{"Interfaces":{"a":1}}',
] as $what => $bad) {
    $t->check(
        "refusal refuses $what",
        'The report has no interface list' === HostNetworkNeighbor::refusal(
            $hostWith($taskOf(TaskType::NETWORK_DISCOVERY, $progress)),
            $bad,
            $rows
        )
            && [] === $rows
    );
}

// ---------------------------------------------------------------------------
// 3. The labels.
// ---------------------------------------------------------------------------
$t->check(
    'speed shows as <n> Mbps, and empty when FOS did not report it',
    '1000 Mbps' === HostNetworkNeighbor::speedLabel('1000')
        && '0 Mbps' === HostNetworkNeighbor::speedLabel(0)
        && '' === HostNetworkNeighbor::speedLabel(null)
        && '' === HostNetworkNeighbor::speedLabel('')
);
$t->check(
    'VLAN shows the PVID then the list, either alone, or empty',
    '30 (30,40)' === HostNetworkNeighbor::vlanLabel('30', '30,40')
        && '30' === HostNetworkNeighbor::vlanLabel(30, '')
        && '30,40' === HostNetworkNeighbor::vlanLabel(null, '30,40')
        && '' === HostNetworkNeighbor::vlanLabel(null, '')
        && '0 (1)' === HostNetworkNeighbor::vlanLabel('0', '1')
);

// ---------------------------------------------------------------------------
// 4. The schema step, the manifest and the service.
// ---------------------------------------------------------------------------
$schema = (string)file_get_contents($web . '/commons/schema.php');
$start = strpos($schema, "// 529\n");
$step = false === $start ? '' : substr($schema, $start);
$t->check('schema.php carries a step 529', '' !== $step);
$t->check(
    'the step seeds task type 31 as a Basic Network Discovery task, mode=netdiscovery',
    false !== strpos(
        preg_replace('/"\s*\.\s*"/', '', $step),
        "(31,'Network Discovery','Listens for LLDP from the switch and reports "
        . "the switch and port each network adapter is connected to. Sends "
        . "nothing to the switch and changes nothing on the host.',"
        . "'network-wired','','mode=netdiscovery','fog','0','both')"
    )
        && 31 === (new \ReflectionClassConstant(TaskType::class, 'NETWORK_DISCOVERY'))->getValue()
);
$manifest = require $web . '/commons/schema-expected.php';
$created = '';
if (preg_match(
    '/"(CREATE TABLE IF NOT EXISTS `hostNetworkNeighbor` \(.*?ROW_FORMAT=DYNAMIC)"/s',
    $step,
    $m
)) {
    $created = (string)preg_replace(
        '/"\s*\.\s*"/',
        '',
        str_replace("\n", ' ', $m[1])
    );
    $created = preg_replace('/\s+/', ' ', $created);
}
$expected = $manifest['tables']['hostNetworkNeighbor']['create'] ?? '';
$t->check(
    'the manifest create statement matches the step',
    '' !== $created && $created === preg_replace('/\s+/', ' ', $expected)
);
$t->check(
    'every ORM field is a manifest column',
    (function () use ($manifest) {
        $ref = new \ReflectionClass(HostNetworkNeighbor::class);
        $fields = $ref->getProperty('databaseFields');
        $fields->setAccessible(true);
        $cols = array_keys($manifest['tables']['hostNetworkNeighbor']['columns']);
        $map = $fields->getValue($ref->newInstanceWithoutConstructor());
        return [] === array_diff(array_values($map), $cols)
            && [] === array_diff($cols, array_values($map));
    })()
);
$t->check(
    'each text column cap matches its manifest width',
    (function () use ($manifest) {
        $cols = $manifest['tables']['hostNetworkNeighbor']['columns'];
        $caps = [
            'hnnInterface' => HostNetworkNeighbor::MAX_INTERFACE,
            'hnnMAC' => HostNetworkNeighbor::MAX_MAC,
            'hnnDuplex' => HostNetworkNeighbor::MAX_DUPLEX,
            'hnnProtocol' => HostNetworkNeighbor::MAX_PROTOCOL,
            'hnnChassisID' => HostNetworkNeighbor::MAX_CHASSIS_ID,
            'hnnSysName' => HostNetworkNeighbor::MAX_SYS_NAME,
            'hnnMgmtIP' => HostNetworkNeighbor::MAX_MGMT_IP,
            'hnnPortID' => HostNetworkNeighbor::MAX_PORT_ID,
            'hnnPortDescr' => HostNetworkNeighbor::MAX_PORT_DESCR,
            'hnnVLANs' => HostNetworkNeighbor::MAX_VLANS,
        ];
        foreach ($caps as $col => $cap) {
            if (0 !== strpos($cols[$col] ?? '', 'varchar(' . $cap . ') ')) {
                return false;
            }
        }
        return true;
    })()
);
$constraints = require $web . '/commons/schema-constraints.php';
$t->check(
    'the rows go with the host: CASCADE on hnnHostID, group 14',
    1 === count(array_filter(
        $constraints,
        function ($c) {
            return 'hostNetworkNeighbor' === ($c['child'] ?? null)
                && 'hnnHostID' === $c['column']
                && 'hosts' === $c['parent']
                && 'hostID' === $c['pcolumn']
                && 'CASCADE' === $c['action']
                && true === ($c['enabled'] ?? false)
                && 14 === ($c['group'] ?? null);
        }
    ))
);
$service = (string)file_get_contents($web . '/service/netdiscovery.php');
$t->check(
    'the service answers ## from a shutdown function and reads the body raw',
    false !== strpos($service, "echo '##';")
        && false !== strpos($service, 'register_shutdown_function')
        && false !== strpos($service, "filter_input(INPUT_POST, 'netdiscovery')")
        && false === strpos($service, 'stripAndDecode')
        && false !== strpos($service, 'HostNetworkNeighbor::refusal(')
);
$t->check(
    'MAX_RAW is the base64 length of MAX_BODY',
    HostNetworkNeighbor::MAX_RAW === 4 * (int)ceil(HostNetworkNeighbor::MAX_BODY / 3)
);
$t->check(
    'the service checks MAX_RAW before it decodes',
    1 === preg_match(
        '/strlen\(\$raw\) > HostNetworkNeighbor::MAX_RAW\s*\?\s*false\s*:\s*base64_decode\(/',
        $service
    )
);

// ---------------------------------------------------------------------------
// 5. The host page: the tab, the grid feed and the grid script.
// ---------------------------------------------------------------------------
$hostSrc = (string)file_get_contents($web . '/src/Pages/HostManagement.php');
$t->check(
    'the Network Discovery tab sits right after Firmware and calls hostNetworkDiscovery()',
    1 === preg_match(
        "/'id' => 'host-firmware',\s*'generator' => function \(\) \{\s*"
        . "\\\$this->hostFirmware\(\);\s*\}\s*\],\s*\[[^\]]*?"
        . "'name' => _\('Network Discovery'\),\s*'id' => 'host-netdiscovery',\s*"
        . "'generator' => function \(\) \{\s*\\\$this->hostNetworkDiscovery\(\);\s*\}\s*\]/",
        $hostSrc
    )
);
$t->check(
    'the tab hands the grid the empty-state sentence in a hidden span',
    1 === preg_match(
        "/<span id=\"host-netdiscovery-empty\" class=\"d-none\">%s<\/span>',\s*"
        . "\\\\Initiator::e\(\s*_\(\s*'No network discovery yet\. Run the Network Discovery task\.'\s*\)/",
        $hostSrc
    )
);
$t->check(
    'the feed takes the host id from the loaded host, never the request',
    1 === preg_match(
        '/function getNetworkDiscovery\(\).*?\$hostID = \(int\)\$this->obj->get\(\'id\'\);'
        . '.*?sprintf\(\'`hostNetworkNeighbor`\.`hnnHostID` = %d\', \$hostID\)/s',
        $hostSrc
    )
);
$t->check(
    'getNetworkDiscovery resolves to host.view, like getFirmware',
    'host.view' === Authorization::resolvePagePermission('host', 'getNetworkDiscovery', true)
        && 'host.view' === Authorization::resolvePagePermission('host', 'getNetworkDiscovery', false)
        && Authorization::resolvePagePermission('host', 'getFirmware', true)
            === Authorization::resolvePagePermission('host', 'getNetworkDiscovery', true)
);
$js = (string)file_get_contents($web . '/management/js/fog/host/fog.host.edit.js');
$block = '';
if (preg_match(
    "/\\\$\('#host-netdiscovery-table'\)\.registerTable\(null, \{(.*?)\n    \}\);/s",
    $js,
    $m
)) {
    $block = $m[1];
}
$t->check('the grid script registers the network discovery table', '' !== $block);
preg_match_all("/\\\$\.escapedColumn\('(\w+)'\)/", $block, $cols);
$t->check(
    'the grid has one escaped column for each header, in order, and no raw render',
    [
        'interface', 'mac', 'speed', 'duplex', 'sysName', 'chassisID',
        'portID', 'portDescr', 'vlan', 'mgmtIP', 'date',
    ] === $cols[1]
        && false === strpos($block, 'render:')
        && 11 === substr_count($block, '$.')
);
$t->check(
    'the grid asks getNetworkDiscovery and shows the translated empty state',
    false !== strpos($block, '&sub=getNetworkDiscovery&id=')
        && false !== strpos($block, "emptyTable: \$('#host-netdiscovery-empty').text()")
);

// ---------------------------------------------------------------------------
// 6. The feed, run for real.
// ---------------------------------------------------------------------------
/**
 * Run getNetworkDiscovery() for a host in a child process.
 *
 * @param int    $hostID  the loaded host
 * @param string $request the posted DataTables body
 * @param string $mode    child for getNetworkDiscovery(), history for
 *                        getNetworkConnectionHistory()
 *
 * @return array|null the decoded JSON
 */
function runNetDiscovery($hostID, $request, $mode = 'child')
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' ' . escapeshellarg($mode) . ' ' . (int)$hostID . ' ' . escapeshellarg($request)
        . ' 2>/dev/null';
    $out = (string)shell_exec($cmd);
    $at = strpos($out, '{');
    return false === $at ? null : json_decode(substr($out, $at), true);
}

$resp = runNetDiscovery(12, http_build_query([
    'draw' => 1,
    'start' => 0,
    'length' => 10,
]));
$byId = [];
foreach ($resp['data'] ?? [] as $r) {
    $byId[$r['id']] = $r;
}
$t->check(
    'the feed returns host 12 rows only, and none of another host',
    is_array($resp)
        && [1, 2, 3, 4, 5, 7] === array_keys($byId)
        && 6 === ($resp['recordsFiltered'] ?? null)
        && false === strpos(json_encode($resp['data']), 'OTHER HOST SWITCH')
);
$want = [
    'interface' => 'eth0',
    'mac' => '52:54:00:24:77:01',
    'speed' => '1000 Mbps',
    'duplex' => 'full',
    'sysName' => 'SW-C0936',
    'chassisID' => '00:11:22:33:44:55',
    'portID' => 'Gi1/0/1',
    'portDescr' => 'C0936-01',
    'vlan' => '30 (30,40)',
    'mgmtIP' => '10.0.30.2',
];
$t->check(
    'the example row shows every grid column as the issue says',
    isset($byId[1])
        && $want === array_intersect_key($byId[1], $want)
        && '' !== (string)($byId[1]['date'] ?? '')
);
$t->check(
    'an interface with no neighbor shows No LLDP heard, an empty speed and an empty VLAN',
    'No LLDP heard' === ($byId[2]['sysName'] ?? null)
        && '' === ($byId[2]['speed'] ?? null)
        && '' === ($byId[2]['vlan'] ?? null)
        && 'eth1' === ($byId[2]['interface'] ?? null)
);
$t->check(
    'a SysName with markup is passed through as data, for the grid to escape',
    '<script>alert(1)</script>' === ($byId[3]['sysName'] ?? null)
);
$t->check(
    'VLAN shows the PVID alone, the list alone, or nothing',
    '30' === ($byId[3]['vlan'] ?? null)
        && '30,40' === ($byId[4]['vlan'] ?? null)
        && '' === ($byId[5]['vlan'] ?? null)
);
$t->check(
    'a neighbor that sent only a chassis id is a neighbor; Switch shows the chassis id',
    'aa:bb:cc:00:00:01' === ($byId[5]['sysName'] ?? null)
        && 'aa:bb:cc:00:00:01' === ($byId[5]['chassisID'] ?? null)
);
$t->check(
    'a heard neighbor with no name and no chassis id shows Unknown switch',
    'Unknown switch' === ($byId[7]['sysName'] ?? null)
);

// The connection history grid takes the same Switch label.
$hist = runNetDiscovery(12, http_build_query([
    'draw' => 1,
    'start' => 0,
    'length' => 10,
]), 'history');
$histById = [];
foreach ($hist['data'] ?? [] as $r) {
    $histById[$r['id']] = $r;
}
$t->check(
    'the history feed returns host 12 rows only',
    is_array($hist)
        && [1, 2, 3, 4] === array_keys($histById)
        && false === strpos(json_encode($hist['data']), 'OTHER HOST SWITCH')
);
$t->check(
    'history Switch: the name, No LLDP heard, the chassis id, Unknown switch',
    'SW-C0936' === ($histById[1]['switch'] ?? null)
        && 'No LLDP heard' === ($histById[2]['switch'] ?? null)
        && 'aa:bb:cc:00:00:01' === ($histById[3]['switch'] ?? null)
        && 'Unknown switch' === ($histById[4]['switch'] ?? null)
);

$t->finish();
