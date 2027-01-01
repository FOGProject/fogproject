<?php
/**
 * Storage Group object
 *
 * PHP version 7.4+
 *
 * @category StorageGroup
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLV3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Db\PDODB;
use FOG\Exception\DeployRefused;
use FOG\Exception\ServerFault;
use FOG\Managers\StorageNodeManager;
use FOG\Net\NetworkScopes;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\DeployPolicy;
use FOG\Util\FosScriptStore;
use FOG\Util\StoragePaths;
use FOG\Util\StoreClash;
use FOG\Util\WimEdition;

/**
 * Storage Group object
 *
 * @category StorageGroup
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLV3
 * @link     https://fogproject.org
 */
class StorageGroup extends FOGController
{
    /**
     * The table for the group info.
     *
     * @var string
     */
    protected $databaseTable = 'nfsGroups';
    /**
     * The database fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ngID',
        'name' => 'ngName',
        'description' => 'ngDesc',
        'trustedcidrs' => 'ngTrustedCIDRs'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'allnodes',
        'enablednodes',
        'usedtasks',
        'images',
        'snapins'
    ];

    protected $sqlQueryStr = "SELECT `%s`,SUM(`nfsGroupMembers`.`ngmMaxClients`)
        AS `totalclients`
        FROM `%s`
        LEFT OUTER JOIN `nfsGroupMembers`
        ON `nfsGroups`.`ngID` = `nfsGroupMembers`.`ngmGroupID`
        AND `nfsGroupMembers`.`ngmIsEnabled` = '1'
        %s
        GROUP BY `nfsGroups`.`ngName`
        %s
        %s";
    /**
     * No GROUP BY, and COUNT(DISTINCT), unlike the row query above.
     *
     * The row query needs the GROUP BY so SUM(ngmMaxClients) totals per group.
     * Carrying it into the COUNT queries made them return one row PER GROUP,
     * each holding that group's own member count -- and
     * FOGManagerController::complex() reads $resFilterLength[0][0], the first
     * row. So a server with three storage groups reported recordsTotal=1
     * (the first group's member count), and DataTables' Scroller sizes its
     * virtual scroll extent as recordsDisplay * rowHeight: the grid rendered
     * every row but collapsed to a single row's height, with the rest reachable
     * only by scrolling inside it. Reported on the forum, topic 18217.
     *
     * DISTINCT because the LEFT JOIN multiplies a group by its member count,
     * so a plain COUNT would over-report a group holding several nodes. Counted
     * on the primary key rather than ngName only because the template's first
     * placeholder is the primary key; nfsGroups.ngName carries a UNIQUE index,
     * so the two agree with the row query's GROUP BY either way.
     *
     * The JOIN stays: %s below is the caller's WHERE, which may reference
     * nfsGroupMembers columns when searching.
     */
    protected $sqlFilterStr = "SELECT COUNT(DISTINCT `%s`)
        FROM `%s`
        LEFT OUTER JOIN `nfsGroupMembers`
        ON `nfsGroups`.`ngID` = `nfsGroupMembers`.`ngmGroupID`
        AND `nfsGroupMembers`.`ngmIsEnabled` = '1'
        %s";
    protected $sqlTotalStr = "SELECT COUNT(DISTINCT `%s`)
        FROM `%s`
        LEFT OUTER JOIN `nfsGroupMembers`
        ON `nfsGroups`.`ngID` = `nfsGroupMembers`.`ngmGroupID`
        AND `nfsGroupMembers`.`ngmIsEnabled` = '1'";
    /**
     * Load used tasks
     *
     * @return void
     */
    protected function loadUsedtasks()
    {
        $this->set('usedtasks', TaskType::slotIDs());
    }
    /**
     * Loads all the images in the group.
     *
     * @return void
     */
    protected function loadImages()
    {
        $find = ['storagegroupID' => $this->get('id')];
        $imageIDs = Route::getIds(
            'imageassociation',
            $find,
            'imageID'
        );
        $this->set('images', (array)$imageIDs);
    }
    /**
     * Loads all the snapins in the group.
     *
     * @return void
     */
    protected function loadSnapins()
    {
        $find = ['storagegroupID' => $this->get('id')];
        $snapinIDs = Route::getIds(
            'snapingroupassociation',
            $find,
            'snapinID'
        );
        $this->set('snapins', (array)$snapinIDs);
    }
    /**
     * Loads all the nodes in the group
     *
     * @return void
     */
    protected function loadAllnodes()
    {
        $find = ['storagegroupID' => $this->get('id')];
        $allnodes = Route::getIds(
            'storagenode',
            $find
        );
        $this->set('allnodes', (array)$allnodes);
    }
    /**
     * Loads the enabled nodes in the group
     *
     * @return void
     */
    protected function loadEnablednodes()
    {
        $find = [
            'storagegroupID' => $this->get('id'),
            'id' => $this->get('allnodes'),
            'isEnabled' => 1
        ];
        $nodeids = [];
        $testurls = [];
        $StorageNodes = Route::getList(
            'storagenode',
            $find
        );
        foreach ($StorageNodes as &$StorageNode) {
            if ($StorageNode->maxClients < 1) {
                continue;
            }
            $nodeids[] = $StorageNode->id;
            unset($node);
        }
        $this->set('enablednodes', $nodeids);
    }
    /**
     * Returns total available slots
     *
     * @return int
     */
    public function getTotalAvailableSlots()
    {
        $tot = (
            $this->getTotalSupportedClients()
            - $this->getUsedSlots()
            - $this->getQueuedSlots()
        );
        if ($tot < 1) {
            return 0;
        }
        return $tot;
    }
    /**
     * Returns total used / in tasking slots
     *
     * @return int
     */
    public function getUsedSlots()
    {
        return $this->_slotCount(self::getProgressState());
    }
    /**
     * Returns total queued slots
     *
     * @return int
     */
    public function getQueuedSlots()
    {
        return $this->_slotCount(self::getQueuedStates());
    }
    /**
     * Counts the tasks on the enabled nodes, of every site (#3414).
     *
     * @param int|array $states The task state id(s).
     *
     * @return int
     */
    private function _slotCount($states)
    {
        $count = 0;
        foreach ((array)$this->get('enablednodes') as $nodeID) {
            // Node 0 would mean any node.
            if ((int)$nodeID > 0) {
                $count += count(StorageNode::slotTasks($states, (array)$this->get('usedtasks'), (int)$nodeID));
            }
        }
        return $count;
    }
    /**
     * Returns total supported clients
     *
     * @return int
     */
    public function getTotalSupportedClients()
    {
        $find = ['id' => $this->get('enablednodes')];
        $maxClients = Route::getIds(
            'storagenode',
            $find,
            'maxClients'
        );
        return array_sum($maxClients);
    }
    /**
     * Picks a node without consulting the availability probe.
     *
     * The probe is a TCP connect to the node's ssh or web port. Neither says
     * anything about whether the image share works, so it is useful for
     * choosing BETWEEN nodes and must not be what decides an admin may not
     * create a task at all. 1.5 fell back to min($nodes) here for exactly
     * that reason; 1.6 threw instead, which turned an unprobeable node -- a
     * NAS with ssh switched off is the common one -- into "No master nodes
     * available" and no capture task (forums 18217).
     *
     * Unlike 1.5 this is not silent. A node picked here is a node FOG could
     * not reach on either port, so the task may well fail later; saying so
     * once, with the group and node named, is the difference between a
     * puzzling failure and an obvious one.
     *
     * @param array  $ids    candidate node ids
     * @param string $reason what the probe failed to find
     *
     * @return int|null the chosen node id
     */
    private function _fallbackNode($ids, $reason)
    {
        $ids = array_values(array_filter(array_map('intval', (array)$ids)));
        if (count($ids) < 1) {
            return null;
        }
        // A node that does not load is chosen only when no other does (#4571).
        $usable = array_filter(
            $ids,
            function ($id) {
                return StorageNode::usable($id);
            }
        );
        if (count($usable) < 1) {
            // The caller refuses it. _refusal() logs why.
            return min($ids);
        }
        $chosen = min($usable);
        // error_log, not self::error(). The latter writes only when its
        // logging setting is switched on, and returns without printing
        // anything at all on an ajax request -- which is how tasking runs.
        // A warning nobody sees is the silence this exists to end, so it goes
        // to the web server's log unconditionally.
        error_log(
            sprintf(
                'FOG storage node availability: %s. Group %s (id %d); '
                . 'node id %d chosen anyway. The probe is a reachability '
                . 'test, not a test of the image share, so tasking '
                . 'continues -- if the task fails, check that this node is '
                . 'reachable.',
                $reason,
                $this->get('name'),
                (int)$this->get('id'),
                $chosen
            )
        );

        return $chosen;
    }
    /**
     * The refusal for a node pick that ended without a usable node (#4571).
     *
     * The text can reach a computer that boots, and a user who may not see the
     * node. So the name of the node and its problem go to the fault log only.
     *
     * @param mixed  $node    The node that was picked, if any.
     * @param string $default The text when no node is to blame.
     *
     * @return \Exception
     */
    private static function _refusal($node, $default)
    {
        $why = $node instanceof StorageNode ? $node->unusableReason() : null;
        if (null === $why) {
            return new \Exception($default);
        }
        self::noteUnusableNode((int)$node->get('id'), $why);
        return new \Exception(
            _('The storage node of this task cannot be used. An administrator finds the reason in the error log of the FOG server.')
        );
    }
    /**
     * The node ids a deploy can choose from: the enabled nodes, or every
     * node when none is enabled.
     *
     * The master pick, the optimal pick and the deploy policy (#2429) all
     * start from this set, so they read it from one place.
     *
     * @return array
     */
    public function deployNodeIDs()
    {
        $enabled = (array)$this->get('enablednodes');
        return count($enabled) > 0 ? $enabled : (array)$this->get('allnodes');
    }
    /**
     * getMasterStorageNode() for a task that is being made: its refusal is a
     * DeployRefused, so the API answers 400 (#4704).
     *
     * The pick itself keeps the plain exception: the boot and check-in paths
     * catch DeployRefused for the deploy policy only. A server fault passes
     * through: it is not a plain exception, or its text is a database error.
     *
     * @param StorageGroup $group The group.
     *
     * @throws DeployRefused When the group has no node to use.
     *
     * @return StorageNode
     */
    public static function masterNodeForTask($group)
    {
        try {
            return $group->getMasterStorageNode();
        } catch (\Exception $e) {
            // class-name consumer: compared with a built-in class.
            if ('Exception' !== get_class($e)
                || false !== strpos($e->getMessage(), 'SQLSTATE')
            ) {
                throw $e;
            }
            throw new DeployRefused($e->getMessage(), (int)$e->getCode(), $e);
        }
    }
    /**
     * Get's the groups master storage node
     *
     * @return object
     */
    public function getMasterStorageNode()
    {
        $nodeIDs = $this->deployNodeIDs();
        $masternode = null;
        Route::listem(
            'storagenode',
            [
                'id' => $nodeIDs,
                'isEnabled' => 1,
                'isMaster' => 1
            ],
            // Every node of the group, not the page that the request asks for.
            true
        );
        $StorageNodes = json_decode(
            Route::getData()
        );
        // $StorageNodes stays the paginated envelope on purpose: it is handed
        // to MASTER_STORAGE_NODE below by reference, so its shape is surface a
        // third-party plugin may already read. Only the per-row fetch moves --
        // storageNodeItem() answers null for a node that is gone or does not
        // load, so the next one gets its turn. Refs ADR 0011, #4571.
        $masterIds = [];
        foreach ($StorageNodes->data as $StorageNode) {
            $masterIds[] = (int)$StorageNode->id;
            $StorageNode = self::storageNodeItem($StorageNode->id);
            if (!$StorageNode || !$StorageNode->online) {
                continue;
            }
            if ($masternode == null) {
                $masternode = $StorageNode;
                break;
            }
            unset($StorageNode);
        }
        $masterId = empty($masternode) ? null : (int)$masternode->id;
        if ($masterId === null) {
            // Enabled masters first: an unreachable master is still the node
            // this group is configured to capture to, so preferring it over
            // an arbitrary member keeps the degraded answer the same shape as
            // the healthy one.
            $masterId = $this->_fallbackNode(
                count($masterIds) > 0 ? $masterIds : $nodeIDs,
                count($masterIds) > 0
                    ? _('no enabled master node answered the probe')
                    : _('the group has no enabled master node')
            );
        }
        $StorageNode = empty($masterId) ? null : new StorageNode($masterId);
        self::$HookManager->processEvent(
            'MASTER_STORAGE_NODE',
            [
                'StorageGroup' => &$this,
                'StorageNodes' => &$StorageNodes,
                'StorageNode' => &$StorageNode
            ]
        );
        if (empty($StorageNode) || !$StorageNode->isValid()) {
            throw self::_refusal($StorageNode, _('No master nodes available'));
        }
        return $StorageNode;
    }
    /**
     * Get's the optimal storage node
     *
     * @param int|null $imageID The image a deploy will read from. Under the
     *                          deploy policy Require Verified (#2429) only a
     *                          node with a verified copy of it is a
     *                          candidate. A node whose storage pool cannot
     *                          serve it is no candidate while another node
     *                          can (#4172). Null picks as before, for a caller
     *                          that is not a deploy.
     *
     * @throws DeployRefused Under Require Verified, when no node of the group
     *                       has a verified copy. There is no fallback node
     *                       then: it would hand out an unverified one.
     *
     * @return object
     */
    public function getOptimalStorageNode($imageID = null, ?array $sourceNodes = null)
    {
        $candidates = $this->deployNodeIDs();
        if (null !== $sourceNodes) {
            $candidates = array_values(array_intersect($candidates, $sourceNodes));
            if (!$candidates) {
                throw new DeployRefused(_('No eligible storage node has the archived generation'));
            }
        }
        if (null !== $imageID) {
            $candidates = DeployPolicy::filterCandidates(
                (int)$imageID,
                (array)$candidates
            );
            if (DeployPolicy::isRequired() && count($candidates) < 1) {
                throw new DeployRefused(
                    DeployPolicy::noVerifiedCopyMessage(
                        (int)$imageID,
                        (string)$this->get('name')
                    )
                );
            }
            // A node whose storage pool is off or not mounted is no choice
            // while another one can serve (#4172). When none can, the pick
            // stays, and the check of the node refuses with the reason.
            if (count($candidates) > 1) {
                $candidates = StoragePaths::servableNodes((int)$imageID, $candidates) ?: $candidates;
            }
        }
        $winner = null;
        $winnerLoad = null;
        Route::listem(
            'storagenode',
            ['id' => $candidates],
            // Every candidate, as in getMasterStorageNode().
            true
        );
        $StorageNodes = json_decode(
            Route::getData()
        );
        // Envelope kept, per the note in getMasterStorageNode(): this one is
        // handed to OPTIMAL_STORAGE_NODE by reference.
        foreach ($StorageNodes->data as &$StorageNode) {
            $StorageNode = self::storageNodeItem($StorageNode->id);
            if (!$StorageNode || !$StorageNode->online) {
                continue;
            }
            if (!$StorageNode->isEnabled) {
                continue;
            }
            if ($StorageNode->maxClients < 1) {
                continue;
            }
            // The load comes from the model, not the serialized row. The
            // 1.6 storagenode serializer carries no `clientload` field, so
            // reading it off the row compared null with null, nothing ever
            // beat the first node, and every unicast deploy in the group
            // queued on that one node while the others sat idle (forums
            // 18310). 1.5's serializer carried the field; 1.6's never did.
            $load = (new StorageNode($StorageNode->id))->getClientLoad();
            if ($winner == null || $load < $winnerLoad) {
                $winner = $StorageNode;
                $winnerLoad = $load;
            }
            unset($StorageNode);
        }
        unset($StorageNode);
        $winnerId = empty($winner) ? null : (int)$winner->id;
        if ($winnerId === null) {
            // $candidates, not the group's list: under Require Verified the
            // fallback must stay inside the verified nodes.
            $winnerId = $this->_fallbackNode(
                $candidates,
                _('no node in the group answered the probe')
            );
        }
        $StorageNode = empty($winnerId) ? null : new StorageNode($winnerId);
        self::$HookManager->processEvent(
            'OPTIMAL_STORAGE_NODE',
            [
                'StorageGroup' => &$this,
                'StorageNodes' => &$StorageNodes,
                'StorageNode' => &$StorageNode
            ]
        );
        if (empty($StorageNode) || !$StorageNode->isValid()) {
            throw self::_refusal($StorageNode, _('No nodes available'));
        }
        if (null === $imageID && null === $sourceNodes) {
            $StorageNode->isGroupPick = true;
        }
        return $StorageNode;
    }
    /**
     * The node a listener gave for a deploy. When a pick without the image chose
     * it, and it cannot serve the image, it is picked again in its group (#4172).
     * A node that the listener set itself stays.
     *
     * @param StorageNode $node    The node.
     * @param int         $imageID The image.
     *
     * @throws DeployRefused as getOptimalStorageNode()
     *
     * @return StorageNode
     */
    public static function repick($node, int $imageID)
    {
        if (!$node->isGroupPick || StoragePaths::servableNodes($imageID, [(int)$node->get('id')])) {
            return $node;
        }
        return $node->getStorageGroup()->getOptimalStorageNode($imageID);
    }
    /**
     * A site node of a network scope, when this group can use it.
     *
     * The node is eligible when its id is in this group's enablednodes, which
     * already drops a disabled node and one with Max Clients 0, and the node
     * item reports online (the probe getOptimalStorageNode() reads). There is
     * no capacity check: the boot path decides what a full node means.
     *
     * @param int $nodeID the storage node id, one of the scope's site nodes
     *
     * @return StorageNode|null the node, null when it is not eligible
     */
    public function preferredNode(int $nodeID): ?StorageNode
    {
        if ($nodeID < 1) {
            return null;
        }
        $item = self::storageNodeItem($nodeID);
        $online = $item && !empty($item->online);
        // nodeEligible() is the whole rule (id, membership, online); this
        // method only reads its inputs.
        return NetworkScopes::nodeEligible(
            $nodeID,
            (array)$this->get('enablednodes'),
            (bool)$online
        ) ? new StorageNode($nodeID) : null;
    }

    /**
     * Whether a node is in this group's enablednodes.
     *
     * Ids compare as ints, since the list can hold text.
     *
     * @param int $nodeID the storage node id
     *
     * @return bool
     */
    public function hasEnabledNode(int $nodeID): bool
    {
        return in_array(
            $nodeID,
            array_map('intval', (array)$this->get('enablednodes')),
            true
        );
    }
    /**
     * Picks another node in this group when the given node is over capacity.
     *
     * Called at PXE boot, because that is where the client learns its node:
     * the boot menu writes it into the kernel argument `storage=`, and FOS
     * mounts that path without asking again. A node change made later, at
     * check-in, reaches the task record but never the client (forums 18310).
     *
     * A node is over capacity when it holds more active tasks -- queued,
     * checked in, or running -- than its maxClients. The count includes the
     * host asking, because its task is already assigned to that node. Each
     * host that moves away lowers the count, so a lab booting at once spreads
     * out until the node is back at its limit, and the rest stay.
     *
     * A node is a candidate when it is enabled, online, has not recently
     * failed this host, and has a free slot. The one with the most free
     * slots wins.
     *
     * When no node qualifies, the host stays and waits in the queue. That
     * used to leave no trace of why, so one report could not tell a full
     * group from an unreachable node (forums 18310). It now writes one line
     * to the web server's error log, naming each node passed over and why.
     *
     * Under the deploy policy Require Verified (#2429) a node without a
     * verified copy of the image is not a candidate, so no verified node to
     * move to means no overflow. A node whose storage pool cannot serve the
     * image is not a candidate either (#4172).
     *
     * @param StorageNode $StorageNode the node the host would use
     * @param int         $hostID      the host asking
     * @param int|null    $imageID     the image the host deploys, null for none
     *
     * @return StorageNode|null the node to use instead, or null to keep it
     */
    public function getOverflowNode($StorageNode, $hostID, $imageID = null)
    {
        $states = array_merge(
            self::getQueuedStates(),
            [self::getProgressState()]
        );
        $active = function ($Node) use ($states) {
            return Route::getCount(
                'task',
                [
                    'stateID' => $states,
                    'storagenodeID' => $Node->get('id'),
                    'typeID' => $Node->get('usedtasks')
                ]
            );
        };
        $busy = $active($StorageNode);
        if ($busy <= $StorageNode->get('maxClients')) {
            return null;
        }
        $current = (int)$StorageNode->get('id');
        $best = null;
        $bestOpen = 0;
        // Why each node was passed over. Logged only when none qualifies.
        $skipped = [];
        // loadEnablednodes() already drops a disabled node and one with Max
        // Clients 0, so the loop below never sees them. Name them here, or
        // the log would hide exactly the setting most likely to be wrong.
        $enabled = array_map('intval', (array)$this->get('enablednodes'));
        foreach ((array)$this->get('allnodes') as $nodeID) {
            if ((int)$nodeID !== $current
                && !in_array((int)$nodeID, $enabled, true)
            ) {
                $skipped[] = sprintf(
                    'node id %d is disabled or has Max Clients 0',
                    (int)$nodeID
                );
            }
        }
        // A node with no verified copy never takes the host (#2429). Off and
        // Warn leave the list as it is and run no query.
        $verified = null === $imageID
            ? $enabled
            : DeployPolicy::filterCandidates((int)$imageID, $enabled);
        $servable = null === $imageID ? $enabled : null;
        foreach ($enabled as $nodeID) {
            if ((int)$nodeID === $current) {
                continue;
            }
            if (!in_array((int)$nodeID, array_map('intval', $verified), true)) {
                $skipped[] = sprintf(
                    'node id %d has no verified copy of the image',
                    (int)$nodeID
                );
                continue;
            }
            $Node = new StorageNode($nodeID);
            if (!$Node->isValid()
                || !$Node->get('isEnabled')
                || $Node->get('maxClients') < 1
            ) {
                $skipped[] = sprintf(
                    'node id %d is disabled or has Max Clients 0',
                    (int)$nodeID
                );
                continue;
            }
            $nodeBusy = $active($Node);
            $open = $Node->get('maxClients') - $nodeBusy;
            if ($open <= $bestOpen) {
                // With no winner yet $bestOpen is 0, so this node is full.
                $skipped[] = sprintf(
                    'node id %d is full (%d tasks, Max Clients %d)',
                    (int)$nodeID,
                    $nodeBusy,
                    $Node->get('maxClients')
                );
                continue;
            }
            // Read once, and only when a node has room (#4172).
            $servable = $servable ?? StoragePaths::servableNodes((int)$imageID, $enabled);
            if (!in_array((int)$nodeID, $servable, true)) {
                $skipped[] = sprintf(
                    'the storage pool of the image on node id %d is off or not mounted, or the image moves',
                    (int)$nodeID
                );
                continue;
            }
            // Probe last: it is a network round trip, and only a node that
            // would win is worth one.
            if (!$Node->get('online')) {
                $skipped[] = sprintf(
                    'node id %d did not answer on its SSH or web port',
                    (int)$nodeID
                );
                continue;
            }
            if ($Node->getNodeFailure($hostID)) {
                $skipped[] = sprintf(
                    'node id %d failed this host recently',
                    (int)$nodeID
                );
                continue;
            }
            $best = $Node;
            $bestOpen = $open;
        }
        if (!$best) {
            // error_log, not self::error(), for the reason _fallbackNode()
            // gives: boot.php must not depend on a logging setting.
            error_log(
                sprintf(
                    'FOG storage node overflow: node id %d has %d tasks, over '
                    . 'its Max Clients %d, so host id %d stays and waits. '
                    . 'Group %s (id %d) has no node to take it: %s.',
                    $current,
                    $busy,
                    $StorageNode->get('maxClients'),
                    (int)$hostID,
                    $this->get('name'),
                    (int)$this->get('id'),
                    $skipped ? implode('; ', $skipped) : 'no other enabled node'
                )
            );
        }
        return $best;
    }
    /**
     * The masters that the last addNode() made normal nodes: node ID => name
     * (#4582). Private, because the older API answers print each public field.
     *
     * @var string[]
     */
    private $_madeNormal = [];
    /**
     * The masters that the last addNode() made normal nodes. The page tells the
     * user.
     *
     * @return string[] node ID => name
     */
    public function getMadeNormal(): array
    {
        return $this->_madeNormal;
    }
    /**
     * Locks this group, its nodes and the given nodes until the COMMIT. A write
     * that decides from these rows runs after the write of another request, and
     * sees what that one wrote.
     *
     * @param int[] $nodeIDs nodes of any group
     *
     * @throws \PDOException
     *
     * @return array node ID => a row of StorageNode::ROLE_COLUMNS
     */
    private function _lockNodes(array $nodeIDs): array
    {
        $id = (int)$this->get('id');
        RowSnapshot::rows('SELECT `ngID` FROM `nfsGroups` WHERE `ngID` = :id FOR UPDATE', [':id' => $id]);
        return array_column(RowSnapshot::rows(
            'SELECT `ngmID`, ' . StorageNode::ROLE_COLUMNS . ' FROM `nfsGroupMembers` WHERE `ngmGroupID` = :id'
            . ' OR `ngmID` IN (' . implode(',', self::positiveIntIds($nodeIDs) ?: [0]) . ')'
            . ' ORDER BY `ngmID` FOR UPDATE',
            [':id' => $id]
        ), null, 'ngmID');
    }
    /**
     * Adds nodes to this storage group, which moves them out of their own.
     *
     * A moved node arrives as a normal member, so the group never gets a second
     * master, or a first one that nobody chose. One node alone that moves into an
     * empty group keeps its flag: there is nothing that it can replace. A node
     * that the user may not see does not move.
     *
     * getMadeNormal() then names the masters that are normal nodes now (#4582).
     *
     * @param array $addArray the nodes to add
     *
     * @throws \PDOException|ServerFault nothing is changed
     * @throws \RuntimeException code 409 when a node uses the image store of a
     *                           node of another storage group (#4177). A caller
     *                           that opens a transaction asks
     *                           StoreClash::moveRefusal() before it
     *
     * @return object
     */
    public function addNode($addArray)
    {
        $refusal = StoreClash::moveRefusal((int)$this->get('id'), (array)$addArray);
        if (null !== $refusal) {
            throw new \RuntimeException($refusal, HTTPResponseCodes::HTTP_CONFLICT);
        }
        self::$DB->retryTransaction(function () use ($addArray): void {
            // A second run after a deadlock starts again.
            $this->_madeNormal = [];
            $nodes = $this->_lockNodes((array)$addArray);
            $arriving = array_filter($nodes, function (array $node): bool {
                return (int)$node['group'] !== (int)$this->get('id');
            });
            $moved = $arriving ? StorageNode::visibleNodes(array_keys($arriving)) : [];
            if (!$moved) {
                return;
            }
            $write = ['storagegroupID' => $this->get('id')];
            if (count($nodes) > count($arriving) || count($moved) > 1) {
                $write['isMaster'] = '0';
                foreach (array_intersect_key($arriving, array_flip($moved)) as $nodeID => $node) {
                    if (1 === (int)$node['master'] && 1 === (int)$node['enabled']) {
                        $this->_madeNormal[$nodeID] = (string)$node['name'];
                    }
                }
                natcasesort($this->_madeNormal);
            }
            (new StorageNodeManager())->update(['id' => $moved], '', $write);
        });
        // It can ask each node whether it answers, so not while the rows are locked.
        $reload = function (): void {
            $this->loadAllnodes();
            $this->loadEnabledNodes();
            $this->loadUsedtasks();
        };
        if (!PDODB::afterCommit($reload)) {
            $reload();
        }
        return $this;
    }
    /**
     * Makes one node the only master of this group (#4582).
     *
     * @param string $nodeID the node as posted; '' leaves the group with no master
     *
     * @throws \InvalidArgumentException code 400 for a node that is not in this
     *                                   group, is hidden from the user, or is
     *                                   disabled; nothing is changed
     * @throws \Exception                code 409 when the user may not see a
     *                                   master that would lose the flag; nothing
     *                                   is changed
     * @throws \PDOException|ServerFault nothing is changed
     *
     * @return string[] the nodes that are not a master any more, node ID => name
     */
    public function setMasterNode(string $nodeID): array
    {
        return self::$DB->retryTransaction(function () use ($nodeID): array {
            $members = array_filter($this->_lockNodes([(int)$nodeID]), function (array $node): bool {
                return (int)$node['group'] === (int)$this->get('id');
            });
            $others = [];
            foreach ($members as $id => $node) {
                if ((string)$id !== $nodeID && 1 === (int)$node['master']) {
                    $others[$id] = $node;
                }
            }
            $manager = new StorageNodeManager();
            if ('' !== $nodeID) {
                if (!in_array($nodeID, array_map('strval', array_keys($members)), true)
                    || !StorageNode::visibleNodes([(int)$nodeID])
                ) {
                    throw new \InvalidArgumentException(
                        _('This storage node is not in this storage group. Nothing was changed.'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
                $isMaster = 1 === (int)$members[$nodeID]['master'];
                if ($isMaster && !$others) {
                    return [];
                }
                // The group would have no working master. Its older copies would
                // replace newer ones when someone enables the node later.
                if (1 !== (int)$members[$nodeID]['enabled']) {
                    throw new \InvalidArgumentException(
                        _('This storage node is disabled, so it cannot become the master node. Enable it first. Nothing was changed.'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
                if (!$isMaster) {
                    $manager->update(['id' => $nodeID], '', ['isMaster' => '1']);
                    // The same post can move the node and make it the master.
                    unset($this->_madeNormal[(int)$nodeID]);
                }
            }
            $replaced = StorageNode::replaceableMasters($others);
            if ($replaced) {
                $manager->update(['id' => array_keys($replaced)], '', ['isMaster' => '0']);
            }
            return $replaced;
        });
    }
    /**
     * Removes nodes from this storage group.
     *
     * A storage node always belongs to a group. A group may have no nodes;
     * a node may not have no group -- it carries the hostname, credentials,
     * paths and interface that a group is only a name for, and FOG has no
     * way to read or replicate one that is in no group.
     *
     * This wrote `ngmGroupID = 0` and left the node exactly there: invisible
     * in every group, still in the storage node list, and pointing at an
     * nfsGroups row that has never existed. Schema step 388 declares the
     * column ON DELETE RESTRICT, so the same write is now refused by the
     * database at 1452 -- which is correct, but surfaces to the
     * administrator as a raw SQL error with no explanation.
     *
     * So it is refused here instead, with the reason. Moving a node to
     * another group is the operation that was wanted; it is `addNode()` on
     * the destination, which rewrites ngmGroupID in one step and never
     * passes through a group-less state.
     *
     * @param array $removeArray the nodes to remove
     *
     * @throws \Exception always
     *
     * @return object
     */
    public function removeNode($removeArray)
    {
        unset($removeArray);
        throw new \Exception(
            _('A storage node must belong to a storage group. Add it to the'
            . ' group you want it in instead; that moves it, and a group'
            . ' with no nodes left is fine.')
        );
    }
    /**
     * Adds images to this object
     *
     * @param array $addArray the items to add
     *
     * @return object
     */
    public function addImage($addArray)
    {
        return $this->addRemItem(
            'images',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes images from this object
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeImage($removeArray)
    {
        return $this->addRemItem(
            'images',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Adds snapins to this object
     *
     * @param array $addArray the items to add
     *
     * @return object
     */
    public function addSnapin($addArray)
    {
        return $this->addRemItem(
            'snapins',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes snapins from this object
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeSnapin($removeArray)
    {
        return $this->addRemItem(
            'snapins',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Saves the storage group elements.
     *
     * @return object
     */
    public function save()
    {
        // A new row has no id yet. Read it before the write, because the
        // script store folders are made for a new group only.
        $isNew = (int)$this->get('id') < 1;
        // Before any write: an edition of a WIM file has no storage group
        // (#3571).
        if ($this->isDirty('images')) {
            WimEdition::assertNoStorageGroup(
                array_diff(
                    self::positiveIntIds($this->get('images')),
                    self::positiveIntIds($this->assocBaseline['images'] ?? [])
                )
            );
        }
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!parent::save()) {
            return false;
        }
        // A new group starts with empty script folders in the script store.
        // This never imports from a share and opens no SFTP connection. A
        // server with no script store (a storage node) has nothing to make,
        // and the save does not depend on it.
        if ($isNew) {
            $id = (int)$this->get('id');
            // Inside a transaction the group can still be rolled back, so
            // the folders wait for the COMMIT (#3392).
            $held = PDODB::afterTransaction(
                static function ($committed) use ($id) {
                    if ($committed) {
                        FosScriptStore::ensureGroup($id);
                    }
                }
            );
            if (!$held) {
                FosScriptStore::ensureGroup($id);
            }
        }
        // No assocSetter('StorageGroup', 'storagenode') here: it derived the
        // plural 'storagenodes', which is not in $additionalFields and has no
        // loader, so the key could never hold data and the call was dead.
        // Node membership is managed by addNode()/removeNode(), which write
        // StorageNodeManager directly and never touch that key.
        return $this
            ->assocSetter('Image', 'image')
            ->assocSetter('SnapinGroup', 'snapin')
            ->load();
    }
}
