<?php
/**
 * Sync path replicator service.
 *
 * PHP version 7.4+
 *
 * @category SyncReplicator
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Items\StorageNode;
use FOG\Items\SyncPath;
use FOG\Router\Route;
use FOG\Util\SyncNow;

/**
 * Sync path replicator service.
 *
 * The sequence lives in FOGReplicator. All that is here is what genuinely
 * differs.
 *
 * One cycle runs three passes: the sync paths, the snapins, then the images.
 * The snapin and image passes used to be their own daemons,
 * FOGSnapinReplicator and FOGImageReplicator (#2336).
 *
 * A sync path is a directory under a node's ftppath (the post-download and
 * post-init scripts, #2322). It replicates like an image: from the master of
 * its primary group to the masters of the groups it is associated with. Two
 * things differ from an image. Every group's master copies every enabled sync
 * path to its own nodes, associated or not, because a group that does not opt
 * in keeps its own scripts and still spreads them. And a file that exists only
 * on a target is deleted only when the item's deleteOnTarget is set.
 *
 * The messages are literal _() calls rather than something the base builds
 * from a noun, and that is deliberate: gettext extracts msgids from the
 * source text, so _("There are no $noun available!") would never translate
 * and would never appear in the .pot -- silently, forever.
 *
 * @category SyncReplicator
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncReplicator extends FOGReplicator
{
    /**
     * The log name the image transfer logs hang from, and the Log Viewer
     * reads them by: fogreplicator.<image>.transfer.<node>.log.
     *
     * @var string
     */
    const IMAGE_TRANSFER_LOG = 'fogreplicator.log';
    /**
     * Where to get the services sleeptime
     *
     * @var string
     */
    public static $sleeptime = 'SYNCREPSLEEPTIME';

    /**
     * Seconds between two looks for a due scheduled Apply while the service
     * waits for its next pass.
     *
     * @var int
     */
    const APPLY_TICK = 60;

    /** @var resource|null */
    private $remoteApplyWorker;

    /** @var resource|null */
    private $remoteSnapinWorker;

    /**
     * Whether a worker runs even when no pick is due, to remove what a stopped
     * worker left. Set at the start of the service and after a worker for a
     * due pick ended badly.
     *
     * @var bool
     */
    private $_remoteSnapinSweep = true;

    /** @var bool Whether a pick was due when the worker started. */
    private $_remoteSnapinDue = false;

    /** @var int */
    private $_nextApplyTick = 0;

    /**
     * Is this a storage node install, as the last pass read it? The wait has
     * no database connection to read it with. null before the first pass.
     *
     * @var bool|null
     */
    private $_onNode = null;

    /**
     * Seconds between two looks for a Sync now while the service waits for its
     * next pass (#3848).
     *
     * @var int
     */
    const SYNC_NOW_TICK = 60;

    /**
     * Seconds between two looks inside a pass, at least. A pass can check
     * hundreds of items in a few seconds, and a look of a storage node is a
     * signed request to the main server.
     *
     * @var int
     */
    const SYNC_NOW_GAP = 5;

    /**
     * Seconds a pass, or a compare, waits before it asks again when the main
     * server gave no answer: one try can take two minutes.
     *
     * @var int
     */
    const SYNC_NOW_RETRY = 600;

    /**
     * How many times one Sync now copies to a node.
     *
     * @var int
     */
    const SYNC_NOW_COPIES = 3;

    /**
     * Seconds a Sync now waits until the target node checked its large files.
     *
     * @var int
     */
    const SYNC_NOW_HASH_WAIT = 86400;

    /** @var int When the last look for a Sync now ended. */
    private $_syncNowLooked = 0;

    /**
     * No look between two items of a pass before this time. 0 when the last
     * look got an answer.
     *
     * @var int
     */
    private $_syncNowRetry = 0;

    /**
     * The request that a compare works on: 'row', and 'next', when to check it
     * again. Empty outside a compare for a Sync now.
     *
     * @var array
     */
    private $_syncNowNow = [];

    /**
     * The master records of this machine at its last pass. Without one, the
     * service does not look for a Sync now.
     *
     * @var int[]
     */
    private $_syncNowMasters = [];

    /**
     * What this process knows of the Sync now rows it works on, by row ID:
     * 'time' (of the request), 'source', 'copies', 'started' (a copy began, in
     * this process or before it), 'proc' and 'transfer' (the running copy and
     * its keys in procRef), 'since' (when the wait for the large files began),
     * 'next' (no compare before this time), 'said' (the last log line), and
     * 'itemName' and 'name' (the item and its target, for the log).
     *
     * @var array
     */
    private $_syncNow = [];

    /**
     * Which targets of running copies answered in this look: node ID => bool,
     * or null when it is not known.
     *
     * @var array
     */
    private $_syncNowAnswered = [];

    /**
     * The item locks of this process: 'of' (the arguments of SyncItemLock)
     * and 'procs' (the copies that keep the lock).
     *
     * @var array
     */
    private $_itemLocks = [];

    /**
     * The lock of the copy that replicateItems() makes now: the arguments of
     * SyncItemLock and the name of the item. null for a snapin or an image.
     *
     * @var array|null
     */
    private $_copyLock = null;

    /** Run metadata pulls independently of the image and file passes. */
    public function serviceRun()
    {
        $this->_onNode = NodeWrites::active();
        $this->_remoteApply();
        $this->_remoteSnapinPick();
        $this->_syncNowStartPass();
        parent::serviceRun();
    }

    /**
     * Looks for a due scheduled Apply and for a Sync now between two passes
     * too. A pass is SYNCREPSLEEPTIME apart, 10 minutes by default, and a
     * schedule can be every 5 minutes.
     *
     * A storage node never looks for an Apply. It looks for a Sync now, but
     * only when it is a master: a look opens a connection to the main server's
     * database (forum 18345).
     *
     * @param \DateTime $nextrun When the next pass is due.
     *
     * @return void
     */
    protected function waitUntilDue($nextrun)
    {
        parent::waitUntilDue($nextrun);
        $apply = time() >= $this->_nextApplyTick && !($this->_onNode ?? NodeWrites::active());
        $syncNow = $this->_syncNowDue();
        if (!$apply && !$syncNow) {
            return;
        }
        // The wait released the database connection; the look needs it.
        $this->waitDbReady();
        if ($apply) {
            $this->_remoteApply();
            $this->_remoteSnapinPick();
        }
        if ($syncNow) {
            $this->_syncNowLook();
        }
        $this->releaseDbWhileIdle();
    }

    /**
     * The database connection stays open while it holds an item lock: the lock
     * ends with the connection (#3848).
     *
     * @return void
     */
    protected function releaseDbWhileIdle()
    {
        $this->_freeItemLocks();
        if (!SyncItemLock::holds()) {
            parent::releaseDbWhileIdle();
        }
    }

    /**
     * Looks for a Sync now between two items, so that a request does not wait
     * for the whole pass (#3848).
     *
     * @return void
     */
    protected function beforeItem()
    {
        if (time() >= $this->_syncNowRetry && time() - $this->_syncNowLooked >= self::SYNC_NOW_GAP) {
            $this->_syncNowLook();
        }
    }

    /**
     * Copies one item, in its turn of a pass or for a Sync now. A sync item is copied only under its lock: a
     * scheduled copy never runs together with a Sync now of the item, on any
     * master (#3848).
     *
     * @param int        $myStorageGroupID      this servers groupid
     * @param int        $myStorageNodeID       this servers nodeid
     * @param object     $Obj                   the item
     * @param bool       $master                master->master or master->nodes
     * @param bool       $deleteTargetOnlyFiles delete a file that exists only
     *                                          on the target
     * @param array      $pullNodeIDs           the nodes that pull the image
     * @param array|null $only                  the Sync now, null in a pass
     *
     * @return void
     */
    protected function replicateItems(
        $myStorageGroupID,
        $myStorageNodeID,
        $Obj,
        $master = false,
        $deleteTargetOnlyFiles = true,
        array $pullNodeIDs = [],
        ?array $only = null
    ) {
        $name = addcslashes((string)$Obj->get('name'), "\0..\37\177");
        // A Sync now took its lock already, for all its nodes.
        $lock = null;
        $this->_copyLock = null;
        if ($Obj instanceof SyncPath) {
            $kind = null === $only ? SyncItemLock::SCHEDULED : SyncItemLock::MANUAL;
            $this->_copyLock = [[$kind, (int)$Obj->get('id'), (int)$myStorageNodeID], $name];
            $lock = null === $only ? $this->_copyLock[0] : null;
        }
        if (null !== $lock) {
            $locked = $this->_lockItem($lock, $name);
            if (false === $locked) {
                self::outall(' * ' . sprintf(_('%s: a Sync now of this item runs, so this pass skips it.'), $name));
            }
            if (true !== $locked) {
                return;
            }
        }
        try {
            parent::replicateItems(
                $myStorageGroupID,
                $myStorageNodeID,
                $Obj,
                $master,
                $deleteTargetOnlyFiles,
                $pullNodeIDs,
                $only
            );
        } finally {
            $this->_copyLock = null;
            if (null !== $lock) {
                $key = 'SyncPath:' . $Obj->get('name');
                foreach (['group', 'node'] as $type) {
                    $this->_keepItemLock($lock, (array)($this->procRef[$type][$key] ?? []));
                }
                $this->_freeItemLocks();
            }
        }
    }

    /**
     * A sync item is changed on a target only while its lock is held. A long
     * compare can lose the connection, and the lock with it. Then the other
     * side could have begun (#3848). A Sync now also asks each minute whether
     * its request still counts.
     *
     * @return bool
     */
    protected function mayChangeTarget(): bool
    {
        if (null === $this->_copyLock) {
            return true;
        }
        if (!$this->_holdsCopyLock()) {
            return false;
        }
        if (!$this->_syncNowNow) {
            return true;
        }
        $row = $this->_syncNowNow['row'];
        if (time() >= $this->_syncNowNow['next']) {
            $rows = null;
            try {
                $rows = $this->_syncNowTake($row['source']);
            } catch (\Throwable $e) {
                self::outall(' * ' . sprintf(_('Sync now: %s'), addcslashes($e->getMessage(), "\0..\37\177")));
            }
            // Only an answer without the request ends it. Files can be deleted
            // on the target already, and a copy that stops now leaves them
            // missing.
            if (null !== $rows && !$this->_syncNowCounts($row, $rows)) {
                return false;
            }
            $this->_syncNowNow['next'] = time() + (null === $rows ? self::SYNC_NOW_RETRY : self::SYNC_NOW_TICK);
            // The question can open a new connection, and the lock ends with
            // the old one.
            if (!$this->_holdsCopyLock()) {
                return false;
            }
        }
        // The target changes from here on, so an item that is disabled now does
        // not stop the copy halfway.
        $this->_syncNow[$row['id']]['started'] = true;
        return true;
    }

    /**
     * Does this process hold the lock of the copy it makes? It takes a lock
     * that was lost again, when the other side did not.
     *
     * @return bool
     */
    private function _holdsCopyLock(): bool
    {
        list($lock, $name) = $this->_copyLock;
        try {
            if (SyncItemLock::mine(...$lock)) {
                return true;
            }
        } catch (\Throwable $e) {
            // _lockItem() asks again, and logs the error.
            unset($e);
        }
        return true === $this->_lockItem($lock, $name);
    }

    /**
     * Takes an item lock for this process.
     *
     * @param array  $lock The arguments of SyncItemLock::take().
     * @param string $name The item, for the log.
     *
     * @return bool|null false when the other side works on the item now, null
     *                   when the database did not answer
     */
    private function _lockItem(array $lock, string $name): ?bool
    {
        try {
            if (!SyncItemLock::take(...$lock)) {
                return false;
            }
        } catch (\Throwable $e) {
            self::outall(
                ' * ' . sprintf(
                    _('%1$s: not copied now, because FOG could not lock the item: %2$s'),
                    $name,
                    addcslashes($e->getMessage(), "\0..\37\177")
                )
            );
            return null;
        }
        $this->_keepItemLock($lock, []);
        return true;
    }

    /**
     * Ties copies to an item lock: it is held until the last one ended.
     *
     * @param array $lock  The arguments of SyncItemLock::take().
     * @param array $procs The process handles of the copies.
     *
     * @return void
     */
    private function _keepItemLock(array $lock, array $procs): void
    {
        $key = implode('|', $lock);
        $this->_itemLocks[$key] = $this->_itemLocks[$key] ?? ['of' => $lock, 'procs' => []];
        foreach ($procs as $proc) {
            if (!in_array($proc, $this->_itemLocks[$key]['procs'], true)) {
                $this->_itemLocks[$key]['procs'][] = $proc;
            }
        }
    }

    /**
     * Gives back each item lock whose copies all ended.
     *
     * @param string|null $kind Only the locks of this kind, null for all.
     *
     * @return void
     */
    private function _freeItemLocks(?string $kind = null): void
    {
        foreach ($this->_itemLocks as $lock) {
            if (null === $kind || $kind === $lock['of'][0]) {
                $this->_freeItemLock($lock['of']);
            }
        }
    }

    /**
     * Gives back one item lock when its copies all ended.
     *
     * @param array $of The arguments of SyncItemLock::take().
     *
     * @return void
     */
    private function _freeItemLock(array $of): void
    {
        $key = implode('|', $of);
        foreach ($this->_itemLocks[$key]['procs'] ?? [] as $i => $proc) {
            if (!$this->isRunning($proc)) {
                unset($this->_itemLocks[$key]['procs'][$i]);
            }
        }
        if (empty($this->_itemLocks[$key]['procs'])) {
            SyncItemLock::release(...$of);
            unset($this->_itemLocks[$key]);
        }
    }

    /**
     * Finds the master records of this machine for the looks of the next pass
     * and the wait after it, and looks for a Sync now.
     *
     * A record that was a master at the last pass is in this one look too. The
     * main server then says why its requests end, and their copies stop.
     *
     * @return void
     */
    private function _syncNowStartPass(): void
    {
        $masters = [];
        try {
            foreach ($this->checkIfNodeMaster() as $StorageNode) {
                $masters[] = (int)$StorageNode->id;
            }
        } catch (\Throwable $e) {
            // Not a master. The pass itself says so in the log.
            unset($e);
        }
        $this->_syncNowMasters = array_merge($this->_syncNowMasters, $masters);
        $this->_syncNowLook();
        $this->_syncNowMasters = $masters;
    }

    /**
     * Is a look due between two passes? Every SYNC_NOW_TICK seconds, and at
     * once when a copy of a Sync now ended.
     *
     * @return bool
     */
    private function _syncNowDue(): bool
    {
        foreach ($this->_syncNow as $known) {
            if (null !== $known['proc'] && !$this->isRunning($known['proc'])) {
                return true;
            }
        }
        return ($this->_syncNowMasters || $this->_syncNow || $this->_itemLocks)
            && time() - $this->_syncNowLooked >= self::SYNC_NOW_TICK;
    }

    /**
     * One look for the Sync now requests of this machine: stops what is not
     * wanted any more, compares, and starts the next copies.
     *
     * A failure is logged and never ends the pass around it.
     *
     * @return void
     */
    private function _syncNowLook(): void
    {
        $this->_syncNowAnswered = [];
        foreach ($this->_syncNow as $rowID => $known) {
            if (!$this->isRunning($known['proc'])) {
                $this->_syncNow[$rowID]['proc'] = null;
            }
        }
        // A scheduled copy that ended is no reason to wait. The lock of a Sync
        // now stays: its compare comes next.
        $this->_freeItemLocks(SyncItemLock::SCHEDULED);
        try {
            SyncItemLock::keep();
        } catch (\Throwable $e) {
            // The look goes on: it can still stop a copy. Without its lock no
            // copy starts.
            self::outall(' * ' . sprintf(_('Sync now: %s'), addcslashes($e->getMessage(), "\0..\37\177")));
        }
        try {
            if ((int)self::getSetting('SYNCREPLICATORGLOBALENABLED') < 1 || !$this->kindOn($this->descriptor())) {
                return;
            }
            // One by one: a refusal for one record says nothing of the others.
            $sources = array_merge($this->_syncNowMasters, array_column($this->_syncNow, 'source'));
            // _syncNowSource() clears it when an answer comes.
            $this->_syncNowRetry = $sources ? PHP_INT_MAX : 0;
            foreach (array_unique($sources) as $source) {
                $this->_syncNowSource($source);
            }
        } catch (\Throwable $e) {
            self::outall(' * ' . sprintf(_('Sync now: %s'), addcslashes($e->getMessage(), "\0..\37\177")));
        } finally {
            $this->_freeItemLocks();
            // The end, not the start: a look can take longer than the gap.
            $this->_syncNowLooked = time();
            if ($this->_syncNowRetry > 0) {
                $this->_syncNowRetry = time() + self::SYNC_NOW_RETRY;
            }
        }
    }

    /**
     * The Sync now requests of one master record of this machine.
     *
     * No answer of the main server, or a refusal, is not an empty list: then
     * nothing starts and nothing stops.
     *
     * @param int $source The master record.
     *
     * @return void
     */
    private function _syncNowSource(int $source): void
    {
        $rows = $this->_syncNowTake($source);
        if (null === $rows) {
            foreach ($this->_syncNow as $rowID => $known) {
                // A record that is gone gets no answer any more.
                if ($known['source'] === $source && null === $known['proc']
                    && !in_array($source, $this->_syncNowMasters, true)
                ) {
                    unset($this->_syncNow[$rowID]);
                }
            }
            return;
        }
        $this->_syncNowRetry = 0;
        $rows = array_column($rows, null, 'id');
        foreach ($this->_syncNow as $rowID => $known) {
            // The time differs when the row has a new request.
            if ($known['source'] !== $source || ($rows[$rowID]['time'] ?? null) === $known['time']) {
                continue;
            }
            if (null !== $known['proc']) {
                self::outall(
                    ' * ' . sprintf(
                        _('Stopping the copy of %1$s to %2$s, because its request ended.'),
                        $known['itemName'],
                        $known['name']
                    )
                );
                list($type, $key, $index) = $known['transfer'];
                if (($this->procRef[$type][$key][$index] ?? null) === $known['proc']) {
                    $this->stopTransfers($type, $key, $index);
                }
            }
            unset($this->_syncNow[$rowID]);
        }
        $items = [];
        foreach ($rows as $row) {
            $items[$row['item']][] = $row;
        }
        foreach ($items as $itemRows) {
            $this->_syncNowItem($source, $itemRows);
        }
    }

    /**
     * Asks for the active requests of one master record.
     *
     * @param int $source The master record.
     *
     * @return array|null The rows of SyncNow::take(), null without an answer
     */
    private function _syncNowTake(int $source): ?array
    {
        if (!NodeWrites::active()) {
            return SyncNow::take([$source]);
        }
        // The return value says "write directly" for a main server that is
        // older than this node. There is nothing to write, and no request.
        NodeWrites::route(['op' => 'syncNow', 'kind' => 'take', 'nodes' => [$source]], $result);
        return NodeWrites::accepted($result) && is_array($result['rows'] ?? null) ? $result['rows'] : null;
    }

    /**
     * Records what happened with a request. A final state ends it here too.
     * When the main server did not take it, the next look compares again.
     *
     * @param array  $row     A row of SyncNow::take().
     * @param string $state   The new state.
     * @param string $message A sentence for the user, or ''.
     *
     * @return bool Did the main server take it?
     */
    private function _syncNowReport(array $row, string $state, string $message = ''): bool
    {
        $message = SyncNow::storable($message);
        $said = sprintf(
            '' === $message
                ? _('Sync now of %1$s to %2$s (%3$s)')
                : _('Sync now of %1$s to %2$s (%3$s): %4$s'),
            addcslashes($row['itemName'], "\0..\37\177"),
            addcslashes($row['name'], "\0..\37\177"),
            $state,
            addcslashes($message, "\0..\37\177")
        );
        if (($this->_syncNow[$row['id']]['said'] ?? '') !== $said) {
            self::outall(' * ' . $said);
        }
        if (isset($this->_syncNow[$row['id']])) {
            $this->_syncNow[$row['id']]['said'] = $said;
        }
        $taken = false;
        try {
            if (NodeWrites::active()) {
                NodeWrites::route(
                    ['op' => 'syncNow', 'kind' => 'report', 'row' => $row['id'], 'state' => $state, 'message' => $message],
                    $result
                );
                $taken = NodeWrites::accepted($result);
            } else {
                $taken = SyncNow::report($row['id'], [$row['source']], $state, $message);
            }
        } catch (\Throwable $e) {
            self::outall(' * ' . sprintf(_('Sync now: %s'), addcslashes($e->getMessage(), "\0..\37\177")));
        }
        if ($taken && in_array($state, [SyncNow::DONE, SyncNow::FAILED], true)) {
            unset($this->_syncNow[$row['id']]);
        }
        return $taken;
    }

    /**
     * Works on the requests for one item from one master record.
     *
     * @param int   $source The master record.
     * @param array $rows   Rows of SyncNow::take().
     *
     * @return void
     */
    private function _syncNowItem(int $source, array $rows): void
    {
        $check = [];
        foreach ($rows as $row) {
            $known = $this->_syncNow[$row['id']] ?? null;
            if (null !== $known && null !== $known['proc']) {
                // Another state: the report of the start did not arrive.
                $copying = SyncNow::COPYING === $row['state'];
                $answers = $this->_syncNowAnswers($row['node']);
                if (null === $answers) {
                    $message = $copying ? $row['message'] : '';
                } else {
                    $message = $answers
                        ? ''
                        : SyncNow::storable(sprintf(_('%s does not answer. FOG keeps trying.'), $row['name']));
                }
                if (!$copying || $message !== $row['message']) {
                    $this->_syncNowReport($row, SyncNow::COPYING, $message);
                }
                continue;
            }
            // The source node gets the files first, or the target still
            // checks its large files.
            if ($row['hold'] || time() < ($known['next'] ?? 0)) {
                continue;
            }
            if (!$row['enabled'] && SyncNow::COPYING !== $row['state'] && empty($known['started'])) {
                $this->_syncNowReport($row, SyncNow::FAILED, _('The sync item is disabled.'));
                continue;
            }
            $check[] = $row;
            // After a restart of the service this is a new entry, so the
            // count of copies starts again.
            $this->_syncNow[$row['id']] = $known ?? [
                'time' => $row['time'],
                'source' => $source,
                'itemName' => addcslashes($row['itemName'], "\0..\37\177"),
                'name' => addcslashes($row['name'], "\0..\37\177"),
                'copies' => 0,
                'started' => SyncNow::COPYING === $row['state'],
                'proc' => null,
                'transfer' => null,
                // It waited for the large files before the restart. Since when
                // is not stored. The time of the request is the limit, or a
                // service that restarts each day would wait for ever.
                'since' => SyncNow::CHECKING === $row['state'] && self::_syncNowWaitText($row) === $row['message']
                    ? time() - $row['age']
                    : null,
                'next' => 0,
                'said' => '',
            ];
        }
        if (!$check) {
            return;
        }
        $lock = [SyncItemLock::MANUAL, $check[0]['item'], $source];
        $locked = $this->_lockItem($lock, addcslashes($check[0]['itemName'], "\0..\37\177"));
        if (null === $locked) {
            return;
        }
        $wanted = [];
        foreach ($check as $row) {
            if (!$locked) {
                $this->_syncNowReport(
                    $row,
                    SyncNow::COPYING === $row['state'] ? SyncNow::CHECKING : $row['state'],
                    _('A scheduled copy of this item runs.')
                );
                continue;
            }
            // Without this answer the request may be gone: no copy starts.
            if ($this->_syncNowReport($row, SyncNow::CHECKING, $this->_syncNowCheckText($row))) {
                $wanted[] = $row;
            }
        }
        // One node at a time: a compare can take hours, and the request of the
        // next node is checked again before its own.
        foreach ($wanted as $row) {
            $this->_syncNowCompare(
                $lock,
                $row,
                $this->_syncNow[$row['id']]['copies'] >= self::SYNC_NOW_COPIES
            );
        }
        // The next item can take hours, and a pass can have this one now.
        $this->_freeItemLock($lock);
    }

    /**
     * Does the target of a running copy answer over FTP? lftp tries again by
     * itself for a long time, and does not say so (#4080). Each node is asked
     * once in a look. This changes nothing for the copy.
     *
     * A refused login is an answer.
     *
     * @param int $nodeID The target node.
     *
     * @return bool|null null when FOG could not look up the node
     */
    private function _syncNowAnswers(int $nodeID): ?bool
    {
        if (array_key_exists($nodeID, $this->_syncNowAnswered)) {
            return $this->_syncNowAnswered[$nodeID];
        }
        $answers = null;
        try {
            // The list row, not getItem(): that one tests the web and ssh
            // ports of the node too, for `online`.
            $node = Route::getList('storagenode', ['id' => [$nodeID]])[0] ?? null;
            if (null !== $node) {
                // As in replicateItems(): a storage node has the login from
                // the main server.
                $login = static::onStorageNodeInstall() ? NodeCredsCache::target($nodeID) : null;
                self::$FOGFTP->username = $login['user'] ?? $node->user;
                self::$FOGFTP->password = $login['pass'] ?? $node->pass;
                self::$FOGFTP->host = $node->ip;
                $answers = self::$FOGFTP->connect('', StorageNode::resolveFtpPort($node->ftpport ?? 0), 5)
                    || 'login' === self::$FOGFTP->lastFailure();
                if ($answers) {
                    self::$FOGFTP->close();
                }
            }
        } catch (\Throwable $e) {
            self::outall(' * ' . sprintf(_('Sync now: %s'), addcslashes($e->getMessage(), "\0..\37\177")));
        }
        return $this->_syncNowAnswered[$nodeID] = $answers;
    }

    /**
     * The message of a compare.
     *
     * @param array $row A row of SyncNow::take().
     *
     * @return string
     */
    private function _syncNowCheckText(array $row): string
    {
        $known = $this->_syncNow[$row['id']];
        if (null !== $known['since']) {
            return self::_syncNowWaitText($row);
        }
        return $known['copies'] > 0 ? _('Copied. FOG compares the files again.') : '';
    }

    /**
     * The message while a request waits for the full hashes of its target.
     *
     * @param array $row A row of SyncNow::take().
     *
     * @return string
     */
    private static function _syncNowWaitText(array $row): string
    {
        return SyncNow::storable(sprintf(_('Copied. %s checks the large files in full.'), $row['name']));
    }

    /**
     * Does a request still count? The next look says why one ended.
     *
     * @param array $row The row of SyncNow::take() that is worked on.
     * @param array $now The rows of SyncNow::take() now.
     *
     * @return bool
     */
    private function _syncNowCounts(array $row, array $now): bool
    {
        $new = array_column($now, null, 'id')[$row['id']] ?? null;
        return null !== $new && $new['time'] === $row['time']
            && ($new['enabled'] || !empty($this->_syncNow[$row['id']]['started']));
    }

    /**
     * Compares one item on one node, and starts the copy that it needs.
     *
     * Another item or node can have come first in this look, and its compare
     * can take hours. So the request is checked again first. Nothing starts
     * without an answer.
     *
     * @param array $lock      The item lock that is held.
     * @param array $row       A row of SyncNow::take().
     * @param bool  $checkOnly True after the last copy: nothing is changed.
     *
     * @return void
     */
    private function _syncNowCompare(array $lock, array $row, bool $checkOnly): void
    {
        if (!$this->_syncNowCounts($row, $this->_syncNowTake($row['source']) ?? [])) {
            return;
        }
        $open = true;
        $why = _('The service did not compare this node. Its log has the reason.');
        $this->_syncNowNow = ['row' => $row, 'next' => time() + self::SYNC_NOW_TICK];
        try {
            $this->replicateChosen(
                $row['item'],
                $row['group'],
                $row['source'],
                $row['master'],
                [
                    'nodes' => [$row['node']],
                    'checkOnly' => $checkOnly,
                    'outcome' => function (int $nodeID, string $state, string $message, array $detail) use (&$open, $lock, $row) {
                        if ($open && $nodeID === $row['node']) {
                            $open = false;
                            $this->_syncNowOutcome($lock, $row, $state, $message, $detail);
                        }
                    },
                ]
            );
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        } finally {
            $this->_syncNowNow = [];
        }
        if ($open) {
            $this->_syncNowReport($row, SyncNow::FAILED, $why);
        }
    }

    /**
     * What the outcome of one compare means for a request.
     *
     * @param array  $lock    The item lock that is held.
     * @param array  $row     A row of SyncNow::take().
     * @param string $state   The state from replicateItems().
     * @param string $message Its message.
     * @param array  $detail  Its detail.
     *
     * @return void
     */
    private function _syncNowOutcome(array $lock, array $row, string $state, string $message, array $detail): void
    {
        $known = &$this->_syncNow[$row['id']];
        if ('insync' === $state) {
            $this->_syncNowReport($row, SyncNow::DONE);
        } elseif ('copying' === $state) {
            list($type, $key, $index) = $detail['transfer'];
            $known['proc'] = $this->procRef[$type][$key][$index] ?? null;
            $known['transfer'] = $detail['transfer'];
            $known['copies']++;
            $known['started'] = true;
            $known['since'] = null;
            $this->_keepItemLock($lock, [$known['proc']]);
            $this->_syncNowReport($row, SyncNow::COPYING);
        } elseif ('running' === $state) {
            $this->_syncNowReport($row, SyncNow::COPYING);
        } elseif ('differs' === $state) {
            $this->_syncNowReport(
                $row,
                SyncNow::FAILED,
                sprintf(_('The files still differ after %d copies.'), self::SYNC_NOW_COPIES)
            );
        } elseif ('pending' === $state && !empty($detail['blocked'])) {
            // The lock went away during the compare. The next look tries again.
            $this->_syncNowReport($row, SyncNow::CHECKING, $message);
        } elseif ('pending' === $state && !empty($detail['partial'])) {
            $this->_syncNowPartial($row, (int)$detail['partial'], (int)$detail['unread'], (int)$detail['unreadSmall']);
        } elseif ('pending' === $state && !empty($detail['removed'])) {
            // Only extra files were deleted, so no copy runs. It counts like
            // one: a file that comes back each time must not go on for ever.
            $known['copies']++;
            $known['started'] = true;
            $this->_syncNowReport($row, SyncNow::CHECKING, _('Copied. FOG compares the files again.'));
        } else {
            $this->_syncNowReport($row, SyncNow::FAILED, $message);
        }
    }

    /**
     * Every file on the target matches, but the large ones were compared only
     * in part: the target node has no full hash of them yet. Its
     * FOGImageVerify makes one at its next look, so this waits for it. That
     * look decides also about a file that gave no hash at all.
     *
     * An external node, such as a NAS, runs no FOG service. It never makes a
     * hash of a large file, so the request ends at once and says so. A small
     * file is read over FTP, so one that gave no hash is a failure there too.
     *
     * @param array $row    A row of SyncNow::take().
     * @param int   $count  How many files.
     * @param int   $unread How many of them gave no hash.
     * @param int   $small  How many of those are smaller than 10 MiB.
     *
     * @return void
     */
    private function _syncNowPartial(array $row, int $count, int $unread, int $small): void
    {
        if (!empty($row['external'])) {
            if ($small > 0) {
                $state = SyncNow::FAILED;
                $count = $small;
                $text = ngettext(
                    '%1$d file on %2$s could not be compared: its hash could not be read.',
                    '%1$d files on %2$s could not be compared: their hashes could not be read.',
                    $count
                );
            } elseif ($unread > 0) {
                $state = SyncNow::DONE;
                $count = $unread;
                $text = ngettext(
                    '%1$d large file was compared by size only, because %2$s runs no FOG service.',
                    '%1$d large files were compared by size only, because %2$s runs no FOG service.',
                    $count
                );
            } else {
                $state = SyncNow::DONE;
                $text = ngettext(
                    '%1$d large file was compared only in part, because %2$s runs no FOG service.',
                    '%1$d large files were compared only in part, because %2$s runs no FOG service.',
                    $count
                );
            }
            $this->_syncNowReport($row, $state, sprintf($text, $count, $row['name']));
            return;
        }
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1) {
            if ($unread > 0) {
                $this->_syncNowReport(
                    $row,
                    SyncNow::FAILED,
                    sprintf(
                        ngettext(
                            '%1$d file on %2$s could not be compared: its hash could not be read, and image verification is off.',
                            '%1$d files on %2$s could not be compared: their hashes could not be read, and image verification is off.',
                            $unread
                        ),
                        $unread,
                        $row['name']
                    )
                );
                return;
            }
            $this->_syncNowReport(
                $row,
                SyncNow::DONE,
                sprintf(
                    ngettext(
                        'Copied. %d large file was compared only in part, because image verification is off.',
                        'Copied. %d large files were compared only in part, because image verification is off.',
                        $count
                    ),
                    $count
                )
            );
            return;
        }
        $known = &$this->_syncNow[$row['id']];
        $known['since'] = $known['since'] ?? time();
        $waited = time() - $known['since'];
        if ($waited >= self::SYNC_NOW_HASH_WAIT) {
            $this->_syncNowReport(
                $row,
                SyncNow::FAILED,
                sprintf(_('Copied, but %s did not check the large files.'), $row['name'])
            );
            return;
        }
        // Each compare reads a part of every large file again, so a long wait
        // compares less often: from each minute to each ten minutes.
        $known['next'] = time() + min(600, $waited);
        $this->_syncNowReport($row, SyncNow::CHECKING, $this->_syncNowCheckText($row));
    }

    private function _remoteSnapinPick(): void
    {
        $status = is_resource($this->remoteSnapinWorker) ? proc_get_status($this->remoteSnapinWorker) : null;
        if ($status && !$status['running']) {
            proc_close($this->remoteSnapinWorker);
            $this->remoteSnapinWorker = null;
            $this->_remoteSnapinSweep = $this->_remoteSnapinDue && $status['exitcode'] !== 0;
        }
        try {
            $entry = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
            $script = $entry === false ? '' : dirname($entry) . '/snapinpick.php';
            if ($this->remoteSnapinWorker === null && basename((string)$entry) === 'FOGSyncReplicator'
                && is_file($script) && !is_link($script)
                && (int)self::getSetting('SYNCREPLICATORGLOBALENABLED') > 0
                && self::isMainServer()
                && (($this->_remoteSnapinDue = RemoteSnapinPick::hasDue()) || $this->_remoteSnapinSweep)
            ) {
                $worker = proc_open([PHP_BINARY, $script], [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ], $pipes);
                $this->remoteSnapinWorker = is_resource($worker) ? $worker : null;
                $this->_remoteSnapinSweep = false;
            }
        } catch (\Throwable $error) {
            self::wlog(_('Could not start the remote snapin worker.'), FOG_LOG_DIR . DS . 'fogsyncreplicator.log');
        }
    }

    /** Starts the scheduled Apply worker when a schedule is due and no worker runs. */
    private function _remoteApply(): void
    {
        $this->_nextApplyTick = time() + self::APPLY_TICK;
        if (is_resource($this->remoteApplyWorker) && !proc_get_status($this->remoteApplyWorker)['running']) {
            proc_close($this->remoteApplyWorker);
            $this->remoteApplyWorker = null;
        }
        try {
            $entry = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
            $script = $entry === false ? '' : dirname($entry) . '/remoteapply.php';
            if ($this->remoteApplyWorker === null && basename((string)$entry) === 'FOGSyncReplicator'
                && is_file($script) && !is_link($script)
                && (int)self::getSetting('SYNCREPLICATORGLOBALENABLED') > 0
                && self::isMainServer() && RemoteApplySchedule::hasDue()
            ) {
                $descriptors = array_fill(0, 3, ['file', '/dev/null', 'w']);
                $descriptors[0] = ['file', '/dev/null', 'r'];
                $worker = proc_open([PHP_BINARY, $script], $descriptors, $pipes);
                $this->remoteApplyWorker = is_resource($worker) ? $worker : null;
            }
        } catch (\Throwable $error) {
            self::wlog(_('Could not start the scheduled Remote FOG Apply worker.'), FOG_LOG_DIR . DS . 'fogsyncreplicator.log');
        }
    }
    /**
     * Everything that differs from the other replicators.
     *
     * @return array
     */
    protected function descriptor()
    {
        return [
            'prefix' => 'SYNCREPLICATOR',
            'dev' => '/dev/tty5',
            'route' => 'syncpath',
            'assocRoute' => 'syncpathassociation',
            'assocField' => 'syncpathID',
            'model' => 'SyncPath',
            'nodesInEveryGroup' => true,
            'deleteField' => 'deleteOnTarget',
            // The two built-in items are the script trees. The FOG server
            // serves them from the script store, so nothing copies them.
            'skipItem' => function ($id) {
                return (new SyncPath((int)$id))->isBuiltIn();
            },
            'enabledSetting' => 'SYNCREPLICATORSYNCPATHSENABLED',
            'msg' => [
                'kindOff' => _('Sync item replication is turned off.'),
                'disabled' => _(' * Sync path replication is globally disabled'),
                'starting' => _('Starting Sync Path Replication'),
                'kind' => _('sync path replication'),
                'none' => _('There are no sync paths available!'),
                'associate' => _('sync paths to a storage group'),
                'notSyncing' => _('Not syncing Sync Path'),
                'notAssociated' => _('This group is not associated with any sync path. It copies its own files to its nodes only.')
            ]
        ];
    }
    /**
     * The passes of one cycle: the sync paths, the snapins, then the images
     * (#2336). The long image compares come last so they never delay the
     * scripts or the snapins.
     *
     * Only the first descriptor's service-level keys count: one switch
     * (SYNCREPLICATORGLOBALENABLED), one schedule and one log. Each pass also
     * has a kind switch (enabledSetting), read when the pass starts. A pass
     * entry after the first carries only the keys a pass reads: no prefix, log or
     * dev, no msg.disabled, and no msg.notAssociated unless the pass sets
     * nodesInEveryGroup.
     *
     * @return array
     */
    protected function descriptors()
    {
        return [
            $this->descriptor(),
            [
                'route' => 'snapin',
                'assocRoute' => 'snapingroupassociation',
                'assocField' => 'snapinID',
                'model' => 'Snapin',
                // A snapin group takes the plain "associate" branch, so
                // every group copies only the snapins it is associated
                // with, and a target-only file is always deleted.
                'nodesInEveryGroup' => false,
                'deleteField' => null,
                'enabledSetting' => 'SYNCREPLICATORSNAPINSENABLED',
                'msg' => [
                    'kindOff' => _('Snapin replication is turned off.'),
                    'starting' => _('Starting Snapin Replication'),
                    'kind' => _('snapin replication'),
                    'none' => _('There are no snapins available!'),
                    'associate' => _('snapins to a storage group'),
                    'notSyncing' => _('Not syncing Snapin')
                ]
            ],
            [
                'route' => 'image',
                'assocRoute' => 'imageassociation',
                'assocField' => 'imageID',
                'model' => 'Image',
                // An image is copied from the group that holds the newest
                // copy, else from its primary group (#2961).
                'isSource' => 'isReplicationSource',
                // An image group takes the plain "associate" branch, like a
                // snapin, and a target-only file is always deleted.
                'nodesInEveryGroup' => false,
                'deleteField' => null,
                'enabledSetting' => 'SYNCREPLICATORIMAGESENABLED',
                // The image transfer logs keep the name admins and the KB
                // know, fogreplicator.<image>.transfer.<node>.log.
                'transferLog' => self::IMAGE_TRANSFER_LOG,
                'msg' => [
                    'kindOff' => _('Image replication is turned off.'),
                    'starting' => _('Starting Image Replication'),
                    'kind' => _('image replication'),
                    'none' => _('There are no images available!'),
                    'associate' => _('images to a storage group'),
                    'notSyncing' => _('Not syncing Image')
                ]
            ]
        ];
    }
}
