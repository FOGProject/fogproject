<?php
/**
 * The Network Topology page (#2477 phase 2): the query, the grid feed, the
 * filter option lists and the CSV export, all inside the host site boundary.
 *
 * THE RISK. The page is a new way for a settings.view holder to reach the
 * switch data of hosts. The gate (Tom, 2026-12-07) is settings.view plus the
 * host site limit on every query and every filter list. A query that drops
 * the boundary shows a site-limited administrator the hosts, switches,
 * VLANs, speeds and host counts of other sites. The switch sends the LLDP
 * text, so it is hostile in the grid and in the CSV.
 *
 * WHAT THIS PINS, by running the real code against the harness fake
 * database. The fake records each statement with its bound values. The
 * acting user holds settings.view, and a scope listener (API_SCOPE_WHERE,
 * the event Authorization::scopedObjectWhere() fires) answers a marked host
 * fragment and a marked group fragment, so the test can see where each one
 * lands:
 *
 *   - topology(): the host fragment in the row query and both counts; each
 *     filter's SQL and bound value; the group boundary inside the group
 *     filter; the search bound six times; the order allow-list; -1 with no
 *     LIMIT; '1=0' everywhere when the boundary is deny-all.
 *   - topologyOptions(): the host fragment in the switch, VLAN and speed
 *     lists, the group fragment in the group list, the labels with host
 *     counts, and "No LLDP heard".
 *   - getnettopology(): the scope, the filters, the search, the length cap
 *     at MAX_ROWS, and the row text ("No LLDP heard", the switch name or the
 *     chassis ID, speed and VLAN labels). An Autoneg-0-only row is heard,
 *     and the No LLDP heard filter SQL excludes it.
 *   - nettopologyexport(): the header row, every row past MAX_ROWS, the
 *     scope in the query, no LIMIT, and csvFormulaSafe() on a hostile switch
 *     name and not on a plain negative number.
 *   - the discovery date (#2557): past the UTC boundary, the grid, the
 *     export and the host tab show hnnDate in the viewer's zone. A
 *     pre-boundary date carries the grid's unadjusted flag and note; the
 *     export writes the value only.
 *   - the scripts: every column of fog.network.nettopology.js and of the
 *     new fog.host.edit.js grid uses $.escapedColumn(), except the Host link,
 *     which escapes the name and casts the id. No Excel button.
 *
 * Usage: php tests/network-topology.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGManagerController;
use FOG\Base\HookManager;
use FOG\Items\HostNetworkNeighbor;
use FOG\Managers\HostNetworkNeighborManager;
use FOG\Pages\NetworkManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

const TOPO_MARK = "\n@@TOPO ";
const TOPO_HOST = '/*HOSTSCOPE*/';
const TOPO_GROUP = '/*GROUPSCOPE*/';

// Booted before the classes below: one of them extends a core class, which
// the autoloader can only find after the boot.
$topoIsChild = 'child' === ($argv[1] ?? '');
FogTestHarness::boot($topoIsChild ? 'network-topology-child' : 'network-topology');
error_reporting(E_ERROR | E_PARSE);

/**
 * Answers API_SCOPE_WHERE with a marked fragment, as a site plugin would.
 * $deny makes the host boundary deny-all.
 */
class TopologyScopeHooks extends HookManager
{
    public static $deny = false;

    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_WHERE' === $event) {
            if ('host' === $arguments['classname']) {
                $arguments['where'] = self::$deny
                    ? '1=0'
                    : TOPO_HOST . ' ' . $arguments['idExpr'] . ' IN (12,13)';
            } elseif ('group' === $arguments['classname']) {
                $arguments['where'] = TOPO_GROUP . ' ' . $arguments['idExpr'] . ' IN (5)';
            }
            return;
        }
        parent::processEvent($event, $arguments);
    }
}

/**
 * One topology row, as the row query returns it.
 */
function topoRow($id, array $over = [])
{
    return $over + [
        'hnnID' => (string)$id,
        'hnnHostID' => '12',
        'hostName' => 'C0936-01',
        'hnnInterface' => 'eth0',
        'hnnMAC' => 'aa:bb:cc:00:00:01',
        'hnnSpeed' => '1000',
        'hnnDuplex' => 'full',
        'hnnProtocol' => 'LLDP',
        'hnnChassisID' => '00:11:22:33:44:55',
        'hnnSysName' => 'SW-C0936',
        'hnnMgmtIP' => '10.0.30.2',
        'hnnPortID' => 'Gi1/0/1',
        'hnnPortDescr' => '',
        'hnnPVID' => '30',
        'hnnVLANs' => '',
        'hnnAutoneg' => '1',
        'hnnDate' => '2026-12-01 09:00:00',
    ];
}

/**
 * The fixture rows. $extra plain rows follow them, for the row-cap case.
 */
function topoFixture($extra = 0)
{
    $empty = [
        'hnnProtocol' => '', 'hnnChassisID' => '', 'hnnSysName' => '',
        'hnnMgmtIP' => '', 'hnnPortID' => '', 'hnnPortDescr' => '',
        'hnnPVID' => null, 'hnnVLANs' => '', 'hnnAutoneg' => null,
    ];
    $rows = [
        topoRow(1),
        topoRow(2, [
            'hnnHostID' => '13', 'hostName' => 'C0936-02',
            'hnnMAC' => 'aa:bb:cc:00:00:02', 'hnnPortID' => 'Gi1/0/2',
            'hnnSpeed' => '100',
        ]),
        topoRow(3, ['hnnInterface' => 'eth1'] + $empty),
        // Autoneg 0 and nothing else: heard, as hasNeighbor() says.
        topoRow(4, ['hnnInterface' => 'eth2', 'hnnAutoneg' => '0'] + $empty),
        topoRow(5, ['hnnSysName' => '=HYPERLINK("x")', 'hnnPortDescr' => '-12']),
        topoRow(6, ['hnnSysName' => '', 'hnnChassisID' => 'aa:bb:cc:dd:ee:ff']),
    ];
    for ($i = 0; $i < $extra; $i++) {
        $rows[] = topoRow(100 + $i);
    }
    return $rows;
}

/**
 * Point the harness at a fake database that records each statement with
 * its bound values, and at a user who holds settings.view only.
 *
 * @param int $extra extra rows for the row query
 *
 * @return FogFakeDb the fake; the statement log is $GLOBALS['topoLog']
 */
function topoBoot($extra = 0)
{
    $db = FogTestHarness::fakeDb();
    $GLOBALS['topoLog'] = [];
    $db->responder = function ($sql, $params) use ($extra) {
        $flat = preg_replace('/\s+/', ' ', trim($sql));
        if (false !== strpos($flat, 'hostNetworkNeighbor')
            || false !== strpos($flat, 'networkScopes')
            || false !== strpos($flat, '`groups`')
        ) {
            $GLOBALS['topoLog'][] = [$flat, $params];
        }
        if (0 === strpos($flat, 'SELECT `hostNetworkNeighbor`.`hnnID`')) {
            return topoFixture($extra);
        }
        if (0 === strpos($flat, 'SELECT COUNT(*) AS `n`')) {
            return [['n' => '7']];
        }
        if (false !== strpos($flat, 'FROM `networkScopes` WHERE `nsID` = :id')) {
            return 3 === (int)$params[':id']
                ? [['nsNetwork' => '10.0.30.0', 'nsPrefix' => '24']]
                : [];
        }
        if (0 === strpos($flat, 'SELECT COUNT(DISTINCT `hostNetworkNeighbor`.`hnnHostID`) AS `hosts` FROM')) {
            return [['hosts' => '1']];
        }
        if (false !== strpos($flat, 'AS `chassisID`')) {
            return [
                ['chassisID' => '00:11:22:33:44:55', 'sysName' => 'SW-C0936', 'hosts' => '2'],
                ['chassisID' => 'aa:bb:cc:dd:ee:ff', 'sysName' => '', 'hosts' => '1'],
                ['chassisID' => 'evil', 'sysName' => '<script>x</script>', 'hosts' => '1'],
            ];
        }
        if (false !== strpos($flat, 'AS `pvid`')) {
            return [['pvid' => '30'], ['pvid' => '40']];
        }
        if (false !== strpos($flat, 'AS `speed`')) {
            return [['speed' => '100'], ['speed' => '1000']];
        }
        if (false !== strpos($flat, 'FROM `groups`')) {
            return [['groupID' => '5', 'groupName' => 'Lab C0936']];
        }
        if (false !== strpos($flat, "FROM `networkScopes` WHERE `nsFamily` = 'v4'")) {
            return [['nsID' => '3', 'nsName' => 'C0936', 'nsNetwork' => '10.0.30.0', 'nsPrefix' => '24']];
        }
        return null;
    };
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
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [777 => ['settings.view']]);
    FogTestHarness::setStatic('FOGBase', 'HookManager', new TopologyScopeHooks());
    return $db;
}

/**
 * An install past the UTC boundary, read in America/Chicago (#2557): the
 * storage zone is UTC and the viewer's zone is Chicago, as on the 1.6 lab.
 *
 * @param string $boundary the recorded boundary, in UTC
 *
 * @return array the previous values, for topoZoneRestore()
 */
function topoZone($boundary = '2026-11-01 00:00:00')
{
    $saved = [
        ['FOGBase', 'TimeZone'],
        ['StorageEpoch', '_row'],
        ['StorageEpoch', '_boundary'],
        ['FOGBase', '_displayTimeZone'],
    ];
    foreach ($saved as $i => $s) {
        $saved[$i][] = FogTestHarness::getStatic($s[0], $s[1]);
    }
    FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/Chicago');
    FogTestHarness::setStatic(
        'StorageEpoch',
        '_row',
        [
            'seBoundary' => $boundary,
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
    return $saved;
}

/**
 * Put back what topoZone() replaced.
 *
 * @param array $saved the return value of topoZone()
 *
 * @return void
 */
function topoZoneRestore(array $saved)
{
    foreach ($saved as $s) {
        FogTestHarness::setStatic($s[0], $s[1], $s[2]);
    }
}

/**
 * The first data row of an export, keyed by its header titles.
 *
 * Keyed by title, so a column added before "Last seen" does not move a check.
 *
 * @param string $out the export body
 *
 * @return array
 */
function topoCsvFirstRow($out)
{
    $csv = array_map('str_getcsv', array_values(array_filter(
        explode("\n", str_replace("\xEF\xBB\xBF", '', $out)),
        function ($line) {
            return '' !== $line;
        }
    )));
    $head = $csv[0] ?? [];
    $row = $csv[1] ?? [];
    return count($head) === count($row) ? array_combine($head, $row) : [];
}

// ---------------------------------------------------------------------------
// Child mode: run one page method and print the statement log after it.
// ---------------------------------------------------------------------------
if ($topoIsChild) {
    $mode = $argv[2];
    $input = (array)json_decode((string)$argv[3], true);
    TopologyScopeHooks::$deny = !empty($input['_deny']);
    unset($input['_deny']);
    topoBoot((int)($input['_extra'] ?? 0));
    unset($input['_extra']);
    if ('pre' === ($input['_zone'] ?? '')) {
        // A boundary after the fixture's date: every row predates it.
        topoZone('2026-12-05 00:00:00');
    } elseif (!empty($input['_zone'])) {
        topoZone();
    }
    unset($input['_zone']);
    // What FOGPageManager::resetRequest() puts in $_POST on a GET: the
    // body of the last POST that exited before it was cleared.
    $replayed = (array)($input['_replayedPost'] ?? []);
    unset($input['_replayedPost']);
    register_shutdown_function(function () {
        echo TOPO_MARK . json_encode($GLOBALS['topoLog']) . "\n";
    });
    // A handler may end the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page = new NetworkManagement();
    if ('grid' === $mode) {
        $_POST = $input;
        $page->getnettopology();
    } elseif ('export' === $mode) {
        $_GET = $input;
        $_POST = $replayed;
        $page->nettopologyexport();
    } else {
        ob_start();
        $page->nettopology();
        echo ob_get_clean();
    }
    FogTestHarness::verdict(0);
}

/**
 * Run a page method in a child (it exits), and split its output from the
 * statement log.
 *
 * @param string $mode  grid, export or page
 * @param array  $input the request fields, plus _deny and _extra
 *
 * @return array [output, log]
 */
function topoChild($mode, array $input)
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' child ' . escapeshellarg($mode) . ' '
        . escapeshellarg(json_encode($input)) . ' 2>/dev/null';
    $out = (string)shell_exec($cmd);
    $at = strrpos($out, TOPO_MARK);
    if (false === $at) {
        return [$out, []];
    }
    return [
        substr($out, 0, $at),
        (array)json_decode(substr($out, $at + strlen(TOPO_MARK)), true),
    ];
}

/**
 * The logged statements that start with a prefix.
 */
function topoFind(array $log, $prefix)
{
    return array_values(array_filter($log, function ($e) use ($prefix) {
        return 0 === strpos($e[0], $prefix);
    }));
}

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';
$scope = TOPO_HOST . ' `hostNetworkNeighbor`.`hnnHostID` IN (12,13)';
$rowQ = 'SELECT `hostNetworkNeighbor`.`hnnID`';
$countQ = 'SELECT COUNT(*) AS `n`';

// ---------------------------------------------------------------------------
// 1. topology(), in process.
// ---------------------------------------------------------------------------
topoBoot();
$result = HostNetworkNeighborManager::topology([], $scope, '', [], 0, 25);
$log = $GLOBALS['topoLog'];
$rows = topoFind($log, $rowQ);
$counts = topoFind($log, $countQ);
$t->check(
    'topology() returns the rows, the filtered count and the total',
    6 === count($result['rows']) && 7 === $result['filtered'] && 7 === $result['total']
);
$t->check(
    'the scope fragment is ANDed into the row query and both counts',
    1 === count($rows) && 2 === count($counts)
        && false !== strpos($rows[0][0], 'WHERE (' . $scope . ')')
        && false !== strpos($counts[0][0], '(' . $scope . ')')
        && false !== strpos($counts[1][0], 'WHERE (' . $scope . ')')
);
$t->check(
    'the default order is Switch, then Port, then Host, then the row id',
    1 === preg_match(
        "/ORDER BY IF\(\(COALESCE.*?\) ASC, `hostNetworkNeighbor`\.`hnnPortID` ASC, `hosts`\.`hostName` ASC, `hostNetworkNeighbor`\.`hnnID` ASC LIMIT 0, 25$/",
        $rows[0][0]
    )
);
$t->check(
    'a null boundary adds no WHERE; the total counts the whole table',
    (function () {
        topoBoot();
        HostNetworkNeighborManager::topology([], null, '', [], 0, 10);
        $c = topoFind($GLOBALS['topoLog'], 'SELECT COUNT(*) AS `n`');
        return 'SELECT COUNT(*) AS `n` FROM `hostNetworkNeighbor`' === ($c[1][0] ?? '');
    })()
);
topoBoot();
HostNetworkNeighborManager::topology([], '1=0', '', [], 0, 10);
$log = $GLOBALS['topoLog'];
$t->check(
    "a deny-all boundary puts '1=0' in the row query and both counts",
    false !== strpos(topoFind($log, $rowQ)[0][0], 'WHERE (1=0)')
        && false !== strpos(topoFind($log, $countQ)[0][0], 'WHERE (1=0)')
        && false !== strpos(topoFind($log, $countQ)[1][0], 'WHERE (1=0)')
);

// Each filter: its SQL and its bound value, in the row query and the
// filtered count, with the same values bound to both.
$filter = function (array $filters, $search = '') use ($scope, $rowQ, $countQ) {
    topoBoot();
    HostNetworkNeighborManager::topology($filters, $scope, $search, [], 0, 10);
    $row = topoFind($GLOBALS['topoLog'], $rowQ)[0];
    $count = topoFind($GLOBALS['topoLog'], $countQ)[0];
    return [$row[0], $row[1], $count[0], $count[1]];
};
$notHeard = HostNetworkNeighborManager::notHeardSql('`hostNetworkNeighbor`');
// notHeardSql() lists the columns by hand. It must name exactly the
// columns of HostNetworkNeighbor::NEIGHBOR_FIELDS, or the SQL heard rule
// and hasNeighbor() drift apart when a field is added.
$nnColumns = (new \ReflectionClass(HostNetworkNeighbor::class))
    ->getDefaultProperties()['databaseFields'];
$wantColumns = array_map(
    function ($field) use ($nnColumns) {
        return $nnColumns[$field];
    },
    HostNetworkNeighbor::NEIGHBOR_FIELDS
);
preg_match_all('/`(hnn[A-Za-z]+)`/', $notHeard, $m);
$gotColumns = array_values(array_unique($m[1]));
sort($wantColumns);
sort($gotColumns);
$t->check(
    'notHeardSql names exactly the NEIGHBOR_FIELDS columns',
    $wantColumns === $gotColumns
);
// A bound date is N days before FOG's own now (FOGBase::niceDate(), in the
// FOG time zone), within two minutes.
$daysAgo = function ($days, $bound) {
    $want = \FOG\Base\FOGBase::niceDate()->modify(sprintf('-%d days', $days));
    $got = \DateTime::createFromFormat('Y-m-d H:i:s', $bound, $want->getTimezone());
    return false !== $got && abs($got->getTimestamp() - $want->getTimestamp()) < 120;
};
// The "Unknown switch" rows: no switch name and no chassis ID.
$noSwitch = "(COALESCE(`hostNetworkNeighbor`.`hnnChassisID`,'') = '' AND COALESCE(`hostNetworkNeighbor`.`hnnSysName`,'') = '')";
[$sql, $params, $csql, $cparams] = $filter(['switch' => 'chassis:00:11:22:33:44:55']);
$t->check(
    'Switch = a chassis ID: heard rows of that chassis, not the Unknown switch rows, bound',
    false !== strpos($sql, 'NOT ' . $notHeard . ' AND NOT ' . $noSwitch . ' AND `hostNetworkNeighbor`.`hnnChassisID` = :switch')
        && '00:11:22:33:44:55' === ($params[':switch'] ?? null)
        && $params === $cparams
        && false !== strpos($csql, ':switch')
);
[$sql, $params] = $filter(['switch' => 'none']);
$t->check(
    'Switch = No LLDP heard: rows that fail the SQL heard rule, nothing bound',
    false !== strpos($sql, ' AND ' . $notHeard . ' ORDER BY') && [] === $params
);
[$sql, $params, $csql] = $filter(['switch' => 'unknown']);
$t->check(
    'Switch = Unknown switch: heard rows with no name and no chassis ID, inside the boundary, nothing bound',
    false !== strpos($sql, 'WHERE (' . $scope . ') AND NOT ' . $notHeard . ' AND ' . $noSwitch . ' ORDER BY')
        && false !== strpos($csql, 'NOT ' . $notHeard . ' AND ' . $noSwitch)
        && [] === $params
);
$t->check(
    'the heard rule never compares an integer column with an empty string',
    false !== strpos($notHeard, '`hostNetworkNeighbor`.`hnnPVID` IS NULL')
        && false !== strpos($notHeard, '`hostNetworkNeighbor`.`hnnAutoneg` IS NULL')
        && false === strpos($notHeard, "`hnnPVID`,'')")
        && false === strpos($notHeard, "`hnnAutoneg`,'')")
        && 7 === substr_count($notHeard, "COALESCE(")
);
[$sql] = $filter(['switch' => 'bogus']);
$t->check('a Switch value with no known prefix gives zero rows', false !== strpos($sql, ' AND 1=0'));
[$sql, $params] = $filter(['vlan' => '30']);
$t->check(
    'VLAN: hnnPVID bound as an integer',
    false !== strpos($sql, '`hostNetworkNeighbor`.`hnnPVID` = :vlan') && 30 === ($params[':vlan'] ?? null)
);
[$sql, $params] = $filter(['speed' => '100']);
$t->check(
    'Link speed: hnnSpeed bound as an integer',
    false !== strpos($sql, '`hostNetworkNeighbor`.`hnnSpeed` = :speed') && 100 === ($params[':speed'] ?? null)
);
[$sql, $params] = $filter(['group' => '5']);
$t->check(
    'Group: membership in that group, with the group boundary inside the statement',
    false !== strpos(
        $sql,
        'EXISTS (SELECT 1 FROM `groupMembers` JOIN `groups` ON `groups`.`groupID` = `groupMembers`.`gmGroupID` '
        . 'WHERE `groupMembers`.`gmHostID` = `hostNetworkNeighbor`.`hnnHostID` '
        . 'AND `groupMembers`.`gmGroupID` = :group AND (' . TOPO_GROUP . ' `groups`.`groupID` IN (5)))'
    ) && 5 === ($params[':group'] ?? null)
);
[$sql, $params] = $filter(['group' => '9']);
$t->check(
    'Group: a group id outside the boundary is bound against the same boundary, so it matches nothing',
    9 === ($params[':group'] ?? null)
        && false !== strpos($sql, 'AND (' . TOPO_GROUP . ' `groups`.`groupID` IN (5)))')
);
[$sql, $params] = $filter(['scope' => '3']);
$t->check(
    'DHCP scope: a v4 lease of the MAC inside the scope range, computed in PHP',
    false !== strpos(
        $sql,
        "EXISTS (SELECT 1 FROM `networkLeases` WHERE `networkLeases`.`nlFamily` = 'v4' "
        . "AND `networkLeases`.`nlEngine` <> 'import' "
        . 'AND LOWER(`networkLeases`.`nlMAC`) = LOWER(`hostNetworkNeighbor`.`hnnMAC`) '
        . 'AND INET_ATON(`networkLeases`.`nlAddress`) BETWEEN :scopeLow AND :scopeHigh)'
    )
        && ip2long('10.0.30.0') === ($params[':scopeLow'] ?? null)
        && ip2long('10.0.30.255') === ($params[':scopeHigh'] ?? null)
);
[$sql, $params] = $filter(['scope' => '4']);
$t->check('DHCP scope: an unknown or IPv6 scope gives zero rows', false !== strpos($sql, ' AND 1=0') && [] === $params);
[$sql, $params] = $filter(['stale' => '30']);
$t->check(
    'Last seen: older than N days, bound as a date N days before now',
    false !== strpos($sql, '`hostNetworkNeighbor`.`hnnDate` < :staleBefore')
        && $daysAgo(30, (string)($params[':staleBefore'] ?? ''))
);
[$sql, $params] = $filter(['stale' => '45']);
$t->check('Last seen: a window not offered is ignored', false === strpos($sql, ':staleBefore') && [] === $params);
[$sql, $params] = $filter(['changed' => '7']);
$t->check(
    'Changed: the newest history row of the key started in the window, and the MAC has an older one',
    false !== strpos($sql, '`c`.`hncFirstSeen` >= :changedSince')
        && false !== strpos($sql, 'AND NOT EXISTS (SELECT 1 FROM `hostNetworkConnection` `n`')
        && false !== strpos($sql, '`n`.`hncLastSeen` > `c`.`hncLastSeen`')
        && false !== strpos($sql, '`o`.`hncMAC` = `c`.`hncMAC` AND `o`.`hncFirstSeen` < `c`.`hncFirstSeen`')
        && false !== strpos($sql, '`c`.`hncHeard` = IF(' . $notHeard . ',0,1)')
        && $daysAgo(7, (string)($params[':changedSince'] ?? ''))
);
[$sql, $params] = $filter([], 'Gi1/0_1%');
$t->check(
    'the search is bound once per column, LIKE-escaped',
    6 === count($params)
        && '%Gi1/0\\_1\\%%' === ($params[':search0'] ?? null)
        && false !== strpos($sql, '`hosts`.`hostName` LIKE :search0')
        && false !== strpos($sql, '`hostNetworkNeighbor`.`hnnPortDescr` LIKE :search5')
);
[$sql, $params] = $filter(['vlan' => '30', 'speed' => '100', 'switch' => 'none'], 'x');
$t->check(
    'filters and the search combine with AND',
    1 === preg_match('/WHERE \(.*?\) AND .*? AND `hostNetworkNeighbor`\.`hnnPVID` = :vlan AND `hostNetworkNeighbor`\.`hnnSpeed` = :speed AND \(`hosts`/', $sql)
        && 8 === count($params)
);
topoBoot();
HostNetworkNeighborManager::topology(
    [],
    $scope,
    '',
    [['hostName', 'desc'], ['hnnID; DROP TABLE hosts', 'asc'], ['date', 'sideways']],
    40,
    -1
);
$sql = topoFind($GLOBALS['topoLog'], $rowQ)[0][0];
$t->check(
    'the order comes from an allow-list; -1 is no LIMIT',
    1 === preg_match('/ORDER BY `hosts`\.`hostName` DESC, `hostNetworkNeighbor`\.`hnnDate` ASC, `hostNetworkNeighbor`\.`hnnID` ASC$/', $sql)
        && false === strpos($sql, 'DROP')
        && false === strpos($sql, 'LIMIT')
);

// ---------------------------------------------------------------------------
// 2. The option lists, in process.
// ---------------------------------------------------------------------------
topoBoot();
$options = HostNetworkNeighborManager::topologyOptions($scope);
$log = $GLOBALS['topoLog'];
$hostLists = array_values(array_filter($log, function ($e) {
    return false !== strpos($e[0], 'FROM `hostNetworkNeighbor`');
}));
$t->check(
    'the switch, Unknown switch, VLAN and speed lists each carry the host boundary',
    4 === count($hostLists)
        && 4 === count(array_filter($hostLists, function ($e) use ($scope) {
            return false !== strpos($e[0], ' AND (' . $scope . ')');
        }))
);
$groupQ = array_values(array_filter($log, function ($e) {
    return 0 === strpos($e[0], 'SELECT `groups`.`groupID`');
}));
$t->check(
    'the group list carries the group boundary',
    1 === count($groupQ)
        && false !== strpos($groupQ[0][0], 'WHERE (' . TOPO_GROUP . ' `groups`.`groupID` IN (5))')
);
$t->check(
    'the switch list is heard rows only, grouped by chassis ID, with a host count',
    false !== strpos($hostLists[0][0], 'WHERE NOT ' . $notHeard)
        && false !== strpos($hostLists[0][0], 'COUNT(DISTINCT `hostNetworkNeighbor`.`hnnHostID`) AS `hosts`')
        && false !== strpos($hostLists[0][0], 'GROUP BY `hostNetworkNeighbor`.`hnnChassisID`')
        && false !== strpos($hostLists[0][0], 'WHERE NOT ' . $notHeard . ' AND NOT ' . $noSwitch)
);
$t->check(
    'the Unknown switch option counts the heard rows with no name and no chassis ID',
    0 === strpos($hostLists[1][0], 'SELECT COUNT(DISTINCT `hostNetworkNeighbor`.`hnnHostID`) AS `hosts`')
        && false !== strpos($hostLists[1][0], 'WHERE NOT ' . $notHeard . ' AND ' . $noSwitch . ' AND (' . $scope . ')')
);
$t->check(
    'switch labels: the name and the host count, or the chassis ID; then Unknown switch, then No LLDP heard',
    [
        ['value' => 'chassis:00:11:22:33:44:55', 'label' => 'SW-C0936 (2 hosts)'],
        ['value' => 'chassis:aa:bb:cc:dd:ee:ff', 'label' => 'aa:bb:cc:dd:ee:ff (1 hosts)'],
        ['value' => 'chassis:evil', 'label' => '<script>x</script> (1 hosts)'],
        ['value' => 'unknown', 'label' => 'Unknown switch (1 hosts)'],
        ['value' => 'none', 'label' => 'No LLDP heard'],
    ] === $options['switches']
);
$t->check(
    'VLAN, speed, group and v4 scope options',
    [['value' => '30', 'label' => '30'], ['value' => '40', 'label' => '40']] === $options['vlans']
        && [['value' => '100', 'label' => '100 Mbps'], ['value' => '1000', 'label' => '1000 Mbps']] === $options['speeds']
        && [['value' => '5', 'label' => 'Lab C0936']] === $options['groups']
        && [['value' => '3', 'label' => 'C0936 (10.0.30.0/24)']] === $options['scopes']
);
topoBoot();
HostNetworkNeighborManager::topologyOptions('1=0');
$t->check(
    "a deny-all boundary puts '1=0' in each host-derived list",
    4 === count(array_filter($GLOBALS['topoLog'], function ($e) {
        return false !== strpos($e[0], 'FROM `hostNetworkNeighbor`')
            && false !== strpos($e[0], ' AND (1=0)');
    }))
);

// ---------------------------------------------------------------------------
// 3. getnettopology(), run for real in a child.
// ---------------------------------------------------------------------------
[$out, $log] = topoChild('grid', [
    'draw' => '4',
    'start' => '0',
    'length' => '-1',
    'columns' => [['data' => 'switch'], ['data' => 'port'], ['data' => 'hostName']],
    'order' => [['column' => '1', 'dir' => 'desc']],
    'search' => ['value' => 'C0936'],
    'topoSpeed' => '100',
    'topoGroup' => '5',
]);
$json = json_decode($out, true);
$rows = topoFind($log, $rowQ);
$byId = [];
foreach ($json['data'] ?? [] as $r) {
    $byId[$r['id']] = $r;
}
$t->check(
    'getnettopology() answers DataTables JSON with both counts',
    4 === ($json['draw'] ?? null) && 7 === ($json['recordsTotal'] ?? null)
        && 7 === ($json['recordsFiltered'] ?? null) && 6 === count($byId)
);
$t->check(
    'getnettopology() puts the site boundary of the acting user in the row query and both counts',
    1 === count($rows)
        && false !== strpos($rows[0][0], 'WHERE (' . $scope . ')')
        && 2 === count(array_filter(topoFind($log, $countQ), function ($e) use ($scope) {
            return false !== strpos($e[0], '(' . $scope . ')');
        }))
);
$t->check(
    'getnettopology() passes the filters, the search and the order, and caps length at MAX_ROWS',
    100 === ($rows[0][1][':speed'] ?? null)
        && 5 === ($rows[0][1][':group'] ?? null)
        && '%C0936%' === ($rows[0][1][':search0'] ?? null)
        && false !== strpos($rows[0][0], 'ORDER BY `hostNetworkNeighbor`.`hnnPortID` DESC')
        && false !== strpos($rows[0][0], 'LIMIT 0, ' . FOGManagerController::MAX_ROWS)
);
$t->check(
    'the example row shows each grid column',
    [
        'id' => 1, 'switch' => 'SW-C0936', 'port' => 'Gi1/0/1', 'hostID' => 12,
        'hostName' => 'C0936-01', 'interface' => 'eth0', 'mac' => 'aa:bb:cc:00:00:01',
        'portDescr' => '', 'vlan' => '30', 'speed' => '1000 Mbps', 'duplex' => 'full',
        'date' => '2026-12-01 09:00:00',
    ] === array_diff_key($byId[1] ?? [], ['date__display' => 1])
        && is_string($byId[1]['date__display'] ?? null)
);
$t->check(
    'a row that heard nothing shows No LLDP heard; an Autoneg-0-only row is heard, as Unknown switch',
    'No LLDP heard' === ($byId[3]['switch'] ?? null)
        && 'Unknown switch' === ($byId[4]['switch'] ?? null)
        && HostNetworkNeighbor::hasNeighbor(['autoneg' => '0'])
);
$t->check(
    'switchLabel(): No LLDP heard, the name, the chassis ID, else Unknown switch; a history row uses its heard flag',
    'No LLDP heard' === HostNetworkNeighbor::switchLabel(['sysName' => '', 'chassisID' => ''])
        && 'SW-A' === HostNetworkNeighbor::switchLabel(['sysName' => 'SW-A', 'chassisID' => '00:11'])
        && '00:11' === HostNetworkNeighbor::switchLabel(['sysName' => '', 'chassisID' => '00:11'])
        && 'Unknown switch' === HostNetworkNeighbor::switchLabel(['autoneg' => '0'])
        && 'No LLDP heard' === HostNetworkNeighbor::switchLabel(['heard' => '0', 'sysName' => 'SW-A'])
        && 'Unknown switch' === HostNetworkNeighbor::switchLabel(['heard' => '1', 'sysName' => '', 'chassisID' => ''])
        && 'SW-A' === HostNetworkNeighbor::switchLabel(['heard' => '1', 'sysName' => 'SW-A', 'chassisID' => ''])
);
$t->check(
    'Switch shows the chassis ID when the name is empty, and passes markup through as data',
    'aa:bb:cc:dd:ee:ff' === ($byId[6]['switch'] ?? null)
        && '=HYPERLINK("x")' === ($byId[5]['switch'] ?? null)
);
[$out, $log] = topoChild('grid', ['draw' => '1', 'start' => '0', 'length' => '10', '_deny' => 1]);
$t->check(
    "getnettopology() with a deny-all boundary sends '1=0' to the row query and both counts",
    false !== strpos(topoFind($log, $rowQ)[0][0] ?? '', 'WHERE (1=0)')
        && 2 === count(array_filter(topoFind($log, $countQ), function ($e) {
            return false !== strpos($e[0], '(1=0)');
        }))
);

// ---------------------------------------------------------------------------
// 4. The page, rendered in a child: the option lists carry the boundary and
// are escaped.
// ---------------------------------------------------------------------------
[$out, $log] = topoChild('page', []);
$t->check(
    'the page builds its filter lists inside the host boundary',
    4 === count(array_filter($log, function ($e) use ($scope) {
        return false !== strpos($e[0], 'FROM `hostNetworkNeighbor`')
            && false !== strpos($e[0], ' AND (' . $scope . ')');
    }))
);
$t->check(
    'the page escapes a switch name in the filter list and renders the grid',
    false !== strpos($out, '&lt;script&gt;x&lt;/script&gt; (1 hosts)')
        && false === strpos($out, '<script>x</script>')
        && false !== strpos($out, 'id="nettopology-table"')
        && false !== strpos($out, 'name="topoSwitch"')
        && false !== strpos($out, 'value="none"')
);

// ---------------------------------------------------------------------------
// 5. nettopologyexport(), run for real in a child.
// ---------------------------------------------------------------------------
$extra = FOGManagerController::MAX_ROWS + 5;
[$out, $log] = topoChild('export', [
    'topoSpeed' => '100',
    'search' => 'C0936',
    '_extra' => $extra,
]);
$lines = array_values(array_filter(
    explode("\n", str_replace("\xEF\xBB\xBF", '', $out)),
    function ($line) {
        return '' !== $line;
    }
));
$csv = array_map('str_getcsv', $lines);
$rows = topoFind($log, $rowQ);
$t->check(
    'the export header row is the grid column titles',
    ['Switch', 'Port', 'Host', 'Interface', 'MAC', 'Port description', 'VLAN', 'Link speed', 'Duplex', 'Last seen']
        === ($csv[0] ?? null)
);
$t->check(
    'the export writes every row, past MAX_ROWS, with no LIMIT',
    count($csv) === 1 + 6 + $extra
        && 1 === count($rows)
        && false === strpos($rows[0][0], 'LIMIT')
);
$t->check(
    'the export query carries the site boundary, the filters and the search',
    false !== strpos($rows[0][0], 'WHERE (' . $scope . ')')
        && 100 === ($rows[0][1][':speed'] ?? null)
        && '%C0936%' === ($rows[0][1][':search0'] ?? null)
);
$t->check(
    'the example row as the brief writes it; Host is the name as text',
    ['SW-C0936', 'Gi1/0/2', 'C0936-02', 'eth0', 'aa:bb:cc:00:00:02', '', '30', '100 Mbps', 'full', '2026-12-01 09:00:00']
        === ($csv[2] ?? null)
);
$t->check(
    'a hostile switch name gets a leading quote; a plain negative number does not',
    "'=HYPERLINK(\"x\")" === ($csv[5][0] ?? null) && '-12' === ($csv[5][5] ?? null)
);
// The grid's POST exits before FOGPageManager clears its saved body, so the
// next GET (the export link) arrives with that body replayed into $_POST.
// Seen in the lab: the VLAN 30 export wrote all six rows.
[$out, $log] = topoChild('export', [
    'topoVlan' => '30',
    'search' => 'C0936',
    '_replayedPost' => [
        'topoVlan' => '',
        'topoSpeed' => '1000',
        'search' => ['value' => '', 'regex' => 'false'],
    ],
]);
$rows = topoFind($log, $rowQ);
$t->check(
    "the export reads its own link's filters and search, not a replayed grid POST",
    1 === count($rows)
        && 30 === ($rows[0][1][':vlan'] ?? null)
        && !array_key_exists(':speed', $rows[0][1])
        && '%C0936%' === ($rows[0][1][':search0'] ?? null)
);
[$out, $log] = topoChild('export', ['_deny' => 1]);
$t->check(
    "the export with a deny-all boundary sends '1=0' to its query",
    false !== strpos(topoFind($log, $rowQ)[0][0] ?? '', 'WHERE (1=0)')
);

// ---------------------------------------------------------------------------
// 6. The gate: the three subs resolve to settings.view, through the network
// node's default, and Authorization.php has no entry for them.
// ---------------------------------------------------------------------------
$auth = (string)file_get_contents($web . '/src/Auth/Authorization.php');
$t->check(
    'nettopology, getnettopology and nettopologyexport resolve to settings.view',
    'settings.view' === \FOG\Auth\Authorization::resolvePagePermission('network', 'nettopology', false)
        && 'settings.view' === \FOG\Auth\Authorization::resolvePagePermission('network', 'getnettopology', true)
        && 'settings.view' === \FOG\Auth\Authorization::resolvePagePermission('network', 'nettopologyexport', false)
        && false === strpos($auth, 'nettopology')
);
$netSrc = (string)file_get_contents($web . '/src/Pages/NetworkManagement.php');
$t->check(
    'the export checks settings.view again, and the feed checks the session and CSRF',
    1 === preg_match(
        "/function nettopologyexport\(\)\s*\{\s*self::is_authorized\(\);\s*if \(Authorization::refuses\('settings\.view'\)\)/",
        $netSrc
    )
        && 1 === preg_match("/function getnettopology\(\)\s*\{\s*self::checkAuthAndCSRF\(\);/", $netSrc)
);

// ---------------------------------------------------------------------------
// 7. The scripts escape every column.
// ---------------------------------------------------------------------------
$js = (string)file_get_contents($web . '/management/js/fog/network/fog.network.nettopology.js');
preg_match("/columns: \[(.*?)\n    \]/s", $js, $m);
$block = $m[1] ?? '';
preg_match_all("/\\\$\.escapedColumn\('(\w+)'\)/", $block, $cols);
$t->check(
    'the topology grid escapes every column but the Host link, in grid order',
    ['switch', 'port', 'interface', 'mac', 'portDescr', 'vlan', 'speed', 'duplex', 'date'] === $cols[1]
        && 1 === substr_count($block, 'render:')
);
$t->check(
    'the Host link escapes the name and casts the id',
    1 === preg_match(
        "/data: 'hostName',\s*render: function\(d, t, row\) \{.*?parseInt\(row\.hostID, 10\) \|\| 0;.*?\\\$\.escapeHtml\(d === null \? '' : String\(d\)\)/s",
        $block
    )
);
// Each grid column sorts. The grid sends a column's data name, so a name
// topology() does not know drops the sort and keeps the default order.
preg_match_all("/(?:escapedColumn\('|data: ')(\w+)'/", $block, $dataNames);
$unsorted = [];
foreach ($dataNames[1] as $name) {
    topoBoot();
    HostNetworkNeighborManager::topology([], $scope, '', [[$name, 'desc']], 0, 25);
    $sql = (string)(topoFind($GLOBALS['topoLog'], $rowQ)[0][0] ?? '');
    // The default order is all ASC, so a DESC before the row id is this sort.
    if (1 !== preg_match('/ DESC, `hostNetworkNeighbor`\.`hnnID` ASC LIMIT 0, 25$/', $sql)) {
        $unsorted[] = $name;
    }
}
$t->check(
    'every grid column sorts by its own data name: ' . implode(', ', $unsorted),
    10 === count($dataNames[1]) && [] === $unsorted
);
$t->check(
    'the grid is server-side with no rowGroup, Switch-Port-Host order, and no Excel button',
    false !== strpos($js, 'serverSide: true')
        && 0 === preg_match('/^\s*rowGroup\s*:/m', $js)
        && false !== strpos($js, "order: [[0, 'asc'], [1, 'asc'], [2, 'asc']]")
        && false !== strpos($js, "reportButton('copy')")
        && false !== strpos($js, "reportButton('csv')")
        && false === strpos($js, "'excel'")
        && false !== strpos($js, "sub = 'nettopologyexport'")
);
$hostJs = (string)file_get_contents($web . '/management/js/fog/host/fog.host.edit.js');
$hblock = '';
if (preg_match(
    "/\\\$\('#host-netconnection-table'\)\.registerTable\(null, \{(.*?)\n    \}\);/s",
    $hostJs,
    $m
)) {
    $hblock = $m[1];
}
preg_match_all("/\\\$\.escapedColumn\('(\w+)'\)/", $hblock, $cols);
$t->check(
    'the Connection history grid escapes every column, newest first',
    ['interface', 'mac', 'switch', 'portID', 'portDescr', 'vlan', 'speed', 'firstSeen', 'lastSeen'] === $cols[1]
        && false === strpos($hblock, 'render:')
        && false !== strpos($hblock, "[8, 'desc']")
        && false !== strpos($hblock, '&sub=getNetworkConnectionHistory&id=')
);
$hostSrc = (string)file_get_contents($web . '/src/Pages/HostManagement.php');
$t->check(
    'the history feed takes the host id from the loaded host only',
    1 === preg_match(
        '/function getNetworkConnectionHistory\(\).*?\$hostID = \(int\)\$this->obj->get\(\'id\'\);'
        . '.*?sprintf\(\'`hostNetworkConnection`\.`hncHostID` = %d\', \$hostID\)/s',
        $hostSrc
    )
);

// ---------------------------------------------------------------------------
// 8. The discovery date in the viewer's zone (#2557). Past the boundary,
// hnnDate is stored in UTC. The Topology grid, its export and the host tab
// all show it in the viewer's zone, as every other date on a page. The
// fixture's 2026-12-01 09:00:00 UTC is 03:00:00 in Chicago (CST).
// ---------------------------------------------------------------------------
[$out] = topoChild('grid', ['draw' => '1', 'start' => '0', 'length' => '10', '_zone' => 1]);
$zoned = [];
foreach ((array)(json_decode($out, true)['data'] ?? []) as $r) {
    $zoned[$r['id']] = $r;
}
$t->check(
    'getnettopology() shows the discovery date in the viewer\'s zone, not UTC',
    '2026-12-01 03:00:00' === ($zoned[1]['date'] ?? null)
);
[$out] = topoChild('export', ['_zone' => 1]);
$t->check(
    'the export writes the discovery date in the viewer\'s zone, as the grid shows it',
    '2026-12-01 03:00:00' === (topoCsvFirstRow($out)['Last seen'] ?? null)
);
$saved = topoZone();
$t->check(
    'the host Network Discovery tab converts hnnDate the same way (displayDates())',
    '2026-12-01 03:00:00' === (FOGManagerController::displayDates(
        [['date' => '2026-12-01 09:00:00']],
        'hostNetworkNeighbor',
        [['db' => 'hnnDate', 'dt' => 'date']]
    )[0]['date'] ?? null)
);
$t->check(
    'a date after the boundary carries no unadjusted flag',
    !array_key_exists('date__unadjusted', $zoned[1] ?? [])
);
topoZoneRestore($saved);

// A date before the boundary: shown as written, and flagged with the note,
// as displayDates() flags it on the host tab. The fixture's date predates a
// boundary of 2026-12-05.
[$out] = topoChild('grid', ['draw' => '1', 'start' => '0', 'length' => '10', '_zone' => 'pre']);
$json = (array)json_decode($out, true);
$pre = [];
foreach ((array)($json['data'] ?? []) as $r) {
    $pre[$r['id']] = $r;
}
$saved = topoZone('2026-12-05 00:00:00');
$note = FOGManagerController::unadjustedNote();
topoZoneRestore($saved);
$t->check(
    'getnettopology() flags a pre-boundary date with date__unadjusted and sends the note',
    '2026-12-01 09:00:00' === ($pre[1]['date'] ?? null)
        && true === ($pre[1]['date__unadjusted'] ?? null)
        && '' !== $note
        && $note === ($json['_unadjustednote'] ?? null)
);
[$out] = topoChild('export', ['_zone' => 'pre']);
$preRow = topoCsvFirstRow($out);
$t->check(
    'the export writes a pre-boundary date as a plain value, with no marker and no extra column',
    '2026-12-01 09:00:00' === ($preRow['Last seen'] ?? null)
        && 10 === count($preRow)
);

$t->finish();
