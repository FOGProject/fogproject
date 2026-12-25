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

use FOG\Base\FOGBase;
use FOG\Items\HostFirmware;
use FOG\Router\HTTPResponseCodes;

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
        if (null === $modelID) {
            return self::evaluate([], $devices, $pending);
        }
        $query = self::$DB->link()->prepare(
            'SELECT `hfmGuid` AS guid, `hfmVersion` AS version, '
            . '`hfmVersionFormat` AS versionFormat FROM `hardwareModelFirmwareMinimums` '
            . 'WHERE `hfmModelID` = ? ORDER BY `hfmGuid`'
        );
        if (false === $query || !$query->execute([$modelID])) {
            throw new \RuntimeException('Could not read the firmware minimums.');
        }
        return self::evaluate($query->fetchAll(\PDO::FETCH_ASSOC), $devices, $pending);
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
