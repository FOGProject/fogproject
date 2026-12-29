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
use FOG\Db\DatabaseManager;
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
use FOG\Webhook\Outbox;

final class MaintenanceInventory extends FOGBase
{
    const INVENTORY = 'inventory';
    const AVAILABILITY = 'availability';
    const UPDATE = 'update';
    const VERIFY = 'verify';
    const RECOVERY_AGE = '+7 days';
    const MENUS = [
        self::INVENTORY => 'fog.fwmaintenance.inventory',
        self::AVAILABILITY => 'fog.fwmaintenance.availability',
        self::UPDATE => 'fog.fwmaintenance.update',
    ];
    /** The posted fwtype of a temporary task: this prefix, then the mode. */
    const FWTYPE_PREFIX = 'maintenance-';
    /**
     * The fields of a raw 32-bit version, each as [shift, mask, added], from
     * fu_version_from_uint32() in libfwupdplugin/fu-version-common.c of the
     * fwupd that FOS builds (2.0.4). The uefi_capsule plugin converts with
     * that function only. rawVersionText() also handles hex.
     */
    private const RAW_VERSION_FIELDS = [
        'quad' => [[24, 0xff, 0], [16, 0xff, 0], [8, 0xff, 0], [0, 0xff, 0]],
        'triplet' => [[24, 0xff, 0], [16, 0xff, 0], [0, 0xffff, 0]],
        'pair' => [[16, 0xffff, 0], [0, 0xffff, 0]],
        'bcd' => [[24, 0xff, 0], [16, 0xff, 0], [8, 0xff, 0], [0, 0xff, 0]],
        'intel-me' => [[29, 0x07, 11], [24, 0x1f, 0], [16, 0xff, 0], [0, 0xffff, 0]],
        'intel-me2' => [[28, 0x0f, 0], [24, 0x0f, 0], [16, 0xff, 0], [0, 0xffff, 0]],
        'intel-csme19' => [[29, 0x07, 19], [24, 0x1f, 0], [16, 0xff, 0], [0, 0xffff, 0]],
        'surface-legacy' => [[22, 0x3ff, 0], [10, 0xfff, 0], [0, 0x3ff, 0]],
        'surface' => [[24, 0xff, 0], [8, 0xffff, 0], [0, 0xff, 0]],
        'dell-bios' => [[16, 0xff, 0], [8, 0xff, 0], [0, 0xff, 0]],
        'dell-bios-msb' => [[24, 0xff, 0], [16, 0xff, 0], [8, 0xff, 0]],
    ];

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
        if ($mode === self::VERIFY && $type === TaskType::FIRMWARE_UPDATE) {
            return self::VERIFY;
        }
        return is_string($mode) && isset(self::MENUS[$mode]) && self::taskType($mode) === $type ? $mode : '';
    }

    /** A web tree can be updated while its database is still on the previous step. */
    public static function hasRecoverySchema(): bool
    {
        return in_array('taskmaintenancedeadline', DatabaseManager::tableColumns('tasks'), true)
            && in_array('taskmaintenanceresult', DatabaseManager::tableColumns('tasks'), true);
    }

    /**
     * A native PXE boot for the reserved MAC can get only readback authority.
     *
     * A canceled task does not boot into readback: Cancel is the way out for a
     * computer whose readback can never succeed. Its reservation stays until
     * the deadline.
     */
    public static function resume(
        Host $host,
        string $mac,
        ?int &$nvramTask = null,
        ?string &$nvramScopeHash = null
    ): ?string {
        $nvramTask = null;
        $nvramScopeHash = null;
        if (NodeWrites::active() || !self::hasRecoverySchema() || !$host->isMaintenanceOnly()
            || $host->get('pending') || !self::inServingSite($host)
        ) {
            return null;
        }
        return self::$DB->transaction(static function () use ($host, $mac, &$nvramTask, &$nvramScopeHash): ?string {
            $hostID = (int)$host->get('id');
            if (!self::lockHost($hostID) || !self::inServingSite($host)) {
                return null;
            }
            $row = self::$DB->query(
                'SELECT taskID, taskMaintenanceGrants FROM tasks WHERE taskHostID = :host AND taskMAC = :mac AND taskTypeID = :type '
                . "AND taskMaintenanceMode IN ('update', 'verify') AND taskMaintenanceResult IS NULL "
                . 'AND taskMaintenanceDeadline > :now AND taskStateID <> :canceled '
                . 'ORDER BY taskID DESC LIMIT 1 FOR UPDATE',
                [],
                [
                    ':host' => $hostID,
                    ':mac' => $mac,
                    ':type' => TaskType::FIRMWARE_UPDATE,
                    ':now' => self::niceDate()->format('Y-m-d H:i:s'),
                    ':canceled' => (int)self::getCancelledState(),
                ]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!$row) {
                return null;
            }
            $raw = BootToken::newProof();
            self::$DB->query(
                "UPDATE tasks SET taskMaintenanceMode = 'verify', taskTokenHash = :proof WHERE taskID = :task",
                [],
                [':proof' => hash('sha256', $raw), ':task' => (int)$row['taskID']]
            );
            $grants = json_decode((string)$row['taskMaintenanceGrants'], true);
            $nvramGrants = is_array($grants) ? array_filter($grants, static function ($grant): bool {
                return ($grant[3] ?? null) === 'nvram';
            }) : [];
            if ($nvramGrants) {
                $nvramTask = (int)$row['taskID'];
                $hash = reset($nvramGrants)[4] ?? null;
                if (count($grants) === 1 && is_string($hash) && preg_match('/^[0-9a-f]{64}$/D', $hash)) {
                    $nvramScopeHash = $hash;
                }
            }
            return $raw;
        });
    }

    /** Lock in the same order as release and the scheduler. */
    private static function lockHost(int $hostID): bool
    {
        return (bool)self::$DB->query(
            'SELECT hostID FROM hosts WHERE hostID = :host AND hostMaintenanceOnly = 1 FOR UPDATE',
            [],
            [':host' => $hostID]
        )->fetch()->get();
    }

    /**
     * End an update with no grant. A concurrent grant and checkout cannot both
     * win. $refused: FOS did not write an update that it had, or could not
     * find out. That task fails, so it does not look like a finished update.
     */
    public static function checkoutUnwritten(string $mac, string $proof, bool $refused = false): ?int
    {
        $task = self::requestTask($mac, $proof);
        if (!$task && $refused) {
            // A repeated request: the first one failed the task.
            $task = self::requestTask($mac, $proof, (int)TaskState::getFailedState());
        }
        if (!$task || self::mode($task) !== self::UPDATE) {
            return null;
        }
        $host = self::$Host;
        return self::$DB->transaction(static function () use ($host, $task, $mac, $proof, $refused): int {
            if (!self::lockHost((int)$host->get('id'))) {
                return 403;
            }
            $row = self::$DB->query(
                'SELECT taskMaintenanceGrants FROM tasks WHERE taskID = :task FOR UPDATE',
                [],
                [':task' => (int)$task->get('id')]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!$row || !BootToken::taskForMaintenance($host, $mac, $proof, true)) {
                $failed = (int)TaskState::getFailedState();
                if ($row && $refused && BootToken::taskForMaintenance($host, $mac, $proof, true, $failed)) {
                    return $row['taskMaintenanceGrants'] === null ? 200 : 409;
                }
                $complete = (int)TaskState::getCompleteState();
                return BootToken::taskForMaintenance($host, $mac, $proof, true, $complete) ? 200 : 403;
            }
            if ($row['taskMaintenanceGrants'] !== null) {
                return 409;
            }
            $ended = $refused
                ? self::endTask($task, TaskState::getFailedState(), Outbox::TASK_FAILED)
                : self::endTask($task, TaskState::getCompleteState(), Outbox::TASK_COMPLETED);
            if (true !== $ended) {
                return 500;
            }
            self::audit(
                $host,
                $refused ? 'refused-before-write' : 'no-write-granted',
                (string)$task->get('createdBy'),
                "$mac " . $task->get('id')
            );
            return 200;
        });
    }

    /**
     * Complete the same attempt from an authenticated scan. Only versions
     * observed on every granted device establish a final result.
     */
    private static function readback(Host $host, string $mac, string $proof, string $body): int
    {
        if (NodeWrites::active() || !self::hasRecoverySchema() || strlen($body) > HostFirmware::MAX_BODY) {
            return 403;
        }
        $rows = HostFirmware::parse($body);
        $devices = json_decode($body, true)['Devices'] ?? [];
        $pending = [];
        foreach (is_array($devices) ? $devices : [] as $device) {
            if (($device['UpdateState'] ?? null) === 4 && is_string($device['DeviceId'] ?? null)) {
                $pending[strtolower($device['DeviceId'])] = true;
            }
        }
        return self::$DB->transaction(static function () use ($host, $mac, $proof, $rows, $pending): int {
            if (!self::lockHost((int)$host->get('id'))) {
                return 403;
            }
            // Both the writer and the verifier serialize on the same task.
            $task = BootToken::maintenanceReadback($host, $mac, $proof);
            if (!$task) {
                return 403;
            }
            $id = (int)$task->get('id');
            $row = self::$DB->query(
                'SELECT taskMaintenanceGrants, taskMaintenanceResult, taskTokenHash FROM tasks WHERE taskID = :task FOR UPDATE',
                [],
                [':task' => $id]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!$row || !hash_equals((string)$row['taskTokenHash'], hash('sha256', $proof))) {
                return 403;
            }
            if ($row['taskMaintenanceGrants'] === null) {
                return 409;
            }
            $versions = [];
            foreach ($rows ?? [] as $device) {
                $key = $device['deviceID'];
                if (isset($versions[$key])) {
                    return 422;
                }
                $versions[$key] = $device;
            }
            $grants = json_decode((string)$row['taskMaintenanceGrants'], true);
            if (!is_array($grants) || !$grants) {
                return 422;
            }
            // The formats of the scan before the write. replaceForHost() below
            // replaces them with those of this report.
            $stored = self::$DB->query(
                'SELECT hfDeviceID, hfVersionFormat FROM hostFirmware WHERE hfHostID = :host',
                [],
                [':host' => (int)$host->get('id')]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            $formats = array_column((array)$stored, 'hfVersionFormat', 'hfDeviceID');
            $success = true;
            $evidence = [];
            foreach ($grants as $sha => $grant) {
                if (!isset($grant[2], $versions[$grant[2]])
                    || $versions[$grant[2]]['version'] === ''
                    || isset($pending[$grant[2]])
                ) {
                    return 422;
                }
                [$file, $target, $device] = $grant;
                $reported = $versions[$device];
                $observed = $reported['version'];
                $success = $success && self::matchesGrantedVersion($target, $reported, $formats[$device] ?? '');
                $evidence[$sha] = ['file' => $file, 'target' => $target, 'device' => $device, 'observed' => $observed];
            }
            $outcome = $success ? 'verified' : 'verification-failed';
            $detail = json_encode(['task' => $id, 'mac' => $mac, 'releases' => $evidence], JSON_THROW_ON_ERROR);
            if ($row['taskMaintenanceResult'] !== null) {
                return hash_equals($row['taskMaintenanceResult'], $detail) ? 200 : 409;
            }
            self::finishRecovery($host, $task, $outcome, $detail);
            HostFirmwareManager::replaceForHost((int)$host->get('id'), $rows ?? [], self::niceDate()->format('Y-m-d H:i:s'), []);
            return 200;
        });
    }

    /**
     * fwupd reports a UEFI version as its raw 32-bit number after the reboot,
     * because the verification boot loads no metadata. $format is the version
     * format of the device in the metadata scan before the write. Without a
     * format that rawVersionText() knows, a raw number never matches: one
     * number is a different version in each format.
     *
     * A release can write a section with zeros in front: LVFS names a ThinkPad
     * P53 BIOS 0.2.01, and the computer reports 0.2.1. fwupd compares the
     * sections of a decimal format as numbers, so this does too.
     */
    private static function matchesGrantedVersion(string $target, array $reported, string $format): bool
    {
        $observed = $reported['version'];
        if ($observed === $target) {
            return true;
        }
        if ($reported['plugin'] === 'uefi_capsule' && $reported['versionFormat'] === 'number') {
            $raw = (int)$observed;
            if (!ctype_digit($observed) || $raw > 0xffffffff || (string)$raw !== $observed) {
                return false;
            }
            $observed = self::rawVersionText($raw, $format);
        } else {
            $format = $reported['versionFormat'];
        }
        return $observed === $target || (isset(self::RAW_VERSION_FIELDS[$format])
            && self::withoutLeadingZeros((string)$observed) === self::withoutLeadingZeros($target));
    }

    /** A version of a decimal format, with no zeros in front of a section. */
    private static function withoutLeadingZeros(string $version): string
    {
        return (string)preg_replace('/(^|\.)0+(?=\d)/', '$1', $version);
    }

    /** The text fwupd shows for a raw number, or null for a format it cannot convert. */
    private static function rawVersionText(int $raw, string $format): ?string
    {
        if ($format === 'hex') {
            return sprintf('0x%08x', $raw);
        }
        $fields = [];
        foreach (self::RAW_VERSION_FIELDS[$format] ?? [] as [$shift, $mask, $add]) {
            $value = ($raw >> $shift) & $mask;
            $fields[] = $format === 'bcd' ? ($value >> 4) * 10 + ($value & 0x0f) : $value + $add;
        }
        return $fields ? implode('.', $fields) : null;
    }

    /** Record a terminal attempt while the caller owns the host and task locks. */
    public static function finishRecovery(Host $host, Task $task, string $outcome, string $detail): void
    {
        $success = $outcome === 'verified';
        $state = $success ? TaskState::getCompleteState() : ($outcome === 'outcome-unknown'
            ? TaskState::getNoReportState() : TaskState::getFailedState());
        $ended = self::endTask($task, $state, $success ? Outbox::TASK_COMPLETED : Outbox::TASK_FAILED);
        if ($ended === null) {
            throw new \RuntimeException(_('Could not end the firmware task.'));
        }
        self::$DB->query(
            "UPDATE tasks SET taskMaintenanceMode = 'verify', taskMaintenanceResult = :result, taskStateChangedTime = :ended "
            . 'WHERE taskID = :task',
            [],
            [
                ':result' => $detail,
                ':ended' => self::niceDate()->format('Y-m-d H:i:s'),
                ':task' => (int)$task->get('id'),
            ]
        );
        self::audit($host, $outcome, (string)$task->get('createdBy'), $detail);
    }

    /** Called with both the reservation and its tasks already locked by the reaper. */
    public static function expireGrantedWrites(Host $host, string $now): bool
    {
        $rows = self::$DB->query(
            'SELECT taskID, taskMAC, taskMaintenanceGrants FROM tasks WHERE taskHostID = :host '
            . 'AND taskMaintenanceDeadline <= :deadline AND taskMaintenanceResult IS NULL',
            [],
            [':host' => (int)$host->get('id'), ':deadline' => $now]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        foreach ((array)$rows as $row) {
            $task = new Task((int)$row['taskID']);
            $detail = json_encode([
                'task' => (int)$row['taskID'],
                'mac' => (string)$row['taskMAC'],
                'grants' => json_decode((string)$row['taskMaintenanceGrants'], true),
            ], JSON_THROW_ON_ERROR);
            self::finishRecovery($host, $task, 'outcome-unknown', $detail);
        }
        return (bool)$rows;
    }

    /**
     * The no-write deadline applies to every mode, even if FOS checked in and
     * went offline before it requested a grant or sent its report. The caller
     * owns the host and task locks.
     */
    public static function expireUnwritten(Host $host, string $cutoff): bool
    {
        $states = implode(',', array_map(
            'intval',
            array_merge((array)TaskState::getQueuedStates(), [TaskState::getProgressState()])
        ));
        $rows = self::$DB->query(
            'SELECT taskID, taskMAC, taskMaintenanceMode FROM tasks WHERE taskHostID = :host '
            . 'AND taskMaintenanceMode IS NOT NULL '
            . 'AND taskStateID IN (' . $states . ') AND taskMaintenanceGrants IS NULL '
            . 'AND GREATEST(taskCreateTime, COALESCE(taskCheckIn, taskCreateTime)) < :cutoff',
            [],
            [':host' => (int)$host->get('id'), ':cutoff' => $cutoff]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        foreach ((array)$rows as $row) {
            $task = new Task((int)$row['taskID']);
            if (true !== self::endTask($task, TaskState::getNoReportState(), Outbox::TASK_FAILED)) {
                throw new \RuntimeException(_('Could not end the abandoned firmware task.'));
            }
            // A read-only task never writes, so its row does not speak of one.
            $event = self::UPDATE === $row['taskMaintenanceMode'] ? 'abandoned-before-write' : 'abandoned';
            self::audit($host, $event, (string)$task->get('createdBy'), $row['taskMAC'] . ' ' . $task->get('id'));
        }
        return (bool)$rows;
    }

    /** @return bool|null As Task::endOnce(). */
    private static function endTask(Task $task, int $state, string $event): ?bool
    {
        return $task->endOnce($state, $event, [], static function () use ($task): void {
            if (!TaskLog::recordState($task)) {
                throw new \RuntimeException(_('Could not record the firmware task result.'));
            }
        });
    }

    /** Resolve authenticated metadata and report requests on the main server. */
    public static function requestTask(string $mac, string $proof, ?int $ended = null): ?Task
    {
        $address = new MACAddress($mac);
        if (!$address->isValid() || '' === $proof || NodeWrites::active()) {
            return null;
        }
        self::getHostItem(false, false, true, false, false, (string)$address);
        return BootToken::taskForMaintenance(self::$Host, (string)$address, $proof, true, $ended);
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
    public static function grantWrite(
        string $mac,
        string $proof,
        string $version,
        string $file,
        string $sha,
        string $device,
        string $delivery = '',
        ?string $nvramScopeHash = null
    ): bool {
        if (!in_array($delivery, ['', 'nvram'], true) || !self::hasRecoverySchema() || !preg_match('/^[0-9a-f]{40}$/D', $device)) {
            return false;
        }
        // A missing hash is the legacy NVRAM request. An explicit hash is
        // valid only for NVRAM and must be safe to return as a boot argument.
        if ($nvramScopeHash !== null
            && ($delivery !== 'nvram' || !preg_match('/^[0-9a-f]{64}$/D', $nvramScopeHash))
        ) {
            return false;
        }
        $task = self::requestTask($mac, $proof);
        if (!$task || self::UPDATE !== self::mode($task)) {
            return false;
        }
        $id = (int)$task->get('id');
        $host = self::$Host;
        $grant = static function () use ($id, $host, $mac, $proof, $version, $file, $sha, $device, $delivery, $nvramScopeHash): bool {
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
            // One NVRAM capsule owns BootNext and the task's private ESP scope.
            if (($delivery === 'nvram' && $grants) || in_array('nvram', array_column($grants, 3), true)) {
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
            $offer = self::$DB->query(
                'SELECT foDeviceID, foVersion, foCab, foSha256, foPlugin FROM firmwareOffer '
                . 'WHERE foHostID = :host AND foDeviceID = :device AND foVersion = :version AND foSha256 = :sha',
                [],
                [':host' => (int)$host->get('id'), ':device' => $device, ':version' => $version, ':sha' => $sha]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!$offer || $offer['foDeviceID'] !== $device || $offer['foVersion'] !== $version
                || $offer['foCab'] !== $file || $offer['foSha256'] !== $sha || $offer['foPlugin'] === 'uefi_dbx'
                || ($delivery === 'nvram' && $offer['foPlugin'] !== 'uefi_capsule')
            ) {
                return false;
            }
            $grants[$sha] = $delivery === 'nvram' ? [$file, $version, $device, $delivery] : [$file, $version, $device];
            if ($nvramScopeHash !== null) {
                $grants[$sha][] = $nvramScopeHash;
            }
            self::$DB->query(
                'UPDATE tasks SET taskMaintenanceGrants = :grants, taskCheckIn = :fresh, '
                . 'taskMaintenanceDeadline = :deadline WHERE taskID = :task',
                [],
                [
                    ':grants' => json_encode($grants, JSON_THROW_ON_ERROR),
                    ':fresh' => self::niceDate()->format('Y-m-d H:i:s'),
                    ':deadline' => self::niceDate(self::RECOVERY_AGE)->format('Y-m-d H:i:s'),
                    ':task' => $id,
                ]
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
        if ($status === 'readback') {
            return self::readback(self::$Host, $mac, $proof, $body);
        }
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
            // The host first, the order of resume(), release and the sweep.
            if (!self::lockHost((int)$host->get('id'))) {
                return 403;
            }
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
