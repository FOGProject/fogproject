<?php
/**
 * One firmware device reported for a host (#2457).
 *
 * PHP version 7.4+
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Net\FirmwareCache;
use FOG\Net\ReportToken;
use FOG\Util\FirmwareApproval;
use FOG\Util\FirmwareCompliance;

/**
 * One firmware device reported for a host (#2457).
 *
 * The Firmware Inventory task makes FOS run `fwupdtool get-devices --json`
 * and post the output. Each accepted report replaces the rows of the host,
 * so the table holds the current snapshot and no history. The endpoint takes
 * the per-task report token (#2549), and this class holds the rules that
 * decide what it accepts. They are static and take plain values, so a test
 * can drive the real code without a database.
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostFirmware extends FOGController
{
    /**
     * The most devices one report stores.
     */
    const MAX_DEVICES = 256;
    /**
     * The most GUIDs stored for one device.
     */
    const MAX_GUIDS = 64;
    /**
     * The largest decoded report body accepted, in bytes.
     */
    const MAX_BODY = 1048576;
    /**
     * The longest posted `firmware` field accepted, before it is decoded.
     * It is the base64 length of MAX_BODY: 4 * ceil(1048576 / 3). A longer
     * field cannot decode to a body within MAX_BODY, so the service refuses
     * it without decoding it. A constant expression cannot call ceil(), so
     * the test pins the formula.
     */
    const MAX_RAW = 1398104;
    /**
     * The widest each text column is, in characters.
     */
    const MAX_NAME = 255;
    const MAX_VENDOR = 255;
    const MAX_VERSION = 128;
    const MAX_VERSION_FORMAT = 32;
    const MAX_PLUGIN = 64;
    const MAX_GUID = 64;
    /**
     * The most offered releases stored for one device, and for one report.
     */
    const MAX_RELEASES = 64;
    const MAX_OFFERS = 2048;
    /**
     * The start of the reason refusal() gives for a missing or wrong report
     * token. The service answers those with HTTP 403 and every other refusal
     * with 200. Use isCredentialRefusal() to test for it.
     */
    const CREDENTIAL_REASON = 'Credential refused: ';
    /**
     * The hostFirmware table.
     *
     * @var string
     */
    protected $databaseTable = 'hostFirmware';
    /**
     * The hostFirmware fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hfID',
        'hostID' => 'hfHostID',
        'deviceID' => 'hfDeviceID',
        'name' => 'hfName',
        'vendor' => 'hfVendor',
        'version' => 'hfVersion',
        'plugin' => 'hfPlugin',
        'guids' => 'hfGuids',
        'updatable' => 'hfUpdatable',
        'date' => 'hfDate',
        'versionFormat' => 'hfVersionFormat'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'deviceID'
    ];
    /**
     * Ends in "id" but is not one: hfDeviceID is the fwupd DeviceId, a
     * 40 character hex string. Without this, save() would read the name as
     * a foreign key and refuse the row, as it did for husUserSID.
     *
     * @var array
     */
    protected $databaseFieldsNotInt = [
        'deviceID'
    ];
    /**
     * Read the output of `fwupdtool get-devices --json`.
     *
     * Returns null when the text is not JSON or has no Devices list: the
     * caller then changes nothing. Otherwise returns the rows to store,
     * keyed by common name, which may be an empty list. A device with no
     * name, or with a DeviceId that is not 40 hex characters, is skipped.
     * Text is cleaned and cut to its column width. At most MAX_DEVICES
     * rows are returned.
     *
     * A device may carry a `Releases` list (phase 3 of #2457): the
     * is-upgrade releases FOS was offered. Each entry has Version, FogCab and
     * FogSha256. When at least one kept device has a `Releases` key, $offers
     * is set to the offer rows, keyed by common name, which may be an empty
     * list: the caller then replaces the host's offer rows. Otherwise $offers
     * is null and the caller drops only the installed ones. An entry whose
     * FogCab fails FirmwareCache::CAB_NAME or whose FogSha256 fails
     * FirmwareCache::SHA256 is dropped.
     *
     * @param string     $json   the fwupdtool output
     * @param array|null $offers the offer rows, or null with no Releases key
     *
     * @return array|null
     */
    public static function parse(string $json, ?array &$offers = null): ?array
    {
        $offers = null;
        $data = json_decode($json, true);
        if (!is_array($data)
            || !isset($data['Devices'])
            || !is_array($data['Devices'])
        ) {
            return null;
        }
        return self::_deviceRows($data['Devices'], $offers);
    }

    /**
     * Parse a scan submitted for final verification. A device or GUID that
     * would be dropped from the display snapshot could share a required GUID
     * with another device, so the evaluator needs the complete list.
     * The caller still has to verify the task and its current report token.
     *
     * @param string $json the fwupdtool scan without offers
     *
     * @return array|null device rows accepted for evaluation, or no evidence
     */
    public static function parseVerification(string $json): ?array
    {
        if (strlen($json) > self::MAX_BODY) {
            return null;
        }
        $data = json_decode($json, true);
        $devices = $data['Devices'] ?? null;
        if (!is_array($devices) || !$devices || count($devices) > self::MAX_DEVICES
            || array_values($devices) !== $devices
        ) {
            return null;
        }
        $devicesWithGuids = [];
        foreach ($devices as $device) {
            if (!is_array($device) || array_key_exists('Releases', $device)) {
                return null;
            }
            $guids = array_key_exists('Guid', $device) ? $device['Guid'] : [];
            if (!is_array($guids) || count($guids) > self::MAX_GUIDS || array_values($guids) !== $guids) {
                return null;
            }
            foreach ($guids as $guid) {
                if (!is_string($guid) || !FirmwareCompliance::isGuid($guid)) {
                    return null;
                }
            }
            // fwupd can list devices with no model or firmware identity.
            // A device without a GUID cannot match a configured minimum.
            if ($guids) {
                // The name decides nothing here, so a device without one
                // must not void the scan. Its ID stands in.
                if ('' === HostDiskHealth::cleanText($device['Name'] ?? null, self::MAX_NAME)) {
                    $device['Name'] = $device['DeviceId'] ?? null;
                }
                $devicesWithGuids[] = $device;
            }
        }
        $offers = null;
        $rows = self::_deviceRows($devicesWithGuids, $offers);
        return $rows && count($rows) === count($devicesWithGuids) ? $rows : null;
    }

    /**
     * Normalize the device and offer rows used by both scan consumers.
     *
     * @param array      $devices the decoded fwupdtool device list
     * @param array|null $offers  the offered releases when present
     *
     * @return array the device rows
     */
    private static function _deviceRows(array $devices, ?array &$offers): array
    {
        $rows = [];
        foreach ($devices as $device) {
            if (count($rows) >= self::MAX_DEVICES) {
                break;
            }
            if (!is_array($device)) {
                continue;
            }
            $deviceID = $device['DeviceId'] ?? null;
            if (!is_string($deviceID)
                || !preg_match('/^[0-9a-fA-F]{40}$/D', $deviceID)
            ) {
                continue;
            }
            $name = HostDiskHealth::cleanText(
                $device['Name'] ?? null,
                self::MAX_NAME
            );
            if ('' === $name) {
                continue;
            }
            $guids = [];
            if (isset($device['Guid']) && is_array($device['Guid'])) {
                foreach ($device['Guid'] as $guid) {
                    $guid = HostDiskHealth::cleanText($guid, self::MAX_GUID);
                    if ('' !== $guid) {
                        $guids[] = $guid;
                    }
                    if (count($guids) >= self::MAX_GUIDS) {
                        break;
                    }
                }
            }
            $flags = $device['Flags'] ?? [];
            $reportedVersion = $device['Version'] ?? null;
            $version = HostDiskHealth::cleanText($reportedVersion, self::MAX_VERSION);
            $format = $device['VersionFormat'] ?? null;
            // The format describes the original version, which may have
            // needed cleaning or truncation for the inventory display.
            if ('' === $version || $reportedVersion !== $version
                || !is_string($format)
                || strlen($format) > self::MAX_VERSION_FORMAT
                || 1 !== preg_match('/^[a-z][a-z0-9-]*$/D', $format)
            ) {
                $format = '';
            }
            $row = [
                'deviceID' => strtolower($deviceID),
                'name' => $name,
                'vendor' => HostDiskHealth::cleanText(
                    $device['Vendor'] ?? null,
                    self::MAX_VENDOR
                ),
                'version' => $version,
                'versionFormat' => $format,
                'plugin' => HostDiskHealth::cleanText(
                    $device['Plugin'] ?? null,
                    self::MAX_PLUGIN
                ),
                'guids' => implode("\n", $guids),
                'updatable' => is_array($flags)
                    && in_array('updatable', $flags, true) ? 1 : 0
            ];
            $rows[] = $row;
            // A Releases key, even an empty one, means this post carries
            // the host's offers.
            if (!array_key_exists('Releases', $device)) {
                continue;
            }
            $offers = $offers ?? [];
            if (!is_array($device['Releases'])) {
                continue;
            }
            $kept = 0;
            foreach ($device['Releases'] as $release) {
                if ($kept >= self::MAX_RELEASES
                    || count($offers) >= self::MAX_OFFERS
                ) {
                    break;
                }
                $offer = self::_offerRow($row, $release);
                if (null !== $offer) {
                    $offers[] = $offer;
                    $kept++;
                }
            }
        }
        return $rows;
    }
    /**
     * One offer row from a device row and one `Releases` entry.
     *
     * @param array $device  the device row parse() built
     * @param mixed $release the Releases entry
     *
     * @return array|null null when the entry is not valid
     */
    private static function _offerRow(array $device, $release): ?array
    {
        if (!is_array($release)) {
            return null;
        }
        $cab = $release['FogCab'] ?? null;
        $sha = $release['FogSha256'] ?? null;
        if (!is_string($cab)
            || 1 !== preg_match(FirmwareCache::CAB_NAME, $cab)
            || !is_string($sha)
            || 1 !== preg_match(FirmwareCache::SHA256, $sha)
        ) {
            return null;
        }
        $version = HostDiskHealth::cleanText(
            $release['Version'] ?? null,
            self::MAX_VERSION
        );
        if ('' === $version) {
            return null;
        }
        return [
            'deviceID' => $device['deviceID'],
            'guids' => $device['guids'],
            'name' => $device['name'],
            'vendor' => $device['vendor'],
            'plugin' => $device['plugin'],
            'version' => $version,
            'cab' => $cab,
            'sha256' => $sha
        ];
    }
    /**
     * Whether a refusal() reason is a missing or wrong report token.
     *
     * @param string $reason the reason refusal() returned
     *
     * @return bool
     */
    public static function isCredentialRefusal(string $reason): bool
    {
        return 0 === strpos($reason, self::CREDENTIAL_REASON);
    }
    /**
     * Decide whether a report is accepted, and build the rows to store.
     *
     * The post must carry the report token of the host's active task
     * (#2549): ReportToken::refusal() checks it, and a refusal gives a
     * reason that isCredentialRefusal() recognizes, which the service
     * answers with HTTP 403. The token stays valid for the whole task, so
     * both posts of one Firmware Update task pass. The host must also have a
     * Firmware Inventory, a Firmware Update or a Secure Boot dbx Update task
     * that has checked in, which is the In-Progress state. The two update
     * tasks post after they flash, so the Firmware tab shows the new
     * versions (#2465, #2489).
     * The host id comes from what the server resolved for the posted MAC,
     * never from a posted field. The caller does not tell the client why it
     * was refused, and writes no log line for it. The reason is for a test
     * and a debugger.
     *
     * @param object|null $Host   the host found for the posted MAC
     * @param string      $body   the decoded report body
     * @param array       $rows   the rows to store, keyed by common name
     * @param string      $token  the posted report token, as sent
     * @param array|null  $offers the offer rows, or null with no Releases key
     *
     * @return string the reason for a refusal, or '' when accepted
     */
    public static function refusal(
        $Host,
        string $body,
        array &$rows = [],
        string $token = '',
        ?array &$offers = null
    ) {
        $rows = [];
        $offers = null;
        if (!$Host || !$Host->isValid()) {
            return 'Unknown host';
        }
        $Task = $Host->get('task');
        if (!$Task || !$Task->isValid()) {
            return 'No active task for this host';
        }
        // The credential, before the task type and state checks. The token
        // belongs to the host's active task, and an empty $token is refused.
        $credential = ReportToken::refusal($Host, $token);
        if ('' !== $credential) {
            return self::CREDENTIAL_REASON . $credential;
        }
        // The task that holds the token, which can be another one (#4576).
        $Task = $Host->get('task');
        // A deploy with the firmware first flag reports like a Firmware
        // Update task (#2457, phase 4).
        if (!FirmwareApproval::isFirmwareTask($Task)
            && !in_array(
                (int)$Task->get('typeID'),
                [
                    TaskType::FIRMWARE_INVENTORY,
                    TaskType::DBX_UPDATE,
                ],
                true
            )
        ) {
            return 'The task type does not report firmware';
        }
        if (TaskState::getProgressState() != $Task->get('stateID')) {
            return 'The task has not checked in';
        }
        if (strlen($body) > self::MAX_BODY) {
            return 'The report is too large';
        }
        $parsed = self::parse($body, $parsedOffers);
        if (null === $parsed) {
            return 'The report has no device list';
        }
        $hostID = (int)$Host->get('id');
        foreach ($parsed as &$row) {
            $row['hostID'] = $hostID;
        }
        unset($row);
        if (null !== $parsedOffers) {
            foreach ($parsedOffers as &$offer) {
                $offer['hostID'] = $hostID;
            }
            unset($offer);
        }
        $rows = $parsed;
        $offers = $parsedOffers;
        return '';
    }
    /**
     * Show a stored updatable flag as words.
     *
     * @param mixed $updatable the stored flag
     *
     * @return string
     */
    public static function updatableLabel($updatable)
    {
        return (int)$updatable ? _('Yes') : _('No');
    }
}
