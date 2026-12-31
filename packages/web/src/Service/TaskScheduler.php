<?php
/**
 * Handles scheduled tasks and performs other "ondemand" related tasks.
 *
 * PHP version 7.4+
 *
 * @category TaskSchedule
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Auth\SiteScope;
use FOG\Boot\UbootTftpSync;
use FOG\Exception\MulticastSplitRequired;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\NodeAddress;
use FOG\Items\PowerManagement;
use FOG\Items\ScheduledTask;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Managers\GroupPowerManagementManager;
use FOG\Managers\TaskManager;
use FOG\Router\Route;
use FOG\TaskHandling\FosScreen;
use FOG\Util\FirmwareAfterDeploy;

/**
 * Handles scheduled tasks and performs other "ondemand" related tasks.
 *
 * @category TaskSchedule
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TaskScheduler extends FOGService
{
    /**
     * Is the host lookup/ping enabled
     *
     * @var int
     */
    private static $_schedOn = 0;
    /**
     * Longest look-back for a cron schedule, in seconds. See _commonOutput().
     *
     * @var int
     */
    private const CRON_CATCH_UP = 600;
    /**
     * When the previous pass started, as a unix timestamp. Null before the
     * first pass.
     *
     * @var int|null
     */
    private static $_lastPass = null;
    /**
     * The process of the last pass over the marked shares (#3818).
     *
     * @var resource|null
     */
    private $_shareWorker = null;
    /**
     * Names this service start for that worker. It sends an empty list once
     * for each service start.
     *
     * @var string
     */
    private $_shareStart = '';
    /**
     * Contains the string holding the service's sleep cycle
     *
     * @var string
     */
    public static $sleeptime = 'SCHEDULERSLEEPTIME';
    /**
     * Fallback sleep when the globalSetting above is unset.
     *
     * @var int
     */
    public static $sleepdefault = 60;
    /**
     * Initializes The services environment
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $schedulerkeys = [
            'SCHEDULERDEVICEOUTPUT',
            'SCHEDULERLOGFILENAME',
            self::$sleeptime
        ];
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting($schedulerkeys);
        static::$log = self::serviceLogFile('SCHEDULERLOGFILENAME', $log);
        // GH-497: the log used to be deleted here on every start, which threw
        // away the run that led up to a restart -- exactly the one worth
        // reading -- and made `tail -f` useless across a service restart. The
        // file is now appended to, and wlog() rotates it on size instead.
        static::$dev = (
            $dev ?
            $dev :
            '/dev/tty5'
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            60
        );
    }
    /**
     * Makes the output for this service
     *
     * @return void
     */
    private function _commonOutput()
    {
        // The window this pass covers for cron schedules: from the previous
        // pass to now, so every matching minute is seen once (see
        // Timer::_cronDue()). The first pass covers the current minute. The
        // window is computed before the enable check, so turning the
        // scheduler back on does not fire what was due while it was off.
        // A window longer than CRON_CATCH_UP, or two sleep intervals if that
        // is longer, is cut short: a scheduler that was blocked for hours
        // does not start a deploy hours late.
        $passStart = time();
        $maxBack = max(self::CRON_CATCH_UP, 2 * (int)static::$zzz);
        if (null === self::$_lastPass) {
            $since = $passStart - $passStart % 60 - 1;
        } else {
            $since = max(self::$_lastPass, $passStart - $maxBack);
        }
        self::$_lastPass = $passStart;
        // This process lives for days. A site edit made in the UI must reach
        // MulticastSession::joinableBySite() on the next pass.
        SiteScope::forgetCaches();
        try {
            self::$_schedOn = (int) self::getSetting('SCHEDULERGLOBALENABLED');
            if (self::$_schedOn < 1) {
                throw new \Exception(_(' * Task Scheduler is globally disabled'));
            }
            $findWhere = [
                'stateID' => self::getQueuedStates(),
                'wol' => 1
            ];
            $taskHostIDs = Route::getIds(
                'task',
                $findWhere,
                'hostID'
            );
            $hostCount = count($taskHostIDs);
            if ($hostCount > 0) {
                $find = [
                    'hostID' => $taskHostIDs,
                    'pending' => [0, '']
                ];
                $hostMACs = Route::getIds(
                    'macaddressassociation',
                    $find,
                    'mac'
                );
                $hostMACs = self::parseMacList($hostMACs);
                $macCount = count($hostMACs);
                if ($macCount > 0) {
                    self::outall(
                        sprintf(
                            ' * Sending %d wake on lan request%s.',
                            $hostCount,
                            $hostCount === 1 ? '' : 's'
                        )
                    );
                    self::outall(
                        sprintf(
                            ' * %d total mac%s attempting to wake up.',
                            $macCount,
                            $macCount === 1 ? '' : 's'
                        )
                    );
                    // A failed wake must not end the pass (#4571).
                    try {
                        self::wakeUp($hostMACs);
                    } catch (\Throwable $e) {
                        self::outall(
                            sprintf(
                                ' * %s: %s',
                                _('The wake on lan requests could not be sent'),
                                $e->getMessage()
                            )
                        );
                    }
                }
            }
            /*
             * The two housekeeping sweeps run BEFORE the "no tasks found"
             * exit below, and that ordering is the point of moving them.
             *
             * That exit counts SCHEDULED and power-management tasks -- the
             * two things the rest of this method acts on -- and throws when
             * there are none, which ends the pass. The expired-check-in sweep
             * sat after it, so on any install with no scheduled task and no
             * power-management task it never ran at all. That is most small
             * installs, and it is exactly the population reporting tasks
             * stuck active forever. Neither sweep has anything to do with
             * whether a schedule exists.
             */
            // A storage node writes nothing to the database (#2988, ADR
            // 0062): the sweeps below and the scheduled tasks are the main
            // server's. Waking hosts sends packets and stays.
            $onNode = NodeWrites::active();
            if (!$onNode) {
                self::outall(
                    ' * '
                    . _('Checking for tasks that can never run...')
                );
                $reaped = (new TaskManager())->reapUnrunnable();
                foreach ($reaped as $taskID => $why) {
                    self::outall(
                        sprintf(
                            ' * %s %d: %s',
                            _('Marked failed, task'),
                            $taskID,
                            $why
                        )
                    );
                }
                if (count($reaped ?: []) < 1) {
                    self::outall(' * ' . _('No unrunnable tasks found.'));
                }
                // A hostless task FOS never reported on within 24 hours
                // (forum 18086) ends as No Report.
                foreach ((new TaskManager())->reapSilentHostless() as $taskID => $why) {
                    self::outall(
                        sprintf(
                            ' * %s %d: %s',
                            _('Marked no report, task'),
                            $taskID,
                            $why
                        )
                    );
                }
                // A failure here must not stop the scheduled tasks below.
                try {
                    Host::reapEndedMaintenance();
                } catch (\Throwable $e) {
                    self::outall(
                        sprintf(
                            ' * %s: %s',
                            _('A temporary maintenance host could not be removed'),
                            $e->getMessage()
                        )
                    );
                }
                //check for expired check-ins on active Tasks
                self::outall(
                    ' * '
                    . _('Checking for expired checked-in tasks...')
                );
                $find = [
                    'stateID' => self::getCheckedInState(),
                    'typeID' => TaskType::slotIDs()
                ];
                $Tasks = Route::getList('task', $find);
                foreach ($Tasks as $Task) {
                    if ((new Task($Task->id))->expireTaskCheckin()) {
                        self::outall(
                            ' * '
                            . _('Found an expired task, resetting to queued for task of id')
                            . ': '
                            . $Task->id
                        );
                    }
                }
            }
            // asValue(), not getList(): both counts below come off the
            // envelope, so the envelope has to survive. What this buys is the
            // other half -- a failure raises instead of ending the daemon.
            // Scheduled Task Information
            $ScheduledTasks = Route::asValue(
                function () {
                    Route::active('scheduledtask');
                }
            );
            $staskcount = $ScheduledTasks->recordsFiltered;

            // Powermanagement Task Information
            $PMTasks = Route::asValue(
                function () {
                    Route::active('powermanagement');
                }
            );
            $ptaskcount = $PMTasks->recordsFiltered;

            // Group-granted wake schedules (ADR 0038), read HERE rather than
            // at the loop below so they are inside the count. The early
            // `no tasks found` return is what made this necessary: a server
            // whose only wake schedule is a group grant has no host rows at
            // all, and the daemon would have thrown before ever reaching the
            // grant loop -- a schedule that silently never fires.
            $GroupPMGrants = (new GroupPowerManagementManager())
                ->wakeGrants();
            $gtaskcount = count($GroupPMGrants);

            $taskCount = $staskcount + $ptaskcount + $gtaskcount;
            if ($taskCount <= 0) {
                throw new \Exception(' * No tasks found!');
            }
            self::outall(
                sprintf(
                    " * %s task%s found.",
                    $taskCount,
                    (
                        $taskCount === 1 ?
                        '' :
                        's'
                    )
                )
            );
            unset($taskCount);
            // Scheduled Tasks
            foreach ($onNode ? [] : $ScheduledTasks->data as $Task) {
                $taskID = $Task->id;
                // A bad row (e.g. a cron that never matches) throws from
                // getTimer(); catching per task keeps one row from skipping
                // every later task in the pass.
                try {
                    $Task = new ScheduledTask($Task->id);
                    $Timer = $Task->getTimer();
                    self::outall(
                        ' * '
                        . _('Scheduled Task run time')
                        . ': '
                        . $Timer->toString()
                    );
                    self::outall(
                        sprintf(
                            ' * %s ',
                            $Timer->shouldRunNowCheck($since, $passStart)
                        )
                    );
                    if (!$Timer->shouldRunNow($since, $passStart)) {
                        continue;
                    }
                    self::outall(
                        ' * '
                        . _('Found a scheduled task that should run.')
                    );
                    $type = _('host');
                    $getter = 'getHost';
                    $gbased = 0;
                    if ($Task->isGroupBased()) {
                        $type = _('group');
                        $getter = 'getGroup';
                        $gbased = 1;
                    }
                    self::outall(
                        "\t\t - "
                        . _('Is a')
                        . ' '
                        . $type
                        . ' '
                        . _('based task.')
                    );
                    self::outall(
                        sprintf(
                            "\t\t - %s %s!",
                            (
                                $Task->isMulticast() ?
                                _('Multicast') :
                                _('Unicast')
                            ),
                            _('task found')
                        )
                    );
                    $Item = $Task->{$getter}();
                    self::outall(
                        sprintf(
                            "\t\t - %s %s",
                            self::shortName($Item),
                            $Item->get('name')
                        )
                    );
                    // getItem(), not indiv(): a scheduled task pointing at a task
                    // type that has since been deleted used to exit the daemon
                    // here rather than skip the one task. Refs #907.
                    $tasktype = Route::getItem('tasktype', $Task->get('taskTypeID'));
                    if (!$tasktype) {
                        self::outall(
                            sprintf(
                                "\t\t - %s: %s",
                                _('Skipping, no such task type'),
                                $Task->get('taskTypeID')
                            )
                        );
                        continue;
                    }
                    $made = [];
                    if ($gbased) {
                        // A group task passes every argument up to the slow
                        // host choice (#2466): auto splits the slow hosts
                        // off when the group's setting is on, and never asks,
                        // as nobody is there to answer. The arguments before
                        // imageID are the host call's below.
                        /** @var array<int> $leftOutIDs */
                        $leftOutIDs = [];
                        $made = $Item->createImagePackage(
                            $tasktype,
                            $Task->get('name'),
                            $Task->get('shutdown'),
                            false,
                            $Task->get('other2'),
                            $gbased,
                            $Task->get('other3'),
                            false,
                            false,
                            (bool)$Task->get('other4'),
                            (bool)$Task->get('other5'),
                            (bool)$Task->get('other1'),
                            0,
                            0,
                            (bool)$Task->get('cancelSnapins'),
                            NodeAddress::FAMILY_AUTO,
                            (int)$Task->get('imageID'),
                            // No tasks to replace; no storage group split
                            // confirmed (a schedule is refused one at save).
                            [],
                            $leftOutIDs,
                            false,
                            'auto'
                        );
                    } else {
                        $Item->createImagePackage(
                            $tasktype,
                            $Task->get('name'),
                            $Task->get('shutdown'),
                            false,
                            $Task->get('other2'),
                            $gbased,
                            $Task->get('other3'),
                            false,
                            false,
                            (bool)$Task->get('other4'),
                            (bool)$Task->get('other5'),
                            (bool)$Task->get('other1'),
                            0,
                            0,
                            // A scheduled Capture cancels the queued snapins when
                            // its row says so, as the instant one does (forum 18325).
                            (bool)$Task->get('cancelSnapins'),
                            NodeAddress::FAMILY_AUTO,
                            // The image a group task picked (#2213). A row from
                            // before that holds 0 or NULL, which keeps the old
                            // choice. A host ignores it.
                            (int)$Task->get('imageID')
                        );
                    }
                    self::outall(
                        sprintf(
                            "\t\t - %s %s %s!",
                            _('Task started for'),
                            $type,
                            $Item->get('name')
                        )
                    );
                    // FOS does not wait for a key after this one (#3147).
                    if (FirmwareAfterDeploy::madeSchedule($Task)) {
                        FirmwareAfterDeploy::mark((int)$Item->get('id'));
                    }
                    // An automatic split is never silent (#2466).
                    $slowCount = Group::speedSplitCounts($made)['slow'];
                    if ($slowCount > 0) {
                        self::outall(
                            sprintf(
                                "\t\t - %s: %s (%d)",
                                _('Slow hosts split into their own session'),
                                $Item->get('name'),
                                $slowCount
                            )
                        );
                    }
                    if ($Timer->isSingleRun()) {
                        $Task->set('isActive', 0)->save();
                    }
                } catch (MulticastSplitRequired $e) {
                    // Backstop (#2313): saving such a schedule is refused, but
                    // Location can change after the save. Name the reason.
                    self::outall(
                        sprintf(
                            ' * %s %s: %s',
                            _('Skipping scheduled task'),
                            $taskID,
                            sprintf(
                                /* translators: %d is a number of storage
                                   groups */
                                _('the multicast spans %d storage groups'),
                                count($e->getBuckets())
                            )
                        )
                    );
                } catch (\Exception $e) {
                    self::outall(
                        sprintf(
                            ' * %s %s: %s',
                            _('Skipping scheduled task'),
                            $taskID,
                            $e->getMessage()
                        )
                    );
                }
            }
            // Power Management Tasks.
            foreach ($PMTasks->data as $Task) {
                $taskID = $Task->id;
                // As above: a bad row throws from getTimer(); catch per task.
                try {
                    $Task = new PowerManagement($Task->id);
                    $Timer = $Task->getTimer();
                    self::outall(
                        ' * '
                        . _('Power Management Task run time')
                        . ': '
                        . $Timer->toString()
                    );
                    self::outall(
                        sprintf(
                            ' * %s ',
                            $Timer->shouldRunNowCheck($since, $passStart)
                        )
                    );
                    if (!$Timer->shouldRunNow($since, $passStart)) {
                        continue;
                    }
                    self::outall(
                        ' * '
                        . _('Found a wake on lan task that should run.')
                    );
                    $Task->wakeOnLAN();
                    self::outall(
                        sprintf(
                            ' | %s %s',
                            _('Task sent to'),
                            $Task->getHost()->get('name')
                        )
                    );
                } catch (\Exception $e) {
                    self::outall(
                        sprintf(
                            ' * %s %s: %s',
                            _('Skipping power management task'),
                            $taskID,
                            $e->getMessage()
                        )
                    );
                }
            }
            // Group-granted wake schedules (ADR 0038).
            //
            // A SEPARATE LOOP, NOT AN ADDITION TO THE RESOLVER'S OUTPUT.
            // Assign\Resolver::resolvePowerManagement() answers "what does
            // THIS host run", which is the right question for the client and
            // the wrong one here: answering it for a wake would mean asking it
            // of every host on the server on every tick, to find the handful
            // whose group happens to fire this minute. The grant is the unit
            // that has a timer, so the grant is what is iterated, and
            // membership is expanded only once one is due.
            //
            // Only `wol`. A group-granted shutdown or reboot is carried out by
            // the FOG client on each member, which gets it from the resolver
            // through Client\PM -- the server has nothing to send. A wake is
            // the one action a sleeping machine cannot perform for itself.
            foreach ($GroupPMGrants as $Task) {
                $taskID = $Task->get('id');
                // As above: a bad row throws from getTimer(); catch per grant.
                try {
                    $Timer = $Task->getTimer();
                    self::outall(
                        ' * '
                        . _('Group Power Management Task run time')
                        . ': '
                        . $Timer->toString()
                    );
                    self::outall(
                        sprintf(
                            ' * %s ',
                            $Timer->shouldRunNowCheck($since, $passStart)
                        )
                    );
                    if (!$Timer->shouldRunNow($since, $passStart)) {
                        continue;
                    }
                    self::outall(
                        ' * '
                        . _('Found a group wake on lan grant that should run.')
                    );
                    $Task->wakeOnLAN();
                    self::outall(
                        sprintf(
                            ' | %s %s',
                            _('Grant sent to group'),
                            $Task->getGroup()->get('name')
                        )
                    );
                } catch (\Exception $e) {
                    self::outall(
                        sprintf(
                            ' * %s %s: %s',
                            _('Skipping group power management grant'),
                            $taskID,
                            $e->getMessage()
                        )
                    );
                }
            }
            // Self-healing pass for wget-less U-Boot boards' TFTP files --
            // see UbootTftpSync's class doc. It never throws (a failure here
            // is logged through logFault(), not this service's own output),
            // so it needs no try/catch of its own beyond the one already
            // wrapping this whole method. A storage node has no account for
            // the TFTP host: the main server writes these files.
            if (!$onNode) {
                UbootTftpSync::reconcile();
            }
        } catch (\Exception $e) {
            self::outall($e->getMessage());
        }
    }
    /**
     * Runs the service
     *
     * @return void
     */
    public function serviceRun()
    {
        // Not in _commonOutput(): its switch turns scheduled tasks off, and a
        // wish to turn a share off must still reach the node.
        $this->_startShareWorker();
        // Not in it either: the screen of a task that ended is not kept (#4012).
        try {
            FosScreen::purge();
        } catch (\Throwable $e) {
            self::outall(' * ' . _('Could not delete the screens of ended tasks') . ': ' . $e->getMessage());
        }
        $this->_commonOutput();
        parent::serviceRun();
    }
    /**
     * Starts the pass over the marked shares in a process of its own (#3818).
     * No second one starts while it runs.
     *
     * @return void
     */
    private function _startShareWorker(): void
    {
        if (is_resource($this->_shareWorker)) {
            if (proc_get_status($this->_shareWorker)['running']) {
                return;
            }
            proc_close($this->_shareWorker);
            $this->_shareWorker = null;
        }
        $entry = (string)realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
        $script = dirname($entry) . '/nodeshares.php';
        if ('FOGTaskScheduler' !== basename($entry) || !is_file($script) || is_link($script)) {
            return;
        }
        if ('' === $this->_shareStart) {
            $this->_shareStart = bin2hex(random_bytes(8));
        }
        $null = ['file', '/dev/null', 'r+'];
        $worker = proc_open([PHP_BINARY, $script, $this->_shareStart, static::$log], [$null, $null, $null], $pipes);
        if (!is_resource($worker)) {
            self::outall(' * ' . _('Could not start the worker for the shares of this machine.'));
            return;
        }
        $this->_shareWorker = $worker;
    }
}
