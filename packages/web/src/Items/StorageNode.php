<?php
/**
 * Storage node handler class.
 *
 * PHP version 7.4+
 *
 * @category StorageNode
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Boot\FosTlsPin;
use FOG\Db\DatabaseManager;
use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Exception\ServerFault;
use FOG\Managers\StorageNodeManager;
use FOG\Net\ContentToken;
use FOG\Net\FOGURLRequests;
use FOG\Net\NetworkScopes;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Service\FOGService;
use FOG\Service\NodeWrites;
use FOG\Util\FOGLogPaths;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\StoreClash;

/**
 * Storage node handler class.
 *
 * @category StorageNode
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageNode extends FOGController
{
    /**
     * stdClass property of Location URL
     *
     * @var string
     */
    public $location_url = '';
    /**
     * True when StorageGroup::getOptimalStorageNode() chose this node without
     * knowing the image, for example for a location with no node of its own. Then
     * another node of the group is as good (#4172).
     *
     * @var bool
     */
    public $isGroupPick = false;
    /**
     * How long imagingBudgetMbps() keeps a link speed above 0, in seconds.
     *
     * @var int
     */
    const BUDGET_CACHE_SECONDS = 300;
    /**
     * How long imagingBudgetMbps() keeps a 0 (no answer), in seconds. Shorter,
     * so a node that comes back is read again soon, and an old node is still
     * not fetched on every pass.
     *
     * @var int
     */
    const BUDGET_MISS_CACHE_SECONDS = 60;
    /**
     * The timeout of the link speed fetch, in seconds.
     *
     * @var int
     */
    const BUDGET_FETCH_TIMEOUT = 5;
    /**
     * The fields only a user with full access may set: where the root services
     * read and write files, and the address and account they sign in with.
     *
     * @var string[]
     */
    const FULL_ACCESS_FIELDS = [
        'path',
        'ftppath',
        'snapinpath',
        'sslpath',
        'ip',
        'replicationIP',
        'webroot',
        'user',
        'pass',
        'key'
    ];
    /**
     * What lockRoles() reads of each node.
     *
     * @var string
     */
    const ROLE_COLUMNS = '`ngmMemberName` AS `name`, `ngmGroupID` AS `group`,'
        . ' `ngmIsMasterNode` AS `master`, `ngmIsEnabled` AS `enabled`';
    /**
     * Whether a save that makes this node the master takes the flag from the
     * other nodes of the group, as the node pages do. The save then does not
     * refuse a second master (#4582). Private, because the older API answers
     * print each public field.
     *
     * @var bool
     */
    private $_replacesMaster = false;
    /**
     * The masters that the last save made normal nodes, node ID => name.
     *
     * @var string[]
     */
    private $_replacedMasters = [];
    /**
     * Says that a save can take the master flag from the other nodes.
     *
     * @return void
     */
    public function replaceMaster(): void
    {
        $this->_replacesMaster = true;
    }
    /**
     * The masters that the last save made normal nodes. The page tells the user.
     *
     * @return string[] node ID => name
     */
    public function getReplacedMasters(): array
    {
        return $this->_replacedMasters;
    }
    /**
     * Tells the user which nodes are not a master any more (#4582).
     *
     * It names only the nodes that the user may see.
     *
     * @param string[] $nodes node ID => name
     *
     * @return string '' for no node
     */
    public static function replacedMastersText(array $nodes): string
    {
        if (!$nodes) {
            return '';
        }
        $names = [];
        foreach ($nodes as $id => $name) {
            if (Authorization::objectInScope('storagenode', (int)$id)) {
                $names[] = $name;
            }
        }
        return $names
            ? sprintf(
                _('No longer a master node, because a storage group can have only one: %s.'),
                implode(', ', $names)
            )
            : _('Another storage node of this storage group is no longer a master node, because a storage group can have only one.');
    }
    /**
     * The fields that say which folders the node has, and on which machine.
     *
     * @var string[]
     */
    const PLACE_FIELDS = [
        'ip',
        'isExternal',
        'path',
        'ftppath',
        'snapinpath',
        'sslpath'
    ];
    /**
     * Builds the request object imagingBudgetMbps() fetches with. Null builds
     * a new FOGURLRequests. A test sets a callable that returns a stub.
     *
     * @var callable|null
     */
    public static $urlRequestsFactory = null;
    /**
     * The clock of the budget cache. Null uses time(). A test sets a callable
     * that returns a Unix time.
     *
     * @var callable|null
     */
    public static $now = null;
    /**
     * The link speeds imagingBudgetMbps() fetched: "<node id>|<dev>" =>
     * speed (Mbit/s) and until (Unix time). Static, because the multicast
     * manager builds a new StorageNode on each check.
     *
     * @var array
     */
    private static $_budgetCache = [];
    /**
     * How long _portAnswers() keeps an answer, in seconds. Long enough that a
     * page or a pass of a service tests a port once, short enough that a
     * service, which runs for days, sees a node go down.
     *
     * @var int
     */
    const PORT_ANSWER_SECONDS = 30;
    /**
     * The answers of _portAnswers(): the time and the answer, by address and
     * port. Static, because one page builds several objects for a node.
     *
     * @var array
     */
    private static $_portAnswers = [];
    /**
     * The storage node table.
     *
     * @var string
     */
    protected $databaseTable = 'nfsGroupMembers';
    /**
     * The storage node fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ngmID',
        'name' => 'ngmMemberName',
        'description' => 'ngmMemberDescription',
        'isMaster' => 'ngmIsMasterNode',
        'storagegroupID' => 'ngmGroupID',
        'isEnabled' => 'ngmIsEnabled',
        'isGraphEnabled' => 'ngmGraphEnabled',
        'path' => 'ngmRootPath',
        'ftppath' => 'ngmFTPPath',
        'bitrate' => 'ngmMaxBitrate',
        'helloInterval' => 'ngmHelloInterval',
        'snapinpath' => 'ngmSnapinPath',
        'sslpath' => 'ngmSSLPath',
        'ip' => 'ngmHostname',
        'maxClients' => 'ngmMaxClients',
        'user' => 'ngmUser',
        'pass' => 'ngmPass',
        'key' => 'ngmKey',
        'interface' => 'ngmInterface',
        'bandwidth' => 'ngmBandwidthLimit',
        'webroot' => 'ngmWebroot',
        'graphcolor' => 'ngmGraphColor',
        'sshport' => 'ngmSshPort',
        'ftpport' => 'ngmFtpPort',
        // Mbit/s. 0 uses the link speed the node reports (#2471).
        'imagingBudget' => 'ngmImagingBudget',
        // The base64 sha256 of the node's web certificate public key, the
        // form curl --pinnedpubkey takes. Written by service/nodecert.php.
        'tlsPin' => 'ngmTlsPin',
        // 1 serves images over HTTPS from this node (ADR 0046).
        'serveHttps' => 'ngmServeHttps',
        // 1 pulls the group's verified images from its master over HTTPS
        // instead of taking the FTP push (ADR 0046, step 2).
        'pullHttps' => 'ngmPullHttps',
        // 1 accepts an image capture over HTTPS (#3028). It takes effect
        // only with serveHttps = 1 and a pin.
        'acceptUpload' => 'ngmAcceptUpload',
        // 1 marks a NAS or other storage that runs no FOG software (#3257).
        'isExternal' => 'ngmIsExternal',
        // The address of this node on a separate network for image copies, one
        // IP literal. '' uses the normal network (ADR 0076).
        'replicationIP' => 'ngmReplicationIP',
        // 1 lets the pull of this node use the normal network when no
        // connection can be made on the replication network.
        'replicationFallback' => 'ngmReplicationFallback'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'ip',
        'path',
        'ftppath',
        'user',
        'pass'
    ];
    /**
     * The fields stored sealed (#3156).
     *
     * @var array
     */
    protected $sealedFields = [
        'pass',
        'key'
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'images',
        'snapinfiles',
        'logfiles',
        'usedtasks',
        'storagegroup',
        'location_url',
        'online'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'StorageGroup' => [
            'id',
            'storagegroupID',
            'storagegroup'
        ]
    ];
    protected $sqlQueryStr = "SELECT `%s`,`ngID`,`ngName`
        FROM `%s`
        LEFT OUTER JOIN `nfsGroups`
        ON `nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID`
        %s
        %s
        %s";
    /**
     * ngID/ngName are deliberately NOT selected here, unlike the row query.
     *
     * These are pure aggregates with no GROUP BY, so selecting bare columns
     * alongside COUNT() is only legal while ONLY_FULL_GROUP_BY is off -- and it
     * is on by default in MySQL 5.7+ and 8. Where it is on, both queries error
     * outright, complex() reads a missing row 0 and the grid ends up with a
     * record count of zero: the same collapsed-to-one-row rendering the storage
     * GROUP count bug produced (see storagegroup.class.php), reached a
     * different way. Nothing consumed the two columns in any case -- only
     * [0][0], the count, is ever read.
     */
    protected $sqlFilterStr = "SELECT COUNT(`%s`)
        FROM `%s`
        LEFT OUTER JOIN `nfsGroups`
        ON `nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID`
        %s";
    protected $sqlTotalStr = "SELECT COUNT(`%s`)
        FROM `%s`
        LEFT OUTER JOIN `nfsGroups`
        ON `nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID`";
    /**
     * Whether the record is valid. A storage node reads the record through a
     * view that returns the password as '' (#2998, ADR 0063), so the password
     * is not required on a node. The main server still requires it.
     *
     * @return bool
     */
    public function isValid()
    {
        if (!NodeWrites::active()) {
            return parent::isValid();
        }
        $required = $this->databaseFieldsRequired;
        $this->databaseFieldsRequired = array_values(array_diff($required, ['pass']));
        try {
            return parent::isValid();
        } finally {
            $this->databaseFieldsRequired = $required;
        }
    }
    /**
     * A node with an empty required setting opens too. Its page is the place
     * to fill that setting in (#4571).
     *
     * @return bool
     */
    public function canOpen(): bool
    {
        return $this->wasFound();
    }
    /**
     * Whether a node can be used (#4571). Unlike isValid(), a failed read is
     * an error here and not "no".
     *
     * @param int         $id  The storage node id.
     * @param string|null $why Set to unusableReason(), null for a node that
     *                         can be used or is gone.
     *
     * @throws ServerFault When the node could not be read.
     *
     * @return bool
     */
    public static function usable($id, &$why = null): bool
    {
        $node = new self($id);
        $why = $node->unusableReason();
        if ($node->isValid()) {
            return true;
        }
        if (null === $why && count(Route::getIds('storagenode', ['id' => (int)$id])) > 0) {
            throw self::readFailed($id);
        }
        return false;
    }
    /**
     * The error for a node whose row is there and could not be read (#4571).
     *
     * A fault of the server. The error log has the node and the cause, with the
     * reference that a page and the API show. A computer that boots, and a
     * service, show no reference, so they get a plain sentence.
     *
     * @param int             $id       The storage node id.
     * @param \Throwable|null $previous What the read threw.
     *
     * @return ServerFault
     */
    public static function readFailed($id, ?\Throwable $previous = null): ServerFault
    {
        Problem::logInternal(
            $previous ?? 'the read gave no cause',
            sprintf('Storage node %d could not be read from the database', $id)
        );
        $hasReference = Route::$apiRequest
            || 1 === preg_match('#/management/index\.php$#D', (string)self::$scriptname);
        return new ServerFault(
            $hasReference
                ? Problem::genericText()
                : _('A storage node could not be read from the database. The error log of the FOG server names it.'),
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
            $previous
        );
    }
    /**
     * The required settings that are empty.
     *
     * @return string[] The field names.
     */
    public function emptySettings(): array
    {
        $empty = [];
        foreach ($this->databaseFieldsRequired as $field) {
            // A storage node never sees the password. See isValid().
            if ('pass' === $field && NodeWrites::active()) {
                continue;
            }
            if ('' === trim((string)$this->get($field))) {
                $empty[] = $field;
            }
        }
        return $empty;
    }
    /**
     * Why FOG cannot use this node (#4571): the required settings that are
     * empty, by the names the node page uses. Never a value.
     *
     * @return string|null Null when the node is valid or its row was not read.
     */
    public function unusableReason()
    {
        if (!$this->wasFound() || $this->isValid()) {
            return null;
        }
        $labels = [
            'ip' => _('Storage Node IP'),
            'path' => _('Storage Node Image Path'),
            'ftppath' => _('Storage Node FTP Path'),
            'user' => _('Node Service Account'),
            'pass' => _('Node Service Account Password')
        ];
        $empty = [];
        foreach ($this->emptySettings() as $field) {
            $empty[] = $labels[$field] ?? $field;
        }
        return sprintf(
            /* translators: %1$s is a storage node name, %2$d its ID, %3$s a
               list of setting names */
            _('Storage node %1$s (ID %2$d) cannot be used. These settings are empty or cannot be read: %3$s. Set them on the page of the node.'),
            addcslashes((string)$this->get('name'), "\0..\37\177"),
            (int)$this->get('id'),
            implode(', ', $empty)
        );
    }
    /**
     * Stores the node. The check is here, so the page, the REST routes, the
     * bulk edit and the import all pass it.
     *
     * It also keeps an existing legacy-backed default in sync with the stored
     * node paths. It locks the nodes before reading either path, as a default
     * switch does.
     *
     * A new node, and a change of a folder or of the machine, may not put a
     * folder in or above an additional storage pool of the machine (#3995). It
     * is written first and then checked, so the check reads the stored rows.
     *
     * Two storage groups may not use one image store either (#4177). That check
     * asks the nodes, so it runs before any row is locked.
     *
     * @throws \Exception as assertAssignable() and _assertOnlyMaster(); code
     *                    409 for such a folder or such a store; code 400 for
     *                    a replication address that is refused
     *
     * @return bool|object
     */
    public function save()
    {
        $this->assertAssignable();
        $this->_settleReplicationAddress();
        // A save that can add a master is checked later, under the lock.
        $adds = !$this->_replacesMaster && $this->_mayAddMaster();
        // Any other save is checked here, before the checks that ask the nodes.
        if (!$adds) {
            $this->_assertOnlyMaster();
        }
        $nodeID = (int)$this->get('id');
        $this->_assertNoStoreClash($nodeID);
        $this->_replacedMasters = [];
        $isPlaced = ($nodeID < 1 || [] !== array_filter(self::PLACE_FIELDS, [$this, 'isDirty']))
            && DatabaseManager::tableColumns('storageNodePaths');
        if (!$isPlaced && !$this->_replacesMaster && !$adds) {
            return parent::save();
        }

        // A pool update can fail after the controller marks the object clean.
        // Preserve the pending edit so the caller can retry after rollback.
        $state = [$this->data, $this->original, $this->dirty, $this->editWritten];
        $saved = null;
        try {
            if ($isPlaced) {
                StoragePaths::lookUpNames((string)$this->get('ip'));
            }
            // All or nothing: the group never keeps two masters, or none.
            return self::$DB->retryTransaction(function () use ($nodeID, $isPlaced, $adds, $state, &$saved) {
                // A run that starts again must write what this one was asked to.
                [$this->data, $this->original, $this->dirty, $this->editWritten] = $state;
                $this->_replacedMasters = [];
                $saved = null;
                if (!$isPlaced) {
                    if ($this->_replacesMaster) {
                        $saved = $this->_saveAndReplaceMaster();
                        return $saved;
                    }
                    // Locked until the COMMIT, so the next save sees this one (#4703).
                    $this->_assertOnlyMaster(self::lockRoles());
                    $saved = parent::save();
                    return $saved;
                }
                $places = StoragePaths::lockPlaces();
                if ($adds) {
                    // Every node first, in ID order, before the row below.
                    $this->_assertOnlyMaster(self::lockRoles());
                }
                // The columns of PLACE_FIELDS.
                $paths = self::$DB->link()->prepare(
                    'SELECT ngmRootPath, ngmFTPPath, ngmHostname, ngmIsExternal, ngmSnapinPath, ngmSSLPath'
                    . ' FROM nfsGroupMembers WHERE ngmID = ? FOR UPDATE'
                );
                $paths->execute([$nodeID]);
                $before = $paths->fetch(\PDO::FETCH_ASSOC);
                $paths->closeCursor();
                $saved = $this->_replacesMaster ? $this->_saveAndReplaceMaster() : parent::save();
                if (!$saved) {
                    throw new \RuntimeException(_('The storage node could not be saved'));
                }
                $after = false;
                if ($before) {
                    $paths->execute([$nodeID]);
                    $after = $paths->fetch(\PDO::FETCH_ASSOC);
                    $paths->closeCursor();
                    if ($after) {
                        StoragePaths::syncLegacyDefault($nodeID, $before, $after);
                    }
                }
                // The edit page sets each field that it shows, so a field that
                // was set is no proof of a change. The stored row is.
                if (!$before || $before !== $after) {
                    StoragePaths::assertStoresApart((int)$this->get('id'), $places);
                }
                return $saved;
            });
        } catch (\Throwable $e) {
            $this->_replacedMasters = [];
            [$this->data, $this->original, $this->dirty, $this->editWritten] = $state;
            // Inside a caller's transaction the caller's work is gone too, so
            // the error is the caller's, which runs it again (#3437).
            if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            // A ServerFault is the failed read of visibleNodes().
            if ($e instanceof \PDOException || $e instanceof ServerFault) {
                self::logFault($e->getMessage());
                // For the reference on a page's 500 (#4627).
                Problem::noteFailedSave(self::faultText($e->getMessage()));
                return false;
            }
            if (false === $saved) {
                return false;
            }
            throw $e;
        }
    }
    /**
     * Whether this save can give a group a second master. A stored node: it
     * turns the master or the enabled box on, or it moves the node. What this
     * object read of the other two can be old, so it does not count. A new
     * node: it is an enabled master.
     *
     * @return bool
     */
    private function _mayAddMaster(): bool
    {
        if (!$this->found) {
            return 1 === (int)$this->get('isMaster') && 1 === (int)$this->get('isEnabled');
        }
        $pending = $this->_pendingRole();
        return isset($pending['storagegroupID'])
            || 1 === ($pending['isMaster'] ?? 0)
            || 1 === ($pending['isEnabled'] ?? 0);
    }
    /**
     * The master, enabled and group values that this save writes, as
     * FOGController::save() chooses them: for a stored node, set by the
     * caller and not what the node held when it was read.
     *
     * @return array field => value
     */
    private function _pendingRole(): array
    {
        $pending = [];
        foreach (['isMaster', 'isEnabled', 'storagegroupID'] as $key) {
            if (!$this->found) {
                if (array_key_exists($key, $this->data)) {
                    $pending[$key] = (int)$this->get($key);
                }
                continue;
            }
            if (!$this->isDirty($key) || $this->editUntouched($key)) {
                continue;
            }
            $value = $this->get($key);
            $value = is_bool($value) ? (int)$value : $value;
            if (array_key_exists($key, $this->original)
                && trim((string)$value) === trim((string)$this->original[$key])
            ) {
                continue;
            }
            $pending[$key] = (int)$value;
        }
        return $pending;
    }
    /**
     * Locks each node until the COMMIT, in ID order, and reads its role. All of
     * them, because a node can move to another group. Call it in a transaction.
     *
     * @throws \PDOException
     *
     * @return array node ID => a row of ROLE_COLUMNS
     */
    public static function lockRoles(): array
    {
        // Not on link(): fetch() sees an error after the first row (#4671).
        $rows = self::$DB->query(
            'SELECT `ngmID`, ' . self::ROLE_COLUMNS . ' FROM `nfsGroupMembers` ORDER BY `ngmID` FOR UPDATE'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $nodes = [];
        foreach ((array)$rows as $row) {
            $id = (int)$row['ngmID'];
            unset($row['ngmID']);
            $nodes[$id] = $row;
        }
        return $nodes;
    }
    /**
     * The given nodes that the user of this request may see. A plugin can hide
     * nodes from a user, and lockRoles() reads each row.
     *
     * Call it in a transaction: a failed query throws there, and gives an empty
     * list elsewhere.
     *
     * @param int[] $nodeIDs the node IDs
     *
     * @throws ServerFault when the nodes cannot be read
     *
     * @return int[]
     */
    public static function visibleNodes(array $nodeIDs): array
    {
        $visible = [];
        try {
            // asValue(): a failure throws here. It does not end the request.
            Route::asValue(static function () use ($nodeIDs, &$visible) {
                $visible = Route::getIds('storagenode', ['id' => $nodeIDs]);
            });
        } catch (\Exception $e) {
            throw new ServerFault(Problem::genericText(), 0, $e);
        }
        return array_map('intval', (array)$visible);
    }
    /**
     * Which of these masters can lose the flag. Nobody changes a node that they
     * may not see. So an enabled one that is hidden refuses the change, and a
     * disabled one keeps its flag: it does not count as a master.
     *
     * @param array $masters rows of lockRoles()
     *
     * @throws \Exception   code 409 for a hidden enabled master
     * @throws ServerFault  when the nodes cannot be read
     *
     * @return string[] node ID => name
     */
    public static function replaceableMasters(array $masters): array
    {
        if (!$masters) {
            return [];
        }
        $visible = self::visibleNodes(array_keys($masters));
        $names = [];
        foreach ($masters as $id => $node) {
            if (in_array($id, $visible, true)) {
                $names[$id] = (string)$node['name'];
            } elseif (1 === (int)$node['enabled']) {
                throw self::_hiddenMaster();
            }
        }
        return $names;
    }
    /**
     * The refusal for a master that the user may not see.
     *
     * @return \Exception
     */
    private static function _hiddenMaster(): \Exception
    {
        return new \Exception(
            _('Another storage node is the master node of this storage group, and a storage group can have only one.'),
            HTTPResponseCodes::HTTP_CONFLICT
        );
    }
    /**
     * Stores the node. When the save makes it an enabled master of its group,
     * takes the flag from the other nodes of that group (#4582).
     *
     * A node that was an enabled master of the group already changes no other
     * node. So a save of another field does not choose between two masters: the
     * replication would then replace and delete files from the one it chose.
     *
     * The rows decide, not the form. They stay locked until the COMMIT, so two
     * saves at the same time run one after the other.
     *
     * @throws \PDOException|ServerFault
     * @throws \Exception as replaceableMasters()
     *
     * @return bool|object
     */
    private function _saveAndReplaceMaster()
    {
        // The group that a node is an enabled master of, or 0.
        $masterOf = static function (array $node): int {
            return $node && 1 === (int)$node['master'] && 1 === (int)$node['enabled'] ? (int)$node['group'] : 0;
        };
        $before = self::lockRoles()[(int)$this->get('id')] ?? [];
        $saved = parent::save();
        if (!$saved) {
            return $saved;
        }
        $id = (int)$this->get('id');
        $nodes = self::lockRoles();
        $group = $masterOf($nodes[$id] ?? []);
        if (!$group || $group === $masterOf($before)) {
            return $saved;
        }
        $this->_replacedMasters = self::replaceableMasters(array_filter(
            $nodes,
            static function (array $node, int $other) use ($id, $group): bool {
                return $other !== $id && $group === (int)$node['group'] && 1 === (int)$node['master'];
            },
            ARRAY_FILTER_USE_BOTH
        ));
        if ($this->_replacedMasters) {
            (new StorageNodeManager())
                ->update(['id' => array_keys($this->_replacedMasters)], '', ['isMaster' => '0']);
        }
        return $saved;
    }
    /**
     * Refuses a save that gives one image store to two storage groups.
     *
     * @param int $nodeID this node, 0 for a new one
     *
     * @throws \RuntimeException code 409
     *
     * @return void
     */
    private function _assertNoStoreClash(int $nodeID): void
    {
        if ($nodeID > 0 && [] === array_filter(StoreClash::FIELDS, [$this, 'isDirty'])) {
            return;
        }
        $settings = [];
        foreach (StoreClash::FIELDS as $field) {
            // save() keeps the stored value of a field that this edit did not
            // change.
            if (!$this->editUntouched($field)) {
                $settings[$field] = $this->get($field);
            }
        }
        $refusal = StoreClash::refusal($nodeID, $settings);
        if (null !== $refusal) {
            throw new \RuntimeException($refusal, HTTPResponseCodes::HTTP_CONFLICT);
        }
    }
    /**
     * Refuses a save that gives a storage group a second enabled master (#4582).
     *
     * Two masters replace each other's images. A node that is one of two
     * enabled masters of this group already can still be saved.
     *
     * @param array|null $nodes rows of lockRoles(), or null to read the masters
     *                          with no lock. A transaction can hold an old view,
     *                          so a locked save must give the locked rows. Its
     *                          result is then the locked row of this node with
     *                          the values that the save writes.
     *
     * @throws \Exception code 409
     *
     * @return void
     */
    private function _assertOnlyMaster(?array $nodes = null): void
    {
        if ($this->_replacesMaster) {
            return;
        }
        $role = [
            'isMaster' => (int)$this->get('isMaster'),
            'isEnabled' => (int)$this->get('isEnabled'),
            'storagegroupID' => (int)$this->get('storagegroupID')
        ];
        $row = $nodes[(int)$this->get('id')] ?? null;
        if ($row) {
            $role = array_merge(
                [
                    'isMaster' => (int)$row['master'],
                    'isEnabled' => (int)$row['enabled'],
                    'storagegroupID' => (int)$row['group']
                ],
                $this->_pendingRole()
            );
        }
        if (1 !== $role['isMaster'] || 1 !== $role['isEnabled']) {
            return;
        }
        if (null === $nodes) {
            $masters = self::$DB->link()->prepare(
                'SELECT `ngmID`, `ngmMemberName` FROM `nfsGroupMembers` WHERE `ngmGroupID` = ?'
                . " AND `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1' ORDER BY `ngmMemberName`"
            );
            $masters->execute([$role['storagegroupID']]);
            $masters = $masters->fetchAll(\PDO::FETCH_KEY_PAIR);
        } else {
            $masters = [];
            foreach ($nodes as $id => $node) {
                if ($role['storagegroupID'] === (int)$node['group']
                    && 1 === (int)$node['master']
                    && 1 === (int)$node['enabled']
                ) {
                    $masters[$id] = (string)$node['name'];
                }
            }
            asort($masters, SORT_STRING | SORT_FLAG_CASE);
            reset($masters);
        }
        if (!$masters || isset($masters[(int)$this->get('id')])) {
            return;
        }
        $id = (int)key($masters);
        // The caller may not be allowed to see the other node.
        if (!Authorization::objectInScope('storagenode', $id)) {
            throw self::_hiddenMaster();
        }
        throw new \Exception(
            sprintf(
                _('Storage node %s is the master node of this storage group, and a storage group can have only one. Turn off "Storage Node Master" for that node first.'),
                $masters[$id]
            ),
            HTTPResponseCodes::HTTP_CONFLICT
        );
    }
    /**
     * Refuses a node the caller may not store.
     *
     * save() calls it. The page asks it first, before it does other work.
     *
     * @throws \Exception code 403 when a new node, or a change of one of
     *                    FULL_ACCESS_FIELDS, comes from a user without full
     *                    access; code 400 for a snapin path in FOG's own
     *                    folders
     *
     * @return void
     */
    public function assertAssignable()
    {
        $changed = $this->_changedFullAccessFields();
        if (count($changed) < 1) {
            return;
        }
        Authorization::assertActorPermission(
            '*',
            _('Only a user with full access can create a storage node or change its paths, address, web root or sign-in fields.')
        );
        if (in_array('snapinpath', $changed, true)
            // The value as sent: get() reads '//' as no path.
            && self::isProgramPath($this->data['snapinpath'] ?? '')
        ) {
            throw new \Exception(
                _('The snapin path cannot be the FOG web folder or a folder that FOG uses for its own files, such as its programs, sessions, cache or PKI. It also cannot be a folder in one or above one.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Which of FULL_ACCESS_FIELDS this save changes; all of them for a new
     * node.
     *
     * '', '0' and NULL are one value here. A field the edit page sent back as
     * it showed it is not a change: the parent's save() skips it too.
     *
     * @return string[]
     */
    private function _changedFullAccessFields()
    {
        $id = (int)$this->get('id');
        $stored = $id > 0 ? new self($id) : null;
        if (null === $stored || !$stored->isValid()) {
            return self::FULL_ACCESS_FIELDS;
        }
        $text = static function ($value) {
            $value = trim((string)$value);
            return '0' === $value ? '' : $value;
        };
        $changed = [];
        foreach (self::FULL_ACCESS_FIELDS as $field) {
            $value = $this->get($field);
            if ($text($value) === $text($stored->get($field))
                || (isset($this->editBaseline[$field])
                && self::editHashMatches($value, $this->editBaseline[$field]))
            ) {
                continue;
            }
            $changed[] = $field;
        }
        return $changed;
    }
    /**
     * Is this path in, or above, the web root or a folder FOG uses itself?
     *
     * BASEPATH is listed beside the web root: a service may run its code from
     * another folder, and that folder is no place for an upload either.
     *
     * A snapin upload writes files to the snapin path, and those folders hold
     * code that the web server or root runs. A folder above the web root can
     * be the document root. The sessions, cache and PKI folders hold
     * sign-ins, unpacked plugins and private keys.
     *
     * These are the folders of this server. A remote node's own folders are
     * not known here, so a different layout on that node is not checked.
     *
     * @param string $path the path
     *
     * @return bool
     */
    public static function isProgramPath($path)
    {
        if ('' === trim((string)$path)) {
            return false;
        }
        $path = self::_resolvePath($path) . '/';
        $roots = [FOG_WEB_DIR, BASEPATH, FOG_PLUGIN_DIR, FOG_SESSION_DIR, FOG_CACHE_DIR, FOG_PKI_DIR];
        // The folders that FOG itself makes under its program folder. Not
        // every folder there: an install may keep its snapins in its own.
        foreach ([
            '.fogvlans.d', 'agent', 'bin', 'customizations', 'firmware',
            'fos-scripts', 'ipxe', 'lib', 'log', 'nodecert-staging',
            'pkiadmin-staging', 'plugins-approved', 'reporting', 'secureboot',
            'secureboot-staging', 'service', 'softwarecache',
            'softwarecache-work', 'utils', 'winpe'
        ] as $dir) {
            $roots[] = FOG_BASE_DIR . '/' . $dir;
        }
        foreach ($roots as $root) {
            $root = self::_resolvePath($root) . '/';
            if (0 === strpos($path, $root) || 0 === strpos($root, $path)) {
                return true;
            }
        }
        return false;
    }
    /**
     * An absolute path with '.', '..' and links resolved. realpath() alone
     * answers false for a folder that does not exist yet.
     *
     * @param string $path the path
     *
     * @return string with no trailing slash; '' for the file system root
     */
    private static function _resolvePath($path)
    {
        $real = '';
        foreach (explode('/', trim((string)$path)) as $part) {
            if ('' === $part || '.' === $part) {
                continue;
            }
            if ('..' === $part) {
                $real = rtrim(dirname($real), '/');
                continue;
            }
            $real .= '/' . $part;
            $real = rtrim(realpath($real) ?: $real, '/');
        }
        return $real;
    }
    /**
     * Gets an item from the key sent, if no key all object data is returned.
     *
     * @param mixed $key the key to get
     *
     * @return mixed the field value; the path keys return trimmed strings
     */
    public function get($key = '')
    {
        $pathvars = [
            'path',
            'ftppath',
            'snapinpath',
            'sslpath',
            'webroot'
        ];
        if (in_array($key, $pathvars)) {
            if (trim(parent::get($key)) === '/') {
                return parent::get($key);
            }
            return rtrim(parent::get($key), '/');
        }
        if ($key === 'pass') {
            return parent::get($key);
        }
        $loaders = [
            'snapinfiles' => 'getSnapinfiles',
            'images' => 'getImages',
            'logfiles' => 'getLogfiles'
        ];
        if (in_array($key, array_keys($loaders))
            && !array_key_exists($key, $this->data)
        ) {
            if (!$this->get('online')) {
                return parent::get($key);
            }
            $func = $loaders[$key];
            $this->{$func}();
        }

        return parent::get($key);
    }
    /**
     * Loads the log files available on this node.
     *
     * @return void
     */
    public function getLogfiles()
    {
        $paths = array_values(
            array_filter(
                $this->_getData('logfiles')
            )
        );
        // The order of natcasesort(), which keeps the keys: the API documents
        // a list (#3695).
        usort($paths, 'strnatcasecmp');
        $this->set('logfiles', (array)$paths);
    }
    /**
     * The log files of this node for /api/v2, or null when the node does not
     * answer. get('logfiles') answers [] for that too, and v1 keeps it.
     *
     * The node reports names only, so the folders FOG knows are taken out and
     * another one in a log directory stays.
     *
     * @return array|null the full paths, each one once
     */
    public function logListing(): ?array
    {
        // A NAS keeps no FOG logs, so nothing is asked of it.
        if ($this->get('isExternal')) {
            return [];
        }
        if (!$this->get('online')) {
            return null;
        }
        $directories = FOGLogPaths::directories();
        $status = 0;
        $response = self::$FOGURLRequests->process(
            $this->_listingUrl(urlencode(implode(':', $directories))),
            'GET',
            null,
            false,
            false,
            function ($output, $info) use (&$status) {
                $status = (int)$info;
            },
            false,
            // The default is a day, and a node can take the connection and
            // then say nothing.
            10
        );
        $files = json_decode((string)($response[0] ?? ''));
        if (200 !== $status || !is_array($files) || array_filter($files, 'is_string') !== $files) {
            return null;
        }
        $folders = array_merge(
            preg_grep('/\*/', $directories, PREG_GREP_INVERT),
            [FOGLogPaths::FOG_LINK . '/web', FOGLogPaths::FOG_LINK . '/root-web']
        );

        return array_values(array_unique(array_diff(self::filterListing($files), $folders)));
    }
    /**
     * The address of the file listing of this node.
     *
     * @param string $path The directories, as one encoded value.
     *
     * @return string
     */
    private function _listingUrl($path)
    {
        return sprintf(
            '%s://%s/fog/status/getfiles.php?path=%s',
            self::$httpproto,
            // Bracket an IPv6 literal: URL host part.
            self::urlHost($this->get('ip')),
            rtrim($path, DS)
        );
    }
    /**
     * Get the storage group of this node.
     *
     * @return object
     */
    public function getStorageGroup()
    {
        return $this->get('storagegroup');
    }
    /**
     * The refusal for an edit that moves the node and sends no new password.
     *
     * The stored password never goes to a changed target: with no new
     * password, a new address, user, SSH port or FTP port is refused.
     * Replication sends the password to ip:ftpport, so a new FTP port is a
     * new target too. The edit page and the REST edit both call this, so the
     * rule and its message cannot drift.
     *
     * @param bool   $passKept Whether the edit carries no new password.
     * @param string $ip       The address the edit sets.
     * @param string $user     The user the edit sets.
     * @param int    $sshPort  The SSH port the edit sets.
     * @param int    $ftpPort  The FTP port the edit sets.
     *
     * @return string|null The message, or null when the edit is allowed.
     */
    public function targetChangeRefusal(
        $passKept,
        $ip,
        $user,
        $sshPort,
        $ftpPort
    ) {
        if (!$passKept) {
            return null;
        }
        if ((string)$ip === (string)$this->get('ip')
            && (string)$user === (string)$this->get('user')
            && (int)$sshPort === (int)$this->get('sshport')
            && (int)$ftpPort === (int)$this->get('ftpport')
        ) {
            return null;
        }

        return _('Type the password again to change the node address, user, SSH port or FTP port.');
    }
    /**
     * Refuses an address another storage node already uses (#2965).
     *
     * A node finds its own row by address, so two rows with one address make
     * that lookup depend on which row is read first. There is no unique index:
     * a database may already hold duplicates, and those rows are left alone.
     * Only a save that sets the address is checked. The create page, the edit
     * page and the REST create and edit all call this, so the rule and its
     * message cannot drift.
     *
     * @param string $ip     The address the save sets.
     * @param int    $selfId The id of the node being edited, 0 on a create.
     *
     * @return string|null The message, or null when the address is free.
     */
    public static function addressRefusal($ip, $selfId = 0)
    {
        $want = strtolower(trim((string)$ip));
        if ('' === $want) {
            return null;
        }
        // Every node, not the ones the signed-in user can see: an address is
        // taken whether or not this user may read the node that holds it.
        $nodes = (array)self::$DB
            ->query(
                'SELECT `ngmID`, `ngmMemberName`, `ngmHostname`'
                . ' FROM `nfsGroupMembers`'
            )
            ->fetch('', 'fetch_all')
            ->get();
        // An edit that keeps the stored address is not refused, so a node
        // that is already a duplicate can still save its other fields.
        foreach ($nodes as $node) {
            if ((int)$node['ngmID'] === (int)$selfId
                && strtolower(trim((string)$node['ngmHostname'])) === $want
            ) {
                return null;
            }
        }
        foreach ($nodes as $node) {
            if ((int)$node['ngmID'] === (int)$selfId) {
                continue;
            }
            if (strtolower(trim((string)$node['ngmHostname'])) === $want) {
                return sprintf(
                    _('Storage node %s already uses this address.'),
                    $node['ngmMemberName']
                );
            }
        }

        return null;
    }
    /**
     * Why this save may not store its replication address (ADR 0076).
     *
     * Only a save that changes the address is checked, with the other fields as
     * that save leaves them. So a node whose stored address is no longer valid
     * still takes a change of another field, and the installer can move the
     * records of one machine one at a time.
     *
     * Two records with one registered address are one machine, and may share
     * the address. The message never names the other node: this reads every
     * node, and the user may not be allowed to see it.
     *
     * @throws \PDOException when the nodes cannot be read
     *
     * @return string|null The message, or null when the address can be stored.
     */
    public function replicationAddressRefusal(): ?string
    {
        if (!$this->isDirty('replicationIP') || $this->editUntouched('replicationIP')) {
            return null;
        }
        $address = self::canonicalIP($this->get('replicationIP'));
        if ('' === $address || $address === self::canonicalIP($this->original['replicationIP'] ?? '')) {
            return null;
        }
        if (!NodeAddress::isFamily(NodeAddress::familyOf($address))) {
            return _('The replication address must be an IPv4 or IPv6 address, not a hostname');
        }
        $refusal = NodeAddress::refusal($address);
        if ('' !== $refusal) {
            return $refusal;
        }
        $plain = static function ($host): string {
            return strtolower(self::canonicalIP($host));
        };
        // save() keeps the stored address when this edit did not change it.
        $own = $plain($this->editUntouched('ip') ? $this->original['ip'] : $this->get('ip'));
        if ($own === $address) {
            return _('The replication address must not be the address that this storage node is registered with.');
        }
        $others = self::$DB->link()->prepare(
            'SELECT `ngmHostname`, `ngmReplicationIP`, `naAddress` FROM `nfsGroupMembers`'
            . ' LEFT JOIN `nodeAddresses` ON `naStorageNodeID` = `ngmID` WHERE `ngmID` <> ?'
        );
        $others->execute([(int)$this->get('id')]);
        foreach ($others->fetchAll(\PDO::FETCH_NUM) as $row) {
            $row = array_map($plain, $row);
            if ($row[0] !== $own && in_array($address, $row, true)) {
                return _('Another storage node already uses this address.');
            }
        }
        return null;
    }
    /**
     * Refuses a replication address that replicationAddressRefusal() refuses,
     * and stores the others in the one spelling of canonicalIP().
     *
     * @throws \Exception code 400
     *
     * @return void
     */
    private function _settleReplicationAddress(): void
    {
        $refusal = $this->replicationAddressRefusal();
        if (null !== $refusal) {
            throw new \Exception($refusal, HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        if ($this->isDirty('replicationIP') && !$this->editUntouched('replicationIP')) {
            $this->set('replicationIP', self::canonicalIP($this->get('replicationIP')));
        }
    }
    /**
     * The replication settings of storage nodes, for a pull (ADR 0076).
     *
     * A read of its own: groupMasterRow() and its callers work on a database
     * that does not have these columns yet. A node whose stored address is not
     * an IP address has none.
     *
     * @param int[] $nodeIDs The nodes.
     *
     * @return array|null node ID => ['ip' => the address or '', 'fallback' => bool];
     *                    [] when the columns are not there; null when the
     *                    database gave no answer, so nobody knows the settings
     */
    public static function replicationSettings(array $nodeIDs): ?array
    {
        $hasColumns = DatabaseManager::getColumns('nfsGroupMembers', 'ngmReplicationIP') > 0;
        if (!empty(self::$DB->error)) {
            return null;
        }
        if (!$hasColumns) {
            return [];
        }
        // A query that fails goes to the fault log and gives no rows.
        $rows = ContentToken::rows(
            'SELECT `ngmID`, `ngmReplicationIP`, `ngmReplicationFallback` FROM `nfsGroupMembers`'
            . ' WHERE `ngmID` IN (' . implode(',', array_map('intval', $nodeIDs)) . ')',
            []
        );
        if (!empty(self::$DB->error)) {
            return null;
        }
        $settings = [];
        foreach ($rows as $row) {
            $address = self::canonicalIP($row['ngmReplicationIP']);
            $settings[(int)$row['ngmID']] = [
                'ip' => NodeAddress::isFamily(NodeAddress::familyOf($address)) ? $address : '',
                'fallback' => 1 === (int)$row['ngmReplicationFallback']
            ];
        }
        return $settings;
    }
    /**
     * The storage nodes that the signed-in user may see.
     *
     * A server route that sends a request to an address or a URL from the
     * browser compares it with these first, so a user cannot aim it at
     * another machine (GHSA-84gg-3hfm-x6c5).
     *
     * @param string[] $fields the fields to read, beside the id
     *
     * @return array one array per node, the fields as keys
     */
    public static function visibleRows(array $fields): array
    {
        return array_filter(
            Route::getIds('storagenode', false, array_merge(['id'], $fields)),
            static function ($row) {
                return Authorization::objectInScope('storagenode', (int)$row['id']);
            }
        );
    }
    /**
     * Whether the signed-in user may see the storage node at an address.
     *
     * @param string $address the address or name, as a node row stores it
     * @param bool   $here    the address is this server's own. Its node row
     *                        can hold a name or another address of it.
     *
     * @return bool|null null when no node has the address
     */
    public static function visibleAt(string $address, bool $here = false): ?bool
    {
        $want = strtolower(self::canonicalIP($address));
        if ('' === $want) {
            return null;
        }
        // Every node, so a hidden one is told apart from an unknown address.
        $nodes = (array)self::$DB
            ->query('SELECT `ngmID`, `ngmHostname` FROM `nfsGroupMembers`')
            ->fetch('', 'fetch_all')
            ->get();
        $shown = static function (array $node): bool {
            return Authorization::objectInScope('storagenode', (int)$node['ngmID']);
        };
        $visible = null;
        $others = [];
        foreach ($nodes as $node) {
            if (strtolower(self::canonicalIP((string)$node['ngmHostname'])) !== $want) {
                $others[] = $node;
            } elseif ($shown($node)) {
                return true;
            } else {
                $visible = false;
            }
        }
        if (!$here) {
            return $visible;
        }
        // The slow part: a name in a row needs a DNS lookup. Only a hidden node
        // changes the answer, so a user who sees every node waits for none.
        $hidden = array_filter($others, static function (array $node) use ($shown): bool {
            return !$shown($node);
        });
        foreach ($hidden as $node) {
            if (false === $visible) {
                break;
            }
            // null: nobody can tell. This node may be this server.
            if (false !== self::sameMachine((string)$node['ngmHostname'], $address)) {
                $visible = false;
            }
        }
        if (false === $visible) {
            // This server can have a second row, and the user may see that one.
            foreach (array_diff_key($others, $hidden) as $node) {
                if (true === self::sameMachine((string)$node['ngmHostname'], $address)) {
                    return true;
                }
            }
        }

        return $visible;
    }
    /**
     * The SSH port to use for this node.
     *
     * The node's own port when set, else FOG_SSH_PORT, else 22. 0 on the
     * node means "use the global setting".
     *
     * @return int
     */
    public function sshPort()
    {
        return self::resolveSshPort(parent::get('sshport'));
    }
    /**
     * The FTP port to use for this node.
     *
     * The node's own port when set, else FOG_FTP_PORT, else 21. 0 on the
     * node means "use the global setting".
     *
     * @return int
     */
    public function ftpPort()
    {
        return self::resolveFtpPort(parent::get('ftpport'));
    }
    /**
     * Resolve an SSH port from a node's stored value.
     *
     * Public and static so a caller that holds only a router row (a plain
     * object from Route::getItem()/getList(), not a StorageNode) resolves the
     * port by the same rule as sshPort(). Owns the setting name and default.
     *
     * @param mixed $nodePort The node's stored port; 0 means "use the setting".
     *
     * @return int The node port, else FOG_SSH_PORT, else 22.
     */
    public static function resolveSshPort($nodePort)
    {
        return self::_resolvePort($nodePort, 'FOG_SSH_PORT', 22);
    }
    /**
     * Resolve an FTP port from a node's stored value.
     *
     * Same as resolveSshPort(), for FTP.
     *
     * @param mixed $nodePort The node's stored port; 0 means "use the setting".
     *
     * @return int The node port, else FOG_FTP_PORT, else 21.
     */
    public static function resolveFtpPort($nodePort)
    {
        return self::_resolvePort($nodePort, 'FOG_FTP_PORT', 21);
    }
    /**
     * Resolve a port: node value, then global setting, then default.
     *
     * @param mixed  $nodePort The node's stored port; 0 means "use the setting".
     * @param string $setting  The global setting used when the node has none.
     * @param int    $default  Used when neither value is a valid port.
     *
     * @return int
     */
    private static function _resolvePort($nodePort, $setting, $default)
    {
        foreach ([$nodePort, self::getSetting($setting)] as $port) {
            $port = (int)$port;
            if ($port >= 1 && $port <= 65535) {
                return $port;
            }
        }
        return $default;
    }
    /**
     * Loads the online status for us.
     *
     * @return void
     */
    public function loadOnline()
    {
        // FOG reaches a node two ways and both count as "up": ssh for the
        // transfers, and http(s) for everything _getData() asks for -- the
        // image, snapin and log file listings all come from
        // <proto>://<ip>/fog/status/getfiles.php. Probing only ssh reported a
        // node offline that FOG was in the middle of talking to over http,
        // which is what a NAS with ssh switched off looks like (forums
        // 18217). Try both before declaring the node dead.
        //
        // The web port goes first, and ssh only when it does not answer. A
        // port test closes the connection with no sign-in, and OpenSSH 9.8
        // and later refuses an address that does that too often, so FOG
        // locked itself out of the node (#3628).
        //
        // sshPort() resolves this node's own port, then FOG_SSH_PORT, then
        // 22; hardcoding 22 reported every node offline whenever ssh was
        // moved (forums 18210, 18303).
        //
        // One second, not 0.1. A tenth of a second is inside the noise for a
        // switched network and a NAS that has to wake a disk, so the probe
        // was answering "offline" for hosts that were merely unhurried. 1.5
        // used a second here and additionally floored anything below one.
        $ip = $this->get('ip');
        // A node at one of this process's own addresses is this machine, so
        // it is reachable without asking. Asking cost an sshd "Connection
        // closed" line on every read, and the daemons read their own master
        // node every pass (#1806). Only addresses already known are used:
        // the daemons fill self::$ips at startup, while a web request
        // usually has not and still probes, because working them out runs a
        // reverse lookup per address.
        if (count(self::$ips ?: []) > 0
            && in_array(self::resolveHostname($ip), self::$ips, true)
        ) {
            $this->set('online', true);
            return;
        }
        $webPort = 'https' === self::$httpproto ? 443 : 80;
        $online = self::_portAnswers($ip, $webPort);
        if (!$online) {
            $online = self::_portAnswers($ip, $this->sshPort());
        }
        $this->set('online', $online);
    }
    /**
     * Whether a port of a node answers, asked once in PORT_ANSWER_SECONDS.
     *
     * @param string $ip   The node address.
     * @param int    $port The port.
     *
     * @return bool
     */
    private static function _portAnswers($ip, $port)
    {
        $key = $ip . '|' . $port;
        list($at, $answer) = self::$_portAnswers[$key] ?? [0, false];
        // A clock that was set back makes the age negative: ask again.
        $age = time() - $at;
        if ($age < 0 || $age >= self::PORT_ANSWER_SECONDS) {
            $test = self::$FOGURLRequests->isAvailable($ip, 1, $port);
            $answer = (bool)array_shift($test);
            self::$_portAnswers[$key] = [time(), $answer];
        }
        return $answer;
    }
    /**
     * Load the location url for us.
     *
     * @return void
     */
    public function loadLocation_url()
    {
        // Bracket an IPv6 literal: the node address is the host part of a URL.
        $this->location_url = sprintf(
            '%s://%s/%s',
            self::$httpproto,
            self::urlHost($this->get('ip')),
            $this->get('webroot')
        );
        $this->set('location_url', $this->location_url);
    }
    /**
     * Loads the storage group for this node.
     *
     * @return void;
     */
    public function loadStoragegroup()
    {
        $this->set('storagegroup', new StorageGroup($this->get('storagegroupID')));
    }
    /**
     * Get the node failure.
     *
     * @param int $Host the host id
     *
     * @return bool true while a failure for this host is still in force
     */
    public function getNodeFailure($Host)
    {
        $Failures = Route::getList(
            'nodefailure',
            [
                'hostID' => $Host,
                'storagenodeID' => $this->get('id')
            ]
        );
        foreach ($Failures as &$Failed) {
            $curr = self::niceDate();
            $prev = self::niceDate($Failed->failureTime);
            if ($curr < $prev) {
                return true;
            }
            unset($Failed);
        }
        return false;
    }
    /**
     * Get's the storage node snapins, logfiles, and images
     * in a single multi call rather than three individual calls.
     *
     * @param string $item The item to get.
     *
     * @return array the full paths, [] when the node is offline
     */
    private function _getData($item)
    {
        if (!$this->get('online')) {
            return [];
        }
        // Owned by FOGLogPaths, which getfiles.php reads too -- the two used
        // to be separate copies that had to agree, with nothing checking.
        $logPaths = FOGLogPaths::directories();
        $items = [
            'images' => urlencode($this->get('path')),
            'snapinfiles' => urlencode($this->get('snapinpath')),
            'logfiles' => urlencode(implode(':', $logPaths))
        ];
        if (!array_key_exists($item, $items)) {
            return [];
        }
        // An external node (a NAS) runs no FOG software, so it has no
        // /fog/status/getfiles.php. List its directories over SFTP instead.
        if ($this->get('isExternal')) {
            if ('logfiles' === $item) {
                // A NAS keeps no FOG logs.
                return [];
            }
            $dir = ('images' === $item)
                ? (string)$this->get('ftppath')
                : (string)$this->get('snapinpath');
            if (!$this->sftpConnect(self::$FOGSSH)) {
                // Same answer as an unreachable node.
                return [];
            }
            try {
                return self::sftpFileList(self::$FOGSSH, $dir);
            } catch (\Exception $e) {
                // Same answer as an unreachable node.
                return [];
            } finally {
                self::$FOGSSH->disconnect();
            }
        }
        $nodeID = (int)$this->get('id');
        if ('images' === $item && $nodeID > 0 && StoragePaths::imageListingRoots($nodeID)) {
            // An older node cannot verify additional pools. In that case the
            // probe returns no listing instead of using an unchecked root.
            $response = self::$FOGURLRequests->process(
                sprintf(
                    '%s://%s/fog/status/getfiles.php?imageNode=%d',
                    self::$httpproto,
                    self::urlHost($this->get('ip')),
                    $nodeID
                ),
                'GET',
                null,
                false,
                false,
                false,
                false,
                // Seconds, as for the other listings below.
                10
            );
            $listing = json_decode((string)($response[0] ?? ''), true);
            if (!is_array($listing) || !is_array($listing['files'] ?? null) || !is_array($listing['pools'] ?? null)) {
                // Not "no images": say it, for the answer looks the same.
                self::logFault(sprintf(
                    'Storage node %s did not list its images by storage pool. It can run an older FOG, or its address %s is not on one of its network interfaces.',
                    $this->get('name'),
                    $this->get('ip')
                ));
                return [];
            }
            // Not for a pool that somebody disabled: that is no fault.
            $off = array_filter(StoragePaths::enabledPools($nodeID), static function (int $poolID) use ($listing): bool {
                return true !== ($listing['pools'][$poolID] ?? null);
            });
            if ($off) {
                self::logFault(sprintf(
                    'Storage node %s lists no images of its storage pools %s: not readable, or on another filesystem.',
                    $this->get('name'),
                    implode(', ', $off)
                ));
            }
            return self::filterListing(array_filter($listing['files'], 'is_string'));
        }
        $imagePaths = [$this->get('path')];
        $snapinPaths = [$this->get('snapinpath')];
        $validPaths = array_merge(
            $imagePaths,
            $snapinPaths,
            $logPaths
        );
        $pathTest = preg_grep(
            '#'
            . str_replace(':', '|', urldecode($items[$item]))
            . '#',
            $validPaths
        );
        if (count($pathTest ?: []) < 1) {
            return [];
        }
        $response = self::$FOGURLRequests->process(
            $this->_listingUrl($items[$item]),
            'GET',
            null,
            false,
            false,
            false,
            false,
            // Seconds. The default is a day, and a node that hangs would
            // hold the page or the API request that long.
            10
        );
        return self::filterListing(json_decode($response[0], true) ?? []);
    }

    /**
     * The answer of status/getfiles.php to ?imageNode=. Only a request that a
     * server of this installation signed gets a listing.
     *
     * @param bool      $signed whether the request has a valid node signature
     * @param int|false $nodeID the node of the request, false for no valid ID
     *
     * @return array the HTTP status, and the listing or null
     */
    public static function imageNodeAnswer(bool $signed, $nodeID): array
    {
        if (!$signed) {
            return [403, null];
        }
        if (!is_int($nodeID) || $nodeID < 1) {
            return [400, null];
        }
        $listing = self::verifiedImageListing($nodeID);
        return [null === $listing ? 404 : 200, $listing];
    }
    /**
     * List verified image roots belonging to a native record on this machine.
     * The status endpoint authenticates the internal request before calling.
     *
     * @return array{pools: array<int, bool>, files: string[]}|null
     */
    public static function verifiedImageListing(int $nodeID): ?array
    {
        $node = new self($nodeID);
        if ((int)$node->get('id') !== $nodeID || $node->get('isExternal')) {
            return null;
        }
        if (!FosTlsPin::ownsHost((string)$node->get('ip'))) {
            return null;
        }
        $roots = StoragePaths::imageListingRoots($nodeID, true);
        $byRoot = [];
        $available = [];
        foreach ($roots as $poolID => $root) {
            $available[$poolID] = false;
            if (null === $root) {
                continue;
            }
            if (!array_key_exists($root, $byRoot)) {
                $byRoot[$root] = @scandir($root);
            }
            $available[$poolID] = false !== $byRoot[$root];
        }
        $files = [];
        foreach ($byRoot as $root => $names) {
            foreach ($names ?: [] as $name) {
                $path = $root . '/' . $name;
                if ('.' !== substr($name, 0, 1) && 1 === preg_match('//u', $path)) {
                    $files[] = $path;
                }
            }
        }
        return ['pools' => $available, 'files' => self::filterListing($files)];
    }
    /**
     * Drops the entries of a node listing FOG never offers, for the HTTP
     * listing and the SFTP one alike.
     *
     * array_values, because preg_grep PRESERVES KEYS. Every entry it
     * filters out leaves a gap, and json_encode renders an array with
     * gaps as an OBJECT -- so `snapinfiles` reached API clients as
     * {"0":"a","2":"b"} whenever the node held anything matching the
     * filter, while `images` looked fine only because it is mapped
     * through Route::getIds() and rebuilt on the way out.
     *
     * The whole last name counts, so `win-dev` and `ssl-kiosk` stay (#3695).
     *
     * @param array $paths The full paths of a listing.
     *
     * @return array a list
     */
    public static function filterListing(array $paths): array
    {
        return array_values(
            preg_grep(
                '#(^|/)(ssl|' . implode('|', Image::RESERVED_FOLDERS) . ')$#D',
                $paths,
                PREG_GREP_INVERT
            )
        );
    }
    /**
     * Lists a directory of an external node over SFTP, in the shape
     * getfiles.php answers: full paths, filtered the same way.
     *
     * @param object $ssh A connected FOGSSH (anything with listDir()).
     * @param string $dir The directory to list.
     *
     * @return array the full paths, [] when the directory cannot be read
     */
    public static function sftpFileList($ssh, string $dir): array
    {
        $names = $ssh->listDir($dir);
        if (null === $names) {
            return [];
        }
        $base = rtrim($dir, '/');
        $paths = [];
        foreach ($names as $name) {
            $paths[] = $base . '/' . $name;
        }
        return self::filterListing($paths);
    }
    /**
     * Connects to this node over SSH and opens its SFTP subsystem.
     *
     * @param object $ssh A FOGSSH (or a stand-in).
     *
     * @return bool true when both the connection and SFTP opened
     */
    public function sftpConnect($ssh): bool
    {
        return self::openSftp(
            $ssh,
            (string)$this->get('user'),
            (string)$this->get('pass'),
            (string)$this->get('ip'),
            (int)$this->sshPort()
        );
    }
    /**
     * Connects and opens SFTP on a FOGSSH, closing it again on any failure.
     *
     * FOGSSH::sftp() throws through ssherror() when the subsystem does not
     * open, so a node that accepts SSH but refuses SFTP lands here as false.
     *
     * @param object $ssh  A FOGSSH (or a stand-in).
     * @param string $user The SSH user.
     * @param string $pass The SSH password.
     * @param string $host The node's address.
     * @param int    $port The SSH port.
     *
     * @return bool true when both the connection and SFTP opened
     */
    public static function openSftp($ssh, string $user, string $pass, string $host, int $port): bool
    {
        $ssh->username = $user;
        $ssh->password = $pass;
        $ssh->host = $host;
        try {
            if ($ssh->connect('', $port)) {
                $ssh->sftp();
                return true;
            }
        } catch (\Exception $e) {
            // FOGSSH::sftp() throws through ssherror() when the subsystem is
            // refused. An \Error is a code defect and stays loud.
        }
        try {
            $ssh->disconnect();
        } catch (\Exception $e) {
            // Nothing to close.
        }
        return false;
    }
    /**
     * Loads the snapins available on this node.
     *
     * @return void
     */
    public function getSnapinfiles()
    {
        $response = $this->_getData('snapinfiles');
        $values = array_values(array_filter(array_map('basename', (array)$response), static function (string $file): bool {
            return $file !== \FOG\Util\SyncPathRules::SNAPIN_PICK_STAGE;
        }));
        $this->set('snapinfiles', $values);
    }
    /**
     * Loads the images available on this node.
     *
     * @return void
     */
    public function getImages()
    {
        $response = $this->_getData('images');
        $values = array_map('basename', (array)$response);
        // 'image', not 'storagenode'. These are image DIRECTORY basenames
        // read off the node; a storagenode's own `path` is the share root
        // (/images) on every node FOG has ever installed, so the lookup
        // could never match and this field was always []. dev-branch still
        // carries the original getSubObjectIDs('Image', ...) -- the class
        // name was lost when this call moved to Route::getIds().
        $values = Route::getIds(
            'image',
            ['path' => $values]
        );
        $this->set('images', $values);
    }
    /**
     * Gets this node's load of clients.
     *
     * @return float
     */
    public function getClientLoad()
    {
        if ($this->get('maxClients') < 1) {
            return 0;
        }
        // Each count is a query, so each is read once.
        return (float)($this->getUsedSlotCount() + $this->getQueuedSlotCount()) / $this->get('maxClients');
    }
    /**
     * Load used tasks.
     *
     * @return void
     */
    protected function loadUsedtasks()
    {
        $this->set('usedtasks', TaskType::slotIDs());
    }
    /**
     * Gets this node's used count.
     *
     * @return int
     */
    public function getUsedSlotCount()
    {
        return $this->_slotCount(self::getProgressState());
    }
    /**
     * Gets the queued hosts on this node.
     *
     * @return int
     */
    public function getQueuedSlotCount()
    {
        return $this->_slotCount(self::getQueuedStates());
    }
    /**
     * The tasks that can take a slot, of every site (#3414).
     *
     * Plain SQL, because Route::getIds() and Route::getCount() leave out the
     * tasks of other sites for a user who is limited to sites, and a slot is
     * taken whoever looks. A caller that shows a name must judge it itself.
     *
     * @param int|array $states The task state id(s).
     * @param array     $types  The task type ids.
     * @param int       $nodeID The node the task records, 0 for any node.
     *
     * @return array[] taskID, taskHostID, taskTypeID of each task
     */
    public static function slotTasks($states, array $types, int $nodeID = 0): array
    {
        $states = array_map('intval', (array)$states);
        $types = array_map('intval', $types);
        if (!$states || !$types) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `taskID`, `taskHostID`, `taskTypeID` FROM `tasks`'
            . ' WHERE `taskStateID` IN (' . implode(',', $states) . ')'
            . ' AND `taskTypeID` IN (' . implode(',', $types) . ')'
            . ($nodeID > 0 ? ' AND `taskNFSMemberID` IN (' . $nodeID . ')' : '')
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        return is_array($rows) ? $rows : [];
    }
    /**
     * Counts this node's slots in the given task state(s).
     *
     * A task takes one slot on the node it records, except a multicast task.
     * A multicast SESSION takes ONE slot, on the master node of the session's
     * storage group, whatever number of hosts it serves:
     *   - The per-task count leaves the multicast types out of its list. A
     *     queued multicast task made for one host carries the group's optimal
     *     node until check-in rewrites it to the master, and counting the
     *     tasks would add one slot per host besides.
     *   - The sessions are found from the multicast tasks of ALL nodes, then
     *     counted once each (DISTINCT msID), when this node is the master of
     *     the session's group. Only when a multicast type is one of the used
     *     task types (FOG_USED_TASKS); none is by default.
     *   - A session pinned to a site node (msNodeID, #2892) counts on that
     *     node instead, and not on the master of its group.
     *
     * @param int|array $states The task state id(s).
     *
     * @return int
     */
    private function _slotCount($states)
    {
        $multicast = array_intersect((array)$this->get('usedtasks'), TaskType::multicastIDs());
        $taskTypes = array_diff((array)$this->get('usedtasks'), $multicast);
        // Node 0 would mean any node, so a node with no id has no tasks.
        $countTasks = (int)$this->get('id') > 0
            ? count(self::slotTasks($states, $taskTypes, (int)$this->get('id')))
            : 0;
        if (count($multicast) < 1
            || '1' !== (string)$this->get('isEnabled')
        ) {
            return $countTasks;
        }
        $isMaster = '1' === (string)$this->get('isMaster');
        $taskids = array_column(self::slotTasks($states, $multicast), 'taskID');
        $msids = array_unique(
            (array)Route::getIds(
                'multicastsessionassociation',
                ['taskID' => $taskids],
                'msID'
            )
        );
        if (count($msids) < 1) {
            return $countTasks;
        }
        // A session pinned to a site node (msNodeID, #2892) counts on that
        // node, not on the master of its group.
        $pinnedTo = [];
        foreach ((array)Route::getIds(
            'multicastsession',
            ['id' => array_values($msids)],
            ['id', 'nodeID']
        ) as $row) {
            if ((int)($row['nodeID'] ?? 0) > 0) {
                $pinnedTo[(int)$row['id']] = (int)$row['nodeID'];
            }
        }
        $sessions = count(
            array_filter(
                $pinnedTo,
                function ($nodeID) {
                    return $nodeID === (int)$this->get('id');
                }
            )
        );
        if (!$isMaster) {
            return $countTasks + $sessions;
        }
        // The sessions this node's group serves, less the pinned ones.
        $mine = Route::getIds(
            'multicastsession',
            [
                'id' => array_values($msids),
                'storagegroupID' => $this->get('storagegroupID')
            ]
        );
        foreach ((array)$mine as $sessionID) {
            if (!isset($pinnedTo[(int)$sessionID])) {
                $sessions++;
            }
        }
        return $countTasks + $sessions;
    }
    /**
     * The host of each unicast deploy that runs on this node now (#2506).
     *
     * One host id per in-progress task that records this node and has a
     * deploy type. A multicast is left out: a session counts once, by its own
     * rate, through MulticastManager::runningDemands(). A task with no host
     * gives 0. No dedupe: each task is one transfer.
     *
     * @return array<int>
     */
    public function runningDeployHostIDs(): array
    {
        return array_map(
            'intval',
            (array)Route::getIds(
                'task',
                [
                    'stateID' => self::getProgressState(),
                    'storagenodeID' => $this->get('id'),
                    'typeID' => TaskType::unicastDeployIDs()
                ],
                'hostID'
            )
        );
    }
    /**
     * The imaging bandwidth budget of this node, in Mbit/s (#2471).
     *
     * The admin's Imaging Bandwidth Budget when it is above 0. Else the link
     * speed of $dev that the node reports in status/bandwidth.php, which a
     * new FOGURLRequests fetches with a 5 second timeout: https first, then
     * http, because under the CLI self::$httpproto is always http and the
     * client follows no redirect. The fetch sends no credentials.
     *
     * The answer is cached per node and $dev: a speed above 0 for
     * BUDGET_CACHE_SECONDS, a 0 for BUDGET_MISS_CACHE_SECONDS.
     *
     * @param string $dev The interface the sender uses
     *                    (MulticastTask::getInterface()). An address, such as
     *                    an IPv6 literal, is not an interface name.
     *
     * @return int 0 when the budget is unknown: an old node that reports no
     *             speed, a failed fetch, a 401, bad JSON, or a $dev that is
     *             not a plain interface name.
     */
    public function imagingBudgetMbps(string $dev): int
    {
        $budget = (int)$this->get('imagingBudget');
        if ($budget > 0) {
            return $budget;
        }
        // An IPv6 session's interface is the node's address. It names no
        // sysfs entry, and it is not put in a URL.
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $dev)) {
            return 0;
        }
        $now = null === self::$now
            ? time()
            : (int)call_user_func(self::$now);
        $key = (int)$this->get('id') . '|' . $dev;
        $cached = self::$_budgetCache[$key] ?? null;
        if (null !== $cached && $now < $cached['until']) {
            return $cached['speed'];
        }
        $speed = $this->_fetchLinkSpeed($dev);
        self::$_budgetCache[$key] = [
            'speed' => $speed,
            'until' => $now + (
                $speed > 0
                ? self::BUDGET_CACHE_SECONDS
                : self::BUDGET_MISS_CACHE_SECONDS
            )
        ];
        return $speed;
    }
    /**
     * Fetches the link speed of $dev from this node's status/bandwidth.php.
     *
     * A new request object, so the shared self::$FOGURLRequests keeps its
     * own timeout.
     *
     * @param string $dev A plain interface name.
     *
     * @return int The speed in Mbit/s; 0 when no answer has one.
     */
    private function _fetchLinkSpeed(string $dev): int
    {
        /** @var FOGURLRequests $requests */
        $requests = null === self::$urlRequestsFactory
            ? new FOGURLRequests()
            : call_user_func(self::$urlRequestsFactory);
        foreach (['https', 'http'] as $proto) {
            $url = sprintf(
                '%s://%s/fog/status/bandwidth.php?dev=%s',
                $proto,
                // Bracket an IPv6 literal: URL host part.
                self::urlHost($this->get('ip')),
                rawurlencode($dev)
            );
            // No auth, no callback, no file: '' and false are "none".
            $response = $requests->process(
                $url,
                'GET',
                null,
                false,
                false,
                '',
                '',
                self::BUDGET_FETCH_TIMEOUT
            );
            $answer = json_decode((string)($response[0] ?? ''), true);
            // A failed fetch, a 401 page, bad JSON and an old node with no
            // speed key all try the next protocol, then give 0.
            if (is_array($answer)
                && array_key_exists('speed', $answer)
                && is_numeric($answer['speed'])
            ) {
                return max(0, (int)$answer['speed']);
            }
        }
        return 0;
    }
    /**
     * Whether this node pulls an image from its master over HTTPS (ADR 0046,
     * step 2).
     *
     * The master skips the FTP push of the image to this node when this is
     * true, the node's own replicator pulls it, and service/content.php
     * serves it to this node. All three ask pullEligible(), so they cannot
     * disagree. The facts are read from the database on each call, so a
     * long-lived caller sees a switch turned off at once.
     *
     * @param Image $image The image.
     *
     * @return bool
     */
    public function pullsImageOverHttps(Image $image): bool
    {
        return self::pullEligible(
            (int)$this->get('id'),
            (int)$image->get('id'),
            [ContentToken::class, 'rows']
        );
    }
    /**
     * The eligibility rule of an HTTPS pull. True when all hold:
     *
     *  - the node is enabled, is not a master, has pullHttps = 1, and its
     *    ip is an IP address, not a host name;
     *  - its group's master (groupMasterRow()) is enabled, has
     *    serveHttps = 1 and a non-empty tlsPin;
     *  - the image is enabled, toReplicate = 1, and associated with the
     *    node's group;
     *  - the image does not wait for data (imageDataState = 0): after a
     *    change of its imaging engine the files are not of its engine (#3690);
     *  - imageVerifications has a row for the master, the image and the
     *    image's current generation with ivState = 'verified'.
     *
     * @param int      $nodeID  The receiving node.
     * @param int      $imageID The image.
     * @param callable $rows    fn(string $sql, array $binds): array, as
     *                          ContentToken::rows().
     *
     * @return bool
     */
    public static function pullEligible(
        int $nodeID,
        int $imageID,
        callable $rows
    ): bool {
        $node = $rows(
            'SELECT `ngmIsEnabled`, `ngmIsMasterNode`, `ngmPullHttps`, '
            . '`ngmGroupID`, `ngmHostname` FROM `nfsGroupMembers` '
            . 'WHERE `ngmID` = :id',
            [':id' => $nodeID]
        )[0] ?? null;
        // A node registered by host name: the master refuses its every
        // request (ContentEndpoint::_nodeRequest() matches an IP literal),
        // so it keeps the FTP push instead of pulling nothing.
        if (null === $node
            || 1 !== (int)$node['ngmIsEnabled']
            || 1 === (int)$node['ngmIsMasterNode']
            || 1 !== (int)$node['ngmPullHttps']
            || !filter_var(trim((string)$node['ngmHostname']), FILTER_VALIDATE_IP)
        ) {
            return false;
        }
        $groupID = (int)$node['ngmGroupID'];
        $master = self::groupMasterRow($groupID, $rows);
        if (null === $master
            || 1 !== (int)$master['ngmServeHttps']
            || '' === trim((string)$master['ngmTlsPin'])
        ) {
            return false;
        }
        $image = $rows(
            'SELECT `imageEnabled`, `imageReplicate`, `imageGeneration`, '
            . '`imageDataState` FROM `images` WHERE `imageID` = :id',
            [':id' => $imageID]
        )[0] ?? null;
        if (null === $image
            || 1 !== (int)$image['imageEnabled']
            || 1 !== (int)$image['imageReplicate']
            || ImagingEngine::DATA_READY !== (int)$image['imageDataState']
        ) {
            return false;
        }
        $assoc = $rows(
            'SELECT `igaID` FROM `imageGroupAssoc` '
            . 'WHERE `igaImageID` = :image AND `igaStorageGroupID` = :group',
            [':image' => $imageID, ':group' => $groupID]
        );
        if (count($assoc) < 1) {
            return false;
        }
        $verified = $rows(
            'SELECT `ivID` FROM `imageVerifications` '
            . 'WHERE `ivImageID` = :image AND `ivNodeID` = :node '
            . 'AND `ivGeneration` = :gen AND `ivState` = \'verified\'',
            [
                ':image' => $imageID,
                ':node' => (int)$master['ngmID'],
                ':gen' => (int)$image['imageGeneration'],
            ]
        );
        return count($verified) > 0;
    }
    /**
     * Whether the stored node key moved since the edit page loaded.
     *
     * True only when the page sent a baseline for `key` and the stored key
     * no longer matches it. With no baseline (an old page, an API client)
     * there is nothing to compare, so it is false. Regenerate asks it: a
     * new key written over another admin's key can never match what they
     * set, so the save is refused, not offered as a resolvable conflict.
     *
     * @return bool
     */
    public function keyMovedSinceBaseline(): bool
    {
        return array_key_exists('key', $this->editBaseline)
            && !self::editHashMatches(
                $this->original['key'] ?? null,
                $this->editBaseline['key']
            );
    }
    /**
     * The master of a storage group: its enabled master record with the
     * lowest id. A group normally has one.
     *
     * @param int      $groupID The storage group.
     * @param callable $rows    fn(string $sql, array $binds): array.
     *
     * @return array|null ngmID, ngmHostname, ngmWebroot, ngmServeHttps and
     *                    ngmTlsPin; null when the group has no enabled master
     */
    public static function groupMasterRow(int $groupID, callable $rows): ?array
    {
        return $rows(
            'SELECT `ngmID`, `ngmHostname`, `ngmWebroot`, `ngmServeHttps`, '
            . '`ngmTlsPin` FROM `nfsGroupMembers` '
            . 'WHERE `ngmGroupID` = :group AND `ngmIsMasterNode` = \'1\' '
            . 'AND `ngmIsEnabled` = \'1\' ORDER BY `ngmID` LIMIT 1',
            [':group' => $groupID]
        )[0] ?? null;
    }
    /**
     * The ID of groupMasterRow(). It asks no node. A failed read throws.
     *
     * @param int $groupID The storage group.
     *
     * @return int|null
     */
    public static function groupMasterID(int $groupID): ?int
    {
        $master = self::groupMasterRow($groupID, static function (string $sql, array $binds): array {
            $statement = self::$DB->link()->prepare($sql);
            $statement->execute($binds);
            return $statement->fetchAll(\PDO::FETCH_ASSOC);
        });
        return null === $master ? null : (int)$master['ngmID'];
    }
    /**
     * The storage groups at a node's location: its own group, and each group
     * with a node at the same address and path. A failed read throws.
     *
     * @param string $type    'image' or 'snapin'
     * @param int    $groupId the node's group
     * @param string $ip      the node's address
     * @param string $path    the node's path for the type
     *
     * @return int[]
     */
    public static function groupsAt(string $type, int $groupId, string $ip, string $path): array
    {
        $nodePath = 'image' === $type ? 'ngmFTPPath' : 'ngmSnapinPath';
        $statement = self::$DB->link()->prepare(
            'SELECT DISTINCT `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmHostname` = :ip '
            . "AND REPLACE(TRIM(BOTH '/' FROM `$nodePath`), '//', '/') = :path"
        );
        $statement->execute([':ip' => $ip, ':path' => str_replace('//', '/', trim($path, '/'))]);
        return array_values(
            array_unique(array_merge([$groupId], array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN))))
        );
    }
    /**
     * The images or snapins at a node's location, the lowest id first.
     *
     * An item is there when it is on a group of groupsAt(). An item with no group row is on the
     * lowest group id. Every row counts: disabled, any site. A failed read
     * throws. The caller compares the paths in PHP, as plainPath() gives them.
     *
     * @param string $type    'image' or 'snapin'
     * @param int    $groupId the node's group
     * @param string $ip      the node's address
     * @param string $path    the node's path for the type
     * @param bool $collocatedGroups Include the other groups at the node's location.
     *
     * @return array rows of ['id' => int, 'name' => string, 'path' => string],
     *               the path as plainPath() gives it
     */
    public static function itemsAt(
        string $type,
        int $groupId,
        string $ip,
        string $path,
        bool $collocatedGroups = true
    ): array {
        list($table, $id, $name, $file, $assoc, $item, $group) = 'image' === $type
            ? ['images', 'imageID', 'imageName', 'imagePath', 'imageGroupAssoc', 'igaImageID', 'igaStorageGroupID']
            : ['snapins', 'sID', 'sName', 'sFilePath', 'snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID'];
        $on = "COALESCE(`a`.`$group`, (SELECT MIN(`ngID`) FROM `nfsGroups`))";
        $statement = self::$DB->link()->prepare(
            "SELECT DISTINCT `o`.`$id`, `o`.`$name`, `o`.`$file` FROM `$table` `o` "
            . "LEFT JOIN `$assoc` `a` ON `a`.`$item` = `o`.`$id` "
            . "WHERE $on IN (" . implode(',', $collocatedGroups ? self::groupsAt($type, $groupId, $ip, $path) : [$groupId]) . ') '
            . "ORDER BY `o`.`$id`"
        );
        $statement->execute();
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $rows[] = [
                'id' => (int)$row[0],
                'name' => (string)$row[1],
                'path' => self::plainPath((string)$row[2])
            ];
        }
        return $rows;
    }
    /**
     * Whether two node addresses are one machine (#3882).
     *
     * A name is resolved, and the extra addresses of a node (NodeAddress) are
     * its own too. All addresses of the server that asks are one machine, with
     * loopback: a hosts file can give its own name 127.0.1.1.
     *
     * Two addresses of another machine look like two machines, unless a record
     * with one of them has the other as an extra address.
     *
     * @param string        $one  a node's address or name, as stored
     * @param string        $two  the other one
     * @param callable|null $look host => [addresses of the name, extra addresses
     *                            of the nodes with that host], for a caller that
     *                            compares many. Null looks both up now.
     *
     * @throws \PDOException when the read fails, so the caller refuses
     *
     * @return bool|null null when nobody can tell: one does not resolve, or
     *                   one is known by IPv4 only and the other by IPv6 only
     */
    public static function sameMachine(string $one, string $two, ?callable $look = null): ?bool
    {
        if (0 === strcasecmp(self::canonicalIP($one), self::canonicalIP($two))) {
            return true;
        }
        $look = $look ?? static function (string $host): array {
            $extra = self::$DB->link()->prepare(
                'SELECT `naAddress` FROM `nodeAddresses`'
                . ' JOIN `nfsGroupMembers` ON `ngmID` = `naStorageNodeID` WHERE `ngmHostname` = ?'
            );
            $extra->execute([$host]);
            return [NetworkScopes::nodeAddresses(self::canonicalIP($host)), $extra->fetchAll(\PDO::FETCH_COLUMN)];
        };
        // One spelling, and an IPv4-mapped address is the IPv4 address in it.
        $binary = [NetworkScopes::class, 'addressBinary'];
        $known = [];
        $resolved = true;
        foreach ([$one, $two] as $host) {
            list($found, $extra) = $look($host);
            $resolved = $resolved && $found;
            $all = array_merge($found, $extra);
            $known[] = array_map('inet_ntop', array_filter(array_map($binary, $all)));
        }
        list($ones, $twos) = $known;
        $isHere = [FosTlsPin::class, 'ownsAddress'];
        if (array_intersect($ones, $twos)
            || (array_filter($ones, $isHere) && array_filter($twos, $isHere))
        ) {
            return true;
        }
        $family = [NodeAddress::class, 'familyOf'];
        return $resolved && array_intersect(array_map($family, $ones), array_map($family, $twos)) ? false : null;
    }
    /**
     * Whether a node can serve HTTPS (#4193).
     *
     * serveHttps is on by default, also for a NAS, which has no certificate.
     * ContentToken::nodeConnection() offers HTTPS only with a pin: the stored
     * one, or the live one of a node on this machine. The answer here is never
     * no where it can offer HTTPS, so a local node counts by its address, with
     * the same isLocalAddress(). On a storage node install the FOG server's own
     * node is not local and can have no stored pin, so there each node with
     * serveHttps counts.
     *
     * @param bool     $serveHttps the serveHttps of the node
     * @param string   $tlsPin     the stored tlsPin of the node
     * @param string[] $addresses  the resolved primary addresses of the node
     *                             (NetworkScopes::addressesByNode())
     *
     * @return bool
     */
    public static function canServeHttps(bool $serveHttps, string $tlsPin, array $addresses): bool
    {
        if (!$serveHttps) {
            return false;
        }
        return FosTlsPin::isPin($tlsPin)
            || [] !== array_filter($addresses, [FosTlsPin::class, 'isLocalAddress'])
            || FOGService::onStorageNodeInstall();
    }
    /**
     * Takes the locks for writing the files of an image: one for the image,
     * and one for the folder on the node, because two images can have one
     * path. A capture that lands, a pull that moves files and a WIM import
     * hold both, so none writes over another, in this storage group or in
     * another one.
     *
     * The folder lock is the last one: MySQL before 5.7.5 and MariaDB before
     * 10.0.2 keep only the last lock of a connection.
     *
     * @param int    $imageID The image.
     * @param string $ip      The address of the node.
     * @param string $folder  The full path of the folder.
     * @param int    $wait    Seconds to wait for both locks together.
     *
     * @return callable|null releases both; null when one is busy or the
     *                       database cannot lock
     */
    public static function lockImageFiles(int $imageID, string $ip, string $folder, int $wait): ?callable
    {
        $until = time() + $wait;
        $image = self::_lock('image|' . $imageID, $wait, true);
        if (null === $image) {
            return null;
        }
        $files = self::_lock(strtolower($ip) . '|' . self::plainPath($folder), max(0, $until - time()));
        if (null === $files) {
            $image();
            return null;
        }
        return static function () use ($image, $files) {
            $files();
            $image();
        };
    }
    /**
     * Takes the lock for the check whether two nodes are one disk (#4571).
     *
     * @param int $one  The ID of one node.
     * @param int $two  The ID of the other node.
     * @param int $wait Seconds to wait for it.
     *
     * @return callable|null as _lock()
     */
    public static function lockDiskCheck(int $one, int $two, int $wait): ?callable
    {
        return self::_lock('samedisk|' . min($one, $two) . '|' . max($one, $two), $wait, true);
    }
    /**
     * Would lockImageFiles() find one of its locks busy now? It takes no lock.
     *
     * @param int    $imageID The image.
     * @param string $ip      The address of the node.
     * @param string $folder  The full path of the folder.
     *
     * @return bool
     */
    public static function isImageFilesLocked(int $imageID, string $ip, string $folder): bool
    {
        $link = self::$DB->link();
        $look = $link->prepare('SELECT IS_FREE_LOCK(?), IS_FREE_LOCK(?)');
        $look->execute([
            self::_lockName(self::_mainDb($link) . '|image|' . $imageID),
            self::_lockName(strtolower($ip) . '|' . self::plainPath($folder))
        ]);
        $free = array_map('strval', $look->fetch(\PDO::FETCH_NUM));
        $look->closeCursor();
        return ['1', '1'] !== $free;
    }
    /** The name of a lock. It has 64 characters at the most. */
    private static function _lockName(string $key): string
    {
        return 'fog_landing_' . md5($key);
    }
    /**
     * Takes one lock, server-wide: the key names the database when it needs to.
     *
     * @param string $key  What it locks.
     * @param int    $wait Seconds to wait for it.
     * @param bool   $own  True for a key that is unique in this database only,
     *                     such as an ID.
     *
     * @return callable|null releases the lock; null when it is busy or the
     *                       database cannot lock. It keeps the connection that
     *                       has the lock, so a reconnect does not lose it.
     */
    private static function _lock(string $key, int $wait, bool $own = false): ?callable
    {
        $link = self::$DB->link();
        $got = null;
        $name = '';
        try {
            if ($own) {
                $key = self::_mainDb($link) . '|' . $key;
            }
            $name = self::_lockName($key);
            $lock = $link->prepare('SELECT GET_LOCK(:name, :wait)');
            $lock->execute([':name' => $name, ':wait' => $wait]);
            $got = $lock->fetchColumn();
            $lock->closeCursor();
        } catch (\Throwable $e) {
            self::logFault('Image file lock: ' . $e->getMessage());
        }
        // 0 is a timeout, NULL is a database that cannot lock.
        if ('1' !== (string)$got) {
            return null;
        }
        return static function () use ($link, $name) {
            try {
                $free = $link->prepare('SELECT RELEASE_LOCK(:name)');
                $free->execute([':name' => $name]);
                $free->closeCursor();
            } catch (\Throwable $e) {
                // The lock goes with the connection.
                unset($e);
            }
        };
    }
    /**
     * The name of the main database, on the main server and on a storage node,
     * which reads the views of its own database (ADR 0063).
     *
     * @param \PDO $link The connection.
     *
     * @return string
     */
    private static function _mainDb(\PDO $link): string
    {
        $db = (string)$link->query('SELECT DATABASE()')->fetchColumn();
        $main = NodeReadSchema::mainDb($db);
        if ($main === $db) {
            return $db;
        }
        // The name of a main database can end like one of a node, so ask what
        // is in it: a node database has views only.
        $type = $link->query(
            'SELECT `TABLE_TYPE` FROM `information_schema`.`TABLES`'
            . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'images'"
        )->fetchColumn();
        return 'VIEW' === $type ? $main : $db;
    }
    /**
     * A stored or queued path in one spelling, to ask whether two paths can
     * name the same file: no slash around it, no doubled slash, no '.' part,
     * and in lower case. A node's disk can ignore letter case (SMB, exFAT),
     * and a delete that keeps too much is safer than one that keeps too
     * little. Never use the answer as a path on the disk.
     *
     * @param string $path the path
     *
     * @return string
     */
    public static function plainPath(string $path): string
    {
        return mb_strtolower(implode('/', self::pathParts($path)), 'UTF-8');
    }
    /**
     * The folder names of a stored path, as plainPath() counts them, with
     * their letter case.
     *
     * @param string $path the path
     *
     * @return string[]
     */
    public static function pathParts(string $path): array
    {
        return array_values(array_diff(explode('/', str_replace('\\', '/', trim($path))), ['', '.']));
    }
}
