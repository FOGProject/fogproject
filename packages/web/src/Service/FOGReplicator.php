<?php
/**
 * Shared group-to-group and group-to-node replication.
 *
 * PHP version 7.4+
 *
 * @category FOGReplicator
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Base\FOGController;
use FOG\Router\Route;
use FOG\Util\ImageSource;
use FOG\Util\ImagingEngine;

/**
 * Shared group-to-group and group-to-node replication.
 *
 * The old ImageReplicator and SnapinReplicator were ~90% the same file.
 * The sequence they share is the whole daemon: prove we are the group
 * manager, resolve the group, count what is enabled and associated, bail
 * out early if either is zero, push the extra paths, then replicate the
 * items twice -- once group-to-group for the items this group is primary
 * for, once group-to-node for all of them.
 *
 * That duplication was not harmless. It had already produced drift in the log
 * formats ('* %s' against ' * %s'), a doubled "nothing to replicate" message
 * on the image side where the snapin side used elseif, and -- in the sibling
 * pair, ImageSize and SnapinHash -- a missing-file guard that exists in one
 * copy and not the other. One body means a fix lands once.
 *
 * WHAT A SUBCLASS SUPPLIES, and why it is shaped this way.
 *
 * The data (route names, association field, model class, extra paths) is
 * ordinary configuration. The MESSAGES are not, and this is the part worth
 * reading before editing: gettext extracts msgids from the source text, so a
 * string built at runtime -- _("There are no $noun available!") -- is never
 * translated and never appears in the .pot, silently, forever. Every
 * noun-bearing message therefore stays a literal _() call in the subclass
 * that owns it, and the base asks for the finished string. That is why there
 * are six message hooks rather than one noun.
 *
 * @category FOGReplicator
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class FOGReplicator extends FOGService
{
    /**
     * Is the service globally enabled.
     *
     * @var int
     */
    private static $_repOn = 0;
    /**
     * The descriptor of the pass that is running, or null outside a pass.
     *
     * @var array|null
     */
    private $_current = null;
    /**
     * Everything that differs between the replicators, as one table.
     *
     * Required keys:
     *   prefix      settings-key prefix, e.g. 'SYNCREPLICATOR'
     *   dev         default console device
     *   route       route class for the item, e.g. 'image'
     *   assocRoute  route class for the group association
     *   assocField  association field holding the item id
     *   model       model class name, unqualified
     *   nodesInEveryGroup  bool, the group-to-node pass covers every enabled
     *               item in every group this node masters, associated with
     *               the group or not. The group-to-group pass still covers
     *               only the items associated with the group, and only from
     *               the primary group (#2322)
     *   deleteField the item field that says whether a file that exists only
     *               on a target is deleted, or null to always delete
     *   msg         disabled, starting, kind, none, associate, notSyncing,
     *               notAssociated (read when nodesInEveryGroup is set and
     *               the group has no associated item), kindOff (read when
     *               enabledSetting is set)
     *
     * Optional keys:
     *   enabledSetting  the settings key of a kind switch for this pass.
     *               A row with a value below 1 skips the pass and logs
     *               msg.kindOff; a missing row is on
     *   isSource    the name of a static method of the model, called with
     *               the group id and the item id, that answers true for the
     *               group the item is copied from. Absent: getPrimaryGroup.
     *               An image names isReplicationSource, the group that
     *               holds the newest copy (#2961)
     *   skipItem    a callable taking an item id and answering true for an
     *               item the pass never copies. The row stays: a built-in
     *               sync item holds the group association that
     *               FosScriptStore::effectiveGroup() reads
     *   transferLog  a log file name. The pass names its transfer logs
     *               <transferLog minus .log>.<item>.transfer.<node>.log in
     *               the service's log folder, not after the service log
     *               (#2336: images keep fogreplicator.log)
     *
     * @return array
     */
    abstract protected function descriptor();
    /**
     * Every descriptor this service runs in one pass, in order.
     *
     * One entry unless a subclass overrides it. The service-level keys
     * (prefix, dev) always come from descriptor(), whatever this
     * returns, so a service has one switch, one schedule and one log.
     *
     * @return array A list of descriptor arrays.
     */
    protected function descriptors()
    {
        return [$this->descriptor()];
    }
    /**
     * Reads one descriptor key, or dies saying which one is missing.
     *
     * A typo in the table is otherwise a silent null: the wrong settings
     * key reads as "unset" and the daemon quietly falls back to a default,
     * or an empty route name asks the API for a class called "". Neither
     * looks like a bug in a log.
     *
     * @param string $key  The key.
     * @param string $sub  Optional key inside msg.
     *
     * @return mixed
     */
    private function _d($key, $sub = '')
    {
        // Outside a pass (the constructor, the enable check) this is the
        // service-level descriptor.
        $desc = $this->_current ?: $this->descriptor();
        if (!array_key_exists($key, $desc)) {
            throw new \Exception(
                sprintf(
                    'Replicator descriptor for %s has no "%s"',
                    static::class,
                    $key
                )
            );
        }
        if ('' === $sub) {
            return $desc[$key];
        }
        if (!array_key_exists($sub, (array)$desc[$key])) {
            throw new \Exception(
                sprintf(
                    'Replicator descriptor for %s has no "%s.%s"',
                    static::class,
                    $key,
                    $sub
                )
            );
        }
        return $desc[$key][$sub];
    }
    /**
     * The fully-qualified model class.
     *
     * Qualified rather than relying on the global compatibility alias,
     * which only exists once the class has been loaded -- and nothing
     * here guarantees that it has been.
     *
     * The bucket is named rather than taken from __NAMESPACE__: the
     * models live in FOG\Items and this class lives in FOG\Service, so
     * before Move 2 the two happened to coincide in a flat tree and no
     * longer do. Building a COLLABORATOR's name from the CALLER's
     * namespace is the mistake; it produced FOG\Service\Image.
     *
     * @return string
     */
    private function _modelClass()
    {
        return 'FOG\\Items\\' . $this->_d('model');
    }
    /**
     * A model instance for this item type.
     *
     * @param int $id The item to load.
     *
     * @return FOGController
     */
    private function _newItem($id)
    {
        return self::getClass($this->_modelClass(), $id);
    }
    /**
     * Initializes the replicator.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $prefix = $this->_d('prefix');
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting(
            [
                $prefix . 'DEVICEOUTPUT',
                $prefix . 'LOGFILENAME',
                static::$sleeptime
            ]
        );
        static::$log = self::serviceLogFile($prefix . 'LOGFILENAME', $log);
        // GH-497: the log is not deleted on start. Rotation is handled by
        // FOGService, so a restart no longer throws away the evidence of
        // whatever made the admin restart the service.
        static::$dev = (
            $dev ?
            $dev :
            $this->_d('dev')
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            600
        );
    }
    /**
     * The one pass over every group this node masters.
     *
     * @return void
     */
    private function _commonOutput()
    {
        $this->_purgeExpiredTransfers();
        // Before the two ways out below: a push of an earlier cycle can still
        // run when the service is turned off, or masters no node any more.
        $this->_stopChangedImages();
        try {
            // Re-read every pass: a daemon must notice the setting being
            // turned off without needing a restart.
            self::$_repOn = (int) self::getSetting(
                $this->_d('prefix') . 'GLOBALENABLED'
            );
            if (self::$_repOn < 1) {
                throw new \Exception($this->_d('msg', 'disabled'));
            }
            $this->_handBackVerified();
            // A machine that masters no node still runs the image pull pass
            // below (ADR 0046, step 2); "not the master" is logged after it.
            $notMaster = null;
            $StorageNodes = [];
            try {
                $StorageNodes = $this->checkIfNodeMaster();
            } catch (\Exception $e) {
                $notMaster = $e;
            }
            if (null === $notMaster) {
                $this->_pushCycle($StorageNodes);
            }
            // Last in the cycle, in the foreground, after every push of the
            // cycle has started. The next cycle starts only after it ends.
            $this->imagePullPass();
            if (null !== $notMaster) {
                throw $notMaster;
            }
        } catch (\Exception $e) {
            self::outall(
                sprintf(
                    ' * %s',
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * Removes the expired transfer tokens (ADR 0055, D4), at the start of a
     * cycle, on the server that holds the main database.
     *
     * An expired row is already refused by content.php (it reads
     * ctExpires > now), so this only keeps the table small. One statement.
     * A storage-node install does not run it: it connects as the storage
     * node database user (FOG_STORAGENODE_MYSQLUSER, which the installer
     * grants no DELETE), and the nodes of a group would race to delete the
     * same rows. The main server runs it, whether its database is local or
     * on another host. A failure is logged and never ends the cycle.
     *
     * @return void
     */
    private function _purgeExpiredTransfers()
    {
        // The setting, or its default, marks a storage-node install. An
        // install with no database user defined runs nothing either.
        if (!defined('DATABASE_USERNAME') || self::isStorageNodeInstall()) {
            return;
        }
        try {
            $now = self::storageNow();
            foreach (['contentTransfers' => 'ctExpires', 'snapinTransfers' => 'sptExpires'] as $table => $column) {
                $done = self::$DB->query("DELETE FROM `$table` WHERE `$column` < :now", [], [':now' => $now]);
                // query() returns its object also when the statement failed.
                if (false === $done || false !== $done->error) {
                    throw new \RuntimeException(_('the query failed'));
                }
            }
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    _('Removing expired transfer tokens failed'),
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * Stops each running push of an image that is not ready any more (#3643).
     *
     * A push can run longer than a cycle. An image that was deleted or
     * renamed, or whose engine was changed, is not in the list of the push
     * any more, so _replicateGroup() never reaches its running transfer.
     *
     * It reads only, so a storage node runs it too. A failure is logged and
     * stops nothing: a failed query must not read as "no image is ready".
     *
     * @return void
     */
    private function _stopChangedImages(): void
    {
        $running = [];
        foreach (['group', 'node'] as $type) {
            foreach ((array)($this->procRef[$type] ?? []) as $key => $transfers) {
                // stopTransfers() leaves an empty entry until the next
                // housekeeping. Nothing runs for it.
                if (0 === strpos((string)$key, 'Image:') && !empty($transfers)) {
                    $running[] = [$type, (string)$key, substr((string)$key, strlen('Image:'))];
                }
            }
        }
        if (!$running) {
            return;
        }
        try {
            $names = array_values(array_unique(array_column($running, 2)));
            $query = self::$DB->link()->prepare(
                'SELECT `imageName` FROM `images` WHERE `imageDataState` = ' . ImagingEngine::DATA_READY
                . ' AND `imageName` IN (' . implode(',', array_fill(0, count($names), '?')) . ')'
            );
            $query->execute($names);
            $ready = $query->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    _('Could not check the running image copies'),
                    addcslashes($e->getMessage(), "\0..\37\177")
                )
            );
            return;
        }
        foreach ($running as [$type, $key, $name]) {
            // The exact text: the database ignores the letter case.
            if (in_array($name, $ready, true)) {
                continue;
            }
            self::outall(
                ' * ' . sprintf(
                    _('Stopping the copy of image %s: it is not there any more, or its imaging engine was changed'),
                    addcslashes($name, "\0..\37\177")
                )
            );
            $this->stopTransfers($type, $key);
        }
    }
    /**
     * Makes the primary group the source again for each image whose branch
     * copy and primary copy are verified (ADR 0060, D6), before the push of
     * the cycle. The main server does this for every group, because a branch
     * master that is a storage node cannot write the flag. It obeys
     * SYNCREPLICATORIMAGESENABLED like the image push. A failure is logged
     * and never ends the cycle: the branch stays the source.
     *
     * @return void
     */
    private function _handBackVerified()
    {
        // As in _purgeExpiredTransfers(): not on a storage-node install.
        if (!defined('DATABASE_USERNAME') || self::isStorageNodeInstall()) {
            return;
        }
        try {
            $kindOn = self::getSetting('SYNCREPLICATORIMAGESENABLED');
            if (null !== $kindOn && (int)$kindOn < 1) {
                return;
            }
            foreach (ImageSource::handBackVerified() as $name) {
                self::outall(
                    ' * ' . sprintf(
                        _('%1$s: the primary group holds the newest copy again'),
                        addcslashes($name, "\0..\37\177")
                    )
                );
            }
        } catch (\Throwable $e) {
            self::outall(' * ' . addcslashes($e->getMessage(), "\0..\37\177"));
        }
    }
    /**
     * The push half of a cycle, over every group this node masters.
     *
     * @param array $StorageNodes The master records of this machine.
     *
     * @return void
     */
    private function _pushCycle(array $StorageNodes)
    {
        $this->binNeeds = $this->freedCopies = [];
        // A node checks this master's certificate against the master
        // record's tlsPin when it pulls over HTTPS (ADR 0046, step 2).
        $this->pinOwnMasters($StorageNodes);
        // The Storage Sync overview shows when the last cycle of each
        // master node started and ended (schema 533). The end is written
        // in a finally, so a pass that throws still records it.
        $this->_stampCycle($StorageNodes, 'ngmSyncCycleStart');
        try {
            // One pass per descriptor, in order. The finally resets the
            // current descriptor so the next read is service-level again.
            // The first pass's exception is logged here so it does not
            // end the cycle for the pass after it.
            foreach ($this->descriptors() as $desc) {
                if (!$this->kindOn($desc)) {
                    self::outall(
                        sprintf(
                            ' * %s',
                            $desc['msg']['kindOff']
                        )
                    );
                    continue;
                }
                $this->_current = $desc;
                $this->transferLogPath = empty($desc['transferLog']) ?
                    '' :
                    dirname(static::$log) . DS . $desc['transferLog'];
                try {
                    foreach ($StorageNodes as $StorageNode) {
                        $this->_replicateGroup($StorageNode);
                    }
                } catch (\Throwable $e) {
                    // A failed pass must not starve the next one, and a
                    // TypeError is an Error, not an Exception.
                    self::outall(
                        sprintf(
                            ' * %s',
                            $e->getMessage()
                        )
                    );
                } finally {
                    $this->_current = null;
                    $this->transferLogPath = '';
                }
            }
        } finally {
            // The hash rows a storage node held back through the pass go
            // to the main server with the end of the cycle (#2988, ADR
            // 0062). Nothing to send on the main server.
            try {
                FileHashCache::flush();
            } catch (\Throwable $e) {
                self::outall(' * ' . addcslashes($e->getMessage(), "\0..\37\177"));
            }
            $this->_stampCycle($StorageNodes, 'ngmSyncCycleEnd');
        }
    }
    /**
     * Is a pass turned on?
     *
     * A kind switch (enabledSetting) turns one pass off and leaves the item
     * flags alone. A missing row (null) is on, so an install that has no row
     * yet keeps copying. getSetting() re-reads on the daemon's settings TTL,
     * like the service switch.
     *
     * @param array $desc The descriptor of the pass.
     *
     * @return bool
     */
    protected function kindOn(array $desc): bool
    {
        if (empty($desc['enabledSetting'])) {
            return true;
        }
        $on = self::getSetting($desc['enabledSetting']);
        return null === $on || (int)$on > 0;
    }
    /**
     * Writes the start or the end of a cycle on the nodes this daemon masters.
     *
     * One targeted UPDATE. The two columns are not in
     * StorageNode::$databaseFields, so the storagenode REST body does not
     * carry them. A write that fails is logged and never ends the cycle.
     *
     * @param array  $StorageNodes The master nodes of this server.
     * @param string $column       ngmSyncCycleStart or ngmSyncCycleEnd.
     *
     * @return void
     */
    private function _stampCycle(array $StorageNodes, $column)
    {
        $ids = [];
        foreach ($StorageNodes as $StorageNode) {
            $ids[] = (int)$StorageNode->id;
        }
        if (!$ids) {
            return;
        }
        try {
            // A storage node writes nothing (#2988, ADR 0062): the main
            // server stamps its own clock, for the nodes the key is bound to.
            if (!NodeWrites::route(['op' => 'syncCycle', 'column' => (string)$column, 'nodeIDs' => $ids])) {
                return;
            }
            self::$DB->link()->prepare(
                'UPDATE `nfsGroupMembers` SET `' . $column . '` = NOW()'
                . ' WHERE `ngmID` IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')'
            )->execute($ids);
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s',
                    sprintf(
                        _('Could not record the cycle time: %s'),
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                )
            );
        }
    }
    /**
     * Whether a copy of one item deletes a file that exists only on a target.
     *
     * Images and snapins always do. An item with a deleteField (the sync
     * paths, #2322) does only when that field is set, so a node's own file
     * stays in place and a same-named file is still replaced.
     *
     * @param object $Obj The item.
     *
     * @return bool
     */
    private function _deleteTargetOnlyFiles($Obj)
    {
        $field = $this->_d('deleteField');
        if (null === $field) {
            return true;
        }
        return (bool)(int)$Obj->get($field);
    }
    /**
     * Replicates everything one storage group owns.
     *
     * @param object $StorageNode The node we are master of.
     *
     * @return void
     */
    private function _replicateGroup($StorageNode)
    {
        self::wlog(
            sprintf(
                ' * %s',
                _('I am the group manager')
            ),
            FOG_LOG_DIR . DS . 'groupmanager.log'
        );
        $myStorageGroupID = $StorageNode->storagegroupID;
        $myStorageNodeID = $StorageNode->id;
        // getItem(), not indiv(): a miss answers with null here rather than
        // exiting the daemon child outright. Refs #907.
        $StorageGroup = Route::getItem(
            'storagegroup',
            $myStorageGroupID
        );
        if (!$StorageGroup) {
            self::outall(
                sprintf(
                    ' * %s: %d',
                    _('Skipping, no such storage group'),
                    $myStorageGroupID
                )
            );
            return;
        }
        self::outall(
            sprintf(
                ' * %s.',
                $this->_d('msg', 'starting')
            )
        );
        self::outall(
            sprintf(
                ' * %s: %d. %s: %s',
                _('We are group ID'),
                $StorageGroup->id,
                _('We are group name'),
                $StorageGroup->name
            )
        );
        self::outall(
            sprintf(
                ' * %s: %d. %s: %s',
                _('We are node ID'),
                $StorageNode->id,
                _('We are node name'),
                $StorageNode->name
            )
        );
        $itemIDs = $this->_itemsToReplicate($myStorageGroupID);
        // A replicator with nodesInEveryGroup (the sync paths, #2322) copies
        // every enabled item to this group's nodes, whether or not the group
        // is associated with it: a group that does not opt in keeps its own
        // files and still spreads them to its nodes. Only the group-to-group
        // pass below is opt-in.
        $everyGroup = (bool)$this->_d('nodesInEveryGroup');
        $nodeItemIDs = $everyGroup ? $this->_enabledItemIDs() : [];
        $disabledCopies = $this->_d('model') === 'Snapin'
            ? RemoteSnapinPick::disabledCopiesInGroup((int)$myStorageGroupID) : [];
        if (!$itemIDs && !$nodeItemIDs && !$disabledCopies) {
            return;
        }
        $Items = $itemIDs ? Route::getList(
            $this->_d('route'),
            ['id' => $itemIDs]
        ) : [];
        // The static method of the model that answers "is this group the
        // one the item is copied from?". An image names isReplicationSource
        // (the group that holds the newest copy, else the primary group,
        // #2961). Everything else keeps the primary group.
        $sourceMethod = ($this->_current ?: $this->descriptor())['isSource'] ?? 'getPrimaryGroup';
        foreach ($Items as $Item) {
            $this->beforeItem();
            $model = $this->_modelClass();
            if (!$model::{$sourceMethod}($myStorageGroupID, $Item->id)) {
                self::outall(
                    sprintf(
                        ' | %s: %s',
                        $this->_d('msg', 'notSyncing'),
                        $Item->name
                    )
                );
                // When the group that holds the newest copy is not the
                // primary group, say which one it is. Otherwise the line is
                // the one the log always had.
                $sourceGroupID = 'getPrimaryGroup' === $sourceMethod
                    ? 0
                    : $model::replicationSourceGroupID((int)$Item->id);
                if ($sourceGroupID > 0
                    && !$model::getPrimaryGroup($sourceGroupID, $Item->id)
                ) {
                    $SourceGroup = Route::getItem('storagegroup', $sourceGroupID);
                    self::outall(
                        sprintf(
                            ' | %s.',
                            sprintf(
                                _('Group %s holds the newest copy'),
                                addcslashes(
                                    (string)($SourceGroup ? $SourceGroup->name : $sourceGroupID),
                                    "\0..\37\177"
                                )
                            )
                        )
                    );
                } else {
                    self::outall(
                        sprintf(
                            ' | %s.',
                            _('This is not the primary group')
                        )
                    );
                }
                // A group pass that began while this group was the source
                // keeps copying old files over the new capture. Stop it now,
                // not at its end (#2961).
                if ('getPrimaryGroup' !== $sourceMethod) {
                    $this->stopTransfers(
                        'group',
                        $this->_d('model') . ':' . $Item->name
                    );
                }
                continue;
            }
            $Obj = $this->_newItem($Item->id);
            $this->replicateItems(
                $myStorageGroupID,
                $myStorageNodeID,
                $Obj,
                true,
                $this->_deleteTargetOnlyFiles($Obj)
            );
        }
        $this->_banner(_('Nodes'));
        if (!$everyGroup) {
            $nodeItemIDs = array_map(
                function ($Item) {
                    return $Item->id;
                },
                $Items
            );
        }
        foreach (array_merge($nodeItemIDs, $disabledCopies) as $itemID) {
            $this->beforeItem();
            $Obj = $this->_newItem($itemID);
            $this->replicateItems(
                $myStorageGroupID,
                $myStorageNodeID,
                $Obj,
                false,
                $this->_deleteTargetOnlyFiles($Obj),
                // A node that pulls the image over HTTPS gets no FTP push
                // (ADR 0046, step 2).
                $this->pullingNodeIDs($myStorageGroupID, $Obj)
            );
        }
    }
    /**
     * Runs between two items of a pass, before the next one is loaded. What
     * runs here can take hours, and the copy must use the settings of now.
     *
     * @return void
     */
    protected function beforeItem()
    {
    }
    /**
     * Replicates one item of the service's own kind (descriptor()) to chosen
     * nodes, outside its turn (#3848). It can run between two items of a pass
     * of another kind, so it puts the state of that pass back.
     *
     * @param int   $itemID  The item.
     * @param int   $groupID The group of the source node.
     * @param int   $nodeID  The source node, a master of this machine.
     * @param bool  $master  True to copy to the masters of other groups.
     * @param array $only    The last argument of replicateItems().
     *
     * @return void
     */
    protected function replicateChosen(int $itemID, int $groupID, int $nodeID, bool $master, array $only)
    {
        $pass = [$this->_current, $this->transferLogPath];
        $this->_current = null;
        $this->transferLogPath = '';
        try {
            $Obj = $this->_newItem($itemID);
            $this->replicateItems(
                $groupID,
                $nodeID,
                $Obj,
                $master,
                $this->_deleteTargetOnlyFiles($Obj),
                [],
                $only
            );
        } finally {
            list($this->_current, $this->transferLogPath) = $pass;
        }
    }
    /**
     * The ids of every enabled item that is set to replicate.
     *
     * Not narrowed to a group: see nodesInEveryGroup.
     *
     * An image that waits for data after a change of its imaging engine is
     * left out (#3690): a file in its folder is not of its engine.
     *
     * @return array
     */
    private function _enabledItemIDs()
    {
        $filter = [
            'isEnabled' => [1],
            'toReplicate' => [1]
        ];
        if ('Image' === $this->_d('model')) {
            $filter['dataState'] = [ImagingEngine::DATA_READY];
        }
        $ids = (array)Route::getIds($this->_d('route'), $filter);
        // An item the pass never copies (skipItem), such as a built-in sync
        // item: its row stays for the group association it holds.
        $skip = ($this->_current ?: $this->descriptor())['skipItem'] ?? null;
        if (null === $skip) {
            return $ids;
        }
        return array_values(
            array_filter(
                $ids,
                function ($id) use ($skip) {
                    return !$skip((int)$id);
                }
            )
        );
    }
    /**
     * Announces which half of the replication is starting.
     *
     * @param string $target _('Group') or _('Nodes'), already translated.
     *
     * @return void
     */
    private function _banner($target)
    {
        self::outall(
            sprintf(
                ' * %s %s -> %s %s.',
                _('Attempting to perform'),
                _('Group'),
                $target,
                $this->_d('msg', 'kind')
            )
        );
    }
    /**
     * Resolves the item ids this group should replicate.
     *
     * @param int $myStorageGroupID The group.
     *
     * @return array Empty when there is nothing to do, which is not an error.
     */
    private function _itemsToReplicate($myStorageGroupID)
    {
        $this->_banner(_('Group'));
        $itemIDs = $this->_enabledItemIDs();
        if (count($itemIDs ?: []) < 1) {
            // Short-circuit before the association count. Asking for
            // `IN ()` is not a thing: an empty array filter falls through
            // to `field = ''` in the manager, which happens to answer zero
            // for an integer column and so gave the right result for the
            // wrong reason.
            self::outall(
                sprintf(
                    ' | %s.',
                    $this->_d('msg', 'none')
                )
            );
            return [];
        }
        $assocCount = Route::getCount(
            $this->_d('assocRoute'),
            [
                'storagegroupID' => $myStorageGroupID,
                $this->_d('assocField') => $itemIDs
            ]
        );
        if ($assocCount < 1) {
            if ($this->_d('nodesInEveryGroup')) {
                // Not associating is a valid opt-out here, and the node
                // pass still runs, so do not tell the admin to associate.
                // Only the sync paths set nodesInEveryGroup, so the whole
                // phrase comes from the descriptor.
                self::outall(
                    sprintf(
                        ' | %s',
                        $this->_d('msg', 'notAssociated')
                    )
                );
                return [];
            }
            self::outall(
                sprintf(
                    ' | %s.',
                    _('There is nothing to replicate')
                )
            );
            self::outall(
                sprintf(
                    ' | %s %s.',
                    _('Please physically associate'),
                    $this->_d('msg', 'associate')
                )
            );
            return [];
        }
        return Route::getIds(
            $this->_d('assocRoute'),
            [
                'storagegroupID' => $myStorageGroupID,
                $this->_d('assocField') => $itemIDs
            ],
            $this->_d('assocField')
        );
    }
    /**
     * Runs the service.
     *
     * @return void
     */
    public function serviceRun()
    {
        self::wlog(
            sprintf(
                ' * %s.',
                _('Checking if I am the group manager')
            ),
            FOG_LOG_DIR . DS . 'groupmanager.log'
        );
        $this->_commonOutput();
        parent::serviceRun();
    }
}
