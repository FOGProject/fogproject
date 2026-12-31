<?php
/**
 * StorageGroup::getOptimalStorageNode() picks the least-loaded node.
 *
 * It used to read `clientload` off the serialized storagenode row. The 1.6
 * serializer carries no such field, so every node compared as null < null,
 * nothing beat the first node, and a whole lab of unicast deploys queued on
 * one node while the group's other nodes took nothing (forums 18310).
 *
 * The real StorageGroup.php runs here against stub collaborators. The router
 * stub serializes a node with the fields the real Route getter emits for a
 * storagenode -- the columns plus online, storagegroup and location_url --
 * and no `clientload`. The node stub answers getClientLoad() from a table.
 *
 * Usage: php tests/optimal-node-balances-load.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG;

// The one builder of the verification rows the real DeployPolicy reads (#2429).
require_once __DIR__ . '/lib/verify-rows.php';

if (!function_exists('FOG\_')) {
    /**
     * Stands in for ext-gettext when it is absent.
     *
     * @param string $msgid The message.
     *
     * @return string
     */
    function _($msgid)
    {
        return $msgid;
    }
}

/**
 * Holds the nodes of the test group: id => [max, busy].
 */
class LoadNodes
{
    public static $all = [];
}

/**
 * Stands in for the ORM base: a field bag and the hook manager.
 */
abstract class LoadController
{
    public static $HookManager;
    public $data = [];
    /**
     * Reads a field.
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key = '')
    {
        return $this->data[$key] ?? null;
    }
    /**
     * The queued states, as TaskState answers them.
     *
     * @return array
     */
    public static function getQueuedStates()
    {
        return [0, 1, 2];
    }
    /**
     * The in-progress state.
     *
     * @return int
     */
    public static function getProgressState()
    {
        return 3;
    }
    /**
     * One node, or null.
     *
     * @param int $id The id.
     *
     * @return object|null
     */
    protected static function storageNodeItem($id)
    {
        return LoadRoute::getItem('storagenode', $id);
    }
}

/**
 * Referenced by StorageGroup's imports; unused here.
 */
class LoadNodeManager
{
}

/**
 * Stands in for the API router.
 */
class LoadRoute
{
    private static $_data = '';
    /** @var array the filter of the last listem() call */
    public static $lastFind = [];
    /**
     * Lists the nodes asked for. Without $inputoverride the real one follows
     * the page of the request. That page is past the end here, so the list is
     * empty (#4407).
     *
     * @param string $class         The route class.
     * @param array  $find          The filter.
     * @param bool   $inputoverride Whether the request is ignored.
     *
     * @return void
     */
    public static function listem($class, $find = [], $inputoverride = false)
    {
        self::$lastFind = $find;
        $rows = [];
        foreach ($inputoverride ? (array)$find['id'] : [] as $id) {
            $rows[] = ['id' => $id];
        }
        self::$_data = (string)json_encode(['data' => $rows]);
    }
    /**
     * Returns what listem() produced.
     *
     * @return string
     */
    public static function getData()
    {
        return self::$_data;
    }
    /**
     * Counts a node's active tasks: its `busy` value.
     *
     * @param string $class The route class.
     * @param array  $find  The filter.
     *
     * @return int
     */
    public static function getCount($class, $find = [])
    {
        return LoadNodes::$all[$find['storagenodeID']]['busy'];
    }
    /**
     * Serializes one node the way the real getter does: no clientload.
     *
     * @param string $class The route class.
     * @param int    $id    The id.
     *
     * @return object|null
     */
    public static function getItem($class, $id)
    {
        if (!isset(LoadNodes::$all[$id])) {
            return null;
        }
        return (object)[
            'id' => $id,
            'isEnabled' => 1,
            'maxClients' => LoadNodes::$all[$id]['max'],
            'online' => true,
            'storagegroup' => null,
            'location_url' => 'http://10.0.0.' . $id . '/fog',
        ];
    }
}

/**
 * A storage node whose load comes from the test's table.
 */
class LoadStorageNode
{
    private $_id;
    /**
     * Builds the node.
     *
     * @param int $id The id.
     */
    public function __construct($id)
    {
        $this->_id = (int)$id;
    }
    /**
     * The load the real model computes from the task table.
     *
     * @return float
     */
    public function getClientLoad()
    {
        $n = LoadNodes::$all[$this->_id];
        return (float)$n['busy'] / $n['max'];
    }
    /**
     * Whether the node exists.
     *
     * @return bool
     */
    public function isValid()
    {
        return isset(LoadNodes::$all[$this->_id]);
    }
    /**
     * Reads a field from the test's table.
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key = 'id')
    {
        $n = LoadNodes::$all[$this->_id];
        $map = [
            'id' => $this->_id,
            'isEnabled' => $n['enabled'] ?? 1,
            'maxClients' => $n['max'],
            'online' => $n['online'] ?? true,
            'usedtasks' => [1, 15, 17],
        ];
        return $map[$key] ?? null;
    }
    /**
     * Whether this node failed the host recently.
     *
     * @return bool
     */
    public function getNodeFailure()
    {
        return LoadNodes::$all[$this->_id]['failed'] ?? false;
    }
}

/**
 * Swallows hook events.
 */
class LoadHookStub
{
    /**
     * Does nothing.
     *
     * @param string $event The event.
     * @param array  $args  The arguments.
     *
     * @return void
     */
    public function processEvent($event, $args = [])
    {
    }
}

/**
 * Stands in for the FOGBase the REAL FOG\Util\DeployPolicy (#2429) extends:
 * the setting it reads and the database handle it queries. Nothing else of
 * the policy is stubbed, so its rule and its messages are the real ones.
 */
class LoadBase
{
    /** @var LoadVerifyDb|null the database handle */
    public static $DB;
    /** @var array the settings */
    public static $settings = ['IMAGEVERIFYDEPLOYPOLICY' => 'off'];
    /**
     * Reads a setting.
     *
     * @param string $key The setting.
     *
     * @return mixed
     */
    public static function getSetting($key)
    {
        return self::$settings[$key] ?? null;
    }
}

/**
 * The one data source of the real policy: the verification query. A node in
 * `$verified` has a row verified at the image's generation (3); any other
 * node has no row. Each query's node ids are kept.
 */
class LoadVerifyDb extends \VerifiedSetDb
{
}

/**
 * The image the refusal message names.
 */
class LoadImage
{
    /**
     * Reads a field.
     *
     * @param string $key The field.
     *
     * @return string
     */
    public function get($key = '')
    {
        return 'name' === $key ? 'win' : '';
    }
}

/**
 * Stands in for the storage pools: the nodes that cannot serve the image.
 */
class LoadStoragePaths
{
    /** @var int[] */
    public static $out = [];
    /** @var int how often it was asked */
    private static $_asked = 0;
    /**
     * How often it was asked since the last call.
     *
     * @phpstan-impure
     *
     * @return int
     */
    public static function asked(): int
    {
        $asked = self::$_asked;
        self::$_asked = 0;
        return $asked;
    }
    /**
     * @param int   $imageID The image.
     * @param int[] $nodeIDs The nodes.
     *
     * @return int[]
     */
    public static function servableNodes(int $imageID, array $nodeIDs): array
    {
        self::$_asked++;
        return array_values(array_diff($nodeIDs, self::$out));
    }
}

// Uniquely named stubs, aliased onto the names the real file imports.
// Declaring `class Route` here would give PHPStan's tests pass a second
// FOG\Route beside the other tests' stubs, and it would check their calls
// against this one.
class_alias(LoadController::class, 'FOG\\Base\\FOGController');
class_alias(LoadNodeManager::class, 'FOG\\Managers\\StorageNodeManager');
class_alias(LoadRoute::class, 'FOG\\Router\\Route');
class_alias(LoadStorageNode::class, 'FOG\\Items\\StorageNode');
class_alias(LoadBase::class, 'FOG\\Base\\FOGBase');
class_alias(LoadImage::class, 'FOG\\Items\\Image');
class_alias(LoadStoragePaths::class, 'FOG\\Util\\StoragePaths');
// The real policy and the real rule it reads, over the stubs above.
require_once dirname(__DIR__) . '/packages/web/src/Exception/DeployRefused.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/ImageIntegrity.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/WimEdition.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/DeployPolicy.php';
require_once dirname(__DIR__) . '/packages/web/src/Items/StorageGroup.php';

LoadController::$HookManager = new LoadHookStub();
LoadBase::$DB = new LoadVerifyDb();

/**
 * Builds the real StorageGroup over the given nodes.
 *
 * @param array $nodes id => [max, busy, ...]
 *
 * @return object
 */
function group(array $nodes)
{
    LoadNodes::$all = $nodes;
    $group = (new \ReflectionClass('FOG\\Items\\StorageGroup'))
        ->newInstanceWithoutConstructor();
    $data = new \ReflectionProperty('FOG\\Base\\FOGController', 'data');
    $data->setAccessible(true);
    $data->setValue(
        $group,
        [
            'id' => 1,
            'name' => 'lab',
            // As loadEnablednodes() builds it: no disabled node, and no node
            // with Max Clients 0.
            'enablednodes' => array_keys(
                array_filter(
                    $nodes,
                    function ($n) {
                        return ($n['enabled'] ?? 1) && $n['max'] >= 1;
                    }
                )
            ),
            'allnodes' => array_keys($nodes),
        ]
    );
    return $group;
}

/**
 * Runs getOptimalStorageNode() on a group of the given nodes.
 *
 * @param array    $nodes   id => [max, busy]
 * @param int|null $imageID the image, for the deploy policy; null for none
 *
 * @return int|string the chosen node id, or "threw: <message>", so an
 *                    unexpected throw fails a named check, not the whole run
 */
function pick(array $nodes, $imageID = null)
{
    try {
        return group($nodes)->getOptimalStorageNode($imageID)->get('id');
    } catch (\Throwable $e) {
        return 'threw: ' . $e->getMessage();
    }
}

/**
 * Runs getOverflowNode() for a host on node 1. `busy` is the active count.
 *
 * @param array    $nodes   id => [max, busy, enabled?, online?, failed?]
 * @param int|null $imageID the image, for the deploy policy; null for none
 *
 * @return int|null the node to move to, or null to stay
 */
function overflow(array $nodes, $imageID = null)
{
    $got = group($nodes)->getOverflowNode(new LoadStorageNode(1), 7, $imageID);
    return $got ? $got->get('id') : null;
}

$results = [];

// getOverflowNode() writes to the error log when a host must wait.
$log = tempnam(sys_get_temp_dir(), 'overflow-log-');
ini_set('error_log', $log);
/**
 * Returns what the error log gained since the last call, and clears it.
 *
 * @return string
 */
function takeLog()
{
    global $log;
    $text = (string)file_get_contents($log);
    file_put_contents($log, '');
    return $text;
}

// The forum report: the master already holds a full queue, two other nodes
// hold nothing. The next deploy must go to an idle node.
$got = pick([
    1 => ['max' => 10, 'busy' => 10],
    2 => ['max' => 10, 'busy' => 0],
    3 => ['max' => 10, 'busy' => 0],
]);
$results[] = [2 === $got, 'a busy master loses to an idle node (got ' . $got . ')'];

// Load is relative to maxClients: 3 of 10 beats 2 of 4.
$got = pick([
    1 => ['max' => 4, 'busy' => 2],
    2 => ['max' => 10, 'busy' => 3],
]);
$results[] = [2 === $got, 'the lower load ratio wins (got ' . $got . ')'];

// getOverflowNode(): node 1 holds the host's own task, so its active count
// includes the host.
$idle = ['max' => 10, 'busy' => 0];

// The forum report: 30 tasks on the master, two idle nodes.
$got = overflow([1 => ['max' => 10, 'busy' => 30], 2 => $idle, 3 => $idle]);
$results[] = [
    2 === $got,
    'an over-capacity node overflows to an idle node (got ' . var_export($got, true) . ')'
];

// At exactly maxClients the host fits, so it stays.
$got = overflow([1 => ['max' => 10, 'busy' => 10], 2 => $idle]);
$results[] = [
    null === $got,
    'a node at its limit keeps the host (got ' . var_export($got, true) . ')'
];

// One over the limit moves.
$got = overflow([1 => ['max' => 10, 'busy' => 11], 2 => $idle]);
$results[] = [
    2 === $got,
    'one task over the limit moves (got ' . var_export($got, true) . ')'
];

// The node with the most free slots wins; a full node is no candidate.
$got = overflow([
    1 => ['max' => 10, 'busy' => 20],
    2 => ['max' => 10, 'busy' => 10],
    3 => ['max' => 10, 'busy' => 5],
]);
$results[] = [
    3 === $got,
    'the node with the most free slots wins (got ' . var_export($got, true) . ')'
];

// Disabled, unreachable and recently failed nodes are skipped.
$got = overflow([
    1 => ['max' => 10, 'busy' => 20],
    2 => $idle + ['enabled' => 0],
    3 => $idle + ['online' => false],
    4 => $idle + ['failed' => true],
]);
$results[] = [
    null === $got,
    'disabled, offline and failed nodes are skipped (got ' . var_export($got, true) . ')'
];
$text = takeLog();
$results[] = [
    1 === substr_count($text, 'FOG storage node overflow:')
    && false !== strpos($text, 'node id 1 has 20 tasks, over its Max Clients 10, so host id 7')
    && false !== strpos($text, 'node id 2 is disabled or has Max Clients 0')
    && false !== strpos($text, 'node id 3 did not answer on its SSH or web port')
    && false !== strpos($text, 'node id 4 failed this host recently'),
    'a host that must wait logs each node and why (got ' . trim($text) . ')'
];

// A node with Max Clients 0 is not in enablednodes, and is still named.
overflow([1 => ['max' => 10, 'busy' => 12], 2 => ['max' => 0, 'busy' => 0]]);
$text = takeLog();
$results[] = [
    false !== strpos($text, 'no node to take it: node id 2 is disabled or has Max Clients 0'),
    'a node with Max Clients 0 is logged (got ' . trim($text) . ')'
];

// A full node is named with its count.
overflow([1 => ['max' => 10, 'busy' => 12], 2 => ['max' => 10, 'busy' => 10]]);
$text = takeLog();
$results[] = [
    false !== strpos($text, 'node id 2 is full (10 tasks, Max Clients 10)'),
    'a full node is logged with its count (got ' . trim($text) . ')'
];

// A group of one node has nowhere to go.
$got = overflow([1 => ['max' => 10, 'busy' => 30]]);
$results[] = [
    null === $got,
    'a one-node group keeps the host (got ' . var_export($got, true) . ')'
];
$text = takeLog();
$results[] = [
    false !== strpos($text, 'no node to take it: no other enabled node'),
    'a one-node group logs that it has no other node (got ' . trim($text) . ')'
];

// A host that moves, or fits, writes nothing.
overflow([1 => ['max' => 10, 'busy' => 11], 2 => $idle]);
overflow([1 => ['max' => 10, 'busy' => 10], 2 => $idle]);
$text = takeLog();
$results[] = ['' === $text, 'a host that moves or fits logs nothing (got ' . trim($text) . ')'];

// A tie keeps the first node, as before.
$got = pick([
    1 => ['max' => 10, 'busy' => 0],
    2 => ['max' => 10, 'busy' => 0],
]);
$results[] = [1 === $got, 'a tie keeps the first node (got ' . $got . ')'];

// The deploy policy (#2429). Node 2 is idle and has no verified copy; node 3
// holds 4 tasks and has one.
$lopsided = [
    1 => ['max' => 10, 'busy' => 8],
    2 => ['max' => 10, 'busy' => 0],
    3 => ['max' => 10, 'busy' => 4],
];
LoadBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'require';
LoadVerifyDb::$verified = [1, 3];
$got = pick($lopsided, 9);
$results[] = [
    3 === $got,
    'require: the least-loaded VERIFIED node wins, not the idle unverified one (got ' . var_export($got, true) . ')'
];
takeLog();
LoadVerifyDb::$verified = [];
$thrown = null;
try {
    // The real call, not pick(): this case needs the exception object.
    group($lopsided)->getOptimalStorageNode(9);
} catch (\Exception $e) {
    $thrown = $e;
}
$results[] = [
    $thrown instanceof \FOG\Exception\DeployRefused
        && 'Image win has no verified copy on any node in storage group lab (policy Require Verified)' === $thrown->getMessage(),
    'require: no verified node throws the real refusal naming the image and the group'
];
$results[] = [
    '' === takeLog(),
    'require: no verified node does not reach the fallback node'
];
// A verified node that does not answer the probe is still the only choice:
// the fallback stays inside the verified ids.
LoadVerifyDb::$verified = [3];
$got = pick(
    [
        1 => ['max' => 10, 'busy' => 0],
        2 => ['max' => 10, 'busy' => 0],
        3 => ['max' => 10, 'busy' => 0, 'online' => false],
    ],
    9
);
$results[] = [
    3 === $got,
    'require: the fallback is a verified node (got ' . var_export($got, true) . ')'
];
takeLog();
LoadBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'off';
LoadVerifyDb::$verified = [];
$queriesBefore = count(LoadVerifyDb::$queries);
$got = pick($lopsided, 9);
$results[] = [
    2 === $got && $queriesBefore === count(LoadVerifyDb::$queries),
    'off: the idle unverified node still wins, and no verification query runs (got ' . var_export($got, true) . ')'
];
LoadBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'warn';
$got = pick($lopsided, 9);
$results[] = [
    2 === $got && $queriesBefore === count(LoadVerifyDb::$queries),
    'warn: the idle unverified node still wins, and no verification query runs (got ' . var_export($got, true) . ')'
];
LoadBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'require';
$got = pick($lopsided);
$results[] = [
    is_int($got) && $queriesBefore === count(LoadVerifyDb::$queries),
    'no image id: the policy is not consulted, even under require'
];
// getOverflowNode(): node 1 holds 30 tasks, node 2 is idle and unverified,
// node 3 is idle and verified.
LoadVerifyDb::$verified = [1, 3];
$wide = [
    1 => ['max' => 10, 'busy' => 30],
    2 => $idle,
    3 => $idle,
];
$got = overflow($wide, 9);
$results[] = [
    3 === $got,
    'require: overflow takes a verified node only (got ' . var_export($got, true) . ')'
];
takeLog();
LoadVerifyDb::$verified = [1];
$got = overflow($wide, 9);
$results[] = [
    null === $got,
    'require: with no verified node to move to the host stays (got ' . var_export($got, true) . ')'
];
$text = takeLog();
$results[] = [
    false !== strpos($text, 'node id 2 has no verified copy of the image')
        && false !== strpos($text, 'node id 3 has no verified copy of the image'),
    'require: the overflow log names each node without a verified copy (got ' . trim($text) . ')'
];
LoadBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'off';
$got = overflow($wide, 9);
$results[] = [
    2 === $got,
    'off or warn: overflow takes the first node with room, verified or not (got ' . var_export($got, true) . ')'
];
takeLog();

// deployNodeIDs(): the enabled nodes when any exist, else every node. The
// master pick and the optimal pick both start from it, so each is driven and
// the ids its node list was asked for are read back.
$mixed = [
    1 => ['max' => 10, 'busy' => 0],
    2 => ['max' => 10, 'busy' => 0, 'enabled' => 0],
    3 => ['max' => 10, 'busy' => 0],
];
$results[] = [
    [1, 3] === array_values(group($mixed)->deployNodeIDs()),
    'deployNodeIDs(): the enabled nodes when any exist'
];
$none = [
    1 => ['max' => 10, 'busy' => 0, 'enabled' => 0],
    2 => ['max' => 0, 'busy' => 0],
];
$results[] = [
    [1, 2] === array_values(group($none)->deployNodeIDs()),
    'deployNodeIDs(): every node when none is enabled'
];
/**
 * The node ids a pick asked the router for, or the exception it threw. A
 * throw is a failed named check, not a crash of the whole test.
 *
 * @param object $group  The group.
 * @param string $method The pick: getOptimalStorageNode or getMasterStorageNode.
 *
 * @return array|string The ids, or 'threw: <message>'.
 */
function listedIDs($group, $method)
{
    try {
        $group->$method();
    } catch (\Throwable $e) {
        return 'threw: ' . $e->getMessage();
    }
    return array_values((array)LoadRoute::$lastFind['id']);
}
$got = listedIDs(group($mixed), 'getOptimalStorageNode');
$results[] = [
    [1, 3] === $got,
    'getOptimalStorageNode() lists the enabled nodes (got ' . json_encode($got) . ')'
];
$got = listedIDs(group($none), 'getOptimalStorageNode');
$results[] = [
    [1, 2] === $got,
    'getOptimalStorageNode() lists every node when none is enabled (got ' . json_encode($got) . ')'
];
$got = listedIDs(group($mixed), 'getMasterStorageNode');
$results[] = [
    [1, 3] === $got,
    'getMasterStorageNode() lists the enabled nodes (got ' . json_encode($got) . ')'
];
$got = listedIDs(group($none), 'getMasterStorageNode');
$results[] = [
    [1, 2] === $got,
    'getMasterStorageNode() lists every node when none is enabled (got ' . json_encode($got) . ')'
];
// A storage pool that is off or not mounted (#4172).
$two = [1 => ['max' => 10, 'busy' => 0], 2 => ['max' => 10, 'busy' => 5]];
foreach ([
    'the idle node cannot serve, so the busy one is picked' => [[1], $two, 5, 2],
    'no node can serve, so the pick stays' => [[1, 2], $two, 5, 1],
    'a pick with no image does not ask' => [[1], $two, null, 1],
    'one node is no choice, so nothing is asked' => [[1], [1 => $two[1]], 5, 1]
] as $what => list($out, $nodes, $imageID, $want)) {
    LoadStoragePaths::$out = $out;
    LoadStoragePaths::asked();
    $got = pick($nodes, $imageID);
    $asks = null !== $imageID && count($nodes) > 1 ? 1 : 0;
    $results[] = [$want === $got && $asks === LoadStoragePaths::asked(), "storage pools: $what (got $got)"];
}
$full = [1 => ['max' => 1, 'busy' => 5], 2 => $idle, 3 => ['max' => 10, 'busy' => 5], 4 => ['max' => 1, 'busy' => 1]];
LoadStoragePaths::$out = [2];
LoadStoragePaths::asked();
takeLog();
$got = overflow($full, 5);
$results[] = [3 === $got && 1 === LoadStoragePaths::asked(), 'storage pools: an overflow skips a node that cannot serve, and asks once (got ' . $got . ')'];
LoadStoragePaths::$out = [2, 3];
$got = overflow($full, 5);
$results[] = [
    null === $got && false !== strpos(takeLog(), 'the storage pool of the image on node id 2 is off or not mounted, or the image moves'),
    'storage pools: with no other node that can serve the host stays, and the log says why'
];
LoadStoragePaths::asked();
overflow([1 => ['max' => 1, 'busy' => 5], 4 => $full[4]], 5);
$results[] = [0 === LoadStoragePaths::asked(), 'storage pools: with every node full nothing is asked'];
LoadStoragePaths::$out = [];
unlink($log);

$failed = 0;
foreach ($results as [$ok, $what]) {
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
}
exit($failed ? 1 : 0);
