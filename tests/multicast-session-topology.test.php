<?php
/**
 * The switch and port of each host on the multicast session page (#2477,
 * phase 3).
 *
 * TaskManagement::_sessionPayload() builds the first paint and the 5 s poll.
 * It is driven here through reflection against a fake database, as
 * tests/host-imaging-rates.test.php does. The fake answers the
 * hostNetworkNeighbor statement with prepared rows, so this test does not
 * judge the SQL result: tests/multicast-session-topology-db.test.php runs the
 * statement on a real server. It checks:
 *
 * - the statement joins the primary hostMAC row and compares the MACs in
 *   lower case;
 * - each client carries the switch, port, link speed, VLAN and discovery date
 *   of its host, and a client with no row carries "Not discovered", '' and 0;
 * - past the UTC boundary, the discovery date is in the viewer's zone, and a
 *   pre-boundary date carries the grid's unadjusted flag and note (#2557);
 * - only the ids of the host rows read are bound;
 * - the gate: task.view alone gets no field and runs no query; host.view or
 *   settings.view each opens it;
 * - one statement per payload, and a failed read still gives a payload;
 * - the grid script draws the five columns, escaped, and sorts Link speed on
 *   the number.
 *
 * Usage: php tests/multicast-session-topology.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\TaskManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-session-topology');
$db = FogTestHarness::fakeDb();
// No sites in use, so no site scope narrows the rows.
$db->pdo->countValue = 0;
// Fatals only: the fixture rows are thinner than a real database's, and the
// missing-column warnings would bury the verdict.
error_reporting(E_ERROR | E_PARSE);

$user = new class {
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        return 'id' === $key || '' === $key ? 777 : '';
    }
};
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}

// Five tasks: three hosts with rows, a task whose host row is gone (host 99)
// and a hostless task (host 0).
$taskHosts = [1 => 21, 2 => 22, 3 => 23, 4 => 99, 5 => 0];
$hostNames = [21 => 'C0936-01', 22 => 'C0936-02', 23 => 'C0936-03'];
$db->pdo->rowCount = 5;
$db->pdo->rowFactory = function ($columns, $n) use ($taskHosts, $hostNames) {
    $row = FogFakePdo::defaultRow($columns, $n);
    if (in_array('taskHostID', $columns, true)) {
        $row['taskID'] = 10 + $n;
        $row['taskHostID'] = $taskHosts[$n];
        return $row;
    }
    if (in_array('hostName', $columns, true)) {
        // Rows only for hosts 21 to 23: host 99 has none.
        $ids = array_keys($hostNames);
        if (!isset($ids[$n - 1])) {
            return null;
        }
        $row['hostID'] = $ids[$n - 1];
        $row['hostName'] = $hostNames[$ids[$n - 1]];
        return $row;
    }
    return $row;
};

// The rows sessionLinks() would choose, raw, keyed by common name.
$link = function (int $hostID, array $over) {
    return array_merge(
        [
            'hostID' => $hostID,
            'speed' => null,
            'protocol' => '',
            'chassisID' => '',
            'sysName' => '',
            'mgmtIP' => '',
            'portID' => '',
            'portDescr' => '',
            'pvid' => null,
            'vlans' => '',
            'autoneg' => null,
            'date' => '2026-12-07 09:14:02'
        ],
        $over
    );
};
$hnnRows = [
    $link(21, [
        'protocol' => 'LLDP',
        'sysName' => 'SW-C0936', 'portID' => 'Gi1/0/1', 'pvid' => 30,
        'speed' => 1000
    ]),
    $link(22, [
        'protocol' => 'LLDP',
        'sysName' => 'SW-C0936', 'portID' => 'Gi1/0/2', 'pvid' => 30,
        'speed' => 100
    ])
];
$bound = [];
$db->responder = function ($sql, $params) use (&$hnnRows, &$bound, $db) {
    $db->error = false;
    if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
        return [
            ['taskID' => 11], ['taskID' => 12], ['taskID' => 13],
            ['taskID' => 14], ['taskID' => 15]
        ];
    }
    if (false !== strpos($sql, 'FROM `hostNetworkNeighbor`')) {
        $bound[] = $params;
        return $hnnRows;
    }
    return null;
};

/**
 * One payload, for a user who holds $perms.
 *
 * @param array $perms the permissions
 *
 * @return array [payload, the hostNetworkNeighbor statements sent]
 */
function topologyPayload(array $perms)
{
    global $db, $bound;
    FogTestHarness::setStatic('Authorization', '_permCache', [777 => $perms]);
    $bound = [];
    $from = count($db->log);
    $m = new \ReflectionMethod(TaskManagement::class, '_sessionPayload');
    $m->setAccessible(true);
    $payload = $m->invoke(null, 7, (object)['stateID' => 1, 'image' => 0]);
    $statements = [];
    foreach (array_slice($db->log, $from) as $sql) {
        if (false !== strpos($sql, 'hostNetworkNeighbor')) {
            $statements[] = $sql;
        }
    }
    return [$payload, $statements];
}

/**
 * The clients of a payload, keyed by host id.
 *
 * @param array $payload the payload
 *
 * @return array
 */
function topologyByHost(array $payload)
{
    $out = [];
    foreach ($payload['clients'] as $client) {
        $out[$client['hostid']] = $client;
    }
    return $out;
}

const TOPOLOGY_KEYS = [
    'switch', 'port', 'linkSpeed', 'linkSpeedMbps', 'vlan', 'discovered'
];

/**
 * The six fields of a client, in a fixed order, or null for a missing key.
 *
 * @param array $client the client
 *
 * @return array
 */
function topologyFields(array $client)
{
    $out = [];
    foreach (TOPOLOGY_KEYS as $key) {
        $out[$key] = array_key_exists($key, $client) ? $client[$key] : null;
    }
    return $out;
}

$noRow = [
    'switch' => 'Not discovered',
    'port' => '',
    'linkSpeed' => '',
    'linkSpeedMbps' => 0,
    'vlan' => '',
    'discovered' => ''
];

$t = new FogChecks();

// ---------------------------------------------------------- the statement

[$payload, $statements] = topologyPayload(['task.view', 'host.view']);
$sql = (string)($statements[0] ?? '');
$t->check(
    'the statement joins hostMAC on the primary MAC',
    false !== strpos($sql, 'INNER JOIN `hostMAC`')
    && false !== strpos($sql, "`hm`.`hmPrimary` = '1'")
);
$t->check(
    'the statement compares both MACs in lower case',
    false !== strpos($sql, 'LOWER(`hm`.`hmMAC`)')
    && false !== strpos($sql, 'LOWER(`hnn`.`hnnMAC`)')
);
$t->check(
    'exactly one hostNetworkNeighbor statement serves the payload',
    1 === count($statements)
);
$ids = array_values($bound[0] ?? []);
sort($ids);
$t->check(
    'the bound ids are the host rows read, so host 99 and host 0 are not bound',
    [21, 22, 23] === $ids
);

// ---------------------------------------------------------- the clients

$byHost = topologyByHost($payload);
$t->check('the gate passed: session.topology is true', true === $payload['session']['topology']);
$t->check(
    'C0936-01: SW-C0936, Gi1/0/1, 1000 Mbps, VLAN 30, the discovery date',
    [
        'switch' => 'SW-C0936',
        'port' => 'Gi1/0/1',
        'linkSpeed' => '1000 Mbps',
        'linkSpeedMbps' => 1000,
        'vlan' => '30',
        'discovered' => '2026-12-07 09:14:02'
    ] === topologyFields($byHost[21] ?? [])
);
$t->check(
    'C0936-02: SW-C0936, Gi1/0/2, 100 Mbps, VLAN 30, the discovery date',
    [
        'switch' => 'SW-C0936',
        'port' => 'Gi1/0/2',
        'linkSpeed' => '100 Mbps',
        'linkSpeedMbps' => 100,
        'vlan' => '30',
        'discovered' => '2026-12-07 09:14:02'
    ] === topologyFields($byHost[22] ?? [])
);
$t->check(
    'C0936-03 has no row: Not discovered and empty cells',
    $noRow === topologyFields($byHost[23] ?? [])
);
$t->check(
    'a task whose host row is gone carries all six keys, with no-row values',
    $noRow === topologyFields($byHost[99] ?? [])
);
$t->check(
    'a hostless task carries all six keys, with no-row values',
    $noRow === topologyFields($byHost[0] ?? [])
);

// ---------------------------------------------------------------- the gate

/**
 * True when no client carries any of the six keys.
 *
 * @param array $payload the payload
 *
 * @return bool
 */
function topologyNoKeys(array $payload)
{
    foreach ($payload['clients'] as $client) {
        foreach (TOPOLOGY_KEYS as $key) {
            if (array_key_exists($key, $client)) {
                return false;
            }
        }
    }
    return true;
}

/**
 * True when every client carries all six keys.
 *
 * @param array $payload the payload
 *
 * @return bool
 */
function topologyAllKeys(array $payload)
{
    foreach ($payload['clients'] as $client) {
        foreach (TOPOLOGY_KEYS as $key) {
            if (!array_key_exists($key, $client)) {
                return false;
            }
        }
    }
    return 5 === count($payload['clients']);
}

[$payload, $statements] = topologyPayload(['task.view']);
$t->check(
    'task.view alone: session.topology is false',
    false === $payload['session']['topology']
);
$t->check('task.view alone: no client carries a topology key', topologyNoKeys($payload));
$t->check(
    'task.view alone: no hostNetworkNeighbor statement is sent',
    [] === $statements
);
$t->check(
    'task.view alone: the clients are still listed',
    5 === count($payload['clients'])
);

[$payload, $statements] = topologyPayload(['task.view', 'host.view']);
$t->check(
    'task.view and host.view: topology true, all six keys',
    true === $payload['session']['topology'] && topologyAllKeys($payload)
);
[$payload, $statements] = topologyPayload(['task.view', 'settings.view']);
$t->check(
    'task.view and settings.view: topology true, all six keys',
    true === $payload['session']['topology'] && topologyAllKeys($payload)
    && 1 === count($statements)
);

// ------------------------------------------------------------ a failed read

// Only the hostNetworkNeighbor statement fails; the rest are answered as
// before. It still hands back the real rows, so only the error check stops
// them reaching the clients.
$base = $db->responder;
$db->responder = function ($sql, $params) use ($base, $db, $hnnRows) {
    if (false !== strpos($sql, 'FROM `hostNetworkNeighbor`')) {
        $db->error = 'boom';
        return $hnnRows;
    }
    return $base($sql, $params);
};
[$payload, $statements] = topologyPayload(['task.view', 'host.view']);
$db->responder = $base;
$db->error = false;
$notDiscovered = true;
foreach ($payload['clients'] as $client) {
    if ($noRow !== topologyFields($client)) {
        $notDiscovered = false;
    }
}
$t->check(
    'a failed read still gives a payload, with Not discovered on every client',
    1 === count($statements) && 5 === count($payload['clients']) && $notDiscovered
);

// ------------------------------------------- the date, in the viewer's zone

// #2557: past the UTC boundary hnnDate is stored in UTC. The lab showed
// "Last network discovery" as 2026-12-08 02:17:14 beside a 20:16:42 start
// time. The column must show the viewer's zone, as the start time does.
// A pre-boundary date is shown as written and flagged, as the host tab's
// grid flags it.
$saved = [];
foreach ([
    ['FOGBase', 'TimeZone'],
    ['StorageEpoch', '_row'],
    ['StorageEpoch', '_boundary'],
    ['FOGBase', '_displayTimeZone'],
] as $s) {
    $saved[] = [$s[0], $s[1], FogTestHarness::getStatic($s[0], $s[1])];
}
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/Chicago');
FogTestHarness::setStatic(
    'StorageEpoch',
    '_row',
    [
        'seBoundary' => '2026-11-01 00:00:00',
        'seZone' => 'America/Chicago',
        'seDbZone' => 'UTC',
        'seSchema' => 396,
    ]
);
FogTestHarness::setStatic('StorageEpoch', '_boundary', null);
FogTestHarness::setStatic(
    'FOGBase',
    '_displayTimeZone',
    new \DateTimeZone('America/Chicago')
);
$storedRows = $hnnRows;
$hnnRows[0]['date'] = '2026-12-08 02:17:14';
$hnnRows[1]['date'] = '2026-10-15 09:00:00';
[$payload] = topologyPayload(['task.view', 'host.view']);
$hnnRows = $storedRows;
$byHost = topologyByHost($payload);
$note = \FOG\Base\FOGManagerController::unadjustedNote();
$t->check(
    'the discovery date is in the viewer\'s zone: 2026-12-08 02:17:14 UTC is 2026-12-07 20:17:14 in Chicago',
    '2026-12-07 20:17:14' === ($byHost[21]['discovered'] ?? null)
        && !array_key_exists('discovered__unadjusted', $byHost[21] ?? [])
);
$t->check(
    'a pre-boundary discovery date is shown as written, flagged, and the payload carries the note',
    '2026-10-15 09:00:00' === ($byHost[22]['discovered'] ?? null)
        && true === ($byHost[22]['discovered__unadjusted'] ?? null)
        && '' !== $note
        && $note === ($payload['_unadjustednote'] ?? null)
);
foreach ($saved as $s) {
    FogTestHarness::setStatic($s[0], $s[1], $s[2]);
}

// -------------------------------------------------------------- the grid

$js = (string)file_get_contents(
    dirname(__DIR__)
    . '/packages/web/management/js/fog/task/fog.task.multicastSession.js'
);
// The table has no ajax, so registerTable()'s xhr handler never stores the
// note. The poll stores it where rowCallback reads it, before the rows draw.
$t->check(
    'the script puts the payload note on the table settings before it draws the rows',
    1 === preg_match(
        "#table\\.settings\\(\\)\\[0\\]\\.fogUnadjustedNote = data\\._unadjustednote \\|\\| '';\\s*"
        . "table\\.clear\\(\\)\\.rows\\.add\\(data\\.clients#",
        $js
    )
);
$t->check(
    'the script reads data-topology from the root',
    false !== strpos($js, "root.getAttribute('data-topology') === '1'")
);
$t->check(
    'the five columns are added only when topology is on',
    1 === preg_match(
        "#if \\(topology\\) \\{\\s*(?://[^\\n]*\\s*)*"
        . "\\$\\.each\\(\\['switch', 'port', 'linkSpeed', 'vlan', 'discovered'\\]#",
        $js
    )
);
$t->check(
    'each of the five cells is escaped for display',
    1 === preg_match(
        "#columns\\.push\\(\\{data: key\\}\\);.*?"
        . "return type === 'display' \\? \\$\\.escapeHtml\\(data\\) : data;#s",
        $js
    )
);
$t->check(
    'Link speed sorts on linkSpeedMbps',
    1 === preg_match(
        "#key === 'linkSpeed' && type !== 'display'\\) \\{\\s*"
        . "return row\\.linkSpeedMbps \\|\\| 0;#",
        $js
    )
);

// ---------------------------------------------------------- the page render

$php = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/TaskManagement.php'
);
$t->check(
    'the page writes data-topology on the root',
    false !== strpos($php, "'\" data-topology=\"'\n            . (\$info['topology'] ? '1' : '0')")
);
$t->check(
    'the page draws the five headers only when topology is on',
    1 === preg_match(
        "#if \\(\\\$info\\['topology'\\]\\) \\{\\s*foreach \\(\\[\\s*"
        . "_\\('Switch'\\),\\s*_\\('Port'\\),\\s*_\\('Link speed'\\),\\s*"
        . "_\\('VLAN'\\),\\s*_\\('Last network discovery'\\)#",
        $php
    )
);

$t->finish();
