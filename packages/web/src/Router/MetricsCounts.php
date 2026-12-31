<?php
/**
 * Counts what GET /api/v1/system/metrics sends.
 *
 * PHP version 7.4+
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;
use FOG\Items\MulticastSession;
use FOG\Items\Schema;
use FOG\Items\StorageNode;
use FOG\Net\NodeProbe;

/**
 * Counts what GET /api/v1/system/metrics sends.
 *
 * ADR 0067 D5 to D9. One query answers one family, and each query has a time
 * limit in the server. The nodes are asked live, and that answer is kept
 * longer than the rest.
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class MetricsCounts extends FOGBase
{
    /**
     * The longest time of one query, in seconds.
     *
     * @var int
     */
    const QUERY_SECONDS = 2;
    /**
     * The deadline for all the nodes together, in seconds.
     *
     * @var int
     */
    const NODE_SECONDS = 3;
    /**
     * With less time left than this, no family starts. In seconds.
     *
     * @var float
     */
    const MIN_SECONDS = 0.25;
    /**
     * With less time left than this, the nodes are not asked. In seconds. A
     * node that is only slow would look down, and that is kept.
     *
     * @var int
     */
    const MIN_NODE_SECONDS = 1;
    /**
     * How long the answers of the nodes are kept, in seconds.
     *
     * @var int
     */
    const NODE_KEEP = 60;
    /**
     * The windows of fog_agents_checked_in, in minutes. The query reads no
     * row older than the longest.
     *
     * @var array
     */
    const AGENT_WINDOWS = [5, 60, 1440];
    /**
     * A fixed word for each task state that FOG ships.
     *
     * Not the name in the table: an administrator can edit that. "No Report"
     * is not here, because its ID is not fixed. It is a finished state, so
     * it is never counted.
     *
     * @var array
     */
    const STATES = [
        1 => 'queued',
        2 => 'checked_in',
        3 => 'in_progress',
        4 => 'complete',
        5 => 'canceled',
        6 => 'failed'
    ];
    /**
     * A fixed word for each task type that FOG ships.
     *
     * @var array
     */
    const TYPES = [
        1 => 'deploy',
        2 => 'capture',
        3 => 'debug',
        4 => 'memtest86',
        5 => 'test_disk',
        6 => 'disk_surface_test',
        7 => 'recover',
        8 => 'multicast',
        10 => 'hardware_inventory',
        11 => 'password_reset',
        12 => 'all_snapins',
        13 => 'single_snapin',
        14 => 'wake_up',
        15 => 'deploy_debug',
        16 => 'capture_debug',
        17 => 'deploy_no_snapins',
        18 => 'fast_wipe',
        19 => 'normal_wipe',
        20 => 'full_wipe',
        25 => 'enroll_secure_boot',
        26 => 'enroll_secure_boot_test',
        27 => 'performance_test',
        28 => 'disk_diagnostics',
        29 => 'firmware_inventory',
        30 => 'firmware_update',
        31 => 'network_discovery',
        32 => 'secure_boot_dbx_update',
        33 => 'bios_profile_read_and_compare'
    ];
    /**
     * Asks the nodes. Only a test sets it. Null is NodeProbe::ask().
     *
     * @var callable|null
     */
    public static $ask = null;
    /**
     * The families that are counted: name => a callable that returns a list
     * of [labels, value].
     *
     * The nodes are last: they are the slow part, and a slow name lookup must
     * not take the time of the other families.
     *
     * @param float $end The deadline, on the clock of hrtime(), in seconds.
     *
     * @return array
     */
    public static function families($end)
    {
        // One request answers two families, so it is asked once. A failure
        // is kept as well: the second family must not ask again.
        $nodes = null;
        $node = static function ($family) use (&$nodes, $end) {
            if (null === $nodes) {
                try {
                    $nodes = self::_nodes($end);
                } catch (\Throwable $e) {
                    $nodes = $e;
                }
            }
            if ($nodes instanceof \Throwable) {
                throw $nodes;
            }

            return $nodes[$family];
        };

        return [
            'fog_build_info' => static function () {
                return self::_buildInfo();
            },
            'fog_tasks_active' => static function () {
                return self::_tasks();
            },
            'fog_multicast_sessions_active' => static function () {
                return self::_multicast();
            },
            'fog_agents_checked_in' => static function () {
                return self::_agents();
            },
            'fog_webhook_deliveries' => static function () {
                return self::_deliveries();
            },
            'fog_webhook_endpoints_paused' => static function () {
                return self::_paused();
            },
            'fog_api_rate_limited_requests' => static function () {
                return [[[], RateLimit::overLimitTotal(time())]];
            },
            'fog_api_failed_sign_ins' => static function () {
                return [[[], RateLimit::failedSignInTotal(time())]];
            },
            'fog_storage_nodes' => static function () use ($node) {
                return $node('states');
            },
            'fog_storage_group_free_bytes' => static function () use ($node) {
                return $node('free');
            }
        ];
    }
    /**
     * Runs $work, which limits the time of its queries, then puts the old
     * limit back.
     *
     * MariaDB has max_statement_time, in seconds. MySQL has
     * max_execution_time, in milliseconds.
     *
     * @param callable $work What to run. It gets a callable that takes the
     *                       seconds left. A query after that call has them as
     *                       its limit, and never more than QUERY_SECONDS.
     *
     * @throws \Throwable What $work throws, or a \PDOException when the limit
     *                    cannot be read or set.
     *
     * @return mixed What $work returns.
     */
    public static function limited(callable $work)
    {
        $pdo = self::$DB->link();
        $server = (string)$pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        list($name, $unit) = false !== stripos($server, 'mariadb')
            ? ['max_statement_time', 1]
            : ['max_execution_time', 1000];
        $old = self::_rows('SELECT @@SESSION.`' . $name . '` AS `old`')[0]['old'];
        $now = null;
        $limit = static function ($left) use ($pdo, $name, $unit, &$now) {
            // Never 0, which is no limit. Whole milliseconds.
            $limit = max(1, (int)(min(self::QUERY_SECONDS, $left) * 1000)) * $unit / 1000;
            if ($limit !== $now) {
                $pdo->exec('SET SESSION `' . $name . '` = ' . json_encode($limit));
                $now = $limit;
            }
        };
        try {
            return $work($limit);
        } finally {
            $pdo->exec('SET SESSION `' . $name . '` = ' . (float)$old);
        }
    }
    /**
     * Reads rows.
     *
     * @param string $sql  The query.
     * @param array  $data Its values.
     *
     * @throws \PDOException When the query fails or takes too long.
     *
     * @return array
     */
    private static function _rows($sql, array $data = [])
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($data);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return $rows;
    }
    /**
     * A list of numbers for IN ().
     *
     * @param array $ids The numbers. Never empty here.
     *
     * @return string
     */
    private static function _in(array $ids)
    {
        return implode(', ', array_unique(array_map('intval', $ids)));
    }
    /**
     * The one sample of fog_build_info.
     *
     * @throws \RuntimeException When the named schema steps cannot be read.
     *
     * @return array
     */
    private static function _buildInfo()
    {
        $steps = Schema::namedApplied();
        if (null !== $steps['error']) {
            throw new \RuntimeException($steps['error']);
        }

        return [
            [
                [
                    'version' => FOG_VERSION,
                    'schema' => FOG_SCHEMA,
                    'schema_steps' => count($steps['ids']),
                    'php_version' => PHP_VERSION
                ],
                1
            ]
        ];
    }
    /**
     * Tasks that are not finished, by state and type.
     *
     * Not every task: the table keeps each one that ever ran.
     *
     * @return array
     */
    private static function _tasks()
    {
        $states = array_merge(self::getQueuedStates(), [self::getProgressState()]);
        $rows = self::_rows(
            'SELECT `taskStateID` AS `state`, `taskTypeID` AS `type`, COUNT(*) AS `total` '
            . 'FROM `tasks` WHERE `taskStateID` IN (' . self::_in($states) . ') '
            . 'GROUP BY `taskStateID`, `taskTypeID`'
        );

        return array_map(static function ($row) {
            return [
                [
                    'state' => self::STATES[(int)$row['state']] ?? 'custom_' . (int)$row['state'],
                    'type' => self::TYPES[(int)$row['type']] ?? 'custom_' . (int)$row['type']
                ],
                (int)$row['total']
            ];
        }, $rows);
    }
    /**
     * Multicast sessions that are not finished.
     *
     * A session that was split over sites has a child for each site node. The
     * parent is the session that a person started, so only it counts.
     *
     * @return array
     */
    private static function _multicast()
    {
        $rows = self::_rows(
            'SELECT COUNT(*) AS `total` FROM `multicastSessions` '
            . 'WHERE `msState` IN (' . self::_in(MulticastSession::activeStates()) . ') '
            . 'AND COALESCE(`msParentID`, 0) < 1'
        );

        return [[[], (int)$rows[0]['total']]];
    }
    /**
     * Hosts whose agent checked in, by window.
     *
     * A dual-boot host has a seat for each OS, so hosts are counted and not
     * seats. The cutoffs are in the zone that Agent\Seat writes, never SQL
     * NOW(), which is in the zone of the server.
     *
     * @return array
     */
    private static function _agents()
    {
        $columns = [];
        $data = [];
        foreach (self::AGENT_WINDOWS as $minutes) {
            $data['m' . $minutes] = self::niceDate()
                ->modify('-' . $minutes . ' minutes')
                ->format('Y-m-d H:i:s');
            $columns[] = 'COUNT(DISTINCT IF(`haCheckin` >= :m' . $minutes . ', `haHostID`, NULL)) '
                . 'AS `w' . $minutes . '`';
        }
        // A native prepare cannot use one name twice.
        $data['oldest'] = $data['m' . max(self::AGENT_WINDOWS)];
        $row = self::_rows(
            'SELECT ' . implode(', ', $columns) . ' FROM `hostAgents` WHERE `haCheckin` >= :oldest',
            $data
        )[0];

        return array_map(static function ($minutes) use ($row) {
            return [['window_minutes' => $minutes], (int)$row['w' . $minutes]];
        }, self::AGENT_WINDOWS);
    }
    /**
     * Webhook deliveries that wait or that failed for good.
     *
     * @return array
     */
    private static function _deliveries()
    {
        $rows = self::_rows(
            "SELECT `wdlState` AS `state`, COUNT(*) AS `total` FROM `webhookDeliveries` "
            . "WHERE `wdlState` IN ('pending', 'dead') GROUP BY `wdlState`"
        );
        $totals = array_column($rows, 'total', 'state');

        return array_map(static function ($state) use ($totals) {
            return [['state' => $state], (int)($totals[$state] ?? 0)];
        }, ['pending', 'dead']);
    }
    /**
     * Webhook endpoints that are paused. The table has a few rows and no
     * index for this.
     *
     * @return array
     */
    private static function _paused()
    {
        $rows = self::_rows('SELECT COUNT(*) AS `total` FROM `webhookEndpoints` WHERE `wepPaused` = 1');

        return [[[], (int)$rows[0]['total']]];
    }
    /**
     * The nodes by state, and the free space of each group.
     *
     * Kept for longer than the rest, so most scrapes ask no node. The kept
     * value holds counts and group IDs, and no address.
     *
     * @param float $end The deadline, on the clock of hrtime(), in seconds.
     *
     * @throws \RuntimeException When another scrape is asking the nodes.
     *
     * @return array ['states' => samples, 'free' => samples]
     */
    private static function _nodes($end)
    {
        // Two scrapes can count at once: the second one gives up its wait
        // while a node hangs. It has waited longer than the nodes take, so it
        // waits no more here, and it does not ask them a second time.
        return MetricsCache::remember('nodes', self::NODE_KEEP, 0, static function () use ($end) {
            return self::_askNodes($end);
        }, true);
    }
    /**
     * Asks every enabled node.
     *
     * @param float $end The deadline, on the clock of hrtime(), in seconds.
     *
     * @throws \RuntimeException When there is too little time left to ask.
     *
     * @return array ['states' => samples, 'free' => samples]
     */
    private static function _askNodes($end)
    {
        $rows = self::_rows(
            'SELECT `ngmID`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmSshPort`, '
            . '`ngmIsEnabled`, `ngmIsExternal` FROM `nfsGroupMembers`'
        );
        $states = ['up' => 0, 'down' => 0, 'disabled' => 0];
        $nodes = [];
        $groups = [];
        foreach ($rows as $row) {
            if ((int)$row['ngmIsEnabled'] < 1) {
                $states['disabled']++;
                continue;
            }
            $path = trim((string)$row['ngmRootPath']);
            $nodes[(int)$row['ngmID']] = [
                'address' => trim((string)$row['ngmHostname']),
                // As StorageNode::get('path') gives it to the dashboard.
                'path' => '/' === $path ? $path : rtrim($path, '/'),
                'sshPort' => StorageNode::resolveSshPort($row['ngmSshPort']),
                'external' => (int)$row['ngmIsExternal'] > 0
            ];
            $groups[(int)$row['ngmID']] = (int)$row['ngmGroupID'];
        }
        $ask = self::$ask ?? static function (array $nodes, $seconds) {
            return NodeProbe::ask($nodes, $seconds);
        };
        $left = $end - hrtime(true) / 1e9;
        if (count($nodes) > 0 && $left < self::MIN_NODE_SECONDS) {
            throw new \RuntimeException('too little time left to ask the nodes');
        }
        $answers = count($nodes) > 0 ? $ask($nodes, min(self::NODE_SECONDS, $left)) : [];
        $free = [];
        foreach ($groups as $id => $group) {
            $answer = $answers[$id] ?? ['up' => false, 'free' => null];
            $states[$answer['up'] ? 'up' : 'down']++;
            if (null !== $answer['free']) {
                // An image must fit on every node of the group.
                $free[$group] = min($free[$group] ?? $answer['free'], $answer['free']);
            }
        }
        ksort($free);
        $samples = ['states' => [], 'free' => []];
        foreach ($states as $state => $total) {
            $samples['states'][] = [['state' => $state], $total];
        }
        foreach ($free as $group => $bytes) {
            $samples['free'][] = [['storage_group_id' => $group], $bytes];
        }

        return $samples;
    }
}
