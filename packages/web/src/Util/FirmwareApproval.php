<?php
/**
 * Firmware release approval: which releases the Firmware Update task flashes.
 *
 * PHP version 7.4+
 *
 * @category FirmwareApproval
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGManagerController;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Managers\FirmwareDecisionManager;
use FOG\Net\FirmwareCache;

/**
 * Decides which firmware releases the Firmware Update task may flash
 * (#2457, phase 3).
 *
 * One global setting, FOG_FIRMWARE_APPROVAL, holds the mode:
 *
 *  - off: every offered release, except that an excluded release is skipped.
 *  - required: only an approved release.
 *
 * Any stored value other than `off`, an empty one included, reads as
 * `required`. So a deleted row, or a value written outside both checks,
 * fails closed.
 *
 * A decision is keyed on one device GUID and one release version. A device
 * has one or more GUIDs. For one device and one version, the state is
 * `excluded` when any GUID has an excluded row, `approved` when any has an
 * approved row and none is excluded, and none otherwise.
 *
 * Every caller uses this class: the Firmware page, service/hostinfo.php and
 * FirmwareCache::resolve(). The database reads go through $DB, and the pure
 * rules take plain values, so a test drives the real code.
 *
 * @category FirmwareApproval
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareApproval extends FOGBase
{
    /**
     * The globalSettings key of the mode.
     *
     * @var string
     */
    const SETTING = 'FOG_FIRMWARE_APPROVAL';
    /**
     * Mode: every offered release, except an excluded one.
     *
     * @var string
     */
    const OFF = 'off';
    /**
     * Mode: only an approved release.
     *
     * @var string
     */
    const REQUIRED = 'required';
    /**
     * The two values the setting may hold.
     *
     * @var array
     */
    const MODES = [self::OFF, self::REQUIRED];
    /**
     * Policy of a hardware model: inventory only, nothing is flashed
     * (#2651, ADR 0057). It is stricter than `required`.
     *
     * @var string
     */
    const NONE = 'none';
    /**
     * The values a hardware model's firmware policy may hold. '' means use
     * the global setting.
     *
     * @var array
     */
    const POLICIES = ['', self::OFF, self::REQUIRED, self::NONE];
    /**
     * How strict each level is. The stricter of two levels wins.
     *
     * @var array
     */
    const RANK = [self::OFF => 0, self::REQUIRED => 1, self::NONE => 2];
    /**
     * The decision states.
     *
     * @var string
     */
    const APPROVED = 'approved';
    const EXCLUDED = 'excluded';
    /**
     * The state apply() takes to delete the decision rows of a group.
     *
     * @var string
     */
    const CLEARED = 'cleared';
    /**
     * The task type id of the Firmware Update task. It equals
     * TaskType::FIRMWARE_UPDATE, and a test pins that. The number is here
     * so the hostinfo test harness needs no task type model.
     *
     * @var int
     */
    const FIRMWARE_UPDATE_TASK = 30;
    /**
     * The task type id of the unicast deploy, the only type a person may set
     * the firmware first flag on. A literal for the same reason as above.
     *
     * @var int
     */
    const DEPLOY_TASK = 1;
    /**
     * The task type id of the multicast deploy. Only DEPLOY_SETTING flags it
     * (#3147): a flag from a person waits for the firmware window, and a host
     * that waits would miss its session. A literal, as above.
     *
     * @var int
     */
    const MULTICAST_TASK = 8;
    /**
     * The task type id of Deploy - No Snapins, which only DEPLOY_SETTING
     * flags as well (#3147). A literal, as above.
     *
     * @var int
     */
    const DEPLOY_NO_SNAPINS_TASK = 17;
    /**
     * The task types that can carry the firmware first flag.
     *
     * @var array
     */
    const FIRST_TYPES = [
        self::DEPLOY_TASK,
        self::MULTICAST_TASK,
        self::DEPLOY_NO_SNAPINS_TASK
    ];
    /**
     * Task field firmwareStage: the host of a flagged multicast deploy runs
     * the firmware step and has not joined its session (#3147).
     *
     * @var int
     */
    const STAGE_RUNNING = 1;
    /**
     * Task field firmwareStage: that host has joined its session.
     *
     * @var int
     */
    const STAGE_JOINED = 2;
    /**
     * Task field firmwareStage: the Firmware Update task that FOG made after
     * a deploy (#3147). Nobody waits at its screen.
     *
     * @var int
     */
    const STAGE_AFTER_DEPLOY = 3;
    /**
     * The globalSettings key that puts firmware on every deploy (#3147).
     *
     * @var string
     */
    const DEPLOY_SETTING = 'FOG_FIRMWARE_WITH_DEPLOY';
    /**
     * DEPLOY_SETTING value: update firmware before every deploy.
     *
     * @var string
     */
    const BEFORE = 'before';
    /**
     * DEPLOY_SETTING value: update firmware after every deploy, in a task of
     * its own (FirmwareAfterDeploy).
     *
     * @var string
     */
    const AFTER = 'after';
    /**
     * The values DEPLOY_SETTING may hold.
     *
     * @var array
     */
    const DEPLOY_MODES = [self::OFF, self::BEFORE, self::AFTER];

    /**
     * Whether the setting puts firmware updates before every deploy (#3147).
     *
     * @return bool true only for a stored `before`
     */
    public static function beforeEveryDeploy(): bool
    {
        return self::BEFORE === self::_deployMode();
    }
    /**
     * Whether the setting puts a firmware update after every deploy (#3147).
     *
     * @return bool true only for a stored `after`
     */
    public static function afterEveryDeploy(): bool
    {
        return self::AFTER === self::_deployMode();
    }
    /**
     * The stored DEPLOY_SETTING. A value that is not one of DEPLOY_MODES
     * matches neither question above, so it is off.
     *
     * @return string
     */
    private static function _deployMode(): string
    {
        return strtolower(trim((string)self::getSetting(self::DEPLOY_SETTING)));
    }
    /**
     * Whether the setting may flag a task (#3147): one of FIRST_TYPES whose
     * image is not WIM, because WinPE cannot run the firmware step.
     *
     * @param int $typeID  the task type id
     * @param int $imageID the image the task deploys
     *
     * @return bool
     */
    public static function settingMayFlag(int $typeID, int $imageID): bool
    {
        return in_array($typeID, self::FIRST_TYPES, true)
            && ImagingEngine::WIM !== (new Image($imageID))->get('engine');
    }
    /**
     * The firmware first fields of a new task (#3147).
     *
     * Host::createImagePackage(), Group::createImagePackage() and
     * MulticastSession::createForHosts() ask this for each task row, so every
     * path that creates a deploy follows the setting.
     * The setting leaves out a debug task, as it leaves out Deploy - Debug.
     * The setting skips a WIM image, so it never refuses a deploy. A request
     * for the flag on a WIM image is refused before this, by
     * ImagingEngine::taskRefusal().
     *
     * @param bool $asked   whether the person asked for firmware first
     * @param int  $typeID  the task type id
     * @param int  $imageID the image the task deploys
     * @param bool $debug   whether it is a debug task
     *
     * @return array firmwareFirst and firmwareBySetting, each 0 or 1
     */
    public static function flagsFor(bool $asked, int $typeID, int $imageID, bool $debug = false): array
    {
        $asked = $asked && self::DEPLOY_TASK === $typeID;
        $bySetting = !$asked
            && !$debug
            && self::beforeEveryDeploy()
            && self::settingMayFlag($typeID, $imageID);
        return [
            'firmwareFirst' => (int)($asked || $bySetting),
            'firmwareBySetting' => (int)$bySetting
        ];
    }
    /**
     * Whether a deploy task installs firmware updates first (#2457, phase 4).
     *
     * @param object|null $task the host's task
     *
     * @return bool true for one of FIRST_TYPES with firmwareFirst '1'
     */
    public static function isFirmwareFirst($task): bool
    {
        return $task
            && in_array((int)$task->get('typeID'), self::FIRST_TYPES, true)
            && '1' === (string)$task->get('firmwareFirst');
    }
    /**
     * Whether a task is a Firmware Update that follows a deploy.
     *
     * @param object|null $task the host's task
     *
     * @return bool
     */
    public static function isAfterDeploy($task): bool
    {
        return $task
            && self::FIRMWARE_UPDATE_TASK === (int)$task->get('typeID')
            && self::STAGE_AFTER_DEPLOY === (int)$task->get('firmwareStage');
    }
    /**
     * Whether a task runs firmware updates: a Firmware Update task (ttID 30)
     * or a deploy with the firmware first flag. A dbx Update task
     * (ttID 32) is not one; it keeps its own handling.
     *
     * @param object $task the host's task
     *
     * @return bool
     */
    public static function isFirmwareTask($task): bool
    {
        return self::FIRMWARE_UPDATE_TASK === (int)$task->get('typeID')
            || self::isFirmwareFirst($task);
    }

    /**
     * The mode, from the setting.
     *
     * @return string OFF only for a stored `off`; any other value is REQUIRED
     */
    public static function mode(): string
    {
        $value = strtolower(trim((string)self::getSetting(self::SETTING)));
        return self::OFF === $value ? self::OFF : self::REQUIRED;
    }
    /**
     * The effective mode of a host: the stricter of the global mode and the
     * firmware policy of its hardware model (#2651, ADR 0057).
     *
     * A model policy only tightens. '' means use the global mode. Any other
     * value that is not a policy reads as required, so a bad value fails
     * closed. A stored policy looser than the global mode has no effect.
     * The result is computed here, on each call, and never stored.
     *
     * @param string $global the mode() value
     * @param string $policy the stored hwmFirmwarePolicy
     *
     * @return string OFF, REQUIRED or NONE
     */
    public static function effectiveMode(string $global, string $policy): string
    {
        $global = isset(self::RANK[$global]) ? $global : self::REQUIRED;
        if ('' === $policy) {
            return $global;
        }
        if (!isset(self::RANK[$policy])) {
            $policy = self::REQUIRED;
        }
        return self::RANK[$policy] > self::RANK[$global] ? $policy : $global;
    }
    /**
     * The words for a stored firmware policy (#2651, ADR 0057).
     *
     * One map for the model form, its help text, the model list, the Host
     * devices column and the host Firmware tab.
     *
     * @return array policy => label
     */
    public static function policyLabels(): array
    {
        return [
            '' => _('Use the global setting'),
            self::OFF => _('Flash any offered release'),
            self::REQUIRED => _('Flash approved releases only'),
            self::NONE => _('No firmware updates (inventory only)')
        ];
    }
    /**
     * Whether a model policy tightened the rule.
     *
     * True only when the effective mode is strictly stricter than the
     * global mode, so a policy that the global mode already covers is not
     * the source of the rule.
     *
     * @param string $global the mode() value
     * @param string $policy the stored hwmFirmwarePolicy
     *
     * @return bool
     */
    public static function policyFromModel(string $global, string $policy): bool
    {
        $global = isset(self::RANK[$global]) ? $global : self::REQUIRED;
        return self::RANK[self::effectiveMode($global, $policy)]
            > self::RANK[self::effectiveMode($global, '')];
    }
    /**
     * The firmware policy line of the host Firmware tab.
     *
     * The label is the one of the EFFECTIVE mode. The line names the model
     * only when its policy tightened the rule (policyFromModel()).
     *
     * @param string $global    the mode() value
     * @param string $policy    the stored hwmFirmwarePolicy of the model
     * @param string $modelName the name of the model, '' for no model
     *
     * @return string
     */
    public static function policyLine(
        string $global,
        string $policy,
        string $modelName
    ): string {
        $label = self::policyLabels()[self::effectiveMode($global, $policy)];
        if ('' !== $modelName && self::policyFromModel($global, $policy)) {
            return sprintf(
                _('Firmware policy: %1$s (from model %2$s)'),
                $label,
                $modelName
            );
        }
        return sprintf(_('Firmware policy: %1$s (global setting)'), $label);
    }
    /**
     * A date as SMBIOS writes it, MM/DD/YYYY. Both PHP and SQL match it.
     *
     * @var string
     */
    private const SMBIOS_DATE = '^(0[1-9]|1[0-2])/(0[1-9]|[12][0-9]|3[01])/[0-9]{4}$';
    /**
     * The BIOS line of the host Firmware tab (#4478).
     *
     * The version that fwupd reports can be a raw number. This line has the
     * values of the inventory, which a person can compare with the website of
     * the manufacturer. The caller escapes it.
     *
     * @param string $vendor  the stored iBiosvendor
     * @param string $version the stored iBiosversion
     * @param string $date    the stored iBiosdate
     *
     * @return string
     */
    public static function biosLine(
        string $vendor,
        string $version,
        string $date
    ): string {
        $date = trim($date);
        // The same text as biosDate in _biosSelect().
        if (preg_match('~' . self::SMBIOS_DATE . '~D', $date)) {
            $date = substr($date, 6, 4) . '-' . substr($date, 0, 2) . '-' . substr($date, 3, 2);
        }
        $parts = array_filter([trim($vendor), trim($version), $date], static function (string $part): bool {
            return '' !== $part;
        });
        if ([] === $parts) {
            return _('BIOS in the inventory: none yet. Run the Hardware Inventory task.');
        }
        return sprintf(_('BIOS in the inventory: %s'), implode(', ', $parts));
    }
    /**
     * The effective mode of one host, read now.
     *
     * One SELECT joins the host to its model. No host and no model give the
     * global mode. Any read error gives REQUIRED. The manual flag of the
     * host is not read: a machine that reports the strings of a model gets
     * the model's policy, and the policy cannot loosen the global mode.
     *
     * @param int $hostID the host id
     *
     * @return string OFF, REQUIRED or NONE
     */
    public static function modeForHost(int $hostID): string
    {
        return self::_modeForHost($hostID, false);
    }

    /**
     * Temporary writes require an existing host and a readable model policy.
     * The registered task keeps its existing required-on-read-error behavior.
     */
    private static function _modeForHost(int $hostID, bool $maintenance): string
    {
        $fallback = $maintenance ? self::NONE : self::REQUIRED;
        try {
            $global = $maintenance ? self::REQUIRED : self::mode();
            $rows = self::$DB->query(
                'SELECT `hardwareModels`.`hwmFirmwarePolicy` FROM `hosts` '
                . 'LEFT JOIN `hardwareModels` ON `hardwareModels`.`hwmID` = '
                . '`hosts`.`hostHardwareModelID` WHERE `hosts`.`hostID` = :id',
                [],
                [':id' => $hostID]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            // The query swallows a failure unless told to throw, and then
            // get() has no rows array. That is a read error: fail closed.
            if (!is_array($rows) || ($maintenance && !is_array($rows[0] ?? null))) {
                return $fallback;
            }
            $policy = '';
            if (is_array($rows[0] ?? null)) {
                $policy = (string)($rows[0]['hwmFirmwarePolicy'] ?? '');
            }
            return self::effectiveMode($global, $policy);
        } catch (\Throwable $e) {
            return $fallback;
        }
    }
    /**
     * Whether the mode is required.
     *
     * @return bool
     */
    public static function isRequired(): bool
    {
        return self::REQUIRED === self::mode();
    }
    /**
     * Whether a value is one the setting may store.
     *
     * @param mixed $value the value
     *
     * @return bool
     */
    public static function isValidMode($value): bool
    {
        return is_string($value) && in_array($value, self::MODES, true);
    }
    /**
     * The GUIDs of a device, from the newline-joined column.
     *
     * @param string $guids the hfGuids or foGuids value
     *
     * @return array lowercase, no empty entry, no repeat
     */
    public static function guidList(string $guids): array
    {
        $out = [];
        foreach (preg_split('/\R/', $guids) ?: [] as $guid) {
            $guid = strtolower(trim($guid));
            if ('' !== $guid) {
                $out[$guid] = $guid;
            }
        }
        return array_values($out);
    }
    /**
     * The state of one release of one device.
     *
     * @param array  $guids     the GUIDs of the device
     * @param string $version   the release version
     * @param array  $decisions rows with guid, version and state
     *
     * @return string|null EXCLUDED, APPROVED or null for no decision
     */
    public static function stateFor(
        array $guids,
        string $version,
        array $decisions
    ): ?string {
        $guids = array_map('strtolower', array_map('strval', $guids));
        $approved = false;
        foreach ($decisions as $row) {
            if ((string)$row['version'] !== $version
                || !in_array(strtolower((string)$row['guid']), $guids, true)
            ) {
                continue;
            }
            if (self::EXCLUDED === $row['state']) {
                return self::EXCLUDED;
            }
            if (self::APPROVED === $row['state']) {
                $approved = true;
            }
        }
        return $approved ? self::APPROVED : null;
    }
    /**
     * Whether the mode lets a CAB through, given the states of the decision
     * rows that name it.
     *
     * @param string $mode   OFF, REQUIRED or NONE
     * @param array  $states the state of each decision row for the CAB
     *
     * @return bool
     */
    public static function cabAllowed(string $mode, array $states): bool
    {
        // An exclusion applies at every level and is never relaxed. NONE
        // flashes nothing, whatever the rows say.
        if (self::NONE === $mode || in_array(self::EXCLUDED, $states, true)) {
            return false;
        }
        if (self::OFF === $mode) {
            return true;
        }
        return in_array(self::APPROVED, $states, true);
    }
    /**
     * Whether a CAB request is refused for the host's Firmware Update task.
     *
     * Reads only firmwareDecision. A row matches when its CAB name and its
     * SHA-256 both equal the request exactly. The comparison is done in PHP,
     * because the column collation ignores case.
     *
     * @param string $cab    the CAB name
     * @param string $sha256 the SHA-256
     * @param string $mode   the host's modeForHost() value
     *
     * @return bool
     */
    public static function cabRefused(
        string $cab,
        string $sha256,
        string $mode
    ): bool {
        $rows = self::$DB->query(
            'SELECT `fdCab`, `fdSha256`, `fdState` FROM `firmwareDecision` '
            . 'WHERE `fdSha256` = :sha',
            [],
            [':sha' => $sha256]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $states = [];
        foreach ((array)$rows as $row) {
            if (is_array($row)
                && (string)$row['fdCab'] === $cab
                && (string)$row['fdSha256'] === $sha256
            ) {
                $states[] = (string)$row['fdState'];
            }
        }
        return !self::cabAllowed($mode, $states);
    }

    /**
     * Checks local policy for a candidate of an already authorized attempt.
     * The caller supplies the complete GUID set bound to that candidate.
     * Reevaluate this before delivery and again before granting a write.
     *
     * @param int      $hostID  the temporary host for the attempt
     * @param string[] $guids   all device GUIDs bound to the candidate
     * @param string   $version the exact release version
     * @param string   $cab     the exact CAB name
     * @param string   $sha256  the expected CAB digest
     * @param bool     $lock    keep the evaluated decisions stable for a write grant
     *
     * @return bool whether the candidate has current local approval
     */
    public static function maintenanceReleaseApproved(
        int $hostID,
        array $guids,
        string $version,
        string $cab,
        string $sha256,
        bool $lock = false
    ): bool {
        if ($hostID < 1 || [] === $guids || '' === $version || strlen($version) > 128
            || !FirmwareCache::validCab($cab, $sha256)
            || self::NONE === self::_modeForHost($hostID, true)
        ) {
            return false;
        }
        $guids = array_map('strtolower', $guids);
        $params = [':version' => $version, ':sha' => $sha256];
        $placeholders = [];
        foreach ($guids as $guid) {
            $placeholder = ':guid' . count($placeholders);
            $placeholders[] = $placeholder;
            $params[$placeholder] = $guid;
        }
        $guidParams = implode(', ', $placeholders);
        try {
            $rows = self::$DB->query(
                'SELECT `fdGuid`, `fdVersion`, `fdCab`, `fdSha256`, `fdState` '
                . 'FROM `firmwareDecision` WHERE (`fdVersion` = :version AND `fdGuid` IN (' . $guidParams . ')) '
                . 'OR `fdSha256` = :sha' . ($lock ? ' FOR UPDATE' : ''),
                [],
                $params
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_array($rows)) {
            return false;
        }
        $states = [];
        foreach ($rows as $row) {
            $sameRelease = $row['fdVersion'] === $version
                && in_array(strtolower((string)$row['fdGuid']), $guids, true);
            $sameCab = $row['fdCab'] === $cab && $row['fdSha256'] === $sha256;
            $state = $row['fdState'];
            // Keep the native CAB exclusion as well as a device-release
            // exclusion whose row may have no package facts.
            if (self::EXCLUDED === $state && ($sameRelease || $sameCab)) {
                return false;
            }
            if ($sameRelease && $sameCab) {
                $states[] = $state;
            }
        }
        return self::cabAllowed(self::REQUIRED, $states);
    }
    /**
     * Every decision, as the rows stateFor() reads.
     *
     * @return array rows with guid, version and state
     */
    public static function decisionRows(): array
    {
        $rows = self::$DB->query(
            'SELECT `fdGuid`, `fdVersion`, `fdState` FROM `firmwareDecision`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $out = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'guid' => strtolower((string)$row['fdGuid']),
                'version' => (string)$row['fdVersion'],
                'state' => (string)$row['fdState']
            ];
        }
        return $out;
    }
    /**
     * Every offer row, as the rows groups() reads.
     *
     * The Firmware page passes the host site limit, so a site-limited user
     * sees only the releases offered to hosts in their sites, and counts
     * only those hosts. apply() passes none: a decision covers the release
     * for the whole server, whatever the site of the person who made it.
     *
     * @param string|null $scope a WHERE fragment on `firmwareOffer`.`foHostID`
     *                           from Authorization::scopedObjectWhere(), or
     *                           null for no limit
     *
     * @return array
     */
    public static function offerRows(?string $scope = null): array
    {
        $rows = self::$DB->query(
            'SELECT `foHostID`, `foGuids`, `foName`, `foVendor`, `foPlugin`, '
            . '`foVersion`, `foCab`, `foSha256` FROM `firmwareOffer`'
            . (null === $scope ? '' : ' WHERE (' . $scope . ')')
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $out = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'hostID' => (int)$row['foHostID'],
                'guids' => (string)$row['foGuids'],
                'name' => (string)$row['foName'],
                'vendor' => (string)$row['foVendor'],
                'plugin' => (string)$row['foPlugin'],
                'version' => (string)$row['foVersion'],
                'cab' => (string)$row['foCab'],
                'sha256' => (string)$row['foSha256']
            ];
        }
        return $out;
    }
    /**
     * The offer rows of a reported device, for a JOIN on `hostFirmware`.
     *
     * @var string
     */
    private const OFFER_JOIN =
        '`firmwareOffer` ON `firmwareOffer`.`foHostID` = '
        . '`hostFirmware`.`hfHostID` AND `firmwareOffer`.`foDeviceID` = '
        . '`hostFirmware`.`hfDeviceID`';
    private const HOST_DEVICE_FROM =
        ' FROM `hostFirmware` '
        . 'LEFT JOIN `hosts` ON `hosts`.`hostID` = '
        . '`hostFirmware`.`hfHostID` '
        . 'LEFT JOIN `hardwareModels` ON `hardwareModels`.`hwmID` = '
        . '`hosts`.`hostHardwareModelID` '
        . 'LEFT JOIN `inventory` ON `inventory`.`iHostID` = '
        . '`hostFirmware`.`hfHostID` '
        . 'LEFT JOIN ' . self::OFFER_JOIN;

    /**
     * The Reported column of both grids. Its type makes it a date, shown in
     * the time zone and the format of the viewer.
     *
     * @var array
     */
    private const REPORTED_COLUMN = [
        'db' => 'date',
        'dt' => 'date',
        'typeFrom' => ['hostFirmware', 'hfDate']
    ];

    /**
     * The Firmware page's Host devices rows: one per reported device and
     * offered release.
     *
     * A device with no offer row gives one row with an empty offered version.
     * A device with N offered releases gives N rows, each with its own
     * decision (FOS reports every upgrade release). The offer is matched on
     * the host and the device ID. A host with no inventory row still lists,
     * with a blank manufacturer and model.
     *
     * @param string|null $scope a WHERE fragment on
     *                           `hostFirmware`.`hfHostID` from
     *                           Authorization::scopedObjectWhere(), or null
     *                           for no limit
     *
     * @return array rows: hostID, host, manufacturer, model, hardwareModel,
     *               device, vendor, installed, offered, decision, date,
     *               policy (the label of the effective mode of the host)
     */
    public static function hostDeviceRows(?string $scope = null): array
    {
        $rows = self::$DB->query(
            'SELECT `hostFirmware`.`hfHostID`, `hosts`.`hostName`, '
            . '`inventory`.`iSysman`, `inventory`.`iSysproduct`, '
            . '`' . Host::ASSET_COLUMNS['hardwareModel'] . '`, '
            . '`hardwareModels`.`hwmFirmwarePolicy`, '
            . '`hostFirmware`.`hfDeviceID`, `hostFirmware`.`hfName`, `hostFirmware`.`hfVendor`, '
            . '`hostFirmware`.`hfVersion`, `hostFirmware`.`hfDate`, '
            . '`firmwareOffer`.`foGuids`, `firmwareOffer`.`foVersion` '
            . self::HOST_DEVICE_FROM
            . (null === $scope ? '' : ' WHERE (' . $scope . ')')
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $decisions = self::decisionRows();
        // The global mode, read once for every row.
        $global = self::mode();
        $labels = self::policyLabels();
        $out = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $offered = (string)($row['foVersion'] ?? '');
            $manufacturer = trim((string)($row['iSysman'] ?? ''));
            $model = trim((string)($row['iSysproduct'] ?? ''));
            $out[] = [
                'hostID' => (int)$row['hfHostID'],
                'host' => (string)($row['hostName'] ?? ''),
                'manufacturer' => '' === $manufacturer ?
                    _('(blank)') : $manufacturer,
                'model' => '' === $model ? _('(blank)') : $model,
                // The hardware model of the host (#2651), blank for a host
                // with none.
                'hardwareModel' => (string)($row[Host::ASSET_COLUMNS['hardwareModel']] ?? ''),
                'device' => (string)$row['hfName'],
                'deviceID' => (string)($row['hfDeviceID'] ?? ''),
                'vendor' => (string)$row['hfVendor'],
                'installed' => (string)$row['hfVersion'],
                'offered' => $offered,
                // No offer, no decision: stateFor() judges a release.
                'decision' => '' === $offered ?
                    '' :
                    (string)self::stateFor(
                        self::guidList((string)($row['foGuids'] ?? '')),
                        $offered,
                        $decisions
                    ),
                'date' => (string)($row['hfDate'] ?? ''),
                // The effective mode of the host (#2651): the stricter of
                // the global mode and the policy of its model.
                // Shown as its label.
                'policy' => $labels[self::effectiveMode(
                    $global,
                    (string)($row['hwmFirmwarePolicy'] ?? '')
                )]
            ];
        }
        return FirmwareDiscovery::decorate($out);
    }
    /**
     * The Host devices grid, with filtering and ordering before pagination.
     *
     * A `hostID` in the request keeps the devices of that one host, inside
     * the site limit. One that is not digits only gives no row.
     *
     * @return array DataTables response
     */
    public static function hostDeviceGrid(?string $scope, array $request): array
    {
        $columns = self::_gridColumns([
            'id', 'hostID', 'host', 'manufacturer', 'model',
            'hardwareModel', 'device', 'deviceID', 'vendor', 'installed', 'offered',
            'decision',
        ]);
        $columns[] = self::REPORTED_COLUMN;
        $columns[] = ['db' => 'policy', 'dt' => 'policy'];
        $assetSelect = self::_assetSelect($request, $columns);

        // FOS records newline-separated GUIDs. Match a whole GUID and the
        // exact version. As in stateFor(), an exclusion takes precedence.
        $guids = 'LOWER(REPLACE(REPLACE(REPLACE(REPLACE(`foGuids`,'
            . ' CONCAT(CHAR(13), CHAR(10)), CHAR(10)), CHAR(13), CHAR(10)), CHAR(9), '
            . "''), ' ', ''))";
        $matchingDecision = "FROM `firmwareDecision` WHERE BINARY `fdVersion` = BINARY `foVersion`"
            . " AND LOCATE(CONCAT(CHAR(10), LOWER(`fdGuid`), CHAR(10)),"
            . " CONCAT(CHAR(10), $guids, CHAR(10))) > 0";
        $decision = "CASE WHEN COALESCE(`foVersion`, '') = '' THEN ''"
            . " WHEN EXISTS (SELECT 1 $matchingDecision AND `fdState` = 'excluded') THEN 'excluded'"
            . " WHEN EXISTS (SELECT 1 $matchingDecision AND `fdState` = 'approved') THEN 'approved'"
            . " ELSE '' END";

        $where = null === $scope ? [] : ['(' . str_replace('%', '%%', $scope) . ')'];
        $oneHost = array_key_exists('hostID', $request);
        if ($oneHost) {
            $hostID = $request['hostID'];
            $where[] = is_scalar($hostID) && preg_match('/\A[0-9]+\z/', (string)$hostID)
                ? '`hostFirmware`.`hfHostID` = ' . (int)$hostID
                : '1 = 0';
        }

        // Keep the scope inside the derived table so it restricts both counts
        // as well as the data. The row id breaks ties between offered releases.
        $from = "(SELECT CONCAT(`hfID`, ':', COALESCE(`foID`, 0)) AS `id`, "
            . '`hfHostID` AS `hostID`, ' . self::_hostSelect() . ', '
            . "`hfDeviceID` AS `deviceID`, `hfName` AS `device`, `hfVendor` AS `vendor`, `hfVersion` AS `installed`, "
            . "COALESCE(`foVersion`, '') AS `offered`, $decision AS `decision`, "
            . "`hfDate` AS `date`$assetSelect"
            . self::HOST_DEVICE_FROM
            . ([] === $where ? '' : ' WHERE ' . implode(' AND ', $where))
            . ') AS `%s`';

        $data = FOGManagerController::complex(
            $request,
            'firmwareDevices',
            'id',
            $columns,
            "SELECT `%s` FROM $from %s %s %s",
            "SELECT COUNT(`%s`) FROM $from %s",
            "SELECT COUNT(`%s`) FROM $from",
            ($request['offeredOnly'] ?? '') === 'true' ? "`offered` <> ''" : null,
            null,
            $oneHost ? 'device' : 'host'
        );
        $data['data'] = FirmwareDiscovery::decorate($data['data']);
        return $data;
    }
    /**
     * The By host grid: one row for each host, with its device counts.
     *
     * It starts at `hosts`, so a host that never reported firmware lists. A
     * pending host lists only when it has reported. `updates` counts the
     * devices with an offered release, so two releases for one device count
     * once.
     *
     * Device, vendor, installed and offered hold no value: they let the
     * search box and the Filter button find a host by one of its devices.
     *
     * @param string|null $scope   a WHERE fragment on `hosts`.`hostID` from
     *                             RouteQuery::_requestScopeWhere(), or null
     *                             for no limit
     * @param array       $request the DataTables request
     *
     * @return array DataTables response
     */
    public static function hostGrid(?string $scope, array $request): array
    {
        $columns = self::_gridColumns([
            'id', 'host', 'manufacturer', 'model', 'hardwareModel',
            'biosVendor', 'biosVersion', 'biosDate', 'policy',
        ]);
        $columns[] = ['db' => 'id', 'dt' => 'hostID'];
        foreach (['devices', 'updates'] as $key) {
            $columns[] = [
                'db' => $key,
                'dt' => $key,
                'typeFrom' => ['hosts', 'hostID'],
                // The grid shows updatesText in this column: two texts for 0.
                'nogroup' => 'updates' === $key,
                'formatter' => static function ($count) {
                    return (int)$count;
                }
            ];
        }
        $columns[] = [
            'db' => 'updates',
            'dt' => 'updatesText',
            'nosearch' => true,
            'nogroup' => true,
            'formatter' => static function ($updates, $row) {
                return self::_updatesText((int)$row['devices'], (int)$updates);
            }
        ];
        $columns[] = self::REPORTED_COLUMN;
        // An offer with no version is not an offered release.
        $offers = self::OFFER_JOIN . " AND `foVersion` <> ''";
        $reported = '`id` IN (SELECT `hfHostID` FROM `hostFirmware` WHERE (%s))';
        foreach (['device' => 'hfName', 'vendor' => 'hfVendor', 'installed' => 'hfVersion'] as $key => $column) {
            $columns[] = ['dt' => $key, 'sqlfilter' => [
                'table' => 'hostFirmware',
                'column' => $column,
                'match' => $reported
            ]];
        }
        $columns[] = ['dt' => 'offered', 'sqlfilter' => [
            'table' => 'firmwareOffer',
            'column' => 'foVersion',
            'match' => '`id` IN (SELECT `hfHostID` FROM `hostFirmware` INNER JOIN '
                . $offers . ' WHERE (%s))'
        ]];
        $assetSelect = self::_assetSelect($request, $columns);

        // The scope is inside the derived table, as in hostDeviceGrid().
        $from = '(SELECT `hosts`.`hostID` AS `id`, ' . self::_hostSelect() . ', '
            . self::_biosSelect() . ', '
            . 'COALESCE(`reported`.`devices`, 0) AS `devices`, '
            . 'COALESCE(`reported`.`updates`, 0) AS `updates`, '
            . "`reported`.`date` AS `date`$assetSelect FROM `hosts`"
            . Host::ASSET_JOINS
            . ' LEFT JOIN (SELECT `hfHostID`, COUNT(DISTINCT `hfID`) AS `devices`, '
            . 'COUNT(DISTINCT CASE WHEN `foID` IS NOT NULL THEN `hfID` END) AS `updates`, '
            . 'MAX(`hfDate`) AS `date` FROM `hostFirmware` LEFT JOIN ' . $offers
            . ' GROUP BY `hfHostID`) AS `reported` ON `reported`.`hfHostID` = `hosts`.`hostID`'
            . ' WHERE (`hosts`.`hostPending` <> 1 OR `reported`.`hfHostID` IS NOT NULL)'
            . (null === $scope ? '' : ' AND (' . str_replace('%', '%%', $scope) . ')')
            . ') AS `%s`';

        $data = FOGManagerController::complex(
            $request,
            'firmwareHosts',
            'id',
            $columns,
            "SELECT `%s` FROM $from %s %s %s",
            "SELECT COUNT(`%s`) FROM $from %s",
            "SELECT COUNT(`%s`) FROM $from",
            ($request['offeredOnly'] ?? '') === 'true' ? '`updates` > 0' : null,
            null,
            'host'
        );
        $unreported = [];
        foreach ($data['data'] as $row) {
            if ((int)$row['devices'] === 0) {
                $unreported[] = ['hostID' => $row['hostID'], 'deviceID' => ''];
            }
        }
        $status = array_column(FirmwareDiscovery::decorate($unreported), 'status', 'hostID');
        foreach ($data['data'] as &$row) {
            $label = $status[$row['hostID']] ?? '';
            if ($label !== '' && $label !== _('Discovery unknown')) {
                $row['updatesText'] = $label;
            }
        }
        return $data;
    }
    /**
     * The text of the Updates cell of one host.
     *
     * It never says that a host is up to date: no offer can also mean that
     * the update list was not read.
     *
     * @param int $devices how many devices the host reported
     * @param int $updates how many of them have an offered release
     *
     * @return string
     */
    private static function _updatesText(int $devices, int $updates): string
    {
        if ($devices < 1) {
            return _('No firmware report');
        }
        if ($updates < 1) {
            return _('No update offered');
        }
        return sprintf(
            ngettext('%d update offered', '%d updates offered', $updates),
            $updates
        );
    }
    /**
     * Grid columns whose output key is also their SQL alias.
     *
     * @param array $keys the keys
     *
     * @return array
     */
    private static function _gridColumns(array $keys): array
    {
        return array_map(static function ($key) {
            return ['db' => $key, 'dt' => $key];
        }, $keys);
    }
    /**
     * Adds the asset columns the request uses to a grid.
     *
     * The hardware model is not one of them: both grids always show it.
     *
     * @param array $request the DataTables request
     * @param array $columns the grid columns, added to in place
     *
     * @return string the SELECT items, each with a leading comma
     */
    private static function _assetSelect(array $request, array &$columns): string
    {
        $select = '';
        foreach (Host::assetGridColumns($request) as $column) {
            if ($column['dt'] === 'hardwareModel') {
                continue;
            }
            $select .= ", `{$column['db']}` AS `{$column['dt']}`";
            $columns[] = ['db' => $column['dt'], 'dt' => $column['dt']];
        }
        return $select;
    }
    /**
     * The SELECT items that describe the host, the same in both grids: host,
     * manufacturer, model, hardwareModel and policy.
     *
     * @return string
     */
    private static function _hostSelect(): string
    {
        $globalPolicy = self::mode();
        $policy = 'CASE `hwmFirmwarePolicy`';
        $labels = self::policyLabels();
        foreach (array_keys($labels) as $mode) {
            $effective = self::effectiveMode($globalPolicy, $mode);
            $hex = bin2hex($labels[$effective]);
            $policy .= " WHEN '$mode' THEN CONVERT(X'$hex' USING utf8mb4)";
        }
        $defaultPolicy = bin2hex($labels[$globalPolicy]);
        $policy .= " ELSE CONVERT(X'$defaultPolicy' USING utf8mb4) END";
        $blank = bin2hex(_('(blank)'));
        $hardwareModel = Host::ASSET_COLUMNS['hardwareModel'];

        return "COALESCE(`hostName`, '') AS `host`, "
            . "COALESCE(NULLIF(TRIM(`iSysman`), ''), CONVERT(X'$blank' USING utf8mb4)) AS `manufacturer`, "
            . "COALESCE(NULLIF(TRIM(`iSysproduct`), ''), CONVERT(X'$blank' USING utf8mb4)) AS `model`, "
            . "COALESCE(`$hardwareModel`, '') AS `hardwareModel`, $policy AS `policy`";
    }
    /**
     * The SELECT items for the BIOS of the host, from its inventory (#4478).
     *
     * A date as SMBIOS writes it reads as YYYY-MM-DD, so the text sorts by
     * time. Any other text stays. No percent sign: the query is a template.
     *
     * @return string
     */
    private static function _biosSelect(): string
    {
        $date = "TRIM(COALESCE(`iBiosdate`, ''))";
        return "TRIM(COALESCE(`iBiosvendor`, '')) AS `biosVendor`, "
            . "TRIM(COALESCE(`iBiosversion`, '')) AS `biosVersion`, "
            . "CASE WHEN $date REGEXP '" . self::SMBIOS_DATE . "' THEN "
            . "CONCAT(SUBSTRING($date, 7, 4), '-', SUBSTRING($date, 1, 2), '-', SUBSTRING($date, 4, 2)) "
            . "ELSE $date END AS `biosDate`";
    }

    /**
     * Every decision with its release facts, as the rows groups() reads.
     *
     * @return array
     */
    public static function fullDecisionRows(): array
    {
        $rows = self::$DB->query(
            'SELECT `fdGuid`, `fdVersion`, `fdCab`, `fdSha256`, `fdName`, '
            . '`fdVendor`, `fdPlugin`, `fdState`, `fdUser`, `fdDate` '
            . 'FROM `firmwareDecision`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $out = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'guid' => strtolower((string)$row['fdGuid']),
                'version' => (string)$row['fdVersion'],
                'cab' => (string)$row['fdCab'],
                'sha256' => (string)$row['fdSha256'],
                'name' => (string)$row['fdName'],
                'vendor' => (string)$row['fdVendor'],
                'plugin' => (string)$row['fdPlugin'],
                'state' => (string)$row['fdState'],
                'user' => (string)$row['fdUser'],
                'date' => (string)$row['fdDate']
            ];
        }
        return $out;
    }
    /**
     * The hostinfo.php fields for a task.
     *
     * Both are empty unless the task is a Firmware Update task or a deploy
     * with the firmware first flag. fwdecisions is
     * the base64 of a compact JSON array, one object per decision row, so the
     * value is one shell-safe token through escapeshellarg().
     *
     * @param object|null $Task the host's task
     *
     * @return array fwapproval and fwdecisions
     */
    public static function hostinfoFields($Task, bool $maintenance = false): array
    {
        if (!$Task || !self::isFirmwareTask($Task)) {
            return ['fwapproval' => '', 'fwdecisions' => ''];
        }
        // The mode of this host: the stricter of the global mode and the
        // policy of its hardware model, read now (ADR 0057). `none` is sent
        // as `required` with no decision rows, so an older FOS approves
        // nothing; the CAB gate in FirmwareCache::resolve() is the backstop.
        $mode = self::_modeForHost((int)$Task->get('hostID'), $maintenance);
        $list = [];
        if (self::NONE !== $mode) {
            foreach (self::decisionRows() as $row) {
                $list[] = [
                    'guid' => $row['guid'],
                    'version' => $row['version'],
                    'state' => $row['state']
                ];
            }
        }
        return [
            'fwapproval' => self::NONE === $mode ? self::REQUIRED : $mode,
            'fwdecisions' => base64_encode(
                (string)json_encode($list, JSON_UNESCAPED_SLASHES)
            )
        ];
    }
    /**
     * The release groups the Firmware page lists for one user.
     *
     * groups() over the offer rows inside the host site limit, without a
     * decided release that is offered only to hosts outside that limit. A
     * release offered to a temporary firmware host (#3146) of the user's sites
     * is in the list too, or nobody could approve it. That host is not counted.
     *
     * @param ?string $scope RouteQuery::_requestScopeWhere() on
     *                       foHostID, or null for no limit
     *
     * @return array rows as groups() returns them
     */
    public static function scopedGroups(?string $scope): array
    {
        /** @var \FOG\Items\User|null $user */
        $user = self::$FOGUser;
        $userID = $user ? (int)$user->get('id') : 0;
        // The host list does not limit an administrator to their sites.
        $ownTemporary = self::_temporaryOffers(
            Authorization::can('*', $userID) ? null : Host::maintenanceSites($userID)
        );
        $groups = self::groups(
            array_merge(self::offerRows($scope), $ownTemporary),
            self::fullDecisionRows()
        );
        if (null === $scope) {
            return $groups;
        }
        $own = array_flip(array_column(self::groups($ownTemporary, []), 'key'));
        $temporary = array_flip(array_column(self::groups(self::_temporaryOffers(null), []), 'key'));
        // Decisions are server-wide, so a decided release offered only to
        // hosts outside the user's sites would still list, with Hosts 0 and
        // the other site's approver and date. Drop it. A decided release that
        // no regular host is offered anywhere stays: it belongs to no site.
        // An offer to another site's temporary host must not take it out of
        // the list, so that offer hides only the approver and the date.
        $offeredAnywhere = array_flip(
            array_column(
                self::groups(self::offerRows(Host::regularHostWhere('`firmwareOffer`.`foHostID`')), []),
                'key'
            )
        );
        $listed = [];
        foreach ($groups as $group) {
            $key = $group['key'];
            if ($group['hosts'] < 1 && !isset($own[$key])) {
                if (isset($offeredAnywhere[$key])) {
                    continue;
                }
                if (isset($temporary[$key])) {
                    $group['user'] = $group['date'] = '';
                }
            }
            $listed[] = $group;
        }
        return $listed;
    }
    /**
     * The offer rows of temporary firmware hosts, marked so that groups()
     * does not count the hosts.
     *
     * @param int[]|null $sites the sites of the hosts, or null for all
     *
     * @return array
     */
    private static function _temporaryOffers(?array $sites): array
    {
        $where = Host::maintenanceHostWhere('`firmwareOffer`.`foHostID`', $sites);
        return null === $where ? [] : array_map(static function (array $row): array {
            return ['hostID' => 0] + $row;
        }, self::offerRows($where));
    }
    /**
     * Group offers and decisions into the rows the Firmware page lists.
     *
     * The union of two sets: each distinct (GUIDs, version) in the offer
     * rows, and each decision group with no offer row left. A group is one
     * device and one version: for a decision, the GUIDs that share a
     * (user, date, version, CAB, SHA-256) are the GUIDs of one approval.
     * Offer rows of a uefi_dbx device are left out.
     *
     * @param array $offers    offer rows: guids, name, vendor, plugin,
     *                         version, cab, sha256, hostID (0 is a
     *                         temporary host, which is not counted)
     * @param array $decisions decision rows: guid, version, state, cab,
     *                         sha256, name, vendor, plugin, user, date
     *
     * @return array rows: key, guids, name, vendor, plugin, version, cab,
     *               sha256, hosts, state, user, date
     */
    public static function groups(array $offers, array $decisions): array
    {
        $groups = [];
        foreach ($offers as $offer) {
            if ('uefi_dbx' === (string)$offer['plugin']) {
                continue;
            }
            $guids = self::guidList((string)$offer['guids']);
            sort($guids);
            $key = self::groupKey($guids, (string)$offer['version']);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'guids' => $guids,
                    'name' => (string)$offer['name'],
                    'vendor' => (string)$offer['vendor'],
                    'plugin' => (string)$offer['plugin'],
                    'version' => (string)$offer['version'],
                    'cab' => (string)$offer['cab'],
                    'sha256' => (string)$offer['sha256'],
                    'hostIDs' => []
                ];
            }
            // 0 is a temporary firmware host, which is not counted.
            if ((int)$offer['hostID'] > 0) {
                $groups[$key]['hostIDs'][(int)$offer['hostID']] = true;
            }
        }
        // The decision rows of one approval share a version and the stored
        // release facts, and they are written together, so they share a date.
        $decided = [];
        foreach ($decisions as $row) {
            $id = implode(
                "\n",
                [
                    $row['version'],
                    $row['cab'],
                    $row['sha256'],
                    $row['date'],
                    $row['user'],
                    $row['state']
                ]
            );
            $decided[$id]['guids'][] = strtolower((string)$row['guid']);
            $decided[$id]['row'] = $row;
        }
        $out = [];
        foreach ($decided as $set) {
            $guids = array_values(array_unique($set['guids']));
            sort($guids);
            $row = $set['row'];
            $key = self::groupKey($guids, (string)$row['version']);
            if (isset($groups[$key])) {
                $groups[$key]['state'] = $row['state'];
                $groups[$key]['user'] = (string)$row['user'];
                $groups[$key]['date'] = (string)$row['date'];
                continue;
            }
            $out[$key . '|' . $row['state']] = [
                'key' => $key,
                'guids' => $guids,
                'name' => (string)$row['name'],
                'vendor' => (string)$row['vendor'],
                'plugin' => (string)$row['plugin'],
                'version' => (string)$row['version'],
                'cab' => (string)$row['cab'],
                'sha256' => (string)$row['sha256'],
                'hosts' => 0,
                'state' => (string)$row['state'],
                'user' => (string)$row['user'],
                'date' => (string)$row['date']
            ];
        }
        foreach ($groups as $key => $group) {
            $group['hosts'] = count($group['hostIDs']);
            unset($group['hostIDs']);
            $group += ['state' => '', 'user' => '', 'date' => ''];
            $out[$key] = $group;
        }
        ksort($out);
        return array_values($out);
    }
    /**
     * Approve, exclude or clear the groups the keys name.
     *
     * The caller (the Firmware page) holds firmware.approve. Each key names
     * a group read back from the offer and decision tables, so a post never
     * supplies a GUID, a CAB name or a SHA-256. One decision row is written
     * for each GUID of the device, and one audit row for each group, with
     * the user, the GUIDs, the version, the CAB name and the new state. A
     * key that names no group is skipped.
     *
     * @param string $state   approved, excluded or cleared
     * @param array  $keys    the group keys
     * @param string $user    the user name
     * @param string $date    Y-m-d H:i:s
     * @param array  $groups  the groups, or [] to read them
     *
     * @return int how many groups were changed
     */
    public static function apply(
        string $state,
        array $keys,
        string $user,
        string $date,
        array $groups = []
    ): int {
        if (!in_array($state, [self::APPROVED, self::EXCLUDED, self::CLEARED], true)) {
            throw new \InvalidArgumentException('unknown firmware state');
        }
        if ([] === $groups) {
            $groups = self::groups(self::offerRows(), self::fullDecisionRows());
        }
        $byKey = [];
        foreach ($groups as $group) {
            $byKey[$group['key']] = $group;
        }
        $done = 0;
        foreach ($keys as $key) {
            $key = (string)$key;
            if (!isset($byKey[$key])) {
                continue;
            }
            $group = $byKey[$key];
            if (self::CLEARED === $state) {
                FirmwareDecisionManager::clear($group['guids'], $group['version']);
            } else {
                FirmwareDecisionManager::decide(
                    $group['guids'],
                    $group['version'],
                    $group,
                    $state,
                    $user,
                    $date
                );
            }
            Audit::record(
                [
                    'type' => 'firmware.decision',
                    'subjectType' => 'firmware',
                    'subjectLabel' => $group['name'],
                    'permission' => 'firmware.approve',
                    'renderable' => 1,
                    'affectedCount' => count($group['guids']),
                    'text' => mb_substr(
                        sprintf(
                            'firmware %s by %s: guids %s, version %s, cab %s',
                            $state,
                            $user,
                            implode(' ', $group['guids']),
                            $group['version'],
                            $group['cab']
                        ),
                        0,
                        Audit::MAX_DETAIL
                    )
                ]
            );
            $done++;
        }
        return $done;
    }
    /**
     * The key of a group: its sorted GUIDs and its version.
     *
     * @param array  $guids   lowercase GUIDs, sorted
     * @param string $version the release version
     *
     * @return string
     */
    public static function groupKey(array $guids, string $version): string
    {
        return sha1(implode("\n", $guids) . "\0" . $version);
    }
}
