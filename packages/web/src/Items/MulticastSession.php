<?php
/**
 * Handles the session in db.
 *
 * PHP version 7.4+
 *
 * @category MulticastSession
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\TaskManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * Handles the session in db.
 *
 * @category MulticastSession
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastSession extends FOGController
{
    /**
     * The multicast sessions table.
     *
     * @var string
     */
    protected $databaseTable = 'multicastSessions';
    /**
     * The multicast sessions common and column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'msID',
        'name' => 'msName',
        'port' => 'msBasePort',
        'logpath' => 'msLogPath',
        'image' => 'msImage',
        'clients' => 'msClients',
        'sessclients' => 'msSessClients',
        'interface' => 'msInterface',
        'starttime' => 'msStartDateTime',
        'percent' => 'msPercent',
        'stateID' => 'msState',
        'completetime' => 'msCompleteDateTime',
        'isDD' => 'msIsDD',
        'storagegroupID' => 'msNFSGroupID',
        'shutdown' => 'msShutdown',
        'maxwait' => 'msMaxwait',
        'senderpid' => 'msSenderPID',
        'sendernode' => 'msSenderNode',
        'senderstart' => 'msSenderStart',
        'anon5' => 'msAnon5',
        'transferstart' => 'msTransferStart',
        // 0 Auto, 4 IPv4, 6 IPv6 (#2152).
        'family' => 'msFamily'
    ];
    /**
     * Additional Fields
     *
     * @var array
     */
    protected $additionalFields = [
        'imagename',
        'state'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'Image' => [
            'id',
            'image',
            'imagename'
        ],
        'TaskState' => [
            'id',
            'stateID',
            'state'
        ]
    ];
    /**
     * Get's the session's associated image object.
     *
     * @return object
     */
    public function getImage()
    {
        return new Image($this->get('image'));
    }
    /**
     * Get's the session's task state.
     *
     * @return object
     */
    public function getTaskState()
    {
        return new TaskState($this->get('stateID'));
    }
    /**
     * The states in which a session is considered to be occupying capacity.
     *
     * @return array
     */
    public static function activeStates()
    {
        return self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
    }
    /**
     * How many sessions are currently active, server wide.
     *
     * @return int
     */
    public static function activeCount()
    {
        return (int)Route::getCount(
            'multicastsession',
            ['stateID' => self::activeStates()]
        );
    }
    /**
     * The base ports currently held by active sessions.
     *
     * @return array
     */
    public static function activePorts()
    {
        return array_map(
            'intval',
            (array)Route::getIds(
                'multicastsession',
                ['stateID' => self::activeStates()],
                'port'
            )
        );
    }
    /**
     * The configured pool of multicast base ports.
     *
     * FOG_MULTICAST_PORT_OVERRIDE accepts a comma separated list, one entry
     * per concurrently runnable session. Entries that udp-sender could not
     * use are dropped rather than allowed to fail at spawn time: it takes
     * the base port and base+1, so the value has to be even and leave room
     * above it. An empty or entirely unusable setting yields an empty pool,
     * which callers treat as "not configured".
     *
     * @return array
     */
    public static function portPool()
    {
        $raw = (string)self::getSetting('FOG_MULTICAST_PORT_OVERRIDE');
        $ports = [];
        foreach (preg_split('#[\s,]+#', $raw, -1, PREG_SPLIT_NO_EMPTY) as $p) {
            if (!ctype_digit($p)) {
                continue;
            }
            $p = (int)$p;
            if ($p < 1024 || $p > 65534 || $p % 2 !== 0) {
                continue;
            }
            $ports[$p] = $p;
        }
        return array_values($ports);
    }
    /**
     * Throws when the server is already running its configured maximum.
     *
     * FOG_MULTICAST_MAX_SESSIONS was only ever checked when a session was
     * created from Image Management, so sessions created from a host, a
     * group or a booting machine walked straight past it and the setting
     * never meant what it said.
     *
     * @throws Exception
     * @return void
     */
    public static function assertCapacity()
    {
        $max = (int)self::getSetting('FOG_MULTICAST_MAX_SESSIONS');
        if ($max > 0 && self::activeCount() >= $max) {
            throw new \Exception(
                sprintf(
                    // FOG_MULTICAST_MAX_SESSIONS of 1 is a normal setting on
                    // a small server, and it is the one value this sentence
                    // used to get wrong: "run 1 multicast tasks".
                    /* translators: %d is a number of concurrent sessions */
                    ngettext(
                        'Server is only configured to run %d multicast task',
                        'Server is only configured to run %d multicast tasks',
                        $max
                    ),
                    $max
                )
            );
        }
    }
    /**
     * The implicit pool used when FOG_MULTICAST_PORT_OVERRIDE is not set.
     *
     * FOG_UDPCAST_STARTINGPORT is the base and each concurrent session takes
     * two ports (udp-sender uses base and base+1), so the window is
     * base .. base + 2 * FOG_MULTICAST_MAX_SESSIONS. That is exactly the
     * range the installer opens in the firewall, and the two are meant to be
     * read together -- see _firewallPortList() in lib/common/functions.sh.
     *
     * @return array
     */
    public static function defaultPortPool()
    {
        $base = (int)self::getSetting('FOG_UDPCAST_STARTINGPORT');
        // Falls back to the installer's UDPCAST_STARTINGPORT default rather
        // than to something arbitrary, so an unusable setting still lands
        // inside the firewalled window.
        if ($base < 1024 || $base > 65534 || $base % 2 !== 0) {
            $base = 63100;
        }
        $sessions = (int)self::getSetting('FOG_MULTICAST_MAX_SESSIONS');
        // 0 means "no cap" to assertCapacity(), but a pool has to be finite.
        // 64 matches the installer default and the window it firewalls.
        if ($sessions < 1) {
            $sessions = 64;
        }
        $ports = [];
        for ($p = $base; $p <= $base + (2 * $sessions) && $p <= 65534; $p += 2) {
            $ports[] = $p;
        }
        return $ports;
    }
    /**
     * Picks a base port for a new session.
     *
     * The first port no active session is holding is taken, which is what
     * makes the pool a concurrency limit rather than one shared port every
     * session collided on. Without an explicit pool the same rule is applied
     * to the implicit window above, so both paths behave identically.
     *
     * This used to rotate FOG_UDPCAST_STARTINGPORT through
     * mt_rand(24576, 32766) * 2 after every allocation, which was wrong three
     * times over:
     *
     *   - it spanned the whole upper port space, so only ~0.8% of sessions
     *     landed in the range the installer firewalls. A firewalled server
     *     multicast once and then failed silently -- the task starts and no
     *     client ever receives data.
     *   - 49152-60999 overlaps Linux's default ephemeral range, so udp-sender
     *     could be handed a port the kernel had already issued to something.
     *   - FOG_UDPCAST_STARTINGPORT is an admin-editable setting. Overwriting
     *     it after every session meant a value set in the UI never survived
     *     to be used twice.
     *
     * Nothing rotates now. The setting means what its own description says:
     * the starting port. Deliberately kept as lowest-free rather than random
     * -- a bounded window plus random selection collides constantly, which is
     * the bug the rotation was papering over in the first place.
     *
     * @throws Exception
     * @return int
     */
    public static function allocatePort()
    {
        $pool = self::portPool();
        if (!count($pool)) {
            $pool = self::defaultPortPool();
        }
        $inUse = self::activePorts();
        foreach ($pool as $port) {
            if (!in_array($port, $inUse, true)) {
                return $port;
            }
        }
        throw new \Exception(
            _('Every configured multicast port is already in use')
        );
    }
    /**
     * Returns the task ids associated with this session.
     *
     * @return array
     */
    public function getAssociatedTaskIDs()
    {
        return (array)Route::getIds(
            'multicastsessionassociation',
            ['msID' => $this->get('id')],
            'taskID'
        );
    }
    /**
     * Can a client still join this session?
     *
     * A row in multicastSessionsAssoc is not a seat on the wire. udp-sender
     * transmits once --min-receivers have connected or --max-wait elapses,
     * whichever comes first, and anything joining after that receives a
     * partial image while still being reported as part of the session. The
     * window is therefore open only until the sender actually begins
     * sending: before it is spawned at all, or while it is still holding
     * for stragglers that have not arrived.
     *
     * @return bool
     */
    public function isJoinable()
    {
        if (!$this->isValid()) {
            return false;
        }
        // No sender yet, so nothing has been transmitted.
        if ((int)$this->get('senderpid') < 1) {
            return true;
        }
        // The manager records the moment udp-sender's log says the
        // transfer started. That is the one signal that counts every
        // receiver. A machine that joined by name before forum 18086 had no
        // task, so the association count below never saw it; one that joins
        // now has a hostless task and an association row, and this stays the
        // signal for any join that is not counted there. Issue #1922.
        if ($this->get('transferstart')) {
            return false;
        }
        // An unsized session was started with --min-receivers set to
        // whatever had already joined, so it can begin transmitting at any
        // moment and there is no window left to reason about.
        $expected = (int)$this->get('sessclients');
        if ($expected < 1) {
            return false;
        }
        $start = $this->get('senderstart');
        if (!$start) {
            return false;
        }
        // Everyone expected has arrived, so the hold has been satisfied and
        // transmission has begun.
        if (count($this->getAssociatedTaskIDs()) >= $expected) {
            return false;
        }
        return self::niceDate()->getTimestamp()
            < (strtotime($start) + (int)$this->get('maxwait'));
    }
    /**
     * The sender's first wait for this session, in whole minutes.
     *
     * FOS reads this as mcastMaxWait and derives udp-receiver's
     * --start-timeout from it, so a host that boots after its sender has
     * started, or has given up, fails instead of waiting forever. The
     * kernel argument is in minutes because the 1.5 line already sends
     * FOG_UDPCAST_MAXWAIT under that name and FOS serves both. maxwait is
     * stored in seconds; 0 means the session took the global setting.
     *
     * @return int
     */
    public function maxwaitMinutes()
    {
        $seconds = (int)$this->get('maxwait');
        if ($seconds > 0) {
            return (int)ceil($seconds / 60);
        }
        return max(1, (int)self::getSetting('FOG_UDPCAST_MAXWAIT'));
    }
    /**
     * Lowers the number of hosts this session waits for.
     *
     * Called when one host is canceled out of a session that keeps running.
     * sessclients is the size a session was created for, and
     * MulticastTask::getAllMulticastTasks() holds udp-sender for
     * max(associated, sessclients) receivers. Left alone, a session sized for N would still wait for the
     * host just removed. A session created without a size (sessclients 0)
     * is sized by its associations, and the caller has already deleted
     * this host's row, so there is nothing to lower.
     *
     * The column is written directly, not through save(): this object may
     * be stale, and save() writes every field it holds. The object takes
     * the new value too, so a cancel() that follows does not write the old
     * one back.
     *
     * @param int $removed How many hosts left the session.
     *
     * @return int How many machines the session still expects by name.
     */
    public function removeExpectedClients($removed = 1)
    {
        $expected = (int)$this->get('sessclients');
        $removed = (int)$removed;
        if ($expected < 1 || $removed < 1) {
            return max(0, $expected);
        }
        $left = max(0, $expected - $removed);
        (new MulticastSessionManager())->update(
            ['id' => $this->get('id')],
            '',
            ['sessclients' => $left]
        );
        $this->set('sessclients', $left);
        return $left;
    }
    /**
     * Is a session in one of the active states?
     *
     * The one copy of the test: isWaiting(), startNow() and the session
     * page's payload all read it, so they cannot drift apart (#2258).
     *
     * @param mixed $stateID The session's state id.
     *
     * @return bool
     */
    public static function isActive($stateID): bool
    {
        return in_array(
            (int)$stateID,
            array_map('intval', self::activeStates()),
            true
        );
    }
    /**
     * Is a session still waiting for hosts, so Start Now means something?
     *
     * True when the session is in an active state and the sender's log has
     * not yet shown the transfer start. The Start Now button's state and the
     * server's refusal must agree, so both read this one test (#2258).
     *
     * @param mixed $stateID       The session's state id.
     * @param mixed $transferstart The session's transfer start time.
     *
     * @return bool
     */
    public static function isWaiting($stateID, $transferstart): bool
    {
        return self::isActive($stateID) && empty($transferstart);
    }
    /**
     * Starts the transfer now, with the hosts that have joined.
     *
     * udp-sender holds for the number of receivers the session was sized
     * for, until --max-wait. This does not talk to udp-sender. It cancels
     * the tasks that have not arrived and lowers sessclients to the hosts
     * left, and MulticastTask::startIfAllConnected() then sends the start
     * message on its next tick: the session expects fewer hosts than
     * udp-sender was launched with, and every remaining task has arrived.
     * Issue #2258.
     *
     * The limit: a host that checked in but whose receiver never connects
     * still holds the start, up to --max-wait.
     *
     * @throws \Exception 404 for no such session, 409 when the session has
     *                    started, is not active, or no host has joined.
     *
     * @return int How many tasks were canceled.
     */
    public function startNow()
    {
        if (!$this->isValid()) {
            throw new \Exception(
                _('No such multicast session.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        // Two messages, one predicate: isWaiting() is what the button reads,
        // so this refusal can never disagree with it.
        if (!self::isWaiting($this->get('stateID'), $this->get('transferstart'))) {
            throw new \Exception(
                self::isActive($this->get('stateID'))
                    ? _('This multicast session has already started.')
                    : _('This multicast session is no longer active.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $ids = $this->getAssociatedTaskIDs();
        // An empty id list can match every row in a filter, so it is never
        // passed to one.
        $arrived = [];
        if (count($ids)) {
            $arrived = (array)Route::getIds(
                'task',
                [
                    'id' => $ids,
                    'stateID' => [
                        self::getCheckedInState(),
                        self::getProgressState()
                    ]
                ]
            );
        }
        // With nobody here there is nothing to start, and canceling the
        // rest would empty the session.
        if (!count($arrived)) {
            throw new \Exception(
                _('No host has joined this session yet.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $unarrived = [];
        // $ids cannot be empty here: an arrived task came from it, and an
        // empty list already threw 409 above.
        $queued = (array)Route::getIds(
            'task',
            [
                'id' => $ids,
                'stateID' => [self::getQueuedState()]
            ]
        );
        foreach ($queued as $queuedID) {
            // A hostless token task from an old FOS never checks in but
            // may already be connected, so it is kept. Same rule as
            // MulticastTask::startIfAllConnected().
            if ((new Task($queuedID))->isHostless()) {
                continue;
            }
            $unarrived[] = $queuedID;
        }
        if (count($unarrived)) {
            (new TaskManager())->cancel($unarrived);
        }
        // A session joined by name expects machines that have no task, so
        // the cancel above did not lower sessclients far enough. Written
        // directly, not through save(): see removeExpectedClients().
        $left = count($this->getAssociatedTaskIDs());
        if ((int)$this->get('sessclients') > $left) {
            (new MulticastSessionManager())->update(
                ['id' => $this->get('id')],
                '',
                ['sessclients' => $left]
            );
            $this->set('sessclients', $left);
        }
        return count($unarrived);
    }
    /**
     * Cancels this particular session.
     *
     * @return void
     */
    public function cancel()
    {
        $find = ['msID' => $this->get('id')];
        $taskIDs = Route::getIds(
            'multicastsessionassociation',
            $find,
            'taskID'
        );
        (new TaskManager())->update(
            ['id' => $taskIDs],
            '',
            [
                'stateID' => self::getCancelledState(),
                'stateChangedTime' => self::niceDate()->format('Y-m-d H:i:s')
            ]
        );
        Route::deletemass(
            'multicastsessionassociation',
            ['msID' => $this->get('id')]
        );
        return $this
            ->set('stateID', self::getCancelledState())
            ->set('name', '')
            ->set('clients', 0)
            ->set('completetime', self::niceDate()->format('Y-m-d H:i:s'))
            ->save();
    }
    /**
     * Completes this particular session.
     *
     * The multicast manager calls this with $awaitCheckout = true when
     * udp-sender exits on its own. At that moment the clients have only
     * received the last partition. They still run their post-download
     * steps and then check out through Post_Stage2, which is what closes
     * each task and its imaging log. Completing their tasks here took
     * the task away before that call arrived, so every client got "No
     * Active Task found for Host" and the imaging log was never closed
     * (forum topic 18254). In that mode the session is still closed, so
     * it does not block the group, but the tasks of hosts that received
     * the image are left for their own checkout, and so are their
     * association rows, which is how checkout finds the session.
     *
     * @param bool $awaitCheckout leave received tasks for the client.
     *
     * @return void
     */
    public function complete($awaitCheckout = false)
    {
        $taskIDs = $this->getAssociatedTaskIDs();
        $awaiting = [];
        $now = self::niceDate()->format('Y-m-d H:i:s');
        // An association row is not proof the host ever received anything.
        // A task that never even checked in was never on the wire, so
        // completing it reports a deployment that did not happen.
        //
        // The predicate is deliberately narrow. A host that arrived is at
        // checked-in or, once TaskQueue::checkIn() has run, in progress, and
        // checked-in (2) is itself inside getQueuedStates() (0..2), so
        // testing against that whole set would cancel every task in every
        // session. Only the states below checked-in mean "never arrived".
        // Percent is avoided for the same reason: a task reporting 99 at the
        // final flush is a success and must never be turned into a failure.
        if (count($taskIDs)) {
            $neverStarted = (array)Route::getIds(
                'task',
                [
                    'id' => $taskIDs,
                    'stateID' => array_values(
                        array_diff(
                            self::getQueuedStates(),
                            [self::getCheckedInState()]
                        )
                    )
                ]
            );
            $received = array_values(
                array_diff($taskIDs, $neverStarted)
            );
            if ($awaitCheckout && count($received)) {
                $awaiting = (array)Route::getIds(
                    'task',
                    [
                        'id' => $received,
                        'stateID' => [
                            self::getCheckedInState(),
                            self::getProgressState()
                        ]
                    ]
                );
            } elseif (count($received)) {
                (new TaskManager())->update(
                    ['id' => $received],
                    '',
                    [
                        'stateID' => self::getCompleteState(),
                        'stateChangedTime' => $now
                    ]
                );
            }
            if (count($neverStarted)) {
                (new TaskManager())->update(
                    ['id' => $neverStarted],
                    '',
                    [
                        'stateID' => self::getCancelledState(),
                        'stateChangedTime' => $now
                    ]
                );
            }
        }
        $find = ['msID' => $this->get('id')];
        if (count($awaiting)) {
            $find['taskID'] = array_values(array_diff($taskIDs, $awaiting));
        }
        if (!isset($find['taskID']) || count($find['taskID'])) {
            Route::deletemass('multicastsessionassociation', $find);
        }
        return $this
            ->set('stateID', self::getCompleteState())
            ->set('name', '')
            ->set('clients', 0)
            ->set('completetime', self::niceDate()->format('Y-m-d H:i:s'))
            ->save();
    }
}
