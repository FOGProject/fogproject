<?php
/**
 * The multicast manager service
 *
 * PHP version 7.4+
 *
 * @category MulticastManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Db\PDODB;
use FOG\Exception\DeployRefused;
use FOG\Items\HostImagingRate;
use FOG\Items\MulticastSession;
use FOG\Items\StorageNode;
use FOG\Router\Route;
use FOG\Util\DeployPolicy;

/**
 * The multicast manager service
 *
 * @category MulticastManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastManager extends FOGService
{
    /**
     * Is the host lookup/ping enabled
     *
     * @var int
     */
    private static $_mcOn = 0;
    /**
     * Where to get the services sleeptime
     *
     * @var string
     */
    public static $sleeptime = 'MULTICASTSLEEPTIME';
    /**
     * Alternate log -- the multicast running udpcast
     *
     * @var string
     */
    protected $altLog;
    /**
     * One pass, not the scheduled loop the other nine daemons run.
     *
     * serviceRun() here does not return between passes -- it holds the
     * running udpcast sessions and polls them itself -- so FOGService::run()'s
     * nextrun scheduling has nothing to schedule. The preflight is the other
     * difference: without udp-sender there is no point starting at all, and
     * exiting non-zero is what makes systemd report the unit failed rather
     * than let it sit "active" doing nothing.
     *
     * @return void
     */
    public function run()
    {
        if (!file_exists(UDPSENDERPATH)) {
            self::outall(' * Unable to locate udp-sender!.');
            exit(1);
        }
        $this->getBanner();
        $this->waitInterfaceReady();
        $this->waitDbReady();
        $this->serviceStart();
        $this->serviceRun();
        self::outall(' * Service has ended.');
    }
    /**
     * Initializes the MulticastManager class
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $multicastkeys = [
            'MULTICASTDEVICEOUTPUT',
            'MULTICASTLOGFILENAME',
            self::$sleeptime
        ];
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting($multicastkeys);
        static::$log = sprintf(
            '%s%s',
            (
                self::$logpath ?
                self::$logpath :
                FOG_LOG_DIR . DS
            ),
            (
                $log ?
                $log :
                'multicast.log'
            )
        );
        // GH-497: the log used to be deleted here on every start, which threw
        // away the run that led up to a restart -- exactly the one worth
        // reading -- and made `tail -f` useless across a service restart. The
        // file is now appended to, and wlog() rotates it on size instead.
        static::$dev = (
            $dev ?
            $dev :
            '/dev/tty2'
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            10
        );
    }
    /**
     * Tests if the multicast task is new
     *
     * @param array $KnownTasks the known tasks
     * @param int   $id         test if the id is new
     *
     * @return bool
     */
    private static function _isMCTaskNew(
        $KnownTasks,
        $id
    ) {
        foreach ($KnownTasks as $Known) {
            if ($Known->getID() == $id) {
                return false;
            }
        }
        return true;
    }
    /**
     * The members of a running session that the session drops.
     *
     * A canceled member is dropped, and so is a failed one (FOS reported an
     * error, #2354). The session goes on without them.
     *
     * @param array $taskIDs The session's task IDs.
     *
     * @return array The ids among $taskIDs in the Canceled or Failed state.
     */
    public static function droppedTaskIDs(array $taskIDs)
    {
        // An empty id list can match every row in a filter, so it is never
        // passed to one.
        if (!count($taskIDs)) {
            return [];
        }
        return (array)Route::getIds(
            'task',
            [
                'id' => $taskIDs,
                'stateID' => [
                    self::getCancelledState(),
                    self::getFailedState(),
                ],
            ]
        );
    }
    /**
     * The tasks of a session that now belong to another session (#2892).
     *
     * A task's lasting link (multicastSessionID) names the session it is in.
     * When PXE boot splits a site's hosts into a child session the link moves
     * to the child. A task with no link is old or never linked, and stays.
     *
     * @param array $taskIDs   The session's task ids.
     * @param int   $sessionID The session.
     *
     * @return array The ids among $taskIDs linked to a different session.
     */
    public static function movedTaskIDs(array $taskIDs, int $sessionID)
    {
        // An empty id list can match every row in a filter, so it is never
        // passed to one.
        if (!count($taskIDs)) {
            return [];
        }
        $moved = [];
        foreach ((array)Route::getIds(
            'task',
            ['id' => $taskIDs],
            ['id', 'multicastSessionID']
        ) as $row) {
            $link = (int)($row['multicastSessionID'] ?? 0);
            if ($link > 0 && $link !== $sessionID) {
                $moved[] = $row['id'];
            }
        }
        return $moved;
    }
    /**
     * Is a running session left with nobody to send to?
     *
     * Tasks are not the whole membership of a session. One with a size
     * (sessclients) can be joined by name from the PXE menu, by any machine
     * that knows the name. A registered host gets a task, and so does an
     * unregistered one: a hostless task found by a boot token (forum 18086,
     * ADR 0044). An unregistered machine whose token could not be issued, or
     * whose FOS is too old to send it, still has no live task here. Such a
     * session can have no live task at all -- before anyone has joined, or
     * with only such machines in it -- and still be in use. It is empty only
     * when no task is live AND it expects no machine by name. Issue #1922.
     *
     * @param array $liveIDs  The session's task IDs that are not canceled or failed.
     * @param int   $expected The session's sessclients, read this tick.
     *
     * @return bool
     */
    private static function _sessionIsEmpty($liveIDs, $expected)
    {
        return count($liveIDs) < 1 && (int)$expected < 1;
    }
    /**
     * Gets the multicast task
     *
     * @param array $KnownTasks the known tasks
     * @param int   $curTask    the current task
     *
     * @return object
     */
    private static function _getMCExistingTask(
        $KnownTasks,
        $curTask
    ) {
        foreach ($KnownTasks as $Known) {
            if ($Known->getID() == $curTask->getID()) {
                // This is very important for MC session joins via PXE menu.
                // A union, not a larger-count test: a cancel deletes the
                // host's association row, so a join and a cancel in the
                // same tick left the count equal and the join unseen. The
                // canceled ID stays in the list so the caller can see it
                // was canceled and drop it. Issue #1903.
                $knownIDs = $Known->getTaskIDs();
                $joined = array_diff($curTask->getTaskIDs(), $knownIDs);
                if (count($joined)) {
                    $Known->setTaskIDs(
                        array_values(array_merge($knownIDs, $joined))
                    );
                }
                return $Known;
            }
        }
        return false;
    }
    /**
     * Removes task from the known list
     *
     * @param array $KnownTasks the known tasks
     * @param int   $id         the id to removes
     *
     * @return array
     */
    private static function _removeFromKnownList(
        $KnownTasks,
        $id
    ) {
        $new = [];
        foreach ($KnownTasks as $Known) {
            if ($Known->getID() != $id) {
                $new[] = $Known;
            }
        }
        return array_filter($new);
    }
    /**
     * Is the given pid still a live udp-sender?
     *
     * Checks the command line as well as existence so a recycled pid
     * belonging to an unrelated process is never mistaken for our sender.
     *
     * @param int $pid the pid to check
     *
     * @return bool
     */
    private function _isSenderAlive($pid)
    {
        return $this->isPidAlive($pid, basename(UDPSENDERPATH));
    }
    /**
     * Session IDs already reported as owned by another node.
     *
     * @var array
     */
    private $_claimNoted = [];
    /**
     * Session IDs already reported as refused by the image deploy policy.
     *
     * @var array
     */
    private $_policyNoted = [];
    /**
     * Session IDs already reported as waiting for bandwidth (#2471).
     *
     * @var array
     */
    private $_budgetNoted = [];
    /**
     * Session IDs already reported as children no node sends (#2892).
     *
     * @var array
     */
    private $_unclaimedNoted = [];
    /**
     * Logs each site child that no node has claimed, once (#2892).
     *
     * The rule is MulticastSession::isUnclaimed(), the one the task list
     * uses. A child that is claimed, or over, is forgotten, so a later return
     * of the condition is reported again.
     *
     * @return void
     */
    private function _noteUnclaimed()
    {
        $now = self::niceDate()->getTimestamp();
        $unclaimed = [];
        // Read stored values for the same age check as the grid.
        foreach (Route::getIds(
            'multicastsession',
            ['stateID' => MulticastSession::activeStates()],
            ['id', 'stateID', 'parentID', 'sendernode', 'starttime', 'nodeID', 'name']
        ) as $Session) {
            if (!MulticastSession::isUnclaimed(
                $Session,
                $now,
                (int)static::$zzz
            )) {
                continue;
            }
            $id = (int)$Session['id'];
            $unclaimed[] = $id;
            $nodeName = '';
            if ((int)$Session['nodeID'] > 0) {
                $Node = Route::getItem('storagenode', $Session['nodeID']);
                $nodeName = $Node ? (string)$Node->name : '';
            }
            self::_noteOnce(
                $this->_unclaimedNoted,
                $id,
                sprintf(
                    ' | %s: %s %s: %s %s',
                    _('Task ID'),
                    $id,
                    _('Name'),
                    $Session['name'],
                    MulticastSession::unclaimedNotice($nodeName)
                )
            );
        }
        foreach ($this->_unclaimedNoted as $noted) {
            if (!in_array($noted, $unclaimed, true)) {
                self::_forgetNote($this->_unclaimedNoted, $noted);
            }
        }
    }
    /**
     * Whether a new session may start on a node now (#2471).
     *
     * The budget decides only when a session starts. It never caps a
     * running session: per-session caps made every session slower in the
     * lab.
     *
     * @param int   $budget         The node's budget in Mbit/s; 0 or less is
     *                              unknown.
     * @param float $demand         The new session's predicted rate in
     *                              Mbit/s; 0 or less is no history.
     * @param array $runningDemands The predicted rate of each other session
     *                              that sends from the node now.
     * @param bool  $lowerHeld      True when a session with a lower id on the
     *                              same node waits on this pass.
     *
     * @return bool False when $lowerHeld. Else true when the budget is
     *              unknown, the demand is unknown, nothing runs (one session
     *              always starts), or the sum fits the budget.
     */
    public static function admit(
        int $budget,
        float $demand,
        array $runningDemands,
        bool $lowerHeld
    ): bool {
        if ($lowerHeld) {
            return false;
        }
        return $budget <= 0
            || $demand <= 0
            || [] === $runningDemands
            || array_sum($runningDemands) + $demand <= $budget;
    }
    /**
     * The order the service loop checks a node's sessions in (#2471).
     *
     * Ascending session id, so an older session is admitted first and a
     * newer one cannot take the room it waits for.
     *
     * @param array $tasks MulticastTask objects.
     *
     * @return array The same tasks, by ascending getID().
     */
    public static function admissionOrder(array $tasks): array
    {
        usort(
            $tasks,
            function ($a, $b) {
                return (int)$a->getID() <=> (int)$b->getID();
            }
        );
        return $tasks;
    }
    /**
     * The predicted rate of a session, from its tasks that still image.
     *
     * @param array $taskIDs The session's task ids.
     * @param array $states  The task states that count: queued, checked in
     *                       and in progress. Completed and canceled tasks
     *                       are left out.
     *
     * @return float Mbit/s; 0.0 when no host has history.
     */
    private static function _sessionDemand(array $taskIDs, array $states)
    {
        if ([] === $taskIDs) {
            return 0.0;
        }
        $hostIDs = (array)Route::getIds(
            'task',
            [
                'id' => array_values($taskIDs),
                'stateID' => $states
            ],
            'hostID'
        );
        return HostImagingRate::predictedRateMbps($hostIDs);
    }
    /**
     * The predicted rate of each other session that sends from a node now.
     *
     * Reads the database, not the known-task list, so a session that another
     * master sends from the same node counts. sendernode is written only
     * when a sender starts and cleared when it exits, so a session that
     * waits never counts. Public for TaskQueue::checkIn(), which counts the
     * sessions against a unicast deploy's budget (#2506).
     *
     * @param int   $nodeID    The node id.
     * @param int   $sessionID The new session, left out; 0 leaves none out.
     * @param array $states    The task states that count.
     *
     * @return array<float> One rate per running session, in Mbit/s.
     */
    public static function runningDemands($nodeID, $sessionID, array $states)
    {
        $sessionIDs = (array)Route::getIds(
            'multicastsession',
            [
                'stateID' => self::getProgressState(),
                'sendernode' => (int)$nodeID
            ]
        );
        $demands = [];
        foreach ($sessionIDs as $id) {
            if ((int)$id === (int)$sessionID) {
                continue;
            }
            $taskIDs = (array)Route::getIds(
                'multicastsessionassociation',
                ['msID' => (int)$id],
                'taskID'
            );
            $demands[] = self::_sessionDemand($taskIDs, $states);
        }
        return $demands;
    }
    /**
     * Why the image deploy policy refuses to start a session's sender.
     *
     * The sender reads the image from this node, so this node's copy is the
     * one that must be verified under Require Verified (#2429). Under Warn
     * the session starts and its one line is written, once for the session.
     * Off returns before the image or the node is loaded. An archived session
     * is not asked: the rebuild checked every file of its generation, and
     * that stands in for the policy, which knows only the current files.
     *
     * @param MulticastTask $curTask     The task about to be started.
     * @param object        $StorageNode This node's row from
     *                                   checkIfNodeMaster().
     *
     * @return string|null The reason, null when the session may start.
     */
    private function _deployPolicyRefusal($curTask, $StorageNode)
    {
        if (DeployPolicy::isOff() || null !== $curTask->getSess()->archiveGeneration()) {
            return null;
        }
        $Image = $curTask->getSess()->getImage();
        $Node = new StorageNode((int)$StorageNode->id);
        try {
            DeployPolicy::assertNodeVerified($Image, $Node, true);
        } catch (DeployRefused $e) {
            return $e->getMessage();
        }
        $warning = DeployPolicy::warnIfUnverified(
            $Image,
            $Node,
            'session ' . (int)$curTask->getID()
        );
        // A session has no task log, and the info log is off by default, so
        // the daemon's own log is where an administrator sees the line.
        if (null !== $warning) {
            self::outall(' | ' . $warning);
        }
        return null;
    }
    /**
     * Writes a line about a session once, until the session is forgotten.
     *
     * A session is re-checked on every pass, so an unconditional line would
     * repeat every sleep interval for as long as the condition held.
     *
     * @param array  $noted The session ids already reported; updated.
     * @param int    $id    The session id.
     * @param string $line  The line to write.
     *
     * @return void
     */
    private static function _noteOnce(array &$noted, $id, $line)
    {
        if (in_array($id, $noted)) {
            return;
        }
        $noted[] = $id;
        self::outall($line);
    }
    /**
     * Forgets a session, so a later return of its condition is reported.
     *
     * @param array $noted The session ids already reported; updated.
     * @param int   $id    The session id.
     *
     * @return void
     */
    private static function _forgetNote(array &$noted, $id)
    {
        $noted = array_values(array_diff($noted, [$id]));
    }
    /**
     * Whether no other node already owns this session's sender.
     *
     * @param MulticastTask $curTask The task about to be started.
     *
     * @return bool
     */
    private function _senderClaimIsFree($curTask)
    {
        $owner = (int)(new MulticastSession($curTask->getID()))->get('sendernode');

        return $owner < 1
            || $owner === $curTask->getNodeID();
    }
    /**
     * The nodes on this machine that send multicast sessions (#2892).
     *
     * Today's masters, as checkIfNodeMaster() answers (it runs the
     * CHECK_NODE_MASTERS hook, so Location's alterMasters() has already
     * rebuilt the list), plus each enabled local node that is not one of
     * them and is the site node of an active session (msNodeID) or the
     * recorded sender of any session (msSenderNode). The second kind keeps
     * its orphan cleanup after the session ends. checkIfNodeMaster() itself
     * stays as it is: seven other daemons share it, and a site node must not
     * become a master for them.
     *
     * @throws \Exception When this machine sends no session at all.
     *
     * @return array
     */
    private function _senderNodes()
    {
        $nodes = [];
        $none = null;
        try {
            $nodes = $this->checkIfNodeMaster();
        } catch (\Exception $e) {
            $none = $e;
        }
        $known = [];
        foreach ($nodes as $Node) {
            $known[] = (int)$Node->id;
        }
        $active = self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
        foreach ((array)Route::getIds('storagenode', ['isEnabled' => 1]) as $id) {
            if (in_array((int)$id, $known, true)) {
                continue;
            }
            if (!self::isLocalNode($id)) {
                continue;
            }
            $pinned = Route::getIds(
                'multicastsession',
                ['nodeID' => (int)$id, 'stateID' => $active]
            );
            $sending = Route::getIds(
                'multicastsession',
                ['sendernode' => (int)$id]
            );
            if (!$pinned && !$sending) {
                continue;
            }
            $Node = Route::getItem('storagenode', $id);
            if ($Node) {
                $nodes[] = $Node;
            }
        }
        if ($nodes) {
            return $nodes;
        }
        throw $none ?? new \Exception(_(' | This is not the master node'));
    }
    /**
     * Reconciles udp-senders this node owns but no longer tracks.
     *
     * procRef only ever lived in process memory, so a daemon restart lost
     * every handle to a running sender. The re-forked daemon then saw an
     * empty known-task list and spawned a second sender on the same
     * portbase. There is no way to re-adopt a proc_open resource across a
     * restart, so an orphan that is still alive is terminated: the session
     * is still active and will be picked up and started cleanly, under a
     * handle this daemon can actually monitor and kill later.
     *
     * @return void
     */
    private function _reconcileOrphanedSenders()
    {
        foreach ($this->_senderNodes() as $StorageNode) {
            $Sessions = Route::getList(
                'multicastsession',
                ['sendernode' => $StorageNode->id]
            );
            foreach ($Sessions as $Session) {
                $pid = (int)$Session->senderpid;
                if ($pid < 1) {
                    continue;
                }
                if ($this->_isSenderAlive($pid)) {
                    self::outall(
                        sprintf(
                            ' | ' . _('Session ID') . ': %s '
                            . _('orphaned udp-sender pid') . ': %d '
                            . _('terminating so it can be restarted'),
                            $Session->id,
                            $pid
                        )
                    );
                    $this->killAll($pid, SIGKILL);
                } else {
                    self::outall(
                        sprintf(
                            ' | ' . _('Session ID') . ': %s '
                            . _('stale sender reference cleared'),
                            $Session->id
                        )
                    );
                }
                // senderpid is a process id and 0 is a real "no process".
                // sendernode is a reference, so its "none" is NULL -- see
                // schema step 386. A storage node asks the main server to
                // write it (#2988, ADR 0062).
                MulticastSessionWrites::state(
                    new MulticastSession($Session->id),
                    ['senderpid' => 0, 'sendernode' => null]
                );
            }
        }
    }
    /**
     * Multicast tasks are a bit more than
     * the others, this is its service loop
     *
     * @return void
     */
    private function _serviceLoop()
    {
        $KnownTasks = [];
        while (true) {
            // Ensure we have a fresh complete and cancel variable.
            $completeTasks = $cancelTasks = $awaitCheckout = [];

            // Handles the sleep timer for us.
            $date = self::niceDate();
            if (!isset($nextrun)) {
                $first = true;
                $nextrun = clone $date;
            }
            // Actually holds and loops until the proper sleep time is met.
            if ($date < $nextrun && $first === false) {
                // No connection while idle with no session live (forum
                // 18345): every FOG server runs this daemon, and each held
                // a connection to the main database for its whole life.
                // The tick reads nothing from the database.
                if (!$KnownTasks) {
                    PDODB::disconnect();
                }
                usleep(100000);
                continue;
            }
            // Wait until db is ready. Here, after the idle check, so that a
            // released link is reopened once per pass and not every tick.
            // This is in the loop just in case the db goes down in between sessions.
            $this->waitDbReady();
            // Reset the next run time.
            $nextrun->modify('+'.self::$zzz.' seconds');

            // Sets the Queued States each iteration incase there is a change.
            $queuedStates = self::fastmerge(
                self::getQueuedStates(),
                (array)self::getProgressState()
            );
            // Sets the Done States each iteration incase there is a change.
            $doneStates = [
                self::getCompleteState(),
                self::getCancelledState()
            ];

            // Check if status changed.
            self::$_mcOn = (int) self::getSetting('MULTICASTGLOBALENABLED');
            // Bandwidth admission (#2471). Off by default, so an upgrade
            // changes nothing.
            $budgetOn = (int)self::getSetting(
                'FOG_MULTICAST_BUDGET_ADMISSION'
            ) > 0;
            // The nodes where a new session waits on this pass: node id =>
            // true. A higher new session on such a node waits too.
            $heldNodes = [];

            try {
                // Any sender still recorded against a node we master
                // predates this fork, so reconcile once before the first
                // pass.
                //
                // Inside the try, because its first act is
                // _senderNodes(), which throws when this server sends no
                // session -- it masters no node -- an ordinary configuration for a server running
                // this daemon. Ahead of the loop that throw was uncaught and
                // killed the child, which Service_persist() then re-forked
                // into the same throw, so a non-master crash-looped instead
                // of idling. In here the existing catch logs it per tick,
                // which is what it did before reconciliation was added.
                //
                // Above the disabled check, because an orphaned sender left
                // by a previous run must still be cleaned up after multicast
                // is switched off -- that is precisely when nothing else
                // will ever come along to kill it.
                if ($first) {
                    $this->_reconcileOrphanedSenders();
                }

                // If disabled, state and restart loop.
                if (self::$_mcOn < 1) {
                    throw new \Exception(
                        _(' * Multicast service is globally disabled')
                    );
                }

                // Common string used for logging.
                $startStr = ' | ' . _('Task ID') . ': %s '. _('Name') . ': %s %s';

                // A session that leaves the active set -- canceled from the
                // UI, completed elsewhere, or deleted outright -- vanishes
                // from the per-node task list before it can ever be matched
                // below, so the sender it owns was never killed and ran on
                // holding its portbase until the daemon restarted. Sweep the
                // known list against the sessions still active in the
                // database instead.
                //
                // This runs once per tick rather than inside the node loop
                // on purpose: $KnownTasks spans every node this server
                // masters, so differencing it against one node's task list
                // would flag another node's tasks as gone and kill them.
                $activeIDs = (array)Route::getIds(
                    'multicastsession',
                    ['stateID' => $queuedStates]
                );
                foreach ($KnownTasks as $Known) {
                    if (in_array($Known->getID(), $activeIDs)) {
                        continue;
                    }
                    self::outall(
                        sprintf(
                            $startStr,
                            $Known->getID(),
                            $Known->getName(),
                            _('is no longer active, stopping its sender')
                        )
                    );
                    $Known->killTask();
                    $KnownTasks = self::_removeFromKnownList(
                        $KnownTasks,
                        $Known->getID()
                    );
                }

                foreach ($this->_senderNodes() as $StorageNode) {
                    // A master says when a site child has no sender (#2892):
                    // only the daemon of its own node can send it, and it may
                    // not be running.
                    if ((int)$StorageNode->isMaster > 0) {
                        $this->_noteUnclaimed();
                    }
                    // Now that tasks are removed, lets check new/current tasks
                    $allTasks = MulticastTask::getAllMulticastTasks(
                        $StorageNode->path,
                        $StorageNode->id,
                        $queuedStates
                    );
                    $taskCount = count($allTasks ?: []);
                    if ($taskCount < 1) {
                        self::outall(
                            ' * ' . _('No new tasks found')
                        );
                        continue;
                    }
                    // Lowest session id first: bandwidth admission (#2471)
                    // admits the older session first.
                    foreach (self::admissionOrder($allTasks) as $curTask) {
                        $new = self::_isMCTaskNew(
                            $KnownTasks,
                            $curTask->getID()
                        );
                        // One session, one sender. That was only ever
                        // implicit -- a session is served by its group's
                        // master and there is one of those -- but the
                        // Location plugin promotes further masters, so two
                        // nodes can now reach the same session. The second
                        // to start would overwrite senderpid/sendernode and
                        // leave the first sender running with nothing
                        // pointing at it: _reconcileOrphanedSenders() finds a
                        // node's orphans by looking itself up in sendernode,
                        // so the record it needs would name the other node.
                        //
                        // Read the claim back from the database rather than
                        // from the session object built with the task list,
                        // which may be a tick stale. Deliberately not added
                        // to $KnownTasks: if the owning node's sender goes
                        // away the session stays active, and this node
                        // should be free to pick it up on a later tick.
                        if ($new) {
                            // A session pinned to a site node (#2892) is
                            // claimed here, on first sight, before the
                            // policy and budget checks: it is this node's or
                            // nobody's, and claimSender() lets one node win.
                            // A session with no node is claimed after those
                            // checks, below, so a node where it waits never
                            // holds it.
                            $pinned = $curTask->getSess()->isPinned();
                            $claimIsOurs = $pinned
                                ? MulticastSessionWrites::claim(
                                    (int)$curTask->getID(),
                                    (int)$StorageNode->id
                                )
                                : $this->_senderClaimIsFree($curTask);
                            if (!$claimIsOurs) {
                                // Said once, not every tick. The session is
                                // re-checked on each pass by design, so
                                // logging unconditionally would write a line
                                // per foreign session every sleep interval
                                // for as long as the other node held it.
                                self::_noteOnce(
                                    $this->_claimNoted,
                                    $curTask->getID(),
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        _(
                                            'is already being sent '
                                            . 'by another node'
                                        )
                                    )
                                );
                                continue;
                            }
                            // Free to take, so forget any earlier note and
                            // report again if it is lost to another node
                            // later.
                            self::_forgetNote(
                                $this->_claimNoted,
                                $curTask->getID()
                            );
                            // The image deploy policy (#2429), before the
                            // session is known so it is asked again on a
                            // later tick: a Verify can clear it. Said once,
                            // for the reason the claim note above gives.
                            //
                            // Neither this check nor the budget holds a
                            // session whose image path is missing: no sender
                            // starts for it.
                            $imageGone = !file_exists($curTask->getImagePath());
                            // Gone since the list was made: it still waits.
                            if ($imageGone
                                && !$curTask->getSess()->mayEndWithoutImage((int)$StorageNode->id)
                            ) {
                                continue;
                            }
                            $refusal = $this->_deployPolicyRefusal(
                                $curTask,
                                $StorageNode
                            );
                            if (null !== $refusal && !$imageGone) {
                                self::_noteOnce(
                                    $this->_policyNoted,
                                    $curTask->getID(),
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        sprintf(
                                            _('failed to execute, %s'),
                                            $refusal
                                        )
                                    )
                                );
                                continue;
                            }
                            self::_forgetNote(
                                $this->_policyNoted,
                                $curTask->getID()
                            );
                            // Bandwidth admission (#2471). A session that
                            // waits is NOT added to $KnownTasks: a known
                            // task with no sender goes down the running
                            // branch, which ends it. It stays new, so the
                            // next pass checks it again.
                            if ($budgetOn && !$imageGone) {
                                $nodeID = (int)$StorageNode->id;
                                // $StorageNode is a Route::getItem() row,
                                // not a model.
                                $budget = (new StorageNode($nodeID))
                                    ->imagingBudgetMbps(
                                        (string)$curTask->getInterface()
                                    );
                                $demand = self::_sessionDemand(
                                    (array)$curTask->getTaskIDs(),
                                    $queuedStates
                                );
                                $running = self::runningDemands(
                                    $nodeID,
                                    $curTask->getID(),
                                    $queuedStates
                                );
                                if (!self::admit(
                                    $budget,
                                    $demand,
                                    $running,
                                    isset($heldNodes[$nodeID])
                                )) {
                                    $heldNodes[$nodeID] = true;
                                    self::_noteOnce(
                                        $this->_budgetNoted,
                                        $curTask->getID(),
                                        sprintf(
                                            $startStr,
                                            $curTask->getID(),
                                            $curTask->getName(),
                                            // One msgid: the repo never
                                            // builds a sentence from
                                            // translated fragments.
                                            sprintf(
                                                _(
                                                    'Waiting for bandwidth on '
                                                    . 'this node: budget %1$d '
                                                    . 'Mbit/s, demand %2$d '
                                                    . 'Mbit/s, used %3$d Mbit/s'
                                                ),
                                                $budget,
                                                (int)round($demand),
                                                (int)round(array_sum($running))
                                            )
                                        )
                                    );
                                    continue;
                                }
                                self::_forgetNote(
                                    $this->_budgetNoted,
                                    $curTask->getID()
                                );
                                // Logged once: the session starts now and
                                // is known from here on.
                                if ($budget <= 0) {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $curTask->getID(),
                                            $curTask->getName(),
                                            _(
                                                'No bandwidth budget for '
                                                . 'this node; starting the '
                                                . 'session'
                                            )
                                        )
                                    );
                                }
                            }
                            $KnownTasks[] = $curTask;
                            self::outall(
                                sprintf(
                                    $startStr,
                                    $curTask->getID(),
                                    $curTask->getName(),
                                    _('is new')
                                )
                            );
                            // The claim of a session with no node, made as
                            // one conditional UPDATE: of two nodes that pass
                            // the free check in the same tick, one wins. A
                            // loser is not known, so it checks again later.
                            // A site node that cannot claim a session (the
                            // main server did not answer, #2988) does not
                            // start udp-sender.
                            //
                            // Before the refusals below: the next pass
                            // cancels a refused session, and a storage node
                            // may cancel only a session it holds (#3462).
                            if (!$pinned
                                && !MulticastSessionWrites::claim(
                                    (int)$curTask->getID(),
                                    (int)$StorageNode->id
                                )
                            ) {
                                $KnownTasks = self::_removeFromKnownList(
                                    $KnownTasks,
                                    $curTask->getID()
                                );
                                self::_noteOnce(
                                    $this->_claimNoted,
                                    $curTask->getID(),
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        _(
                                            'is already being sent '
                                            . 'by another node'
                                        )
                                    )
                                );
                                continue;
                            }
                            if ($imageGone) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        sprintf(
                                            _('image %1$s: the path %2$s is missing, and the max wait of the session is over'),
                                            $curTask->getSess()->getImage()->get('name'),
                                            $curTask->getImagePath()
                                        )
                                    )
                                );
                                continue;
                            }
                            if (!$curTask->getClientCount()) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        _(
                                            'failed to execute, '
                                            . 'there are no clients included'
                                        )
                                    )
                                );
                                continue;
                            }
                            if (!is_numeric($curTask->getPortBase())
                                || !($curTask->getPortBase() % 2 == 0)
                            ) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        _(
                                            'failed to execute, '
                                            . 'port must be even and numeric'
                                        )
                                    )
                                );
                                continue;
                            }
                            if (!$curTask->startTask()) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        _('failed to start')
                                    )
                                );
                                if (!$curTask->killTask(false)) {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $curTask->getID(),
                                            $curTask->getName(),
                                            _('could not be killed')
                                        )
                                    );
                                } else {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $curTask->getID(),
                                            $curTask->getName(),
                                            _('has been killed')
                                        )
                                    );
                                }
                                continue;
                            }
                            $Session = $curTask->getSess();
                            if (!MulticastSessionWrites::state(
                                $Session,
                                ['stateID' => self::getProgressState()]
                            )) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $curTask->getID(),
                                        $curTask->getName(),
                                        _('unable to be updated')
                                    )
                                );
                                continue;
                            }
                            self::outall(
                                sprintf(
                                    $startStr,
                                    $curTask->getID(),
                                    $curTask->getName(),
                                    _('image file found, file')
                                    . ': '
                                    . $curTask->getImagePath()
                                )
                            );
                            self::outall(
                                sprintf(
                                    $startStr,
                                    $curTask->getID(),
                                    $curTask->getName(),
                                    $curTask->getClientCount()
                                    . ' '
                                    . (
                                        $curTask->getClientCount() == 1 ?
                                        _('client') :
                                        _('clients')
                                    )
                                    . ' '
                                    . _('found')
                                )
                            );
                            self::outall(
                                sprintf(
                                    $startStr,
                                    $curTask->getID(),
                                    $curTask->getName(),
                                    _('sending on base port')
                                    . ' '
                                    . $curTask->getPortBase()
                                )
                            );
                            self::outall(
                                sprintf(
                                    " | %s: %s",
                                    _('Command'),
                                    $curTask->getCMD()
                                )
                            );
                            self::outall(
                                sprintf(
                                    $startStr,
                                    $curTask->getID(),
                                    $curTask->getName(),
                                    _('has started')
                                )
                            );
                            continue;
                        }
                        $jobcanceled = $jobcompleted = false;
                        $runningTask = self::_getMCExistingTask(
                            $KnownTasks,
                            $curTask
                        );
                        $taskIDs = $runningTask->getTaskIDs();
                        // A task moved to a site child (#2892) has left this
                        // session: its association row is gone, but the
                        // known list still holds the id.
                        $movedIDs = self::movedTaskIDs(
                            (array)$taskIDs,
                            (int)$runningTask->getID()
                        );
                        if ($movedIDs) {
                            $taskIDs = array_values(
                                array_diff((array)$taskIDs, $movedIDs)
                            );
                            $runningTask->setTaskIDs($taskIDs);
                        }
                        $find = [];
                        $find['id'] = $taskIDs;
                        $inTaskDroppedIDs = self::droppedTaskIDs((array)$taskIDs);
                        $find['stateID'] = self::getCompleteState();
                        $inTaskCompletedIDs = Route::getIds(
                            'task',
                            $find
                        );
                        $Session = $runningTask->getSess();
                        $SessCanceled = $Session->get('stateID')
                            == self::getCancelledState();
                        $SessCompleted = $Session->get('stateID')
                            == self::getCompleteState();
                        // One canceled or failed host is removed from the
                        // session; it does not end it. Any canceled member
                        // used to kill the sender, and the cancel arm below
                        // then canceled every other host with it (fos#48).
                        // The session ends when it is canceled itself, or
                        // when it is empty: no host left, and no machine
                        // expected by name. Issues #1903, #1922.
                        $liveIDs = array_values(
                            array_diff($taskIDs, (array)$inTaskDroppedIDs)
                        );
                        if ($SessCanceled
                            || self::_sessionIsEmpty(
                                $liveIDs,
                                // $curTask's session was loaded this tick;
                                // $Session is the copy from first sighting.
                                $curTask->getSess()->get('sessclients')
                            )
                        ) {
                            $jobcanceled = true;
                        } elseif (count($inTaskDroppedIDs) > 0) {
                            $runningTask->setTaskIDs($liveIDs);
                            $taskIDs = $liveIDs;
                            self::outall(
                                sprintf(
                                    $startStr,
                                    $runningTask->getID(),
                                    $runningTask->getName(),
                                    sprintf(
                                        _('dropped %d canceled or failed host(s), %d remain'),
                                        count($inTaskDroppedIDs),
                                        count($liveIDs)
                                    )
                                )
                            );
                        }
                        if ($SessCompleted
                            || (count($inTaskCompletedIDs) > 0
                            && count($inTaskCompletedIDs) >= count($taskIDs))
                            || $runningTask->isNamedSessionFinished()
                        ) {
                            $jobcompleted = true;
                        }
                        if (!$jobcanceled && !$jobcompleted) {
                            // Capture status (running flag AND exit code) in
                            // ONE call -- proc_get_status only reports the real
                            // exit code on the first call after the process
                            // exits, so we must not call isRunning() first.
                            $procStatus = $runningTask->getProcStatus(
                                $runningTask->procRef
                            );
                            if ($procStatus !== false && $procStatus['running']) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $runningTask->getID(),
                                        $runningTask->getName(),
                                        _('is already running with pid')
                                        . ': '
                                        . $runningTask->getPID($runningTask->procRef)
                                    )
                                );
                                $runningTask->updateStats();
                                if ($runningTask->recordTransferStart()) {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $runningTask->getID(),
                                            $runningTask->getName(),
                                            _('transfer has started, the session can no longer be joined')
                                        )
                                    );
                                }
                                // $curTask was built from this tick's rows,
                                // so its count is what the session waits
                                // for now, after any hosts were removed.
                                if ($runningTask->startIfAllConnected(
                                    $curTask->getClientCount(),
                                    $taskIDs,
                                    // The sender's address in the session's
                                    // IP family, not the primary's (#2152).
                                    $runningTask->senderIP($StorageNode->ip)
                                )) {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $runningTask->getID(),
                                            $runningTask->getName(),
                                            _('every remaining host has connected, told udp-sender to start')
                                        )
                                    );
                                }
                            } else {
                                // -1 == could not be determined (e.g. already
                                // reaped). A DEFINITE positive exit code, or a
                                // sender that never started (#3470), is a
                                // failure; 0 and -1 keep the historical "treat
                                // as complete" behavior to avoid false
                                // failures.
                                $exitcode = $runningTask->senderExitCode($procStatus);
                                $notStarted = MulticastTask::NOT_STARTED === $exitcode;
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $runningTask->getID(),
                                        $runningTask->getName(),
                                        _('is no longer running')
                                    )
                                );
                                if (!$runningTask->killTask(false)) {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $runningTask->getID(),
                                            $runningTask->getName(),
                                            _('could not be killed')
                                        )
                                    );
                                } else {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $runningTask->getID(),
                                            $runningTask->getName(),
                                            _('has been killed')
                                        )
                                    );
                                    $KnownTasks = self::_removeFromKnownList(
                                        $KnownTasks,
                                        $runningTask->getID()
                                    );
                                }
                                if ($notStarted || $exitcode > 0) {
                                    self::outall(
                                        sprintf(
                                            $startStr,
                                            $runningTask->getID(),
                                            $runningTask->getName(),
                                            $notStarted
                                                ? _('could not be started; canceling task')
                                                : sprintf(
                                                    _('exited abnormally with code %d; canceling task'),
                                                    $exitcode
                                                )
                                        )
                                    );
                                    $cancelTasks[] = $runningTask;
                                } else {
                                    // The clients have only just received the
                                    // last partition and are still
                                    // post-processing, so their tasks are left
                                    // for their own checkout.
                                    $awaitCheckout[$runningTask->getID()] = true;
                                    $completeTasks[] = $runningTask;
                                }
                            }
                        } else {
                            if ($jobcompleted) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $runningTask->getID(),
                                        $runningTask->getName(),
                                        _('has been completed')
                                    )
                                );
                                $completeTasks[] = $runningTask;
                            }
                            if ($jobcanceled) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $runningTask->getID(),
                                        $runningTask->getName(),
                                        _('has been canceled')
                                    )
                                );
                                $cancelTasks[] = $runningTask;
                            }
                            if (!$runningTask->killTask(false)) {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $runningTask->getID(),
                                        $runningTask->getName(),
                                        _('could not be killed')
                                    )
                                );
                            } else {
                                self::outall(
                                    sprintf(
                                        $startStr,
                                        $runningTask->getID(),
                                        $runningTask->getName(),
                                        _('has been killed')
                                    )
                                );
                                $KnownTasks = self::_removeFromKnownList(
                                    $KnownTasks,
                                    $runningTask->getID()
                                );
                            }
                        }
                    }
                }
                // We need to iterate the completeTasks and cancelTasks
                //
                // The sender reference is released after both loops, and only
                // there: a storage node may end only a session it still
                // holds, so a release before the end got the cancel refused
                // (#3462). clearSenderRef() refuses when the sender survived
                // the kill, and the reference then stays put for the
                // reconciler. The release also has to come last on the main
                // server: cancel() and complete()
                // finish with save() on a session object loaded back when the
                // task was constructed, which still holds the pre-kill pid,
                // and FOGController::save() writes every field it holds. The
                // row therefore ended a completed session naming a sender
                // that is already dead.
                //
                // That matters because _reconcileOrphanedSenders() trusts the
                // column on the next start, and _isSenderAlive() only asks
                // whether the pid is *a* udp-sender, not whether it is this
                // session's. A recycled pid belonging to another session's
                // sender would be killed -- taking down an unrelated
                // deployment. Clearing after, rather than inside cancel() or
                // complete(), keeps the reference alive whenever the sender
                // has NOT been killed, which is exactly what lets the
                // reconciler find a real orphan.
                try {
                    foreach ($cancelTasks as $Task) {
                        $Session = $Task->getSess();
                        self::outall(
                            sprintf(
                                $startStr,
                                $Task->getID(),
                                $Task->getName(),
                                (
                                    MulticastSessionWrites::cancel($Session) ?
                                    _('is now canceled') :
                                    _('could not be canceled')
                                )
                            )
                        );
                    }
                    foreach ($completeTasks as $Task) {
                        $Session = $Task->getSess();
                        self::outall(
                            sprintf(
                                $startStr,
                                $Task->getID(),
                                $Task->getName(),
                                (
                                    MulticastSessionWrites::complete(
                                        $Session,
                                        isset($awaitCheckout[$Task->getID()])
                                    ) ?
                                    _('is now completed') :
                                    _('could not be completed')
                                )
                            )
                        );
                    }
                } finally {
                    foreach (array_merge($cancelTasks, $completeTasks) as $Task) {
                        $Task->clearSenderRef();
                    }
                }
            } catch (\Exception $e) {
                self::outall($e->getMessage());
            }
            if ($first) {
                $first = false;
            }
            $tmpTime = self::getSetting(self::$sleeptime);
            if (static::$zzz != $tmpTime) {
                static::$zzz = $tmpTime ?: 10;
                self::outall(
                    sprintf(
                        ' | %s %s %s.',
                        _('Wait time has changed to'),
                        static::$zzz,
                        (
                            static::$zzz != 1 ?
                            _('seconds') :
                            _('second')
                        )
                    )
                );
            }
        }
    }
    /**
     * This is what essentially "runs" the service
     *
     * @return void
     */
    public function serviceRun()
    {
        $this->_serviceLoop();
    }
}
