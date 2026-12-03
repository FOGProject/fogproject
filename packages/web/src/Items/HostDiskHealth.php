<?php
/**
 * One reported SMART health reading for one disk of a host (#2354).
 *
 * PHP version 7.4+
 *
 * @category DiskHealth
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One reported SMART health reading for one disk of a host (#2354).
 *
 * FOS reads SMART on a deploy, a capture and the Disk Diagnostics task, and reports
 * one row for each disk. The report endpoint has no credential, so this
 * class holds the rules that decide what it accepts. They are static and
 * take plain values, so a test can drive the real code without a database.
 *
 * @category DiskHealth
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostDiskHealth extends FOGController
{
    /**
     * Where a report may come from.
     */
    const SOURCES = ['deploy', 'capture', 'diagnostics'];
    /**
     * The results FOS may report.
     */
    const RESULTS = ['passed', 'hot', 'failing', 'unknown'];
    /**
     * The drive protocols FOS may report. Empty means not known.
     */
    const PROTOCOLS = ['ATA', 'NVMe', 'SCSI', ''];
    /**
     * The self-test outcomes FOS may report. Empty means no test was asked.
     */
    const SELFTESTS = [
        'passed', 'failed', 'unsupported', 'timeout', 'notrun', 'aborted', ''
    ];
    /**
     * The most rows one task may store. A host has a handful of disks, and
     * the endpoint has no credential.
     */
    const MAX_PER_TASK = 16;
    /**
     * The widest each text column is, in characters.
     */
    const MAX_MODEL = 64;
    const MAX_SERIAL = 64;
    const MAX_FIRMWARE = 32;
    const MAX_WWN = 32;
    /**
     * The largest counter or size accepted. Eighteen digits fits a signed
     * 64 bit integer and the unsigned column.
     */
    const MAX_COUNT = 999999999999999999;
    /**
     * The largest power-on hours accepted (the unsigned int column).
     */
    const MAX_HOURS = 4294967295;
    /**
     * The temperature range accepted, in degrees C.
     */
    const MIN_TEMP = -100;
    const MAX_TEMP = 1000;
    /**
     * The largest wear accepted. An NVMe drive reports percentage used as
     * 0 to 255, and above 100 once it passes its rated life.
     */
    const MAX_WEAR = 255;
    /**
     * The hostDiskHealth table.
     *
     * @var string
     */
    protected $databaseTable = 'hostDiskHealth';
    /**
     * The hostDiskHealth fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hdhID',
        'hostID' => 'hdhHostID',
        'taskID' => 'hdhTaskID',
        'date' => 'hdhDate',
        'source' => 'hdhSource',
        'disk' => 'hdhDisk',
        'model' => 'hdhModel',
        'serial' => 'hdhSerial',
        'firmware' => 'hdhFirmware',
        'wwn' => 'hdhWWN',
        'protocol' => 'hdhProtocol',
        'sizebytes' => 'hdhSizeBytes',
        'result' => 'hdhResult',
        'tempc' => 'hdhTempC',
        'wearpct' => 'hdhWearPct',
        'mediaerrors' => 'hdhMediaErrors',
        'reallocated' => 'hdhReallocated',
        'pending' => 'hdhPending',
        'poweronhours' => 'hdhPowerOnHours',
        'selftest' => 'hdhSelfTest'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID'
    ];
    /**
     * Clean a posted text value for its column.
     *
     * The value is kept, not refused, because a drive's own model or serial
     * text may hold odd bytes. Control characters go, bytes that are not
     * UTF-8 go, and so do characters outside the Basic Multilingual Plane,
     * which the utf8mb3 column cannot store. The result is trimmed and cut
     * to the column width in characters.
     *
     * @param mixed $value the posted value
     * @param int   $max   the column width
     *
     * @return string
     */
    public static function cleanText($value, $max)
    {
        if (!is_string($value)) {
            return '';
        }
        if (!preg_match('//u', $value)) {
            $value = preg_replace('/[^\x20-\x7E]/', '', $value);
        }
        $value = preg_replace(
            '/[\x00-\x1F\x7F]|[\x{80}-\x{9F}]|[\x{10000}-\x{10FFFF}]/u',
            '',
            $value
        );
        $value = trim((string)$value);
        if (function_exists('mb_substr')) {
            return trim(mb_substr($value, 0, $max, 'UTF-8'));
        }
        return trim(substr($value, 0, $max));
    }
    /**
     * Read a posted number: digits, with an optional minus sign.
     *
     * An empty value means the drive did not report it and becomes null.
     * A value FOS could not have produced is refused, not cleaned.
     *
     * @param mixed $value the posted value
     * @param int   $min   the smallest accepted
     * @param int   $max   the largest accepted
     * @param bool  $ok    set false when the value is not acceptable
     *
     * @return int|null
     */
    public static function cleanNumber($value, $min, $max, &$ok)
    {
        $ok = true;
        if (!is_string($value)) {
            // Absent is fine. Anything else that is not a string is not
            // something a form post carries.
            $ok = null === $value;
            return null;
        }
        if ('' === $value) {
            return null;
        }
        $pattern = $min < 0 ? '/^-?[0-9]{1,18}$/D' : '/^[0-9]{1,18}$/D';
        if (!preg_match($pattern, $value)) {
            $ok = false;
            return null;
        }
        $number = (int)$value;
        if ($number < $min || $number > $max) {
            $ok = false;
            return null;
        }
        return $number;
    }
    /**
     * Check a posted report and build the row to store.
     *
     * Returns the name of the first field that is not acceptable, or an
     * empty string with the row in $row. Nothing is stored here.
     *
     * The row is keyed by common name. A number the drive did not report is
     * null, so a reading of 0 stays distinct from no reading.
     *
     * @param array $in  the posted fields, as strings
     * @param array $row the cleaned values, keyed by common name
     *
     * @return string the name of the bad field, or '' when all are good
     */
    public static function validate(array $in, array &$row = [])
    {
        $row = [];
        $get = function ($key) use ($in) {
            return isset($in[$key]) ? $in[$key] : '';
        };
        foreach ([
            'source' => self::SOURCES,
            'result' => self::RESULTS,
            'protocol' => self::PROTOCOLS,
            'selftest' => self::SELFTESTS
        ] as $key => $allowed) {
            if (!is_string($get($key))
                || !in_array($get($key), $allowed, true)
            ) {
                return $key;
            }
        }
        $disk = $get('disk');
        if (!is_string($disk)
            || ('' !== $disk
            && !preg_match('#^/dev/[A-Za-z0-9/_.-]{1,58}$#D', $disk))
        ) {
            return 'disk';
        }
        $limits = [
            'sizebytes' => [0, self::MAX_COUNT],
            'tempc' => [self::MIN_TEMP, self::MAX_TEMP],
            'wearpct' => [0, self::MAX_WEAR],
            'mediaerrors' => [0, self::MAX_COUNT],
            'reallocated' => [0, self::MAX_COUNT],
            'pending' => [0, self::MAX_COUNT],
            'poweronhours' => [0, self::MAX_HOURS]
        ];
        $numbers = [];
        foreach ($limits as $key => $range) {
            $numbers[$key] = self::cleanNumber(
                $get($key),
                $range[0],
                $range[1],
                $ok
            );
            if (!$ok) {
                return $key;
            }
        }
        $row = array_merge(
            [
                'source' => $get('source'),
                'disk' => $disk,
                'model' => self::cleanText($get('model'), self::MAX_MODEL),
                'serial' => self::cleanText($get('serial'), self::MAX_SERIAL),
                'firmware' => self::cleanText(
                    $get('firmware'),
                    self::MAX_FIRMWARE
                ),
                'wwn' => self::cleanText($get('wwn'), self::MAX_WWN),
                'protocol' => $get('protocol'),
                'result' => $get('result'),
                'selftest' => $get('selftest')
            ],
            $numbers
        );
        return '';
    }
    /**
     * How many rows are stored for one task.
     *
     * @param int $taskID the task id
     *
     * @return int
     */
    public static function storedForTask($taskID)
    {
        $found = self::$DB->query(
            'SELECT COUNT(*) AS `c` FROM `hostDiskHealth` '
            . 'WHERE `hdhTaskID` = :task',
            [],
            [':task' => (int)$taskID]
        )->fetch()->get();
        return (int)($found['c'] ?? 0);
    }
    /**
     * Decide whether a report is accepted, and build the row to store.
     *
     * The endpoint has no credential. The host must have a task in flight
     * that FOS is running: the Disk Diagnostics task, a deploy or a capture.
     * The host
     * and the task id come from what the server resolved for the posted MAC,
     * never from a posted field. The task must have checked in, which is the
     * In-Progress state. The posted source must be the one the task type
     * implies, so a deploy cannot report as diagnostics or the reverse. At
     * most MAX_PER_TASK disks are stored for one task.
     *
     * The caller does not tell the client why it was refused, and writes no
     * log line for it. The reason is for a test and a debugger.
     *
     * @param object|null   $Host     the host found for the posted MAC
     * @param array         $in       the posted fields, as strings
     * @param array         $row      the row to store, keyed by common name
     * @param callable|null $existing fn(int $taskID): int, the rows already
     *                                stored for the task
     *
     * @return string the reason for a refusal, or '' when accepted
     */
    public static function refusal(
        $Host,
        array $in,
        array &$row = [],
        $existing = null
    ) {
        $row = [];
        if (!$Host || !$Host->isValid()) {
            return 'Unknown host';
        }
        $Task = $Host->get('task');
        if (!$Task || !$Task->isValid()) {
            return 'No active task for this host';
        }
        if (TaskState::getProgressState() != $Task->get('stateID')) {
            return 'The task has not checked in';
        }
        $typeID = (int)$Task->get('typeID');
        if (TaskType::DISK_DIAGNOSTICS === $typeID) {
            $source = 'diagnostics';
        } elseif (in_array($typeID, TaskType::DEPLOYTASKS, true)) {
            $source = 'deploy';
        } elseif (in_array($typeID, TaskType::CAPTURETASKS, true)) {
            $source = 'capture';
        } else {
            return 'The task type does not report disk health';
        }
        $bad = self::validate($in, $row);
        if ('' !== $bad) {
            $row = [];
            return 'Invalid field: ' . $bad;
        }
        if ($source !== ($in['source'] ?? '')) {
            $row = [];
            return 'The source does not match the task type';
        }
        $taskID = (int)$Task->get('id');
        if (null !== $existing
            && call_user_func($existing, $taskID) >= self::MAX_PER_TASK
        ) {
            $row = [];
            return 'Too many disks reported for this task';
        }
        $row['hostID'] = (int)$Host->get('id');
        $row['taskID'] = $taskID;
        return '';
    }
    /**
     * Show a stored result as words.
     *
     * @param mixed $result the stored result
     *
     * @return string
     */
    public static function resultLabel($result)
    {
        switch ($result) {
            case 'passed':
                return _('Passed');
            case 'hot':
                return _('Passed (hot)');
            case 'failing':
                return _('Failing');
        }
        return _('Unknown');
    }
    /**
     * Show a stored report source as words.
     *
     * @param mixed $source the stored source
     *
     * @return string
     */
    public static function sourceLabel($source)
    {
        switch ($source) {
            case 'deploy':
                return _('Deploy');
            case 'capture':
                return _('Capture');
            case 'diagnostics':
                return _('Diagnostics');
        }
        return (string)$source;
    }
    /**
     * Show a stored self-test outcome as words.
     *
     * An empty value means no test was asked and shows as nothing. A value
     * this version does not know shows as it is stored.
     *
     * @param mixed $selftest the stored outcome
     *
     * @return string
     */
    public static function selftestLabel($selftest)
    {
        switch ($selftest) {
            case 'passed':
                return _('Passed');
            case 'failed':
                return _('Failed');
            case 'unsupported':
                return _('Unsupported');
            case 'timeout':
                return _('Timed out');
            case 'notrun':
                return _('Not run');
            case 'aborted':
                return _('Aborted');
        }
        return (string)$selftest;
    }
    /**
     * Show a stored number, or nothing when the drive did not report it.
     *
     * A reading of 0 shows as 0.
     *
     * @param mixed $value the stored number, or null
     *
     * @return string
     */
    public static function formatNumber($value)
    {
        if (null === $value || '' === $value) {
            return '';
        }
        return (string)(int)$value;
    }
}
