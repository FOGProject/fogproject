<?php
/**
 * The sync path replicator copies like an image, with two differences (#2322).
 *
 * This drives the REAL FOGReplicator::serviceRun() -> _replicateGroup() for the
 * REAL SyncReplicator (sync path pass, snapin pass, then image pass)
 * descriptors. Only the outside world is stubbed: the router, the models and
 * the service base, whose replicateItems() records each call it receives.
 * Assertions are on those calls, not on the shape of the source.
 *
 * The rules, from Tom:
 *  - group -> group: only from the master of the item's PRIMARY group, and
 *    only to the groups associated with the item (opt in).
 *  - group -> nodes: EVERY group's master copies each enabled sync path to its
 *    own nodes, associated or not. Images and snapins stay opt-in.
 *  - A file that exists only on a target is never deleted when the item's
 *    deleteOnTarget is 0: replicateItems() gets $deleteTargetOnlyFiles false.
 *  - A disabled item, or one with toReplicate off, is skipped (the router is
 *    asked only for enabled, replicable items).
 *  - The image pass no longer touches the script directories, and the
 *    sync replicator's snapin pass no longer mirrors ssl/CA (#2336: it is not
 *    replicated).
 *
 * Usage: php tests/replicator-sync-paths.test.php
 * Exit status 0 = pass, 1 = fail.
 */

// The stubs live in a namespace of their own and are aliased to the real names
// further down. Declaring FOG\Route or FOG\Image here would collide, for
// phpstan, with the stand-ins other harnesses declare under those names.
namespace FOG\SyncReplicatorTest;

define('FOG_LOG_DIR', '/var/log/fog/');
define('DS', '/');

/**
 * Scenario state, read by the stubs below.
 */
class World
{
    public static array $disabledPicks = [];
    /** @var bool Whether a remote snapin pick is due. */
    public static bool $pickDue = false;
    /** @var int The storage group of the node this daemon masters. */
    public static $myGroup = 1;
    /** @var array Router class => ids returned for enabled, replicable items. */
    public static $enabled = [];
    /** @var array Router class => [item id => [group ids]]. */
    public static $assoc = [];
    /** @var array Model class => [item id => primary group id]. */
    public static $primary = [];
    /** @var array Item id => deleteOnTarget. */
    public static $deleteOnTarget = [];
    /** @var int[] The sync item ids that are built-in items. */
    public static $builtIn = [];
    /** @var array The replicateItems() calls. */
    public static $calls = [];
    /** @var array Setting key => scripted value; null is a missing row. */
    public static $settings = [
        'SYNCREPLICATORSYNCPATHSENABLED' => null,
        'SYNCREPLICATORSNAPINSENABLED' => null,
        'SYNCREPLICATORIMAGESENABLED' => null
    ];
    /** @var string|null The model whose replicateItems() throws an Error. */
    public static $errorFor = null;
    /** @var array The cycle time writes: [column, node ids]. */
    public static $stamps = [];
    /** @var array The order of the cycle time writes and the copy calls. */
    public static $events = [];
    /** @var bool Whether the snapin kind switch throws, outside any pass. */
    public static $settingThrows = false;

    /**
     * The cycle time writes and the events, read through a call, so a static
     * analysis does not read them as the empty arrays they were set to.
     *
     * @param bool $ended Whether serviceRun() returned.
     *
     * @return array [the writes, the events, $ended]
     */
    public static function snapshot($ended)
    {
        return [self::$stamps, self::$events, $ended];
    }
}

/**
 * Stands in for the database, which records the UPDATE of the cycle times.
 */
class StampDb
{
    private $_sql = '';

    /**
     * @return $this
     */
    public function link()
    {
        return $this;
    }

    /**
     * @param string $sql The statement.
     *
     * @return $this
     */
    public function prepare($sql)
    {
        $this->_sql = $sql;
        return $this;
    }

    /**
     * @param array $ids The node ids.
     *
     * @return bool
     */
    public function execute($ids)
    {
        preg_match('/SET `(\w+)` = NOW\(\) WHERE `ngmID` IN \(([?,]+)\)$/', $this->_sql, $m);
        World::$stamps[] = [$m[1] ?? $this->_sql, $ids];
        World::$events[] = $m[1] ?? 'unknown';
        return true;
    }
}

/**
 * Stands in for the API router.
 */
class Route
{
    private static $_assocRoutes = [
        'syncpathassociation' => ['syncpath', 'syncpathID'],
        'imageassociation' => ['image', 'imageID'],
        'snapingroupassociation' => ['snapin', 'snapinID']
    ];
    /**
     * The group, which always exists.
     *
     * @param string $class The route class.
     * @param int    $id    The id.
     *
     * @return object
     */
    public static function getItem($class, $id)
    {
        return (object)['id' => $id, 'name' => 'Group' . $id];
    }
    /**
     * The ids of the items associated with the group, among those asked for.
     *
     * @param string $assocRoute The association route.
     * @param array  $find       The filter.
     *
     * @return array
     */
    private static function _associated($assocRoute, array $find)
    {
        list($itemRoute, $field) = self::$_assocRoutes[$assocRoute];
        $ids = [];
        foreach ((array)$find[$field] as $id) {
            if (in_array($find['storagegroupID'], World::$assoc[$itemRoute][$id] ?? [])) {
                $ids[] = $id;
            }
        }
        return $ids;
    }
    /**
     * Matching ids.
     *
     * @param string $class The route class.
     * @param array  $find  The filter.
     * @param string $field The field to pluck.
     *
     * @return array
     */
    public static function getIds($class, $find = [], $field = '')
    {
        if (isset(self::$_assocRoutes[$class])) {
            return self::_associated($class, $find);
        }
        return World::$enabled[$class] ?? [];
    }
    /**
     * A matching count.
     *
     * @param string $class The route class.
     * @param array  $find  The filter.
     *
     * @return int
     */
    public static function getCount($class, $find = [])
    {
        return count(self::_associated($class, $find));
    }
    /**
     * Matching rows.
     *
     * @param string $class The route class.
     * @param array  $find  The filter.
     *
     * @return array
     */
    public static function getList($class, $find = [])
    {
        $rows = [];
        foreach ((array)$find['id'] as $id) {
            $rows[] = (object)['id' => $id, 'name' => 'item' . $id];
        }
        return $rows;
    }
}

/**
 * Stands in for the Image model.
 */
class Image
{
    public $id = 0;
    /**
     * Builds the stub.
     *
     * @param int $id The id.
     */
    public function __construct($id = 0)
    {
        $this->id = $id;
    }
    /**
     * Reads a field. Only deleteOnTarget is scripted.
     *
     * @param string $key The field.
     *
     * @return int
     */
    public function get($key)
    {
        return (int)(World::$deleteOnTarget[$this->id] ?? 0);
    }
    /**
     * Is the group primary for this item?
     *
     * @param int $groupID The group.
     * @param int $itemID  The item.
     *
     * @return bool
     */
    public static function getPrimaryGroup($groupID, $itemID)
    {
        return (World::$primary[$itemID] ?? null) === $groupID;
    }

    /**
     * Is the group the one the item is copied from? An image names this
     * method in its descriptor (#2961). With no newest-copy flag it is the
     * primary group.
     *
     * @param int $groupID The group.
     * @param int $itemID  The item.
     *
     * @return bool
     */
    public static function isReplicationSource($groupID, $itemID)
    {
        return self::getPrimaryGroup($groupID, $itemID);
    }

    /**
     * The group the item is copied from; 0 when no flag is set.
     *
     * @param int $itemID The item.
     *
     * @return int
     */
    public static function replicationSourceGroupID($itemID)
    {
        return 0;
    }
}

/**
 * Stands in for the Snapin model.
 */
class Snapin extends Image
{
}

/**
 * Stands in for the SyncPath model.
 */
class SyncPath extends Image
{
    /**
     * Is this one of the two built-in items? The ids are scripted.
     *
     * @return bool
     */
    public function isBuiltIn()
    {
        return in_array($this->id, World::$builtIn, true);
    }
}

/**
 * Stands in for the real service base.
 */
abstract class FOGService
{
    public static $sleeptime = '';
    public static $logpath = '/var/log/fogcustom/';
    public static $log = '';
    public static $dev = '';
    public static $zzz = 0;
    // The real FOGBase declares this; the cycle times are written through it.
    public static $DB;
    // The real FOGService declares this; FOGReplicator sets it per pass.
    protected $transferLogPath = '';
    /**
     * The cycle times are written directly: this is the main server.
     *
     * @return bool
     */
    public static function onStorageNodeInstall()
    {
        return false;
    }
    /**
     * This is the main server.
     *
     * @return bool
     */
    public static function isMainServer()
    {
        return true;
    }
    /**
     * Builds the stub.
     */
    public function __construct()
    {
    }
    /**
     * Fixture settings: enabled, nothing else configured.
     *
     * @param mixed $keys One key or a list of them.
     *
     * @return mixed
     */
    public static function getSetting($keys)
    {
        // A scripted setting wins. The kind switches default to a missing
        // row (null), which the daemon reads as on.
        if (World::$settingThrows && 'SYNCREPLICATORSNAPINSENABLED' === $keys) {
            throw new \Exception('settings gone');
        }
        if (is_string($keys) && array_key_exists($keys, World::$settings)) {
            return World::$settings[$keys];
        }
        return is_array($keys) ? ['', '', ''] : 1;
    }
    /**
     * The log path, with the name from the real helper.
     *
     * @param string $setting The setting.
     * @param string $value   Its value.
     *
     * @return string
     */
    protected static function serviceLogFile($setting, $value)
    {
        return self::$logpath
            . \FOG\Util\ServiceLog::fileName($setting, $value);
    }
    /**
     * Instantiates a class by name.
     *
     * @param string $class The class.
     * @param mixed  $data  Optional constructor argument.
     *
     * @return object
     */
    public static function getClass($class, $data = null)
    {
        return null === $data ? new $class() : new $class($data);
    }
    /**
     * Discards a line.
     *
     * @param string $string The line.
     *
     * @return void
     */
    public static function outall($string)
    {
    }
    /**
     * Discards a line written to a side log.
     *
     * @param string $string The line.
     * @param string $file   The log.
     *
     * @return void
     */
    public static function wlog($string, $file)
    {
    }
    /**
     * The one node this daemon masters.
     *
     * @return array
     */
    protected function checkIfNodeMaster()
    {
        return [
            (object)[
                'id' => 70 + World::$myGroup,
                'name' => 'Node',
                'storagegroupID' => World::$myGroup
            ]
        ];
    }
    /**
     * Records a replication request.
     *
     * @param int    $groupID The group.
     * @param int    $nodeID  The node.
     * @param object $item    The item.
     * @param bool   $primary Group-to-group rather than group-to-nodes.
     * @param bool   $delete  Delete a file that exists only on a target.
     *
     * @return void
     */
    protected function replicateItems(
        $groupID,
        $nodeID,
        $item,
        $primary = false,
        $delete = true
    ) {
        $kind = substr(strrchr(get_class($item), '\\'), 1);
        World::$events[] = 'call';
        if (World::$errorFor === $kind) {
            // An Error, not an Exception, as a TypeError in the real code.
            throw new \TypeError('stub error in the ' . $kind . ' pass');
        }
        World::$calls[] = [
            // The model's short name: SyncReplicator now runs a snapin pass
            // after the sync path pass (#2336).
            'kind' => $kind,
            'item' => (int)$item->id,
            'groupToGroup' => (bool)$primary,
            'delete' => $delete,
            // The log name a transfer log would take: the pass's own, or ''.
            'transferLog' => basename($this->transferLogPath)
        ];
    }
    /**
     * Stops the running transfers of an item (#2961). The pass has none
     * here.
     *
     * @param string   $itemType The item type.
     * @param string   $procKey  The item's key.
     * @param int|null $index    One transfer, or null for every one.
     *
     * @return void
     */
    protected function stopTransfers($itemType, $procKey, ?int $index = null)
    {
    }
    /**
     * The master's own pin and the image pull pass (ADR 0046, step 2) do
     * nothing here; tests/master-self-pin.test.php and
     * tests/image-pull-https.test.php test them.
     *
     * @param array $nodes The master records.
     *
     * @return void
     */
    protected function pinOwnMasters(array $nodes)
    {
    }
    /**
     * See pinOwnMasters().
     *
     * @return void
     */
    protected function imagePullPass()
    {
    }
    /**
     * No node pulls over HTTPS here.
     *
     * @param int    $groupID The group.
     * @param object $item    The item.
     *
     * @return array
     */
    protected function pullingNodeIDs($groupID, $item)
    {
        return [];
    }
    /**
     * Ends the pass.
     *
     * @return void
     */
    public function serviceRun()
    {
    }
}

class_alias(Route::class, 'FOG\\Router\\Route');
class_alias(Image::class, 'FOG\\Items\\Image');
class_alias(Snapin::class, 'FOG\\Items\\Snapin');
class_alias(SyncPath::class, 'FOG\\Items\\SyncPath');
class_alias(FOGService::class, 'FOG\\Service\\FOGService');

class RemoteSnapinPickFixture
{
    public static function disabledCopiesInGroup(int $group): array
    {
        return World::$disabledPicks[$group] ?? [];
    }

    public static function hasDue(): bool
    {
        return World::$pickDue;
    }
}
class_alias(RemoteSnapinPickFixture::class, 'FOG\\Service\\RemoteSnapinPick');
require_once __DIR__ . '/lib/no-sync-now.php';
FOGService::$DB = new StampDb();

$svc = dirname(__DIR__) . '/packages/web/src/Service';
require_once dirname($svc) . '/Util/SyncPathRules.php';
require_once dirname($svc) . '/Util/ServiceLog.php';
require_once $svc . '/NodeReportClient.php';
require_once $svc . '/NodeWrites.php';
// The data state that the image list asks for (#3690).
require_once dirname($svc) . '/Util/ImagingEngine.php';
require_once $svc . '/FOGReplicator.php';
require_once $svc . '/SyncReplicator.php';

/**
 * The assertion tally. Static, so that phpstan does not read the counts as
 * the constants they start as.
 */
class Tally
{
    public static $failures = [];
    public static $checks = 0;
}

/**
 * Records one boolean assertion.
 *
 * @param string $label What is being asserted.
 * @param bool   $cond  Whether it held.
 *
 * @return void
 */
function check($label, $cond)
{
    Tally::$checks++;
    if (!$cond) {
        Tally::$failures[] = $label;
    }
}

/**
 * Runs one pass of a replicator and returns the replicateItems() calls.
 *
 * @param string $class   The replicator class, unqualified.
 * @param int    $myGroup The group of the node this daemon masters.
 *
 * @return array
 */
function pass($class, $myGroup)
{
    World::$myGroup = $myGroup;
    World::$calls = [];
    $fqcn = 'FOG\\Service\\' . $class;
    (new $fqcn())->serviceRun();
    return World::$calls;
}

/**
 * Picks the calls of one phase.
 *
 * @param array  $calls         The calls.
 * @param bool   $groupToGroup  The phase.
 * @param string $kind          The model: SyncPath, Snapin or Image.
 *
 * @return array [item id => delete flag]
 */
function phase(array $calls, $groupToGroup, $kind = 'SyncPath')
{
    $out = [];
    foreach ($calls as $call) {
        if ($call['kind'] === $kind && $call['groupToGroup'] === $groupToGroup) {
            $out[$call['item']] = $call['delete'];
        }
    }
    return $out;
}

/**
 * Runs one cycle and returns the cycle time writes and the order of events.
 *
 * @param bool $throws Whether the snapin kind switch throws, outside any pass.
 *
 * @return array [the writes, the events, whether serviceRun() returned]
 */
function cycle($throws)
{
    World::$settingThrows = $throws;
    World::$stamps = [];
    World::$events = [];
    $ended = false;
    try {
        pass('SyncReplicator', 1);
        $ended = true;
    } catch (\Throwable $e) {
        $ended = false;
    }
    World::$settingThrows = false;
    return World::snapshot($ended);
}

// Sync path 1 belongs to groups 1 (primary) and 2, and keeps target-only
// files. Sync path 2 belongs to group 1 only, and deletes them. Group 3 has no
// association with either.
World::$enabled = ['syncpath' => [1, 2], 'image' => [5], 'snapin' => [6]];
World::$assoc = [
    'syncpath' => [1 => [1, 2], 2 => [1]],
    'image' => [5 => [1]],
    'snapin' => [6 => [1]]
];
World::$primary = [1 => 1, 2 => 1, 5 => 1, 6 => 1];
World::$deleteOnTarget = [1 => 0, 2 => 1];

// The master of the primary group copies to the associated groups.
$calls = pass('SyncReplicator', 1);
check(
    'the primary group master copies each item group to group',
    [1 => false, 2 => true] === phase($calls, true)
);

// A group that is associated but not primary makes no group-to-group copy.
$calls = pass('SyncReplicator', 2);
check(
    'a non-primary group makes no group-to-group copy',
    [] === phase($calls, true)
);

// Every group copies every enabled item to its nodes.
check(
    'the primary group copies every item to its nodes',
    [1, 2] === array_keys(phase(pass('SyncReplicator', 1), false))
);
check(
    'an associated non-primary group copies every item to its nodes',
    [1, 2] === array_keys(phase(pass('SyncReplicator', 2), false))
);
$calls = pass('SyncReplicator', 3);
check(
    'a group with no association copies every item to its nodes',
    [1, 2] === array_keys(phase($calls, false))
);
check(
    'a group with no association makes no group-to-group copy',
    [] === phase($calls, true)
);

// The delete flag follows deleteOnTarget, in both phases.
check(
    'deleteOnTarget 0 keeps target-only files and 1 deletes them, to nodes',
    [1 => false, 2 => true] === phase(pass('SyncReplicator', 3), false)
);
check(
    'deleteOnTarget 0 keeps target-only files and 1 deletes them, group to group',
    [1 => false, 2 => true] === phase(pass('SyncReplicator', 1), true)
);

// The two built-in items are the script trees. The FOG server serves them
// from the script store, so the replicator copies neither, in either phase,
// and still copies the item that an administrator added. The built-in rows
// stay: they hold the group association that decides which groups share a set.
World::$enabled['syncpath'] = [1, 2, 3, 4];
World::$assoc['syncpath'][3] = [1, 2];
World::$assoc['syncpath'][4] = [1];
World::$primary[3] = 1;
World::$primary[4] = 1;
World::$builtIn = [3, 4];
$calls = pass('SyncReplicator', 1);
check(
    'the replicator skips both built-in sync items, group to group',
    [1 => false, 2 => true] === phase($calls, true)
);
check(
    'the replicator skips both built-in sync items, to nodes',
    [1, 2] === array_keys(phase(pass('SyncReplicator', 3), false))
);
World::$enabled['syncpath'] = [3, 4];
$calls = pass('SyncReplicator', 1);
check(
    'with only built-in items enabled the sync path pass copies nothing',
    [] === phase($calls, true) && [] === phase($calls, false)
);
World::$builtIn = [];
World::$enabled['syncpath'] = [1, 2];
unset(World::$assoc['syncpath'][3], World::$assoc['syncpath'][4]);

// A disabled item, or one set not to replicate, is not returned by the
// router, and is skipped in both phases.
World::$enabled['syncpath'] = [2];
$calls = pass('SyncReplicator', 1);
check(
    'an item the router does not return as enabled and replicable is skipped',
    [2 => true] === phase($calls, true) && [2] === array_keys(phase($calls, false))
);
World::$enabled['syncpath'] = [];
check(
    'no enabled sync path means no sync path call',
    [] === phase(pass('SyncReplicator', 1), true)
    && [] === phase(pass('SyncReplicator', 1), false)
);
World::$enabled['syncpath'] = [1, 2];

// The image replicator no longer touches the script directories, and its
// node pass stays opt-in: group 2 holds no image, so it copies none.
$calls = pass('SyncReplicator', 1);
check(
    'the image pass copies its associated image, deleting target-only files',
    [5 => true] === phase($calls, true, 'Image')
    && [5 => true] === phase($calls, false, 'Image')
);
check(
    'the image pass copies nothing for a group it is not associated with',
    [] === phase(pass('SyncReplicator', 2), true, 'Image')
    && [] === phase(pass('SyncReplicator', 2), false, 'Image')
);
// The image pass names its transfer logs after the old image log; the
// sync path and snapin passes name them after the service log, which the stub
// leaves empty, so no call but an image call carries a name.
$names = [];
foreach ($calls as $call) {
    $names[$call['kind']][$call['transferLog']] = true;
}
check(
    'the image pass names its transfer logs after fogreplicator.log',
    ['fogreplicator.log' => true] === $names['Image']
);
check(
    'the sync path and snapin passes keep the service log name for transfer logs',
    ['' => true] === $names['SyncPath'] && ['' => true] === $names['Snapin']
);

// One sync service pass runs the sync paths first, the snapins after them,
// and the images last (#2336). Snapin 6 is associated with group 1 only, keeps
// the snapin rules (always deletes target-only files, opt-in nodes pass), and
// the calls arrive in that order.
$calls = pass('SyncReplicator', 1);
$kinds = array_values(array_unique(array_column($calls, 'kind')));
check(
    'one sync pass runs the sync path pass, then the snapin pass, then the image pass',
    ['SyncPath', 'Snapin', 'Image'] === $kinds
);
check(
    'the snapin pass copies its associated snapin group to group and to nodes, deleting target-only files',
    [6 => true] === phase($calls, true, 'Snapin')
    && [6 => true] === phase($calls, false, 'Snapin')
);
check(
    'the snapin pass is opt-in: a group with no snapin association copies none',
    [] === phase(pass('SyncReplicator', 2), false, 'Snapin')
    && [] === phase(pass('SyncReplicator', 2), true, 'Snapin')
);
// A cycle with no sync path still runs the snapin pass.
World::$enabled['syncpath'] = [];
check(
    'the snapin pass runs when there is no sync path',
    [6 => true] === phase(pass('SyncReplicator', 1), false, 'Snapin')
);
World::$enabled['syncpath'] = [1, 2];
// An Error (a TypeError) in the sync path pass is caught where the pass runs,
// so the snapin pass still runs. Through the real serviceRun(): the stub
// throws from inside replicateItems(), after the sync pass has begun.
World::$errorFor = 'SyncPath';
$calls = pass('SyncReplicator', 1);
World::$errorFor = null;
check(
    'an Error in the sync path pass does not stop the snapin pass',
    [] === phase($calls, true) && [] === phase($calls, false)
    && [6 => true] === phase($calls, true, 'Snapin')
    && [6 => true] === phase($calls, false, 'Snapin')
);
// A kind switch at 0 skips only its own pass, through the real serviceRun().
// A missing row (the default above) runs both, as the checks before this one
// already rely on.
World::$settings['SYNCREPLICATORSNAPINSENABLED'] = '0';
$calls = pass('SyncReplicator', 1);
World::$settings['SYNCREPLICATORSNAPINSENABLED'] = null;
check(
    'the snapins kind switch at 0 skips only the snapin pass',
    [1, 2] === array_keys(phase($calls, false))
    && [] === phase($calls, true, 'Snapin')
    && [] === phase($calls, false, 'Snapin')
);
World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] = '0';
$calls = pass('SyncReplicator', 1);
World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] = null;
check(
    'the sync items kind switch at 0 skips only the sync item pass',
    [] === phase($calls, true) && [] === phase($calls, false)
    && [6 => true] === phase($calls, false, 'Snapin')
);
check(
    'a missing kind row runs all three passes',
    ['SyncPath', 'Snapin', 'Image'] === array_values(
        array_unique(array_column(pass('SyncReplicator', 1), 'kind'))
    )
);
// The images kind switch at 0 skips only the image pass.
World::$settings['SYNCREPLICATORIMAGESENABLED'] = '0';
$calls = pass('SyncReplicator', 1);
World::$settings['SYNCREPLICATORIMAGESENABLED'] = null;
check(
    'the images kind switch at 0 skips only the image pass',
    [1, 2] === array_keys(phase($calls, false))
    && [6 => true] === phase($calls, false, 'Snapin')
    && [] === phase($calls, true, 'Image')
    && [] === phase($calls, false, 'Image')
);
// The other two kind switches at 0 leave the image pass running.
World::$settings['SYNCREPLICATORSNAPINSENABLED'] = '0';
World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] = '0';
$calls = pass('SyncReplicator', 1);
World::$settings['SYNCREPLICATORSNAPINSENABLED'] = null;
World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] = null;
check(
    'the other kind switches at 0 do not touch the image pass',
    ['Image'] === array_values(array_unique(array_column($calls, 'kind')))
    && [5 => true] === phase($calls, true, 'Image')
);
// An Error in the snapin pass is caught where the pass runs, so the image
// pass still runs. The sync path pass before it is unaffected.
World::$errorFor = 'Snapin';
$calls = pass('SyncReplicator', 1);
World::$errorFor = null;
check(
    'an Error in the snapin pass does not stop the image pass',
    [] === phase($calls, true, 'Snapin') && [] === phase($calls, false, 'Snapin')
    && [1 => false, 2 => true] === phase($calls, true)
    && [5 => true] === phase($calls, true, 'Image')
    && [5 => true] === phase($calls, false, 'Image')
);
// An Error in the image pass, the last pass, ends the cycle cleanly: the
// serviceRun() call returns and the passes before it keep their calls.
World::$errorFor = 'Image';
$ended = false;
$calls = [];
try {
    $calls = pass('SyncReplicator', 1);
    $ended = true;
} catch (\Throwable $e) {
    $ended = false;
}
World::$errorFor = null;
check(
    'an Error in the image pass ends the cycle cleanly and keeps the earlier passes',
    $ended
    && [] === phase($calls, true, 'Image') && [] === phase($calls, false, 'Image')
    && [6 => true] === phase($calls, false, 'Snapin')
    && [1, 2] === array_keys(phase($calls, false))
);
// The transfer log name does not leak out of the image pass into the next
// cycle's first pass.
$calls = pass('SyncReplicator', 1);
check(
    'the image transfer log name does not carry into the next cycle',
    '' === $calls[0]['transferLog']
);
// ssl/CA is not replicated at all (#2336): no call but the items above.
check(
    'no ssl/CA copy is made',
    ['SyncPath'] === array_values(array_unique(array_column(pass('SyncReplicator', 3), 'kind')))
);

// The Storage Sync overview shows when each master's last cycle started and
// ended (schema 533): one UPDATE on the master nodes, the start before any
// copy call and the end after the last one.
World::$enabled['syncpath'] = [1, 2];
list($stamps, $events, $ended) = cycle(false);
check(
    'a cycle writes the start, then the copy calls, then the end, on the master node',
    $ended
    && 'ngmSyncCycleStart' === ($events[0] ?? '')
    && 'call' === ($events[1] ?? '')
    && 'ngmSyncCycleEnd' === ($events[count($events) - 1] ?? '')
    && [['ngmSyncCycleStart', [71]], ['ngmSyncCycleEnd', [71]]] === $stamps
);
// An exception that leaves the passes still writes the end.
list($stamps, $events, $ended) = cycle(true);
check(
    'a pass that throws out of the cycle still writes the end, after the start',
    $ended
    && ['ngmSyncCycleStart', 'ngmSyncCycleEnd'] === array_column($stamps, 0)
    && 'ngmSyncCycleEnd' === ($events[count($events) - 1] ?? '')
    && in_array('call', $events, true)
);

World::$disabledPicks = [1 => [77]];
$calls = pass('SyncReplicator', 1);
check(
    'a disabled remote pick spreads to local nodes only',
    isset(phase($calls, false, 'Snapin')[77])
    && !isset(phase($calls, true, 'Snapin')[77])
    && !isset(phase(pass('SyncReplicator', 3), false, 'Snapin')[77])
);
World::$disabledPicks = [];

// The worker of a remote snapin pick also removes what a stopped worker left
// (#3089). It runs once when the service starts and once after a worker for a
// due pick ended badly, and never in a loop.
$home = tempnam(sys_get_temp_dir(), 'fog-pick-worker-') . '.d';
mkdir($home);
file_put_contents($home . '/FOGSyncReplicator', '');
file_put_contents($home . '/snapinpick.php', '<?php file_put_contents(__DIR__ . "/ran", getmypid() . "\n", FILE_APPEND); exit((int)file_get_contents(__DIR__ . "/exit"));');
file_put_contents($home . '/ran', '');
$scriptWas = $_SERVER['SCRIPT_FILENAME'];
$_SERVER['SCRIPT_FILENAME'] = $home . '/FOGSyncReplicator';
$service = new \FOG\Service\SyncReplicator();
$handle = new \ReflectionProperty(\FOG\Service\SyncReplicator::class, 'remoteSnapinWorker');
$handle->setAccessible(true);
$look = new \ReflectionMethod(\FOG\Service\SyncReplicator::class, '_remoteSnapinPick');
$look->setAccessible(true);
$looks = static function (bool $due, int $exit) use ($home, $service, $handle, $look): int {
    World::$pickDue = $due;
    file_put_contents($home . '/exit', (string)$exit);
    file_put_contents($home . '/ran', '');
    $look->invoke($service);
    $started = is_resource($handle->getValue($service));
    // Wait until it is a zombie: the next look collects the exit status.
    for ($i = 0; $started && $i < 3000; $i++) {
        $pid = (int)file_get_contents($home . '/ran');
        if ($pid > 0 && 1 === preg_match('/\) Z /', (string)@file_get_contents("/proc/$pid/stat"))) {
            break;
        }
        usleep(10000);
    }
    return substr_count((string)file_get_contents($home . '/ran'), "\n");
};
$runs = [];
foreach ([[false, 0], [false, 0], [true, 1], [false, 1], [false, 0], [true, 0], [false, 0]] as list($due, $exit)) {
    $runs[] = $looks($due, $exit);
}
check(
    'the snapin pick worker runs at the start, for a due pick, and once after a bad end',
    [1, 0, 1, 1, 0, 1, 0] === $runs
);
$_SERVER['SCRIPT_FILENAME'] = $scriptWas;
array_map('unlink', (array)glob($home . '/*'));
rmdir($home);
unlink(substr($home, 0, -2));

if (count(Tally::$failures)) {
    fwrite(STDERR, sprintf("FAIL (%d of %d)\n", count(Tally::$failures), Tally::$checks));
    foreach (Tally::$failures as $failure) {
        fwrite(STDERR, '  - ' . $failure . "\n");
    }
    exit(1);
}
printf("ok  %d checks passed\n", Tally::$checks);
exit(0);
