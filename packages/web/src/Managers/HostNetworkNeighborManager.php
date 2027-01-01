<?php
/**
 * The hostNetworkNeighbor manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Auth\Authorization;
use FOG\Base\FOGManagerController;
use FOG\Items\HostNetworkConnection;
use FOG\Items\HostNetworkNeighbor;
use FOG\Net\NetworkScopes;

/**
 * The hostNetworkNeighbor manager.
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostNetworkNeighborManager extends FOGManagerController
{
    /**
     * The Switch filter value that matches the rows that heard no LLDP.
     */
    const SWITCH_NONE = 'none';
    /**
     * The prefix of a Switch filter value that names a chassis ID. The
     * chassis ID is switch text, so it cannot collide with SWITCH_NONE.
     */
    const SWITCH_PREFIX = 'chassis:';
    /**
     * The Switch filter value that matches the heard rows with no switch
     * name and no chassis ID: HostNetworkNeighbor::switchLabel() shows them
     * as "Unknown switch". Not prefixed, so no chassis ID can collide.
     */
    const SWITCH_UNKNOWN = 'unknown';
    /**
     * The Last seen (stale) windows the Topology page offers, in days.
     */
    const STALE_DAYS = [7, 30, 90];
    /**
     * The Changed windows the Topology page offers, in days.
     */
    const CHANGED_DAYS = [7, 30];
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hostNetworkNeighbor';
    /**
     * Replace the network discovery rows of one host with a new report.
     *
     * The delete and the inserts run in one transaction, so a reader never
     * sees the host with no rows, and a failed insert keeps the old report.
     * The connection history is written in the same transaction, before the
     * delete, so a failed history write keeps the old report and the old
     * history too.
     *
     * @param int    $hostID the host id
     * @param array  $rows   the rows, keyed by common name
     * @param string $date   the report date, Y-m-d H:i:s
     *
     * @return void
     */
    public static function replaceForHost(int $hostID, array $rows, string $date)
    {
        self::$DB->transaction(
            function () use ($hostID, $rows, $date) {
                self::_recordHistory($hostID, $rows, $date);
                self::$DB->query(
                    'DELETE FROM `hostNetworkNeighbor` WHERE `hnnHostID` = :host',
                    [],
                    [':host' => $hostID]
                );
                foreach ($rows as $row) {
                    $Item = new HostNetworkNeighbor();
                    foreach ($row as $field => $value) {
                        $Item->set($field, $value);
                    }
                    $Item->set('hostID', $hostID);
                    $Item->set('date', $date);
                    if (!$Item->save()) {
                        throw new \RuntimeException(
                            'network neighbor row save failed'
                        );
                    }
                }
            }
        );
    }
    /**
     * The connection key of a row: the lower-case MAC, the heard flag, the
     * chassis ID and the port ID. Takes a row keyed by common name.
     *
     * @param array $row the row
     *
     * @return string
     */
    public static function connectionKey(array $row): string
    {
        return implode(
            "\0",
            [
                strtolower((string)($row['mac'] ?? '')),
                HostNetworkNeighbor::hasNeighbor($row) ? '1' : '0',
                (string)($row['chassisID'] ?? ''),
                (string)($row['portID'] ?? '')
            ]
        );
    }
    /**
     * Write the connection history of one report (#2477).
     *
     * Runs inside replaceForHost()'s transaction, before the delete. A key
     * that is in the host's current rows and in the new report extends its
     * newest history row. Any other key in the new report adds a row. A key
     * that is not in the new report gets no write, so its row keeps its
     * last lastSeen. Two new rows with one key write once, from the first.
     *
     * @param int    $hostID the host id
     * @param array  $rows   the new rows, keyed by common name
     * @param string $date   the report date, Y-m-d H:i:s
     *
     * @throws \RuntimeException when a history row cannot be saved
     *
     * @return void
     */
    private static function _recordHistory(int $hostID, array $rows, string $date)
    {
        // Common names, so a row can go to hasNeighbor() as it is.
        $current = (array)self::$DB->query(
            'SELECT `hnnMAC` AS `mac`,`hnnProtocol` AS `protocol`,'
            . '`hnnChassisID` AS `chassisID`,`hnnSysName` AS `sysName`,'
            . '`hnnMgmtIP` AS `mgmtIP`,`hnnPortID` AS `portID`,'
            . '`hnnPortDescr` AS `portDescr`,`hnnPVID` AS `pvid`,'
            . '`hnnVLANs` AS `vlans`,`hnnAutoneg` AS `autoneg` '
            . 'FROM `hostNetworkNeighbor` WHERE `hnnHostID` = :host',
            [],
            [':host' => $hostID]
        )->fetch('', 'fetch_all')->get();
        $currentKeys = [];
        foreach ($current as $row) {
            if (is_array($row)) {
                $currentKeys[self::connectionKey($row)] = true;
            }
        }
        $written = [];
        foreach ($rows as $row) {
            $key = self::connectionKey($row);
            if (isset($written[$key])) {
                continue;
            }
            $written[$key] = true;
            $mac = strtolower((string)($row['mac'] ?? ''));
            $heard = HostNetworkNeighbor::hasNeighbor($row) ? 1 : 0;
            $chassisID = (string)($row['chassisID'] ?? '');
            $portID = (string)($row['portID'] ?? '');
            $historyID = 0;
            if (isset($currentKeys[$key])) {
                $found = (array)self::$DB->query(
                    'SELECT `hncID` FROM `hostNetworkConnection` '
                    . 'WHERE `hncHostID` = :host AND `hncMAC` = :mac '
                    . 'AND `hncHeard` = :heard '
                    . 'AND `hncChassisID` = :chassis '
                    . 'AND `hncPortID` = :port '
                    . 'ORDER BY `hncLastSeen` DESC, `hncID` DESC LIMIT 1',
                    [],
                    [
                        ':host' => $hostID,
                        ':mac' => $mac,
                        ':heard' => $heard,
                        ':chassis' => $chassisID,
                        ':port' => $portID
                    ]
                )->fetch('', 'fetch_all')->get();
                $first = reset($found);
                $historyID = is_array($first) ? (int)($first['hncID'] ?? 0) : 0;
            }
            if ($historyID > 0) {
                // The same connection: move lastSeen, and update the fields
                // that change in place on the same switch and port.
                self::$DB->query(
                    'UPDATE `hostNetworkConnection` SET '
                    . '`hncLastSeen` = :seen, `hncInterface` = :interface, '
                    . '`hncSysName` = :sysName, `hncPortDescr` = :portDescr, '
                    . '`hncPVID` = :pvid, `hncVLANs` = :vlans, '
                    . '`hncSpeed` = :speed WHERE `hncID` = :id',
                    [],
                    [
                        ':seen' => $date,
                        ':interface' => (string)($row['interface'] ?? ''),
                        ':sysName' => (string)($row['sysName'] ?? ''),
                        ':portDescr' => (string)($row['portDescr'] ?? ''),
                        ':pvid' => $row['pvid'] ?? null,
                        ':vlans' => (string)($row['vlans'] ?? ''),
                        ':speed' => $row['speed'] ?? null,
                        ':id' => $historyID
                    ]
                );
                continue;
            }
            $Item = new HostNetworkConnection();
            $Item->set('hostID', $hostID)
                ->set('interface', (string)($row['interface'] ?? ''))
                ->set('mac', $mac)
                ->set('heard', $heard)
                ->set('chassisID', $chassisID)
                ->set('sysName', (string)($row['sysName'] ?? ''))
                ->set('portID', $portID)
                ->set('portDescr', (string)($row['portDescr'] ?? ''))
                ->set('pvid', $row['pvid'] ?? null)
                ->set('vlans', (string)($row['vlans'] ?? ''))
                ->set('speed', $row['speed'] ?? null)
                ->set('firstSeen', $date)
                ->set('lastSeen', $date);
            if (!$Item->save()) {
                throw new \RuntimeException(
                    'network connection history save failed'
                );
            }
        }
    }
    /**
     * The SQL heard rule, negated: true for a row that heard no LLDP.
     *
     * A row is NOT heard when each text column of
     * HostNetworkNeighbor::NEIGHBOR_FIELDS is '' or NULL and each integer
     * column IS NULL. An integer 0 is heard, as in hasNeighbor(). An integer
     * column is never compared with '': in MySQL 0 = '' is true.
     * network-topology.test.php checks that these columns stay the
     * NEIGHBOR_FIELDS columns.
     *
     * @param string $table the backticked table or alias of the row
     *
     * @return string
     */
    public static function notHeardSql(string $table): string
    {
        $parts = [];
        foreach (['hnnProtocol', 'hnnChassisID', 'hnnSysName', 'hnnMgmtIP',
            'hnnPortID', 'hnnPortDescr', 'hnnVLANs'] as $column
        ) {
            $parts[] = sprintf("COALESCE(%s.`%s`,'') = ''", $table, $column);
        }
        foreach (['hnnPVID', 'hnnAutoneg'] as $column) {
            $parts[] = sprintf('%s.`%s` IS NULL', $table, $column);
        }
        return '(' . implode(' AND ', $parts) . ')';
    }
    /**
     * The SQL to sort by the text of HostNetworkNeighbor::switchLabel(). The
     * rows with "No LLDP heard" come first, then those with "Unknown switch".
     *
     * @param string $notHeard the SQL that is true for a row that heard no LLDP
     * @param string $prefix   the column prefix of the table, 'hnn' or 'hnc'
     *
     * @return string
     */
    public static function switchSortSql(string $notHeard, string $prefix): string
    {
        return sprintf(
            "IF(%s,'',CONCAT('1',IF(`%2\$sSysName` = '',`%2\$sChassisID`,`%2\$sSysName`)))",
            $notHeard,
            $prefix
        );
    }
    /**
     * The SQL to sort by the text of HostNetworkNeighbor::vlanLabel(): by the
     * first VLAN as a number, then by the text.
     *
     * @param string $prefix the column prefix of the table, 'hnn' or 'hnc'
     *
     * @return string
     */
    public static function vlanSortSql(string $prefix): string
    {
        return sprintf(
            "CONCAT(LPAD(COALESCE(`%1\$sPVID`,`%1\$sVLANs`)+0,5,' '),' ',"
            . "CONCAT_WS(' ',`%1\$sPVID`,NULLIF(`%1\$sVLANs`,'')))",
            $prefix
        );
    }
    /**
     * True for a row with no switch name and no chassis ID. With NOT
     * notHeardSql() it is the "Unknown switch" row of switchLabel().
     *
     * @param string $table the backticked table or alias of the row
     *
     * @return string
     */
    private static function _noSwitchSql(string $table): string
    {
        return sprintf(
            "(COALESCE(%1\$s.`hnnChassisID`,'') = '' AND COALESCE(%1\$s.`hnnSysName`,'') = '')",
            $table
        );
    }
    /**
     * The SQL that topology() sorts each column by, keyed by the grid's own
     * column data names. The grid can group its rows by each of them (#4303).
     *
     * @return array
     */
    public static function topologySorts(): array
    {
        $t = '`hostNetworkNeighbor`';
        return [
            'switch' => self::switchSortSql(self::notHeardSql($t), 'hnn'),
            'port' => $t . '.`hnnPortID`',
            'hostName' => '`hosts`.`hostName`',
            'interface' => $t . '.`hnnInterface`',
            'mac' => $t . '.`hnnMAC`',
            'portDescr' => $t . '.`hnnPortDescr`',
            'vlan' => self::vlanSortSql('hnn'),
            'speed' => $t . '.`hnnSpeed`',
            'duplex' => $t . '.`hnnDuplex`',
            'date' => $t . '.`hnnDate`'
        ];
    }
    /**
     * The rows of the Network Topology page (#2477), one per (interface,
     * neighbor), with the host name.
     *
     * Hand-written SQL rather than complex(): every user value is a bound
     * parameter, and complex() takes no extra bindings and caps every
     * request at MAX_ROWS. The export needs every row.
     *
     * $scopeWhere is Authorization::scopedObjectWhere('host',
     * '`hostNetworkNeighbor`.`hnnHostID`'). It is ANDed into the row query
     * and both counts. Null means no boundary; '1=0' means no rows.
     *
     * $filters: switch (SWITCH_NONE, SWITCH_UNKNOWN, or SWITCH_PREFIX and a
     * chassis ID),
     * vlan (a PVID), speed (Mbps), group (a group id; only a group inside the
     * user's group boundary matches), scope (a v4 networkScopes id), stale
     * (one of STALE_DAYS) and changed (one of CHANGED_DAYS). Empty is any.
     *
     * @param array       $filters    the filters, keyed as above
     * @param string|null $scopeWhere the host site boundary
     * @param string      $search     the search text
     * @param array       $order      [column, 'asc'|'desc'] pairs
     * @param int         $start      the first row
     * @param int         $length     the row count, -1 for no LIMIT
     *
     * @return array ['rows' => array, 'filtered' => int, 'total' => int]
     */
    public static function topology(
        array $filters,
        $scopeWhere,
        string $search,
        array $order,
        int $start,
        int $length
    ): array {
        $t = '`hostNetworkNeighbor`';
        $scope = null === $scopeWhere ? [] : ['(' . $scopeWhere . ')'];
        $where = $scope;
        $params = [];
        $notHeard = self::notHeardSql($t);

        $switch = (string)($filters['switch'] ?? '');
        if (self::SWITCH_NONE === $switch) {
            $where[] = $notHeard;
        } elseif (self::SWITCH_UNKNOWN === $switch) {
            $where[] = 'NOT ' . $notHeard;
            $where[] = self::_noSwitchSql($t);
        } elseif (0 === strpos($switch, self::SWITCH_PREFIX)) {
            $where[] = 'NOT ' . $notHeard;
            // An "Unknown switch" row also has an empty chassis ID; it has
            // its own option.
            $where[] = 'NOT ' . self::_noSwitchSql($t);
            $where[] = $t . '.`hnnChassisID` = :switch';
            $params[':switch'] = substr($switch, strlen(self::SWITCH_PREFIX));
        } elseif ('' !== $switch) {
            $where[] = '1=0';
        }
        $vlan = (string)($filters['vlan'] ?? '');
        if ('' !== $vlan) {
            $where[] = $t . '.`hnnPVID` = :vlan';
            $params[':vlan'] = (int)$vlan;
        }
        $speed = (string)($filters['speed'] ?? '');
        if ('' !== $speed) {
            $where[] = $t . '.`hnnSpeed` = :speed';
            $params[':speed'] = (int)$speed;
        }
        $group = (int)($filters['group'] ?? 0);
        if ($group > 0) {
            // The group boundary is in the statement, so a posted group id
            // outside it gives zero rows.
            $groupScope = Authorization::scopedObjectWhere(
                'group',
                '`groups`.`groupID`'
            );
            $where[] = 'EXISTS (SELECT 1 FROM `groupMembers` '
                . 'JOIN `groups` ON `groups`.`groupID` = `groupMembers`.`gmGroupID` '
                . 'WHERE `groupMembers`.`gmHostID` = ' . $t . '.`hnnHostID` '
                . 'AND `groupMembers`.`gmGroupID` = :group'
                . (null === $groupScope ? '' : ' AND (' . $groupScope . ')')
                . ')';
            $params[':group'] = $group;
        }
        $scopeID = (int)($filters['scope'] ?? 0);
        if ($scopeID > 0) {
            $range = self::_scopeRange($scopeID);
            if (null === $range) {
                $where[] = '1=0';
            } else {
                $where[] = 'EXISTS (SELECT 1 FROM `networkLeases` '
                    . "WHERE `networkLeases`.`nlFamily` = 'v4' "
                    // A scope is one of FOG's own DHCP scopes; a lease an
                    // external server pushed is not in it.
                    . "AND `networkLeases`.`nlEngine` <> '"
                    . NetworkLeaseManager::ENGINE_IMPORT . "' "
                    . 'AND LOWER(`networkLeases`.`nlMAC`) = LOWER(' . $t . '.`hnnMAC`) '
                    . 'AND INET_ATON(`networkLeases`.`nlAddress`) '
                    . 'BETWEEN :scopeLow AND :scopeHigh)';
                $params[':scopeLow'] = $range[0];
                $params[':scopeHigh'] = $range[1];
            }
        }
        $stale = (int)($filters['stale'] ?? 0);
        if (in_array($stale, self::STALE_DAYS, true)) {
            $where[] = $t . '.`hnnDate` < :staleBefore';
            $params[':staleBefore'] = self::niceDate()
                ->modify(sprintf('-%d days', $stale))
                ->format('Y-m-d H:i:s');
        }
        $changed = (int)($filters['changed'] ?? 0);
        if (in_array($changed, self::CHANGED_DAYS, true)) {
            // The newest history row of the row's key started inside the
            // window, and the same MAC has an older connection. So a NIC on
            // its first report does not match.
            $sameKey = function ($alias) use ($t, $notHeard) {
                return sprintf(
                    '%1$s.`hncHostID` = %2$s.`hnnHostID` '
                    . 'AND %1$s.`hncMAC` = LOWER(%2$s.`hnnMAC`) '
                    . 'AND %1$s.`hncHeard` = IF(%3$s,0,1) '
                    . 'AND %1$s.`hncChassisID` = %2$s.`hnnChassisID` '
                    . 'AND %1$s.`hncPortID` = %2$s.`hnnPortID`',
                    $alias,
                    $t,
                    $notHeard
                );
            };
            $where[] = 'EXISTS (SELECT 1 FROM `hostNetworkConnection` `c` '
                . 'WHERE ' . $sameKey('`c`') . ' '
                . 'AND `c`.`hncFirstSeen` >= :changedSince '
                . 'AND NOT EXISTS (SELECT 1 FROM `hostNetworkConnection` `n` '
                . 'WHERE ' . $sameKey('`n`') . ' '
                . 'AND `n`.`hncLastSeen` > `c`.`hncLastSeen`) '
                . 'AND EXISTS (SELECT 1 FROM `hostNetworkConnection` `o` '
                . 'WHERE `o`.`hncHostID` = `c`.`hncHostID` '
                . 'AND `o`.`hncMAC` = `c`.`hncMAC` '
                . 'AND `o`.`hncFirstSeen` < `c`.`hncFirstSeen`))';
            $params[':changedSince'] = self::niceDate()
                ->modify(sprintf('-%d days', $changed))
                ->format('Y-m-d H:i:s');
        }
        if ('' !== $search) {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $columns = [
                '`hosts`.`hostName`',
                $t . '.`hnnMAC`',
                $t . '.`hnnSysName`',
                $t . '.`hnnChassisID`',
                $t . '.`hnnPortID`',
                $t . '.`hnnPortDescr`'
            ];
            $or = [];
            foreach ($columns as $i => $column) {
                $or[] = $column . ' LIKE :search' . $i;
                $params[':search' . $i] = $like;
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }

        $from = ' FROM ' . $t
            . ' LEFT JOIN `hosts` ON `hosts`.`hostID` = ' . $t . '.`hnnHostID`';
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $sorts = self::topologySorts();
        $orderBy = [];
        foreach ($order as $pair) {
            $column = (string)($pair[0] ?? '');
            if (!isset($sorts[$column])) {
                continue;
            }
            $dir = 'desc' === strtolower((string)($pair[1] ?? '')) ? 'DESC' : 'ASC';
            $orderBy[] = $sorts[$column] . ' ' . $dir;
        }
        if (!$orderBy) {
            $orderBy = [
                $sorts['switch'] . ' ASC',
                $sorts['port'] . ' ASC',
                $sorts['hostName'] . ' ASC'
            ];
        }
        // A stable order, so a page boundary never repeats or skips a row.
        $orderBy[] = $t . '.`hnnID` ASC';
        $limit = $length < 0
            ? ''
            : sprintf(' LIMIT %d, %d', max(0, $start), $length);

        $rows = (array)self::$DB->query(
            'SELECT ' . $t . '.`hnnID`,' . $t . '.`hnnHostID`,'
            . '`hosts`.`hostName`,' . $t . '.`hnnInterface`,'
            . $t . '.`hnnMAC`,' . $t . '.`hnnSpeed`,' . $t . '.`hnnDuplex`,'
            . $t . '.`hnnProtocol`,' . $t . '.`hnnChassisID`,'
            . $t . '.`hnnSysName`,' . $t . '.`hnnMgmtIP`,'
            . $t . '.`hnnPortID`,' . $t . '.`hnnPortDescr`,'
            . $t . '.`hnnPVID`,' . $t . '.`hnnVLANs`,'
            . $t . '.`hnnAutoneg`,' . $t . '.`hnnDate`'
            . $from . $whereSql
            . ' ORDER BY ' . implode(', ', $orderBy) . $limit,
            [],
            $params
        )->fetch('', 'fetch_all')->get();
        $filtered = self::_count(
            'SELECT COUNT(*) AS `n`' . $from . $whereSql,
            $params
        );
        $total = self::_count(
            'SELECT COUNT(*) AS `n` FROM ' . $t
            . ($scope ? ' WHERE ' . $scope[0] : ''),
            []
        );
        return [
            'rows' => array_values(array_filter($rows, 'is_array')),
            'filtered' => $filtered,
            'total' => $total
        ];
    }
    /**
     * The option lists of the Network Topology filters (#2477).
     *
     * The switch, VLAN and speed lists come from rows inside $scopeWhere,
     * so they name no switch, VLAN, speed or host count outside the user's
     * sites. The groups are those inside the user's group boundary. The
     * DHCP scopes are the IPv4 scopes.
     *
     * @param string|null $scopeWhere the host site boundary, as topology()
     *
     * @return array switches, vlans, speeds, groups and scopes, each a list
     *               of ['value' => string, 'label' => string]
     */
    public static function topologyOptions($scopeWhere): array
    {
        $t = '`hostNetworkNeighbor`';
        $scope = null === $scopeWhere ? '' : ' AND (' . $scopeWhere . ')';
        $read = function ($sql) {
            return array_values(array_filter(
                (array)self::$DB->query($sql)->fetch('', 'fetch_all')->get(),
                'is_array'
            ));
        };

        $switches = [];
        foreach ($read(
            'SELECT ' . $t . '.`hnnChassisID` AS `chassisID`,'
            . 'MAX(' . $t . '.`hnnSysName`) AS `sysName`,'
            . 'COUNT(DISTINCT ' . $t . '.`hnnHostID`) AS `hosts` '
            . 'FROM ' . $t . ' WHERE NOT ' . self::notHeardSql($t)
            . ' AND NOT ' . self::_noSwitchSql($t) . $scope
            . ' GROUP BY ' . $t . '.`hnnChassisID` '
            . 'ORDER BY `sysName`, `chassisID`'
        ) as $r) {
            $name = (string)($r['sysName'] ?? '');
            $chassisID = (string)($r['chassisID'] ?? '');
            $switches[] = [
                'value' => self::SWITCH_PREFIX . $chassisID,
                'label' => sprintf(
                    _('%1$s (%2$d hosts)'),
                    '' !== $name ? $name : $chassisID,
                    (int)($r['hosts'] ?? 0)
                )
            ];
        }
        // The heard rows with no name and no chassis ID, as one option.
        foreach ($read(
            'SELECT COUNT(DISTINCT ' . $t . '.`hnnHostID`) AS `hosts` FROM '
            . $t . ' WHERE NOT ' . self::notHeardSql($t)
            . ' AND ' . self::_noSwitchSql($t) . $scope
        ) as $r) {
            if ((int)($r['hosts'] ?? 0) > 0) {
                $switches[] = [
                    'value' => self::SWITCH_UNKNOWN,
                    'label' => sprintf(
                        _('Unknown switch (%d hosts)'),
                        (int)$r['hosts']
                    )
                ];
            }
        }
        $switches[] = [
            'value' => self::SWITCH_NONE,
            'label' => _('No LLDP heard')
        ];

        $vlans = [];
        foreach ($read(
            'SELECT DISTINCT ' . $t . '.`hnnPVID` AS `pvid` FROM ' . $t
            . ' WHERE ' . $t . '.`hnnPVID` IS NOT NULL' . $scope
            . ' ORDER BY `pvid`'
        ) as $r) {
            $vlans[] = [
                'value' => (string)(int)$r['pvid'],
                'label' => (string)(int)$r['pvid']
            ];
        }

        $speeds = [];
        foreach ($read(
            'SELECT DISTINCT ' . $t . '.`hnnSpeed` AS `speed` FROM ' . $t
            . ' WHERE ' . $t . '.`hnnSpeed` IS NOT NULL' . $scope
            . ' ORDER BY `speed`'
        ) as $r) {
            $speeds[] = [
                'value' => (string)(int)$r['speed'],
                'label' => HostNetworkNeighbor::speedLabel($r['speed'])
            ];
        }

        $groupScope = Authorization::scopedObjectWhere(
            'group',
            '`groups`.`groupID`'
        );
        $groups = [];
        foreach ($read(
            'SELECT `groups`.`groupID`,`groups`.`groupName` FROM `groups`'
            . (null === $groupScope ? '' : ' WHERE (' . $groupScope . ')')
            . ' ORDER BY `groups`.`groupName`'
        ) as $r) {
            $groups[] = [
                'value' => (string)(int)$r['groupID'],
                'label' => (string)$r['groupName']
            ];
        }

        $scopes = [];
        foreach ($read(
            'SELECT `nsID`,`nsName`,`nsNetwork`,`nsPrefix` '
            . "FROM `networkScopes` WHERE `nsFamily` = 'v4' "
            // A site with no network matches no host here (#3688).
            . 'AND `nsNetwork` IS NOT NULL ORDER BY `nsName`'
        ) as $r) {
            $scopes[] = [
                'value' => (string)(int)$r['nsID'],
                'label' => sprintf(
                    '%s (%s/%d)',
                    (string)$r['nsName'],
                    (string)$r['nsNetwork'],
                    (int)$r['nsPrefix']
                )
            ];
        }

        return [
            'switches' => $switches,
            'vlans' => $vlans,
            'speeds' => $speeds,
            'groups' => $groups,
            'scopes' => $scopes
        ];
    }
    /**
     * The link of each host of a multicast session (#2477, phase 3).
     *
     * One query for every host. Only the rows on the host's primary MAC
     * count: the session grid has one row per host, and the primary MAC is
     * the imaging NIC. The MACs are compared in lower case, because hostMAC
     * and the report can differ in case. Per host, the first heard row
     * (lowest hnnID) wins; else the first row, which heard no LLDP. A host
     * with no row on its primary MAC is not in the result.
     *
     * The values are the raw column values, keyed by common name, so the
     * caller passes them to the HostNetworkNeighbor labels. A failed read
     * returns [], so the session page never fails for want of discovery
     * data.
     *
     * @param array $hostIDs the host ids; an id below 1 is ignored
     *
     * @return array the chosen row, keyed by host id
     */
    public static function sessionLinks(array $hostIDs): array
    {
        $ids = array_values(
            array_filter(
                array_unique(array_map('intval', $hostIDs)),
                function ($id) {
                    return $id > 0;
                }
            )
        );
        if ([] === $ids) {
            return [];
        }
        // One bound value per host: :h0, :h1, ...
        $params = [];
        foreach ($ids as $i => $id) {
            $params[':h' . $i] = $id;
        }
        // Common names, as _recordHistory() aliases its SELECT. Only what
        // the session page reads: the neighbor fields hasNeighbor() tests,
        // and the speed, the PVID, the VLANs and the date it shows.
        $result = self::$DB->query(
            'SELECT `hnn`.`hnnHostID` AS `hostID`,'
            . '`hnn`.`hnnSpeed` AS `speed`,'
            . '`hnn`.`hnnProtocol` AS `protocol`,'
            . '`hnn`.`hnnChassisID` AS `chassisID`,'
            . '`hnn`.`hnnSysName` AS `sysName`,`hnn`.`hnnMgmtIP` AS `mgmtIP`,'
            . '`hnn`.`hnnPortID` AS `portID`,'
            . '`hnn`.`hnnPortDescr` AS `portDescr`,`hnn`.`hnnPVID` AS `pvid`,'
            . '`hnn`.`hnnVLANs` AS `vlans`,`hnn`.`hnnAutoneg` AS `autoneg`,'
            . '`hnn`.`hnnDate` AS `date` '
            . 'FROM `hostNetworkNeighbor` `hnn` '
            . 'INNER JOIN `hostMAC` `hm` ON `hm`.`hmHostID` = `hnn`.`hnnHostID` '
            . "AND `hm`.`hmPrimary` = '1' "
            . 'AND LOWER(`hm`.`hmMAC`) = LOWER(`hnn`.`hnnMAC`) '
            . 'WHERE `hnn`.`hnnHostID` IN (' . implode(',', array_keys($params)) . ') '
            . 'ORDER BY `hnn`.`hnnHostID`, `hnn`.`hnnID`',
            [],
            $params
        );
        if (false !== $result->error) {
            return [];
        }
        $result = $result->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
        if (false !== $result->error) {
            return [];
        }
        $links = [];
        foreach ((array)$result->get() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hostID = (int)($row['hostID'] ?? 0);
            if (!isset($links[$hostID])) {
                $links[$hostID] = $row;
            } elseif (!HostNetworkNeighbor::hasNeighbor($links[$hostID])
                && HostNetworkNeighbor::hasNeighbor($row)
            ) {
                // The rows come lowest hnnID first, so this is the first
                // heard row after only "No LLDP heard" rows.
                $links[$hostID] = $row;
            }
        }
        return $links;
    }
    /**
     * The first and last address of an IPv4 DHCP scope, as numbers.
     *
     * @param int $scopeID the networkScopes id
     *
     * @return array|null [low, high], or null when no v4 scope has the id
     */
    private static function _scopeRange(int $scopeID)
    {
        $found = (array)self::$DB->query(
            'SELECT `nsNetwork`,`nsPrefix` FROM `networkScopes` '
            . "WHERE `nsID` = :id AND `nsFamily` = 'v4'",
            [],
            [':id' => $scopeID]
        )->fetch('', 'fetch_all')->get();
        $row = reset($found);
        if (!is_array($row)) {
            return null;
        }
        $network = ip2long((string)($row['nsNetwork'] ?? ''));
        $prefix = (int)($row['nsPrefix'] ?? -1);
        if (false === $network || $prefix < 0 || $prefix > 32) {
            return null;
        }
        $mask = NetworkScopes::maskOf($prefix);
        $low = $network & $mask;
        return [$low, $low | (~$mask & 0xFFFFFFFF)];
    }
    /**
     * Run a COUNT(*) AS n statement.
     *
     * @param string $sql    the statement
     * @param array  $params the bound values
     *
     * @return int
     */
    private static function _count(string $sql, array $params): int
    {
        $found = (array)self::$DB->query($sql, [], $params)
            ->fetch('', 'fetch_all')
            ->get();
        $row = reset($found);
        return is_array($row) ? (int)($row['n'] ?? 0) : 0;
    }
}
