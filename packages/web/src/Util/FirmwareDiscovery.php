<?php
/**
 * Discovery evidence for the native firmware inventory.
 *
 * PHP version 7.4+
 *
 * @category FirmwareDiscovery
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\HostDiskHealth;
use FOG\Items\HostFirmware;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\HostFirmwareManager;
use FOG\Net\FirmwareCache;
use FOG\Net\ReportToken;
use FOG\Service\NodeWrites;

class FirmwareDiscovery extends FOGBase
{
    const MAX_AGE = 7 * 86400;

    public static function installed(): bool
    {
        return (bool)DatabaseManager::getColumns('firmwareDiscovery', 'hostID');
    }

    /**
     * A device is covered only when every advertised upgrade survived parsing.
     */
    public static function coverage(array $devices, array $rows, array $offers): array
    {
        $versions = [];
        foreach ($rows as $row) {
            $id = $row['deviceID'];
            $versions[$id] = array_key_exists($id, $versions) ? null : $row['version'];
        }
        $counts = array_count_values(array_column($offers, 'deviceID'));
        $coverage = [];
        foreach ($devices as $device) {
            if (!is_array($device) || !is_string($device['DeviceId'] ?? null)) {
                continue;
            }
            $id = strtolower($device['DeviceId']);
            $releases = $device['Releases'] ?? null;
            if (($device['FogCoverage'] ?? false) === true
                && is_array($releases)
                && count($releases) === ($counts[$id] ?? 0)
                && isset($versions[$id]) && $versions[$id] !== ''
            ) {
                $coverage[$id] = $versions[$id];
            }
        }
        return $coverage;
    }

    /**
     * Store a task-scoped discovery report with any accompanying inventory.
     */
    public static function report($host, int $taskID, string $token, array $payload): int
    {
        if (NodeWrites::active() || $taskID < 1 || !$host->isValid() || $host->isMaintenanceOnly()
            || '' !== ReportToken::refusal($host, $token)
        ) {
            return 403;
        }
        $d = $payload['Discovery'];
        $result = $d['result'] ?? null;
        if (!in_array($result, ['success', 'failed', 'unsupported'], true)) {
            return 422;
        }
        $hash = $d['hash'] ?? '';
        if ('success' === $result && (!is_string($hash)
            || !preg_match(FirmwareCache::SHA256, $hash))
        ) {
            return 422;
        }
        $offers = null;
        $rows = array_key_exists('Devices', $payload)
            ? HostFirmware::parse(json_encode($payload), $offers)
            : null;
        if ('success' === $result && $rows === null) {
            return 422;
        }
        if ('success' !== $result) {
            $offers = null;
        }
        $coverage = $rows === null ? [] : self::coverage($payload['Devices'], $rows, $offers ?? []);
        $catalog = 'success' === $result ? (new FirmwareCache(FirmwareCache::storeDir()))->catalog() : [];
        $hostID = (int)$host->get('id');
        return self::$DB->retryTransaction(function () use ($hostID, $taskID, $token, $d, $result, $hash, $catalog, $coverage, $rows, $offers) {
            $task = self::$DB->query(
                'SELECT taskTypeID, taskStateID, taskReportTokenHash FROM tasks '
                . 'WHERE taskID = :task AND taskHostID = :host FOR UPDATE',
                [],
                [':task' => $taskID, ':host' => $hostID]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!is_array($task)
                || !in_array((int)$task['taskTypeID'], [TaskType::FIRMWARE_INVENTORY, TaskType::FIRMWARE_UPDATE], true)
                || (int)$task['taskStateID'] !== (int)TaskState::getProgressState()
                || '' !== ReportToken::refusalForHash((string)$task['taskReportTokenHash'], $token)
            ) {
                return 403;
            }
            $now = time();
            $reported = $d['time'] ?? null;
            $when = is_int($reported) && abs($now - $reported) <= 300 ? $reported : $now;
            $last = self::$DB->query(
                'SELECT attemptTime FROM firmwareDiscovery WHERE hostID = :host FOR UPDATE',
                [],
                [':host' => $hostID]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (is_array($last) && $when < (int)$last['attemptTime']) {
                return 409;
            }
            $args = [
                ':host' => $hostID,
                ':attempt' => $when,
                ':result' => $result,
                ':reason' => HostDiskHealth::cleanText($d['reason'] ?? '', 255),
            ];
            $sql = 'INSERT INTO firmwareDiscovery (hostID, attemptTime, result, reason) '
                . 'VALUES (:host, :attempt, :result, :reason) ON DUPLICATE KEY UPDATE '
                . 'attemptTime = VALUES(attemptTime), result = VALUES(result), reason = VALUES(reason)';
            if ('success' === $result) {
                $args += [
                    ':checked' => $when,
                    ':hash' => $hash,
                    ':date' => ($catalog['hash'] ?? '') === $hash ? $catalog['time'] : null,
                    ':coverage' => json_encode($coverage),
                ];
                $sql = 'INSERT INTO firmwareDiscovery '
                    . '(hostID, attemptTime, result, reason, checkedTime, catalogTime, catalogHash, coverage) '
                    . 'VALUES (:host, :attempt, :result, :reason, :checked, :date, :hash, :coverage) '
                    . 'ON DUPLICATE KEY UPDATE attemptTime = VALUES(attemptTime), result = VALUES(result), '
                    . 'reason = VALUES(reason), checkedTime = VALUES(checkedTime), catalogTime = VALUES(catalogTime), '
                    . 'catalogHash = VALUES(catalogHash), coverage = VALUES(coverage)';
            }
            self::$DB->query($sql, [], $args);
            if ($rows !== null) {
                $evaluated = $offers === null ? null : array_unique(array_merge(
                    array_keys($coverage),
                    array_column($offers, 'deviceID')
                ));
                HostFirmwareManager::replaceForHost($hostID, $rows, self::storageNow(), $offers, $evaluated);
            }
            return 200;
        });
    }

    /**
     * Build the same status on both firmware inventory screens.
     */
    public static function label(array $device, array $evidence, array $catalog, int $now, bool $pending): string
    {
        $id = $device['deviceID'];
        $installed = $device['installed'] ?? '';
        $coverage = $evidence['devices'] ?? [];
        $result = $evidence['result'] ?? '';
        $checked = (int)($evidence['checkedTime'] ?? 0);
        $catalogTime = (int)($evidence['catalogTime'] ?? 0);
        $offered = (string)($device['offered'] ?? '');
        if ($pending) {
            $label = _('Update pending verification');
        } elseif ('failed' === $result) {
            $label = _('Discovery failed');
        } elseif ('unsupported' === $result) {
            $label = _('Discovery unsupported');
        } elseif ($checked && ($now - $checked > self::MAX_AGE
            || (isset($coverage[$id]) && $coverage[$id] !== $installed))
        ) {
            $label = _('Discovery stale');
        } elseif ($offered !== '' && $checked && ($coverage[$id] ?? null) === $installed) {
            $labels = [
                'approved' => _('Update available — approved'),
                'excluded' => _('Update available — excluded by policy'),
                '' => _('Update available — not approved'),
            ];
            $decision = ($device['policy'] ?? '') === FirmwareApproval::policyLabels()[FirmwareApproval::NONE]
                ? 'excluded' : ($device['decision'] ?? '');
            $label = $labels[$decision] ?? _('Update available');
        } elseif ($installed !== '' && ($coverage[$id] ?? null) === $installed && $catalogTime) {
            $label = sprintf(_('No newer release in the catalog of %s'), gmdate('Y-m-d', $catalogTime));
        } else {
            $label = _('Discovery unknown');
        }
        $details = [$label];
        if ($checked) {
            $details[] = sprintf(_('Last successful check %s UTC'), gmdate('Y-m-d H:i', $checked));
            $details[] = $catalogTime
                ? sprintf(_('Checked catalog fetched %s UTC'), gmdate('Y-m-d H:i', $catalogTime))
                : _('Checked catalog fetch date unknown');
        }
        if ('failed' === $result && !empty($evidence['reason'])) {
            $details[] = $evidence['reason'];
        }
        if (in_array($result, ['failed', 'unsupported'], true) && !empty($evidence['attemptTime'])) {
            $details[] = sprintf(_('Last check attempt %s UTC'), gmdate('Y-m-d H:i', (int)$evidence['attemptTime']));
        }
        if ($catalogTime && ($now - $catalogTime > self::MAX_AGE)) {
            $details[] = _('The checked catalog is older than seven days');
        }
        if (!empty($evidence['catalogHash']) && !empty($catalog['hash'])
            && $catalog['hash'] !== $evidence['catalogHash']
        ) {
            $details[] = _('A newer catalog is cached since this check');
        }
        return implode(' · ', $details);
    }

    public static function catalogLabel(array $catalog): string
    {
        if (empty($catalog['time'])) {
            return _('Catalog fetch date unknown');
        }
        $label = sprintf(_('Catalog fetched %s UTC'), gmdate('Y-m-d H:i', $catalog['time']));
        return time() - $catalog['time'] > self::MAX_AGE
            ? $label . ' · ' . _('The cached catalog is older than seven days')
            : $label;
    }

    public static function decorate(array $rows): array
    {
        $hostIDs = array_column($rows, 'hostID');
        if (!$hostIDs) {
            return $rows;
        }
        $hosts = implode(',', array_unique(array_map('intval', $hostIDs)));
        $evidence = [];
        $pending = [];
        if (self::installed()) {
            $records = self::$DB->query(
                'SELECT * FROM firmwareDiscovery WHERE hostID IN (' . $hosts . ')'
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            foreach ((array)$records as $record) {
                $record['devices'] = json_decode($record['coverage'] ?? '{}', true) ?? [];
                $evidence[$record['hostID']] = $record;
            }
        }
        if (FirmwareUpdateHistory::installed()) {
            $records = self::$DB->query(
                'SELECT hostID, deviceID FROM firmwareUpdateResult WHERE endedAt IS NULL '
                . 'AND result = \'pending\' AND hostID IN (' . $hosts . ')'
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            foreach ((array)$records as $record) {
                $pending[$record['hostID']][$record['deviceID']] = true;
            }
        }
        $catalog = (new FirmwareCache(FirmwareCache::storeDir()))->catalog();
        $now = time();
        foreach ($rows as &$row) {
            $row['status'] = self::label(
                $row,
                $evidence[$row['hostID']] ?? [],
                $catalog,
                $now,
                isset($pending[$row['hostID']][$row['deviceID']])
            );
        }
        return $rows;
    }

    public static function cachedCatalogLabel(): string
    {
        return self::catalogLabel((new FirmwareCache(FirmwareCache::storeDir()))->catalog());
    }
}

