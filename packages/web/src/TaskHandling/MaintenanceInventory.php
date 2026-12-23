<?php

/**
 * Read-only firmware admission for a temporary maintenance host.
 *
 * PHP version 7.4+
 */

namespace FOG\TaskHandling;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\HostFirmware;
use FOG\Items\MACAddress;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Managers\HostFirmwareManager;
use FOG\Managers\HostManager;
use FOG\Service\NodeWrites;

final class MaintenanceInventory extends FOGBase
{
    const INVENTORY = 'inventory';
    const AVAILABILITY = 'availability';
    const MENUS = [
        self::INVENTORY => 'fog.fwmaintenance.inventory',
        self::AVAILABILITY => 'fog.fwmaintenance.availability',
    ];
    /** The posted fwtype of a temporary task: this prefix, then the mode. */
    const FWTYPE_PREFIX = 'maintenance-';

    /** The mode a posted fwtype asks for, or null for any other fwtype. */
    public static function requestedMode($fwtype): ?string
    {
        return is_string($fwtype) && strpos($fwtype, self::FWTYPE_PREFIX) === 0
            ? substr($fwtype, strlen(self::FWTYPE_PREFIX)) : null;
    }

    /**
     * Refuse a check-in or an error report that found a temporary host by its
     * MAC only. A FOS older than this feature sends no proof and ends here.
     */
    public static function requireProof(Host $host): void
    {
        if ($host->isMaintenanceOnly()) {
            throw new \Exception(_('The firmware maintenance boot proof is missing or invalid.'));
        }
    }

    /** Whether the main server currently admits this read-only operation. */
    public static function enabled(string $mode): bool
    {
        if (!isset(self::MENUS[$mode]) || NodeWrites::active()) {
            return false;
        }
        $setting = self::INVENTORY === $mode
            ? 'FOG_FIRMWARE_MAINTENANCE_INVENTORY'
            : 'FOG_FIRMWARE_MAINTENANCE_AVAILABILITY';
        return '1' === (string)self::getSetting(Host::MAINTENANCE_ENABLED)
            && '1' === (string)self::getSetting($setting);
    }

    /**
     * Reserve the native MAC, create its Inventory task and mint its boot
     * proof atomically. The raw proof is returned once to the signed-in boot.
     *
     * @param callable|null $prepare Gets the host, the task and the raw proof
     *                               before the commit. When it throws, no host
     *                               and no task stay behind.
     *
     * @return array{Host, Task, string, bool}
     */
    public static function start(
        User $technician,
        array $macs,
        string $mode,
        array $smbios = [],
        ?callable $prepare = null
    ): array {
        if (!self::enabled($mode)) {
            throw new \RuntimeException(_('This temporary firmware action is disabled.'), 403);
        }
        $type = new TaskType(TaskType::FIRMWARE_INVENTORY);
        if (!$type->isValid()) {
            throw new \RuntimeException(_('Firmware Inventory is unavailable.'), 503);
        }
        $mac = new MACAddress((string)($macs[0] ?? ''));
        if (!$mac->isValid()) {
            throw new \InvalidArgumentException(_('A valid boot MAC is required.'), 400);
        }
        $queue = static function () use ($technician, $macs, $mode, $smbios, $prepare): array {
            $host = Host::reserveMaintenance($technician, $macs);
            $raw = BootToken::newProof();
            // The time is written, not left to the column default: that uses
            // the zone of the connection, and the 24-hour end compares it
            // with a time in the storage zone.
            $db = self::$DB->query(
                'INSERT INTO tasks (taskName, taskCreateTime, taskCreateBy, taskHostID, taskStateID, taskTypeID, '
                . 'taskMAC, taskTokenHash, taskMaintenanceMode) '
                . 'VALUES (:name, :created, :actor, :host, :state, :type, :mac, :proof, :mode)',
                [],
                [
                    ':created' => self::niceDate()->format('Y-m-d H:i:s'),
                    ':name' => self::AVAILABILITY === $mode
                        ? _('Check Firmware Availability') : _('Firmware Inventory'),
                    ':actor' => (string)$technician->get('name'),
                    ':host' => (int)$host->get('id'),
                    ':state' => (int)TaskState::getQueuedState(),
                    ':type' => TaskType::FIRMWARE_INVENTORY,
                    ':mac' => (string)$host->get('mac'),
                    ':proof' => hash('sha256', $raw),
                    ':mode' => $mode,
                ]
            );
            $task = new Task((int)$db->insertId());
            if (!TaskLog::recordState($task)) {
                throw new \RuntimeException(_('Firmware Inventory could not be queued.'));
            }
            $match = HostManager::resolveHostBySmbios($smbios);
            $warn = false;
            if ($match) {
                self::audit($host, 'duplicate-smbios', (string)$technician->get('name'));
                $warn = Authorization::objectInScope('host', (int)$match, (int)$technician->get('id'));
            }
            if ($prepare) {
                $prepare($host, $task, $raw);
            }
            return [$host, $task, $raw, $warn];
        };
        return Host::withMaintenanceMacLock([(string)$mac], static function () use ($queue): array {
            return self::$DB->transaction($queue);
        });
    }

    /**
     * The server-owned mode of a task with the native boot token fields.
     */
    public static function mode(Task $task): string
    {
        if ($task->isHostless() || (int)$task->get('typeID') !== TaskType::FIRMWARE_INVENTORY
            || '' === (string)$task->get('tokenHash')
        ) {
            return '';
        }
        $mode = self::$DB->query(
            'SELECT taskMaintenanceMode FROM tasks WHERE taskID = :task',
            [],
            [':task' => (int)$task->get('id')]
        )->fetch()->get('taskMaintenanceMode');
        return is_string($mode) && isset(self::MENUS[$mode]) ? $mode : '';
    }

    /** Resolve authenticated metadata and report requests on the main server. */
    public static function requestTask(string $mac, string $proof, bool $completed = false): ?Task
    {
        $address = new MACAddress($mac);
        if (!$address->isValid() || '' === $proof || NodeWrites::active()) {
            return null;
        }
        self::getHostItem(false, false, true, false, false, (string)$address);
        return BootToken::taskForMaintenance(self::$Host, (string)$address, $proof, true, $completed);
    }

    /** A task keeps its original serving-site boundary for its lifetime. */
    public static function inServingSite(Host $host): bool
    {
        $site = self::site($host);
        if ($site === false) {
            return false;
        }
        if (!SiteScope::sitesInUse()) {
            return $site === null;
        }
        if ($site === null || (string)$site !== (string)self::getSetting(Host::MAINTENANCE_SITE)) {
            return false;
        }
        return (bool)self::$DB->query(
            'SELECT s.siteID FROM sites s JOIN siteHostMembers m ON m.shmSiteID = s.siteID '
            . 'WHERE s.siteID = :site AND s.siteCatchAll IS NULL AND m.shmHostID = :host',
            [],
            [':site' => $site, ':host' => (int)$host->get('id')]
        )->fetch()->get();
    }

    /**
     * @return int|null|false The immutable site, null for unscoped, false on a failed lookup.
     */
    private static function site(Host $host)
    {
        $row = self::$DB->query(
            'SELECT hostMaintenanceSiteID FROM hosts WHERE hostID = :host AND hostMaintenanceOnly = 1',
            [],
            [':host' => (int)$host->get('id')]
        )->fetch()->get();
        return !$row ? false : ($row['hostMaintenanceSiteID'] === null ? null : (int)$row['hostMaintenanceSiteID']);
    }

    private static function audit(Host $host, string $event, string $actor): void
    {
        $site = self::site($host);
        if ($site === false) {
            throw new \RuntimeException(_('Failed to record the firmware maintenance event.'));
        }
        Host::recordMaintenance((int)$host->get('id'), $site, $actor, $event);
    }

    /** Store the native advisory device/offer report for a live attempt. */
    public static function report(string $mac, string $proof, string $body, string $status): int
    {
        $task = self::requestTask($mac, $proof);
        if (!$task) {
            return 403;
        }
        $host = self::$Host;
        $mode = self::mode($task);
        $validStatus = self::AVAILABILITY === $mode
            ? in_array($status, ['metadata-verified', 'metadata-unavailable'], true) : $status === '';
        $offers = null;
        $rows = $validStatus && strlen($body) <= HostFirmware::MAX_BODY ? HostFirmware::parse($body, $offers) : null;
        if ($rows === null) {
            return 422;
        }
        return self::$DB->transaction(static function () use ($host, $mac, $proof, $task, $rows, $mode, $offers, $status): int {
            $locked = self::$DB->query(
                'SELECT taskID FROM tasks WHERE taskID = :task AND taskStateID = :state FOR UPDATE',
                [],
                [':task' => (int)$task->get('id'), ':state' => (int)TaskState::getProgressState()]
            )->fetch()->get();
            if (!$locked || !BootToken::taskForMaintenance($host, $mac, $proof, true)) {
                return 403;
            }
            HostFirmwareManager::replaceForHost(
                (int)$host->get('id'),
                $rows,
                self::niceDate()->format('Y-m-d H:i:s'),
                self::AVAILABILITY === $mode && $status === 'metadata-verified' ? ($offers ?? []) : []
            );
            self::audit($host, $status ?: 'inventory-reported', 'FOS');
            return 200;
        });
    }
}
