<?php
/**
 * The queue handling system for FOG's checkin/checkout processes.
 *
 * PHP version 7.4+
 *
 * @category TaskQueue
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\TaskHandling;

use FOG\Agent\DirectoryJoin;
use FOG\Audit\Audit;
use FOG\Boot\ClientCapture;
use FOG\Boot\SecureBootState;
use FOG\Boot\UbootTftpSync;
use FOG\Db\PDODB;
use FOG\Exception\DeployRefused;
use FOG\Exception\ImageProtected;
use FOG\Items\Host;
use FOG\Items\HostImagingRate;
use FOG\Items\Image;
use FOG\Items\ImageArchive;
use FOG\Items\MulticastSession;
use FOG\Items\MulticastSessionAssociation;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\HostManager;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentToken;
use FOG\Net\UploadToken;
use FOG\Net\ReportToken;
use FOG\Router\Route;
use FOG\Service\MulticastManager;
use FOG\Service\NodeWrites;
use FOG\Util\ArchiveUnicast;
use FOG\Util\CaptureFacts;
use FOG\Util\DeployPolicy;
use FOG\Util\FirmwareAfterDeploy;
use FOG\Util\FirmwareApproval;
use FOG\Util\FirmwareCompliance;
use FOG\Util\FirmwareHold;
use FOG\Util\FirmwareObservation;
use FOG\Util\ImageSource;
use FOG\Util\Mailer;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;
use FOG\Util\WimImport;
use FOG\Webhook\Outbox;
use FOG\Util\ImagingEngine;

/**
 * The queue handling system for FOG's checkin/checkout processes.
 *
 * @category TaskQueue
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TaskQueue extends TaskingElement
{
    /**
     * End a registered Firmware Update task with its FOS result (#4245).
     * A repeat can acknowledge its own terminal state even if the host now
     * has a different task. The current report token still has to match.
     */
    public static function checkoutFirmwareUpdate(bool $refused): int
    {
        if (NodeWrites::active()) {
            return 403;
        }
        $id = filter_input(INPUT_POST, 'taskid', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $result = filter_input(INPUT_POST, 'firmware_result');
        $token = ReportToken::posted();
        $text = TaskError::_sanitize((string)filter_input(INPUT_POST, 'firmware_text'));
        if (!$id || !in_array($result, ['complete', 'warning', 'failed'], true)
            || $refused !== ('failed' === $result)
            || ('complete' !== $result && '' === $text)
        ) {
            return 400;
        }
        try {
            self::getHostItem(false);
        } catch (\Exception $e) {
            return 403;
        }
        $task = new Task($id);
        if (!$task->isValid() || !self::$Host->isValid()
            || (int)$task->get('hostID') !== (int)self::$Host->get('id')
            || (int)$task->get('typeID') !== TaskType::FIRMWARE_UPDATE
            || self::$Host->isMaintenanceOnly()
            || '' !== ReportToken::refusalForHash((string)$task->get('reportTokenHash'), $token)
        ) {
            return 403;
        }
        $state = (int)($refused ? TaskState::getFailedState() : TaskState::getCompleteState());
        $current = (int)$task->get('stateID');
        if ($current !== $state && $current !== (int)TaskState::getProgressState()) {
            return 409;
        }
        if ($current !== $state) {
            $wire = $refused ? Outbox::TASK_FAILED : Outbox::TASK_COMPLETED;
            $fields = $refused ? [] : ['pct' => 100, 'percent' => 100];
            $type = $refused ? TaskLog::TYPE_ERROR : TaskLog::TYPE_WARNING;
            $ended = $task->endOnce($state, $wire, $fields, static function () use ($task, $token, $result, $text, $type): void {
                if ('' !== ReportToken::refusalForHash((string)$task->get('reportTokenHash'), $token)
                    || !TaskLog::recordState($task, 'complete' === $result ? $text : '')
                    || ('complete' !== $result && !TaskError::_logRow($task, $type, $text))
                ) {
                    throw new \PDOException('Could not record the firmware checkout.');
                }
            });
            if (null === $ended) {
                return 500;
            }
            if (!$ended) {
                // A competing request won. Only the same task and result
                // can be acknowledged as a successful retry.
                $task = new Task($id);
                if ('' !== ReportToken::refusalForHash((string)$task->get('reportTokenHash'), $token)) {
                    return 403;
                }
                if ((int)$task->get('stateID') !== $state) {
                    return 409;
                }
            } else {
                // One guard for each step, as in checkout(): a TFTP fault
                // must not cost the audit row or the notification.
                $label = BootToken::label($task, self::$Host);
                if ('complete' !== $result) {
                    self::_afterCommit(_('Task ended; the firmware result is not in fosreports.log'), static function () use ($task, $type, $label, $text): void {
                        TaskError::logLine($task, $type, $label, $text);
                    });
                }
                self::_afterCommit(_('Task ended; its end was not announced'), static function () use ($task, $refused, $label, $text, $id): void {
                    if ($refused) {
                        TaskError::afterFailure($task, $label, $text);
                        return;
                    }
                    Audit::record([
                        'type' => 'task.complete',
                        'authSource' => Audit::SOURCE_ANONYMOUS,
                        'subjectType' => 'task',
                        'subjectID' => $id,
                        'subjectLabel' => $label,
                        'renderable' => 1,
                    ]);
                    self::$HookManager->processEvent(
                        'HOST_TASKING_COMPLETE',
                        ['Host' => &self::$Host, 'Task' => &$task]
                    );
                });
                self::_afterCommit(_('Task ended; the U-Boot files of the host were not removed'), static function () use ($task): void {
                    UbootTftpSync::remove($task->getHost());
                });
            }
        }
        if (!$refused) {
            self::_sendShutdownHeader($task);
        }
        return 200;
    }

    /**
     * What FOS says that this capture stored, checked, or null (#4025).
     * checkout() sets it and _moveUpload() stores it. Display only.
     *
     * @var array|null
     */
    private $_captureFacts = null;
    private $captureOS = null;
    /**
     * Idempotent completion ack.
     *
     * A client may post its completion (Post_Stage2/Post_Stage3) after the
     * server has already moved the task to Complete: a retry whose first
     * checkout succeeded but whose reply was lost, or a task closed from the
     * UI. With no active task the normal flow throws "No Active Task found"
     * and the client loops on that error even though imaging actually
     * succeeded. (MulticastManager used to cause this on every multicast by
     * completing the tasks the moment udp-sender exited. It now leaves them
     * for the client's own checkout -- see MulticastSession::complete().)
     *
     * If the host's most recent matching-type task is already in the Complete
     * state and was checked in recently, reply with '##' (the success token
     * the client waits for) and stop. Genuinely canceled tasks move to the
     * Canceled state - not Complete - so real cancellations still fall
     * through and error exactly as before.
     *
     * A client that posts taskid= is answered for that task and no other: it
     * must be a Complete task of this host, however long ago it checked in.
     *
     * Must be static: it is called before TaskQueue is constructed, because
     * the constructor (TaskingElement) echoes the "No Active Task" error and
     * exits before checkout() can ever run.
     *
     * @return void
     */
    public static function ackIfAlreadyComplete()
    {
        $type = trim((string)filter_input(INPUT_POST, 'type'));
        if (!$type) {
            $type = trim((string)filter_input(INPUT_GET, 'type'));
        }
        $requested = self::requestParam('taskid');
        if (null !== $requested && (!is_string($requested) || !preg_match('/\A[1-9][0-9]*\z/', $requested))) {
            return;
        }
        $asked = $requested ?? '';
        // Post_Wipe.php has no type, so there only a named task is looked for.
        $imaging = $type === 'up' || $type === 'down';
        if (!$imaging && '' === $asked) {
            return;
        }
        // The token variant, for a hostless deploy: the newest Complete task
        // with this token and MAC. Only a deploy has one ('down'). With no
        // token the host flow below runs as it always has.
        $token = BootToken::posted();
        if (BootToken::isToken($token)) {
            try {
                self::getHostItem(false, false, true);
            } catch (\Exception $e) {
                // The constructor of TaskingElement runs next, looks the
                // computer up itself and answers the error.
                return;
            }
            $done = 'down' === $type
                ? BootToken::completedTask(self::$postedMacs, $token, $asked)
                : null;
            // The computer can be registered by now. Its own firmware task
            // must not change how this deploy ends.
            self::$Host = new Host();
            if (null !== $done) {
                self::_sendShutdownHeader($done);
                echo '##';
                exit;
            }
            // The report is about the token's own task. A task of the host
            // with this MAC must not answer it (#3877), also when the token's
            // task is deleted (#3898): checkout() takes the task or refuses.
            return;
        }
        try {
            self::getHostItem(false);
        } catch (\Exception $e) {
            // The constructor of TaskingElement answers the error, as above.
            return;
        }
        // A temporary maintenance host was found by its MAC only here. Its
        // answers need the boot proof. MaintenanceInventory::requireProof()
        // checks it next, in the constructor of TaskingElement.
        if (!self::$Host->isValid() || self::$Host->isMaintenanceOnly()) {
            return;
        }
        // Only pre-acknowledge when the host has NO live in-progress task.
        // That is exactly the multicast slow-client window this guard exists
        // for (the server already completed the task). If an active task is
        // present (e.g. a same-day re-image of the host), bail and let the
        // real checkout() run, or it would be skipped and the image never
        // moved out of dev/.
        // A client that names its task is answered for that task alone, also
        // while a newer one waits (#4576).
        $newer = self::$Host->get('task')->isValid();
        if ($newer && '' === $asked) {
            return;
        }
        $find = [
            'hostID' => self::$Host->get('id'),
            'stateID' => self::getCompleteState(),
        ];
        if ($imaging) {
            $find['typeID'] = ($type === 'up')
                ? TaskType::captureIDs()
                : TaskType::deployIDs();
        }
        $taskIDs = Route::getIds('task', $find);
        if ('' !== $asked) {
            $taskIDs = array_intersect(array_map('strval', $taskIDs ?: []), [$asked]);
        }
        // Latest completed task wins; ids increase over time.
        $taskID = (int)@max($taskIDs ?: [0]);
        if ($taskID < 1) {
            return;
        }
        $Task = new Task($taskID);
        if (!$Task->isValid()) {
            return;
        }
        // A named task cannot be mistaken for another one, so it needs no bound.
        if ('' === $asked) {
            // Asked of validDate() rather than compared to a literal. It is
            // falsy for '', for NULL and for BOTH spellings of the zero date,
            // which an upgraded server carries until schema step 344 has run --
            // the reason this was two comparisons and not one.
            $checkin = trim((string)$Task->get('checkInTime'));
            if (!self::validDate($checkin)) {
                return;
            }
            try {
                $elapsed = self::niceDate()->getTimestamp()
                    - self::niceDate($checkin)->getTimestamp();
            } catch (\Exception $e) {
                // The age of the task is not known, so it may be a stale one.
                // The constructor of TaskingElement answers instead.
                return;
            }
            // Bound to one day so a stale prior task of the same type can't be
            // mistaken for the one that just completed.
            if ($elapsed < 0 || $elapsed > 86400) {
                return;
            }
        }
        // With a newer task waiting, the end of the old one is not the last word
        // about this machine: its kernel line decides, as with an older server.
        if ($newer) {
            echo '##';
            exit;
        }
        self::_sendShutdownHeader($Task);
        echo '##';
        exit;
    }
    /**
     * Give a lost firmware refusal again (#3148).
     *
     * The refusal ends the task, so a FOS that lost the answer finds no active
     * task and waits forever. Only the token of the refused boot gets the
     * reason. Every other caller falls through and is answered as before.
     *
     * Static for the reason ackIfAlreadyComplete() is.
     *
     * @return void
     */
    public static function repeatFirmwareRefusal()
    {
        $token = ReportToken::posted();
        if ('admit' !== (string)self::requestParam('firmware_verification')
            || '' === $token
            || BootToken::isToken(BootToken::posted())
        ) {
            return;
        }
        try {
            self::getHostItem(false);
            $reason = FirmwareObservation::refusedReason((int)self::$Host->get('id'), $token);
        } catch (\Exception $e) {
            return;
        }
        if ('' !== $reason) {
            echo \Initiator::e('##@FAIL ' . $reason);
            exit;
        }
    }
    /**
     * Send the X-FOG-Shutdown header for a completed task (#2286).
     *
     * FOS reads the header from the completion reply and uses it at the end
     * of the task, unless the kernel line carries shutdownforced=1. The
     * column is a char(1) that can hold '', '0' or '1'.
     *
     * An empty flag sends no header, so FOS keeps its kernel line, as with
     * an older server. Every change an admin makes writes '0' or '1'. A task
     * made before the server update has '' even when its line carries
     * shutdown=1 without shutdownforced=1, and a '0' would reboot it.
     *
     * @param Task $Task the task that completed
     *
     * @return void
     */
    private static function _sendShutdownHeader($Task)
    {
        if (headers_sent()) {
            return;
        }
        foreach (self::_finalActionHeaders($Task) as $name => $value) {
            header($name . ': ' . $value);
        }
    }
    /**
     * The headers that tell FOS how a completed task ends.
     *
     * A firmware update queued behind a deploy (#3147) carries the shutdown
     * flag now. The deploy answers 0, so the host does not power off with
     * that task still open, and X-FOG-Next tells FOS to run it in this boot.
     * An older FOS ignores that header and reboots into the task.
     *
     * @param Task $Task the task that completed
     *
     * @return array header name => value
     */
    private static function _finalActionHeaders($Task): array
    {
        if (FirmwareAfterDeploy::isQueued($Task, self::$Host)) {
            return ['X-FOG-Shutdown' => '0']
                + (FirmwareAfterDeploy::sameBoot() ? ['X-FOG-Next' => 'firmware'] : []);
        }
        $flag = trim((string)$Task->get('shutdown'));
        return '' === $flag ? [] : ['X-FOG-Shutdown' => $flag ? '1' : '0'];
    }
    /**
     * The answer for a check-in whose task ended while the request ran, by a
     * cancel for example (#3436). FOS waits on it, as it does when it checks
     * in after the cancel.
     *
     * @return \Exception
     */
    private function _taskEnded()
    {
        $hostless = $this->Task->isHostless();
        return self::noActiveTask(
            $hostless ? '' : self::$Host->get('name'),
            $hostless ? $this->Task->get('mac') : self::$Host->get('mac')
        );
    }
    /**
     * Takes the firmware step off a deploy that FOG_FIRMWARE_WITH_DEPLOY
     * flagged (#3147). The reason goes to the task log with the save, so it
     * is logged once.
     *
     * @param string $reason Why the deploy goes on without firmware updates.
     *
     * @return bool|null As Task::saveLive().
     */
    private function _dropFirmware(string $reason, array $fields = [], ?callable $also = null)
    {
        return $this->Task->saveLive(
            ['firmwareFirst' => 0, 'firmwareBySetting' => 0] + $fields,
            function () use ($reason, $also) {
                if (null !== $also) {
                    $also();
                }
                TaskError::_logRow(
                    $this->Task,
                    TaskLog::TYPE_WARNING,
                    sprintf(
                        _('This deploy skips the firmware updates: %s'),
                        $reason
                    )
                );
            }
        );
    }
    /**
     * The session of a multicast task.
     *
     * @throws \Exception when it has none
     *
     * @return MulticastSession
     */
    private function _multicastSession(): MulticastSession
    {
        $Session = new MulticastSession(
            self::minId(Route::getIds('multicastsessionassociation', ['taskID' => $this->Task->get('id')], 'msID'))
        );
        if (!$Session->isValid()) {
            throw new \Exception(_('Invalid Multicast Session'));
        }
        return $Session;
    }
    /**
     * The check-in for the firmware step of a multicast deploy (#3147).
     *
     * The host does not join its session here: it can take long, and it can
     * reboot for a capsule. Session and join are untouched until the host
     * checks in again without `fwstage`. The task goes in progress, because
     * FirmwareCache and HostFirmware serve only such a task. The step never
     * waits for the firmware window or limit: the session would not wait
     * with it.
     *
     * @throws \Exception when the task ended or could not be saved
     *
     * @return string the answer for FOS
     */
    private function _firmwareStage(?callable $prepare = null): string
    {
        $stage = (int)$this->Task->get('firmwareStage');
        $answer = '##@GO';
        $start = [
            'stateID' => self::getProgressState(),
            'checkInTime' => self::niceDate()->format('Y-m-d H:i:s'),
            'firmwareStage' => FirmwareApproval::STAGE_RUNNING
        ];
        if (FirmwareApproval::STAGE_JOINED === $stage) {
            if (null === $prepare) {
                return '##@GO nofirmware';
            }
            // The exception of checkIn(): a host of a stream that has ended
            // gets in until the next one transfers. The session can be
            // Complete, so this comes before takesHosts(). The stage and the
            // check-in time stay, because checkIn() asks the same at admit.
            $Session = $this->_multicastSession();
            if (!$Session->isFromEarlierStream($this->Task) || $Session->isTransferring()) {
                throw new \RuntimeException('##@FAIL ' . _('This computer has already joined the multicast session.'));
            }
            if (!$this->Task->saveLive(['stateID' => self::getProgressState()], $prepare)) {
                throw $this->_taskEnded();
            }
            return '##@VERIFY nofirmware';
        }
        if (null !== $prepare && !$this->_multicastSession()->takesHosts()) {
            throw new \RuntimeException('##@FAIL ' . _('The multicast session is no longer accepting participants.'));
        }
        if (!FirmwareApproval::isFirmwareFirst($this->Task)) {
            if (null === $prepare) {
                return '##@GO nofirmware';
            }
            if (!$this->Task->saveLive($start, $prepare)) {
                throw $this->_taskEnded();
            }
            return '##@VERIFY nofirmware';
        }
        $saved = null;
        $Session = $this->_multicastSession();
        if (FirmwareApproval::STAGE_RUNNING !== $stage
            && !$Session->takesHosts()
        ) {
            // The host is too late already, so it updates nothing. The stage
            // makes the check-in that follows fail the task with the reason.
            // Without the flag, a lost answer is given again.
            $answer = '##@GO nofirmware';
            $saved = $this->Task->saveLive([
                'stateID' => self::getProgressState(),
                'checkInTime' => self::niceDate()->format('Y-m-d H:i:s'),
                'firmwareFirst' => 0,
                'firmwareBySetting' => 0,
                'firmwareStage' => FirmwareApproval::STAGE_RUNNING
            ]);
        } elseif (FirmwareApproval::STAGE_RUNNING !== $stage) {
            // A host back from a capsule reboot is never held.
            try {
                FirmwareHold::assertMayStart($this->Task);
                $saved = $this->_startFirmware($start, $prepare);
            } catch (\Exception $e) {
                if (0 !== strpos($e->getMessage(), FirmwareHold::PREFIX)) {
                    throw $e;
                }
                $answer = '##@GO nofirmware';
                $saved = $this->_dropFirmware(
                    substr($e->getMessage(), strlen(FirmwareHold::PREFIX)),
                    null === $prepare ? [] : $start,
                    $prepare
                );
            }
        } else {
            $saved = $this->Task->saveLive($start, $prepare);
        }
        if (false === $saved) {
            throw $this->_taskEnded();
        }
        if (!$saved) {
            throw new \Exception(_('Failed to update Task'));
        }
        return null === $prepare ? $answer : str_replace('##@GO', '##@VERIFY', $answer);
    }
    /**
     * Save the start of a firmware task.
     *
     * A write grant of a temporary host shares the firmware limit (#3146).
     * With those updates on, the limit is read again and the start is saved
     * under one lock, so two hosts cannot take the last place. Only these
     * two run under it: the node checks of a check-in can wait on the
     * network, and would hold every other firmware check-in.
     *
     * @param array $fields the fields that start the task
     * @param callable|null $also a database write in the same start transaction
     *
     * @throws \Exception the hold message when the task must wait
     *
     * @return bool|null as Task::saveLive()
     */
    private function _startFirmware(array $fields, ?callable $also = null)
    {
        if (!MaintenanceInventory::enabled(MaintenanceInventory::UPDATE)) {
            return $this->Task->saveLive($fields, $also);
        }
        $saved = null;
        if (!FirmwareHold::withMaintenanceAdmission(function () use ($fields, $also, &$saved): void {
            FirmwareHold::assertMayStart($this->Task);
            $saved = $this->Task->saveLive($fields, $also);
        })) {
            throw new \Exception(FirmwareHold::PREFIX . _('Firmware admission is busy; retry in a moment.'));
        }
        return $saved;
    }
    /**
     * Handles task checkin
     *
     * @throws Exception
     * @return void
     */
    public function checkIn()
    {
        $phase = '';
        $report = '';
        $firmwareRefusal = '';
        $captureOwner = 0;
        $captureOS = null;
        try {
            // FOS or the FOG WinPE script (#3029): a WIM task checks in only
            // for the WinPE runner, a Partclone task only for FOS.
            $runner = ImagingEngine::RUNNER_FOS;
            $archive = null;
            if ($this->imagingTask) {
                $runner = ImagingEngine::runnerFromRequest();
                if (ArchiveUnicast::selected($this->Task)) {
                    ArchiveUnicast::assertRunner($runner);
                    $this->StorageNode = $this->Task->getStorageNode();
                    $archive = ArchiveUnicast::forTask($this->Task, $this->StorageNode);
                } elseif ($this->Task->isMulticast()
                    && null !== $this->_multicastSession()->archiveGeneration()
                ) {
                    ArchiveUnicast::assertRunner($runner);
                } else {
                    ImagingEngine::assertAllowed(
                        $this->Image,
                        $this->Task->isMulticast(),
                        $runner,
                        (bool)$this->Task->isCapture()
                    );
                    if (ImagingEngine::RUNNER_WINPE === $runner && !$this->Task->isCapture()) {
                        $Host = $this->Task->getHost();
                        $reason = ImagingEngine::wimFirmwareRefusal($Host ? (int)$Host->get('hardwareModelID') : 0);
                        if ('' !== $reason) {
                            throw new DeployRefused($reason);
                        }
                    }
                }
            }
            $minimums = $this->imagingTask ? FirmwareCompliance::deploymentMinimums($this->Task) : [];
            $prepare = null;
            if ($minimums) {
                $phase = (string)self::requestParam('firmware_verification');
                $report = (string)self::requestParam(ReportToken::FIELD);
                if (!in_array($phase, ['prepare', 'admit'], true)
                    || '' !== ReportToken::refusalForHash((string)$this->Task->get('reportTokenHash'), $report)
                ) {
                    echo '##@FAIL ' . _('This deployment requires a FOS build that can verify firmware and a current report token.');
                    return;
                }
                $taskID = (int)$this->Task->get('id');
                $hostID = (int)$this->Task->get('hostID');
                if ('admit' === $phase && $this->Task->isMulticast()
                    && FirmwareObservation::withAdmission($taskID, $hostID, $report, static function (): bool {
                        return true;
                    })
                ) {
                    echo '##@GO';
                    return;
                }
                if ('prepare' === $phase) {
                    $prepare = function () use ($taskID, $hostID, $report): void {
                        $log = function (): void {
                            if (!TaskLog::recordState($this->Task, FirmwareCompliance::reportMessage(FirmwareCompliance::PENDING))) {
                                throw new \RuntimeException('##@FAIL ' . _('Could not record pending firmware verification.'));
                            }
                        };
                        if (!FirmwareObservation::prepare($taskID, $hostID, $report, $log)) {
                            throw new \RuntimeException('##@FAIL ' . _('This boot cannot prepare firmware verification.'));
                        }
                    };
                    if ($this->Task->isMulticast()) {
                        echo $this->_firmwareStage($prepare);
                        return;
                    }
                }
            }
            // A multicast host updates its firmware before it joins (#3147).
            if ('1' === (string)self::requestParam('fwstage')
                && $this->Task->isMulticast()
                && !$minimums
            ) {
                echo $this->_firmwareStage();
                return;
            }
            /*
             * Read before taskCheckIn() moves it. A multicast task whose
             * state has already left the literal queued state has been
             * through this endpoint before, which is the only per-host
             * signal that the host is coming BACK to a session rather than
             * arriving at it. Note getQueuedStates() is range(0, 2) and so
             * includes the checked-in state -- "still queued" is not the
             * question being asked here.
             */
            $priorState = (int)$this->Task->get('stateID');
            // The firmware step moved the state too, and the host has not
            // joined (#3147).
            $fromFirmware = FirmwareApproval::STAGE_RUNNING === (int)$this->Task->get('firmwareStage');
            $MulticastSession = null;
            if ($this->imagingTask && $this->Task->isMulticast()) {
                $MulticastSession = $this->_multicastSession();
                $sessionImage = $MulticastSession->getImage();
                $archiveMulticast = null !== $MulticastSession->archiveGeneration();
                if ($archiveMulticast) {
                    $archive = $MulticastSession->archivedSource();
                } else {
                    ImagingEngine::assertAllowed($sessionImage, true, $runner);
                }
                // The session went on without this host. FOS stops on this
                // answer before it writes the disk, and reports it, so the
                // task fails with the reason (#3147).
                if ($fromFirmware && !$MulticastSession->takesHosts()) {
                    throw new \Exception(
                        '##@FAIL ' . _('The multicast session started before this computer joined it. The disk is not changed. Start a new deploy for this computer.')
                    );
                }
                // A session a site node sends (#2892): that node serves the
                // task, so it is the node the task records and the policy
                // check below reads.
                // siteNode() needs the node enabled too, as hostinfo.php,
                // TaskingElement and BootMenuBase do.
                $SiteNode = $MulticastSession->siteNode();
                if ($SiteNode) {
                    $this->StorageNode = $SiteNode;
                }
                // The hand-off (#2429): the session's master is the node the
                // stream and the image files come from. Checked before
                // taskCheckIn(), so a refused host keeps its state: the
                // rejoin rule below reads that state, and would otherwise
                // lock the host out once the master is verified and another
                // host gets in first.
                if (!$archiveMulticast && DeployPolicy::isRequired()) {
                    DeployPolicy::assertNodeVerified(
                        $sessionImage,
                        $this->StorageNode,
                        true
                    );
                }
                /*
                 * A host cannot rejoin a session that is already under
                 * way. udpcast binds a stream to a partition by nothing
                 * but position -- the Nth receiver gets the Nth stream
                 * -- so a host coming back part way through opens its
                 * FIRST receiver against whichever sender is running
                 * now, and is one or more streams out of step for the
                 * rest of the session. Since #1743 FOS refuses the
                 * mismatched stream by name rather than restoring it to
                 * the wrong partition, but by then it has laid the
                 * partition table. Refusing here costs the host
                 * nothing: fog.checkin blocks on this answer before
                 * fog.download touches the disk. Issue #1744.
                 *
                 * Both halves are required. The state alone would lock
                 * a host out after any transient failure later in this
                 * method, because taskCheckIn() below moves it before the
                 * rest can fail -- the client would retry forever against
                 * its own first attempt. A client count above zero says some
                 * host really did get through, which is what makes this
                 * a rejoin rather than a retry.
                 *
                 * Before taskCheckIn(), so a refused host keeps its state:
                 * its task stayed Checked In otherwise (#3464).
                 *
                 * A host of a stream that has ended is not a rejoin of the
                 * stream that another host has asked for since. It gets in
                 * until that one transfers.
                 *
                 * A host that comes from its firmware step has not joined
                 * yet (#3147).
                 */
                $begun = [
                    (int)self::getCheckedInState(),
                    (int)self::getProgressState()
                ];
                if (!$fromFirmware
                    && in_array($priorState, $begun, true)
                    && (int)$MulticastSession->get('clients') > 0
                    && !($MulticastSession->isFromEarlierStream($this->Task)
                    && !$MulticastSession->isTransferring())
                ) {
                    throw new \Exception(
                        _('This host has already joined this multicast session, which is now under way. A host cannot rejoin a session in progress. Cancel the task and re-create it once the current session has finished.')
                    );
                }
            }
            // The node that takes the upload, as at the checkout. Asked before the
            // upload, and before taskCheckIn(), so the task keeps its state while
            // the computer waits for an administrator (#4429).
            $CaptureNode = $BootNode = null;
            if ($this->imagingTask && $this->Task->isCapture()) {
                $captureID = (int)$this->Task->get('id');
                $receipt = ClientCapture::taskReceipt($captureID);
                $captureOwner = $receipt['user'];
                if ($captureOwner > 0) {
                    $owner = new \FOG\Items\User($captureOwner);
                    if ((string)$captureID !== (string)self::requestParam('clientcapture')
                        || '' !== ReportToken::refusalForHash(
                            (string)$this->Task->get('reportTokenHash'),
                            ReportToken::posted()
                        )
                        || !$owner->isValid()
                        || !ClientCapture::mayCapture(self::$Host, $owner)
                        || !ClientCapture::mayUseImage($this->Image, $owner, self::$Host)
                        || $receipt['fingerprint'] !== ClientCapture::fingerprint($this->Image)
                    ) {
                        echo '##@FAIL ' . _('The capture needs a compatible FOS boot and current capture authorization.');
                        return;
                    }
                }
                $osPhase = (string)self::requestParam('captureos');
                // As at the checkout: an image with an operating system needs
                // no report, also when a person turned the detection on while
                // this capture waited. A capture from the boot menu always
                // needs one.
                if ($captureOwner > 0
                    || ($this->Image->detectsOS() && (int)$this->Image->get('osID') < 1)
                    || '' !== $osPhase
                ) {
                    if (!in_array($osPhase, ['prepare', 'admit', 'choose'], true)
                        || ('choose' === $osPhase && $captureOwner === 0)
                        || $runner !== ImagingEngine::RUNNER_FOS
                        || (int)self::requestParam('capturetask') !== (int)$this->Task->get('id')
                    ) {
                        throw new \RuntimeException('##@FAIL ' . _('Choose an operating system on the image or use a compatible FOS build.'));
                    }
                    $captureOS = CaptureOSAdmission::authorize(
                        $this->Task,
                        $this->Image,
                        ReportToken::posted(),
                        (string)self::requestParam('capturesource'),
                        (string)self::requestParam('capturediskseq'),
                        'prepare' === $osPhase ? (string)self::requestParam('capturereport') : null,
                        false,
                        $captureOwner > 0,
                        'choose' === $osPhase ? (int)self::requestParam('capturechoice') : null
                    );
                    if (null === $captureOS || ('admit' === $osPhase && $captureOS['osID'] === 0)) {
                        throw new \RuntimeException('##@FAIL ' . _('Could not authorize the operating system for the selected capture disk. Choose it on the image or start a new capture.'));
                    }
                    if ('admit' !== $osPhase) {
                        if ($captureOS['osID'] === 0) {
                            $choices = [];
                            foreach ((array)Route::getList('os', [], 'AND', 'name') as $os) {
                                $choices[] = ['id' => (int)$os->id, 'name' => (string)$os->name];
                            }
                            echo '##@OS-CHOOSE ' . json_encode($choices, JSON_THROW_ON_ERROR);
                        } else {
                            echo '##@OS ' . $captureOS['osID'];
                        }
                        return;
                    }
                }
                // A capture into a storage pool stays on the node of that pool.
                if ((int)$this->Task->get('capturePathID') > 0) {
                    $this->StorageNode = $this->Task->pinnedCaptureNode();
                }
                $CaptureNode = $this->StorageNode;
                ImageSource::assertLandable($CaptureNode);
                $BootNode = $this->_otherBootNode($CaptureNode);
            }
            // The prepare step put this unicast task in progress, so it holds its
            // slot. Checked in again, it would go behind the next host.
            $holdsSlot = 'admit' === $phase
                && null === $MulticastSession
                && $priorState === (int)self::getProgressState();
            // A verifying multicast participant remains in its firmware stage
            // until the admission transaction commits its join.
            if (!($minimums && $MulticastSession) && !$holdsSlot && false === $this->Task->taskCheckIn()) {
                throw $this->_taskEnded();
            }
            // The firmware hold (#2457). After taskCheckIn(), so a held task
            // stays checked in, as a queued imaging task does. A task that
            // was already in progress (a host that rebooted mid-flash) is
            // never held. The hold delays a start; it stops nothing. A
            // multicast task asked in _firmwareStage().
            if (null === $MulticastSession
                && FirmwareHold::appliesTo($this->Task)
                && $priorState !== (int)self::getProgressState()
            ) {
                try {
                    FirmwareHold::assertMayStart($this->Task);
                } catch (\Exception $e) {
                    // #3147: a deploy that only the setting flagged never
                    // waits for the hold. It goes on without the firmware
                    // step: FirmwareCache refuses an unflagged task, so
                    // nothing is flashed.
                    if (0 !== strpos($e->getMessage(), FirmwareHold::PREFIX)
                        || 1 !== (int)$this->Task->get('firmwareBySetting')
                    ) {
                        throw $e;
                    }
                    $dropped = $this->_dropFirmware(
                        substr($e->getMessage(), strlen(FirmwareHold::PREFIX))
                    );
                    if (false === $dropped) {
                        throw $this->_taskEnded();
                    }
                    // A task that keeps its flag must wait.
                    if (!$dropped) {
                        throw $e;
                    }
                }
            }
            $fields = [];
            if ($this->imagingTask) {
                $method = ($this->Task->isCapture() || $this->Task->isMulticast())
                    ? 'getMasterStorageNode'
                    : 'getOptimalStorageNode';
                if ($MulticastSession) {
                    // The session takes this host with the last save below.
                    // The host keeps its own assigned image; the task and the
                    // session carry the image (#2213).
                } elseif ($this->Task->isForced() && (int)$this->Task->get('capturePathID') > 0) {
                    $this->StorageNode = $this->Task->pinnedCaptureNode();
                } elseif ($this->Task->isForced()) {
                    self::$HookManager->processEvent(
                        'TASK_GROUP',
                        [
                            'StorageGroup' => &$this->StorageGroup,
                            'Host' => &self::$Host
                        ]
                    );
                    $this->StorageNode = null;
                    self::$HookManager->processEvent(
                        'TASK_NODE',
                        [
                            'StorageNode' => &$this->StorageNode,
                            'Host' => &self::$Host
                        ]
                    );
                    // FOS mounted the node PXE boot chose, from `storage=`, and
                    // never asks again. Re-picking by load here would write a
                    // node the client does not use into the task (forums
                    // 18310). So keep the boot node while it is valid and
                    // enabled in the task's group, which must be one of the
                    // image's groups. A plugin's TASK_NODE still wins. Under
                    // Require Verified a boot node with no verified copy is
                    // refused below, not replaced: a pick here would not
                    // reach the client.
                    if (!$this->StorageNode || !$this->StorageNode->isValid()) {
                        $this->StorageNode = $this->_keptBootNode();
                    }
                    if (!$this->StorageNode || !$this->StorageNode->isValid()) {
                        // The image id steers the pick to a verified node
                        // under Require Verified (#2429); a capture takes
                        // the master and has none to steer.
                        $this->StorageNode = $this->Image
                            ->getStorageGroup()
                            ->{$method}(
                                $this->Task->isCapture()
                                    ? null
                                    : (int)$this->Image->get('id')
                            );
                    }
                    // The hand-off (#2429), for the boot node, a node a
                    // plugin supplied and a node picked here alike.
                    $this->_requireVerified();
                } else {
                    $this->StorageNode = self::nodeFail(
                        (int)$this->Task->get('capturePathID') > 0
                            ? $this->Task->pinnedCaptureNode()
                            : new StorageNode($this->Task->get('storagenodeID')),
                        self::$Host->get('id')
                    );
                    $nodeOk = $this->StorageNode instanceof StorageNode &&
                        $this->StorageNode->isValid();

                    if (!$nodeOk) {
                        $msg = sprintf(
                            '%s %s. %s %s.',
                            _('The node trying to be used is currently'),
                            _('unavailable'),
                            _('On reboot we will try to find a new node'),
                            _('automatically')
                        );
                        throw new \Exception($msg);
                    }
                    // The hand-off (#2429). The node is the one PXE boot
                    // recorded, and FOS mounted that node from `storage=`,
                    // so a check-in pick would not reach the client. An
                    // unverified node is refused here and the host retries;
                    // before the slot count, so a full node does not hide it.
                    $this->_requireVerified();
                    if (!$holdsSlot) {
                        $this->_waitForSlot();
                    }
                }
                // Before FOS uploads: the checkout would refuse it at the end.
                if ($this->Task->isCapture()) {
                    if ($captureOwner > 0
                        && (!\FOG\Auth\Authorization::objectInScope(
                            'storagenode',
                            (int)$this->StorageNode->get('id'),
                            $captureOwner
                        ) || !\FOG\Auth\Authorization::objectInScope(
                            'storagegroup',
                            (int)$this->StorageNode->get('storagegroupID'),
                            $captureOwner
                        ))
                    ) {
                        echo '##@FAIL ' . _('The capture storage target is outside the account site scope.');
                        return;
                    }
                    StoragePaths::assertCaptureStore($this->Image, $this->StorageNode, (int)$this->Task->get('capturePathID'));
                    // Only now: a computer that waits for a slot asks each 5
                    // seconds, and this signs in to two nodes (#4571).
                    if ($CaptureNode && $BootNode) {
                        $this->_assertSameDisk($CaptureNode, $BootNode, false);
                    }
                    // The sizes of an earlier boot of this task go. The image
                    // keeps its size until the checkout (#4188).
                    if (!ContentToken::exec(
                        'UPDATE `tasks` SET `' . Task::CAPTURED_SIZE_COLUMN . "` = '' WHERE `taskID` = :id",
                        [':id' => (int)$this->Task->get('id')]
                    )) {
                        throw new \Exception(_('Failed to update Task'));
                    }
                }
                $fields['storagenodeID'] = $this->StorageNode->get('id');
                // A capture keeps the node of its boot, also when a plugin's
                // TASK_NODE names another: FOS uploads to the boot node, and
                // the checkout asks for it (#4571).
                if ($this->Task->isCapture()) {
                    $BootNode = new StorageNode((int)$this->Task->get('storagenodeID'));
                    if ($BootNode->isValid()) {
                        $fields['storagenodeID'] = $BootNode->get('id');
                    }
                }
                $this->Task->set('storagenodeID', $fields['storagenodeID']);
                // The Warn line (#2429). Here, where the task starts, so a
                // host that waits in the queue does not write one on every
                // poll. Every unicast deploy, a boot-token deploy included,
                // starts through this method, and only Warn writes.
                if (!$this->Task->isCapture() && !$this->Task->isMulticast() && !ArchiveUnicast::selected($this->Task)) {
                    DeployPolicy::warnIfUnverified(
                        $this->Image,
                        $this->StorageNode,
                        'task ' . (int)$this->Task->get('id'),
                        $this->Task
                    );
                }
            }
            if (null !== $prepare) {
                $fields['stateID'] = self::getProgressState();
                $fields['checkInTime'] = self::niceDate()->format('Y-m-d H:i:s');
                $updates = FirmwareApproval::isFirmwareFirst($this->Task);
                $prepared = $updates && $priorState !== (int)self::getProgressState()
                    ? $this->_startFirmware($fields, $prepare)
                    : $this->Task->saveLive($fields, $prepare);
                if (!$prepared) {
                    throw $this->_taskEnded();
                }
                echo $updates ? '##@VERIFY' : '##@VERIFY nofirmware';
                return;
            }
            // Here rather than at the top of the method: a host waiting in
            // the queue calls checkIn() on every poll and throws above, so a
            // header written on entry would record one row per poll for the
            // whole wait. This is the point the task actually starts.
            Audit::record([
                'type' => 'task.start',
                'authSource' => Audit::SOURCE_ANONYMOUS,
                'subjectType' => 'task',
                'subjectID' => (int)$this->Task->get('id'),
                'subjectLabel' => BootToken::label($this->Task, self::$Host),
                'renderable' => 1
            ]);
            if ($fromFirmware) {
                $fields['firmwareStage'] = FirmwareApproval::STAGE_JOINED;
            } elseif ($MulticastSession
                && FirmwareApproval::isFirmwareFirst($this->Task)
                && FirmwareApproval::STAGE_JOINED !== (int)$this->Task->get('firmwareStage')
            ) {
                // An older FOS does not know the step. A newer one gives up
                // after ten tries.
                $this->_dropFirmware(
                    _('this computer did not start them before it joined the session. Its FOS version is too old for this, or its firmware check-in failed')
                );
            }
            $fields['stateID'] = self::getProgressState();
            $fields['checkInTime'] = self::niceDate()->format('Y-m-d H:i:s');
            // In the transaction of the task, whose row a cancel must take
            // first: the host joins its session before a cancel or not at
            // all. A canceled session stays canceled (#3436). A completed one
            // starts again: its host booted before its checkout, and needs a
            // new stream.
            $join = null === $MulticastSession
                ? null
                : static function () use ($MulticastSession) {
                    self::$DB->query(
                        'UPDATE `multicastSessions` SET'
                        . ' `msClients` = IF(`msClients` < 0, 1, `msClients` + 1),'
                        . ' `msState` = :progress'
                        . ' WHERE `msID` = :id AND `msState` <> :canceled',
                        [],
                        [
                            ':progress' => (int)self::getProgressState(),
                            ':canceled' => (int)self::getCancelledState(),
                            ':id' => (int)$MulticastSession->get('id')
                        ]
                    );
                    // No sender starts for that session, so the host must not
                    // start either. The throw takes the task save back.
                    if (self::$DB->affectedRows() < 1) {
                        throw new \PDOException('the multicast session is canceled or gone');
                    }
                };
            $deployment = null;
            if ($this->imagingTask && !$this->Task->isCapture()) {
                if (null !== $archive) {
                    $deployment = ['source' => 'archive', 'generation' => $archive['generation']];
                } else {
                    $image = null === $MulticastSession ? $this->Image : $sessionImage;
                    if ($image instanceof Image && $image->isValid()) {
                        $deployment = ['source' => 'current', 'generation' => (int)$image->get('generation')];
                    }
                }
            }
            // Only a committed admission can supply the generation to checkout.
            $firmwareMessage = '';
            $recordDeployment = !$this->imagingTask || $this->Task->isCapture() ? null : function () use ($deployment, $report, &$firmwareRefusal, &$firmwareMessage): void {
                $minimums = FirmwareCompliance::deploymentMinimums($this->Task);
                $status = FirmwareCompliance::NO_REQUIREMENT;
                if ($minimums) {
                    $verdict = FirmwareObservation::admit(
                        (int)$this->Task->get('id'),
                        (int)$this->Task->get('hostID'),
                        $report,
                        $minimums
                    );
                    $status = $verdict['status'];
                    // The name of a device that this computer did not report
                    // comes from the other computers of its model.
                    $reason = FirmwareCompliance::refusal(
                        $verdict,
                        FirmwareCompliance::UNKNOWN !== $status ? [] : FirmwareCompliance::deviceNames(
                            FirmwareCompliance::knownDevices((int)$this->Task->getHost()->get('hardwareModelID'))
                        )
                    );
                    if ('' !== $reason) {
                        $firmwareRefusal = FirmwareCompliance::reportMessage($status, $reason);
                        throw new \RuntimeException('##@FAIL ' . $reason);
                    }
                }
                $firmwareMessage = FirmwareCompliance::reportMessage($status);
                if (null !== $deployment && !TaskLog::recordState($this->Task, $firmwareMessage, $deployment)) {
                    throw new \PDOException('the deployment handoff was not logged');
                }
            };
            if (null === $MulticastSession
                && FirmwareHold::appliesTo($this->Task)
                && $priorState !== (int)self::getProgressState()
            ) {
                try {
                    $saved = $this->_startFirmware($fields, $recordDeployment);
                } catch (\Exception $e) {
                    Audit::markOutcome(Audit::FAILED, 'the firmware start was held or failed; it was not started');
                    throw $e;
                }
            } else {
                $saved = $this->Task->saveLive($fields, function () use ($join, $recordDeployment) {
                    if (null !== $recordDeployment) {
                        $recordDeployment();
                    }
                    if (null !== $join) {
                        $join();
                    }
                });
            }
            if (null === $saved) {
                Audit::markOutcome(Audit::FAILED, 'task save failed');
                throw new \Exception(_('Failed to update Task'));
            }
            if (!$saved) {
                Audit::markOutcome(
                    Audit::FAILED,
                    'The task had already ended; it was not started'
                );
                throw $this->_taskEnded();
            }
            if (null !== $captureOS && null === CaptureOSAdmission::authorize(
                $this->Task,
                $this->Image,
                ReportToken::posted(),
                $captureOS['disk'],
                $captureOS['sequence'],
                null,
                true,
                $captureOwner > 0
            )) {
                throw new \RuntimeException('##@FAIL ' . _('The capture source or its authorization changed.'));
            }
            if (null === $deployment) {
                $message = $firmwareMessage;
                if (null !== $captureOS && !$captureOS['auto'] && null !== $captureOS['detected']
                    && $captureOS['osID'] !== $captureOS['detected']['osID']
                ) {
                    $message = sprintf(
                        _('Image operating system: %1$s. Detected on the source: %2$s.'),
                        $this->Image->get('os')->get('name'),
                        $captureOS['detected']['name']
                    );
                }
                $logged = '' === $message
                    ? $this->taskLog()
                    : TaskLog::recordState($this->Task, $message);
                if (!$logged) {
                    throw new \Exception(_('Failed to update/create task log'));
                }
            }
            // HOST_CHECKIN listeners are about a host. A hostless task has
            // none, and the empty Host would hand them nothing to read.
            if (self::$Host->isValid()) {
                // Report once the task starts, so queue polls do not write.
                SecureBootState::recordFosObservation(self::$Host);
                self::$EventManager->notify(
                    'HOST_CHECKIN',
                    ['Host' => &self::$Host]
                );
            }
            // FOS read fwfirst=1 at boot and says so here. When the task does
            // not have the flag any more, the answer tells FOS to leave the
            // step out (#3147). An older FOS sends no fwfirst.
            if ('1' === (string)self::requestParam('fwfirst')
                && !FirmwareApproval::isFirmwareFirst($this->Task)
            ) {
                echo '##@GO nofirmware';
            } else {
                echo '##@GO';
            }
        } catch (DeployRefused $e) {
            // A refused unicast deploy has not started, whatever state it
            // came in with, and whichever check refused it: the hand-off or
            // the forced branch's own pick. Put it back to queued. Left
            // checked in, it would be counted in front of every later host
            // on the node (Task::getInFrontOfHostCount()); left in progress,
            // it would hold a slot (StorageNode::getUsedSlotCount()); and
            // each retry would refresh it. A multicast refusal runs before
            // taskCheckIn(), so its task was never moved.
            if ($this->imagingTask
                && !$this->Task->isMulticast()
                && !$this->Task->isCapture()
                && false === $this->Task->saveLive(['stateID' => self::getQueuedState()])
            ) {
                $e = $this->_taskEnded();
            }
            echo \Initiator::e($e->getMessage());
        } catch (\Exception $e) {
            if ('admit' === $phase && 0 === strpos($e->getMessage(), '##@FAIL ')) {
                $reason = substr($e->getMessage(), 8);
                Audit::markOutcome(Audit::FAILED, $reason);
                $this->_endFirmwareRefusal($report, $reason, '' === $firmwareRefusal ? $reason : $firmwareRefusal);
            }
            echo \Initiator::e(
                $e instanceof \PDOException ? self::databaseFault('check-in', $e) : $e->getMessage()
            );
        }
    }

    /**
     * End a refused attempt once, and do what follows a failed task.
     *
     * @param string $report the report token of the refused boot
     * @param string $answer the reason FOS gets, kept for a lost answer
     * @param string $reason the text for the task log
     *
     * @return void
     */
    private function _endFirmwareRefusal(string $report, string $answer, string $reason): void
    {
        $ended = false;
        try {
            $ended = $this->Task->endOnce(TaskState::getFailedState(), Outbox::TASK_FAILED, [], function () use ($report, $answer): void {
                $hash = (string)$this->Task->get('reportTokenHash');
                if ('' !== ReportToken::refusalForHash($hash, $report)) {
                    throw new \RuntimeException('The report token changed before the firmware refusal.');
                }
                // No text: logReport() writes the reason, in a row of its own.
                if (!TaskLog::recordState($this->Task)) {
                    throw new \RuntimeException('Could not record the firmware refusal.');
                }
                FirmwareObservation::refuse((int)$this->Task->get('id'), $hash, $answer);
                // Here, so that a stop after the commit leaves no failed host
                // in the session. afterFailure() then finds nothing to leave,
                // so the session counts the host once.
                $this->Task->leaveMulticastSession();
            });
        } catch (\PDOException $e) {
            Outbox::notSaved($e, _('The firmware refusal could not be recorded.'));
        } catch (\RuntimeException $e) {
            Audit::markOutcome(Audit::FAILED, $e->getMessage());
        }
        if (true !== $ended) {
            return;
        }
        // FOS reports the error after this answer, when the task has ended, so
        // TaskError takes none of these steps.
        try {
            UbootTftpSync::remove($this->Task->getHost());
            $label = BootToken::label($this->Task, self::$Host);
            TaskError::logReport($this->Task, TaskLog::TYPE_ERROR, $label, $reason);
            TaskError::afterFailure($this->Task, $label, $reason);
        } catch (\Throwable $e) {
            self::logFault('The steps after a firmware refusal did not finish: ' . $e->getMessage());
        }
    }
    /**
     * The node PXE boot recorded on the task, when check-in may keep it.
     *
     * The rule: the task's node is valid, it is in the enablednodes of the
     * task's own storage group, and that group is one of the image's
     * storagegroups.
     *
     * @return StorageNode|null the node to keep, null when the rule fails
     */
    private function _keptBootNode(): ?StorageNode
    {
        $BootNode = new StorageNode($this->Task->get('storagenodeID'));
        $BootGroup = new StorageGroup($this->Task->get('storagegroupID'));
        if ($BootNode->isValid()
            && $BootGroup->hasEnabledNode((int)$BootNode->get('id'))
            && in_array(
                (int)$BootGroup->get('id'),
                array_map('intval', (array)$this->Image->get('storagegroups')),
                true
            )
        ) {
            return $BootNode;
        }
        return null;
    }
    /**
     * The boot node of a capture, when it is not the node of the checkout.
     *
     * FOS uploads to the node that PXE boot recorded. The checkout takes the
     * first master of the group that is online. The two can differ when another
     * node became the master after the boot (#4429), or when the group has a
     * second master (#4571). This reads the database only.
     *
     * @param StorageNode $Node     The node of the checkout.
     * @param bool        $uploaded Whether FOS has uploaded, so at the checkout.
     *
     * @throws \Exception when the boot node cannot be used
     *
     * @return StorageNode|null Null when there is no other node to check.
     */
    private function _otherBootNode(StorageNode $Node, bool $uploaded = false): ?StorageNode
    {
        $BootNode = new StorageNode((int)$this->Task->get('storagenodeID'));
        $path = static function ($node): string {
            return rtrim((string)$node->get('path'), '/');
        };
        if ((int)$BootNode->get('id') === (int)$Node->get('id')
            || ((string)$BootNode->get('ip') === (string)$Node->get('ip')
            && $path($BootNode) === $path($Node))
        ) {
            return null;
        }
        if (StorageNode::usable((int)$BootNode->get('id'), $why)) {
            return $BootNode;
        }
        if (null === $why) {
            // No node was recorded, or it is deleted.
            return null;
        }
        // This computer gets no name of a broken node. The log has it.
        self::noteUnusableNode((int)$BootNode->get('id'), $why);
        throw new \Exception(
            $uploaded
                ? _('The image was not saved, because the storage node that has the upload cannot be used now. Repair that node, then capture this computer again. If the computer started from the FOS USB kit or U-Boot, cancel the task and create it again. The fault log of the FOG server names the node and the reason.')
                : _('This computer started with a storage node that cannot be used now. Restart the computer. If this message comes back, cancel the task and create it again. The fault log of the FOG server names the node and the reason.')
        );
    }
    /**
     * Refuses a capture when its boot node and the node of the checkout are not
     * one disk (#4571).
     *
     * Two records can be one disk, for example one server with two addresses.
     * Then the checkout finds the upload. With two disks the capture is refused:
     * the folder of the checkout's node can hold an older upload of this
     * computer.
     *
     * One computer at a time asks for a pair of nodes. sshd drops logins when
     * many come at once, and a refused computer asks again each 5 seconds.
     *
     * @param StorageNode $Node     The node of the checkout.
     * @param StorageNode $BootNode The node that FOS uploads to.
     * @param bool        $uploaded Whether FOS has uploaded, so at the checkout.
     *
     * @throws \Exception
     *
     * @return void
     */
    private function _assertSameDisk(StorageNode $Node, StorageNode $BootNode, bool $uploaded): void
    {
        $release = StorageNode::lockDiskCheck(
            (int)$Node->get('id'),
            (int)$BootNode->get('id'),
            $uploaded ? 10 : 1
        );
        if (null === $release) {
            throw new \Exception(_('FOG checks the storage nodes for another capture now. This computer asks again in a few seconds.'));
        }
        $failed = [];
        try {
            $shared = $this->_sharesUploads($Node, $BootNode, $failed);
        } finally {
            $release();
        }
        if ($shared) {
            return;
        }
        // As a refused deploy: it holds no slot and no place in the line.
        if (!$uploaded
            && false === $this->Task->saveLive(['stateID' => self::getQueuedState()])
        ) {
            throw $this->_taskEnded();
        }
        if (null === $shared) {
            throw new \Exception($this->_diskCheckText($failed, $uploaded, $BootNode));
        }
        if ($uploaded) {
            $text = _('The image was not saved. The upload is on storage node %1$s, but the capture goes to storage node %2$s, which has another disk. Restart the computer to capture it again. If the computer started from the FOS USB kit or U-Boot, cancel the task and create it again.');
        } elseif (1 === (int)$BootNode->get('isEnabled') && 1 === (int)$BootNode->get('isMaster')) {
            // A site of a network scope can give this node at each boot, so a
            // restart alone does not always help.
            $text = _('This computer started with storage node %1$s, but the capture goes to storage node %2$s, which has another disk. Both are master nodes of the storage group. Restart the computer. If this message comes back, keep only one master node in the storage group.');
        } else {
            $text = _('This computer started with storage node %1$s, but the capture goes to storage node %2$s. Restart the computer. If this message comes back, cancel the task and create it again.');
        }
        throw new \Exception(
            sprintf($text, $BootNode->get('name'), $Node->get('name'))
        );
    }
    /**
     * What a person does when FOG cannot tell whether two nodes are one disk.
     *
     * Two or three whole sentences in a row. FOS asks again without an end at
     * the check-in, so there the capture starts as soon as the check works.
     *
     * @param array       $failed   step and node of _sharesUploads()
     * @param bool        $uploaded Whether FOS has uploaded, so at the checkout.
     * @param StorageNode $BootNode The node that the computer started with.
     *
     * @return string
     */
    private function _diskCheckText(array $failed, bool $uploaded, StorageNode $BootNode): string
    {
        $texts = [
            'answer' => _('Storage node %s does not answer over SSH. Repair that node.'),
            'login' => _('FOG cannot sign in to storage node %s over SSH. Correct the Node Service Account or its password on the page of that node.'),
            'hostkey' => _('FOG does not accept the SSH host key of storage node %s. Check that key on the page of that node.'),
            'folder' => _('FOG cannot use the folder dev of storage node %s over SSH. Repair that folder.')
        ];
        $reason = sprintf($texts[$failed['step']], $failed['node']->get('name'));
        if ($uploaded) {
            return _('The image was not saved.') . ' ' . $reason . ' '
                . _('Then capture this computer again. If the computer started from the FOS USB kit or U-Boot, cancel the task and create it again.');
        }
        if ('answer' === $failed['step'] || $BootNode === $failed['node']) {
            // The next boot can take another node: one that answers, or the
            // node of the checkout, and then no check is necessary.
            return $reason . ' '
                . _('Then the capture starts. Or restart the computer. If this message comes back, cancel the task and create it again.');
        }
        return $reason . ' ' . _('Then the capture starts. A restart of this computer does not help.');
    }
    /**
     * Whether another node has the capture folder of the checkout's node, so
     * both are one disk (#4571).
     *
     * An empty folder with a random name is made through one node and looked
     * for through the other. The settings of the two records cannot tell: one
     * disk can have two addresses and two paths.
     *
     * @param StorageNode $Node     The node of the checkout.
     * @param StorageNode $BootNode The other node.
     * @param array       $failed   When it is not known, the step ('answer',
     *                              'hostkey', 'login' or 'folder') and the node
     *                              of it.
     *
     * @return bool|null Null when it is not known. The fault log says why.
     */
    private function _sharesUploads(StorageNode $Node, StorageNode $BootNode, array &$failed): ?bool
    {
        $mark = sprintf('/dev/.fog-same-disk-%s', bin2hex(random_bytes(16)));
        $made = rtrim((string)$Node->get('ftppath'), '/') . $mark;
        $seen = rtrim((string)$BootNode->get('ftppath'), '/') . $mark;
        // Sessions of their own, so the time limit is for this check only.
        $here = clone self::$FOGSSH;
        $there = clone self::$FOGSSH;
        $here->calltimeout = $there->calltimeout = 10;
        $isAsked = false;
        $isMade = false;
        $log = static function ($node, string $what): void {
            self::logFault(
                sprintf(
                    'Storage node %s (ID %d): %s',
                    addcslashes((string)$node->get('name'), "\0..\37\177"),
                    (int)$node->get('id'),
                    $what
                )
            );
        };
        $fail = static function (string $step, $node, string $what) use (&$failed, $log) {
            $failed = ['step' => $step, 'node' => $node];
            $log($node, $what . ' FOG cannot tell whether two storage nodes have the same disk, so it refuses a capture.');
            return null;
        };
        // What runs now, for an exception.
        $now = [$BootNode, 'the SSH session'];
        try {
            foreach ([[$BootNode, $there, false], [$Node, $here, true]] as list($one, $ssh, $own)) {
                $now = [$one, 'the SSH session'];
                // The probe is short. A connection to a dead address waits longer.
                if (!$one->get('online')) {
                    return $fail('answer', $one, 'it does not answer over SSH.');
                }
                if (!$this->_openSession($one, $ssh, $own)) {
                    if ('hostkey' === $ssh->lastFailure()) {
                        return $fail('hostkey', $one, $ssh->hostKeyRefusal());
                    }
                    return 'login' === $ssh->lastFailure()
                        ? $fail('login', $one, 'the SSH login with its Node Service Account failed.')
                        : $fail('answer', $one, 'the SSH connection failed.');
                }
                // The extension calls a password login that got no answer in time
                // a success. The file session then does not open.
                try {
                    $ssh->sftp();
                } catch (\Throwable $e) {
                    return $fail('answer', $one, 'the SSH login got no answer in time, or SFTP is off.');
                }
            }
            $now = [$Node, "to make the folder $made"];
            $isAsked = true;
            $isMade = (bool)@$here->sftp_mkdir($made, 0755);
            if (!$isMade) {
                return $fail('folder', $Node, "the folder $made could not be made.");
            }
            $now = [$BootNode, "to look for the folder $seen"];
            if (false !== @$there->sftp_lstat($seen)) {
                return true;
            }
            if ($there->isGone($seen)) {
                return false;
            }
            return $fail('folder', $BootNode, "it is not known whether the folder $seen is there.");
        } catch (\Throwable $e) {
            // The message of an SSH error has the user name of the node.
            return $fail('folder', $now[0], $now[1] . ' failed (' . self::shortName($e) . ').');
        } finally {
            if ($isAsked) {
                // A call that gave up after the time limit can still make the
                // folder. The node handles the calls of one session in order,
                // so this one comes after it.
                try {
                    $isGone = (bool)@$here->sftp_rmdir($made)
                        || (!$isMade && $here->isGone($made));
                } catch (\Throwable $e) {
                    $isGone = false;
                }
                if (!$isGone) {
                    $log($Node, "the empty folder $made could not be removed. If it is there, remove it by hand.");
                }
            }
            $there->disconnect();
            $here->disconnect();
        }
    }
    /**
     * Under Require Verified, refuses a node with no verified copy (#2429).
     *
     * FOS mounted the node from `storage=` at PXE boot, so a pick here
     * would not reach it. Off runs no query. A capture has no copy to read.
     * checkIn() puts a refused task back to queued.
     *
     * @throws DeployRefused When the copy on the task's node is not verified.
     *
     * @return void
     */
    private function _requireVerified(): void
    {
        if (ArchiveUnicast::selected($this->Task)) {
            ArchiveUnicast::forTask($this->Task, $this->StorageNode);
            return;
        }
        if ($this->Task->isCapture() || !DeployPolicy::isRequired()) {
            return;
        }
        DeployPolicy::assertNodeVerified($this->Image, $this->StorageNode);
    }
    /**
     * Holds a unicast task until its node has a slot and room for it.
     *
     * @throws \Exception The waiting message, which FOS shows before it polls
     *                    again.
     *
     * @return void
     */
    private function _waitForSlot(): void
    {
        $totalSlots = $this->StorageNode->get('maxClients');
        $usedSlots = $this->StorageNode->getUsedSlotCount();
        $inFront = $this->Task->getInFrontOfHostCount();
        $groupOpenSlots = $totalSlots - $usedSlots;

        $MyLineTime = self::niceDate($this->Task->get('scheduledStartTime'));
        // Fallback to now if placeholder hasn't been established yet.
        if (!self::validDate($MyLineTime)) {
            $MyLineTime = self::niceDate();
        }
        $msgFormat = '%s, %s %d %s. %s %s.';
        // No node change here. The client mounts the node from
        // its PXE kernel argument `storage=`, so a host on a
        // full node waits for it; the overflow to a free node
        // happens at PXE boot (StorageGroup::getOverflowNode).
        if ($groupOpenSlots < 1) {
            $msg = sprintf(
                $msgFormat,
                _('No open slots'),
                _('There are'),
                $inFront,
                _('before me on this node'),
                _('Got in line at'),
                $MyLineTime->format('Y-m-d H:i:s')
            );
            throw new \Exception($msg);
        }

        if ($groupOpenSlots <= $inFront) {
            $msg = sprintf(
                $msgFormat,
                _('There are open slots'),
                _('but there are'),
                $inFront,
                _('before me on this node'),
                _('Got in line at'),
                $MyLineTime->format('Y-m-d H:i:s')
            );
            throw new \Exception($msg);
        }
        // A slot is free. The node's bandwidth budget may still
        // hold the deploy (#2506).
        $this->_holdForBudget($MyLineTime);
    }
    /**
     * Holds a unicast deploy until its node's bandwidth budget has room
     * (#2506).
     *
     * Only with FOG_UNICAST_BUDGET_ADMISSION on, and only for a deploy: a
     * capture writes to the node in the other direction of the link. A
     * forced task never gets here: checkIn() handles it in its own branch,
     * which skips the slot queue and so the budget too.
     *
     * The rule is MulticastManager::admit(), unchanged. The demand is this
     * host's unicast rate. The running demands are the unicast deploys that
     * run on the node, the multicast sessions it sends, and the deploys in
     * line before this one, so a small later host cannot take the room an
     * earlier, held host waits for. The setting and the host's own rate are
     * read first: off, or no history, starts the host with nothing else
     * read. Nothing running and nothing in front starts it before the
     * budget, the one read that may reach the node, is read. A 0 budget is
     * unknown, and the host starts.
     *
     * @param \DateTime $MyLineTime When the host got in line.
     *
     * @throws \Exception The waiting message, which FOS shows before it polls
     *                    again.
     *
     * @return void
     */
    private function _holdForBudget($MyLineTime): void
    {
        // The setting first, so with it off nothing else is read.
        if ((int)self::getSetting('FOG_UNICAST_BUDGET_ADMISSION') < 1
            || !$this->Task->isDeploy()
        ) {
            return;
        }
        $hostID = (int)$this->Task->get('hostID');
        $demand = (float)($this->_unicastRates([$hostID])[$hostID] ?? 0);
        if ($demand <= 0) {
            return;
        }
        $runningHosts = $this->StorageNode->runningDeployHostIDs();
        $sessions = $this->_sessionDemands((int)$this->StorageNode->get('id'));
        $inFront = $this->Task->getInFrontOfHostTasks();
        // A capture in line takes a place in the queue, but no bandwidth in
        // this direction.
        $frontHosts = [];
        foreach ($inFront as $entry) {
            if ($entry['deploy']) {
                $frontHosts[] = $entry['hostID'];
            }
        }
        $rates = [] === $runningHosts && [] === $frontHosts
            ? []
            : $this->_unicastRates(array_merge($runningHosts, $frontHosts));
        $rateOf = function ($id) use ($rates) {
            return (float)($rates[$id] ?? 0);
        };
        $used = array_merge(array_map($rateOf, $runningHosts), $sessions);
        $runningDemands = array_merge($used, array_map($rateOf, $frontHosts));
        if ([] === $runningDemands) {
            return;
        }
        $budget = $this->StorageNode->imagingBudgetMbps(
            (string)$this->StorageNode->get('interface')
        );
        if (MulticastManager::admit($budget, $demand, $runningDemands, false)) {
            return;
        }
        throw new \Exception(
            sprintf(
                _('Waiting for bandwidth on this node: budget %d Mbit/s, demand %d Mbit/s, used %d Mbit/s. There are %d before me on this node. Got in line at %s.'),
                $budget,
                (int)round($demand),
                (int)round(array_sum($used)),
                count($inFront),
                $MyLineTime->format('Y-m-d H:i:s')
            )
        );
    }
    /**
     * The unicast rate of each host, in Mbit/s (#2506).
     *
     * A seam over HostImagingRate::unicastRatesMbps(), so a test can stub
     * the rate read.
     *
     * @param array $hostIDs The hosts.
     *
     * @return array host id => Mbit/s; a host with no history is absent.
     */
    protected function _unicastRates(array $hostIDs): array
    {
        return HostImagingRate::unicastRatesMbps($hostIDs);
    }
    /**
     * The rate of each multicast session a node sends now, in Mbit/s
     * (#2506).
     *
     * A seam over MulticastManager::runningDemands(), with the states its
     * own caller passes: queued, checked in and in progress.
     *
     * @param int $nodeID The node id.
     *
     * @return array<float> One rate per running session.
     */
    protected function _sessionDemands(int $nodeID): array
    {
        return MulticastManager::runningDemands(
            $nodeID,
            0,
            self::fastmerge(
                self::getQueuedStates(),
                (array)self::getProgressState()
            )
        );
    }
    /**
     * Handles the email sending.
     *
     * @return void
     */
    private function _email()
    {
        $keys = [
            'FOG_EMAIL_ACTION',
            'FOG_EMAIL_ADDRESS',
            'FOG_FROM_EMAIL'
        ];
        list(
            $emailAction,
            $emailAddress,
            $fromEmail
        ) = self::getSetting($keys);
        if (!$emailAction || !$emailAddress) {
            return;
        }
        if (!self::$Host->get('inventory')->isValid()) {
            return;
        }
        $SnapinJob = self::$Host->get('snapinjob');
        $find = [
            'stateID' => self::getQueuedStates(),
            'jobID' => $SnapinJob->get('id')
        ];
        $SnapinTasks = Route::getIds(
            'snapintask',
            $find,
            'snapinID'
        );
        $SnapinNames = [];
        if ($SnapinJob->isValid()) {
            $find = ['id' => $SnapinTasks];
            $SnapinNames = Route::getIds(
                'snapin',
                $find,
                'name'
            );
        }
        $reg = Mailer::SERVER_NAME;
        $nodeName = Mailer::DEFAULT_NODE;
        if ($this->StorageNode->isValid()) {
            $nodeName = $this->StorageNode->get('name');
        }
        // Mailer sends through php.ini sendmail_path, the same path the
        // FOG Settings test email uses.
        $fromEmail = Mailer::fromAddress((string)$fromEmail, $nodeName);
        $engineer = $this->Task->get('createdBy');
        // A task no person created (quick registration) is recorded as the
        // machine actor, which is not a mailbox. Keep the address such a
        // task reached before the rename, so ${user-name} routing does not
        // change under anyone.
        if (Audit::MACHINE_ACTOR === $engineer) {
            $engineer = 'fog';
        }
        $engineer = ucwords($engineer);
        $primaryUser = ucwords(
            self::$Host->get('inventory')->get('primaryUser')
        );
        $replaceUser = '#\$\{user-name\}#';
        $emailAddress = preg_replace(
            $replaceUser,
            lcfirst($engineer),
            $emailAddress
        );
        $emailAddress = preg_replace(
            $reg,
            $nodeName,
            $emailAddress
        );
        $Inventory = self::$Host->get('inventory');
        $mac = self::$Host->get('mac')->__toString();
        $ImageName = WimEdition::shownImage($this->Task)->get('name');
        $ImageStartTime = self::niceDate($this->Task->get('checkInTime'))->format('Y-m-d H:i:s');
        $ImageEndTime = self::niceDate()->format('Y-m-d H:i:s');
        $duration = self::diff($ImageStartTime, $ImageEndTime);
        $Snapins = implode(',', (array)$SnapinNames);
        $email = [
            sprintf("%s:-\n", _('Machine Details')) => '',
            sprintf("\n%s: ", _('Host Name')) => self::$Host->get('name'),
            sprintf("\n%s: ", _('Computer Model')) => $Inventory->get('sysproduct'),
            sprintf("\n%s: ", _('Serial Number')) => $Inventory->get('sysserial'),
            sprintf("\n%s: ", _('MAC Address')) => $mac,
            "\n" => '',
            sprintf("\n%s: ", _('Image Used')) => $ImageName,
            sprintf("\n%s: ", _('Snapin Used')) => $Snapins,
            "\n" => '',
            sprintf("\n%s: ", _('Imaged By')) => $engineer,
            sprintf("\n%s: ", _('Imaged For')) => $primaryUser,
            sprintf("\n%s: ", _('Imaging Started')) => $ImageStartTime,
            sprintf("\n%s: ", _('Imaging Completed')) => $ImageEndTime,
            sprintf("\n%s: ", _('Imaging Duration')) => $duration
        ];
        self::$HookManager->processEvent(
            'EMAIL_ITEMS',
            [
                'email' => &$email,
                'Host' => &self::$Host
            ]
        );
        ob_start();
        foreach ((array)$email as $key => &$val) {
            printf('%s%s', $key, $val);
            unset($key, $val);
        }
        $emailMe = ob_get_clean();
        $stat = sprintf(
            '%s - %s',
            self::$Host->get('name'),
            _('Image Task Completed')
        );
        if ($Inventory->get('other1')) {
            Mailer::send(
                $emailAddress,
                sprintf(
                    'ISSUE=%s PROJ=1',
                    $Inventory->get('other1')
                ),
                $emailMe,
                $fromEmail
            );
            $emailMe .= sprintf(
                "\n%s (%s): %s",
                _('Imaged For'),
                _('Call'),
                $Inventory->get('other1')
            );
            //$Inventory->set('other1', '')->save();
        }
        Mailer::send(
            $emailAddress,
            $stat,
            $emailMe,
            $fromEmail
        );
    }
    /**
     * The generation of a copy that an earlier capture left at Image::ASIDE
     * beside an image that is there (#3494).
     *
     * It is the one before the image's own: its capture landed and went on.
     * But a request that ended before it raised the number left the copy of
     * the image's own generation. Then the history or a kept copy has the one
     * before.
     *
     * Not told apart: a copy that another image left there before it got
     * another path. Image::ASIDE names no image, so that copy becomes one of
     * this image.
     *
     * @param string $dest The image folder.
     *
     * @throws \Exception when the database cannot be read: a guess could store
     *                    the copy in the history under the number of another
     *                    one (#4516)
     *
     * @return int
     */
    private function _asideGeneration($dest)
    {
        $own = (int)$this->Image->get('generation');
        if ($own < 1) {
            return $own;
        }
        try {
            $taken = (new ImageArchiveManager())->hasGeneration((int)$this->Image->get('id'), $own - 1)
                || $this->_isKept($dest, $own - 1);
        } catch (\Throwable $e) {
            // The answer goes to the computer that images, so the cause goes
            // to the log only.
            self::logFault(
                sprintf(
                    'The generation of a kept copy of image %d could not be looked up. The capture stopped, and no folder was moved: %s',
                    (int)$this->Image->get('id'),
                    $e->getMessage()
                )
            );
            throw new \Exception(
                _('Unable to look up the generation of an older kept copy of the image. Nothing was moved.'),
                0,
                $e
            );
        }
        return $taken ? $own : $own - 1;
    }
    /**
     * Whether a kept copy of this image has a generation (#4516).
     *
     * A folder that cannot be listed, or a storage node whose name does not
     * resolve, can stay so. It must not stop every capture of the image. Then
     * FOG asks for each name that _parkCopy() can have given such a copy, so
     * the answer is still no guess.
     *
     * @param string $dest       The image folder.
     * @param int    $generation The generation.
     *
     * @throws \Exception when the database cannot be read, or the session to
     *                    the storage node ended
     *
     * @return bool
     */
    private function _isKept($dest, $generation)
    {
        $why = 'the folder that holds the image could not be listed';
        try {
            $copies = $this->_keptCopies(false, true);
            if (null !== $copies) {
                return in_array($generation, array_column($copies, 'generation'), true);
            }
        } catch (\PDOException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }
        $name = $this->_asideName($dest, $generation);
        $isKept = false;
        for ($n = 1; $n < 1000 && !$isKept; $n++) {
            $isKept = false !== @self::$FOGSSH->sftp_lstat(1 === $n ? $name : $name . '.' . $n);
        }
        // This copy is there, so a session that does not see it saw nothing.
        if (!$isKept && false === @self::$FOGSSH->sftp_lstat($dest . \FOG\Items\Image::ASIDE)) {
            throw new \RuntimeException('the session to the storage node ended');
        }
        self::logFault(
            sprintf(
                'The kept copies of image %d could not all be checked, so FOG looked for each name of generation %d. That number is %s: %s',
                (int)$this->Image->get('id'),
                $generation,
                $isKept ? 'taken, so the older copy gets the next one' : 'free, so the older copy gets it',
                $why
            )
        );
        return $isKept;
    }
    /**
     * _asideGeneration(), asked before the task is saved as Complete (#4516).
     * A database that is gone during the move cannot put the task back.
     *
     * Uses the open session of _assertNoImageInside(). The lock of the folder
     * is held from before this to the end of the move, so no other landing
     * changes the answer.
     *
     * @throws \Exception as _asideGeneration() does
     *
     * @return int|null null when no copy is at Image::ASIDE beside an image
     */
    private function _asideBeforeCommit()
    {
        $dest = rtrim((string)$this->StorageNode->get('ftppath'), '/') . '/' . trim((string)$this->Image->get('path'), '/');
        return false !== @self::$FOGSSH->sftp_lstat($dest . \FOG\Items\Image::ASIDE) && false !== @self::$FOGSSH->sftp_lstat($dest)
            ? $this->_asideGeneration($dest)
            : null;
    }
    /**
     * The copies that earlier captures of this image kept beside it (#3494),
     * the oldest first. The folder of another image is never one, and neither
     * is a copy with the ID of another image. A copy with a higher generation
     * than the image's own is left alone: the database is older than it.
     *
     * Copies at a path the image had before are not looked for. A change of
     * the path moves no files, so they stay there, as the image folder does.
     *
     * @param bool $dropped  true for those that a delete began on instead
     * @param bool $skipLost as for _isImageFolder()
     *
     * @throws \Exception when _isImageFolder() cannot tell
     *
     * @return array|null each ['path' => the absolute path, 'generation' =>
     *                    int, 'number' => int]; null when the folder that
     *                    holds the image cannot be listed
     */
    private function _keptCopies($dropped = false, $skipLost = false)
    {
        $rel = trim((string)$this->Image->get('path'), '/');
        $slash = strrpos($rel, '/');
        $parent = false === $slash ? '' : substr($rel, 0, $slash + 1);
        $root = rtrim((string)$this->StorageNode->get('ftppath'), '/') . '/';
        $names = self::$FOGSSH->listDir(rtrim($root . $parent, '/'));
        if (null === $names) {
            return null;
        }
        $copies = [];
        foreach ($names as $name) {
            $copy = \FOG\Items\Image::keptName((string)$name, substr($rel, strlen($parent)));
            if (null === $copy || $copy['drop'] !== $dropped
                || (!$dropped && $copy['generation'] < 0)
                // Only the running landing and its delete have no ID.
                || ($copy['image'] > 0 && $copy['image'] !== (int)$this->Image->get('id'))
                || $copy['generation'] > (int)$this->Image->get('generation')
                || $this->_isImageFolder($parent . $name, $skipLost)
            ) {
                continue;
            }
            $copies[] = [
                'path' => $root . $parent . $name,
                'generation' => $copy['generation'],
                'number' => $copy['number']
            ];
        }
        usort($copies, [self::class, '_byAge']);
        return $copies;
    }
    /**
     * Whether an image has this folder, or one in it, as its own (#3494), also
     * through another storage node record of the machine, or a record has its
     * image store there (#3882).
     *
     * @param string $rel      the folder, relative to the node's ftppath
     * @param bool   $skipLost true to log a damaged entry in Recently Deleted
     *                         and go on, as a capture does (#3781). Never for
     *                         a delete
     *
     * @throws \Exception when nobody can tell
     *
     * @return bool
     */
    private function _isImageFolder($rel, $skipLost = false)
    {
        $node = (object)[
            'id' => (int)$this->StorageNode->get('id'),
            'ip' => (string)$this->StorageNode->get('ip'),
            'storagegroupID' => (int)$this->StorageNode->get('storagegroupID'),
            'ftppath' => (string)$this->StorageNode->get('ftppath')
        ];
        if (null !== Image::folderUsedAt($rel, $node->storagegroupID, $node->ip, $node->ftppath, false)) {
            return true;
        }
        $binNeeds = [];
        return null !== StoragePaths::folderNeededBy($node, $node->ftppath, $rel, 0, $binNeeds, false, $skipLost);
    }
    /**
     * Orders two copies, the oldest first.
     *
     * @param array $a ['generation' => int, 'number' => int]
     * @param array $b the same
     *
     * @return int
     */
    private static function _byAge(array $a, array $b)
    {
        return [$a['generation'], $a['number']] <=> [$b['generation'], $b['number']];
    }
    /**
     * The name of its own that a replaced copy of this image gets (#3494).
     *
     * @param string $dest       The image folder.
     * @param int    $generation The generation of the copy.
     *
     * @return string
     */
    private function _asideName($dest, $generation)
    {
        return sprintf(
            '%s%s.img%d.gen%d',
            $dest,
            \FOG\Items\Image::ASIDE,
            (int)$this->Image->get('id'),
            (int)$generation
        );
    }
    /**
     * Whether a file system takes the last name in a path. Image::save()
     * leaves room for each name here, but an older image path can be longer.
     *
     * @param string $path The path.
     *
     * @return bool
     */
    private static function _nameFits($path)
    {
        return strlen(substr($path, (int)strrpos($path, '/') + 1)) <= \FOG\Items\Image::FOLDER_BYTES;
    }
    /**
     * Gives a replaced copy a name of its own beside the image (#3494):
     * _asideName(), or that name with the first free .<n>. It never writes
     * over a name that is there.
     *
     * @param string $from       Where the copy is.
     * @param string $dest       The image folder.
     * @param int    $generation The generation of the copy.
     *
     * @return string the new path; '' when the copy could not be moved
     */
    private function _parkCopy($from, $dest, $generation)
    {
        $name = $this->_asideName($dest, $generation);
        for ($n = 1; $n < 1000; $n++) {
            $to = 1 === $n ? $name : $name . '.' . $n;
            if (false === @self::$FOGSSH->sftp_lstat($to)) {
                return self::$FOGSSH->sftp_rename($from, $to) ? $to : '';
            }
        }
        return '';
    }
    /**
     * Deletes a replaced copy (#3494). It gets another name first, so what is
     * at the name of a copy is always whole: a delete can stop part way. When
     * that name is too long it is deleted where it is.
     *
     * A copy that must stay is not moved: _whyNoDrop().
     *
     * @param string $path The copy.
     * @param string $why  Set to why it stays; '' when a delete failed.
     *
     * @return string '' when it is gone, else where it is now
     */
    private function _dropCopy($path, &$why = '')
    {
        $why = $this->_whyNoDrop($path);
        if ('' !== $why) {
            return $path;
        }
        $drop = $path . \FOG\Util\ImageArchiveStore::DROP;
        if (!self::_nameFits($drop)) {
            return self::$FOGSSH->delete($path) ? '' : $path;
        }
        // What a delete before this one left at that name.
        self::$FOGSSH->delete($drop);
        if (!self::$FOGSSH->isGone($path) && !self::$FOGSSH->sftp_rename($path, $drop)) {
            return $path;
        }
        return self::$FOGSSH->delete($drop) ? '' : $drop;
    }
    /**
     * Says why _dropCopy() must not delete a copy (#3781). It deletes what is
     * at the name with ImageArchiveStore::DROP too, so both must be free.
     *
     * @param string $path The copy.
     *
     * @return string '' when it can go, else as _whyHeld()
     */
    private function _whyNoDrop($path)
    {
        $drop = $path . \FOG\Util\ImageArchiveStore::DROP;
        $why = $this->_whyHeld($path);
        return '' === $why && self::_nameFits($drop) ? $this->_whyHeld($drop) : $why;
    }
    /**
     * Says why a replaced copy must stay (#3781): it holds a kept copy of
     * another image, live or in Recently Deleted. A capture of an older build
     * can have moved a folder with one in it. A check that fails is a reason
     * too.
     *
     * @param string $path The replaced copy.
     *
     * @return string '' when it can go. Untranslated: the audit row shows it
     *                as stored
     */
    private function _whyHeld($path)
    {
        try {
            $copy = Image::keptCopyInside(
                self::$FOGSSH,
                $path,
                (int)$this->StorageNode->get('storagegroupID'),
                (string)$this->StorageNode->get('ip'),
                (string)$this->StorageNode->get('ftppath'),
                (int)$this->Image->get('id')
            );
        } catch (\Throwable $e) {
            return sprintf('FOG could not check %s for a kept copy of another image: %s', $path, $e->getMessage());
        }
        return null === $copy ? '' : sprintf(
            '%s is a kept copy of image %s%s',
            $copy['path'],
            $copy['name'],
            $copy['binned'] ? ', which is in Recently Deleted' : ''
        );
    }
    /**
     * The audit text for a replaced copy that is still there.
     *
     * @param string $what Which copy.
     * @param string $path Where it is.
     * @param string $why  Why it stays; '' when its delete failed.
     *
     * @return string
     */
    private static function _leftText($what, $path, $why)
    {
        return '' === $why
            ? sprintf('Image captured; %s needs manual removal: %s', $what, $path)
            : sprintf('Image captured; %s stays at %s: %s', $what, $path, $why);
    }
    /**
     * Archives or deletes the replaced copies of the image, after the new
     * capture has landed.
     *
     * The archive tier (#2331): with the image's keep number above 0 (its
     * own, else IMAGEARCHIVEGENERATIONS; ImageGenerations::keepFor()) a
     * replaced copy goes to the node's .chunks/fog-<ID>/pending folder, and
     * the node's FOGImageVerify ingests it later. The generation of the
     * previous copy is the one BEFORE this capture's increment.
     *
     * A copy the archive does not take is not deleted (#3494). It stays beside
     * the image under a name of its own (_parkCopy()), the run is PARTIAL, and
     * each later capture tries it again, the oldest first. Only the keep
     * number deletes one (_trimCopies()). When the folder name is too long for
     * a name of its own, the copy stays at Image::ASIDE, and _moveUpload()
     * stops the next capture before it moves anything.
     *
     * With the keep number 0 the previous copy and the one that was at
     * Image::ASIDE are deleted. Copies that were kept while the history was on
     * are left alone.
     *
     * A copy that holds a kept copy of another image is neither archived nor
     * deleted, whatever the keep number is (#3781).
     *
     * @param string $dest   The image folder.
     * @param string $parked Where a copy went that was at Image::ASIDE when
     *                       this capture began; '' for none.
     * @param int    $keep   The image's keep number.
     *
     * @return string[] What went wrong, for the audit row. Untranslated: the
     *                  Audit Log shows this text as stored (ADR 0021).
     */
    private function _settleCopies($dest, $parked, $keep)
    {
        $previous = $dest . \FOG\Items\Image::ASIDE;
        $texts = [];
        try {
            if ($keep < 1) {
                // The likeliest cause of a failure is ownership: the copy has
                // the owner of the folder it was, and the storage node's user
                // cannot empty a folder of root.
                $held = '';
                if ('' !== ($left = $this->_dropCopy($previous, $held))) {
                    $texts[] = self::_leftText('previous copy', $left, $held);
                }
                if ('' !== $parked && '' !== ($left = $this->_dropCopy($parked, $held))) {
                    $texts[] = self::_leftText('an older kept copy', $left, $held);
                }
                $kept = $this->_keptCopies() ?? [];
                if ($kept) {
                    $texts[] = sprintf(
                        'Image captured; the history of this image is off, and %d older kept copies stay, the first at %s',
                        count($kept),
                        $kept[0]['path']
                    );
                }
                return $texts;
            }
            foreach ($this->_keptCopies(true) ?? [] as $copy) {
                $held = $this->_whyHeld($copy['path']);
                if ('' !== $held || !self::$FOGSSH->delete($copy['path'])) {
                    $texts[] = self::_leftText('an older kept copy', $copy['path'], $held);
                }
            }
            $kept = $this->_keptCopies();
            if (null === $kept) {
                $texts[] = 'Image captured; the folder of the image could not be listed, so older kept copies were not looked for: '
                    . dirname($dest);
            }
            $stay = [];
            $why = $whyNot = '';
            // What comes next for a copy that stays beside the image. Two
            // causes do not end by themselves, so the text names the way out.
            // A copy that _whyHeld() keeps can go when the other image is gone
            // for good, so FOG looks again at each capture.
            $fits = self::_nameFits($this->_asideName($dest, (int)$this->Image->get('generation')));
            $next = function ($error) use ($fits) {
                return \FOG\Items\ImageArchive::PATH_TOO_LONG === $error || !$fits
                    ? 'Shorten the image path, or set Generations to keep to 0. A shorter path is for new captures only: FOG does not move the existing folder'
                    : 'FOG tries again at the next capture';
            };
            foreach ($kept ?? [] as $copy) {
                list($now, $error) = $this->_archiveCopy($copy['path'], $copy['generation']);
                if ('' === $error) {
                    continue;
                }
                if ($now !== $copy['path']) {
                    $texts[] = sprintf(
                        'Image captured; an older copy was not archived and is in the pending folder at %s: %s',
                        $now,
                        $error
                    );
                    continue;
                }
                if ('' === $why) {
                    $whyNot = $error;
                    $why = sprintf('%s: %s', $now, $error);
                }
                $stay[] = $copy;
            }
            if ('' !== $why) {
                $texts[] = sprintf(
                    'Image captured; older kept copies were not archived. %s. The first is at %s',
                    $next($whyNot),
                    $why
                );
            }
            $generation = (int)$this->Image->get('generation');
            list($now, $error) = $this->_archiveCopy($previous, $generation);
            if ('' !== $error) {
                $text = 'Image captured; the previous copy was not archived and is in the pending folder at %s: %s';
                $after = '';
                if ($now === $previous) {
                    $now = $this->_parkCopy($previous, $dest, $generation) ?: $previous;
                    $text = 'Image captured; the previous copy was not archived and is kept at %s: %s. ';
                    $after = $next($error);
                }
                // First: the audit row cuts a long text.
                array_unshift(
                    $texts,
                    sprintf($text, $now, $error) . $after
                );
            }
            // An empty previous copy is gone and does not count.
            return array_merge($texts, $this->_trimCopies($stay, '' === $now ? $keep : $keep - 1));
        } catch (\Throwable $e) {
            $texts[] = sprintf(
                'Image captured; the replaced copies beside %s were not all handled, and nothing more was deleted: %s',
                $dest,
                $e->getMessage()
            );
            return $texts;
        }
    }
    /**
     * Hands one replaced copy to the archive: a rename into the pending
     * folder on the same filesystem, so it takes no time, and one pending row.
     * A folder or a row that is there for the generation is never written over.
     *
     * @param string $from       Where the copy is.
     * @param int    $generation The generation of the copy.
     *
     * @return array [string where the copy is now, string why it was not
     *               archived; '' when it was, or when it held nothing]
     */
    private function _archiveCopy($from, $generation)
    {
        $ftppath = (string)$this->StorageNode->get('ftppath');
        $archivePoolID = null;
        $capturePoolID = (int)$this->Task->get('capturePathID');
        if ($capturePoolID > 0) {
            try {
                $store = StoragePaths::archiveStore((int)$this->StorageNode->get('id'), $capturePoolID);
            } catch (\RuntimeException $error) {
                return [$from, $error->getMessage()];
            }
            if ($store['ftppath'] !== rtrim($ftppath, '/')) {
                return [$from, 'the capture store changed before archiving'];
            }
            $archivePoolID = $store['poolID'];
        }
        // An empty folder is no copy. This works on an empty folder only.
        if (@self::$FOGSSH->sftp_rmdir($from)) {
            return ['', ''];
        }
        // The service deletes the folder after it archived the files.
        $held = $this->_whyHeld($from);
        if ('' !== $held) {
            return [$from, $held];
        }
        $archived = false;
        // Everything the archive writes lives in one folder per FOG
        // server: .chunks/fog-<ID>, <ID> from FOG_UUID. The node
        // machine's id comes over the SFTP session this task already
        // holds (no remote command), and the owner file, which only the
        // node service writes, must not name another machine. Two FOG
        // servers cloned from one database share a FOG_UUID, so a
        // folder one node machine's service sweeps is the only one that
        // stays safe: the other server keeps its copy out of it.
        $serverDir = \FOG\Util\ImageArchiveStore::serverDir((string)self::getSetting('FOG_UUID'));
        $machineId = '' === $serverDir ? '' : \FOG\Util\ImageArchiveStore::remoteMachineId(self::$FOGSSH);
        // A folder no machine has claimed yet is free (#3494): the copy
        // waits in it until the node service claims it and ingests it.
        $claimError = function () use ($ftppath, $serverDir, $machineId): string {
            $claim = \FOG\Util\ImageArchiveStore::remoteClaimedBy(
                self::$FOGSSH,
                $ftppath,
                $serverDir,
                $machineId
            );
            return null === $claim
                ? ''
                : sprintf('archive folder claimed by another FOG server (%s)', $claim);
        };
        // An image path can be stored as '/img' or 'a//img'. The service
        // reads a pending path only without empty parts (#3494). The
        // image ID tells this image's copies from those of another one
        // that had the same path before.
        $pendingRel = sprintf(
            '.chunks/%s/pending/%s.img%d.gen%d',
            $serverDir,
            implode('/', array_diff(explode('/', (string)$this->Image->get('path')), [''])),
            (int)$this->Image->get('id'),
            $generation
        );
        $pendingAbs = sprintf(
            '%s/%s',
            $ftppath,
            $pendingRel
        );
        $recorded = function () use ($generation): string {
            try {
                return (new ImageArchiveManager())->hasGeneration((int)$this->Image->get('id'), $generation)
                    ? 'the history already has this generation'
                    : '';
            } catch (\Throwable $e) {
                return $e->getMessage() ?: 'the history could not be read';
            }
        };
        if ('' === $serverDir) {
            $error = 'the FOG_UUID setting gives no archive folder name';
        } elseif ('' === $machineId) {
            $error = 'the storage node machine id could not be read';
        } elseif ('' !== ($error = $claimError())) {
            // Another machine sweeps the folder and would delete a copy
            // it does not know. $error says whose folder it is.
        } elseif (mb_strlen($pendingRel, 'UTF-8') > \FOG\Items\ImageArchive::PENDING_PATH_LENGTH) {
            // The row would hold a cut path, and nothing would find it.
            $error = \FOG\Items\ImageArchive::PATH_TOO_LONG;
        } elseif (self::$FOGSSH->exists($pendingAbs)) {
            $error = 'a pending folder for this generation exists';
        } elseif ('' !== ($error = $recorded())) {
            // Looked at before the move: a copy with no row of its own must
            // not stay in the pending folder, where the row of the other copy
            // would make the sweep take it for settled (#3494).
        } elseif (!self::$FOGSSH->exists(dirname($pendingAbs))
            && !self::$FOGSSH->sftp_mkdir(dirname($pendingAbs), 0775, true)
        ) {
            $error = 'the pending folder could not be created';
        } elseif (!self::$FOGSSH->sftp_rename($from, $pendingAbs)) {
            $error = 'the copy could not be moved';
        } else {
            // Looked at again after the move: another machine can claim
            // a free folder between the first look and the move.
            $error = $claimError();
            // save() returns false on some failures instead of
            // throwing, so both are checked. A plain insert: a generation
            // number can come back (an imported or restored database), and
            // an upsert would turn the entry of the archived copy back to
            // pending (#3494).
            try {
                $archive = (new ImageArchive())
                    ->plainInsert()
                    ->set('imageID', (int)$this->Image->get('id'))
                    ->set('generation', $generation)
                    ->set('nodeID', (int)$this->StorageNode->get('id'))
                    ->set('state', 'pending')
                    ->set('pendingPath', $pendingRel)
                    ->set('created', self::niceDate()->format('Y-m-d H:i:s'));
                if (null !== $archivePoolID) {
                    $archive->pinArchiveStore($archivePoolID);
                }
                // The snapshot is optional: NULL is a legacy archive. A failed
                // read must not cost the archive, so it falls back to NULL.
                try {
                    $settings = (new ImageArchiveManager())->capturedSettings(
                        (int)$this->Image->get('id'),
                        $generation,
                        // The rename kept the time of the file (#3619).
                        static function () use ($pendingAbs): array {
                            try {
                                $file = @self::$FOGSSH->sftp_lstat($pendingAbs . '/' . WimImport::FILE);
                            } catch (\Throwable $e) {
                                // Not the same file then. Without settings, the
                                // archive would count as a FOG capture.
                                $file = false;
                            }
                            return isset($file['size'], $file['mtime'])
                                ? ['size' => (int)$file['size'], 'mtime' => (int)$file['mtime']]
                                : [];
                        }
                    );
                } catch (\Throwable $e) {
                    $settings = null;
                    // Not an Audit outcome: the capture itself worked.
                    // The line makes a NULL snapshot traceable.
                    self::logFault(
                        sprintf(
                            'The settings of image %d generation %d could not be read: %s. The archive was kept without a settings snapshot.',
                            (int)$this->Image->get('id'),
                            $generation,
                            $e->getMessage()
                        )
                    );
                }
                // Also when it is null: a column that is never set is stored
                // as '', and a deploy cannot read '' as settings (#3494).
                $archive->set('captureSettings', $settings);
                $archived = '' === $error && false !== $archive->save();
                if (!$archived && '' === $error) {
                    $error = 'the archive row was not saved';
                }
                if ($archived && null === $settings && $generation < (int)$this->Image->get('generation')) {
                    // Only the settings of the last capture are on record.
                    self::logFault(
                        sprintf(
                            'Image %d generation %d was archived late, without its capture settings. A deploy of it uses the settings that the image has at that time.',
                            (int)$this->Image->get('id'),
                            $generation
                        )
                    );
                }
            } catch (\FOG\Exception\DuplicateKey $e) {
                $error = 'the history already has this generation';
            } catch (\Throwable $e) {
                // An exception with no message must still record a PARTIAL.
                $error = $e->getMessage() ?: 'the archive row was not saved';
            }
            // A folder with no row is never ingested; the service only
            // keeps it and logs it. Put it back, with one retry. When
            // it cannot be put back, the pending path is where it is.
            if (!$archived
                && !self::$FOGSSH->sftp_rename($pendingAbs, $from)
                && !self::$FOGSSH->sftp_rename($pendingAbs, $from)
            ) {
                $from = $pendingAbs;
            }
        }
        return [$archived ? $pendingAbs : $from, $error];
    }
    /**
     * The pool IDs of the store that this capture writes to, as the archive
     * rows name it: an extra storage pool, or 0 and the pool records of the
     * node's own folder. The disk is not looked at: this runs on the main
     * server, often for another node.
     *
     * @return int[] empty when the pool of the task is not at the root of this
     *               capture any more
     */
    private function _captureStoreIDs(): array
    {
        $nodeID = (int)$this->StorageNode->get('id');
        $poolID = (int)$this->Task->get('capturePathID');
        $pools = StoragePaths::archivePools([$nodeID]);
        $own = $pools['own'][$nodeID] ?? [];
        if ($poolID < 1 || in_array($poolID, $own, true)) {
            return array_merge([0], $own);
        }
        $root = rtrim((string)$this->StorageNode->get('ftppath'), '/');
        return isset($pools['extra'][$root][$poolID]) ? [$poolID] : [];
    }
    /**
     * Deletes the oldest copies of the image beyond its keep number (#3494).
     *
     * Only in the store of this capture: a waiting copy in another store of
     * the node is not below this root (#4000).
     *
     * The copies that wait for the service and those kept beside the image
     * count together, so a copy the archive could not take never lowers the
     * number. The archived copies are not in this count: the service trims
     * those to the same number by itself, so for a time an image can have
     * more copies than the number, never fewer.
     *
     * A waiting one is deleted only while no machine has claimed the archive
     * folder: nothing ingests it there, so a service that never runs would
     * fill the disk. In a claimed folder the service may be reading it.
     *
     * @param array $stay What _keptCopies() gave and is still there.
     * @param int   $keep How many copies stay, without the one that this
     *                    capture replaced.
     *
     * @return string[] What went wrong, for the audit row
     */
    private function _trimCopies(array $stay, $keep)
    {
        $ftppath = (string)$this->StorageNode->get('ftppath');
        $serverDir = \FOG\Util\ImageArchiveStore::serverDir((string)self::getSetting('FOG_UUID'));
        $free = function () use ($ftppath, $serverDir): bool {
            return '' !== $serverDir
                && \FOG\Util\ImageArchiveStore::remoteUnclaimed(self::$FOGSSH, $ftppath, $serverDir);
        };
        $archives = new ImageArchiveManager();
        $texts = [];
        $copies = $stay;
        foreach (
            $archives->waitingCopies(
                (int)$this->Image->get('id'),
                (int)$this->StorageNode->get('id'),
                $this->_captureStoreIDs()
            ) as $row
        ) {
            // Only a path in this server's pending folder, and not the copy
            // that this capture replaced: the caller counted that one.
            if ($row['generation'] === (int)$this->Image->get('generation')
                || !\FOG\Util\ImageArchiveStore::validPending($serverDir, $row['pendingPath'])
            ) {
                continue;
            }
            $row['number'] = 0;
            $row['path'] = $ftppath . '/' . $row['pendingPath'];
            // The row of a copy that is gone counts for nothing. A delete
            // that did not end left the rest at the other name.
            if (self::$FOGSSH->isGone($row['path'])) {
                $drop = $row['path'] . \FOG\Util\ImageArchiveStore::DROP;
                if ($row['broken'] && !self::$FOGSSH->isGone($drop) && $free()) {
                    $held = $this->_whyHeld($drop);
                    if ('' !== $held) {
                        $texts[] = self::_leftText('an older waiting copy', $drop, $held);
                    } elseif (self::$FOGSSH->delete($drop)) {
                        $archives->dropBroken($row['id']);
                    }
                }
                continue;
            }
            $copies[] = $row;
        }
        usort($copies, [self::class, '_byAge']);
        foreach (array_slice($copies, 0, max(0, count($copies) - $keep)) as $copy) {
            $held = '';
            if (!isset($copy['id'])) {
                $left = $this->_dropCopy($copy['path'], $held);
                if ('' !== $left) {
                    $texts[] = self::_leftText('an older kept copy', $left, $held);
                }
                continue;
            }
            // Looked at for each copy: the service can claim the folder now.
            if (!$free()) {
                continue;
            }
            // Before the row is marked broken: the copy stays as it is.
            $held = $this->_whyNoDrop($copy['path']);
            if ('' !== $held) {
                $texts[] = self::_leftText('an older waiting copy', $copy['path'], $held);
                continue;
            }
            // Broken first, so the service does not archive it now. The row
            // goes only when the folder is gone. The service puts a whole
            // copy back to pending, and its sweep deletes what is left at the
            // other name.
            $archives->markBroken($copy['id']);
            if (!$free()) {
                $archives->putBack($copy['id']);
                continue;
            }
            if (!self::_nameFits($copy['path'] . \FOG\Util\ImageArchiveStore::DROP)) {
                // Deleted where it is, so the row goes first: the service must
                // not take what a stopped delete left for a whole copy.
                $archives->dropBroken($copy['id']);
            }
            $left = $this->_dropCopy($copy['path'], $held);
            if ('' !== $left) {
                $texts[] = 'Image captured; an older waiting copy was not deleted: ' . $left . ('' === $held ? '' : ': ' . $held);
                continue;
            }
            $archives->dropBroken($copy['id']);
        }
        return $texts;
    }
    /**
     * Seconds a capture waits for another one that lands in the same folder.
     *
     * A landing can delete a large replaced copy, so this is not short. It is
     * below the 60 seconds after which a web server drops a request.
     *
     * @var int
     */
    private static $_landingWait = 30;
    /**
     * Lets one capture at a time replace the files of a folder (#3532).
     *
     * Two landings in one folder delete the copy that the other one just
     * moved aside. One key is the folder and the address of its node: two
     * images can have one path, and two node records one folder. The other key
     * is the image, so a remote pull into another storage group waits too.
     *
     * Limit: two node records that name one machine in two ways (an address
     * and a host name, or two mounts of one disk) get two locks. Nothing in
     * the database says that they are one folder, and itemsAt() has the same
     * limit.
     *
     * checkout() calls this before the commit, so a wait or a refusal leaves
     * the task as it was. A remote pull and a WIM import take both locks too.
     * Nobody has a transaction open then, so this cannot wait in a circle
     * with a row lock. MySQL frees it when the request dies.
     *
     * @throws \Exception when the lock does not come in time, or the database
     *                    cannot lock
     *
     * @return callable releases the lock
     */
    private function _lockLanding(): callable
    {
        $folder = $this->StorageNode->get('ftppath') . '/' . $this->Image->get('path');
        $release = StorageNode::lockImageFiles(
            (int)$this->Image->get('id'),
            (string)$this->StorageNode->get('ip'),
            $folder,
            self::$_landingWait
        );
        if (null === $release) {
            throw new \Exception(
                sprintf(
                    _('Another capture or a remote pull is still replacing the files in %1$s on storage node %2$s. This upload is kept in the capture folder for at least 7 days after the upload, and nothing was moved or deleted.'),
                    $folder,
                    $this->StorageNode->get('name')
                )
            );
        }
        return $release;
    }
    /**
     * Refuses the capture when another image has its folder inside the folder
     * that the capture replaces (#3531): that folder moves as a whole, so the
     * files of the inner image would move, and be deleted, with it.
     *
     * A capture can land in a group that its image is not in
     * (HOST_NEW_SETTINGS), and an image that left a group can still have its
     * files there. So an inner image that is not at this location counts when
     * its folder is on the node, also as an image of another store around this
     * folder (#3890). A lookup that fails counts as "it is there".
     *
     * A kept copy of another image in the folder counts too, also when that
     * image is in Recently Deleted: see Image::keptCopyInside(). So does the
     * image store of another storage node record of the machine (#3890): see
     * Image::assertNoOtherStore().
     *
     * An image in Recently Deleted that has its own files in the folder counts
     * too: see Image::deletedImageRefusal() (#3781). One that was restored
     * after this task began is one of those, or the next try of the client
     * would take its files.
     *
     * The text names the outer path as the one to change. A path change moves
     * no files, so with a new path for the inner image its files would stay in
     * this folder with nothing to protect them.
     *
     * The session to the node stays open for _asideBeforeCommit(). checkout()
     * closes it.
     *
     * @throws \Exception also when the images, Recently Deleted or the node
     *                    cannot be read
     *
     * @return void
     */
    private function _assertNoImageInside()
    {
        $imageID = (int)$this->Image->get('id');
        $root = (string)$this->StorageNode->get('ftppath');
        try {
            $this->Image->assertNoOtherStore(
                (object)[
                    'id' => (int)$this->StorageNode->get('id'),
                    'name' => (string)$this->StorageNode->get('name'),
                    'ip' => (string)$this->StorageNode->get('ip'),
                    'storagegroupID' => (int)$this->StorageNode->get('storagegroupID'),
                    'ftppath' => $root
                ],
                (string)$this->Task->get('createdTime')
            );
        } catch (ImageProtected $e) {
            throw new \Exception(
                sprintf(
                    /* translators: %s is the sentence that gives the reason */
                    _('%s This upload is kept in the capture folder for at least 7 days after the upload.'),
                    $e->getMessage()
                ),
                0,
                $e
            );
        }
        $inside = Image::foldersInside((string)$this->Image->get('path'), $imageID);
        $here = $inside ? StorageNode::itemsAt(
            'image',
            (int)$this->StorageNode->get('storagegroupID'),
            (string)$this->StorageNode->get('ip'),
            $root
        ) : [];
        $found = array_intersect_key($inside, array_column($here, null, 'id'));
        $copy = null;
        $dest = rtrim($root, '/') . '/' . trim((string)$this->Image->get('path'), '/');
        if (!$found) {
            $this->_connectNode();
            try {
                foreach (array_merge($inside, Image::foldersInsideStores($dest, $imageID)) as $row) {
                    if (!self::$FOGSSH->isGone($dest . '/' . $row['below'])) {
                        $found = [$row];
                        break;
                    }
                }
                $copy = $found ? null : Image::keptCopyInside(
                    self::$FOGSSH,
                    $dest,
                    (int)$this->StorageNode->get('storagegroupID'),
                    (string)$this->StorageNode->get('ip'),
                    $root,
                    $imageID
                );
            } catch (\Throwable $e) {
                // The text that captureDestinationExists() has for this.
                throw new \Exception(
                    sprintf(_('Unable to verify the capture destination: %s'), $dest) . ' (' . $e->getMessage() . ')',
                    0,
                    $e
                );
            }
        }
        if ($found) {
            throw new \Exception(
                sprintf(
                    _('The folder of image %1$s contains the folder of image %2$s, so this capture would remove the files of %2$s. Nothing was moved or deleted. Change the image path of %1$s to a folder of its own.'),
                    $this->Image->get('name'),
                    reset($found)['name']
                )
            );
        }
        if ($copy) {
            throw new \Exception(
                sprintf(
                    $copy['binned']
                        ? _('The folder of image %1$s contains %2$s, a kept copy of image %3$s, which is in Recently Deleted. This capture would remove that copy. Nothing was moved or deleted. Move the copy out of that folder, or change the image path of %1$s to a folder of its own.')
                        : _('The folder of image %1$s contains %2$s, a kept copy of image %3$s, so this capture would remove that copy. Nothing was moved or deleted. Move the copy out of that folder, or change the image path of %1$s to a folder of its own.'),
                    $this->Image->get('name'),
                    $copy['path'],
                    $copy['name']
                )
            );
        }
        $why = Image::deletedImageRefusal(
            (string)$this->Image->get('path'),
            [[
                (int)$this->StorageNode->get('storagegroupID'),
                (string)$this->StorageNode->get('ip'),
                $root
            ]],
            $dest,
            $imageID,
            (string)$this->Task->get('createdTime')
        );
        if (null !== $why) {
            throw new \Exception($why);
        }
    }
    /**
     * Reads the image again, now that this capture has the lock (#3532).
     *
     * The wait can be long. The object from before it would save the whole old
     * row after the move: a new path, a Protected flag and the generation of
     * the capture this one waited for would all go back.
     *
     * The lock and the folder checks are for the path that the task started
     * with. So with another path, or with no image, nothing lands: FOS asks
     * again, and that request starts with the new path.
     *
     * Nothing lands either while FOG changes the engine of the image (#3643):
     * it deletes the files of that folder. The task is not committed yet, so
     * FOS asks again until the change is done.
     *
     * @throws \Exception
     *
     * @return void
     */
    private function _reloadImage()
    {
        $image = new Image((int)$this->Image->get('id'));
        if (!$image->wasFound()) {
            throw new \Exception(
                sprintf(
                    _('Image %s could not be read after its capture waited. It may be deleted. This upload is kept in the capture folder for at least 7 days after the upload, and nothing was moved or deleted.'),
                    $this->Image->get('name')
                )
            );
        }
        if ((string)$image->get('path') !== (string)$this->Image->get('path')) {
            throw new \Exception(
                sprintf(
                    _('The path of image %s changed while its capture waited. This upload is kept in the capture folder for at least 7 days after the upload, and nothing was moved or deleted. The next try uses the new path.'),
                    $image->get('name')
                )
            );
        }
        if ('' !== ImagingEngine::dataRefusal($image, true)) {
            throw new \Exception(
                sprintf(
                    _('The imaging engine of image %s is being changed. This upload is kept in the capture folder for at least 7 days after the upload, and nothing was moved or deleted.'),
                    $image->get('name')
                )
            );
        }
        $this->Image = $image;
    }

    /**
     * The staging folder of this capture's upload, under the root of a store.
     *
     * A hash can be from an earlier boot, and the later boot captured over NFS
     * (#4130). With the mark of UploadToken::askedAgain(), only _moveUpload()
     * can tell which folder has the capture. So the text names both.
     */
    private function _uploadFolder(string $root): string
    {
        $nfs = $root . '/dev';
        if ('' === (string)$this->Task->get('uploadTokenHash')) {
            return $nfs;
        }
        $https = $root . '/' . UploadToken::STAGING;
        if (!UploadToken::askedAgain((int)$this->Task->get('id'))) {
            return $https;
        }
        /* translators: %1$s and %2$s are folders */
        return sprintf(_('%1$s or %2$s'), $https, $nfs);
    }

    /**
     * Ask a question about the store of this capture. A refusal says where the
     * upload is. The text of a failed query goes to the log, not to the client.
     *
     * @param callable $ask
     *
     * @throws \Exception
     *
     * @return mixed
     */
    private function _askStore(callable $ask)
    {
        try {
            return $ask();
        } catch (\Exception $e) {
            $why = $e->getMessage();
            if ($e instanceof \PDOException) {
                self::logFault($why);
                $why = _('The server could not resolve the image storage.');
            }
            $pin = (int)$this->Task->get('capturePathID');
            try {
                $root = $pin ? StoragePaths::poolFtpPath($pin) : rtrim((string)$this->StorageNode->get('ftppath'), '/');
            } catch (\PDOException $fault) {
                self::logFault($fault->getMessage());
                $root = '';
            }
            $kept = '' === $root
                ? _('The upload is kept in the capture folder for at least 7 days after the upload. Nothing was moved or deleted.')
                /* translators: %s is a folder */
                : sprintf(_('The upload is kept in %s for at least 7 days after the upload. Nothing was moved or deleted.'), $this->_uploadFolder($root));
            // Not every reason ends with a period. U+3002 is the one of a
            // Japanese or Chinese text.
            $stop = preg_match('/[.\x{3002}]$/Du', $why) ? ' ' : '. ';
            throw new \Exception($why . $stop . $kept, 0, $e);
        }
    }

    /**
     * Recheck the store of a capture while the landing lock is held. The
     * caller read the image after it got the lock, for a capture with no pin.
     *
     * The keep number of the image can change while the capture runs, so the
     * node is asked again whether it can archive on a pool (#4001).
     *
     * @param bool $isConnected Is the SSH session to the node open?
     */
    private function _checkCapturePool(bool $isConnected = false): ?array
    {
        $pin = (int)$this->Task->get('capturePathID');
        if (!$pin) {
            $this->_askStore(function (): void {
                StoragePaths::assertCaptureStore($this->Image, $this->StorageNode, 0);
            });
            return null;
        }
        $nodeID = (int)$this->StorageNode->get('id');
        $task = new Task((int)$this->Task->get('id'));
        $pool = $this->_askStore(static function () use ($nodeID, $pin): array {
            return StoragePaths::capturePool($nodeID, $pin);
        });
        $this->_reloadImage();
        $placed = $this->_askStore(function (): ?int {
            return StoragePaths::capturePlacement($this->Image, $this->StorageNode);
        });
        if ((int)$task->get('capturePathID') !== $pin
            || (int)$task->get('storagenodeID') !== $nodeID
            || (int)$task->get('imageID') !== (int)$this->Image->get('id')
            || $pool['path'] !== $this->StorageNode->get('path')
            || $pool['ftppath'] !== $this->StorageNode->get('ftppath')
            || $pin !== $placed
        ) {
            throw new \RuntimeException(sprintf(
                _('The capture placement changed. The upload remains in %s for at least 7 days after the upload, and Current was not moved.'),
                $this->_uploadFolder($pool['ftppath'])
            ));
        }
        if (StoragePaths::needsPoolArchive($this->Image, $this->StorageNode)) {
            $this->_askStore(function () use ($isConnected): void {
                try {
                    if (!$isConnected) {
                        $this->_connectNode();
                    }
                    StoragePaths::assertPoolArchive($this->StorageNode, self::$FOGSSH);
                } finally {
                    if (!$isConnected) {
                        self::$FOGSSH->disconnect();
                    }
                }
            });
        }
        return $pool;
    }

    /**
     * Opens the SSH session to the node of the capture.
     *
     * @throws \Exception when there is no session
     *
     * @return void
     */
    private function _connectNode()
    {
        if (!$this->_openSession($this->StorageNode, self::$FOGSSH, true)) {
            // The answer goes to the computer that images, so the refusal, which
            // has the address of the node, goes to the log only.
            $text = _('Unable to connect to ssh during move upload');
            self::logFault(
                sprintf(
                    'Task %d: storage node %s: %s',
                    (int)$this->Task->get('id'),
                    $this->StorageNode->get('name'),
                    self::$FOGSSH->failureText($text)
                )
            );
            throw new \Exception($text);
        }
    }
    /**
     * Opens an SSH session to a storage node, with the login of its record.
     *
     * @param StorageNode $node The node.
     * @param object      $ssh  The session.
     * @param bool        $own  Whether it is the node of the capture. Only that
     *                          one gets the storage account of this server.
     *
     * @return bool
     */
    private function _openSession($node, $ssh, bool $own): bool
    {
        $sshUser = $node->get('user');
        $sshPass = $node->get('pass');
        // A storage node reads no password from the database (#2998, ADR
        // 0063): its own storage account is in its config (TFTP_FTP_*).
        if ($own
            && NodeWrites::active()
            && defined('TFTP_FTP_USERNAME')
            && defined('TFTP_FTP_PASSWORD')
            && '' !== (string)TFTP_FTP_PASSWORD
        ) {
            $sshUser = (string)TFTP_FTP_USERNAME;
            $sshPass = (string)TFTP_FTP_PASSWORD;
        }
        $ssh->username = $sshUser;
        $ssh->password = $sshPass;
        $ssh->host = $node->get('ip');
        // The node's own ssh port, not only FOG_SSH_PORT (forum 18303).
        return (bool)$ssh->connect('', $node->sshPort());
    }
    /**
     * Function moves the images from dev into root when upload
     * tasking is finished.
     *
     * checkout() holds the lock of the folder: _lockLanding().
     *
     * @param int|null $asideGeneration What _asideBeforeCommit() answered.
     *
     * @throws Exception
     * @return void
     */
    private function _moveUpload($asideGeneration = null)
    {
        if (!$this->Task->isCapture()) {
            return;
        }
        if (!(self::hasRequestParam('mac')
            && is_string(self::requestParam('mac')))
        ) {
            return;
        }
        $macftp = strtolower(
            str_replace(
                [
                    ':',
                    '-',
                    '.'
                ],
                '',
                basename(self::requestParam('mac'))
            )
        );
        // Read before anything moves: when it fails, FOS asks again (#4188).
        $capturedSize = $this->Task->capturedSize();
        // A capture that holds an upload token (#3028) wrote over HTTPS into
        // dev-https/<host MAC>, a folder no NFS client can write. Any other
        // capture wrote over NFS into dev/<MAC>. A task with no hash takes
        // dev/<MAC>. A task with a hash takes dev-https/<MAC>, except after a
        // later boot over NFS (below). A missing folder ends the checkout.
        $nfs = sprintf(
            '%s/dev/%s',
            $this->StorageNode->get('ftppath'),
            $macftp
        );
        $src = $nfs;
        $staged = '' !== (string)$this->Task->get('uploadTokenHash');
        $isPart = function ($entry): bool {
            $suffix = UploadToken::PART_SUFFIX;
            return substr((string)$entry, -strlen($suffix)) === $suffix;
        };
        if ($staged) {
            $hostDir = UploadToken::macDir((string)self::$Host->get('mac'));
            if ('' === $hostDir) {
                throw new \Exception(_('Unable to find the capture folder of the host'));
            }
            $src = sprintf(
                '%s/%s/%s',
                $this->StorageNode->get('ftppath'),
                UploadToken::STAGING,
                $hostDir
            );
        }
        $dest = sprintf(
            '%s/%s',
            rtrim((string)$this->StorageNode->get('ftppath'), '/'),
            trim((string)$this->Image->get('path'), '/')
        );
        $this->_connectNode();
        // The mount of the pool comes before any look at the upload folders.
        // With no mount, the folders below the mount point are not the upload.
        // They would read as a capture with no files, or clear the hash.
        if ((int)$this->Task->get('capturePathID') > 0) {
            try {
                $pool = $this->_checkCapturePool(true);
                if (!$pool || !self::$FOGSSH->matchesCapturePool($pool['path'], $pool['ftppath'], $pool['uuid'])) {
                    throw new \RuntimeException(sprintf(
                        _('The capture pool mount or its SFTP alias is unavailable. The upload remains in %s for at least 7 days after the upload.'),
                        $this->_uploadFolder($pool['ftppath'])
                    ));
                }
            } catch (\Throwable $e) {
                self::$FOGSSH->disconnect();
                throw $e;
            }
        }
        // The hash can be from an earlier boot of the task (#4130). The PC then
        // booted again and captured over NFS, so dev/<MAC> is newer. Both
        // times are from the node. Each NFS client can write dev/<MAC>, so the
        // folder counts only with the mark of UploadToken::askedAgain(). With
        // no HTTPS folder there is no choice, and the checkout ends below: the
        // capture landed before, or the PC captured to another node.
        $entries = $staged ? self::$FOGSSH->listDir($src) : null;
        $written = is_array($entries) && false !== @self::$FOGSSH->sftp_lstat($nfs)
            ? self::$FOGSSH->listDir($nfs)
            : [];
        if ([] !== $written) {
            // The newest time of a folder and its files, 0 when one is unknown.
            $newest = function (string $dir, $names): int {
                if (!is_array($names)) {
                    return 0;
                }
                $times = [];
                foreach (array_merge([''], $names) as $name) {
                    $stat = @self::$FOGSSH->sftp_lstat('' === $name ? $dir : $dir . '/' . $name);
                    $times[] = is_array($stat) ? (int)($stat['mtime'] ?? 0) : 0;
                }
                return min($times) > 0 ? max($times) : 0;
            };
            $https = $newest($src, $entries);
            $later = $newest($nfs, $written);
            if ($https < 1 || $later < 1 || $later >= $https) {
                // The hash goes before the move. A retry then never takes the
                // partial HTTPS folder over the capture that landed.
                if ($https < 1 || $later <= $https
                    || !UploadToken::askedAgain((int)$this->Task->get('id'))
                    || !ContentToken::storeTaskHash($this->Task, 'uploadTokenHash', '', ContentToken::defaultIo())
                ) {
                    self::$FOGSSH->disconnect();
                    throw new \Exception(
                        sprintf(
                            '%s %s: %s',
                            _('FOG cannot tell which upload is the new capture. It keeps the previous image. Cancel this task and create a new one.'),
                            _('If a new task fails too, delete this folder on the storage node'),
                            $nfs
                        )
                    );
                }
                $src = $nfs;
                $staged = false;
            }
        }
        // A token was minted, but FOS may not have used it: a lost or unusable
        // reply leaves FOS on NFS, and dev-https/<MAC> stays as prepareFolder()
        // left it, with no new file. Moving that over the image would delete the previous
        // image for nothing. So the staging folder must hold a committed file
        // (not a .part, not a dotfile), or the checkout fails and both stay.
        if ($staged) {
            $committed = is_array($entries) ? array_filter(
                $entries,
                function ($entry) use ($isPart): bool {
                    $entry = (string)$entry;
                    return '' !== $entry && '.' !== $entry[0] && !$isPart($entry);
                }
            ) : [];
            if (!$committed) {
                self::$FOGSSH->disconnect();
                throw new \Exception(
                    sprintf(
                        '%s: %s. %s',
                        _('No file was uploaded over HTTPS; the previous image is kept'),
                        $src,
                        _('Cancel this task and create a new one.')
                    )
                );
            }
        }
        // Check before touching either the destination or its recovery copy.
        try {
            $hasDestination = self::$FOGSSH->captureDestinationExists(
                (string)$this->StorageNode->get('ftppath'),
                (string)$this->Image->get('path')
            );
        } catch (\Throwable $e) {
            self::$FOGSSH->disconnect();
            throw $e;
        }
        // Move any existing image aside instead of deleting it up front. If the
        // rename below fails we can put it back, rather than having destroyed
        // the previous image for a capture that never landed.
        //
        // The copy of an earlier capture can still be at $backup (#3494): the
        // request ended early, or a delete failed. It gets a name of its own
        // ($parked), and nothing is deleted before this capture landed. So a
        // retry, or a crash between two steps, never costs a copy that no
        // landed capture replaced.
        $backup = $dest . \FOG\Items\Image::ASIDE;
        $parked = '';
        $notAside = sprintf(
            '%s: %s',
            _('Unable to move the existing image aside'),
            $dest
        );
        $notLanded = sprintf(
            '%s: %s -> %s. %s',
            _('Unable to move the captured image into place'),
            $src,
            $dest,
            _('Check the capture folder is owned by and writable to the storage node user')
        );
        // No capture to land: a retry after the capture landed. Nothing is
        // touched.
        if (false === @self::$FOGSSH->sftp_lstat($src)) {
            self::$FOGSSH->disconnect();
            throw new \Exception($notLanded);
        }
        // A lookup that failed reads as "not there". That is safe: a rename
        // onto a folder that is there fails.
        $hasBackup = false !== @self::$FOGSSH->sftp_lstat($backup);
        // With no image at $dest, a copy at $backup is the image that a
        // checkout moved aside before it stopped. It is the previous copy.
        $moved = $hasDestination || $hasBackup;
        $keep = $moved ? \FOG\Util\ImageGenerations::keepFor($this->Image) : 0;
        if ($hasDestination) {
            try {
                // Asked here only for a copy that was not there before.
                $generation = $hasBackup ? $asideGeneration ?? $this->_asideGeneration($dest) : 0;
            } catch (\Throwable $e) {
                self::$FOGSSH->disconnect();
                throw $e;
            }
            if ($hasBackup && !self::_nameFits($this->_asideName($dest, $generation))) {
                // An old image path with a very long name: there is no room
                // for a second copy. With the history on, the copy must stay
                // until a new one has landed, so nothing is moved. With it off
                // the copy goes now: the capture that replaced it has landed.
                if ($keep > 0) {
                    self::$FOGSSH->disconnect();
                    throw new \Exception(
                        sprintf(
                            _('The folder name of the image is too long to keep a second replaced copy beside it, and %s is there. Nothing was moved. Shorten the image path, or set Generations to keep to 0. A shorter path is for new captures only: FOG does not move the existing folder.'),
                            $backup
                        )
                    );
                }
                $held = '';
                $left = $this->_dropCopy($backup, $held);
                if ('' !== $left) {
                    self::$FOGSSH->disconnect();
                    throw new \Exception(
                        '' === $held
                            ? sprintf('%s: %s', _('Unable to delete an older kept copy of the image'), $left)
                            : sprintf(
                                _('The folder name of the image is too long to keep a second replaced copy beside it, and %1$s must stay: %2$s. Nothing was moved. Shorten the image path. A shorter path is for new captures only: FOG does not move the existing folder.'),
                                $left,
                                $held
                            )
                    );
                }
            } elseif ($hasBackup) {
                // With the history off that copy goes when this one has
                // landed. When the delete of the one before it cannot end,
                // stop here: else each capture would leave one more. One that
                // must stay stops nothing: the copy that this run parks gets
                // another name for its delete.
                $drop = $backup . \FOG\Util\ImageArchiveStore::DROP;
                if ($keep < 1 && '' === $this->_whyHeld($drop) && !self::$FOGSSH->delete($drop)) {
                    self::$FOGSSH->disconnect();
                    throw new \Exception(
                        sprintf(
                            '%s: %s',
                            _('Unable to delete an older kept copy of the image'),
                            $drop
                        )
                    );
                }
                $parked = $this->_parkCopy($backup, $dest, $generation);
                if ('' === $parked) {
                    self::$FOGSSH->disconnect();
                    throw new \Exception($notAside);
                }
            }
            if (!self::$FOGSSH->sftp_rename($dest, $backup)) {
                if ('' !== $parked) {
                    self::$FOGSSH->sftp_rename($parked, $backup);
                }
                self::$FOGSSH->disconnect();
                throw new \Exception($notAside);
            }
        }
        if (!self::$FOGSSH->sftp_rename($src, $dest)) {
            // Only what this run moved goes back: a copy that was at $backup
            // with no image beside it does not become the live image.
            if ($hasDestination && self::$FOGSSH->sftp_rename($backup, $dest) && '' !== $parked) {
                self::$FOGSSH->sftp_rename($parked, $backup);
            }
            self::$FOGSSH->disconnect();
            throw new \Exception($notLanded);
        }
        // A .part file is a piece that was never committed. It is swept only
        // after the rename: the endpoint never recreates the staging folder,
        // so once it has moved no put or commit can add to it, and a sweep
        // before the rename would race a commit still in flight. The capture
        // has landed by now, so a failed delete is logged, not thrown: a
        // throw here would make the checkout retry move a folder that is gone.
        //
        // $partial collects what this move could not finish. The audit row
        // keeps only the first text and cuts a long one, so they go in one
        // text below, the one with the previous copy's path first (#3494).
        $partial = [];
        if ($staged) {
            foreach ((array)self::$FOGSSH->listDir($dest) as $entry) {
                if ($isPart($entry)
                    && !self::$FOGSSH->unlinkFile($dest . '/' . $entry)
                ) {
                    $partial[] = sprintf(
                        '%s: %s',
                        'Image captured; an uncommitted upload file was not deleted',
                        $dest . '/' . $entry
                    );
                }
            }
        }
        // The replaced copies: this one, and any that an earlier capture kept.
        // Never fatal: the capture has landed, so a throw here would trade a
        // folder on the disk for a task that never ends.
        if ($moved) {
            $partial = array_merge($this->_settleCopies($dest, $parked, $keep), $partial);
        }
        if ($partial) {
            Audit::markOutcome(Audit::PARTIAL, implode('; ', $partial));
        }
        self::$FOGSSH->sftp_chmod($dest, 0775);
        // Sector size, read out of the image's own sfdisk dump while the
        // session to the node is still open.
        //
        // FOS wrote it there at capture and has refused a cross-sector-size
        // deploy off the same line since ADR-0005 -- the server simply never
        // looked. Reading it here rather than having FOS post it means no init
        // release is needed for the server to know something already on disk.
        //
        // Candidate order matches validateImageSectorSize() in funcs.sh
        // exactly: minimum, then partitions, then the legacy original name.
        // Two readers of one fact have to agree on WHICH file, or they can
        // disagree about one image.
        //
        // Disk 1 only. A multi-disk capture could in principle mix sector
        // sizes across disks and one column cannot say so; FOS still checks
        // every disk at deploy, which is where the refusal actually lives.
        // This is for showing an operator what they have, not for deciding.
        $sectorSize = 0;
        foreach (
            [
                'minimum.partitions',
                'partitions',
                'original.partitions'
            ] as $suffix
        ) {
            $dump = self::$FOGSSH->readFile(
                sprintf('%s/d1.%s', $dest, $suffix)
            );
            if ('' === $dump) {
                continue;
            }
            $sectorSize = Image::parseSectorSize($dump);
            if ($sectorSize > 0) {
                break;
            }
        }
        if ($sectorSize > 0) {
            $this->Image->set('sectorsize', $sectorSize);
        }
        // Measured on the node, over the session already open. This used to
        // happen only for format 1 (partimage), and with a local
        // getFilesize() the node may not share. So every other capture showed
        // "0 iB" on the server until the next FOGImageSize pass, up to
        // IMAGESIZESLEEPTIME (3600s) later. Refs #1814.
        $this->Image->set('srvsize', self::$FOGSSH->size($dest));
        self::$FOGSSH->disconnect();
        if ($this->Image->get('format') == 1) {
            $this->Image->set('format', 0);
        }
        // Stamp the image with the architecture of the machine that made it.
        //
        // An image cannot discover its own architecture, and does not have
        // to: a capture requires the host to PXE boot, and IpxeBootMenu records
        // hostArch on that same boot before FOS even loads. So by the time
        // this runs the capturing host's architecture is already known and
        // this is a copy, not an inference -- no FOS change and no new
        // endpoint were needed for it.
        //
        // Guarded rather than assumed. A host that somehow reaches here with
        // no recorded architecture leaves the image NULL, which
        // Architecture::canRun() reads as "allow" -- the same state every
        // image captured before schema step 370 is already in.
        //
        // The id copies straight across (schema step 372): both sides point
        // at the same `architectures` row, so there is nothing to normalize
        // here any more and no way for the two to spell it differently.
        $capturedArchID = (int)self::$Host->get('archID');
        if ($capturedArchID > 0) {
            $this->Image->set('archID', $capturedArchID);
        }
        // #2429: a capture is a new generation of the image. The manifest and
        // the verifications of the older generations describe files that are
        // gone, so the manifests go. The verifications stay as they are: a
        // verified or failed row of an older generation reads as Stale
        // (ImageIntegrity::derive()), and the next FOGImageVerify pass
        // replaces it. The image row is saved first: the generation is what
        // ties a manifest to a capture.
        $generation = (int)$this->Image->get('generation') + 1;
        $this->Image->set('generation', $generation);
        $observedOS = $this->captureOS['detected'] ?? null;
        $this->Image->set('detectedOS', null === $observedOS ? null : json_encode($observedOS, JSON_THROW_ON_ERROR));
        // An operating system that a person chose during the capture stays.
        // Also when a person took the operating system off the image while the
        // capture ran: the files were captured as that system.
        if (null !== $this->captureOS && (int)$this->Image->get('osID') < 1
            && (($this->captureOS['auto'] ?? false) || $this->Image->detectsOS())
        ) {
            $this->Image->set('osID', $this->captureOS['osID']);
        }
        // NULL: the capture checked in before the upgrade, and its sizes are
        // in the image already (#4188).
        if (null !== $capturedSize) {
            $this->Image->set('size', $capturedSize);
        }
        // #3574: the capture replaced an imported WIM file. Its own file has
        // one index and an image.json. The image has data of its engine again
        // (#3690).
        $this->Image->set('wimIndex', 1)
            ->set('wimAppliedBytes', 0)
            ->set('dataState', ImagingEngine::DATA_READY);
        $generationSaved = $this->Image
            ->set(
                'deployed',
                self::niceDate()->format('Y-m-d H:i:s')
            )->save();
        // The upload is in the image folder and the new generation is saved:
        // the newest-copy flag the Complete save wrote as 2 (landing) is now
        // 1 (landed), and only then may the replicator hand the source back
        // (#2961, ADR 0060). A capture into the primary group wrote no flag,
        // and the conditional UPDATE changes nothing. A throw above leaves
        // the 2 for the revert in checkout(). A failure of this write is not
        // fatal: the move cannot be run twice, and a 2 left in place only
        // keeps the branch as the source. save() returns false on a database
        // error and does not throw: the generation is then unchanged, and a 1
        // would let handBack() match the old generation, so the 2 stays.
        try {
            if (!$generationSaved) {
                throw new \RuntimeException('the image generation was not saved');
            }
            ImageSource::landed(
                (int)$this->Image->get('id'),
                (int)$this->StorageNode->get('storagegroupID')
            );
        } catch (\Throwable $e) {
            Audit::markOutcome(
                Audit::PARTIAL,
                sprintf(
                    '%s: %s',
                    // Untranslated, as above.
                    'Image captured; the newest-copy flag stays landing',
                    $e->getMessage()
                )
            );
        }
        if ($generationSaved) {
            try {
                (new ImageArchiveManager())->recordCaptureSettings($this->Image);
            } catch (\Throwable $e) {
                Audit::markOutcome(
                    Audit::PARTIAL,
                    sprintf('Image captured; its generation settings were not recorded: %s', $e->getMessage())
                );
            }
            if (null !== $this->_captureFacts) {
                try {
                    CaptureFacts::record(
                        (int)$this->Image->get('id'),
                        $generation,
                        (string)$this->Image->get('path'),
                        $this->_captureFacts
                    );
                } catch (\Throwable $e) {
                    // Not fatal: the capture has landed.
                    self::logFault(
                        sprintf(
                            'The partition facts of image %d were not stored: %s',
                            (int)$this->Image->get('id'),
                            $e->getMessage()
                        )
                    );
                }
            }
        }
        // Deliberately NOT fatal, for the reason of the previous copy above:
        // the capture has landed. A failure here is marked PARTIAL.
        try {
            $imageID = (int)$this->Image->get('id');
            (new ImageManifestFileManager())->purgeOlder($imageID, $generation);
        } catch (\Throwable $e) {
            Audit::markOutcome(
                Audit::PARTIAL,
                sprintf(
                    '%s: %s',
                    // Untranslated, as above.
                    'Image captured; the integrity records were not reset',
                    $e->getMessage()
                )
            );
        }
        // Marking the node the capture wrote to as due makes its 60 second look
        // build the manifest and verify the copy within about a minute, not at
        // the next full pass (up to an hour). Until then a deploy falls back to
        // NFS or waits: HTTPS and Require Verified need a verified manifest of
        // the current generation (ADR 0046), the replicator holds the image
        // with IMAGEVERIFYREPAIR on (#2429), and a generation that the next
        // capture archives first keeps no checksums on a storage node (ADR
        // 0059). Not fatal: the capture has landed, and the full pass still
        // verifies it.
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') > 0) {
            try {
                (new ImageVerificationManager())->markDue(
                    (int)$this->Image->get('id'),
                    (int)$this->StorageNode->get('id')
                );
            } catch (\Throwable $e) {
                Audit::markOutcome(
                    Audit::PARTIAL,
                    sprintf(
                        '%s: %s',
                        // Untranslated, as above.
                        'Image captured; the capture node was not marked for verification',
                        $e->getMessage()
                    )
                );
            }
        }
    }
    /**
     * Handles task checkout
     *
     * @throws Exception
     * @return void
     */
    public function checkout()
    {
        self::randWait();
        if ($this->Task->isSnapinTasking()) {
            die('##');
        }
        $endLanding = null;
        try {
            // A WIM task completes only for the WinPE runner, a Partclone
            // task only for FOS (#3029), as at check-in.
            if ($this->imagingTask) {
                $runner = ImagingEngine::runnerFromRequest();
                // An archived multicast is judged by its own rule too: the
                // image can have another engine now. The lasting link names
                // the session after udp-sender's exit completed it.
                $msID = $this->Task->isMulticast()
                    ? (int)$this->Task->get('multicastSessionID') : 0;
                if (ArchiveUnicast::selected($this->Task)
                    || ($msID > 0 && null !== (new MulticastSession($msID))->archiveGeneration())
                ) {
                    ArchiveUnicast::assertRunner($runner);
                } else {
                    // true: the data state does not matter here (#3690). The
                    // disk is written already, and FOS repeats a refused
                    // checkout with no end. The check-in is the gate.
                    ImagingEngine::assertAllowed($this->Image, $this->Task->isMulticast(), $runner, true);
                }
            }
            Audit::record([
                'type' => 'task.complete',
                'authSource' => Audit::SOURCE_ANONYMOUS,
                'subjectType' => 'task',
                'subjectID' => (int)$this->Task->get('id'),
                'subjectLabel' => BootToken::label($this->Task, self::$Host),
                'renderable' => 1
            ]);
            // FOS calls this in a loop until the answer is exactly '##'
            // (fog.imgcomplete), so a throw anywhere below runs this method
            // again. The order is what makes that safe (#2458): checks first,
            // then the commit (the host update and the task save), then the
            // one step a capture cannot repeat, then the steps that run once
            // and whose failure only gets logged. Nothing that a retry would
            // repeat runs before the commit.
            //
            // A hostless task (an unregistered machine, found by its boot
            // token) has no host row. Every write to the host below is
            // skipped for it: there is nothing to reset, stamp or update,
            // and self::$Host is an empty Host.
            $hostless = $this->Task->isHostless();
            if (!$hostless && !self::$Host->isValid()) {
                // NOT '##'. That string is what FOS reads as success, and
                // it was thrown here -- so the catch below echoed it
                // verbatim and FOS moved on satisfied, while the task was
                // never saved and the host was never updated. A
                // completion that did not happen must not be reported as
                // one.
                throw new \Exception(
                    _('Host is not valid; the task cannot be completed')
                );
            }
            $updateFields = [];
            if (!$hostless) {
                self::$Host
                    ->set('pub_key', '')
                    ->set('sec_tok', '')
                    // Clearing sec_tok without the grace token would leave a
                    // secret behind that nothing can use but that still sits
                    // in the database.
                    ->set('prev_sec_tok', '')
                    // The vouch belonged to the key just cleared. After a
                    // deploy the next first handshake earns it back
                    // (FOGPage::authorize()).
                    ->set('sec_vouched', 0)
                    // On completetion reset token and lock
                    ->set('token', self::createSecToken())
                    ->set('tokenlock', false)
                    ->set('tokenlocktime', 0);
                $updateFields = [
                    'pub_key' => self::$Host->get('pub_key'),
                    'sec_tok' => self::$Host->get('sec_tok'),
                    'prev_sec_tok' => self::$Host->get('prev_sec_tok'),
                    'sec_vouched' => self::$Host->get('sec_vouched'),
                    'token' => self::$Host->get('token'),
                    'tokenlock' => self::$Host->get('tokenlock'),
                    'tokenlocktime' => self::$Host->get('tokenlocktime')
                ];
            }
            $isDeploy = $this->Task->isDeploy();
            $deployedAt = '';
            if ($isDeploy) {
                $deployedAt = self::niceDate()->format('Y-m-d H:i:s');
                if (!$hostless) {
                    self::$Host->set('deployed', $deployedAt);
                    $updateFields['deployed'] = self::$Host->get('deployed');
                }
            }
            // A capture lands on a node that can take it, or FOS retries and
            // the upload stays in dev/<mac> (#2961). Nothing is written yet.
            // The group of that node is the group that will hold the newest
            // copy (ImageSource, ADR 0060).
            $isCapture = !$isDeploy && $this->Task->isCapture();
            $landGroup = 0;
            $asideGeneration = null;
            $promoted = null;
            $deploymentRecorded = false;
            if ($isCapture) {
                if ((int)$this->Task->get('capturePathID') > 0) {
                    $this->StorageNode = $this->_askStore([$this->Task, 'pinnedCaptureNode']);
                }
                ImageSource::assertLandable($this->StorageNode);
                $BootNode = $this->_otherBootNode($this->StorageNode, true);
                if ($BootNode) {
                    $this->_assertSameDisk($this->StorageNode, $BootNode, true);
                }
                // Held until the end of this method (#3532).
                $endLanding = $this->_lockLanding();
                $this->_reloadImage();
                $menuCapture = ClientCapture::taskReceipt((int)$this->Task->get('id'))['user'] > 0;
                // An image with an operating system can land without an
                // admission: a person may have turned the detection on
                // while this capture ran.
                if ($menuCapture
                    || ($this->Image->detectsOS() && (int)$this->Image->get('osID') < 1)
                    || 'checkout' === (string)self::requestParam('captureos')
                    || CaptureOSAdmission::isBound((int)$this->Task->get('id'))
                ) {
                    if ((int)self::requestParam('capturetask') !== (int)$this->Task->get('id')) {
                        throw new \RuntimeException(_('The capture operating system admission belongs to another task.'));
                    }
                    $this->captureOS = CaptureOSAdmission::authorize(
                        $this->Task,
                        $this->Image,
                        ReportToken::posted(),
                        (string)self::requestParam('capturesource'),
                        (string)self::requestParam('capturediskseq'),
                        null,
                        false,
                        $menuCapture
                    );
                    if (true !== ($this->captureOS['admitted'] ?? false)) {
                        throw new \RuntimeException(_('The capture operating system admission is missing or belongs to another source.'));
                    }
                }
                $this->_checkCapturePool();
                try {
                    $this->_assertNoImageInside();
                    $asideGeneration = $this->_asideBeforeCommit();
                } finally {
                    self::$FOGSSH->disconnect();
                }
                $landGroup = (int)$this->StorageNode->get('storagegroupID');
                // The partition facts go into the image record, so they need
                // the report token of this task (#2549, #4025). Checked here,
                // because the task is Complete later. A refusal is silent, as
                // in service/diskhealth.php, and the capture goes on.
                $facts = (string)filter_input(INPUT_POST, 'capturefacts');
                if ('' !== $facts
                    && ImagingEngine::WIM !== $this->Image->get('engine')
                    && '' === ReportToken::refusalForHash(
                        (string)$this->Task->get('reportTokenHash'),
                        ReportToken::posted()
                    )
                ) {
                    $this->_captureFacts = CaptureFacts::parse($facts);
                }
            }
            // What the task was, so a capture whose upload cannot be moved
            // can be put back below.
            $previousState = $this->Task->get('stateID');
            $previousPct = $this->Task->get('pct');
            $previousPercent = $this->Task->get('percent');
            // The commit. Nothing that a retry would repeat has run, so a
            // throw from here to the end of this block leaves FOS to try
            // again from a clean start.
            //
            // The host update, the task save and the task.completed webhook
            // event are one transaction (ADR 0051 section 6): a crash cannot
            // lose the event or announce a save that did not happen. A
            // refused event insert is logged and never fails the task.
            $commit = function () use (
                $hostless,
                $updateFields,
                $isCapture,
                $isDeploy,
                $landGroup,
                &$promoted,
                &$deploymentRecorded
            ) {
                // The host row is locked before the task row, the order of
                // DirectoryOperation::claim() and of a host delete, so that
                // these cannot wait for each other.
                if (!$hostless) {
                    self::$DB->query(
                        'SELECT `hostID` FROM `hosts` WHERE `hostID` = :id FOR UPDATE',
                        [],
                        [':id' => (int)self::$Host->get('id')]
                    )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                }
                $ended = $this->Task->endOnce(
                    self::getCompleteState(),
                    Outbox::TASK_COMPLETED,
                    ['pct' => 100, 'percent' => 100],
                    function () use ($isCapture, $isDeploy, $landGroup, &$promoted, &$deploymentRecorded) {
                        // The newest-copy flag is written in the transaction
                        // that completes the capture task, so a task is never
                        // Complete with the flag missing, and a flag is never
                        // written for a task that did not complete (#2961). A
                        // throw rolls both back.
                        if ($isCapture) {
                            $promoted = ImageSource::promote(
                                (int)$this->Image->get('id'),
                                $landGroup
                            );
                        } elseif ($isDeploy && $this->imagingTask) {
                            $deploymentRecorded = $this->_recordDeploymentCompletion();
                        }
                    }
                );
                if (null === $ended) {
                    throw new \Exception(_('Failed to update Task'));
                }
                // Also for a task that was canceled first: the disk is
                // written, so the client on it needs new keys (#3436).
                $canceled = !$ended
                    && (int)$this->Task->get('stateID') === (int)self::getCancelledState();
                if (($ended || $canceled) && !$hostless) {
                    try {
                        $updatedHost = (new HostManager())->update(
                            ['id' => self::$Host->get('id')],
                            '',
                            $updateFields
                        );
                    } catch (\PDOException $e) {
                        if (PDODB::askedToRestart($e)) {
                            throw $e;
                        }
                        $updatedHost = false;
                    }
                    if (!$updatedHost) {
                        throw new \Exception(_('Failed to update host'));
                    }
                }
                return $ended;
            };
            try {
                $ended = self::$DB->retryTransaction($commit);
            } catch (\PDOException $e) {
                self::logFault(
                    sprintf(
                        'Task %d was not completed: %s',
                        (int)$this->Task->get('id'),
                        $e->getMessage()
                    )
                );
                throw new \Exception(_('Failed to update Task'));
            }
            // Another request ended the task after this one loaded it: a
            // cancel, or an earlier try of FOS whose answer was lost. The task
            // is not changed. FOS gets the answer it got before (#3436).
            if (!$ended) {
                Audit::markOutcome(
                    Audit::FAILED,
                    // Untranslated: an audit row stays in one language (ADR
                    // 0021).
                    'The task had already ended; this completion did not change it'
                );
                self::_sendShutdownHeader($this->Task);
                echo '##';
                return;
            }
            // A capture moves its upload only now: the move cannot be run
            // twice (the retry would find dev/<mac> gone, push the image
            // just captured aside and fail on every try). If it fails, the
            // task goes back to what it was and FOS gets the error, so the
            // retry finds an active task with nothing else done. A task left
            // Complete with the image still in dev/ would lose the capture.
            if ($isCapture) {
                try {
                    $this->_moveUpload($asideGeneration);
                } catch (\Throwable $e) {
                    // The capture did not land: the flag goes back first,
                    // while it is still what promote() left (#2961). A
                    // failure here is logged and does not stop the task
                    // from being put back.
                    if (null !== $promoted) {
                        try {
                            ImageSource::revert(
                                (int)$this->Image->get('id'),
                                $promoted['group'],
                                $landGroup,
                                $promoted['flag']
                            );
                        } catch (\Throwable $revertError) {
                            self::logFault(
                                sprintf(
                                    'The newest-copy flag of image %d could not be put back: %s',
                                    (int)$this->Image->get('id'),
                                    $revertError->getMessage()
                                )
                            );
                        }
                    }
                    $restoreError = '';
                    try {
                        // The row is Complete during the move. A cancel in
                        // that window changes nothing, since it ends only an
                        // active task, and this put-back makes the task
                        // active again. Only while the row still holds that
                        // Complete: another state that was stored during the
                        // move stays (#3447).
                        self::$DB->retryTransaction(
                            function () use ($previousPct, $previousPercent, $previousState) {
                                $stored = self::$DB->query(
                                    'SELECT `taskID` FROM `tasks` WHERE `taskID` = :id'
                                    . ' AND `taskStateID` = :state FOR UPDATE',
                                    [],
                                    [
                                        ':id' => (int)$this->Task->get('id'),
                                        ':state' => (int)self::getCompleteState()
                                    ]
                                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                                $this->Task->load();
                                if (count((array)$stored) < 1) {
                                    return;
                                }
                                $this->Task
                                    ->set('pct', $previousPct)
                                    ->set('percent', $previousPercent)
                                    ->set('stateID', $previousState);
                                if (!$this->Task->save()) {
                                    throw new \Exception(_('Failed to update Task'));
                                }
                            }
                        );
                    } catch (\Throwable $saveError) {
                        $restoreError = $saveError->getMessage();
                    }
                    if ('' === $restoreError) {
                        // The task did not complete after all, so the event
                        // written with the save above must not stand.
                        Outbox::retract(
                            $this->Task,
                            Outbox::TASK_COMPLETED
                        );
                    } else {
                        // The task stays Complete, so the next try of FOS
                        // reaches ackIfAlreadyComplete() and is answered
                        // '##' while the upload is still in dev/. That cannot
                        // be prevented when the database refuses the write,
                        // but it must not be silent: name both failures.
                        $msg = sprintf(
                            _('The captured image is still in the dev folder and the task could not be put back (move failed: %s; task save failed: %s)'),
                            $e->getMessage(),
                            $restoreError
                        );
                        // The outer catch marks the run FAILED with $msg.
                        self::logFault($msg);
                        throw new \Exception($msg, 0, $e);
                    }
                    throw $e;
                }
                // The node's group is not one of the image's groups (a
                // Location plugin's node, say): the capture landed, and no
                // flag moved, so replication does not copy it (#2961).
                // Untranslated, as for the other PARTIAL texts of this file
                // (ADR 0021).
                if (null === $promoted) {
                    Audit::markOutcome(
                        Audit::PARTIAL,
                        sprintf(
                            'Image captured on node %s in storage group %s, which is not one of the image\'s storage groups; it is not replicated',
                            (string)$this->StorageNode->get('name'),
                            (string)$landGroup
                        )
                    );
                }
            }
            // From here the task is Complete and FOS gets '##' whatever
            // happens. Each step runs once. A failure is logged and marks the
            // run PARTIAL (see _afterCommit()); throwing would make FOS
            // retry a task that has no active state left.
            // Add a step here the same way.
            if ($this->Task->isMulticast()) {
                $this->_afterCommit(
                    _('Task completed; the multicast client count was not updated'),
                    function () {
                        $MCTask = (new MulticastSessionAssociation())
                            ->set(
                                'taskID',
                                $this->Task->get('id')
                            )->load('taskID');
                        $MulticastSession = $MCTask->getMulticastSession();
                        // The manager closes a session as soon as udp-sender
                        // exits and leaves this task and its association row
                        // for us (see MulticastSession::complete()). The
                        // session no longer counts clients, so release the
                        // row instead. The same holds for a session that a
                        // host joined again: its count is of the new stream,
                        // and a 0 would let a host rejoin while that stream
                        // runs (#1744). A missing session is left alone:
                        // save() on it would insert an empty row.
                        if ($MulticastSession->isValid()
                            && ($MulticastSession->get('stateID') == self::getCompleteState()
                            || $MulticastSession->isFromEarlierStream($this->Task))
                        ) {
                            $MCTask->destroy();
                        } elseif ($MulticastSession->isValid()) {
                            if ($MulticastSession->get('clients') < 0) {
                                $clients = 1;
                            } else {
                                $clients = $MulticastSession->get('clients') - 1;
                            }
                            $MulticastSession
                                ->set('clients', $clients)
                                ->save();
                        }
                    }
                );
            }
            if ($isDeploy) {
                // images.imageLastDeploy had a field mapping on the Image
                // model and no writer anywhere -- measured at 3 of 29 images
                // carrying a value on a live install. It matters more now
                // that imagingLog is gone (ADR 0022 decision 3), because it
                // is the column a reader reaches for to answer "when did
                // this image last go out". Written beside the host's own
                // last-deploy stamp, from the same moment.
                if ($this->imagingTask
                    && $this->Image
                    && $this->Image->isValid()
                ) {
                    $this->_afterCommit(
                        _('Task completed; the image deploy time was not updated'),
                        function () use ($deployedAt) {
                            // Read again: the image that came with the task
                            // was not loaded, so its save would write the
                            // whole old row over an edit or a data state of
                            // the meantime (#3806). A loaded one writes only
                            // this column. A deleted image stays deleted.
                            $Image = new Image((int)$this->Image->get('id'));
                            if ($Image->wasFound()) {
                                $Image->set('deployed', $deployedAt)->save();
                                // The listeners below get the loaded one.
                                $this->Image = $Image;
                            }
                            // The edition went out too (#3571). Only this
                            // field: a save could write old values back.
                            $editionID = (int)$this->Task->get('wimEditionID');
                            if ($editionID > 0) {
                                (new ImageManager())->update(
                                    ['id' => $editionID],
                                    '',
                                    ['deployed' => $deployedAt]
                                );
                            }
                        }
                    );
                }
                // The join cooldown belongs to the machine that was just
                // overwritten. Without this, a host renamed and then
                // reimaged waits out the old attempt before it joins.
                // The software results also belong to the machine that was
                // just overwritten. The agent decides what to install from
                // the package manager, not from these rows, so nothing
                // reinstalls because of this. Until the agent's first report,
                // the host's Software tab shows no last result and its
                // Software Status tab is empty (forum 18340).
                // Both are about a host, and _email() reads its inventory.
                if (!$hostless) {
                    $this->_afterCommit(
                        _('Task completed; the join attempt was not cleared'),
                        function () {
                            DirectoryJoin::forgetAttempt(self::$Host);
                        }
                    );
                    $this->_afterCommit(
                        _('Task completed; the software results were not cleared'),
                        function () {
                            Route::deletemass(
                                'softwarestatus',
                                ['hostID' => self::$Host->get('id')]
                            );
                        }
                    );
                    $this->_afterCommit(
                        _('Task completed; the completion email was not sent'),
                        function () {
                            $this->_email();
                        }
                    );
                }
            }
            // The imaging speed history (#2391). A deploy with a host and a
            // rate that has a unit writes one row. It runs once, after the
            // commit, so a FOS retry cannot write a second row.
            $this->_afterCommit(
                _('Task completed; the imaging rate was not recorded'),
                function () {
                    HostImagingRate::record($this->Task);
                }
            );
            // A listener of this event is about a host; a hostless task has
            // none to hand it.
            if (self::$Host->isValid()) {
                $this->_afterCommit(
                    _('Task completed; a HOST_TASKING_COMPLETE listener failed'),
                    function () {
                        self::$HookManager->processEvent(
                            'HOST_TASKING_COMPLETE',
                            [
                                'Host' => &self::$Host,
                                'Task' => &$this->Task
                            ]
                        );
                    }
                );
            }
            // A wget-less U-Boot board's file has to go the moment the task
            // it describes is gone, not at the next reconcile cycle -- a
            // board that reboots itself right after finishing (shutdown=1)
            // must not re-fetch the same, now-finished task.
            $this->_afterCommit(
                _('Task completed; the U-Boot TFTP file was not removed'),
                function () {
                    UbootTftpSync::remove(self::$Host);
                }
            );
            // The task is already Complete, so a log row that did not write
            // is a failure to log, not a failed task.
            if (!$deploymentRecorded) {
                $this->_afterCommit(
                    _('Task completed; the task log row was not written'),
                    function () {
                        if (!$this->taskLog()) {
                            throw new \Exception(_('Failed to update task log'));
                        }
                    }
                );
            }
            $this->_afterCommit(
                _('Task completed; the imaging notification was not sent'),
                function () {
                    $this->_notifyImagingOutcome();
                }
            );
            // Last, because it can end the request (see follow()).
            if ($isDeploy && !$hostless) {
                $this->_afterCommit(
                    _('Task completed; the firmware update after it was not queued'),
                    function () {
                        FirmwareAfterDeploy::follow($this->Task, self::$Host);
                    }
                );
            }
            self::_sendShutdownHeader($this->Task);
            echo '##';
        } catch (\Exception $e) {
            // Imaging ran but FOG could not finish recording it -- the host
            // is not valid, the host update or the task save failed, or a
            // capture's upload could not be moved. The task is left short of
            // Complete and FOS is told, but until now nobody watching
            // notifications was. See #1202. A step after the commit never
            // reaches this: see _afterCommit().
            Audit::markOutcome(Audit::FAILED, (string)$e->getMessage());
            $this->_notifyImagingOutcome($e->getMessage());
            echo $e->getMessage();
        } finally {
            if (null !== $endLanding) {
                $endLanding();
            }
        }
    }

    /**
     * Copy the accepted source before cleanup, inside the winning checkout.
     * An already running task from before the upgrade has no observed source.
     */
    private function _recordDeploymentCompletion(): bool
    {
        $taskID = (int)$this->Task->get('id');
        $deployment = TaskLog::deploymentSource($taskID);
        if (null === $deployment) {
            return false;
        }
        // The history text is translated. The audit text is not (ADR 0021).
        $archived = 'archive' === $deployment['source'];
        $generation = $deployment['generation'];
        $text = sprintf($archived ? _('Archived generation %d') : _('Current generation %d'), $generation);
        if ('' !== $deployment['message']) {
            $text .= '. ' . $deployment['message'];
        }
        $history = TaskLog::recordState(
            $this->Task,
            $text,
            $deployment
        );
        if (!$history instanceof TaskLog) {
            throw new \PDOException('the completed deployment was not logged');
        }
        Audit::recordAside([
            'type' => 'task.deploy.source',
            'authSource' => Audit::SOURCE_ANONYMOUS,
            'subjectType' => 'task',
            'subjectID' => $taskID,
            'subjectLabel' => BootToken::label($this->Task, self::$Host),
            'renderable' => 1,
            'text' => sprintf(
                $archived ? 'Image %d: Archived generation %d' : 'Image %d: Current generation %d',
                (int)$history->get('imageID'),
                $generation
            ),
        ]);
        return true;
    }

    /**
     * Runs one step of checkout() that comes after the commit.
     *
     * The task is Complete by then, so a throw would make FOS retry a task
     * with no active state, and would repeat the steps that already ran
     * (#2458). A failure goes to the audit row, marked PARTIAL, and to the
     * fault log. Audit::markOutcome() keeps the text of the FIRST failure
     * when several steps fail: later ones reach only the fault log.
     *
     * @param string   $what what did not finish, as a whole phrase
     * @param callable $step the step
     *
     * @return void
     */
    private static function _afterCommit(string $what, callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            $msg = sprintf('%s: %s', $what, $e->getMessage());
            Audit::markOutcome(Audit::PARTIAL, $msg);
            self::logFault($msg);
        }
    }
    /**
     * Notifies listeners that an imaging task finished, or did not.
     *
     * Three things were wrong here before #1202.
     *
     * `HOST_IMAGEUP_COMPLETE` was never fired by anything, on any server,
     * ever, despite all three bundled notification plugins registering a
     * listener for it. Captures announced themselves as `HOST_IMAGE_COMPLETE`
     * -- the deploy name -- so "an image finished uploading" and "a machine
     * finished being imaged" were indistinguishable to anything listening.
     * The two names exist precisely to tell those apart.
     *
     * The notification also fired for tasks that are not imaging at all. This
     * method is reached from Post_Wipe.php as well as Post_Stage2/3.php, so
     * wiping a disk sent "This host has finished imaging."
     *
     * And the payload was the host's name and nothing else, which is why every
     * bundled listener can only say "this host has finished imaging" without
     * naming the image. The existing `HostName` key is kept exactly as it was
     * -- it is the only key any current listener reads, in core, in the
     * bundled plugins and in whatever third-party plugins exist -- and the
     * rest is added alongside it.
     *
     * @param string $reason Empty on success; the failure text otherwise.
     *
     * @return void
     */
    private function _notifyImagingOutcome($reason = '')
    {
        if (!$this->imagingTask) {
            return;
        }
        // A person reads the message, so it names the edition (#3571).
        $Image = WimEdition::isTask($this->Task)
            ? WimEdition::shownImage($this->Task)
            : $this->Image;
        $data = [
            // "<MAC> (unregistered)" for a hostless task: it has no host name.
            'HostName' => BootToken::label($this->Task, self::$Host),
            'Host' => self::$Host,
            'Task' => $this->Task,
            'Image' => $Image,
            'ImageName' => (
                $Image && $Image->isValid() ?
                $Image->get('name') :
                ''
            ),
            'TaskType' => $this->Task->getTaskTypeText()
        ];
        if ('' !== (string) $reason) {
            $data['Reason'] = (string) $reason;
            self::$EventManager->notify('HOST_IMAGE_FAIL', $data);
            return;
        }
        self::$EventManager->notify(
            $this->Task->isCapture() ?
            'HOST_IMAGEUP_COMPLETE' :
            'HOST_IMAGE_COMPLETE',
            $data
        );
    }
}
