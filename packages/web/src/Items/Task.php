<?php
/**
 * Task handler class.
 *
 * PHP version 7.4+
 *
 * @category Task
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Boot\FosTlsPin;
use FOG\Boot\UbootTftpSync;
use FOG\Db\PDODB;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\TaskManager;
use FOG\Router\Route;
use FOG\TaskHandling\MaintenanceInventory;
use FOG\Util\ArchiveUnicast;
use FOG\Util\FirmwareHold;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;
use FOG\Webhook\Outbox;

/**
 * Task handler class.
 *
 * @category Task
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Task extends TaskType
{
    private const CAPTURE_POOL_FIELD = 'capturePathID';
    /** The column of the pool of a capture. No field list has it. */
    public const CAPTURE_POOL_COLUMN = 'taskCapturePathID';
    /**
     * The column of the partition sizes of a running capture (#4188). No field
     * list has it, so save() and the API never touch it.
     */
    public const CAPTURED_SIZE_COLUMN = 'taskCapturedSize';
    /** Keep the capture binding in persistence without adding an API field. */
    public function __construct($data = '')
    {
        $this->databaseFields[self::CAPTURE_POOL_FIELD] = self::CAPTURE_POOL_COLUMN;
        parent::__construct($data);
    }

    /** Set the pool only while admitting the task. */
    public function pinCapturePool(int $poolID): void
    {
        if ((int)$this->get('id') > 0) {
            throw new \LogicException('The capture store is insert-only');
        }
        $this->set(self::CAPTURE_POOL_FIELD, $poolID);
    }

    /** @return mixed */
    public function get($key = '')
    {
        $value = parent::get($key);
        if ('' === $key && is_array($value)) {
            unset($value['capturePathID']);
        }
        return $value;
    }

    /** True only while a locked, existing maintenance task changes state. */
    private $maintenanceTransition = false;
    /**
     * The task table name.
     *
     * @var string
     */
    protected $databaseTable = 'tasks';
    /**
     * The task fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'taskID',
        'name' => 'taskName',
        'checkInTime' => 'taskCheckIn',
        'hostID' => 'taskHostID',
        'stateID' => 'taskStateID',
        'createdTime' => 'taskCreateTime',
        'createdBy' => 'taskCreateBy',
        'isForced' => 'taskForce',
        'scheduledStartTime' => 'taskScheduledStartTime',
        'typeID' => 'taskTypeID',
        'pct' => 'taskPCT',
        'bpm' => 'taskBPM',
        'timeElapsed' => 'taskTimeElapsed',
        'timeRemaining' => 'taskTimeRemaining',
        'dataCopied' => 'taskDataCopied',
        'percent' => 'taskPercentText',
        'dataTotal' => 'taskDataTotal',
        'storagegroupID' => 'taskNFSGroupID',
        'storagenodeID' => 'taskNFSMemberID',
        'NFSFailures' => 'taskNFSFailures',
        'NFSLastMemberID' => 'taskLastMemberID',
        'shutdown' => 'taskShutdown',
        'passreset' => 'taskPassreset',
        'isDebug' => 'taskIsDebug',
        'imageID' => 'taskImageID',
        'imageScriptPlan' => 'taskImageScriptPlan',
        'wol' => 'taskWOL',
        'bypassbitlocker' => 'taskBypassBitlocker',
        'diskselect' => 'taskDiskSelect',
        'stateChangedTime' => 'taskStateChangedTime',
        // The MAC a hostless task was issued for (forum 18086).
        'mac' => 'taskMAC',
        // sha256 of the single-use boot token. Server-owned: only
        // BootToken sets it, and it never leaves the server.
        'tokenHash' => 'taskTokenHash',
        // sha256 of the per-task read token for service/content.php (ADR
        // 0046). Server-owned: only service/hostinfo.php sets it. It is not
        // tokenHash, because a non-empty tokenHash marks a hostless task.
        'readTokenHash' => 'taskReadTokenHash',
        // sha256 of the per-task report token that the six FOS report
        // endpoints require (#2549). Server-owned: only service/hostinfo.php
        // sets it, through ReportToken::forTask().
        'reportTokenHash' => 'taskReportTokenHash',
        // sha256 of the per-task upload token that service/content.php takes
        // for a capture over HTTPS (#3028). Server-owned: only
        // service/hostinfo.php sets it, through UploadToken::forTask(), and
        // TaskQueue::_moveUpload() reads it to pick the source folder.
        'uploadTokenHash' => 'taskUploadTokenHash',
        // The multicast session the task was created for (#2259). Written
        // wherever a multicastSessionsAssoc row is, and never cleared on
        // cancel or complete: the assoc row is deleted then, and this is
        // what lets the session page list the host and retry it. NULL for a
        // task in no session.
        'multicastSessionID' => 'taskMulticastSessionID',
        // The link speed in Mb/s that FOS reported (#2391), the optional
        // eighth field of service/progress.php. NULL when FOS sent none.
        'linkMbps' => 'taskLinkMbps',
        // '1' on a unicast or multicast deploy that installs the approved
        // firmware updates first (#2457, #3147). '0' on every other task.
        'firmwareFirst' => 'taskFirmwareFirst',
        // The first IP that booted the task, when it booted, and whether
        // the FOS secrets were sent for that boot (#2607). Server-owned:
        // only FOG\Net\TaskBootArm and FosSecretsEndpoint write them, by
        // raw atomic SQL.
        'bootIP' => 'taskBootIP',
        'bootTime' => 'taskBootTime',
        'secretsServed' => 'taskSecretsServed',
        'archiveGeneration' => 'taskArchiveGeneration',
        // '1' when FOG_FIRMWARE_WITH_DEPLOY, and no person, set
        // firmwareFirst (#3147). Never '1' without that flag. Server-owned.
        'firmwareBySetting' => 'taskFirmwareBySetting',
        // FirmwareApproval::STAGE_* of a multicast deploy with firmwareFirst
        // (#3147), or STAGE_AFTER_DEPLOY on the Firmware Update task that
        // follows a deploy. 0 before the firmware step and on every other
        // task. Server-owned: only TaskQueue::checkIn() and
        // FirmwareAfterDeploy::mark() set it.
        'firmwareStage' => 'taskFirmwareStage',
        // The edition that a unicast deploy applies (#3571, WimEdition).
        // imageID names the image that holds the WIM file. wimIndex above 0
        // is the test for such a task: it stays when the edition is deleted,
        // and wimEditionID becomes NULL then. wimAppliedBytes is the size of
        // that index, and wimGeneration the generation of the file when the
        // task was made. Server-owned, and in no API reply.
        'wimIndex' => 'taskWimIndex',
        'wimAppliedBytes' => 'taskWimAppliedBytes',
        'wimGeneration' => 'taskWimGeneration',
        'wimEditionID' => 'taskWimEditionID'
    ];
    /**
     * Fields save() writes on a new task only (#2551).
     *
     * ContentToken::forTask() replaces readTokenHash with its own UPDATE,
     * and ReportToken::forTask() replaces reportTokenHash the same way
     * (#2549). A task loaded before that, such as the one
     * service/progress.php saves, must not write the old hash back.
     * The same holds for bootIP, bootTime and secretsServed (#2607): a stale
     * save() must not reset secretsServed to 0 and so release the secrets
     * a second time.
     *
     * @var array
     */
    protected $databaseFieldsInsertOnly = [
        'readTokenHash',
        'reportTokenHash',
        'uploadTokenHash',
        // Only admission pins the store. Pool removal can clear a finished pin.
        'capturePathID',
        'bootIP',
        'bootTime',
        'secretsServed',
        'imageScriptPlan',
        'archiveGeneration'
    ];
    /**
     * Bytes in one of each unit partclone writes after its rate (#2286).
     *
     * FOG's partclone patch writes the rate as "%6.2f%s": a number, then
     * the unit partclone picked, for example " 13.11GB". FOS runs
     * partclone without -B, so the unit is KB, MB or GB (powers of 1000).
     * The binary units are here for a partclone run with -B.
     *
     * @var array
     */
    private const RATE_UNITS = [
        'byte' => 1,
        'KB' => 1000,
        'MB' => 1000000,
        'GB' => 1000000000,
        'KiB' => 1024,
        'MiB' => 1048576,
        'GiB' => 1073741824
    ];
    /**
     * The rate FOS posts, as the text to store in bpm (#2286).
     *
     * The rate is shown in HTML, so only a number and a known unit are
     * kept: " 13.11GB" becomes "13.11 GB". A bare number stays a bare
     * number. Anything else is dropped. The cast that did this job before
     * kept the number and dropped the unit, so every page showed "/min".
     *
     * @param string $raw The first field of the status line.
     *
     * @return string
     */
    public static function normalizeRate(string $raw): string
    {
        $m = self::_parseRate($raw);
        if (null === $m) {
            return '';
        }
        $number = sprintf('%.2f', (float)$m[1]);
        return isset($m[2]) ? $number . ' ' . $m[2] : $number;
    }
    /**
     * A rate split into its number and, when present, its unit.
     *
     * The units come from RATE_UNITS, so the two cannot drift. The digit
     * run is bounded, so the stored text fits taskBPM (varchar 250).
     *
     * @param string $rate A rate such as " 13.11GB" or "13.11 GB".
     *
     * @return ?array [1] the number, [2] the unit if there is one; null if
     *                the text is not a rate.
     */
    private static function _parseRate(string $rate): ?array
    {
        $units = implode('|', array_keys(self::RATE_UNITS));
        $pattern = '/^\s*(\d{1,12}(?:\.\d{1,6})?)\s*(' . $units . ')?\s*$/';
        return preg_match($pattern, $rate, $m) ? $m : null;
    }
    /**
     * A stored rate in bytes per minute, or null with no known unit.
     *
     * @param string $rate A bpm value as normalizeRate() writes it.
     *
     * @return ?float
     */
    public static function rateBytes(string $rate): ?float
    {
        $m = self::_parseRate($rate);
        if (null === $m || !isset($m[2])) {
            return null;
        }
        return (float)$m[1] * self::RATE_UNITS[$m[2]];
    }
    /**
     * Bytes per minute as a rate, in the unit partclone itself picks.
     *
     * @param float $bytes Bytes per minute.
     *
     * @return string For example "13.11 GB".
     */
    public static function formatRate(float $bytes): string
    {
        foreach (['GB', 'MB', 'KB'] as $unit) {
            if ($bytes >= self::RATE_UNITS[$unit]) {
                return sprintf('%.2f %s', $bytes / self::RATE_UNITS[$unit], $unit);
            }
        }
        return sprintf('%.2f byte', $bytes);
    }
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'id',
        'typeID',
        // hostID is not listed: a hostless task has none (taskHostID NULL).
        // isValid() and save() require a host OR a boot token instead.
        // A task must name a taskStates row. It was not on this list, so
        // save() filled an empty stateID with 0 -- not a state, so the task
        // was invisible in Active Tasks and could never run. One path did
        // exactly that (the SINGLE_SNAPIN to ALL_SNAPINS conversion in
        // Host::createTasking). Schema step 389 constrains taskStateID
        // RESTRICT, which turns the silent dud into a 1452 at save time;
        // this makes it a clear "Required database field" instead.
        'stateID'
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'image',
        'host',
        'type',
        'state',
        'storagenode',
        'storagegroup'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'Image' => [
            'id',
            'imageID',
            'image'
        ],
        'Host' => [
            'id',
            'hostID',
            'host'
        ],
        'TaskType' => [
            'id',
            'typeID',
            'type'
        ],
        'TaskState' => [
            'id',
            'stateID',
            'state'
        ],
        'StorageNode' => [
            'id',
            'storagenodeID',
            'storagenode'
        ],
        'StorageGroup' => [
            'id',
            'storagegroupID',
            'storagegroup'
        ]
    ];
    /**
     * The Kernel Arguments of the task type, by type id. See typeArgs().
     *
     * @var string[]
     */
    private $_typeArgs = [];
    /**
     * Return the checkin timeout or 180 if its less than 180.
     *
     * @return int
     */
    private static function fogCheckinTimeout()
    {
        $raw = (int) self::getSetting('FOG_CHECKIN_TIMEOUT') ?: 600;
        return max($raw, 180); // enforce minimum of 180 seconds
    }
    /**
     * Returns cutoff timing
     *
     * @return \DateTime|false
     */
    private static function cutoff()
    {
        return (clone self::niceDate())
            ->modify('-' . self::fogCheckinTimeout() . ' seconds');
    }
    /**
     * Returns if the checkin time is expired.
     *
     * @param string $checkInTime The checkin time.
     * @return bool
     */
    private static function isExpired(string $checkInTime)
    {
        if (!$checkInTime) {
            return true;
        }
        $ci = self::niceDate($checkInTime);
        if (!self::validDate($ci)) {
            return true;
        }
        return ($ci < self::cutoff());
    }
    /**
     * Returns if we are almost expired and should update.
     *
     * @param string $checkInTime  The checkin time.
     * @param int    $graceSeconds The grace period in seconds.
     *
     * @return bool
     */
    private static function isAlmostExpired(string $checkInTime, int $graceSeconds = 30)
    {
        if (!$checkInTime) {
            return true;
        }
        $ci = self::niceDate($checkInTime);
        if (!self::validDate($ci)) {
            return true;
        }
        $almostCutoff = (clone(self::cutoff()))->modify("+{$graceSeconds} seconds"); // timeout - grace
        return $ci < $almostCutoff; // i.e., within grace window
    }
    /**
     * Expires a timed out task if checkin expired
     * clears scheduledStartTime and sets status to queued
     * updates checkin time with when it expired.
     *
     * @throws Exception
     * @return bool False too when the task has ended (#3436).
     */
    public function expireTaskCheckin()
    {
        if (
            !self::isExpired($this->get('checkInTime') ?? '')
            || $this->get('stateID') == self::getQueuedState()
        ) {
            return false;
        }
        $curtime = self::niceDate();
        $saved = $this->saveLive(
            [
                'stateID' => self::getQueuedState(),
                'checkInTime' => $curtime->format('Y-m-d H:i:s'),
                // GH-1245: requeuing clears the scheduled start; NULL says so.
                'scheduledStartTime' => null
            ]
        );
        if (null === $saved) {
            throw new \Exception(_('Failed to update task'));
        }
        return $saved;
    }
    /**
     * Returns the in front of number.
     *
     * @return int
     */
    public function getInFrontOfHostCount()
    {
        // One loop for the count and the list, so the two cannot drift.
        return count($this->getInFrontOfHostTasks());
    }
    /**
     * The tasks in line in front of this one on its node (#2506).
     *
     * The checked-in tasks of every type that takes a slot, captures
     * included, on this task's group and node, whose scheduled start is
     * before this one's (task id breaks a tie). A task whose check-in has
     * expired is requeued to the back and left out. A task that FirmwareHold
     * holds now is left out too. It counts again, with the same scheduled
     * start, when the hold ends (#3479).
     *
     * @return array<int, array{hostID: int, deploy: bool}> One entry per
     *               task: hostID (0 when the task has no host) and deploy
     *               (true for a unicast deploy type; a capture and a
     *               multicast are false).
     */
    public function getInFrontOfHostTasks(): array
    {
        $inFront = [];
        $firmware = [];
        $deployTypes = null;
        $myTaskID = (int) $this->get('id');
        $myStStart = self::niceDate($this->get('scheduledStartTime'));
        // My scheduled start validity, if not valid, set to now
        if (!self::validDate($myStStart)) {
            $myStStart = self::niceDate();
        }

        $find = [
            'stateID' => self::getCheckedInState(),
            'typeID' => TaskType::slotIDs(),
            'storagegroupID' => $this->get('storagegroupID'),
            'storagenodeID' => $this->get('storagenodeID')
        ];
        // Short name: Route::listem() validates this against
        // Route::$validClasses, a list of bare lowercase names.
        $Tasks = Route::getList(self::shortName(__CLASS__), $find);

        foreach ($Tasks as $Task) {
            $tid = (int) $Task->id;
            if ($tid === $myTaskID) {
                continue;
            }

            // Liveness: if expired, it's getting re-queued to the back. Don't count
            if (self::isExpired($Task->checkInTime ?? '')) {
                (new Task($tid))->expireTaskCheckin();
                continue;
            }

            $stStart = self::niceDate($Task->scheduledStartTime ?? '');
            // Scheduled start validity, if not valid, don't count
            if (!self::validDate($stStart)) {
                continue;
            }

            if ($stStart < $myStStart // Their scheduled start is before mine, they are ahead of me
                || ($stStart == $myStStart && $tid < $myTaskID) // Break ties with taskID if scheduled start times are the same
            ) {
                // The two fields the hold reads, off the row: no query per
                // task.
                $Flagged = (new Task())
                    ->set('typeID', $Task->typeID ?? 0)
                    ->set('firmwareFirst', '1' === (string)($Task->firmwareFirst ?? ''));
                if (FirmwareHold::appliesTo($Flagged)) {
                    $firmware[] = $tid;
                }
                // As StorageNode::runningDeployHostIDs(). Read once for the
                // list, and not at all with no task in front.
                $deployTypes = $deployTypes ?? TaskType::unicastDeployIDs();
                $inFront[$tid] = [
                    'hostID' => (int)($Task->hostID ?? 0),
                    'deploy' => in_array(
                        (int)($Task->typeID ?? 0),
                        $deployTypes,
                        true
                    )
                ];
            }
        }

        // One read of the hold for the list; none with no firmware task.
        $held = FirmwareHold::holdReasons($firmware);
        if ($held) {
            // A deploy that only the setting flagged does not wait for the
            // hold (#3147), so it keeps its place.
            $held = array_diff_key(
                $held,
                array_flip(
                    (array)Route::getIds(
                        'task',
                        ['id' => array_keys($held), 'firmwareBySetting' => 1]
                    )
                )
            );
        }
        return array_values(array_diff_key($inFront, $held));
    }
    /**
     * Removes this task from its multicast session(s).
     *
     * Lowers the session's expected count, and ends a session that this
     * leaves empty. Used by cancel(), and by TaskError for a host that failed
     * (#2354). A task that is not a multicast task is left alone.
     *
     * @return void
     */
    public function leaveMulticastSession()
    {
        if ($this->isMulticast()) {
            // Remove this host from its session, not the session itself.
            // This used to cancel the whole session, so canceling one host
            // that never booted forced every other host to start over
            // (fos#48, forums topic 16528). The session ends here only when
            // it is empty: this was its last host, and it expects no machine
            // to join by name. A machine that is still expected by name has
            // no task yet, so "no task left" alone would drop it. The
            // same rule TaskManager::cancel() applies to a bulk cancel.
            // Issues #1903, #1922.
            $find = ['taskID' => $this->get('id')];
            $msIDs = Route::getIds(
                'multicastsessionassociation',
                $find,
                'msID'
            );
            Route::deletemass('multicastsessionassociation', $find);
            foreach ((array)$msIDs as $msID) {
                $Session = new MulticastSession($msID);
                // A session that completed stays Complete: its sender ended,
                // and this host failed in its last steps (#3508).
                if (!$Session->isValid()
                    || !MulticastSession::isActive($Session->get('stateID'))
                ) {
                    continue;
                }
                if ($Session->removeExpectedClients(1) < 1
                    && count($Session->getAssociatedTaskIDs()) < 1
                ) {
                    $Session->cancel();
                }
            }
        }
    }
    /**
     * Ends this task, unless it has already ended (#3436).
     *
     * A task ends once, and the first request wins. The stored state is read
     * under a row lock, in the transaction that saves the task and its
     * webhook event (ADR 0051 section 6). TaskManager::cancelTaskRows() does
     * the same for many tasks.
     *
     * The task is loaded again under that lock, so a value that was set and
     * not saved is lost: pass it in $fields. A task that had already ended
     * then holds its stored state.
     *
     * The transaction can run more than once (PDODB::retryTransaction()), so
     * $also may only write to the database.
     *
     * Inside a transaction the caller opened, nothing is rolled back here: a
     * caller that gets null must roll back.
     *
     * @param int           $stateID The end state.
     * @param string        $wire    The Outbox wire name of that move.
     * @param array         $fields  Other fields to save with the state.
     * @param callable|null $also    More writes for the same transaction.
     *
     * @throws \PDOException when a transaction the caller opened was lost
     *
     * @return bool|null True when this call ended the task, false when it
     *                   had already ended, null when the write failed.
     */
    public function endOnce($stateID, $wire, array $fields = [], ?callable $also = null)
    {
        return $this->_whileLive(
            ['stateID' => $stateID] + $fields,
            function () use ($wire, $also) {
                return Outbox::announce(
                    $this,
                    $wire,
                    function () use ($also) {
                        if (!$this->save()) {
                            return false;
                        }
                        if (null !== $also) {
                            $also();
                        }
                        return true;
                    }
                );
            },
            $wire
        );
    }
    /**
     * Saves fields of this task, unless it has ended (#3436).
     *
     * For a write that moves the task between live states, such as a
     * check-in: it must not bring a canceled task back. The lock, the second
     * load and the caller's transaction are as in endOnce().
     *
     * @param array         $fields The fields to save, the state among them.
     * @param callable|null $also   More writes for the same transaction.
     *
     * @throws \PDOException when a transaction the caller opened was lost
     *
     * @return bool|null True when the task was saved, false when it had
     *                   already ended, null when the write failed.
     */
    public function saveLive(array $fields, ?callable $also = null)
    {
        return $this->_whileLive(
            $fields,
            function () use ($also) {
                if (!$this->save()) {
                    return false;
                }
                if (null !== $also) {
                    $also();
                }
                return true;
            },
            'a check-in or a requeue'
        );
    }
    /**
     * Sets fields and runs $save while this task is locked and live, for
     * endOnce() and saveLive().
     *
     * @param array    $fields The fields to set before $save runs.
     * @param callable $save   Does the save; returns true when it worked.
     * @param string   $what   What the save is for, for the log.
     *
     * @throws \PDOException when a transaction the caller opened was lost
     *
     * @return bool|null True when $save worked, false when the task had
     *                   already ended, null when the write failed.
     */
    private function _whileLive(array $fields, callable $save, $what)
    {
        $logged = false;
        $run = function () use ($fields, $save, &$logged) {
            $live = (new TaskManager())->lockLive($this->get('id'));
            // save() compares with what this object last wrote. After a
            // rollback that is not the row, so every run loads it again.
            $this->load();
            if (count($live) < 1) {
                return false;
            }
            $this->maintenanceTransition = '' !== MaintenanceInventory::mode($this)
                && !array_diff(array_keys($fields), ['stateID', 'checkInTime', 'scheduledStartTime', 'pct', 'percent']);
            try {
                foreach ($fields as $key => $value) {
                    $this->set($key, $value);
                }
                $saved = $save();
            } finally {
                $this->maintenanceTransition = false;
            }
            if (!$saved) {
                // save() has logged it with the ID of this task, but not for
                // a task with neither a host nor a token.
                $logged = $this->_hasHostOrToken();
                // Thrown, so that nothing of this run is committed.
                throw new \PDOException('the save was refused');
            }
            return true;
        };
        try {
            return self::$DB->retryTransaction($run);
        } catch (\PDOException $e) {
            if (!$logged) {
                Outbox::notSaved(
                    $e,
                    sprintf('Task %d was not saved for %s', (int)$this->get('id'), $what)
                );
            }
            return null;
        }
    }
    /**
     * Cancels the task.
     *
     * The task is saved first. Its snapin job and its multicast session are
     * touched only after that, so they stay open while the task could not be
     * canceled, and the next cancel finds all of them (#3409).
     *
     * A task that had already ended is a success, and nothing changes: this
     * object then holds the stored state (#3436).
     *
     * A snapin-only task takes its job with it, if no other task needs it
     * (SnapinTaskManager::jobsOfTasks()). A deploy takes the job that the
     * host runs now, and a snapin-only task that then has none. A task of
     * another type has no snapins, and leaves those of the host alone.
     *
     * @return bool|object This task, or false when it could not be canceled.
     */
    public function cancel()
    {
        $SnapinTaskManager = new SnapinTaskManager();
        $paired = in_array($this->get('typeID'), TaskType::SNAPINTASKS);
        // Before the task ends: its place is among the active ones.
        $jobs = $paired
            ? $SnapinTaskManager->jobsOfTasks([$this->get('id')])
            : [];
        $ended = $this->endOnce(self::getCancelledState(), Outbox::TASK_CANCELED);
        if (true !== $ended) {
            return null === $ended ? false : $this;
        }
        // Recorded only if the save actually happened, so the log cannot
        // claim a transition the database never took. Before this, canceling
        // wrote nothing to taskLog at all: the row for the In-Progress
        // transition stayed the last word on the task, and Task Management's
        // log pane showed a canceled task as still running.
        TaskLog::recordState($this);
        (new TaskManager())->auditCancel([$this->get('id')]);
        $SnapinJob = $this
            ->getHost()
            ->get('snapinjob');
        $hasJob = $SnapinJob instanceof SnapinJob && $SnapinJob->isValid();
        $jobIDs = [];
        if ($paired) {
            $jobIDs = $jobs[(int)$this->get('hostID')][(int)$this->get('id')] ?? [];
        } elseif ($hasJob && $this->isDeploy()) {
            $jobIDs = [$SnapinJob->get('id')];
            // A snapin-only task that has no job then. First, so that the job
            // stays open while its task could not be canceled (#3409). The
            // U-Boot file is the one of this host, which goes last, below.
            $fileHosts = [];
            if (!(new TaskManager())->cancelTaskRows(
                $SnapinTaskManager->surplusTasks($jobIDs),
                $fileHosts
            )) {
                $jobIDs = [];
            }
        }
        $SnapinTaskManager->cancelJobs($jobIDs);
        if ($hasJob) {
            // For the listeners below.
            $SnapinJob->load();
        }
        $this->leaveMulticastSession();
        // TASK_CANCELED is the internal event for the same fact (ADR
        // 0051 section 6); nothing in core listens, a plugin can. The PXE
        // file is removed by a direct call, not a listener, because it must
        // go either way -- same reasoning as the materialize() call at task
        // creation. Neither effect can be rolled back, so inside a
        // transaction both wait for its COMMIT (#3402). Last, because a TFTP
        // host that does not answer can end the request here.
        $work = function (): void {
            try {
                self::$EventManager->notify(
                    'TASK_CANCELED',
                    [
                        'Task' => $this,
                        'Host' => $this->getHost()
                    ]
                );
            } finally {
                // notify() does not catch a listener's \Error.
                UbootTftpSync::remove($this->getHost());
            }
        };
        if (!PDODB::afterCommit($work)) {
            $work();
        }

        return $this;
    }
    /**
     * The firmwareFirst flag as 0 or 1, or null for a value that is neither.
     *
     * Strict: only 0, 1, '0', '1', true and false are a flag. A value such
     * as "01", " 1", "+1" or "1.0" is not, because MySQL would store it as 1
     * after a string gate saw something else. NULL and '' read as 0, which
     * is what a row loaded without the column holds.
     *
     * @param mixed $value the value
     *
     * @return int|null
     */
    public static function normalizeFirmwareFirst($value)
    {
        if (null === $value || '' === $value || false === $value
            || 0 === $value || '0' === $value
        ) {
            return 0;
        }
        if (true === $value || 1 === $value || '1' === $value) {
            return 1;
        }
        return null;
    }
    /**
     * Custom Set method.
     *
     * @param string $key   The key to set.
     * @param mixed  $value The value to set.
     *
     * @return object
     */
    public function set($key, $value)
    {
        // No writer stores anything but 0 or 1 in firmwareFirst (#2457).
        if ($this->key($key) == 'firmwareFirst') {
            $flag = self::normalizeFirmwareFirst($value);
            if (null === $flag) {
                throw new \InvalidArgumentException(
                    _('firmwareFirst must be 0 or 1')
                );
            }
            $value = $flag;
        }
        if (($this->key($key) == 'checkInTime' || $this->key($key) == 'scheduledStartTime')
            && is_numeric($value)
            && strlen($value) == 10
        ) {
            // An epoch: '@' makes DateTime read seconds since 1970 (UTC).
            // Without it the digits parsed as a date string, so a real
            // epoch threw and '1234567890' became year 7890 (#2711).
            $value = self::niceDate('@' . $value)
                ->setTimezone(self::storageTimeZone())
                ->format('Y-m-d H:i:s');
        }
        if ($this->key($key) == 'stateID'
            && $this->get('stateID') != $value
        ) {
            parent::set(
                'stateChangedTime',
                self::niceDate()->format('Y-m-d H:i:s')
            );
        }

        return parent::set($key, $value);
    }
    /**
     * Updates the task checkin time, state, and scheduled start time as needed
     *
     * A poll that changes nothing reads and locks nothing.
     *
     * @return bool False when the task had already ended (#3436).
     * @throws Exception
     */
    public function taskCheckIn()
    {
        $curState = $this->get('stateID');

        // Timings
        $checkInTime = $this->get('checkInTime');
        $curTime = self::niceDate();

        $almost = $this->isAlmostExpired($checkInTime); // expiring in 30 seconds or less
        $expire = $this->isExpired($checkInTime); // checkin time expired

        $fields = [];
        $checkInState = self::getCheckedInState();

        if ($curState != $checkInState || $expire) {
            $fields = [
                'stateID' => $checkInState,
                'checkInTime' => $curTime->format('Y-m-d H:i:s'),
                'scheduledStartTime' => $curTime->format('Y-m-d H:i:s')
            ];
        } elseif ($almost && in_array($curState, self::getQueuedStates())) {
            $fields = ['checkInTime' => $curTime->format('Y-m-d H:i:s')];
        }
        $saved = $fields ? $this->saveLive($fields) : true;
        if (null === $saved) {
            throw new \Exception(_('Failed to update task'));
        }
        return $saved;
    }
    /**
     * Returns true when the task has no host row (taskHostID NULL).
     *
     * @return bool
     */
    public function isHostless()
    {
        return (int) $this->get('hostID') < 1;
    }
    /**
     * Returns true when the task names a host or carries a boot token.
     *
     * A task with neither cannot be found by anything. A REST caller cannot
     * make a hostless task, because the token hash is server-owned.
     *
     * @return bool
     */
    private function _hasHostOrToken()
    {
        return !$this->isHostless()
            || trim((string) $this->get('tokenHash')) !== '';
    }
    /**
     * Tests if the task is valid: the generic checks plus a host or token.
     *
     * @return bool
     */
    public function isValid()
    {
        return parent::isValid() && $this->_hasHostOrToken();
    }

    protected function assertRegularHostAssignment(): void
    {
        if (!$this->maintenanceTransition) {
            parent::assertRegularHostAssignment();
        }
    }
    /**
     * Makes this a task of its own image again, not of an edition (#3571).
     *
     * @return void
     */
    public function clearEdition(): void
    {
        foreach (WimEdition::TASK_FIELDS as $field => $none) {
            $this->set($field, $none);
        }
    }
    /**
     * Is this a task of an edition, or was it one when it was loaded?
     *
     * @return bool
     */
    public function isOrWasEdition(): bool
    {
        return WimEdition::isTask($this) || (int)($this->original['wimIndex'] ?? 0) > 0;
    }
    /**
     * Is this a new task of a computer with no host record, which its boot
     * token authorizes (#3576)?
     *
     * Only a new one: an edit of a stored task must not turn a hostless
     * Partclone task into a WIM task, or a WIM deploy into a capture. The
     * check-in and the checkout change none of the fields that save() judges.
     *
     * @return bool
     */
    private function _isNewBootTokenTask(): bool
    {
        return (int)$this->get('id') < 1
            && $this->isHostless()
            && 1 === preg_match('/\A[0-9a-f]{64}\z/', (string)$this->get('tokenHash'))
            && !ArchiveUnicast::selected($this);
    }
    /**
     * Refuses another image for the stored WIM deploy of a computer with no
     * host record (#3576).
     *
     * The creation rule has no refusal for a Partclone image, and the read
     * token that service/winpe/taskinfo.php gave would open the new image.
     * The stored row decides, so an edit that also sets a host is refused. It
     * has a boot token, which no task of a registered host has. An image that
     * cannot be read is refused too.
     *
     * @throws \InvalidArgumentException code 400
     *
     * @return void
     */
    private function _assertHostlessImageKept(): void
    {
        $storedID = (int)($this->original['imageID'] ?? 0);
        if ($storedID < 1 || '' === trim((string)($this->original['tokenHash'] ?? ''))) {
            return;
        }
        $Stored = new Image($storedID);
        if (!$Stored->wasFound() || ImagingEngine::WIM === $Stored->get('engine')) {
            throw new \InvalidArgumentException(
                _('The image of a WIM deploy to an unregistered computer cannot be changed. Cancel the task and start the deploy again.'),
                400
            );
        }
    }
    /**
     * Stores the task, refusing one with neither a host nor a boot token.
     *
     * A stored task of an edition stays a unicast deploy, or gets another
     * image (#3571).
     *
     * @return bool|object
     */
    public function save()
    {
        if (!$this->_hasHostOrToken()) {
            self::debug(
                sprintf(
                    '%s: %s: %s: hostID',
                    _('Failed'),
                    _('Error'),
                    _('Required database field is empty')
                )
            );
            return false;
        }
        if ((int)$this->get('id') > 0) {
            if ((int)($this->original['capturePathID'] ?? 0) > 0) {
                foreach (['storagenodeID', 'storagegroupID', 'imageID'] as $field) {
                    if (isset($this->dirty[$field])
                        && (int)$this->get($field) !== (int)($this->original[$field] ?? 0)
                    ) {
                        throw new \RuntimeException(_('The node, group and image of a pinned capture cannot be changed'));
                    }
                }
            }
            // Another image is another task: it uses the index of that image.
            if (isset($this->dirty['imageID'])
                && (int)$this->get('imageID') !== (int)($this->original['imageID'] ?? 0)
            ) {
                $this->_assertHostlessImageKept();
                $this->clearEdition();
            }
            if (isset($this->dirty['typeID'])) {
                WimEdition::assertTaskType($this, new TaskType($this->get('typeID')));
            }
        }
        if ((int)$this->get('id') < 1
            || isset($this->dirty['typeID'])
            || isset($this->dirty['imageID'])
            || isset($this->dirty['hostID'])
            // The WIM creation rule reads these too (#3029 U5), so an edit
            // of a stored task cannot add what creation refuses.
            || isset($this->dirty['firmwareFirst'])
            || isset($this->dirty['tokenHash'])
        ) {
            $type = new TaskType($this->get('typeID'));
            if (ArchiveUnicast::selected($this)) {
                ArchiveUnicast::assertTaskType((int)$this->get('typeID'));
            } elseif ($type->isImagingTask() || $type->isMulticast()) {
                $hostID = (int)$this->get('hostID');
                $Host = $hostID > 0 ? new Host($hostID) : null;
                $imageID = (int)$this->get('imageID');
                if ($imageID < 1 && $Host) {
                    $imageID = (int)$Host->get('imageID');
                }
                // A task of an archived session is judged by the engine
                // recorded with that generation, not the Current one. Only
                // when the task deploys the session's own image.
                $sessionID = $type->isMulticast() ? (int)$this->get('multicastSessionID') : 0;
                $session = $sessionID > 0 ? new MulticastSession($sessionID) : null;
                if ($session && null !== $session->archiveGeneration()
                    && $imageID === (int)$session->get('image')
                ) {
                    $session->assertEngineAllowed();
                } else {
                    // A WIM task needs a registered host, or the boot token
                    // of a new deploy with no host (#3029 U5, #3576), and the
                    // WinPE script has no firmware-first step.
                    ImagingEngine::assertTaskAllowed(
                        new Image($imageID),
                        (int)$type->get('id'),
                        (bool)$type->isMulticast(),
                        $Host && $Host->isValid() && !$Host->get('pending')
                            && '' === trim((string)$this->get('tokenHash')),
                        (bool)$this->get('firmwareFirst'),
                        (bool)$type->isCapture(),
                        $this->_isNewBootTokenTask(),
                        $Host ? (int)$Host->get('hardwareModelID') : 0
                    );
                    // Only a new task: a stored one is still saved, so it can
                    // be canceled after its media is gone (#3973).
                    if ((int)$this->get('id') < 1) {
                        $Image = new Image($imageID);
                        ImagingEngine::assertWimMedia($Image);
                        if ($type->isMulticast()) {
                            StoragePaths::assertMulticast($Image, (int)$this->get('storagegroupID'));
                        } elseif (!$type->isCapture()) {
                            StoragePaths::assertDeployable($Image, (int)$this->get('storagegroupID'), (int)$this->get('storagenodeID'));
                        }
                    }
                }
            }
        }
        if ((int)$this->get('id') < 1) {
            $this->set('imageScriptPlan', null);
            $type = new TaskType($this->get('typeID'));
            if ($type->isDeploy() || $type->isMulticast()) {
                $imageID = (int)$this->get('imageID');
                $hostID = (int)$this->get('hostID');
                if ($imageID < 1 && $hostID > 0) {
                    $imageID = (int)(new Host($hostID))->get('imageID');
                }
                $sessionID = (int)$this->get('multicastSessionID');
                $session = $type->isMulticast() && $sessionID > 0 ? new MulticastSession($sessionID) : null;
                if (null !== $session) {
                    $imageID = (int)$session->get('image');
                }
                $image = new Image($imageID);
                if ($image->isValid()
                    && (\FOG\Util\ImagingEngine::WIM !== $image->get('engine')
                        || ArchiveUnicast::selected($this)
                        || (null !== $session && null !== $session->archiveGeneration()))
                ) {
                    $plan = \FOG\Util\ImagePostDownloadScripts::snapshot($image);
                    if (null !== $plan) {
                        $this->set('imageID', (int)$image->get('id'));
                        $this->set('imageScriptPlan', $plan);
                    }
                }
            }
        }
        return parent::save();
    }
    /**
     * Returns the host object.
     *
     * @return object
     */
    public function getHost()
    {
        return $this->get('host');
    }
    /**
     * Returns the storage group object.
     *
     * @return object
     */
    public function getStorageGroup()
    {
        return new StorageGroup($this->get('storagenode')->get('storagegroupID'));
    }
    /**
     * Returns the storage node object.
     *
     * @return object
     */
    public function getStorageNode()
    {
        return $this->get('storagenode');
    }
    /**
     * Read the admitted capture node and set its transient transport roots.
     * The node registration itself still describes the legacy store.
     */
    public function pinnedCaptureNode(): StorageNode
    {
        $node = new StorageNode((int)$this->get('storagenodeID'));
        if (!$this->isCapture() || !$node->isValid()
            || 1 !== (int)$node->get('isEnabled')
            || (int)$node->get('storagegroupID') !== (int)$this->get('storagegroupID')
        ) {
            throw new \RuntimeException(_('The node of the pinned capture is unavailable.'));
        }
        $pool = StoragePaths::capturePool(
            (int)$node->get('id'),
            (int)$this->get('capturePathID'),
            FosTlsPin::ownsHost((string)$node->get('ip'))
        );
        $node->set('path', $pool['path']);
        $node->set('ftppath', $pool['ftppath']);
        return $node;
    }
    /**
     * Adds the size of one captured partition to the sizes of this capture.
     *
     * The list holds one entry per partition, each closed by a colon. The
     * database reads, checks and appends in one UPDATE, so two reports at once
     * both land. A size the list already holds changes nothing: FOS sends the
     * same size with each report of a partition.
     *
     * The image gets the list at the checkout, with the new files (#4188).
     * Until then its size describes the files it has. A capture that checked
     * in before the upgrade has NULL here, and its sizes go to the image.
     *
     * @param string $size the partition size FOS reported
     *
     * @return void
     */
    public function addCapturedSize(string $size): void
    {
        $id = (int)$this->get('id');
        $append = function (string $table, string $column, string $where, array $ids) use ($size): void {
            // The size is bound under two names: a native prepare refuses one
            // name used twice.
            self::$DB->query(
                "UPDATE `$table` SET `$column` = CONCAT(`$column`, "
                . "IF(`$column` = '' OR RIGHT(`$column`, 1) = ':', '', ':'), "
                . ":size, ':') "
                . "WHERE $where "
                . "AND LOCATE(CONCAT(':', :entry, ':'), CONCAT(':', `$column`, ':')) = 0",
                [],
                [':size' => $size, ':entry' => $size] + $ids
            );
        };
        $append('tasks', self::CAPTURED_SIZE_COLUMN, '`taskID` = :id', [':id' => $id]);
        if (self::$DB->affectedRows() > 0) {
            return;
        }
        // The list holds the size, or it is NULL. Only NULL goes on.
        $append(
            'images',
            'imageSize',
            '`imageID` = :id AND EXISTS (SELECT 1 FROM `tasks` WHERE `taskID` = :task'
            . ' AND `' . self::CAPTURED_SIZE_COLUMN . '` IS NULL)',
            [':id' => (int)$this->get('imageID'), ':task' => $id]
        );
    }
    /**
     * The sizes that addCapturedSize() collected, as the database has them.
     *
     * @throws \RuntimeException when they cannot be read
     *
     * @return string|null null when the capture checked in before the upgrade
     */
    public function capturedSize(): ?string
    {
        $rows = self::$DB->query(
            'SELECT `' . self::CAPTURED_SIZE_COLUMN . '` FROM `tasks` WHERE `taskID` = :id',
            [],
            [':id' => (int)$this->get('id')]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!empty(self::$DB->error)) {
            throw new \RuntimeException(_('Could not read the partition sizes of this capture.'));
        }
        return $rows[0][self::CAPTURED_SIZE_COLUMN] ?? null;
    }

    /**
     * Returns the image object.
     *
     * @return object
     */
    public function getImage()
    {
        return $this->get('image');
    }
    /**
     * Returns the task type object.
     *
     * @return object
     */
    public function getTaskType()
    {
        return $this->get('type');
    }
    /**
     * The Kernel Arguments of this task's type, read once per type (#3759).
     *
     * load() joins the type, so a loaded task needs no query here. The type
     * is read when typeID was set after the load, or on a task that was not
     * loaded. A type that is gone has no arguments: only the id answers then.
     *
     * @return string
     */
    protected function typeArgs(): string
    {
        $typeID = (int)$this->get('typeID');
        if (!isset($this->_typeArgs[$typeID])) {
            $Type = $this->getTaskType();
            if (!$Type instanceof TaskType || (int)$Type->get('id') !== $typeID) {
                $Type = new TaskType($typeID);
            }
            $this->_typeArgs[$typeID] = (string)$Type->get('kernelArgs');
        }
        return $this->_typeArgs[$typeID];
    }
    /**
     * Returns the the type text
     *
     * @return string
     */
    public function getTaskTypeText()
    {
        return $this->getTaskType()->get('name');
    }
    /**
     * Returns the task state object.
     *
     * @return object
     */
    public function getTaskState()
    {
        return $this->get('state');
    }
    /**
     * Returns the state text.
     *
     * @return string
     */
    public function getTaskStateText()
    {
        return $this->getTaskState()->get('name');
    }
    /**
     * Returns if the task is forced or not.
     *
     * @return bool
     */
    public function isForced()
    {
        return (bool) ($this->get('isForced') > 0);
    }
    /**
     * Returns if the task is a debug or not.
     *
     * @return bool
     */
    public function isDebug()
    {
        return (bool) (parent::isDebug()
            || $this->get('isDebug'));
    }
}
