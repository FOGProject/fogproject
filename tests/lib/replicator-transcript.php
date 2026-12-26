<?php
/**
 * Runs a replicator against stubs and prints everything it would log.
 *
 * The replicators are daemons with no test coverage, and the risk in giving
 * them a shared base is not that the code stops parsing -- it is that the
 * ORDER of operations, or one of the messages, quietly changes. Diffing a
 * transcript catches exactly that, and it does so without a database, a
 * storage node, or an ftp server.
 *
 * It is deliberately not a mock framework. Every stub here answers the one
 * question the replicator asks it, and the scenarios are chosen to walk each
 * branch of the sequence once.
 *
 * Usage: php tests/lib/replicator-transcript.php <class> [<dir>]
 *   class  SyncReplicator
 *   dir    directory holding the *.class.php files, for running an older
 *          copy of the daemon against the same stubs
 */

namespace FOG;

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

define('FOG_LOG_DIR', '/var/log/fog/');
define('DS', '/');

/**
 * Scenario state, read by the stubs below.
 */
class Scenario
{
    public static $enabled = 1;
    public static $groupExists = true;
    public static $itemIDs = [];
    public static $assocCount = 0;
    public static $primary = [];
    public static $devSetting = '';
    public static $logSetting = '';
    public static $out = [];
}

/**
 * The deleteOnTarget value of each item, by id.
 *
 * Its own class, not a Scenario property: scanner-transcript.php declares a
 * different FOG\Scenario, and phpstan reads whichever it meets first.
 */
class DeleteFlags
{
    public static $byItem = [];
}

/**
 * Stands in for the API router.
 */
class Route
{
    /**
     * Returns a storage group, or null when it is gone.
     *
     * @param string $class The route class.
     * @param int    $id    The id.
     *
     * @return object|null
     */
    public static function getItem($class, $id)
    {
        if (!Scenario::$groupExists) {
            return null;
        }
        return (object)['id' => $id, 'name' => 'GroupOne'];
    }
    /**
     * Returns matching ids.
     *
     * @param string $class The route class.
     * @param array  $find  The filter.
     * @param string $field The field to pluck.
     *
     * @return array
     */
    public static function getIds($class, $find = [], $field = '')
    {
        Scenario::$out[] = sprintf(
            '[getIds %s field=%s find=%s]',
            $class,
            $field === '' ? '-' : $field,
            json_encode($find)
        );
        return Scenario::$itemIDs;
    }
    /**
     * Returns a matching count.
     *
     * @param string $class The route class.
     * @param array  $find  The filter.
     *
     * @return int
     */
    public static function getCount($class, $find = [])
    {
        Scenario::$out[] = sprintf(
            '[getCount %s find=%s]',
            $class,
            json_encode($find)
        );
        return Scenario::$assocCount;
    }
    /**
     * Returns matching rows.
     *
     * @param string $class The route class.
     * @param array  $find  The filter.
     *
     * @return array
     */
    public static function getList($class, $find = [])
    {
        Scenario::$out[] = sprintf('[getList %s]', $class);
        $rows = [];
        foreach (Scenario::$itemIDs as $id) {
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
     * Reads a field of the item. Only deleteOnTarget is scripted.
     *
     * @param string $key The field.
     *
     * @return int
     */
    public function get($key)
    {
        return (int)(DeleteFlags::$byItem[$this->id] ?? 0);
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
        return in_array($itemID, Scenario::$primary);
    }
    /**
     * Is the group the one the item is copied from? An image names this
     * method in its descriptor (#2961). With no newest-copy flag the source
     * is the primary group, so the transcript is the one it always was.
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
     * The group the item is copied from. 0: no flag is set, so the log says
     * the group is not the primary group, as it always did.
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
     * No built-in item in this transcript: every sync path replicates.
     *
     * @return bool
     */
    public function isBuiltIn()
    {
        return false;
    }
}

/**
 * Stands in for the hash cache. The cycle sends the hash rows a storage node
 * held back when it ends (#2988); the main server has none, so it does nothing.
 */
class FileHashCache
{
    /**
     * @return void
     */
    public static function flush()
    {
    }
}

/** Disabled remote picks are exercised by the Snapin replication test. */
class RemoteSnapinPickTranscript
{
    public static function disabledCopiesInGroup(int $group): array
    {
        return [];
    }
}
class_alias(RemoteSnapinPickTranscript::class, 'FOG\\Service\\RemoteSnapinPick');
// With no request the transcript is the one from before Sync now (#3848).
require_once __DIR__ . '/no-sync-now.php';

/**
 * Stands in for the database the cycle times are written to (schema 533).
 * It takes the UPDATE and says nothing, so the transcript is unchanged.
 */
class CycleTimeDb
{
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
        return $this;
    }

    /**
     * @param array $ids The node ids.
     *
     * @return bool
     */
    public function execute($ids)
    {
        return true;
    }
}

/**
 * Stands in for the real service base.
 */
abstract class FOGService
{
    // The real FOGBase declares this; the cycle times are written through it.
    public static $DB;
    public static $sleeptime = '';
    public static $logpath = '/var/log/fogcustom/';
    public static $log = '';
    public static $dev = '';
    public static $zzz = 0;
    public $procRef = [];
    public $procPipes = [];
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
     * Builds the stub, with the database stand-in the cycle times are
     * written to. Set here, not from outside the class: other test files
     * declare their own FOG\FOGService stub without $DB, and phpstan
     * resolves an outside reference against one of those.
     */
    public function __construct()
    {
        self::$DB = new CycleTimeDb();
    }
    /**
     * Returns fixture settings.
     *
     * @param mixed $keys One key or a list of them.
     *
     * @return mixed
     */
    public static function getSetting($keys)
    {
        if (is_array($keys)) {
            // Device and log come from the scenario so both the "unset,
            // fall back to the built-in default" and the "admin configured
            // it" paths are walked. The third is the sleep time, left
            // empty so the default is exercised.
            return [
                Scenario::$devSetting,
                Scenario::$logSetting,
                ''
            ];
        }
        if (false !== strpos((string)$keys, 'GLOBALENABLED')) {
            return Scenario::$enabled;
        }
        // A kind switch has no row here, and a missing row reads as on.
        if (0 === strpos((string)$keys, 'SYNCREPLICATOR')) {
            return null;
        }
        return '';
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
     * Records a line.
     *
     * @param string $string The line.
     *
     * @return void
     */
    public static function outall($string)
    {
        Scenario::$out[] = $string;
    }
    /**
     * Records a line written to a side log.
     *
     * @param string $string The line.
     * @param string $file   The log.
     *
     * @return void
     */
    public static function wlog($string, $file)
    {
        Scenario::$out[] = sprintf('[wlog %s] %s', basename($file), $string);
    }
    /**
     * Returns the nodes this host masters.
     *
     * @return array
     */
    protected function checkIfNodeMaster()
    {
        return [
            (object)[
                'id' => 7,
                'name' => 'NodeSeven',
                'storagegroupID' => 3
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
        Scenario::$out[] = sprintf(
            '[replicateItems group=%d node=%d item=%s#%d primary=%s%s%s]',
            $groupID,
            $nodeID,
            get_class($item),
            (int)($item->id ?? 0),
            $primary ? 'yes' : 'no',
            // Printed only when it is off, so the image and snapin
            // transcripts that predate the flag stay as they were.
            $delete ? '' : ' keepTargetOnly=yes',
            // Printed only when a pass names its transfer logs after another
            // log (the image pass, #2336).
            '' === $this->transferLogPath
                ? ''
                : ' transferLog=' . basename($this->transferLogPath)
        );
    }
    /**
     * Stops the running transfers of an item (#2961). The pass has none
     * here, and the call writes nothing, so the transcript is unchanged.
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
     * The master's own pin (ADR 0046, step 2), tested in
     * tests/master-self-pin.test.php. Writes nothing here, so the
     * transcript is the one from before the change.
     *
     * @param array $nodes The master records.
     *
     * @return void
     */
    protected function pinOwnMasters(array $nodes)
    {
    }
    /**
     * The image pull pass (ADR 0046, step 2), tested in
     * tests/image-pull-https.test.php. No node pulls here.
     *
     * @return void
     */
    protected function imagePullPass()
    {
    }
    /**
     * The nodes that pull an image over HTTPS: none here, so every pass is
     * the FTP push it was (tests/pulls-image-over-https.test.php).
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
        Scenario::$out[] = '[serviceRun end]';
    }
}

$util = dirname(__DIR__, 2) . '/packages/web/src/Util';
require_once $util . '/SyncPathRules.php';
require_once $util . '/ServiceLog.php';

$class = $argv[1] ?? 'SyncReplicator';
$dir = $argv[2] ?? (dirname(__DIR__, 2) . '/packages/web/src/Service');

if (is_readable($dir . '/FOGReplicator.php')) {
    // Publishes the FOGService stub above as FOG\Service\FOGService,
    // the name FOGReplicator extends since Move 2.
    require_once dirname(__DIR__) . '/lib/stub-buckets.php';
    // The cycle times go through NodeWrites since #2988. An older tree under
    // diff has no such file.
    foreach (['NodeReportClient', 'NodeWrites'] as $nodeClass) {
        if (is_readable($dir . '/' . $nodeClass . '.php')) {
            require_once $dir . '/' . $nodeClass . '.php';
        }
    }
    // The data state that the image list asks for (#3690).
    require_once dirname(__DIR__, 2) . '/packages/web/src/Util/ImagingEngine.php';
    require_once $dir . '/FOGReplicator.php';
}
// PSR-4: the basename is the class name exactly, no lowercasing and no
// .class.php suffix. The old spelling is still accepted so the "check out an
// older tree into /tmp and diff the transcripts" workflow in this file's
// header keeps working across the move.
if (is_readable($dir . '/' . $class . '.php')) {
    require_once $dir . '/' . $class . '.php';
} else {
    require_once $dir . '/' . strtolower($class) . '.class.php';
}

$scenarios = [
    'globally disabled' => [
        'enabled' => 0
    ],
    'storage group has gone' => [
        'groupExists' => false
    ],
    'nothing enabled to replicate' => [
        'itemIDs' => []
    ],
    'enabled but nothing associated' => [
        'itemIDs' => [11, 22],
        'assocCount' => 0
    ],
    'two items, one primary to this group' => [
        'itemIDs' => [11, 22],
        'assocCount' => 2,
        'primary' => [11]
    ],
    // Only the sync replicator reads the flag: item 11 deletes a file that
    // exists only on a target, item 22 keeps it.
    'one item deletes target-only files' => [
        'itemIDs' => [11, 22],
        'assocCount' => 2,
        'primary' => [11, 22],
        'deleteOnTarget' => [11 => 1]
    ],
    // The admin has set both, so the built-in defaults must NOT win. This
    // scenario exists because a log path built from the wrong variable
    // still lands in the right place when logpath and FOG_LOG_DIR happen
    // to agree -- which they do on a default install, and which made an
    // earlier version of this harness blind to exactly that regression.
    'log path and console device configured' => [
        'itemIDs' => [11],
        'assocCount' => 1,
        'primary' => [11],
        'devSetting' => '/dev/tty9',
        'logSetting' => 'custom-name.log'
    ]
];

foreach ($scenarios as $name => $state) {
    Scenario::$enabled = 1;
    Scenario::$groupExists = true;
    Scenario::$itemIDs = [];
    Scenario::$assocCount = 0;
    Scenario::$primary = [];
    DeleteFlags::$byItem = [];
    Scenario::$devSetting = '';
    Scenario::$logSetting = '';
    Scenario::$out = [];
    foreach ($state as $key => $value) {
        if ('deleteOnTarget' === $key) {
            DeleteFlags::$byItem = $value;
            continue;
        }
        Scenario::${$key} = $value;
    }
    // Bucketed first, flat as the fallback: Move 2 put the daemons in
    // FOG\Service, and the flat spelling keeps the "diff this transcript
    // against an older checkout" workflow in this file's header working.
    $fqcn = 'FOG\\Service\\' . $class;
    if (!class_exists($fqcn, false)) {
        $fqcn = __NAMESPACE__ . '\\' . $class;
    }
    $svc = new $fqcn();
    printf("=== %s :: %s ===\n", $class, $name);
    printf("log=%s dev=%s zzz=%s\n", $svc::$log, $svc::$dev, $svc::$zzz);
    $svc->serviceRun();
    foreach (Scenario::$out as $line) {
        echo '  ' . $line . "\n";
    }
    echo "\n";
}
