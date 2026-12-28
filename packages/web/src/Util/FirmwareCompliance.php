<?php
/**
 * Evaluates model firmware minimums (#3148).
 *
 * PHP version 7.4+
 *
 * @category Firmware
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\HostFirmware;
use FOG\Items\Task;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Idempotency;
use FOG\Service\NodeWrites;

/**
 * Applies the same minimums to manually assigned and automatically matched
 * models. The caller must provide only final evidence for the attempt being
 * evaluated. The advisory hostFirmware snapshot is not a source of evidence.
 */
class FirmwareCompliance extends FOGBase
{
    const NO_REQUIREMENT = 'no-requirement';
    const PENDING = 'verification-pending';
    const UNKNOWN = 'unknown';
    const BELOW = 'below-minimum';
    const COMPLIANT = 'compliant';

    private const DECIMAL_SECTIONS = [
        'number' => 1,
        'pair' => 2,
        'bcd' => 2,
        'triplet' => 3,
        'surface' => 3,
        'surface-legacy' => 3,
        'dell-bios' => 3,
        'dell-bios-msb' => 3,
        'quad' => 4,
        'intel-me' => 4,
        'intel-me2' => 4,
        'intel-csme19' => 4,
    ];

    /** @return string[] Version formats accepted for a minimum. */
    public static function versionFormats(): array
    {
        return array_merge(['plain', 'hex'], array_keys(self::DECIMAL_SECTIONS));
    }

    /**
     * Set or remove one model's minimum and record the change atomically.
     * The web and REST settings should call this after deployment admission
     * enforces minimums on every path.
     *
     * @param int         $modelID hardware model being edited
     * @param string      $guid    fwupd device GUID
     * @param string|null $version required version, or null to remove it
     * @param string      $format  fwupd format of the required version
     *
     * @return void
     */
    public static function setMinimum(int $modelID, string $guid, ?string $version, string $format = ''): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Edit firmware minimums on the main server.'), HTTPResponseCodes::HTTP_FORBIDDEN);
        }
        Authorization::assertPermission('hardwaremodel.edit');
        Authorization::assertPermission('firmware.approve');
        if (!self::isGuid($guid)) {
            throw new \InvalidArgumentException(
                _('Enter a valid firmware device GUID.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if (null !== $version && null === self::compareVersions($version, $version, $format)) {
            throw new \InvalidArgumentException(
                _('Enter a firmware version that matches the selected format.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $guid = strtolower($guid);
        $after = null === $version ? null : ['version' => $version, 'versionFormat' => $format];
        self::$DB->retryTransaction(static function () use ($modelID, $guid, $after) {
            $pdo = self::$DB->link();
            // Lock the parent even when this particular GUID has no row yet.
            $model = $pdo->prepare('SELECT `hwmName` FROM `hardwareModels` WHERE `hwmID` = ? FOR UPDATE');
            if (false === $model || !$model->execute([$modelID])) {
                throw new \RuntimeException(_('Could not read the hardware model.'));
            }
            $name = $model->fetchColumn();
            $model->closeCursor();
            if (false === $name) {
                throw new \InvalidArgumentException(_('Hardware model not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
            }
            $current = $pdo->prepare(
                'SELECT `hfmVersion` AS version, `hfmVersionFormat` AS versionFormat '
                . 'FROM `hardwareModelFirmwareMinimums` WHERE `hfmModelID` = ? AND `hfmGuid` = ? FOR UPDATE'
            );
            if (false === $current || !$current->execute([$modelID, $guid])) {
                throw new \RuntimeException(_('Could not read the firmware minimum.'));
            }
            $before = $current->fetch(\PDO::FETCH_ASSOC) ?: null;
            $current->closeCursor();
            if ($before === $after) {
                return;
            }
            if (null === $after) {
                $write = $pdo->prepare('DELETE FROM `hardwareModelFirmwareMinimums` WHERE `hfmModelID` = ? AND `hfmGuid` = ?');
                $binds = [$modelID, $guid];
            } elseif (null === $before) {
                $write = $pdo->prepare(
                    'INSERT INTO `hardwareModelFirmwareMinimums` '
                    . '(`hfmModelID`, `hfmGuid`, `hfmVersion`, `hfmVersionFormat`) VALUES (?, ?, ?, ?)'
                );
                $binds = [$modelID, $guid, $after['version'], $after['versionFormat']];
            } else {
                $write = $pdo->prepare(
                    'UPDATE `hardwareModelFirmwareMinimums` SET `hfmVersion` = ?, `hfmVersionFormat` = ? '
                    . 'WHERE `hfmModelID` = ? AND `hfmGuid` = ?'
                );
                $binds = [$after['version'], $after['versionFormat'], $modelID, $guid];
            }
            if (false === $write || !$write->execute($binds)) {
                throw new \RuntimeException(_('Could not save the firmware minimum.'));
            }
            if (!Audit::recordAside([
                'type' => 'hardwaremodel.firmwareminimum',
                'subjectType' => 'hardwaremodel',
                'subjectID' => $modelID,
                'subjectLabel' => (string)$name,
                'permission' => 'hardwaremodel.edit,firmware.approve',
                'affectedCount' => 1,
                'renderable' => 1,
                'text' => json_encode(['guid' => $guid, 'before' => $before, 'after' => $after], JSON_THROW_ON_ERROR),
            ])) {
                throw new \RuntimeException(_('Could not record the firmware minimum change in the audit log.'));
            }
        });
        Idempotency::changed();
    }

    /**
     * Explain why a model with minimums cannot be deleted. Its minimums
     * are removed separately through the authorized, audited settings path.
     *
     * @param int[] $modelIDs the models being deleted
     *
     * @return void
     */
    public static function assertModelsDeletable(array $modelIDs): void
    {
        $modelIDs = HardwareModelMatcher::positiveIDs($modelIDs);
        if (!$modelIDs) {
            return;
        }
        $query = self::$DB->link()->prepare(
            'SELECT 1 FROM `hardwareModelFirmwareMinimums` WHERE `hfmModelID` IN ('
            . implode(',', array_fill(0, count($modelIDs), '?')) . ') LIMIT 1'
        );
        if (false === $query || !$query->execute($modelIDs)) {
            throw new \RuntimeException(_('Could not check the model firmware minimums.'));
        }
        if (false !== $query->fetchColumn()) {
            throw new \InvalidArgumentException(
                _('Remove the firmware minimums before deleting the hardware model.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }

    /**
     * Read the model's current requirements and evaluate them. A read
     * failure cannot be reported as a model with no requirement.
     *
     * @param int|null   $modelID  current hardware model, or null if unassigned
     * @param array|null $devices  final inventory rows, or null if unavailable
     * @param bool       $pending  whether the attempt is awaiting verification
     *
     * @return array status and the result for each required device GUID
     */
    public static function forModel(?int $modelID, ?array $devices, bool $pending = false): array
    {
        return self::evaluate(self::minimums($modelID ?? 0), $devices, $pending);
    }

    /** @return array Minimum versions, ordered by device GUID. */
    public static function minimums(int $modelID): array
    {
        if ($modelID < 1) {
            return [];
        }
        try {
            $query = self::$DB->link()->prepare(
                'SELECT `hfmGuid` AS guid, `hfmVersion` AS version, '
                . '`hfmVersionFormat` AS versionFormat FROM `hardwareModelFirmwareMinimums` '
                . 'WHERE `hfmModelID` = ? ORDER BY `hfmGuid`'
            );
            if (false === $query || !$query->execute([$modelID])) {
                throw new \PDOException('the query failed');
            }
            return $query->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            // The code runs before the schema step: nobody could set a minimum.
            if (1146 === (int)($e->errorInfo[1] ?? 0)) {
                return [];
            }
            // Any other error can hide a minimum, so the caller must stop. The
            // detail stays on the server: this text can reach a client.
            self::logFault('The firmware minimums could not be read: ' . $e->getMessage());
            throw new \RuntimeException(_('The firmware minimums could not be read. Try again.'), 0, $e);
        }
    }

    /**
     * The firmware devices that computers of one model reported, one entry for
     * each device. Only a device whose version can be compared is listed, for
     * no other can meet a minimum.
     *
     * @param int         $modelID the hardware model
     * @param string|null $where   a condition on `hosts`, the host scope of
     *                             the caller, or null for every host
     *
     * @return array rows with name, guids, version (the newest one that a
     *               computer has) and versionFormat, ordered by name
     */
    public static function knownDevices(int $modelID, ?string $where = null): array
    {
        if ($modelID < 1) {
            return [];
        }
        try {
            $query = self::$DB->link()->prepare(
                'SELECT DISTINCT `hfName` AS name, `hfGuids` AS guids, '
                . '`hfVersion` AS version, `hfVersionFormat` AS versionFormat '
                . 'FROM `hostFirmware` INNER JOIN `hosts` ON `hosts`.`hostID` = `hostFirmware`.`hfHostID` '
                . 'WHERE `hosts`.`hostHardwareModelID` = ? AND `hostFirmware`.`hfGuids` <> \'\''
                . (null === $where ? '' : ' AND (' . $where . ')')
                . ' ORDER BY `hfName`, `hfGuids`'
            );
            if (false === $query || !$query->execute([$modelID])) {
                throw new \PDOException('the query failed');
            }
            $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            // The names only help a person. Without them the GUID still works.
            self::logFault('The firmware devices of a model could not be read: ' . $e->getMessage());
            return [];
        }
        $devices = [];
        foreach ($rows as $row) {
            $format = (string)($row['versionFormat'] ?? '');
            $version = (string)($row['version'] ?? '');
            if (null === self::compareVersions($version, $version, $format)) {
                continue;
            }
            $row['guids'] = strtolower($row['guids']);
            $key = $row['guids'] . "\n" . $format;
            if (!isset($devices[$key])
                || self::compareVersions($devices[$key]['version'], $version, $format) < 0
            ) {
                $devices[$key] = $row;
            }
        }
        foreach ($devices as &$device) {
            $device['guids'] = explode("\n", $device['guids']);
        }
        unset($device);
        return array_values($devices);
    }

    /**
     * The device names of knownDevices() by GUID.
     *
     * @param array $devices rows of knownDevices()
     *
     * @return array<string, string>
     */
    public static function deviceNames(array $devices): array
    {
        $names = [];
        foreach ($devices as $device) {
            foreach ($device['guids'] as $guid) {
                $names[$guid] = $names[$guid] ?? $device['name'];
            }
        }
        return $names;
    }

    /** @return array Minimums for this registered deployment. */
    public static function deploymentMinimums(Task $task): array
    {
        if ($task->isHostless() || !$task->isImagingTask() || $task->isCapture()) {
            return [];
        }
        return self::minimums((int)$task->getHost()->get('hardwareModelID'));
    }

    /**
     * An explanation of the first device with the decisive status.
     *
     * @param array                 $result an evaluate() result
     * @param array<string, string> $names  deviceNames(), for a device that this
     *                                      computer did not report
     *
     * @return string
     */
    public static function refusal(array $result, array $names = []): string
    {
        if (self::PENDING === $result['status']) {
            return _('Final firmware verification is pending for this deployment.');
        }
        foreach ($result['devices'] as $device) {
            if ($device['status'] !== $result['status']) {
                continue;
            }
            if (self::BELOW === $device['status']) {
                return sprintf(
                    _('Firmware for %s is %s. This deployment requires at least %s.'),
                    $device['name'] ?: $device['guid'],
                    $device['installed'],
                    $device['minimum']
                );
            }
            if (self::UNKNOWN === $device['status']) {
                // No installed version: no reported device has this GUID.
                if (null === $device['installed']) {
                    $name = $names[$device['guid']] ?? '';
                    return sprintf(
                        _('This computer did not report the firmware device %s. This deployment requires it with at least version %s.'),
                        '' === $name ? $device['guid'] : $name . ' (' . $device['guid'] . ')',
                        $device['minimum']
                    );
                }
                if ('' === $device['installed']) {
                    return sprintf(
                        _('This computer reported no firmware version for %s. This deployment requires at least version %s.'),
                        $device['name'] ?: $device['guid'],
                        $device['minimum']
                    );
                }
                return sprintf(
                    _('The firmware version %s of %s cannot be compared with the required minimum %s.'),
                    $device['installed'],
                    $device['name'] ?: $device['guid'],
                    $device['minimum']
                );
            }
        }
        return '';
    }

    /**
     * The task log message for an attempt. Keep the decisive reason with the
     * status so later changes to the model cannot change the recorded result.
     * A deploy with no minimum has none, so its log reads as it always did.
     */
    public static function reportMessage(string $status, string $reason = ''): string
    {
        if (self::NO_REQUIREMENT === $status) {
            return '';
        }
        $labels = [
            self::COMPLIANT => _('Firmware verification: Compliant'),
            self::BELOW => _('Firmware verification: Below required minimum'),
            self::UNKNOWN => _('Firmware verification: Unknown or outdated inventory'),
            self::PENDING => _('Firmware verification: Verification pending'),
        ];
        $message = $labels[$status];
        return '' === $reason ? $message : $message . '. ' . $reason;
    }

    /**
     * Evaluate all configured GUIDs against one verified scan. Two devices can
     * report one GUID, such as two equal disks. Each of them must then meet
     * the minimum. Pending verification takes precedence over any supplied rows.
     *
     * @param array      $requirements rows with guid, version and versionFormat
     * @param array|null $devices      HostFirmware::parse() rows, or null
     * @param bool       $pending      whether final verification is pending
     *
     * @return array status and per-GUID results
     */
    public static function evaluate(array $requirements, ?array $devices, bool $pending = false): array
    {
        if (!$requirements) {
            return ['status' => self::NO_REQUIREMENT, 'devices' => []];
        }

        $byGuid = [];
        foreach ($pending ? [] : ($devices ?? []) as $device) {
            foreach (array_unique(explode("\n", strtolower($device['guids']))) as $guid) {
                $byGuid[$guid][] = $device;
            }
        }
        $rank = [self::COMPLIANT => 0, self::UNKNOWN => 1, self::BELOW => 2, self::PENDING => 3];
        $results = [];
        $summary = self::COMPLIANT;
        foreach ($requirements as $requirement) {
            $guid = strtolower($requirement['guid']);
            $format = $requirement['versionFormat'];
            $minimum = $requirement['version'];
            // The result names the device that is furthest from passing.
            $device = null;
            $status = self::UNKNOWN;
            foreach ($byGuid[$guid] ?? [] as $match) {
                $order = self::isGuid($guid) && ($match['versionFormat'] ?? '') === $format
                    ? self::compareVersions($match['version'], $minimum, $format)
                    : null;
                $found = null === $order ? self::UNKNOWN : ($order < 0 ? self::BELOW : self::COMPLIANT);
                if (null === $device || $rank[$found] > $rank[$status]) {
                    $device = $match;
                    $status = $found;
                }
            }
            if ($pending) {
                $status = self::PENDING;
                $summary = self::PENDING;
            } elseif ($rank[$status] > $rank[$summary]) {
                $summary = $status;
            }
            $results[] = [
                'guid' => $guid,
                'name' => $device['name'] ?? null,
                'installed' => $device['version'] ?? null,
                'minimum' => $minimum,
                'versionFormat' => $format,
                'status' => $status,
            ];
        }
        return ['status' => $summary, 'devices' => $results];
    }

    /**
     * Compare canonical fwupd device versions. fwupd 2.0.4 orders plain
     * strings bytewise and decimal sections numerically. Its uint32 hex
     * values sort numerically as well. Limit comparison to those
     * representations to avoid inferring a format or accepting overflow.
     *
     * @param string $installed reported installed version
     * @param string $minimum   required minimum
     * @param string $format    the matching fwupd version format
     *
     * @return int|null -1, 0, or 1, or null if the values cannot be compared
     */
    public static function compareVersions(string $installed, string $minimum, string $format): ?int
    {
        if ('plain' === $format) {
            foreach ([$installed, $minimum] as $value) {
                if (strlen($value) > HostFirmware::MAX_VERSION || trim($value) !== $value
                    || 1 !== preg_match('/^[ -~]+$/D', $value)
                ) {
                    return null;
                }
            }
            return strcmp($installed, $minimum) <=> 0;
        }
        if ('hex' === $format) {
            if (1 !== preg_match('/^0x[0-9a-fA-F]{1,16}$/D', $installed)
                || 1 !== preg_match('/^0x[0-9a-fA-F]{1,16}$/D', $minimum)
                || strlen(ltrim(substr($installed, 2), '0')) > 8
                || strlen(ltrim(substr($minimum, 2), '0')) > 8
            ) {
                return null;
            }
            $a = hexdec($installed);
            $b = hexdec($minimum);
            // fwupd leaves the literal spelling of zero unchanged.
            return (0 === $a && 0 === $b) ? (strcmp($installed, $minimum) <=> 0) : ($a <=> $b);
        }
        $sections = self::DECIMAL_SECTIONS[$format] ?? null;
        if (null === $sections || strlen($installed) > HostFirmware::MAX_VERSION
            || strlen($minimum) > HostFirmware::MAX_VERSION
        ) {
            return null;
        }
        $pattern = '/^[0-9]+(?:\.[0-9]+){' . ($sections - 1) . '}$/D';
        if (1 !== preg_match($pattern, $installed) || 1 !== preg_match($pattern, $minimum)) {
            return null;
        }
        $left = explode('.', $installed);
        $right = explode('.', $minimum);
        $order = 0;
        foreach ($left as $index => $section) {
            $a = ltrim($section, '0');
            $b = ltrim($right[$index], '0');
            if (self::_decimalOrder($a, '9223372036854775807') > 0
                || self::_decimalOrder($b, '9223372036854775807') > 0
            ) {
                return null;
            }
            if (0 === $order) {
                $order = self::_decimalOrder($a, $b);
            }
        }
        return $order;
    }

    /**
     * Compare unsigned decimal strings without leading zeros or integer casts.
     *
     * @param string $a first number
     * @param string $b second number
     *
     * @return int -1, 0, or 1
     */
    private static function _decimalOrder(string $a, string $b): int
    {
        return (strlen($a) <=> strlen($b)) ?: (strcmp($a, $b) <=> 0);
    }

    /**
     * Check the unbraced GUID representation used by fwupd.
     *
     * @param string $guid device GUID
     *
     * @return bool
     */
    public static function isGuid(string $guid): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $guid);
    }
}
