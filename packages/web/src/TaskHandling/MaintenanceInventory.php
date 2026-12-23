<?php

/**
 * Firmware task admission for a temporary maintenance host.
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
use FOG\Util\FirmwareApproval;
use FOG\Util\FirmwareHold;
use FOG\Util\HardwareModelAssignment;
use FOG\Util\HardwareModelMatcher;

final class MaintenanceInventory extends FOGBase
{
    const INVENTORY = 'inventory';
    const AVAILABILITY = 'availability';
    const UPDATE = 'update';
    const MENUS = [
        self::INVENTORY => 'fog.fwmaintenance.inventory',
        self::AVAILABILITY => 'fog.fwmaintenance.availability',
        self::UPDATE => 'fog.fwmaintenance.update',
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

    /** Whether the main server currently admits this operation. */
    public static function enabled(string $mode): bool
    {
        if (!isset(self::MENUS[$mode]) || NodeWrites::active()) {
            return false;
        }
        $settings = [
            self::INVENTORY => 'FOG_FIRMWARE_MAINTENANCE_INVENTORY',
            self::AVAILABILITY => 'FOG_FIRMWARE_MAINTENANCE_AVAILABILITY',
            self::UPDATE => 'FOG_FIRMWARE_MAINTENANCE_UPDATE',
        ];
        return '1' === (string)self::getSetting(Host::MAINTENANCE_ENABLED)
            && '1' === (string)self::getSetting($settings[$mode]);
    }

    /** The task permission associated with an already recognized mode. */
    public static function taskType(string $mode): int
    {
        return self::UPDATE === $mode ? TaskType::FIRMWARE_UPDATE : TaskType::FIRMWARE_INVENTORY;
    }

    /**
     * Reserve the native MAC, create its firmware task and mint its boot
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
        $typeID = self::taskType($mode);
        $type = new TaskType($typeID);
        if (!$type->isValid()) {
            throw new \RuntimeException(_('The firmware task type is unavailable.'), 503);
        }
        $mac = new MACAddress((string)($macs[0] ?? ''));
        if (!$mac->isValid()) {
            throw new \InvalidArgumentException(_('A valid boot MAC is required.'), 400);
        }
        $queue = static function () use ($technician, $macs, $mode, $smbios, $prepare, $typeID): array {
            $host = Host::reserveMaintenance($technician, $macs, $typeID);
            if ($mode === self::UPDATE) {
                $model = HardwareModelMatcher::match(
                    (string)($smbios['sysman'] ?? ''),
                    $smbios,
                    HardwareModelAssignment::catalog()
                );
                if ($model['reason'] === HardwareModelMatcher::AMBIGUOUS) {
                    throw new \RuntimeException(_('The firmware model policy is ambiguous.'), 409);
                }
                if ($model['modelID'] !== null) {
                    self::$DB->query(
                        'UPDATE hosts SET hostHardwareModelID = :model WHERE hostID = :host AND hostMaintenanceOnly = 1',
                        [],
                        [':model' => $model['modelID'], ':host' => (int)$host->get('id')]
                    );
                }
            }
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
                    ':name' => [
                        self::INVENTORY => _('Firmware Inventory'),
                        self::AVAILABILITY => _('Check Firmware Availability'),
                        self::UPDATE => _('Update Approved Firmware'),
                    ][$mode],
                    ':actor' => (string)$technician->get('name'),
                    ':host' => (int)$host->get('id'),
                    ':state' => (int)TaskState::getQueuedState(),
                    ':type' => $typeID,
                    ':mac' => (string)$host->get('mac'),
                    ':proof' => hash('sha256', $raw),
                    ':mode' => $mode,
                ]
            );
            $task = new Task((int)$db->insertId());
            if (!TaskLog::recordState($task)) {
                throw new \RuntimeException(_('The firmware task could not be queued.'));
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
        $type = (int)$task->get('typeID');
        if ($task->isHostless() || !in_array($type, [TaskType::FIRMWARE_INVENTORY, TaskType::FIRMWARE_UPDATE], true)
            || '' === (string)$task->get('tokenHash')
        ) {
            return '';
        }
        $mode = self::$DB->query(
            'SELECT taskMaintenanceMode FROM tasks WHERE taskID = :task',
            [],
            [':task' => (int)$task->get('id')]
        )->fetch()->get('taskMaintenanceMode');
        return is_string($mode) && isset(self::MENUS[$mode]) && self::taskType($mode) === $type ? $mode : '';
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

    /**
     * The checked-in task's authenticated FOS report supplies the device
     * GUIDs. A file request only selects a reported release by its exact
     * content identity. It cannot narrow the reported GUID set.
     */
    public static function approvesFile(Task $task, string $version, string $file, string $sha, bool $grant = false): bool
    {
        $hostID = (int)$task->get('hostID');
        $rows = self::$DB->query(
            'SELECT foGuids, foVersion, foCab, foSha256, foPlugin FROM firmwareOffer '
            . 'WHERE foHostID = :host AND foVersion = :version AND foSha256 = :sha',
            [],
            [':host' => $hostID, ':version' => $version, ':sha' => $sha]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $guids = [];
        foreach ((array)$rows as $row) {
            if ($row['foVersion'] !== $version || $row['foCab'] !== $file || $row['foSha256'] !== $sha) {
                continue;
            }
            if ('uefi_dbx' === $row['foPlugin']) {
                return false;
            }
            foreach (FirmwareApproval::guidList((string)$row['foGuids']) as $guid) {
                $guids[$guid] = $guid;
            }
        }
        return FirmwareApproval::maintenanceReleaseApproved($hostID, array_values($guids), $version, $file, $sha, $grant);
    }

    /**
     * Issue one grant per exact package in the active task. A lost response
     * remains spent. FOS needs a successful response before it calls fwupd.
     */
    public static function grantWrite(string $mac, string $proof, string $version, string $file, string $sha): bool
    {
        $task = self::requestTask($mac, $proof);
        if (!$task || self::UPDATE !== self::mode($task)) {
            return false;
        }
        $id = (int)$task->get('id');
        $host = self::$Host;
        $grant = static function () use ($id, $host, $mac, $proof, $version, $file, $sha): bool {
            $row = self::$DB->query(
                'SELECT taskMaintenanceGrants FROM tasks WHERE taskID = :task AND taskStateID = :state FOR UPDATE',
                [],
                [':task' => $id, ':state' => (int)TaskState::getProgressState()]
            )->fetch()->get();
            if (!$row) {
                return false;
            }
            $task = BootToken::taskForMaintenance($host, $mac, $proof, true);
            if (!$task || (int)$task->get('id') !== $id || self::UPDATE !== self::mode($task)) {
                return false;
            }
            $grants = $row['taskMaintenanceGrants'] === null ? [] : json_decode($row['taskMaintenanceGrants'], true);
            // A digest identifies the same content even if the vendor serves
            // a second name for the same package.
            if (!is_array($grants) || isset($grants[$sha]) || count($grants) >= HostFirmware::MAX_RELEASES) {
                return false;
            }
            try {
                FirmwareHold::assertMayGrantMaintenanceWrite($task);
            } catch (\Exception $e) {
                if (strpos($e->getMessage(), FirmwareHold::PREFIX) !== 0) {
                    throw $e;
                }
                return false;
            }
            if (!self::approvesFile($task, $version, $file, $sha, true)) {
                return false;
            }
            $grants[$sha] = [$file, $version];
            self::$DB->query(
                'UPDATE tasks SET taskMaintenanceGrants = :grants, taskCheckIn = :fresh WHERE taskID = :task',
                [],
                [':grants' => json_encode($grants), ':fresh' => self::niceDate()->format('Y-m-d H:i:s'), ':task' => $id]
            );
            self::audit($host, 'write-authorized', (string)$task->get('createdBy'), "$version $file $sha");
            return true;
        };
        $granted = false;
        return FirmwareHold::withMaintenanceAdmission(static function () use (&$granted, $grant): void {
            $granted = self::$DB->transaction($grant);
        }) && $granted;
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

    private static function audit(Host $host, string $event, string $actor, string $detail = ''): void
    {
        $site = self::site($host);
        if ($site === false) {
            throw new \RuntimeException(_('Failed to record the firmware maintenance event.'));
        }
        Host::recordMaintenance((int)$host->get('id'), $site, $actor, $event, $detail);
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
        $metadataMode = in_array($mode, [self::AVAILABILITY, self::UPDATE], true);
        $validStatus = $metadataMode
            ? in_array($status, ['metadata-verified', 'metadata-unavailable'], true) : $status === '';
        $offers = null;
        $rows = $validStatus && strlen($body) <= HostFirmware::MAX_BODY ? HostFirmware::parse($body, $offers) : null;
        if ($rows === null) {
            return 422;
        }
        return self::$DB->transaction(static function () use ($host, $mac, $proof, $task, $rows, $metadataMode, $offers, $status): int {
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
                $metadataMode && $status === 'metadata-verified' ? ($offers ?? []) : []
            );
            self::audit($host, $status ?: 'inventory-reported', 'FOS');
            return 200;
        });
    }
}
