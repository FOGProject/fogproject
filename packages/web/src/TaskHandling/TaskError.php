<?php
/**
 * Records that FOS could not finish a task, and tells anyone listening.
 *
 * PHP version 7.4+
 *
 * @category TaskError
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\TaskHandling;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Boot\UbootTftpSync;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Net\ReportToken;
use FOG\Service\NodeWrites;
use FOG\Util\FirmwareAfterDeploy;
use FOG\Util\WimEdition;
use FOG\Webhook\Outbox;

/**
 * Records that FOS could not finish a task, and tells anyone listening.
 *
 * Until #1206 FOS reported nothing at all when imaging failed. handleError()
 * printed a banner to the console and exited, so a bad image, a mount failure
 * or a partition error was invisible to the server: HOST_IMAGE_FAIL could not
 * fire for the failure people actually mean by "the deploy failed", and the
 * only failure FOG ever heard about was a storage node problem, through
 * Blame, which re-queues rather than fails.
 *
 * A report lands in four places:
 *
 *   a `taskLog` row, typed 'error' or 'warning', with the text in it. This
 *     is the one that is correlated with the task -- it carries taskID and
 *     the state the task was in, and it survives long after a log rotates;
 *   FOG's own log file, /var/log/fog/fos/fosreports.log, which the Log
 *     Viewer lists like any other because 'fos' is in FOGLogPaths;
 *   the task's state, which an error moves to Failed (schema 339). A
 *     warning never does -- a warning means FOS carried on;
 *   HOST_IMAGE_FAIL, so the notification plugins fire -- errors only, and
 *     imaging tasks only.
 *
 * The state is written for every task type, not just imaging ones: a Memtest
 * the host died on is as finished as a deploy. Only the notification is
 * imaging-specific. See TaskState::getFailedState() for why this is a sixth
 * state rather than Canceled, and why adding one did not mean editing the
 * places that enumerate states.
 *
 * Apart from that one field it writes nothing about the task. The endpoint is
 * unauthenticated -- it is matched to a host by MAC, the way every FOS
 * endpoint is -- so what it may change has to stay a list of one.
 *
 * @category TaskError
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TaskError extends FOGBase
{
    /**
     * How much of the report reaches a NOTIFICATION, in characters.
     *
     * The text is written by whatever called this endpoint, and this half of
     * it ends up in a Slack/ntfy/pushbullet message. Bounded so a caller
     * cannot use an admin's notification channel as a paste bin.
     *
     * Characters, not bytes, and deliberately: nothing downstream of here has
     * a byte budget, and cutting a multibyte reason by bytes would silently
     * make it a third as long for anyone not writing in ASCII.
     *
     * @var int
     */
    const MAX_REASON = 500;
    /**
     * How much of the report is STORED and logged, in bytes.
     *
     * Split from MAX_REASON because the two have opposite pressures. A push
     * notification wants to stay short enough to read on a phone; a stored
     * diagnostic wants the whole of what FOS had to say, and 500 characters
     * is not a failure trace. `taskLog`.`logText` is TEXT, so the row can
     * hold 65535 bytes and this could have been that.
     *
     * It is not, because of what this endpoint is: unauthenticated, matched
     * to a host by MAC (see the class docblock). Taking the column's whole
     * capacity would multiply what one unauthenticated request can write by
     * 130 for no diagnostic gain -- a `fog.download` trace with its context
     * runs to a few KB, not 64. So: generous against any real report,
     * bounded against a caller with something else in mind.
     *
     * Bytes rather than characters because the limit that actually exists is
     * the column's, and that one is in bytes: sql_mode carries
     * STRICT_TRANS_TABLES, so an oversized value fails the INSERT rather
     * than truncating, and the report would be lost entirely.
     *
     * @var int
     */
    const MAX_TEXT = 8192;
    /**
     * The report types a caller may send, mapped to the TaskLog type.
     *
     * A warning is a report that FOS carried on after, so it is worth a row
     * and a log line but is not a failure and must not fire HOST_IMAGE_FAIL.
     * Anything unrecognized is treated as an error: a report FOG cannot
     * classify is not a reason to throw it away.
     *
     * @var array
     */
    const TYPES = [
        'error' => TaskLog::TYPE_ERROR,
        'warning' => TaskLog::TYPE_WARNING
    ];
    /**
     * Where the reports are written, under FOG's log directory.
     *
     * Its own subdirectory, not the top level, because the writer here is
     * the web tier and the top level is root's -- the same split ADR 0010
     * made for the plugin runner, and for the same reason: rotation renames
     * and unlinks, so directory write on the shared log directory would let
     * this delete the daemons' logs.
     *
     * @var string
     */
    const LOG_SUBDIR = 'fos';
    /**
     * The file within that directory.
     *
     * @var string
     */
    const LOG_FILE = 'fosreports.log';
    /**
     * Reports the failure.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        try {
            $text = self::_reported('text');
            if ('' === $text) {
                throw new \Exception(_('No report text supplied'));
            }
            $type = self::_reportedType();
            $script = self::_reported('script');
            if ('' !== $script) {
                // Re-bounded after composing: both halves arrive already cut
                // to MAX_TEXT, so joining them could otherwise hand the
                // column twice what it was promised.
                $text = self::_limit(
                    sprintf('%s (%s)', $text, $script),
                    self::MAX_TEXT
                );
            }
            // Token first, then host. A token that finds an active hostless
            // task leaves self::$Host an empty Host; the host flow below is
            // unchanged when none was posted. A token that finds none throws:
            // the report gets a log line and the ack, nothing else.
            try {
                $Task = BootToken::resolve();
            } catch (\Exception $e) {
                // The proof of a check boot finds no active task. That refusal
                // has no class of its own, so _verifyingTask() proves the
                // whole claim itself. Any fault there keeps the first refusal.
                $Task = null;
                if (TaskLog::TYPE_WARNING === $type) {
                    try {
                        self::getHostItem(false);
                        $Task = self::_verifyingTask();
                    } catch (\Throwable $ignored) {
                        $Task = null;
                    }
                }
                if (null === $Task) {
                    throw $e;
                }
            }
            if (null === $Task) {
                self::getHostItem(false);
                MaintenanceInventory::requireProof(self::$Host);
                $Task = self::$Host->get('task');
            }
            if (!$Task->isValid()) {
                throw new \Exception(_('No active task found for this host'));
            }
            // A report about a task that ended says nothing about the one that
            // replaced it (#4563). A caller that names no task is as before.
            $about = self::_reported('taskid');
            $Task = TaskingElement::namedTask($Task);
            if (null === $Task) {
                // The text can name a real fault, so the log line keeps it.
                throw new \Exception(
                    sprintf(
                        '%s (task %d): %s',
                        _('The task this machine started is no longer active.'),
                        (int)$about,
                        self::_flatten($text)
                    )
                );
            }
            // A refused Waiting Room boot has never received a report token
            // for the pending deployment and cannot fail it by reporting.
            $report = ReportToken::posted();
            $refusal = WaitingRoom::reportRefusal($Task, $report);
            if ($refusal !== '') {
                throw new \RuntimeException($refusal);
            }
            // "<MAC> (unregistered)" for a hostless task, the host name
            // otherwise.
            $label = BootToken::label($Task, self::$Host);
            // The task is finished, whatever kind it was. A Memtest or an
            // inventory task the host died on is just as over as a deploy;
            // only the NOTIFICATION below is imaging-specific, so the state
            // is written before that gate rather than behind it. A warning
            // means FOS carried on, so it leaves the state alone.
            //
            // Written BEFORE the report row, so that row carries the Failed
            // state. The host's Task History shows each row's state and not
            // its text, so a report row written first read In-Progress for a
            // task the same report had just failed.
            //
            // A task that ended after it was read above is the case of the
            // check above: there is no active task to report on (#3436).
            if (TaskLog::TYPE_ERROR === $type
                && !self::_markFailed($Task, $report)
            ) {
                throw new \Exception(_('No active task found for this host'));
            }
            // Recorded for EVERY task type, imaging or not. A wipe that dies
            // on a bad disk is exactly as worth having in the task's log as a
            // deploy that dies on a bad image, and this is the half of the
            // report that carries no notification consequences.
            self::logReport($Task, $type, $label, $text);
            if (TaskLog::TYPE_ERROR !== $type) {
                // A warning means FOS carried on. Nothing failed, so nothing
                // gets told that something did.
                return;
            }
            self::afterFailure($Task, $label, $text);
            // A failed deploy gets its firmware update too (#3147). Last,
            // because it can end the request (see follow()).
            if ($Task->isImagingTask() && !$Task->isHostless()) {
                try {
                    FirmwareAfterDeploy::follow($Task, self::$Host);
                } catch (\Throwable $e) {
                    self::_record(
                        sprintf(
                            'FOG: the firmware update after task %d was not queued: %s',
                            (int)$Task->get('id'),
                            $e->getMessage()
                        )
                    );
                }
            }
        } catch (\Throwable $e) {
            // Throwable, not Exception: the exit in the finally below would
            // swallow an \Error (a TypeError, say) with no trace at all.
            // A report that cannot be matched to a task is still worth a line
            // in the log -- it is the only trace that a machine tried to say
            // something -- but it is not worth an answer a caller can probe
            // with. See the ack below.
            self::_record(
                sprintf(
                    'FOG: unusable report from FOS: %s',
                    $e->getMessage()
                )
            );
        } finally {
            // In a finally so the early return above (a warning) answers the
            // same as everything else. It used to skip the ack and answer
            // with an empty body, which told a caller apart a MAC with an
            // active task from one without.
            self::_ack();
        }
    }

    /**
     * The firmware update whose check boot sent this warning, if there is one.
     *
     * BootToken::resolve() refuses the proof of a check boot, because that
     * proof may only confirm the update. This lets it add a warning to the log
     * of its own task too, until the result is recorded. The caller asks for a
     * warning only: an error would end the task.
     *
     * maintenanceReadback() also finds a task that still updates, is canceled
     * or has its result, so those are refused here.
     *
     * @return Task|null
     */
    private static function _verifyingTask()
    {
        if (NodeWrites::active()) {
            return null;
        }
        $Task = BootToken::maintenanceReadback(
            self::$Host,
            (string)(self::$requestMacs[0] ?? ''),
            BootToken::posted()
        );
        if (null === $Task
            || MaintenanceInventory::VERIFY !== MaintenanceInventory::mode($Task)
            || (int)$Task->get('stateID') === (int)self::getCancelledState()
        ) {
            return null;
        }
        $row = self::$DB->query(
            'SELECT taskID FROM tasks WHERE taskID = :task AND taskMaintenanceResult IS NULL',
            [],
            [':task' => (int)$Task->get('id')]
        )->fetch(\PDO::FETCH_ASSOC)->get();
        return $row ? $Task : null;
    }

    /**
     * Writes a report where a person finds it: a row in the log of the task,
     * and a line in fosreports.log.
     *
     * TaskQueue calls it too, for a deploy that a firmware minimum refused.
     *
     * @param Task   $Task  the task the report is about
     * @param string $type  a TaskLog type constant
     * @param string $label the name of its computer (BootToken::label())
     * @param string $text  the report
     *
     * @return void
     */
    public static function logReport($Task, $type, $label, $text)
    {
        self::_logRow($Task, $type, $text);
        self::logLine($Task, $type, $label, $text);
    }

    /**
     * Writes only the line in fosreports.log. TaskQueue calls it for a
     * firmware result, whose row is part of the save that ends the task.
     *
     * @param Task   $Task  the task the report is about
     * @param string $type  a TaskLog type constant
     * @param string $label the name of its computer (BootToken::label())
     * @param string $text  the report
     *
     * @return void
     */
    public static function logLine($Task, $type, $label, $text)
    {
        // Flattened: _record() writes one timestamped line per report and
        // `tail`ing this file depends on that holding. The row of the
        // task log is where the trace keeps its line breaks.
        self::_record(
            sprintf(
                'FOG: %s reported by host %s (task %d): %s',
                $type,
                $label,
                (int) $Task->get('id'),
                self::_flatten($text)
            )
        );
    }

    /**
     * What follows a task that has just failed: the audit row, the session
     * place and the notification.
     *
     * TaskQueue calls it too, for a deploy that a firmware minimum refused.
     * Call it once for a task, after the save that failed it.
     *
     * FirmwareAfterDeploy::follow() is not here. FOS reports its error after
     * TaskQueue refused the deploy, and that report would fail the firmware
     * task that follow() had just queued for the host.
     *
     * @param Task   $Task  the task that failed
     * @param string $label the name of its computer (BootToken::label())
     * @param string $text  the reason
     *
     * @return void
     */
    public static function afterFailure($Task, $label, $text)
    {
        // Only an error gets a header: a warning means FOS carried on
        // and never gets here, and the task's state is unchanged, so
        // there is nothing here an audit trail is for. The outcome is
        // the default ALLOWED -- it describes whether THIS action was
        // permitted and carried out, and recording a failure is an
        // action that succeeded. That the task failed is in the type.
        Audit::record([
            'type' => 'task.failed',
            'authSource' => Audit::SOURCE_ANONYMOUS,
            'subjectType' => 'task',
            'subjectID' => (int)$Task->get('id'),
            'subjectLabel' => $label,
            'renderable' => 1
        ]);
        // A failed member that keeps its session association counts as
        // "not arrived", so the session would hold its start until
        // --max-wait for a host that will never connect (#2354).
        $Task->leaveMulticastSession();
        // Same rule as TaskQueue::_notifyImagingOutcome(): HOST_IMAGE_FAIL
        // is an imaging event, and this endpoint is reachable from a wipe
        // or an inventory task too. Firing it for one of those would be
        // the defect #1202 just removed, in the other direction. The callers
        // write the row and the log line (logReport()) before this, for every
        // task type, so the report is not lost by falling through here.
        //
        // A failed task that is not imaging fires TASK_FAILED instead
        // (ADR 0051 section 6), so HOST_IMAGE_FAIL keeps meaning an
        // imaging failure. It carries no Image, and a listener of it must
        // not assume a host (a task can be hostless).
        if (!$Task->isImagingTask()) {
            self::$EventManager->notify(
                'TASK_FAILED',
                [
                    'HostName' => $label,
                    'Host' => self::$Host,
                    'Task' => $Task,
                    'TaskType' => $Task->getTaskTypeText(),
                    'Reason' => mb_substr(
                        self::_flatten($text),
                        0,
                        self::MAX_REASON
                    )
                ]
            );
            return;
        }
        $Image = WimEdition::shownImage($Task);
        // A notification, unlike a host hook, fires for a hostless task
        // too (forum 18086): HostName carries "<MAC> (unregistered)",
        // the same as TaskQueue::_notifyImagingOutcome() sends on a
        // checkout, so both failure paths tell a listener the same thing.
        self::$EventManager->notify(
            'HOST_IMAGE_FAIL',
            [
                'HostName' => $label,
                'Host' => self::$Host,
                'Task' => $Task,
                'Image' => $Image,
                'ImageName' => (
                    $Image->isValid() ?
                    $Image->get('name') :
                    ''
                ),
                'TaskType' => $Task->getTaskTypeText(),
                // The short, single-line half. The stored row keeps
                // the whole report and its line breaks; a phone
                // notification gets the opening of it, flattened so a
                // caller cannot forge a second message inside one.
                // Cut here rather than at the top so that widening
                // what is stored never widens what is pushed.
                // Flattened BEFORE the cut, so the 500 is spent on
                // text rather than on whitespace.
                'Reason' => mb_substr(
                    self::_flatten($text),
                    0,
                    self::MAX_REASON
                )
            ]
        );
    }

    /**
     * Always the same ack, always 200, whatever happened.
     *
     * FOS calls this on its way out of handleError() and cannot act on
     * the answer -- it is about to print a banner and exit either way --
     * so there is nothing to tell it. Answering identically also means
     * the endpoint cannot be used to ask whether a given MAC has an
     * active imaging task, which a distinguishing response would allow
     * anyone who can reach the web tier to do.
     *
     * @return void
     */
    private static function _ack()
    {
        echo '##';
        exit;
    }

    /**
     * Moves the task to the Failed state.
     *
     * Guarded on the row actually existing rather than assuming schema 339
     * has run. A web tree can be updated ahead of its database -- that is the
     * ordinary state of an install between the files landing and the admin
     * loading a page -- and pointing a task at a taskStates row that is not
     * there renders blank and cannot be filtered for, which is worse than
     * leaving the task where it was for a few minutes.
     *
     * @param Task $Task the task the report arrived for
     *
     * @return bool False when the task had already ended (#3436).
     */
    private static function _markFailed($Task, string $report)
    {
        $failed = TaskState::getFailedState();
        if (!(new TaskState($failed))->isValid()) {
            return true;
        }
        // The state row, as Task::cancel() and the reaper in TaskManager
        // write one. Without it the last state row of a task FOS failed
        // was In-Progress, and the host's Task History showed it running.
        // Recorded only if the save happened, so the log cannot claim a
        // transition the database never took.
        // The save and the task.failed webhook event are one transaction
        // (ADR 0051 section 6), for every task type: the event is the task
        // outcome, not the imaging notification.
        $ended = $Task->endOnce($failed, Outbox::TASK_FAILED, [], static function () use ($Task, $report): void {
            $refusal = WaitingRoom::reportRefusal($Task, $report);
            if ($refusal !== '') {
                throw new \RuntimeException($refusal);
            }
        });
        if (false === $ended) {
            return false;
        }
        if ($ended) {
            TaskLog::recordState($Task);
        }
        UbootTftpSync::remove($Task->getHost());
        return true;
    }

    /**
     * Writes the report against the task.
     *
     * taskStateID is the state the task was in when the report arrived, not
     * a new state: nothing here changes the task. It is the useful half of
     * "when did this happen" -- a failure during In-Progress and a failure
     * while still Queued are different problems.
     *
     * @param Task   $Task the task being reported against
     * @param string $type the TaskLog type constant
     * @param string $text the report body
     *
     * @return bool
     */
    public static function _logRow($Task, $type, $text)
    {
        // Host and task type are copied onto the row, not left to the join.
        // Route::deletemass('host') cascades to `task`, taskLog is in no
        // cascade, so the report outlives everything it points at -- and by
        // the time the join fails the host row is gone too, which makes this
        // the last moment the name can be recorded at all. See TaskLog's
        // $databaseFields and schema step 341.
        return (bool)(new TaskLog())
            ->set('taskID', $Task->get('id'))
            ->set('stateID', $Task->get('stateID'))
            ->set('createdBy', 'fos')
            ->set('type', $type)
            ->set('text', $text)
            // 0 and '' for a hostless task: the host column is NOT NULL, and
            // the MAC below is what names the machine.
            ->set('hostID', self::$Host->isValid() ? self::$Host->get('id') : 0)
            ->set('hostName', self::$Host->get('name'))
            ->set('mac', (string)$Task->get('mac'))
            ->set('taskTypeName', $Task->getTaskTypeText())
            ->set('taskTypeID', (int)$Task->get('typeID'))
            ->save();
    }

    /**
     * Reads the report type, as a TaskLog type constant.
     *
     * Unrecognized input becomes an error rather than being rejected. The
     * caller is a machine that has already failed at something; the report
     * is worth more than the label on it, and a stricter reading would throw
     * away the report of a FOS newer than this server.
     *
     * @return string
     */
    private static function _reportedType()
    {
        $sent = strtolower(self::_reported('type'));

        return self::TYPES[$sent] ?? TaskLog::TYPE_ERROR;
    }
    /**
     * Reads one bounded, single-line field from the request.
     *
     * Control characters are removed rather than escaped: this text is not
     * going into HTML, it is going into a chat message and a log line, and in
     * both of those an embedded newline lets a caller forge what looks like a
     * second message.
     *
     * @param string $field the field name
     *
     * @return string
     */
    private static function _reported($field)
    {
        $raw = filter_input(INPUT_POST, $field);
        if (null === $raw || false === $raw) {
            $raw = filter_input(INPUT_GET, $field);
        }
        return self::_sanitize((string) ($raw ?? ''));
    }
    /**
     * Makes one caller-supplied string safe to put in a message.
     *
     * Split from _reported() so it can be tested: filter_input(INPUT_POST) has
     * nothing to read under the CLI SAPI, and this is the half with the rules
     * in it.
     *
     * @param string $raw the string as it arrived
     *
     * @return string
     */
    public static function _sanitize($raw)
    {
        // Line breaks SURVIVE here; every other control character does not.
        // A stored report is up to MAX_TEXT bytes of trace, and 8K of trace
        // on a single line is barely more readable than the 500 characters
        // it replaced. The reason this guard existed -- an embedded newline
        // lets a caller forge a second message -- is true of a chat
        // notification and of a log file whose entries are one line each,
        // and is not true of a database row rendered in a modal. So it moved
        // to _flatten(), which those two destinations call and the stored
        // row does not.
        //
        // Normalized first so only one line ending has to survive the class
        // below, and so a CRLF report does not store stray carriage returns.
        $raw = preg_replace('#\r\n?#', "\n", (string) $raw);
        // [^\P{C}\n] is "in \p{C} but not a newline": every Unicode control
        // and format character -- NUL, the terminal escapes a console-facing
        // error string easily carries -- except the one being kept.
        $clean = preg_replace('#[^\P{C}\n]+#u', ' ', $raw);
        if (null === $clean) {
            // Invalid UTF-8 makes preg_replace return null rather than throw,
            // so fall back to an explicit byte range: the same set minus LF,
            // written out because [[:cntrl:]] would take the newline back.
            // Never let a malformed string become an empty one silently --
            // the text is the whole point of the report.
            $clean = preg_replace('#[\x00-\x09\x0B-\x1F\x7F]+#', ' ', $raw);
        }
        $clean = trim((string) $clean);
        if ('' === $clean) {
            return '';
        }

        return self::_limit($clean, self::MAX_TEXT);
    }
    /**
     * Collapses a report onto one line.
     *
     * For the two destinations where a line break is a forgery risk rather
     * than formatting: a chat notification, where it lets a caller fake a
     * second message under an administrator's eyes, and fosreports.log,
     * where every entry is one timestamped line and `tail` depends on that
     * staying true.
     *
     * The stored row deliberately does NOT come through here -- see
     * _sanitize(). That is the whole point of the split: the row keeps the
     * shape of the trace, the two places a forged line would do damage do
     * not.
     *
     * @param string $str the sanitized report text
     *
     * @return string
     */
    private static function _flatten($str)
    {
        $flat = preg_replace('#\s+#u', ' ', $str);
        if (null === $flat) {
            // Same invalid-UTF-8 fallback as _sanitize(): a report from a
            // machine with the wrong locale still has to reach somebody.
            $flat = preg_replace('#\s+#', ' ', $str);
        }

        return trim((string) $flat);
    }
    /**
     * Cuts a string to a byte budget without splitting a character.
     *
     * mb_strcut, not mb_substr: the budget being spent is the column's, and
     * that is counted in bytes. mb_substr counts characters, so a cut at
     * 8192 characters can be 24576 bytes in utf8mb3 -- three times what was
     * promised, and under STRICT_TRANS_TABLES that is a failed INSERT and a
     * lost report rather than a truncated one.
     *
     * @param string $str the string to bound
     * @param int    $max the budget, in bytes
     *
     * @return string
     */
    private static function _limit($str, $max)
    {
        if (strlen($str) <= $max) {
            return $str;
        }
        // mb_strcut on invalid UTF-8 can return '', which would throw the
        // report away; byte-cut it in that case instead. Never let a
        // malformed string become an empty one -- the text is the whole
        // point of the report.
        $cut = mb_strcut($str, 0, $max);
        if ('' === $cut) {
            $cut = substr($str, 0, $max);
        }

        return $cut;
    }
    /**
     * Writes one line where a server operator will find it.
     *
     * Not FOGBase::log(): that writes a history row, and logHistory() returns
     * without doing anything unless a user is signed in. Nobody is signed in
     * here -- the caller is a machine in the middle of imaging.
     *
     * Its own file, so that "what have the machines been telling us" is one
     * `tail` rather than a grep through everything else the web tier logs,
     * and so the Log Viewer can offer it by name.
     *
     * error_log() is the fallback, not the destination. The directory is
     * created by the installer, so a server whose web tree has been updated
     * but which has not been re-installed has nowhere to write yet -- and a
     * report that reaches no log at all would be the exact failure this
     * whole path exists to end.
     *
     * @param string $line the line to write
     *
     * @return void
     */
    private static function _record($line)
    {
        $stamped = sprintf(
            '[%s] %s' . PHP_EOL,
            date('Y-m-d H:i:s'),
            $line
        );
        $file = self::_logPath();
        if ('' !== $file) {
            self::_rotate($file);
            if (false !== @file_put_contents($file, $stamped, FILE_APPEND)) {
                return;
            }
        }
        error_log($line);
    }
    /**
     * The report log's path, or '' if it cannot be written.
     *
     * The directory is never created here. It is the installer's, which
     * gives it to the web user with the right SELinux label (GH-964:
     * /opt/fog inherits usr_t and httpd_t may read it but not write it, so
     * an unlabeled mkdir would produce a directory that looks right and
     * silently swallows every write on an enforcing host).
     *
     * @return string
     */
    private static function _logPath()
    {
        $dir = FOG_LOG_DIR . DS . self::LOG_SUBDIR;
        if (!is_dir($dir) || !is_writable($dir)) {
            return '';
        }

        return $dir . DS . self::LOG_FILE;
    }
    /**
     * Keeps one old copy once the file passes SERVICE_LOG_SIZE.
     *
     * The same setting the daemons rotate on, so an admin who has already
     * decided how big a FOG log may get does not have to decide again. One
     * generation rather than the daemons' five: this file gains a line per
     * failed task, not a line per poll.
     *
     * @param string $file the log file
     *
     * @return void
     */
    private static function _rotate($file)
    {
        $max = (int) self::getSetting('SERVICE_LOG_SIZE');
        if ($max < 1) {
            return;
        }
        $size = @filesize($file);
        if (false === $size || $size < $max) {
            return;
        }
        @rename($file, $file . '.1');
    }
}
