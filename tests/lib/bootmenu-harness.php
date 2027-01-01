<?php
/**
 * A stub FOG runtime just large enough to render IpxeBootMenu's iPXE output.
 *
 * IpxeBootMenu extends FOGBase and reaches storage only through FOGBase's statics
 * and the Route facade, so replacing those two replaces the entire world it
 * can see. Nothing here talks to MySQL, the network, or the filesystem outside
 * a caller-supplied FOG_WEB_DIR, which is what lets the boot menu be rendered
 * byte-for-byte in a test.
 *
 * Fidelity notes -- these are the places where a lazy stub would silently
 * produce the wrong golden file:
 *
 * 1. getSetting() has two shapes. A string key returns one value or null; an
 *    array of keys returns one entry per key IN THE ORDER ASKED FOR, null for
 *    a row that does not exist. IpxeBootMenu destructures the array form
 *    positionally with list(), so both the ordering and the never-skip rule
 *    are load-bearing. The stub reproduces them, and additionally throws on a
 *    key with no fixture: silently returning null for an unknown setting would
 *    bake a plausible-looking but wrong golden file.
 * 2. Route::getList() hands back objects with PUBLIC PROPERTIES ($Menu->name,
 *    $StorageNode->ip), not get()-style models. RouteItem below is that shape;
 *    using a get() model instead would fatal inside _menuItem().
 * 3. fastmerge() and arrayInsertAfter() are copied verbatim from FOGBase --
 *    fastmerge's numeric-vs-string key handling decides menu line ordering.
 * 4. resolveHostname() never does DNS. A test that resolves a name is a test
 *    that fails on an airplane.
 *
 * Everything lives in namespace FOG because bootmenu.class.php does; the
 * class_alias at the foot of that file then re-exports IpxeBootMenu globally
 * exactly as it does in production.
 *
 * Not a mock framework by design: the house style is a plain PHP script with
 * an exit status, discovered by tests/run-all.sh.
 */

namespace FOG;

// The one real class the menu needs (#198). It is pure -- no base class,
// no globals, no database -- so the real file loads where everything else
// here is a stub. The stubbed FOGBase is untouched by it.
require_once dirname(__DIR__, 2) . '/packages/web/src/Base/SmbiosIdentity.php';
// service/hostinfo.php's merge block calls it (#2193). Its forTask() and
// normalize() are pure too; only recordChange() needs the runtime, and the
// merge block never calls it.
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/DebugSshKeys.php';
// The boot menu's display order (#2200). Pure, so IpxeBootMenu sorts with the
// real rule here, not a copy of it.
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/PxeMenuOrder.php';

// The one builder of the verification rows the real DeployPolicy reads (#2429).
require_once __DIR__ . '/verify-rows.php';

if (!defined('DS')) {
    define('DS', DIRECTORY_SEPARATOR);
}

/*
 * Route rows are plain stdClass objects, created with (object)[...].
 *
 * Not a class with __get: IpxeBootMenu::generateIpxeItems() builds its iPXE
 * output by iterating the row -- foreach ($object as $property => $value) --
 * which only sees genuinely public properties. A row backed by a private
 * array with an accessor iterates as empty, so every `set hostname ...` line
 * would silently vanish from the golden file and the host-info block would
 * look correctly empty rather than broken.
 */

/**
 * Generic record stub standing in for a FOGController model.
 */
class StubModel
{
    /**
     * Backing field data.
     *
     * @var array
     */
    protected $data = [];
    /**
     * Instantiates the record.
     *
     * Deliberately untyped. FOGController accepts either an id or a field
     * array, and callers now reach these stubs through a plain `new` rather
     * than through the harness's getClass() switch, which used to do the
     * `(array)` cast on the way past. Doing it here keeps what the switch
     * produced rather than making every call site match the stub.
     *
     * @param mixed $data the field data, or the id
     */
    public function __construct($data = [])
    {
        $this->data = (array)$data;
    }
    /**
     * A record is valid when it carries a non-zero id.
     *
     * @return bool
     */
    public function isValid()
    {
        return !empty($this->data['id']);
    }
    /**
     * Reads a field.
     *
     * @param string $key the field to read
     *
     * @return mixed
     */
    public function get($key = '')
    {
        if ('' === $key) {
            return $this->data;
        }
        return array_key_exists($key, $this->data) ? $this->data[$key] : '';
    }
    /**
     * Writes a field.
     *
     * @param string $key   the field to write
     * @param mixed  $value the value to write
     *
     * @return self
     */
    public function set($key, $value)
    {
        $this->data[$key] = $value;
        return $this;
    }
    /**
     * Persistence is a no-op; nothing here has a database.
     *
     * @return bool
     */
    public function save()
    {
        return true;
    }
    /**
     * Destruction is a no-op.
     *
     * @return bool
     */
    public function destroy()
    {
        return true;
    }
    /**
     * Property reads mirror get(), because 1.6 code freely uses both.
     *
     * @param string $name the field
     *
     * @return mixed
     */
    public function __get($name)
    {
        return $this->get($name);
    }
}

/**
 * Database stub: nothing here has a database, so no query fails.
 */
class PDODB
{
    /**
     * The count of failed queries, as the real class declares it.
     *
     * @var int
     */
    public static $failedQueries = 0;
}

/**
 * MAC list stub. IpxeBootMenu stringifies this when logging the request.
 */
class StubMac extends StubModel
{
    /**
     * Renders the MAC as IpxeBootMenu expects.
     *
     * @return string
     */
    public function __toString()
    {
        return (string)$this->get('mac');
    }
    /**
     * Imaging-ignore flag, read only on the tasking path.
     *
     * @return bool
     */
    public function isImageIgnored()
    {
        return (bool)$this->get('ignored');
    }
    /**
     * Whether the MAC waits for approval, read only on the tasking path.
     *
     * @return bool
     */
    public function isPending()
    {
        return (bool)$this->get('pending');
    }
}

/**
 * Task stub. The rendering scenarios use invalid tasks so getTasking()
 * falls through to printDefault(), which is where the menu is built.
 */
class StubTask extends StubModel
{
    /**
     * How many times a render saved a task (#2991).
     *
     * @var int
     */
    public static $saves = 0;
    /**
     * What save() returns: a scenario sets false to make a save fail.
     *
     * @var bool
     */
    public static $saveResult = true;
    /**
     * Counts the save; there is still no database.
     *
     * @return bool
     */
    public function save()
    {
        self::$saves++;
        return self::$saveResult;
    }
    /**
     * Whether this is a snapin-only tasking.
     *
     * @return bool
     */
    public function isSnapinTasking()
    {
        return (bool)$this->get('snapin');
    }
    /**
     * Whether the task itself is a capture.
     *
     * Separate from TaskType::isCapture() on purpose -- getTasking() consults
     * both, and a scenario needs to be able to disagree between them to reach
     * the getMasterStorageNode() branch.
     *
     * @return bool
     */
    public function isCapture()
    {
        return (bool)$this->get('capture');
    }
    /**
     * Whether the task is a debug task: a scenario switch, as isCapture() is.
     *
     * Which tasks count is the real model's rule, and
     * tests/debug-ssh-keys.test.php checks it on the real classes. A
     * scenario here only says yes or no (#2193).
     *
     * @return bool
     */
    public function isDebug()
    {
        return (bool)$this->get('debug');
    }
    /**
     * Returns the task's type.
     *
     * @return TaskType
     */
    public function getTaskType()
    {
        return new TaskType((array)($this->data['tasktype'] ?? []));
    }
    /**
     * Returns the image being deployed or captured.
     *
     * @return BootMenuImageStub
     */
    public function getImage()
    {
        // The task's imageID names an image a scenario listed, as the real
        // task loads its image by that column.
        $imageID = $this->data['imageID'] ?? null;
        if (null !== $imageID && isset(Route::$rows['imagesbyid'][$imageID])) {
            return new BootMenuImageStub($imageID);
        }
        return new BootMenuImageStub((array)($this->data['image'] ?? []));
    }
    /**
     * Returns the node the task records: the one its storagenodeID names.
     *
     * @return StorageNode
     */
    public function getStorageNode()
    {
        return new StorageNode($this->get('storagenodeID'));
    }
}

/**
 * The Task that the menu makes itself: falseTasking() hands an unsaved one
 * that holds the node to the transport test (#3576).
 */
class Task extends StubTask
{
}

/**
 * Task type stub.
 *
 * The four is*() predicates are what steer getTasking(): whether an init is
 * needed at all, whether a storage node is resolved as master or optimal, and
 * whether the multicast session lookup runs.
 */
class TaskType extends StubModel
{
    /**
     * The ids verifyCreds() and getTasking() name, as the real model declares
     * them.
     */
    const DEPLOY = 1;
    const CAPTURE = 2;
    const DEBUG = 3;
    const MEMTEST = 4;
    const MULTICAST = 8;
    const DEPLOY_NO_SNAPINS = 17;
    const FIRMWARE_INVENTORY = 29;
    const FIRMWARE_UPDATE = 30;
    const DBX_UPDATE = 32;
    /**
     * The names of the task types falseTasking() builds by id.
     *
     * @var array
     */
    private static $_names = [1 => 'Deploy', 8 => 'Multicast'];
    /**
     * Instantiates the type. `new TaskType(1)` is an id, and the real model
     * loads its name from the row; here the id selects the name.
     *
     * @param mixed $data the field data, or the id
     */
    public function __construct($data = [])
    {
        parent::__construct($data);
        if (is_int($data) && isset(self::$_names[$data])) {
            $this->data['id'] = $data;
            $this->data['name'] = self::$_names[$data];
        }
    }
    /**
     * Whether the type images a disk.
     *
     * @return bool
     */
    public function isImagingTask()
    {
        return (bool)$this->get('imaging');
    }
    /**
     * Whether the type is multicast.
     *
     * @return bool
     */
    public function isMulticast()
    {
        return (bool)$this->get('multicast');
    }
    /**
     * Whether the type needs FOS booted.
     *
     * @return bool
     */
    public function isInitNeededTasking()
    {
        return (bool)$this->get('initneeded');
    }
    /**
     * Whether the type captures rather than deploys.
     *
     * @return bool
     */
    public function isCapture()
    {
        return (bool)$this->get('capture');
    }
    /**
     * Whether the type deploys: an imaging type that does not capture. A
     * scenario switch, like the others (#2354: diskcheck= is for a deploy).
     *
     * @return bool
     */
    public function isDeploy()
    {
        return $this->isImagingTask() && !$this->isCapture();
    }
    /**
     * Whether the type is a debug type: a scenario switch, as
     * StubTask::isDebug() is (#2193).
     *
     * @return bool
     */
    public function isDebug()
    {
        return (bool)$this->get('debug');
    }
}

/**
 * Image stub, with the two type lookups getTasking() chains through.
 */
class BootMenuImageStub extends StubModel
{
    /**
     * Instantiates the image from its fields, or from an id a scenario named
     * in Route::$rows['imagesbyid'].
     *
     * @param mixed $data the field data, or the id
     */
    public function __construct($data = [])
    {
        if (is_scalar($data) && isset(Route::$rows['imagesbyid'][$data])) {
            $data = Route::$rows['imagesbyid'][$data] + ['id' => $data];
        }
        parent::__construct($data);
    }
    /**
     * Returns the OS the image is for, with the family schema step 458
     * seeds for that osID (windows 1-7 and 9-11, macos 8, linux 50 and 51,
     * other 99).
     *
     * An image with no osID gets an OS with no id, as the real
     * Image::getOS() does for an image whose osID matches no row. The
     * family of an unlisted id is 'other', the column default.
     *
     * This table mirrors schema step 458's backfill.
     * tests/schema-458-os-family-db.test.php is the gate for the real
     * mapping.
     *
     * @return StubModel
     */
    public function getOS()
    {
        $osid = (int)$this->get('osID');
        if ($osid < 1) {
            return new StubModel([]);
        }
        if (in_array($osid, [1, 2, 3, 4, 5, 6, 7, 9, 10, 11], true)) {
            $family = 'windows';
        } elseif (8 === $osid) {
            $family = 'macos';
        } elseif (in_array($osid, [50, 51], true)) {
            $family = 'linux';
        } else {
            $family = 'other';
        }
        return new StubModel(['id' => $osid, 'family' => $family]);
    }
    /**
     * Mirrors Image::getOSFamily(): empty when the image has no valid OS.
     *
     * @return string
     */
    public function getOSFamily()
    {
        $OS = $this->getOS();
        return $OS->isValid() ? $OS->get('family') : '';
    }
    /**
     * Returns the image type (mps, mpa, n).
     *
     * @return StubModel
     */
    public function getImageType()
    {
        return new StubModel(['id' => 1, 'type' => $this->get('imagetype')]);
    }
    /**
     * Returns the partition type (all, mbr, ...).
     *
     * A string, not an object: the real Image::getPartitionType() is
     * getImagePartitionType()->get('type'), and getTasking() concatenates the
     * result straight into imgPartitionType=. Returning an object here makes
     * the render die with "could not be converted to string", which is how
     * this was found.
     *
     * @return string
     */
    public function getPartitionType()
    {
        return (string)$this->get('partitiontype');
    }
    /**
     * Returns the group a deploy reads from.
     *
     * @return StorageGroup
     */
    public function getStorageGroup()
    {
        return new StorageGroup(
            ['id' => (int)($this->data['primaryGroupID'] ?? 1), 'name' => 'default']
        );
    }
    /**
     * Returns the group a capture writes to.
     *
     * @return StorageGroup
     */
    public function getPrimaryStorageGroup()
    {
        return new StorageGroup(
            [
                'id' => (int)($this->data['primaryGroupID'] ?? 1),
                'name' => 'default',
                'primary' => true,
            ]
        );
    }
}

class_alias(BootMenuImageStub::class, 'FOG\\Items\\Image');

/**
 * Storage group stub.
 *
 * Both getters return the same node deliberately: which one getTasking()
 * calls is the behavior under test, and the golden shows it through the
 * storage= argument rather than through the node's identity.
 */
/**
 * The unlock key sequence a menu offers.
 *
 * Carried the harness's getClass() switch until IpxeBootMenu stopped going
 * through it; the field values are that arm's, unchanged, because the golden
 * file records the ascii code this emits.
 */
class KeySequence extends StubModel
{
    /**
     * Instantiates the sequence.
     *
     * @param string $seq the configured sequence name
     */
    public function __construct($seq = '')
    {
        $seq = trim((string)$seq);
        parent::__construct(
            '' === $seq
                ? []
                : ['id' => 1, 'ascii' => '0x1b', 'name' => $seq]
        );
    }
}
/**
 * A custom iPXE record, looked up by id.
 *
 * Same provenance as KeySequence above: this is the getClass() switch's arm
 * as a class, so stub-buckets.php can alias it to FOG\Items\Ipxe.
 */
class Ipxe extends StubModel
{
    /**
     * Instantiates the record.
     *
     * @param int $id the record id
     */
    public function __construct($id = 0)
    {
        parent::__construct(['id' => (int)$id]);
    }
}
class StorageGroup extends StubModel
{
    /**
     * Takes the fields, or a group id as the real model does.
     *
     * @param mixed $data the field data, or the group id
     */
    public function __construct($data = [])
    {
        parent::__construct(is_scalar($data) ? ['id' => (int)$data] : $data);
    }
    /**
     * The node ids each group finds eligible for a scope's node, as a
     * scenario sets them: group id => [node ids]. A group with no entry
     * finds none eligible.
     *
     * @var array
     */
    public static $eligible = [];
    /**
     * The scope's node, when this group finds it eligible. The rule itself
     * (enabled and online) is tests/network-scope-storage-node.test.php's.
     *
     * @param int $nodeID the node id
     *
     * @return StorageNode|null
     */
    public function preferredNode(int $nodeID)
    {
        $ids = self::$eligible[(int)$this->get('id')] ?? [];
        return in_array($nodeID, $ids, true) ? new StorageNode($nodeID) : null;
    }
    /** @var int[] The nodes that a hook got from a pick without the image. */
    public static $groupPicks = [];
    /** The rule is tests/deploy-pool-admission-db.test.php's. */
    public static function repick($node, int $imageID)
    {
        $id = (int)$node->get('id');
        return !in_array($id, self::$groupPicks, true) || StoragePaths::servableNodes($imageID, [$id])
            ? $node
            : (new self($node->getStorageGroup()->get('id')))->getOptimalStorageNode($imageID);
    }
    /**
     * The node a deploy reads from.
     *
     * @return StorageNode
     */
    public function getOptimalStorageNode($imageID = null)
    {
        self::$picked[] = 'optimal:' . (null === $imageID ? 'none' : $imageID)
            . '@group' . (int)$this->get('id');
        if (null !== $imageID && null !== self::$optimalRefusal) {
            throw new \FOG\Exception\DeployRefused(self::$optimalRefusal);
        }
        return new StorageNode(1);
    }
    /**
     * The refusal getOptimalStorageNode() throws for a deploy, as Require
     * Verified does when no node of the group is verified (#3323); null
     * picks node 1.
     *
     * @var string|null
     */
    public static $optimalRefusal = null;
    /**
     * The deploy node ids of every group.
     *
     * @var int[]
     */
    public static $deployNodes = [1];
    /**
     * The nodes a deploy may read from.
     *
     * @return int[]
     */
    public function deployNodeIDs()
    {
        return self::$deployNodes;
    }
    /**
     * The node a capture writes to.
     *
     * @return StorageNode
     */
    public function getMasterStorageNode()
    {
        self::$picked[] = 'master@group' . (int)$this->get('id');
        return new StorageNode((int)(self::$masters[(int)$this->get('id')] ?? 1));
    }
    /**
     * The master node of each group as a scenario sets it: group id => node
     * id. A group with no entry has node 1 as its master.
     *
     * @var array
     */
    public static $masters = [];
    /**
     * Each pick, in order: 'optimal:<image id or none>@group<id>' or
     * 'master@group<id>'. A scenario reads it to see which getter ran.
     *
     * @var array
     */
    public static $picked = [];
    /**
     * The node id getOverflowNode() answers with; null keeps the node.
     *
     * @var int|null
     */
    public static $overflowTo = null;
    /**
     * The node ids getOverflowNode() was asked about, in order.
     *
     * @var array
     */
    public static $overflowAsked = [];
    /**
     * The image id the last getOverflowNode() call was given (#2429).
     *
     * @var int|null
     */
    public static $overflowImage = null;
    /**
     * The node's literal per IP family (#2152), as a scenario sets it:
     * family => literal. A family with no entry has no address (''). Read
     * by the FOGBase::nodeAddressForFamily() fixture below.
     *
     * @var array
     */
    public static $familyAddresses = [];
    /**
     * The node's literal per family for one node (#2892): node id =>
     * family => literal. A node with an entry here is answered from it
     * and not from $familyAddresses.
     *
     * @var array
     */
    public static $nodeFamilyAddresses = [];
    /**
     * The node to move an over-capacity deploy to.
     *
     * @param StorageNode $StorageNode the node the host would use
     * @param int         $hostID      the host asking
     *
     * @return StorageNode|null
     */
    public function getOverflowNode($StorageNode, $hostID, $imageID = null)
    {
        self::$overflowAsked[] = $StorageNode->get('id');
        self::$overflowImage = $imageID;
        return self::$overflowTo ? new StorageNode(self::$overflowTo) : null;
    }
}

/**
 * The database handle the REAL FOG\Util\DeployPolicy reads (#2429).
 *
 * The harness runs the real policy: its mode comes from the stub
 * FOGBase::getSetting(), and its one data source, the verification query of
 * DeployPolicy::nodeStates(), is answered here. A node in `$verified` has a
 * row verified at the image's current generation (3); any other node has no
 * row. Each query's node ids are recorded, so a test sees which nodes the
 * policy was asked about, and that Off asks about none.
 */
class VerifyDb extends \VerifiedSetDb
{
    /**
     * The firmwareDecision rows a scenario sets (#2457, phase 3): fdGuid,
     * fdVersion and fdState. FirmwareApproval::decisionRows() reads them.
     *
     * @var array
     */
    public static $firmwareRows = [];
    /**
     * The rows of the last firmwareDecision query, or null.
     *
     * @var array|null
     */
    private $_firmware = null;
    /**
     * The hwmFirmwarePolicy of the host's model (#2651), or null for a host
     * with no model. FirmwareApproval::modeForHost() reads it.
     *
     * @var string|null
     */
    public static $firmwarePolicy = null;
    /**
     * Whether the modeForHost() read throws.
     *
     * @var bool
     */
    public static $firmwarePolicyThrows = false;
    /**
     * The hostHardwareModelManual flag of the host. modeForHost() must not
     * read it (ADR 0057): a read that names it gets no row for a pinned host.
     *
     * @var int
     */
    public static $firmwareManual = 0;
    /**
     * Whether ContentToken::nodeOffer()'s verified-copy read throws.
     *
     * @var bool
     */
    public static $offerThrows = false;
    /** @var int[] Nodes for which the open verification query finds work. */
    public static $openVerifyNodes = [];
    /**
     * How many model images are offered (#3584).
     *
     * @var int
     */
    public static $modelImages = 0;
    /**
     * The one value of the last count query, or null.
     *
     * @var int|null
     */
    private $_count = null;
    /**
     * Answers a firmwareDecision query and the model policy query itself;
     * any other goes to the policy.
     *
     * @param string $sql   The statement.
     * @param array  $flags Unused.
     * @param array  $binds The bound values.
     *
     * @return static
     */
    public function query($sql, $flags = [], $binds = [])
    {
        $this->_count = null;
        if (false !== strpos((string)$sql, '`hardwareModelImageAssoc`')) {
            $this->_count = self::$modelImages;
            return $this;
        }
        if (false !== strpos((string)$sql, '`hwmFirmwarePolicy`')) {
            if (self::$firmwarePolicyThrows) {
                throw new \PDOException('policy read failed');
            }
            if (false !== stripos((string)$sql, 'Manual') && self::$firmwareManual) {
                $this->_firmware = [];
                return $this;
            }
            $this->_firmware = [['hwmFirmwarePolicy' => self::$firmwarePolicy]];
            return $this;
        }
        if (false !== strpos((string)$sql, '`firmwareDecision`')) {
            $this->_firmware = self::$firmwareRows;
            return $this;
        }
        // ContentToken::nodeOffer()'s verified-copy read for one node
        // (#3029 U2): a row when the node is in `$verified`. `$offerThrows`
        // makes the read fail.
        if (array_key_exists(':node', (array)$binds)
            && false !== strpos((string)$sql, '`imageVerifications`')
        ) {
            if (self::$offerThrows) {
                throw new \PDOException('verification read failed');
            }
            $nodes = isset($binds[':pending']) ? self::$openVerifyNodes : self::$verified;
            $this->_firmware = in_array((int)$binds[':node'], array_map('intval', $nodes), true)
                ? [['ivID' => 1]]
                : [];
            return $this;
        }
        $this->_firmware = null;
        return parent::query($sql, $flags, $binds);
    }
    /**
     * The rows of the last query.
     *
     * @return array|int
     */
    public function get()
    {
        if (null !== $this->_count) {
            return $this->_count;
        }
        return null !== $this->_firmware ? $this->_firmware : parent::get();
    }
    /**
     * The PDO handle, for the reads of the hardware models (#4477).
     *
     * @return ModelCatalogLink
     */
    public function link()
    {
        return new ModelCatalogLink();
    }
}
/**
 * Answers the hardware model reads with the rows of a scenario (#4477). It is
 * the handle and the statement in one, and it knows the hardware tables only.
 */
class ModelCatalogLink
{
    /**
     * The rows, by table.
     *
     * @var array
     */
    public static $tables = [];
    /**
     * Whether a read fails.
     *
     * @var bool
     */
    public static $throws = false;
    /**
     * The table of each read, in order.
     *
     * @var string[]
     */
    public static $reads = [];
    /**
     * The faults that the render logged.
     *
     * @var string[]
     */
    public static $faults = [];
    /**
     * The rows of this statement.
     *
     * @var array
     */
    private $_rows = [];
    /**
     * Prepares a read.
     *
     * @param string $sql the SELECT
     *
     * @throws \Exception on another read, or when the scenario asks for it
     *
     * @return self
     */
    public function prepare($sql)
    {
        if (self::$throws) {
            throw new \PDOException('model read failed');
        }
        if (1 !== preg_match('/ FROM `(hardware(?:Models|ModelRules|Manufacturers|ManufacturerAliases))`/', $sql, $m)) {
            throw new \Exception("harness: no fixture for the read: $sql");
        }
        self::$reads[] = $m[1];
        $this->_rows = (array)(self::$tables[$m[1]] ?? []);
        if (false !== strpos($sql, '`hwmIpxeDriver` = 1')) {
            $this->_rows = array_values(array_filter($this->_rows, static function (array $row): bool {
                return 1 === $row['hwmIpxeDriver'];
            }));
        }
        return $this;
    }
    /**
     * Runs the read.
     *
     * @return bool
     */
    public function execute()
    {
        return true;
    }
    /**
     * The rows: whole, or the first column of each.
     *
     * @param int $mode a PDO fetch mode
     *
     * @return array
     */
    public function fetchAll($mode)
    {
        return \PDO::FETCH_COLUMN === $mode
            ? array_map(static function (array $row) {
                return reset($row);
            }, $this->_rows)
            : $this->_rows;
    }
    /**
     * Ends the read.
     *
     * @return void
     */
    public function closeCursor()
    {
    }
}
/**
 * What the site child stand-ins of MulticastSession record and answer (#2892).
 *
 * Separate from MulticastSession: other tests declare a stub of that name,
 * and PHPStan reads tests/ as one program.
 */
class SiteChildLedger
{
    /**
     * The nodes that hold a child of the parent, as a scenario sets them.
     *
     * @var array
     */
    public static $heldNodes = [];
    /**
     * The child childFor() returns, or null to refuse.
     *
     * @var array|null
     */
    public static $childFixture = null;
    /**
     * Every childFor() call: [parent id, node id, group id].
     *
     * @var array
     */
    public static $childCalls = [];
    /**
     * Every child event, in order: each moveTask() call as [task id, parent
     * id, child id], and each cancel as ['cancel', child id].
     *
     * @var array
     */
    public static $childEvents = [];
    /**
     * Whether moveTask() reports a failure.
     *
     * @var bool
     */
    public static $moveFails = false;
    /**
     * The site node fields of a session, as a scenario's association row
     * names them. A row that names none gives a plain session.
     *
     * @param array $row the association row
     *
     * @return array
     */
    public static function siteFields(array $row)
    {
        $out = [];
        foreach (['parentID', 'nodeID', 'sessclients', 'storagegroupID', 'windowClosed'] as $key) {
            if (isset($row[$key])) {
                $out[$key] = $row[$key];
            }
        }
        return $out;
    }
}

/**
 * Multicast session stub.
 */
class MulticastSession extends StubModel implements \JsonSerializable
{
    public function archiveGeneration(): ?int
    {
        return $this->data['archiveGeneration'] ?? null;
    }

    /**
     * The fields, so that a printed task argument names its session.
     *
     * @return array
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return $this->data;
    }

    /**
     * The scenario's archived sessions of one name.
     *
     * @param string $name the name
     *
     * @return MulticastSession[]
     */
    public static function liveArchivedByName(string $name): array
    {
        $found = [];
        foreach (Route::getList('multicastsession', ['name' => $name]) as $row) {
            $session = new self($row->id);
            if (null !== $session->archiveGeneration()) {
                $found[] = $session;
            }
        }
        return $found;
    }

    /**
     * Instantiates the session from its fields, or from the msID of a fixture
     * association row.
     *
     * @param mixed $data the field data, or the session id
     */
    public function __construct($data = [])
    {
        if (is_scalar($data)) {
            foreach ((array)(Route::$rows['multicastsessionassociation'] ?? []) as $assoc) {
                if (($assoc->msID ?? null) == $data) {
                    $data = [
                        'id' => $assoc->msID,
                        'image' => $assoc->image ?? '',
                        'port' => $assoc->port ?? '',
                        'maxwait' => $assoc->maxwait ?? '',
                        'family' => $assoc->family ?? 0,
                        'name' => $assoc->name ?? '',
                        'imageRow' => (array)($assoc->imageRow ?? []),
                        'archiveGeneration' => $assoc->archiveGeneration ?? null,
                    ] + SiteChildLedger::siteFields((array)$assoc);
                    break;
                }
            }
        }
        parent::__construct($data);
    }
    /**
     * A session the scenario lists can be joined (#2641).
     *
     * @return bool
     */
    public function isJoinable()
    {
        return true;
    }
    /**
     * These scenarios have no sites (#3535).
     *
     * @param int $sessionID the session
     * @param int $hostID    the host
     *
     * @return bool
     */
    public static function acceptsHost($sessionID, $hostID)
    {
        return true;
    }
    /**
     * The parent's window (#2892): open unless the scenario closes it.
     *
     * @return bool
     */
    public function windowIsOpen(): bool
    {
        return empty($this->data['windowClosed']);
    }
    /**
     * The site node that sends the session (#2892), as the real model reads it.
     *
     * @return StorageNode|null
     */
    public function siteNode(): ?StorageNode
    {
        $nodeID = (int)$this->get('nodeID');
        if ($nodeID < 1) {
            return null;
        }
        $Node = new StorageNode($nodeID);
        return $Node->isValid() && 1 === (int)$Node->get('isEnabled')
            ? $Node
            : null;
    }
    /**
     * Is the session pinned to a site node (#2892)? The real rule.
     *
     * @return bool
     */
    public function isPinned(): bool
    {
        return (int)$this->get('nodeID') > 0;
    }
    /**
     * Does the session run without the rendezvous address? The real rule.
     *
     * @return bool
     */
    public function skipsRendezvous(): bool
    {
        if (!$this->isPinned()) {
            return false;
        }
        if ((int)$this->get('parentID') > 0) {
            return true;
        }
        $Node = new StorageNode((int)$this->get('nodeID'));
        return 1 !== (int)$Node->get('isMaster')
            || (int)$Node->get('storagegroupID') !== (int)$this->get('storagegroupID');
    }
    /**
     * The nodes that hold a child (#2892).
     *
     * @param int $parentID the parent
     *
     * @return array
     */
    public static function childNodeIDs(int $parentID): array
    {
        return SiteChildLedger::$heldNodes;
    }
    /**
     * The child for a node: the scenario's, or null for a refusal.
     *
     * @param MulticastSession $parent the parent
     * @param StorageNode      $node   the site node
     * @param StorageGroup     $group  its group
     *
     * @return MulticastSession|null
     */
    public static function childFor($parent, $node, $group, int $taskID = 0)
    {
        SiteChildLedger::$childCalls[] = [
            (int)$parent->get('id'),
            (int)$node->get('id'),
            (int)$group->get('id'),
        ];
        if (null === SiteChildLedger::$childFixture) {
            return null;
        }
        $Child = new self(
            SiteChildLedger::$childFixture + [
                'id' => 77,
                'image' => $parent->get('image'),
                'port' => 53100,
                'maxwait' => $parent->get('maxwait'),
                'family' => $parent->get('family'),
                'parentID' => (int)$parent->get('id'),
                'nodeID' => (int)$node->get('id'),
                'storagegroupID' => (int)$group->get('id'),
                'imageRow' => (array)($parent->get('imageRow') ?: []),
            ]
        );
        // The real childFor() moves the task in itself, under its lock.
        if ($taskID > 0 && !self::moveTask($taskID, (int)$parent->get('id'), (int)$Child->get('id'))) {
            // The harness child holds no task, so it is canceled (cancel()
            // records the same event; it is not called here because PHPStan
            // reads another test's stand-in of this class first).
            SiteChildLedger::$childEvents[] = ['cancel', (int)$Child->get('id')];
            return null;
        }
        return $Child;
    }
    /**
     * Moves a task into the child (#2892), as a scenario allows.
     *
     * @param int $taskID   the task
     * @param int $parentID the parent
     * @param int $childID  the child
     *
     * @return bool
     */
    public static function moveTask(int $taskID, int $parentID, int $childID): bool
    {
        SiteChildLedger::$childEvents[] = [$taskID, $parentID, $childID];
        return !SiteChildLedger::$moveFails;
    }
    /**
     * The ids of the tasks in the session: none in the harness.
     *
     * @return array
     */
    public function getAssociatedTaskIDs()
    {
        return [];
    }
    /**
     * Records a cancel (#2892).
     *
     * @return void
     */
    public function cancel()
    {
        SiteChildLedger::$childEvents[] = ['cancel', (int)$this->get('id')];
    }
    /**
     * The minutes FOS waits for a sender.
     *
     * @return int
     */
    public function maxwaitMinutes()
    {
        return (int)$this->get('maxwait');
    }
    /**
     * The image the session streams, from the scenario's image fields.
     *
     * @return BootMenuImageStub
     */
    public function getImage()
    {
        return (new StubTask(['image' => $this->data['imageRow'] ?? []]))
            ->getImage();
    }
}

/**
 * Multicast session association stub, looked up by id from the fixture rows.
 */
class MulticastSessionAssociation extends StubModel
{
    /**
     * Looks the association up by id.
     *
     * @param int $id the association id
     */
    public function __construct($id = 0)
    {
        $found = [];
        foreach ((array)(Route::$rows['multicastsessionassociation'] ?? []) as $assoc) {
            if (($assoc->id ?? null) == $id) {
                $found = (array)$assoc;
                break;
            }
        }
        parent::__construct($found);
    }
    /**
     * Returns the session this association points at.
     *
     * @return MulticastSession
     */
    public function getMulticastSession()
    {
        return new MulticastSession(
            [
                'id' => $this->get('msID'),
                'image' => $this->get('image'),
                'port' => $this->get('port'),
                'maxwait' => $this->get('maxwait'),
                'family' => $this->get('family') ?: 0,
                'imageRow' => (array)($this->get('imageRow') ?: []),
            ] + SiteChildLedger::siteFields((array)$this->get())
        );
    }
}

/**
 * NodeAddress stub: createImagePackage() callers read only the family
 * constant (#2640). The real class is a FOGController.
 */
class NodeAddress
{
    const FAMILY_AUTO = 0;
}

/**
 * Host stub, with the nested objects IpxeBootMenu reaches through.
 */
class StubHost extends StubModel
{
    const MAINTENANCE_ENABLED = 'FOG_FIRMWARE_MAINTENANCE_HOSTS';
    public function isMaintenanceOnly(): bool
    {
        return !empty($this->data['maintenanceOnly']);
    }
    // The stub is reserved for a task that runs, so its MAC stays with it.
    public function hasMaintenanceWork(): bool
    {
        return $this->isMaintenanceOnly();
    }

    /**
     * The host's task, built once. The real Host loads its task once and
     * hands back the same object, so a write the boot menu makes to it is
     * still there when a test reads it.
     *
     * @var StubTask|null
     */
    private $_task = null;
    /**
     * Whether the task has been read once (see `taskAfterFirstRead`).
     *
     * @var bool
     */
    private $_taskRead = false;
    /**
     * The manager whose update() records a write (#2645).
     *
     * @return HostManager
     */
    public function getManager()
    {
        return new HostManager();
    }
    /**
     * The storage that serves the host. No session here names a storage
     * group, so the node names none either and every session matches.
     *
     * @param object $Image      unused
     * @param object $TaskType   unused
     * @param bool   $masterNode unused
     *
     * @return array
     */
    public function resolveStorageTarget($Image, &$TaskType, $masterNode = false)
    {
        return ['node' => new StubModel(['id' => 1, 'storagegroupID' => 0])];
    }
    /**
     * Reads a field, materialising the nested objects IpxeBootMenu expects.
     *
     * @param string $key the field to read
     *
     * @return mixed
     */
    public function get($key = '')
    {
        switch ($key) {
            case 'mac':
                return new StubMac(
                    [
                        'id' => 1,
                        'mac' => $this->data['mac'] ?? '00:11:22:33:44:55',
                        'ignored' => $this->data['imageignored'] ?? false,
                    ]
                );
            case 'task':
                // `taskAfterFirstRead`: the first read (the constructor's
                // "does this host have a task" test) sees none, later reads see
                // the task, so a handler that runs after it meets an active task.
                // This assumes the constructor's read (IpxeBootMenu.php, the
                // getTasking() test) is the first one on the login path. A new
                // earlier read would use it up; the fwactive cases would then
                // fail, not pass silently.
                if (!empty($this->data['taskAfterFirstRead']) && !$this->_taskRead) {
                    $this->_taskRead = true;
                    return new StubTask([]);
                }
                if (null === $this->_task) {
                    $this->_task = new StubTask((array)($this->data['task'] ?? []));
                }
                return $this->_task;
            case 'inventory':
                return new StubModel(
                    ['id' => 1, 'sysuuid' => $this->data['sysuuid'] ?? '']
                );
            case 'imageID':
                // The host's own image column: a scenario's own value, else
                // the id of its fixture image (#2641).
                return $this->data['imageID']
                    ?? ((array)($this->data['image'] ?? []))['id'] ?? '';
        }
        return parent::get($key);
    }
    /**
     * Each createImagePackage() call, as [task type id, task name, username].
     * A scenario prints it with `printTasks` (#2457, phase 5).
     *
     * @var array
     */
    public static $packages = [];
    /**
     * Every argument of each createImagePackage() call, in order (#2640).
     * A scenario prints it with `printPackageArgs`.
     *
     * @var array
     */
    public static $packageArgs = [];
    /**
     * Records a task the menu asks for. The real method writes the task row
     * and is covered by its own tests; here the call is the evidence.
     *
     * @param mixed  $TaskType the task type row
     * @param string $taskName the task name
     * @param bool   $shutdown shutdown after the task
     * @param bool   $debug    debug mode
     * @param mixed  $snapins  the snapin choice
     * @param bool   $isGroup  whether a group makes the task
     * @param string $username the account that started it
     *
     * @return string
     */
    public function createImagePackage(
        $TaskType,
        $taskName = '',
        $shutdown = false,
        $debug = false,
        $snapins = false,
        $isGroup = false,
        $username = ''
    ) {
        self::$packages[] = [(int)$TaskType->id, $taskName, $username];
        // Positional, as the caller passed them: slot 19 is index 18.
        self::$packageArgs[] = func_get_args();
        return '';
    }
    /**
     * The real choice reads the storage groups and has its own test
     * (archived-multicast-form-post-db). Here every archived session counts.
     *
     * @param mixed  $TaskType the task type row
     * @param string $name     the session name
     *
     * @return MulticastSession[]
     */
    public function sessionsByName($TaskType, string $name): array
    {
        $found = [];
        foreach (Route::getList('multicastsession', ['name' => $name]) as $row) {
            $session = new MulticastSession($row->id);
            if (null !== $session->archiveGeneration()) {
                $found[] = $session;
            }
        }
        return $found;
    }
    /**
     * Returns the assigned image.
     *
     * An Image, not a bare record: the boot menu asks it for its type (#2640).
     *
     * @return BootMenuImageStub
     */
    public function getImage()
    {
        return new BootMenuImageStub((array)($this->data['image'] ?? []));
    }
    /**
     * Every MAC on the host.
     *
     * Read on the tasking path only, where it becomes the mac= kernel
     * argument. Defaults to the host's primary so a scenario that does not
     * care about multi-NIC still renders.
     *
     * @return array
     */
    public function getMyMacs()
    {
        return (array)($this->data['macs']
            ?? [$this->data['mac'] ?? '00:11:22:33:44:55']);
    }
}

/**
 * Hook manager stub.
 *
 * Records every event, and can act as a plugin: `mutate` maps an event name
 * to argument overrides, applied on fire. Because BOOT_ITEM_NEW_SETTINGS is
 * built with reference elements (['initrd' => &$initrd]), writing to the
 * argument array here writes through to the caller's variable -- which is
 * exactly the mechanism a real plugin uses, and the only way to test whether
 * a plugin's value actually survives.
 */
class StubHookManager
{
    /**
     * Events seen, in order.
     *
     * @var array
     */
    public $fired = [];
    /**
     * Event name => [argument => replacement value].
     *
     * @var array
     */
    public $mutate = [];
    /**
     * Names of events whose override applies the first time only, as a
     * plugin that sets a node in the first BOOT_TASK_NEW_SETTINGS and does
     * nothing in the second.
     *
     * @var array
     */
    public $firstOnly = [];
    /**
     * Instantiates the manager.
     *
     * @param array $mutate    the plugin-like overrides to apply
     * @param array $firstOnly event names whose override applies once
     */
    public function __construct(array $mutate = [], array $firstOnly = [])
    {
        $this->mutate = $mutate;
        $this->firstOnly = $firstOnly;
    }
    /**
     * Records an event, then applies any configured overrides.
     *
     * @param string $event     the event name
     * @param array  $arguments the event arguments
     *
     * @return void
     */
    public function processEvent($event, $arguments = [])
    {
        $scalars = [];
        foreach ((array)$arguments as $key => $value) {
            if (null === $value || is_scalar($value)) {
                $scalars[$key] = $value;
            }
        }
        $this->fired[] = [
            'event' => $event,
            'args' => array_keys((array)$arguments),
            'scalars' => $scalars,
        ];
        $seenBefore = 0;
        foreach ($this->fired as $one) {
            $seenBefore += $one['event'] === $event ? 1 : 0;
        }
        // The current entry is already in $this->fired, so it counts as one:
        // more than one means this event fired before.
        if (in_array($event, $this->firstOnly, true) && $seenBefore > 1) {
            return;
        }
        foreach ((array)($this->mutate[$event] ?? []) as $key => $value) {
            // A scenario is JSON, which cannot carry an object. A node is
            // written as {"storagenode": <id>} and built here, so a test
            // can stand in for a plugin that pins a node (the location
            // plugin's fixed node).
            if (is_array($value) && isset($value['storagenode'])) {
                $value = new StorageNode($value['storagenode']);
            }
            if (array_key_exists($key, $arguments)) {
                $arguments[$key] = $value;
            }
        }
    }
    /**
     * Registration is a no-op here.
     *
     * @param string $event    the event name
     * @param mixed  $callback the callback
     *
     * @return void
     */
    public function register($event, $callback)
    {
    }
}

/**
 * The stub Route facade.
 */
class Route
{
    /**
     * Fixture rows, keyed by the lowercase class name Route is asked for.
     *
     * @var array
     */
    public static $rows = [];
    /**
     * Filters fixture rows the way Route would for the equality-on-a-field
     * cases IpxeBootMenu uses. An array filter value means "field IN (...)".
     *
     * @param string $class     the class to query
     * @param mixed  $findWhere the filter
     * @param string $whereOp   unused; signature parity
     * @param string $orderBy   field to sort by
     *
     * @throws \Exception on a class with no fixture
     * @return array
     */
    public static function getList(
        $class,
        $findWhere = [],
        $whereOp = 'AND',
        $orderBy = ''
    ) {
        $class = strtolower($class);
        if (!array_key_exists($class, self::$rows)) {
            throw new \Exception("harness: no fixture rows for '$class'");
        }
        $rows = self::$rows[$class];
        foreach ((array)$findWhere as $field => $want) {
            $rows = array_values(
                array_filter(
                    $rows,
                    function ($row) use ($field, $want) {
                        $have = $row->{$field} ?? null;
                        if (is_array($want)) {
                            return in_array($have, $want);
                        }
                        return $have == $want;
                    }
                )
            );
        }
        if ($orderBy) {
            usort(
                $rows,
                function ($a, $b) use ($orderBy) {
                    return ($a->{$orderBy} ?? null) <=> ($b->{$orderBy} ?? null);
                }
            );
        }
        return $rows;
    }
    /**
     * Returns the ids of the matching rows.
     *
     * @param string $class     the class to query
     * @param mixed  $findWhere the filter
     * @param string $getField  the column to return
     *
     * @return array
     */
    public static function getIds($class, $findWhere = [], $getField = 'id')
    {
        return array_map(
            function ($row) use ($getField) {
                return $row->{$getField} ?? null;
            },
            self::getList($class, $findWhere ?: [])
        );
    }
    /**
     * Returns one row by id.
     *
     * @param string $class the class to query
     * @param int    $id    the row id
     *
     * @return RouteItem|null
     */
    public static function getItem($class, $id)
    {
        $rows = self::getList($class, ['id' => $id]);
        return $rows ? $rows[0] : null;
    }
    /**
     * Field names IpxeBootMenu must not echo into an iPXE script. Kept small and
     * real: generateIpxeItems() uses it to decide what to omit.
     *
     * @return array
     */
    public static function sensitiveFieldMap()
    {
        /*
         * Three tiers, each keyed by class name with a list of that class'
         * field names -- generateIpxeItems() walks it two levels deep
         * (foreach tier, foreach class => $fields) and array_merges the
         * innermost lists, so a flatter stub fatals on array_merge().
         * Mirrors Route::$sensitiveFields / $sensitiveAlwaysFields /
         * Redaction::$patternExempt.
         */
        return [
            'fields' => [
                'host' => [
                    'ADPass',
                    'ADPassLegacy',
                    'productKey',
                    'pub_key',
                    'sec_tok',
                    'prev_sec_tok',
                    'sec_time',
                    'token',
                ],
            ],
            'always' => [
                'storagenode' => ['pass'],
            ],
            'exempt' => [],
        ];
    }
}

/**
 * The stub FOGBase. IpxeBootMenu's entire view of the system is these members
 * plus Route.
 */
class FOGBase
{
    /** No persistent log in the rendering harness; `printFaults` prints them. */
    public static function logFault($message)
    {
        \FOG\ModelCatalogLink::$faults[] = (string)$message;
    }

    /**
     * A class name without its namespace, as the real FOGBase::shortName()
     * gives it: the WIM boot guard logs a failed read with it (#3029 U2).
     *
     * @param object|string $class an object or a class name
     *
     * @return string
     */
    public static function shortName($class)
    {
        $name = is_object($class) ? get_class($class) : (string)$class;
        $pos = strrpos($name, '\\');
        return false === $pos ? $name : substr($name, $pos + 1);
    }
    /**
     * The database handle, for the real DeployPolicy (#2429): a VerifyDb.
     *
     * @var VerifyDb|null
     */
    public static $DB;
    /**
     * The host being booted.
     *
     * @var StubHost
     */
    public static $Host;
    /**
     * The hook manager.
     *
     * @var StubHookManager
     */
    public static $HookManager;
    /**
     * The HTTP protocol string.
     *
     * @var string
     */
    public static $httpproto = 'http';
    /**
     * Settings, keyed by name, as globalSettings would hold them.
     *
     * @var array
     */
    public static $settings = [];
    /**
     * The MAC addresses the request identified itself with.
     *
     * Populated by the real getHostItem() from the mac0/macboot/mac1..mac7
     * fields the iPXE menu posts. A scenario sets it directly, because
     * filter_input() reads the SAPI's own request and has nothing to read
     * under the CLI -- which is also why the boot menu must not go back to
     * the request for this itself.
     *
     * @var array
     */
    public static $requestMacs = [];
    /**
     * Every address the request posted, before any filter (#3599).
     *
     * @var array
     */
    public static $postedMacs = [];
    /**
     * The address the request came from, as FOGBase reads it from
     * REMOTE_ADDR. A scenario sets it; unset, it is null, like a CLI run.
     *
     * @var string|null
     */
    public static $remoteaddr = null;
    /**
     * Base constructor; nothing to bootstrap.
     */
    public function __construct()
    {
    }
    /**
     * Reads a request parameter, POST first then GET. Mirrors the real
     * FOGBase::requestParam(), so a scenario drives it through $_POST and
     * $_GET. The real superglobals were already trimmed at boot by
     * Initiator::sanitizeItems(), which the harness never runs, so a string
     * is trimmed here to match; that is what makes a credential read through
     * this helper (instead of rawRequestParam()) visible to a test.
     *
     * @param string $key     the parameter name
     * @param mixed  $default returned when neither source has the key
     *
     * @return mixed
     */
    public static function requestParam(string $key, $default = null)
    {
        foreach ([$_POST, $_GET] as $source) {
            if (isset($source[$key])) {
                return is_string($source[$key])
                    ? trim($source[$key])
                    : $source[$key];
            }
        }

        return $default;
    }
    /**
     * Mirrors the real FOGBase::rawRequestParam(). The real one reads
     * filter_input(), which returns null under the CLI SAPI, so this mirror
     * falls back to the raw (unsanitized) $_POST then $_GET a scenario sets.
     * An array value is present but unusable, as filter_input() makes it
     * (false): it returns the default and does not fall through to GET.
     *
     * @param string $key     the parameter name
     * @param mixed  $default returned when absent, or present as an array
     *
     * @return mixed
     */
    public static function rawRequestParam(string $key, $default = null)
    {
        foreach ([$_POST, $_GET] as $source) {
            if (isset($source[$key])) {
                return is_string($source[$key]) ? $source[$key] : $default;
            }
        }

        return $default;
    }
    /**
     * Mirrors the real FOGBase::hasRequestParam().
     *
     * @param string $key the parameter name
     *
     * @return bool
     */
    public static function hasRequestParam(string $key): bool
    {
        return isset($_POST[$key]) || isset($_GET[$key]);
    }
    /**
     * Reads one setting, or several in the order asked for.
     *
     * @param string|array $key the setting name(s)
     *
     * @throws \Exception on a key with no fixture
     * @return mixed
     */
    public static function getSetting($key)
    {
        $keys = (array)$key;
        $out = [];
        foreach ($keys as $k) {
            if (!array_key_exists($k, self::$settings)) {
                throw new \Exception(
                    "harness: no fixture for setting '$k'; add it, because a "
                    . "missing row would otherwise render as null and bake a "
                    . "wrong golden file"
                );
            }
            $out[] = self::$settings[$k];
        }
        return is_string($key) ? $out[0] : $out;
    }
    /**
     * Brackets an IPv6 literal for use as the host of a URL or NFS target.
     *
     * Same body as the real FOGBase::urlHost(). tests/url-host.test.php
     * compares this body with the real one (whitespace aside) and fails if
     * they differ, so the two cannot drift unseen.
     *
     * @param mixed $host the host
     *
     * @return string
     */
    public static function urlHost($host)
    {
        $host = trim((string) $host);
        if (false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return "[$host]";
        }
        return $host;
    }
    /**
     * Whether a value is an IPv6 literal. Same as the real FOGBase::isIPv6().
     *
     * @param mixed $ip the value
     *
     * @return bool
     */
    protected static function isIPv6($ip)
    {
        return false !== filter_var(
            trim((string) $ip),
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV6
        );
    }
    /**
     * The canonical form of an IPv6 literal. Same as the real
     * FOGBase::canonicalIP().
     *
     * @param mixed $host the address as stored
     *
     * @return string
     */
    public static function canonicalIP($host)
    {
        $host = trim((string) $host);
        $bare = $host;
        if (strlen($bare) > 1 && '[' === $bare[0] && ']' === substr($bare, -1)) {
            $bare = substr($bare, 1, -1);
        }
        if (self::isIPv6($bare)) {
            return inet_ntop(inet_pton($bare));
        }
        return $host;
    }
    /**
     * The rendezvous address usable with this node. Same as the real
     * FOGBase::mcastRdvForNode().
     *
     * @param string $rdv    the FOG_MULTICAST_RENDEZVOUS setting
     * @param string $nodeIP the storage node address
     *
     * @return string
     */
    public static function mcastRdvForNode($rdv, $nodeIP)
    {
        $rdv = (string)$rdv;
        if ('' === $rdv || !filter_var($rdv, FILTER_VALIDATE_IP)) {
            return $rdv;
        }
        $nodeIsV6 = self::isIPv6(self::canonicalIP($nodeIP));

        return self::isIPv6($rdv) === $nodeIsV6 ? $rdv : '';
    }
    /**
     * A fixture, not the real FOGBase::sessionNodeAddress():
     * tests/node-address-family.test.php covers the real lookup. Auto
     * returns the primary unchanged, as the real one does; 4 or 6 answer
     * from StorageGroup::$familyAddresses, and throw the real message when
     * there is no entry.
     *
     * @param int    $nodeID  the storage node id
     * @param string $primary the node's primary address
     * @param mixed  $family  the session's msFamily
     *
     * @return string
     */
    public static function sessionNodeAddress($nodeID, $primary, $family)
    {
        if (4 !== (int)$family && 6 !== (int)$family) {
            return (string)$primary;
        }
        // A node with its own entry answers from it (#2892): node id =>
        // family => literal. Any other node answers from the shared map.
        $address = (string)(
            StorageGroup::$nodeFamilyAddresses[(int)$nodeID][(int)$family]
            ?? StorageGroup::$familyAddresses[(int)$family]
            ?? ''
        );
        if ('' === $address) {
            throw new \Exception(
                sprintf(
                    'The storage node has no IPv%d address for this multicast session',
                    (int)$family
                )
            );
        }
        return $address;
    }
    /**
     * A fixture, not the real FOGBase::nodeAddressForClient():
     * tests/node-address-for-client.test.php covers the real rule. The same
     * answer, from the scopes and the extra addresses a scenario gives
     * (`siteNodeExtra`), for a node whose `ip` is a literal.
     *
     * @param int    $nodeID   the storage node id
     * @param string $primary  the node's primary address
     * @param string $clientIP the address of the client
     *
     * @return string
     */
    public static function nodeAddressForClient(int $nodeID, string $primary, string $clientIP): string
    {
        $scope = \FOG\Net\NetworkScopes::scopeForAddress($clientIP, NetworkScopeManager::$scopes);
        if (null === $scope || null !== \FOG\Net\NetworkScopes::scopeForAddress($primary, [$scope])) {
            return $primary;
        }
        foreach (NetworkScopeManager::$extra[$nodeID] ?? [] as $address) {
            if (null !== \FOG\Net\NetworkScopes::scopeForAddress($address, [$scope])) {
                return $address;
            }
        }
        return $primary;
    }
    /**
     * The chkdsk value FOS reads. Same as the real FOGBase::chkdskFlag().
     *
     * @param mixed $disabled the FOG_DISABLE_CHKDSK setting
     *
     * @return int
     */
    public static function chkdskFlag($disabled)
    {
        return $disabled == 1 ? 0 : 1;
    }
    /**
     * Factory for the classes IpxeBootMenu asks for by name.
     *
     * @param string $class the class name
     *
     * @throws \Exception on an unsupported class
     * @return mixed
     */
    public static function getClass($class)
    {
        $args = func_get_args();
        array_shift($args);
        switch ($class) {
            case 'KeySequence':
                $seq = trim((string)($args[0] ?? ''));
                if ('' === $seq) {
                    return new StubModel([]);
                }
                return new StubModel(
                    ['id' => 1, 'ascii' => '0x1b', 'name' => $seq]
                );
            case 'Ipxe':
                return new StubModel(['id' => (int)($args[0] ?? 0)]);
            case 'StorageNode':
                return new StorageNode((int)($args[0] ?? 0));
            case 'Image':
                return new StubModel((array)($args[0] ?? []));
        }
        throw new \Exception("harness: unsupported getClass('$class')");
    }
    /**
     * Copied verbatim from FOGBase: its numeric-vs-string key handling
     * decides the order menu lines land in.
     *
     * @param array $array1 the base array
     *
     * @return array
     */
    public static function fastmerge($array1)
    {
        $others = func_get_args();
        array_shift($others);
        foreach ((array)$others as &$other) {
            foreach ((array)$other as $key => &$oth) {
                if (is_numeric($key)) {
                    $array1[] = $oth;
                    continue;
                } elseif (isset($array1[$key])) {
                    $array1[$key] = $oth;
                    continue;
                }
                unset($oth);
            }
            $array1 += $other;
            unset($other);
        }

        return $array1;
    }
    /**
     * Copied verbatim from FOGBase.
     *
     * @param string $key       the key to insert after
     * @param array  $array     the array to work with
     * @param string $new_key   the key to add
     * @param mixed  $new_value the value to add
     *
     * @throws \Exception
     * @return void
     */
    protected static function arrayInsertAfter(
        $key,
        array &$array,
        $new_key,
        $new_value
    ) {
        if (!is_string($key) && !is_numeric($key)) {
            throw new \Exception('Key must be a string or index');
        }
        $new = [];
        foreach ($array as $k => &$value) {
            $new[$k] = $value;
            if ($k === $key) {
                $new[$new_key] = $new_value;
            }
            unset($k, $value);
        }
        $array = $new;
    }
    /**
     * Copied verbatim from FOGBase.
     *
     * @param mixed $ids the collection to reduce
     *
     * @return mixed
     */
    public static function minId($ids)
    {
        $ids = (array)$ids;
        return empty($ids) ? 0 : min($ids);
    }
    /**
     * Copied verbatim from FOGBase.
     *
     * @param mixed $ids the collection to reduce
     *
     * @return mixed
     */
    public static function maxId($ids)
    {
        $ids = (array)$ids;
        return empty($ids) ? 0 : max($ids);
    }
    /**
     * Deterministic stand-in: never performs DNS.
     *
     * @param string $host the host to resolve
     *
     * @return string
     */
    public static function resolveHostname($host)
    {
        return trim((string)$host);
    }
    /**
     * The account authenticateOnly() signs in. Null refuses every login,
     * which is what the rendering scenarios have always had; a scenario that
     * posts qihost or sessionJoin sets it, so the constructor reaches
     * verifyCreds()'s dispatch (forum 18086).
     *
     * @var StubLogin|null
     */
    public static $login = null;
    /**
     * The [user, pass] the last authenticateOnly() call received.
     *
     * @var array|null
     */
    public static $authArgs = null;
    /**
     * Signs in the scenario's account, or refuses.
     *
     * @param string $user the username
     * @param string $pass the password
     *
     * @return StubLogin|bool
     */
    public static function authenticateOnly($user, $pass)
    {
        self::$authArgs = [$user, $pass];
        return self::$login ?: false;
    }
    /**
     * Task states; only reached on the tasking path.
     *
     * @return array
     */
    public static function getQueuedStates()
    {
        return [1, 2, 3];
    }
    /**
     * Progress state; only reached on the tasking path.
     *
     * @return int
     */
    public static function getProgressState()
    {
        return 3;
    }
    /**
     * Splits a MAC list the way FOGBase does.
     *
     * @param string $macs the list to split
     *
     * @return array
     */
    public static function parseMacList($macs)
    {
        return array_values(array_filter(explode('|', (string)$macs)));
    }
    /**
     * Product-key helpers; only reached on the key-registration path.
     *
     * @param string $key the key to format
     *
     * @return string
     */
    public static function productKeyFormat($key)
    {
        return (string)$key;
    }
    /**
     * Product-key validity; only reached on the key-registration path.
     *
     * @param string $key the key to check
     *
     * @return bool
     */
    public static function productKeyIsValid($key)
    {
        // The real rule (FOGBase::productKeyIsValid()), so a key of " " is
        // refused here as it is in production.
        return (bool)preg_match(
            '/^[BCDFGHJKMNPQRTVWXY2346789]{25}$/',
            preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$key))
        );
    }
    /**
     * A fixed clock, so a recorded write renders the same bytes every run.
     *
     * Reached on the Secure Boot enrollment path, which stamps the date.
     *
     * @return \DateTime
     */
    public static function niceDate()
    {
        return new \DateTime('2026-01-01 00:00:00');
    }
}

/**
 * Boot token stub. The real BootToken::issue() writes a task row; this keeps
 * what it was handed so a scenario can print it, and returns a fixed token so
 * the emitted fogtoken= argument is stable in the golden.
 */
class BootToken
{
    /**
     * The name of the token in a request, as the real class has it.
     */
    const FIELD = 'fogtoken';
    /**
     * The fixed raw token every issue() returns.
     */
    const FIXED = 'fixedtoken0123456789abcdef0123456789abcdef0123456789abcdef01';

    /** Return the fixture task found by the token issued for this boot. */
    public static function taskFor(array $macs, $token): StubTask
    {
        return new StubTask(['id' => self::FIXED === $token ? 1 : 0]);
    }
    /**
     * The calls received, in order.
     *
     * @var array
     */
    public static $recorded = [];
    /**
     * The boot IP of each call, in order (#2607).
     *
     * @var array
     */
    public static $bootIps = [];
    /**
     * The shutdown flag and the WIM fields of each call, in order (#3576).
     *
     * @var array
     */
    public static $tasks = [];
    /**
     * A scenario sets true: no task was saved, so issue() returns null.
     *
     * @var bool
     */
    public static $fails = false;
    /**
     * Records one issue.
     *
     * @param mixed  $TaskType    the task type
     * @param mixed  $Image       the image
     * @param mixed  $StorageNode the node the menu picked
     * @param string $mac         the machine's MAC
     * @param string $createdBy   the menu user's login
     * @param mixed  $mc          the multicast session, if any
     * @param string $bootIp      the address to arm the task for
     * @param mixed  $shutdown    whether the machine shuts down at the end
     * @param array  $wim         the fields of a WIM task
     *
     * @return string|null
     */
    public static function issue(
        $TaskType,
        $Image,
        $StorageNode,
        $mac,
        $createdBy,
        $mc = null,
        $bootIp = '',
        $shutdown = false,
        array $wim = []
    ) {
        self::$recorded[] = [
            'taskType' => $TaskType->get('name'),
            'image' => $Image->get('name'),
            'mac' => $mac,
            'createdBy' => $createdBy,
        ];
        // The IP that owns the task's FOS secrets (#2607). Kept apart from
        // $recorded, which a golden prints: only a scenario that asks sees it.
        self::$bootIps[] = $bootIp;
        self::$tasks[] = [
            'nodeID' => (int)$StorageNode->get('id'),
            'shutdown' => (bool)$shutdown,
            'wim' => $wim,
        ];
        return self::$fails ? null : self::FIXED;
    }
}

/** Image assignment state for tokenless boots in the boot-menu fixture. */
class ImagePostDownloadScriptsStub
{
    /** @var string|null why snapshot() refuses a deploy */
    public static $refusal = null;

    public static function hasEnabled(int $imageID): bool
    {
        return false;
    }

    public static function snapshot($image): ?string
    {
        if (null !== self::$refusal) {
            throw new \FOG\Exception\DeployRefused(self::$refusal);
        }
        return null;
    }
}
class_alias(ImagePostDownloadScriptsStub::class, 'FOG\\Util\\ImagePostDownloadScripts');

/**
 * TaskBootArm stub (#2607). The real arm() runs one atomic UPDATE; this keeps
 * what the boot menu and hostinfo.php asked it to arm, so a scenario can print
 * the task, the IP, the new-boot flag and the host. The real arm() has its own
 * tests (tests/task-boot-arm.test.php).
 */
class TaskBootArm
{
    /**
     * The calls received, in order.
     *
     * @var array
     */
    public static $calls = [];
    /**
     * Records one arm.
     *
     * @param int    $taskId  the task
     * @param string $ip      the requester
     * @param bool   $newBoot whether the request is a new boot
     * @param string $who     the host name or MAC
     *
     * @return string
     */
    public static function arm(
        int $taskId,
        string $ip,
        bool $newBoot,
        string $who = ''
    ): string {
        self::$calls[] = [
            'task' => $taskId,
            'ip' => $ip,
            'newBoot' => $newBoot,
            'who' => $who,
        ];
        return 'owned';
    }
}

/**
 * NodeWrites stub (#2988). The boot menu asks it before a write a storage node
 * hands to the main server. The harness is the main server: it answers "write
 * directly" and sends nothing. The real routing has its own tests
 * (tests/node-writes-route-through-master.test.php).
 */
class NodeWrites
{
    /**
     * Writes directly: this is not a storage node.
     *
     * @param array $op     the operation
     * @param mixed $result set to null
     *
     * @return bool
     */
    public static function route(array $op, &$result = null): bool
    {
        $result = null;
        return true;
    }
    /**
     * Set by a scenario that renders on a storage node (#3584).
     *
     * @var bool
     */
    public static $onNode = false;
    /**
     * This is not a storage node, unless a scenario says so.
     *
     * @return bool
     */
    public static function active(): bool
    {
        return self::$onNode;
    }
    /**
     * Nothing was sent, so nothing was accepted.
     *
     * @param mixed $result the result of route()
     *
     * @return bool
     */
    public static function accepted($result): bool
    {
        return false;
    }
}

/**
 * The signed-in menu account: valid, and allowed everything, so a scenario
 * tests the registration gate and not the permission checks beside it.
 */
class StubLogin
{
    /**
     * Whether the account is valid. True unless a scenario says the password
     * was wrong (`badLogin`).
     *
     * @var bool
     */
    public static $valid = true;
    /**
     * A real account, unless the scenario sets a bad login.
     *
     * @return bool
     */
    public function isValid()
    {
        return self::$valid;
    }
    /**
     * The account id, and the stored name of the account. The scenarios post
     * the name `menuuser`, so a test can tell the two apart.
     *
     * @param string $key the field
     *
     * @return int|string
     */
    public function get($key = '')
    {
        return 'name' === $key ? 'storedname' : 1;
    }
    /**
     * The permissions the account lacks (#2645). Empty by default.
     *
     * @var array
     */
    public static $denyPerms = [];
    /**
     * Holds every permission, except the ones a scenario denies.
     *
     * @param string $perm the permission
     *
     * @return bool
     */
    public function can($perm)
    {
        return !in_array($perm, self::$denyPerms, true);
    }
}

/**
 * Authorization stub: every task type is allowed, except the ids a scenario
 * lists in `denyTypes`.
 */
class Authorization
{
    /**
     * The task type ids the account may not start.
     *
     * @var array
     */
    public static $denied = [];
    /**
     * The host ids outside the account's site scope (#2641). Empty by
     * default: every host is in scope.
     *
     * @var array
     */
    public static $outOfScopeHosts = [];
    /**
     * The image ids outside the account's scope (#2641), as a plugin would
     * report them: core SiteScope has no image node.
     *
     * @var array
     */
    public static $outOfScopeImages = [];
    /**
     * In scope unless the scenario lists the object. Like the real method, an
     * id below 1 (a host with no record) is always in scope.
     *
     * @param string $node   the node
     * @param int    $id     the object id
     * @param int    $userID the account id
     *
     * @return bool
     */
    public static function objectInScope($node, $id, $userID = null)
    {
        $id = (int)$id;
        if ($id < 1) {
            // The real answer is true. A scenario can flip it
            // (`zeroIdOutOfScope`) to prove the menu never asks for a host
            // with no record.
            return !self::$zeroIdOutOfScope;
        }
        if ('image' === $node) {
            return !in_array($id, self::$outOfScopeImages, true);
        }
        return !('host' === $node
            && in_array($id, self::$outOfScopeHosts, true));
    }
    /**
     * When true, the stub answers false for an id below 1, which the real
     * method never does. Off by default.
     *
     * @var bool
     */
    public static $zeroIdOutOfScope = false;
    /**
     * Allowed unless the scenario denies the type.
     *
     * @param int $typeID the ttID
     * @param int $userID the account id
     *
     * @return bool
     */
    public static function canTaskType($typeID, $userID)
    {
        return !in_array((int)$typeID, self::$denied, true);
    }
    /**
     * The names the refusal screen prints.
     *
     * @return array
     */
    public static function taskTypeNames()
    {
        return [29 => 'Firmware Inventory', 30 => 'Firmware Update'];
    }
}

/**
 * The menu item passwords (#2254), with no database: the items a scenario
 * protects, the plaintext each one takes, and a record of what the menu asked
 * of it. The real class keeps a hash and counts failures in a table; its own
 * test (tests/ipxe-menu-password.test.php, its store half) covers that. The result names and
 * the checks of verifyPath() are the same here, so the menu is tested against
 * the same answers.
 */
class PxeMenuPassword
{
    const OK = 'ok';
    const WRONG = 'wrong';
    const LOCKED = 'locked';
    const BLANK = 'empty';
    /**
     * @var int[] the protected item ids
     */
    public static $protected = [];
    /**
     * @var array item id => the password that opens it
     */
    public static $passwords = [];
    /**
     * @var bool whether every key is locked
     */
    public static $locked = false;
    /**
     * @var bool whether the read of the protected ids fails, which the real
     *           class answers with null
     */
    public static $readFails = false;
    /**
     * @var array each verifyPath() call: the ids it was asked about, and the
     *            passwords it was handed
     */
    public static $verifyCalls = [];
    /**
     * @var int the failures counted: one for each wrong request
     */
    public static $failures = 0;
    /**
     * @var array each audit row: type, item id, text, extra fields
     */
    public static $audits = [];
    /**
     * The protected item ids, or null when the read failed.
     *
     * @return int[]|null
     */
    public static function protectedIds()
    {
        if (self::$readFails) {
            return null;
        }
        return self::$protected;
    }
    /**
     * Locked first, then blank, then one failure for any mismatch.
     *
     * @param array  $menuIDs   the protected ids on the path
     * @param array  $passwords id => the posted password
     * @param string $ip        the client address
     * @param string $mac       the posted MAC
     * @param string $now       unused
     *
     * @return array
     */
    public static function verifyPath(
        array $menuIDs,
        array $passwords,
        $ip,
        $mac,
        $now = null
    ) {
        self::$verifyCalls[] = [$menuIDs, $passwords];
        if (self::$locked) {
            return ['result' => self::LOCKED, 'key' => 'menupw:all'];
        }
        foreach ($menuIDs as $id) {
            if ('' === (string)($passwords[$id] ?? '')) {
                return ['result' => self::BLANK, 'key' => ''];
            }
        }
        foreach ($menuIDs as $id) {
            if (!hash_equals(
                (string)(self::$passwords[$id] ?? ''),
                (string)$passwords[$id]
            )) {
                self::$failures++;
                return ['result' => self::WRONG, 'key' => ''];
            }
        }
        return ['result' => self::OK, 'key' => ''];
    }
    /**
     * Records the audit row.
     *
     * @param string $type   the Audit type
     * @param int    $menuID the item
     * @param string $text   the row text
     * @param array  $extra  further fields
     *
     * @return void
     */
    public static function audit($type, $menuID, $text, array $extra = [])
    {
        self::$audits[] = [$type, (int)$menuID, $text, $extra];
    }
}

/**
 * The boot PIN store (#2213), reduced to what the menu password gate of
 * _pinResolve() reaches (#2254). resolve() counts its calls, which is how a
 * test sees that the gate answered before any PIN was looked at, and it never
 * matches: no test here is about the PIN itself.
 */
class BootPin
{
    const SCOPE_SESSION = 'session';
    const SCOPE_IMAGE = 'image';
    /**
     * @var int how many times a PIN was looked up
     */
    public static $resolveCalls = 0;
    /**
     * Each imageInScope() call: [image id, user id as received].
     *
     * @var array
     */
    public static $imageCalls = [];
    /**
     * The image rule (#2641), as BootPin::imageInScope() has it. With a user, it asks
     * Authorization::objectInScope('image', ...). With no user (null), the
     * real method only checks that the image exists, so a plugin's scope is
     * not asked. Core SiteScope has no image node: the scenario's
     * `outOfScopeImages` plays the plugin.
     *
     * @param int      $imageID the image
     * @param int|null $userID  the account
     *
     * @return bool
     */
    public static function imageInScope($imageID, $userID = null)
    {
        self::$imageCalls[] = [(int)$imageID, $userID];
        if ((int)$imageID < 1) {
            return false;
        }
        if (null === $userID) {
            foreach ((array)(Route::$rows['image'] ?? []) as $row) {
                if ((int)$row->id === (int)$imageID) {
                    return true;
                }
            }
            return false;
        }
        return Authorization::objectInScope('image', (int)$imageID, $userID);
    }
    /**
     * A lookup that never matches.
     *
     * @param string $pin   the PIN
     * @param string $scope the scope
     * @param string $ip    the client address
     * @param string $mac   the MAC
     *
     * @return array
     */
    public static function resolve($pin, $scope, $ip, $mac)
    {
        self::$resolveCalls++;
        return ['result' => 'wrong', 'key' => ''];
    }
    /**
     * Records nothing.
     *
     * @param string $type  the Audit type
     * @param string $scope the scope
     * @param int    $id    the target
     * @param string $text  the row text
     * @param array  $extra further fields
     *
     * @return void
     */
    public static function audit($type, $scope, $id, $text, array $extra = [])
    {
    }
}

/**
 * Storage node, looked up by id from the fixture rows.
 */
class StorageNode extends StubModel
{
    /**
     * Looks the node up by id.
     *
     * @param int $id the node id
     */
    public function __construct($id = 0)
    {
        $found = [];
        foreach ((array)(Route::$rows['storagenode'] ?? []) as $node) {
            if (($node->id ?? null) == $id) {
                $found = (array)$node;
                break;
            }
        }
        parent::__construct($found);
    }
    /**
     * Reads a field. `online` is the probe the real node answers (#2961):
     * a row that does not name it is online, and a row with 'online' => 0 is
     * a master that does not answer.
     *
     * @param string $key the field to read
     *
     * @return mixed
     */
    public function get($key = '')
    {
        if ('online' === $key && !array_key_exists('online', $this->data)) {
            return 1;
        }
        return parent::get($key);
    }
    /**
     * The load of each node as a scenario sets it: node id => load. A node
     * with no entry has no load.
     *
     * @var array
     */
    public static $loads = [];
    /**
     * Whether a storage node renders the menu (#4193).
     *
     * @var bool
     */
    public static $onNodeInstall = false;
    /**
     * The rule of the real method, which
     * tests/network-scope-storage-node.test.php tests.
     *
     * @param bool     $serveHttps the box of the node
     * @param string   $tlsPin     the stored pin
     * @param string[] $addresses  the primary addresses
     *
     * @return bool
     */
    public static function canServeHttps(bool $serveHttps, string $tlsPin, array $addresses): bool
    {
        return $serveHttps && (
            self::$onNodeInstall
            || \FOG\Boot\FosTlsPin::isPin($tlsPin)
            || [] !== array_filter($addresses, [\FOG\Boot\FosTlsPin::class, 'isLocalAddress'])
        );
    }
    /**
     * This node's load of clients.
     *
     * @return float
     */
    public function getClientLoad()
    {
        return (float)(self::$loads[(int)$this->get('id')] ?? 0);
    }
    /**
     * Returns the owning group.
     *
     * @return StubModel
     */
    public function getStorageGroup()
    {
        return new StubModel(['id' => 1, 'name' => 'default']);
    }
}

/** The boot path consumes the selected node's placement from the resolver. */
class StoragePaths
{
    /** @var array<int, string|false|null> Root, a database fault, or a refusal by node ID. */
    public static $roots = [];

    /** @var int[] Nodes whose managed root is unavailable on the local machine. */
    public static $unmounted = [];

    public static function resolve(BootMenuImageStub $image, StorageNode $node, bool $checkLocalMount = false): array
    {
        $id = (int)$node->get('id');
        $path = array_key_exists($id, self::$roots) ? self::$roots[$id] : (string)$node->get('path');
        if (false === $path) {
            throw new \PDOException('private database fault');
        }
        if (null === $path) {
            throw new \RuntimeException('Assigned storage path is unavailable');
        }
        return ['path' => $path, 'ftppath' => $path];
    }

    public static function placement(BootMenuImageStub $image, StorageNode $node, bool $checkLocalMount = false): array
    {
        if ($checkLocalMount && in_array((int)$node->get('id'), self::$unmounted, true)) {
            throw new \RuntimeException('The local storage mount is unavailable');
        }
        return self::resolve($image, $node, $checkLocalMount)
            + ['managed' => array_key_exists((int)$node->get('id'), self::$roots)];
    }

    public static function screenText(\RuntimeException $e, StorageNode $node): string
    {
        return $e->getMessage();
    }

    /** The nodes whose store is there: a refused root is a pool that is off. */
    public static function servableNodes(int $imageID, array $nodeIDs): array
    {
        return array_values(array_filter(array_map('intval', $nodeIDs), static function (int $id): bool {
            return !array_key_exists($id, self::$roots) || null !== self::$roots[$id];
        }));
    }

    /** @var array<int, int|string|false> The pool of the image, 'off', or false for a database fault, by node ID. */
    public static $pools = [];

    public static function capturePlacement(BootMenuImageStub $image, StorageNode $node): ?int
    {
        $pool = self::$pools[(int)$node->get('id')] ?? null;
        if (false === $pool) {
            throw new \PDOException('private database fault');
        }
        if ('off' === $pool) {
            throw new \RuntimeException('Assigned storage path is unavailable');
        }
        return null === $pool ? null : (int)$pool;
    }

    public static function assertCaptureStore(BootMenuImageStub $image, StorageNode $node, int $pin): void
    {
        if ((self::$pools[(int)$node->get('id')] ?? 0) !== $pin) {
            throw new \FOG\Exception\DeployRefused('This capture does not go to the storage pool');
        }
    }
}

/**
 * PXE menu option, looked up by id from the fixture rows.
 */
class PXEMenuOptions extends StubModel
{
    /**
     * The real model's cap on submenu levels (#2254); IpxeBootMenu reads it.
     *
     * @var int
     */
    const MAX_DEPTH = 32;
    /**
     * Looks the row up by id.
     *
     * @param int $id the row id
     */
    public function __construct($id = 0)
    {
        $found = [];
        foreach ((array)(Route::$rows['pxemenuoptions'] ?? []) as $menu) {
            if (($menu->id ?? null) == $id) {
                $found = (array)$menu;
                break;
            }
        }
        parent::__construct($found);
    }
    /**
     * The real model's rule for the countdown default (#2254), copied:
     * tests/ipxe-submenu.test.php fails if the two bodies differ.
     *
     * @return bool
     */
    public function canBeDefault(): bool
    {
        return (int)$this->get('parent') < 1 && !(int)$this->get('submenu');
    }
}

/**
 * WinPE media (#2914), looked up by id in the scenario's winpemedia rows.
 *
 * The real model is a FOGController. isComplete() is a flag the scenario
 * sets; the real rule (all three files hashed and sized) is pinned by
 * tests/winpe-media-db.test.php.
 */
class WinpeMedia extends StubModel
{
    /**
     * The media a WIM task boots: the lowest id that is complete and
     * flagged "Use for WIM imaging", none for ARM or 32-bit UEFI.
     *
     * @param bool $isArm whether the client is ARM
     * @param bool $efi32 whether the client is 32-bit UEFI
     *
     * @return WinpeMedia|null
     */
    public static function forWimTask(bool $isArm, bool $efi32): ?WinpeMedia
    {
        if ($isArm || $efi32) {
            return null;
        }
        $media = Route::getList('winpemedia', ['complete' => true, 'wimImaging' => true], 'AND', 'id');
        return $media ? new self((int)$media[0]->id) : null;
    }

    /**
     * Looks the row up by id.
     *
     * @param int $id the row id
     */
    public function __construct($id = 0)
    {
        $found = [];
        foreach ((array)(Route::$rows['winpemedia'] ?? []) as $media) {
            if (($media->id ?? null) == $id) {
                $found = (array)$media;
                break;
            }
        }
        parent::__construct($found);
    }
    /**
     * Whether all three files are recorded.
     *
     * @return bool
     */
    public function isComplete(): bool
    {
        return (bool)$this->get('complete');
    }
}

/**
 * Network scope manager. No scope names a registration profile and no entry
 * is limited to a network here, so IpxeBootMenu::_dropBoundProfileMenus() and
 * _dropLimitedMenus() (#2313) keep every menu entry and run no query.
 * tests/network-scope-regprofile.test.php and
 * tests/network-menu-scopes.test.php drive the real one.
 */
class NetworkScopeManager
{
    /**
     * The networks the menu entries are limited to.
     *
     * @return array
     */
    public function menuLimits()
    {
        return self::$limits;
    }
    /**
     * The networks each limited menu entry is shown to, as a scenario gives
     * them (`menuLimits`): menuID, network, prefix. Empty limits nothing.
     *
     * @var array
     */
    public static $limits = [];
    /**
     * The scopes that name a registration profile.
     *
     * @return array
     */
    public function bound()
    {
        return [];
    }
    /**
     * The scopes a scenario gives: network, prefix, family, storageNodeIDs.
     *
     * @var array
     */
    public static $scopes = [];
    /**
     * The storage nodes a scenario gives: id => name, group, address.
     *
     * @var array
     */
    public static $nodes = [];
    /**
     * The extra addresses a scenario gives (#4182): node id => addresses, by
     * the id of the nodeAddresses row.
     *
     * @var array
     */
    public static $extra = [];
    /**
     * How many times storageNodes() was read. The boot menu reads it only to
     * resolve hostnames, so 0 means no name reached the resolver.
     *
     * @var int
     */
    public static $nodeReads = 0;
    /**
     * Every scope.
     *
     * @return array
     */
    public function all()
    {
        self::$allReads++;
        return self::$scopes;
    }
    /**
     * How many times all() was read: a menu with many WinPE entries must
     * read the scopes once (#2914).
     *
     * @var int
     */
    public static $allReads = 0;
    /**
     * The storage nodes, with the address of each.
     *
     * @return array
     */
    public function storageNodes()
    {
        self::$nodeReads++;
        return self::$nodes;
    }
}

/**
 * Host manager. Records each update() instead of writing.
 *
 * The render prints what it recorded after the script, so a scenario that
 * writes the host record shows the write in the golden file.
 */
class HostManager
{
    /**
     * Every update() call, in order.
     *
     * @var array
     */
    public static $updates = [];
    /**
     * Records an update.
     *
     * @param array  $findWhere the row filter
     * @param string $whereOp   unused
     * @param array  $set       the fields written
     *
     * @return bool
     */
    public function update($findWhere = [], $whereOp = '', $set = [])
    {
        self::$updates[] = ['where' => $findWhere, 'set' => $set];
        return true;
    }
}
