<?php
/**
 * The Network Discovery connection history (#2477 phase 2):
 * HostNetworkNeighborManager::replaceForHost() keeps one hostNetworkConnection
 * row per continuous connection of a network adapter.
 *
 * THE RISK. hostNetworkNeighbor keeps only the last report, so a NIC that
 * moved switch ports leaves no trace. The history is the only record of
 * where it was before, and a wrong key either splits one connection into a
 * row per report or merges a move into the old row.
 *
 * WHAT THIS PINS, by running the real replaceForHost() against the harness
 * fake database. The fake keeps both tables in memory, answers the
 * statements replaceForHost() really sends, and applies writes only on
 * COMMIT, so a ROLLBACK keeps the old state:
 *
 *   - a first report inserts one history row; the same key on the next
 *     report moves hncLastSeen and inserts nothing;
 *   - the issue's move and move-back: SW-A Gi1/0/1 on Dec 1 and Dec 2, SW-B
 *     Gi1/0/7 on Dec 3, SW-A Gi1/0/1 on Dec 4 give three rows;
 *   - two new rows with one key give one history row, copied from the first;
 *   - a neighbor that sends only a SysName is heard, and does not share a
 *     key with "No LLDP heard";
 *   - a neighbor that sends only Autoneg false is heard, and its next report
 *     updates the existing (backfilled) row;
 *   - mixed-case MACs are one key, stored lower-case;
 *   - a key missing from the new report gets no write;
 *   - a history save that throws keeps the old rows and the old history.
 *
 * Usage: php tests/netdiscovery-history.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\HostNetworkNeighbor;
use FOG\Managers\HostNetworkNeighborManager;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('netdiscovery-history');
error_reporting(E_ERROR | E_PARSE);
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * The two tables, committed and pending. Each neighbor row is keyed by
 * column name; each history row too, with hncID. One object, so the
 * responder and the checks share it.
 */
final class NetHistoryStore
{
    /** @var array<string, mixed> the committed tables */
    public $state = [];
    /** @var array<string, mixed> the tables inside the open transaction */
    public $pending = [];
    /** @var bool whether a history insert is refused */
    public $boom = false;

    /**
     * Start from these committed tables, empty by default.
     *
     * @param array<string, mixed> $state the tables
     *
     * @return void
     */
    public function reset(array $state = ['neighbor' => [], 'history' => [], 'nextID' => 1])
    {
        $this->state = $state;
        $this->pending = $state;
    }
}

$store = new NetHistoryStore();
$store->reset();

$db->responder = function ($sql, $params) use ($store, $db) {
    $sql = preg_replace('/\s+/', ' ', trim($sql));
    if ('START TRANSACTION' === $sql) {
        $store->pending = $store->state;
        return null;
    }
    if ('COMMIT' === $sql) {
        $store->state = $store->pending;
        return null;
    }
    if ('ROLLBACK' === $sql) {
        $store->pending = $store->state;
        return null;
    }
    if (0 === strpos($sql, 'SELECT `hnnMAC` AS `mac`')) {
        $out = [];
        foreach ($store->pending['neighbor'] as $r) {
            if ((int)$r['hnnHostID'] !== (int)$params[':host']) {
                continue;
            }
            $out[] = [
                'mac' => $r['hnnMAC'],
                'protocol' => $r['hnnProtocol'],
                'chassisID' => $r['hnnChassisID'],
                'sysName' => $r['hnnSysName'],
                'mgmtIP' => $r['hnnMgmtIP'],
                'portID' => $r['hnnPortID'],
                'portDescr' => $r['hnnPortDescr'],
                // The database hands integers back as strings, or NULL.
                'pvid' => null === $r['hnnPVID'] ? null : (string)$r['hnnPVID'],
                'vlans' => $r['hnnVLANs'],
                'autoneg' => null === $r['hnnAutoneg'] ? null : (string)$r['hnnAutoneg'],
            ];
        }
        return $out;
    }
    if (0 === strpos($sql, 'SELECT `hncID` FROM `hostNetworkConnection`')) {
        $match = [];
        foreach ($store->pending['history'] as $r) {
            if ((int)$r['hncHostID'] === (int)$params[':host']
                && $r['hncMAC'] === $params[':mac']
                && (int)$r['hncHeard'] === (int)$params[':heard']
                && $r['hncChassisID'] === $params[':chassis']
                && $r['hncPortID'] === $params[':port']
            ) {
                $match[] = $r;
            }
        }
        usort($match, function ($a, $b) {
            return [$b['hncLastSeen'], $b['hncID']] <=> [$a['hncLastSeen'], $a['hncID']];
        });
        return $match ? [['hncID' => (string)$match[0]['hncID']]] : [];
    }
    if (0 === strpos($sql, 'UPDATE `hostNetworkConnection`')) {
        foreach ($store->pending['history'] as &$r) {
            if ((int)$r['hncID'] === (int)$params[':id']) {
                $r['hncLastSeen'] = $params[':seen'];
                $r['hncInterface'] = $params[':interface'];
                $r['hncSysName'] = $params[':sysName'];
                $r['hncPortDescr'] = $params[':portDescr'];
                $r['hncPVID'] = $params[':pvid'];
                $r['hncVLANs'] = $params[':vlans'];
                $r['hncSpeed'] = $params[':speed'];
            }
        }
        unset($r);
        return null;
    }
    if (0 === strpos($sql, 'INSERT INTO `hostNetworkConnection`')) {
        if ($store->boom) {
            // What PDODB does inside transaction(): the statement throws.
            $db->error = 'history write refused';
            return null;
        }
        $row = ['hncID' => $store->pending['nextID']++];
        foreach ($params as $key => $value) {
            $row[preg_replace('/^:(\w+)_insert$/', '$1', $key)] = $value;
        }
        $store->pending['history'][] = $row;
        $db->nextInsertId = $row['hncID'];
        return null;
    }
    if (0 === strpos($sql, 'DELETE FROM `hostNetworkNeighbor`')) {
        $store->pending['neighbor'] = array_values(array_filter(
            $store->pending['neighbor'],
            function ($r) use ($params) {
                return (int)$r['hnnHostID'] !== (int)$params[':host'];
            }
        ));
        return null;
    }
    if (0 === strpos($sql, 'INSERT INTO `hostNetworkNeighbor`')) {
        $row = [];
        foreach ($params as $key => $value) {
            $row[preg_replace('/^:(\w+)_insert$/', '$1', $key)] = $value;
        }
        $store->pending['neighbor'][] = $row;
        return null;
    }
    return null;
};

/**
 * One report: one interface per entry, with at most one neighbor each.
 *
 * @param array $interfaces each [Name, Mac, neighbor array or null]
 *
 * @return array the parsed rows
 */
function nhReport(array $interfaces)
{
    $list = [];
    foreach ($interfaces as $i) {
        $list[] = [
            'Name' => $i[0],
            'Mac' => $i[1],
            'SpeedMbps' => 1000,
            'Duplex' => 'full',
            'Neighbors' => null === $i[2] ? [] : (isset($i[2][0]) ? $i[2] : [$i[2]]),
        ];
    }
    return HostNetworkNeighbor::parse(json_encode(['Interfaces' => $list]));
}

/**
 * Run one report for host 12, and say whether it threw.
 *
 * @param array  $rows the parsed rows
 * @param string $date the report date
 *
 * @return bool true when it threw
 */
function nhRun(array $rows, $date)
{
    try {
        HostNetworkNeighborManager::replaceForHost(12, $rows, $date);
        return false;
    } catch (\Throwable $e) {
        return true;
    }
}

/**
 * The history rows of one MAC, oldest first, as (switch, port, first, last).
 */
$historyOf = function ($mac) use ($store) {
    $out = [];
    foreach ($store->state['history'] as $r) {
        if ($r['hncMAC'] === $mac) {
            $out[] = [$r['hncSysName'], $r['hncPortID'], $r['hncFirstSeen'], $r['hncLastSeen']];
        }
    }
    return $out;
};

$swA = ['ChassisId' => '00:11:22:33:44:aa', 'SysName' => 'SW-A', 'PortId' => 'Gi1/0/1'];
$swB = ['ChassisId' => '00:11:22:33:44:bb', 'SysName' => 'SW-B', 'PortId' => 'Gi1/0/7'];
$nic = 'aa:bb:cc:00:00:01';

// 1. The issue's example: insert, update, move, move back.
nhRun(nhReport([['eth0', $nic, $swA]]), '2026-12-01 09:00:00');
$t->check(
    'a first report inserts one history row with first = last = the report date',
    [['SW-A', 'Gi1/0/1', '2026-12-01 09:00:00', '2026-12-01 09:00:00']] === $historyOf($nic)
        && 1 === (int)$store->state['history'][0]['hncHeard']
        && 12 === (int)$store->state['history'][0]['hncHostID']
);
nhRun(nhReport([['eth0', $nic, $swA]]), '2026-12-02 09:00:00');
$t->check(
    'the same key on the next report moves hncLastSeen and inserts no row',
    [['SW-A', 'Gi1/0/1', '2026-12-01 09:00:00', '2026-12-02 09:00:00']] === $historyOf($nic)
);
nhRun(nhReport([['eth0', $nic, $swB]]), '2026-12-03 09:00:00');
nhRun(nhReport([['eth0', $nic, $swA]]), '2026-12-04 09:00:00');
$t->check(
    'a move and a move back give three rows, as the issue example says',
    [
        ['SW-A', 'Gi1/0/1', '2026-12-01 09:00:00', '2026-12-02 09:00:00'],
        ['SW-B', 'Gi1/0/7', '2026-12-03 09:00:00', '2026-12-03 09:00:00'],
        ['SW-A', 'Gi1/0/1', '2026-12-04 09:00:00', '2026-12-04 09:00:00'],
    ] === $historyOf($nic)
);
nhRun(nhReport([['eth0', $nic, $swA]]), '2026-12-05 09:00:00');
$t->check(
    'the next report extends the newest row of the key, not the oldest',
    [
        ['SW-A', 'Gi1/0/1', '2026-12-01 09:00:00', '2026-12-02 09:00:00'],
        ['SW-B', 'Gi1/0/7', '2026-12-03 09:00:00', '2026-12-03 09:00:00'],
        ['SW-A', 'Gi1/0/1', '2026-12-04 09:00:00', '2026-12-05 09:00:00'],
    ] === $historyOf($nic)
);
$t->check(
    'the current report holds the last rows only',
    1 === count($store->state['neighbor'])
        && 'SW-A' === $store->state['neighbor'][0]['hnnSysName']
);

// 2. A fields change on the same switch and port updates in place.
$swA30 = $swA + ['Pvid' => 30, 'PortDescr' => 'moved desk'];
nhRun(nhReport([['eth0', $nic, $swA30]]), '2026-12-06 09:00:00');
$last = end($store->state['history']);
$t->check(
    'a new PVID or port description on the same port updates the row and adds none',
    3 === count($store->state['history'])
        && 30 === $last['hncPVID']
        && 'moved desk' === $last['hncPortDescr']
        && '2026-12-06 09:00:00' === $last['hncLastSeen']
);

// 3. Two new rows with one key: one history row, from the first.
$store->reset();
$dupe = 'aa:bb:cc:00:00:02';
nhRun(nhReport([[
    'eth0',
    $dupe,
    [
        ['ChassisId' => 'c-dup', 'PortId' => 'p-dup', 'SysName' => 'FIRST'],
        ['ChassisId' => 'c-dup', 'PortId' => 'p-dup', 'SysName' => 'SECOND'],
    ],
]]), '2026-12-01 09:00:00');
$t->check(
    'two new rows with one key give one history row, copied from the first',
    2 === count($store->state['neighbor'])
        && [['FIRST', 'p-dup', '2026-12-01 09:00:00', '2026-12-01 09:00:00']] === $historyOf($dupe)
);

// 4. A SysName-only neighbor is heard, and is not "No LLDP heard".
$store->reset();
$sparse = 'aa:bb:cc:00:00:03';
nhRun(nhReport([['eth0', $sparse, null]]), '2026-12-01 09:00:00');
nhRun(nhReport([['eth0', $sparse, ['SysName' => 'ONLY-NAME']]]), '2026-12-02 09:00:00');
$t->check(
    'No LLDP heard is a history row with hncHeard = 0',
    isset($store->state['history'][0]) && 0 === (int)$store->state['history'][0]['hncHeard']
);
$t->check(
    'a SysName-only neighbor has hncHeard = 1 and its own row, not the No LLDP heard row',
    2 === count($store->state['history'])
        && 1 === (int)$store->state['history'][1]['hncHeard']
        && 'ONLY-NAME' === $store->state['history'][1]['hncSysName']
        && '2026-12-01 09:00:00' === $store->state['history'][0]['hncLastSeen']
);

// 5. An Autoneg-false-only neighbor is heard, and its next report updates
// the row the schema backfill wrote for it (hncHeard = 1).
$store->reset([
    'neighbor' => [[
        'hnnHostID' => 12, 'hnnInterface' => 'eth0', 'hnnMAC' => 'aa:bb:cc:00:00:04',
        'hnnSpeed' => 1000, 'hnnDuplex' => 'full', 'hnnProtocol' => '',
        'hnnChassisID' => '', 'hnnSysName' => '', 'hnnMgmtIP' => '', 'hnnPortID' => '',
        'hnnPortDescr' => '', 'hnnPVID' => null, 'hnnVLANs' => '', 'hnnAutoneg' => 0,
        'hnnDate' => '2026-11-30 09:00:00',
    ]],
    'history' => [[
        'hncID' => 1, 'hncHostID' => 12, 'hncInterface' => 'eth0',
        'hncMAC' => 'aa:bb:cc:00:00:04', 'hncHeard' => 1, 'hncChassisID' => '',
        'hncSysName' => '', 'hncPortID' => '', 'hncPortDescr' => '', 'hncPVID' => null,
        'hncVLANs' => '', 'hncSpeed' => 1000,
        'hncFirstSeen' => '2026-11-30 09:00:00', 'hncLastSeen' => '2026-11-30 09:00:00',
    ]],
    'nextID' => 2,
]);
$autoneg = nhReport([['eth0', 'aa:bb:cc:00:00:04', ['Autoneg' => false]]]);
$t->check(
    'the parser keeps an Autoneg-false-only neighbor as a heard row',
    1 === count($autoneg) && HostNetworkNeighbor::hasNeighbor($autoneg[0])
);
nhRun($autoneg, '2026-12-01 09:00:00');
$t->check(
    'an Autoneg-false-only neighbor updates the backfilled heard row and inserts none',
    1 === count($store->state['history'])
        && '2026-12-01 09:00:00' === $store->state['history'][0]['hncLastSeen']
        && '2026-11-30 09:00:00' === $store->state['history'][0]['hncFirstSeen']
);

// 6. Mixed-case MACs are one key, stored lower-case.
$store->reset();
nhRun(nhReport([['eth0', 'AA:BB:CC:00:00:05', $swA]]), '2026-12-01 09:00:00');
nhRun(nhReport([['eth0', 'aa:bb:cc:00:00:05', $swA]]), '2026-12-02 09:00:00');
$t->check(
    'the MAC is stored lower-case',
    isset($store->state['history'][0]) && 'aa:bb:cc:00:00:05' === $store->state['history'][0]['hncMAC']
);
$t->check(
    'an upper-case MAC and a lower-case MAC are one key',
    [['SW-A', 'Gi1/0/1', '2026-12-01 09:00:00', '2026-12-02 09:00:00']]
        === $historyOf('aa:bb:cc:00:00:05')
);

// 7. A key missing from the new report gets no write.
$store->reset();
nhRun(nhReport([
    ['eth0', 'aa:bb:cc:00:00:06', $swA],
    ['eth1', 'aa:bb:cc:00:00:07', $swB],
]), '2026-12-01 09:00:00');
nhRun(nhReport([['eth0', 'aa:bb:cc:00:00:06', $swA]]), '2026-12-02 09:00:00');
$t->check(
    'a key that left the report keeps its last hncLastSeen',
    [['SW-B', 'Gi1/0/7', '2026-12-01 09:00:00', '2026-12-01 09:00:00']]
        === $historyOf('aa:bb:cc:00:00:07')
        && [['SW-A', 'Gi1/0/1', '2026-12-01 09:00:00', '2026-12-02 09:00:00']]
        === $historyOf('aa:bb:cc:00:00:06')
);

// 8. A history save that throws keeps the old report and the old history.
$store->reset();
nhRun(nhReport([['eth0', $nic, $swA]]), '2026-12-01 09:00:00');
$before = $store->state;
$store->boom = true;
$threw = nhRun(nhReport([['eth0', $nic, $swB]]), '2026-12-02 09:00:00');
$store->boom = false;
$db->error = false;
$t->check(
    'a history save that throws makes replaceForHost() throw',
    $threw
);
$t->check(
    'a history save that throws keeps the old report and the old history',
    $before === $store->state
);

$t->finish();
