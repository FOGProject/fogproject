<?php
/**
 * Chosen firmware releases and their observed outcomes, tied to the original task.
 *
 * PHP version 7.4+
 *
 * @category FirmwareUpdateHistory
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Base\FOGManagerController;
use FOG\Auth\Authorization;
use FOG\Db\DatabaseManager;
use FOG\Items\HostDiskHealth;
use FOG\Items\Host;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\ReportToken;
use FOG\Service\NodeWrites;

class FirmwareUpdateHistory extends FOGBase
{
    const MAX_PAYLOAD = 786432;

    public static function installed(): bool
    {
        return (bool)DatabaseManager::getColumns('firmwareUpdateResult', 'id');
    }

    /**
     * The same validated format is accepted at staging and at checkout.
     */
    public static function parse(string $encoded, bool $stage): ?array
    {
        if (strlen($encoded) > self::MAX_PAYLOAD) {
            return null;
        }
        $decoded = base64_decode($encoded, true);
        $payload = $decoded === false ? null : json_decode($decoded, true);
        if (!is_array($payload) || ($payload['version'] ?? null) !== 1
            || !is_array($payload['components'] ?? null) || count($payload['components']) > 128
        ) {
            return null;
        }
        $out = [];
        foreach ($payload['components'] as $entry) {
            $id = $entry['device'] ?? null;
            $result = $entry['result'] ?? null;
            $target = HostDiskHealth::cleanText($entry['target'] ?? '', 128);
            $previous = HostDiskHealth::cleanText($entry['previous'] ?? '', 128);
            $checked = HostDiskHealth::cleanText($entry['checked'] ?? '', 128);
            if (!is_string($id) || !preg_match('/\A[0-9a-f]{40}\z/', $id)
                || isset($out[$id]) || $target === ''
                || !in_array($result, ['updated', 'unchanged', 'failed', 'refused', 'unverified', 'pending'], true)
                || (!$stage && $result === 'pending')
                || ($result === 'updated' && ($checked === '' || $previous === ''))
            ) {
                return null;
            }
            $time = $entry['time'] ?? null;
            $out[$id] = [
                'component' => HostDiskHealth::cleanText($entry['name'] ?? '', 128),
                'previousVersion' => $previous,
                'targetVersion' => $target,
                'checkedVersion' => $checked,
                'result' => $result,
                'reason' => HostDiskHealth::cleanText($entry['reason'] ?? '', 255),
                'observedAt' => is_int($time) && $time > 0 && $time <= time() + 300 ? $time : null,
            ];
        }
        return $out;
    }

    public static function stage($host, int $taskID, string $token, array $rows): int
    {
        if (NodeWrites::active() || $taskID < 1 || !$host->isValid() || $host->isMaintenanceOnly()
            || '' !== ReportToken::refusal($host, $token)
        ) {
            return 403;
        }
        $hostID = (int)$host->get('id');
        return self::$DB->retryTransaction(function () use ($hostID, $taskID, $token, $rows) {
            $task = self::$DB->query(
                'SELECT taskTypeID, taskStateID, taskReportTokenHash FROM tasks '
                . 'WHERE taskID = :task AND taskHostID = :host FOR UPDATE',
                [],
                [':task' => $taskID, ':host' => $hostID]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!is_array($task) || (int)$task['taskTypeID'] !== TaskType::FIRMWARE_UPDATE
                || (int)$task['taskStateID'] !== (int)TaskState::getProgressState()
                || '' !== ReportToken::refusalForHash((string)$task['taskReportTokenHash'], $token)
            ) {
                return 403;
            }
            self::save($taskID, $hostID, $rows);
            return 200;
        });
    }

    /**
     * Called with the original task locked. A resolved component is immutable.
     */
    public static function save(int $taskID, int $hostID, array $rows): void
    {
        foreach ($rows as $id => $row) {
            $args = [':task' => $taskID, ':host' => $hostID, ':device' => $id];
            foreach ($row as $field => $value) {
                $args[':' . $field] = $value;
            }
            self::$DB->query(
                'INSERT INTO firmwareUpdateResult (taskID, hostID, deviceID, component, '
                . 'previousVersion, targetVersion, checkedVersion, result, reason, observedAt) '
                . 'VALUES (:task, :host, :device, :component, :previousVersion, :targetVersion, '
                . ':checkedVersion, :result, :reason, :observedAt) ON DUPLICATE KEY UPDATE '
                . 'checkedVersion = IF(endedAt IS NULL AND result = \'pending\' AND BINARY targetVersion = BINARY VALUES(targetVersion), VALUES(checkedVersion), checkedVersion), '
                . 'reason = IF(endedAt IS NULL AND result = \'pending\' AND BINARY targetVersion = BINARY VALUES(targetVersion), VALUES(reason), reason), '
                . 'observedAt = IF(endedAt IS NULL AND result = \'pending\' AND BINARY targetVersion = BINARY VALUES(targetVersion), VALUES(observedAt), observedAt), '
                . 'result = IF(endedAt IS NULL AND result = \'pending\' AND BINARY targetVersion = BINARY VALUES(targetVersion), VALUES(result), result)',
                [],
                $args
            );
        }
        if ($rows && !self::matches($taskID, $rows, false)) {
            throw new \PDOException('The posted firmware history conflicts with its earlier result.');
        }
    }

    /**
     * Close unresolved entries for all native terminal transitions.
     */
    public static function end(array $tasks, int $stateID): void
    {
        if (!$tasks || NodeWrites::active() || !self::installed()) {
            return;
        }
        $reason = $stateID === (int)TaskState::getCancelledState() ? 'task-canceled' : 'task-ended-without-readback';
        self::$DB->query(
            'UPDATE `firmwareUpdateResult` SET endedAt = :ended, '
            . "reason = IF(result = 'pending', :reason, reason), "
            . "result = IF(result = 'pending', 'unverified', result) "
            . 'WHERE endedAt IS NULL AND taskID IN (' . implode(',', array_map('intval', $tasks)) . ')',
            [],
            [':ended' => self::storageNow(), ':reason' => $reason]
        );
    }

    /**
     * Read completed history for a retry without changing it.
     */
    public static function matches(int $taskID, array $rows, bool $ended = true): bool
    {
        $stored = self::$DB->query(
            'SELECT * FROM firmwareUpdateResult WHERE taskID = :task'
            . ($ended ? ' AND endedAt IS NOT NULL' : ''),
            [],
            [':task' => $taskID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($stored)) {
            return false;
        }
        $stored = array_column($stored, null, 'deviceID');
        foreach ($rows as $id => $row) {
            $entry = $stored[$id] ?? null;
            if ($entry === null) {
                return false;
            }
            foreach ($row as $key => $value) {
                if ((string)$entry[$key] !== (string)$value) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * The existing management page uses host visibility for the data and
     * task.view for links to the original task log.
     */
    public static function grid(array $request): array
    {
        if (!Authorization::can('host.view') || !self::installed()) {
            return ['data' => [], 'recordsTotal' => 0, 'recordsFiltered' => 0, 'draw' => (int)($request['draw'] ?? 0)];
        }
        $hostID = '`hosts`.`hostID`';
        $regular = Host::regularHostWhere($hostID) ?? '1 = 1';
        $scope = Authorization::scopedObjectWhere('host', $hostID);
        $visibility = $scope === null
            ? "($hostID IS NULL OR ($regular))"
            : "($hostID IS NOT NULL AND ($regular) AND ($scope))";
        $taskLink = Authorization::can('task.view')
            ? 'CASE WHEN EXISTS (SELECT 1 FROM taskLog WHERE taskLog.taskID = h.taskID) THEN h.taskID ELSE NULL END'
            : 'NULL';
        $filters = [$visibility];
        if (isset($request['historyHost'])) {
            $filters[] = 'h.hostID = ' . (int)$request['historyHost'];
        }
        if (isset($request['historyDevice'])) {
            $device = $request['historyDevice'];
            $filters[] = is_string($device) && preg_match('/\A[0-9a-f]{40}\z/', $device)
                ? "h.deviceID = '$device'" : '1 = 0';
        }
        $from = '(SELECT h.id, hosts.hostName AS host, h.component, h.previousVersion, h.targetVersion, '
            . 'h.checkedVersion, h.result, h.reason, h.observedAt, '
            . "$taskLink AS task FROM firmwareUpdateResult h LEFT JOIN hosts ON hosts.hostID = h.hostID WHERE "
            . str_replace('%', '%%', implode(' AND ', $filters)) . ') AS `%s`';
        $columns = array_map(static function (string $field): array {
            return ['db' => $field, 'dt' => $field];
        }, ['id', 'host', 'component', 'previousVersion', 'targetVersion', 'checkedVersion', 'result', 'reason', 'observedAt', 'task']);
        $data = FOGManagerController::complex(
            $request,
            'firmwareUpdateHistory',
            'id',
            $columns,
            "SELECT `%s` FROM $from %s %s %s",
            "SELECT COUNT(`%s`) FROM $from %s",
            "SELECT COUNT(`%s`) FROM $from",
            null,
            null,
            'observedAt'
        );
        $labels = [
            'pending' => _('Pending verification'),
            'updated' => _('Updated and verified'),
            'unchanged' => _('Unchanged'),
            'failed' => _('Failed'),
            'refused' => _('Refused'),
            'unverified' => _('Unverified'),
        ];
        foreach ($data['data'] as &$row) {
            $row['host'] = $row['host'] ?? _('Deleted host');
            $row['result'] = $labels[$row['result']] ?? _('Unknown');
            $row['observedAt'] = empty($row['observedAt']) ? '' : gmdate('Y-m-d H:i:s', (int)$row['observedAt']) . ' UTC';
        }
        return $data;
    }
}

