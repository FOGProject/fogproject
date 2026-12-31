<?php
/**
 * FOGSyncReplicator copies one sync item to chosen storage nodes (#3848).
 *
 * This runs the REAL SyncReplicator and FOGReplicator on the REAL
 * replicateItems() (tests/lib/replicate-items-harness.php) and the REAL
 * SyncItemLock. Only the outside world is stubbed: the router, the service
 * base, lftp, FTP (a target node is a folder of this machine), the named locks
 * and the table of the requests. The SQL of the requests runs in
 * tests/sync-now-db.test.php, and the real locks in
 * tests/sync-item-lock-db.test.php.
 *
 * It checks:
 *  - of three members of a group, only the chosen one gets a file, a delete or
 *    a syncStates row;
 *  - the steps of one node, the three copies, and that the compare after the
 *    third one changes nothing;
 *  - a requested and a scheduled copy of one item never run together;
 *  - what stops a copy, what does not, and what a restart does;
 *  - a target that does not answer while its copy runs: the row says so;
 *  - no answer of the main server starts nothing and stops nothing;
 *  - a lock that is lost during a compare: nothing is changed without it;
 *  - a file over 10 MiB is done only after a full compare;
 *  - when the service looks, and that a look inside a pass leaves the pass as
 *    it was.
 *
 * Usage: php tests/sync-now-service.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

// The stubs live in a namespace of their own and are aliased to the real names
// further down, so phpstan does not mix them up with those of other tests.
namespace FOG\SyncNowTest;

require_once __DIR__ . '/lib/replicate-items-harness.php';

\FogTestHarness::boot('sync-now-service');

/**
 * The state of the world, which the stubs read.
 */
class World
{
    /** @var string The folder that holds one folder for each node. */
    public static $work = '';
    /** @var array [itemID => its fields] */
    public static $items = [];
    /** @var int[] The master records of this machine. */
    public static $mine = [1];
    /** @var array Setting key => value. A key that is not here is a missing row. */
    public static $settings = [];
    /** @var array [rowID => a row of SyncNow::take()], the active requests. */
    public static $requests = [];
    /** @var array Each report: [rowID, state, message]. */
    public static $reports = [];
    /** @var int[][] The sources of each take(). */
    public static $takes = [];
    /** @var bool Whether the main server takes a report. */
    public static $takesReports = true;
    /** @var string[] The log of the service. */
    public static $log = [];
    /** @var array The transfers: [proc => ['host', 'log', 'running']]. */
    public static $runs = [];
    /** @var array Each stopped transfer: the proc. */
    public static $stopped = [];
    /** @var string[] Each file that was deleted on a target. */
    public static $deleted = [];
    /** @var string[] The target addresses that refuse a connection. */
    public static $down = [];
    /** @var string[] The target addresses that refuse the login. */
    public static $badLogin = [];
    /** @var array Each FTP connection: [address, user, password, port, timeout]. */
    public static $dialed = [];
    /** @var int How many FTP connections were closed. */
    public static $closed = 0;
    /** @var int How many times the database connection was closed. */
    public static $released = 0;
    /** @var array The calls of the image pass: [item, delete flag, transfer log]. */
    public static $images = [];
    /** @var callable|null Runs in each call of the image pass. */
    public static $onImage = null;
    /** @var array Lock name => who holds it: 'me' or 'other'. */
    public static $locks = [];
    /** @var mixed The Copier of the last service. */
    public static $copier = null;
    /** @var bool Whether take() fails. */
    public static $takeError = false;
    /** @var bool Whether the lock query fails. */
    public static $lockError = false;
    /** @var callable|null Runs when a compare asks a target for a hash. */
    public static $onHash = null;

    /**
     * One value of this class, read through a call: a static analysis then
     * does not take it for the value that the test set before.
     *
     * @return mixed
     */
    public static function now(string $name)
    {
        return self::${$name};
    }

    /**
     * The transfers that run now, as the last number of the target address.
     *
     * @return int[]
     */
    public static function running(): array
    {
        $out = [];
        foreach (self::$runs as $run) {
            if ($run['running']) {
                $out[] = (int)substr((string)strrchr($run['host'], '.'), 1);
            }
        }
        sort($out);
        return $out;
    }
}

/**
 * A target node reads through ftp://: the path is a real file of this machine.
 */
class FtpWrap
{
    /** @var resource|null Set by PHP when the wrapper is used with a context. */
    public $context;
    /** @var resource|null */
    private $_file = null;

    public function stream_open(string $url, string $mode, int $opts, ?string &$opened): bool
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $this->_file = is_file($path) ? (fopen($path, 'rb') ?: null) : null;
        return null !== $this->_file;
    }

    /** @return string|false */
    public function stream_read(int $n)
    {
        return fread($this->_file, $n);
    }

    public function stream_seek(int $to, int $from = SEEK_SET): bool
    {
        return 0 === fseek($this->_file, $to, $from);
    }

    public function stream_tell(): int
    {
        return (int)ftell($this->_file);
    }

    public function stream_eof(): bool
    {
        return feof($this->_file);
    }

    public function stream_stat(): array
    {
        return (array)fstat($this->_file);
    }
}

/** The web server of a target node: it answers gethash.php only. */
class HashUrl
{
    public function isAvailable(): array
    {
        return [true];
    }

    public function process(string $url, string $method = '', array $data = []): array
    {
        if (false === strpos($url, 'gethash.php')) {
            return [''];
        }
        if (null !== World::$onHash) {
            (World::$onHash)();
        }
        return [\FOGTest\Svc::getHash((string)base64_decode($data['file']))];
    }
}
stream_wrapper_unregister('ftp');
stream_wrapper_register('ftp', FtpWrap::class);

\ReplicateItemsHarness::load(
    <<<'PHP'
    public $_link;
    public $cwd = '';
    private $_failure = '';
    public function connect($host = '', $port = 0, $timeout = 90) {
        $this->_link = $this;
        \FOG\SyncNowTest\World::$dialed[] = [$this->host, $this->username, $this->password, $port, $timeout];
        $this->_failure = in_array($this->host, \FOG\SyncNowTest\World::$down, true) ? 'connect'
            : (in_array($this->host, \FOG\SyncNowTest\World::$badLogin, true) ? 'login' : '');
        return '' === $this->_failure;
    }
    public function close() { \FOG\SyncNowTest\World::$closed++; return true; }
    public function lastFailure() { return $this->_failure; }
    public function size($p) { clearstatcache(); return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { clearstatcache(); return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { \FOG\SyncNowTest\World::$deleted[] = $p; return is_file($p) && unlink($p); }
    public function chdirStub($p) { $this->cwd = $p; return is_dir($p); }
    public function pwdStub() { return $this->cwd; }
    public function rawlist($arg) {
        clearstatcache();
        $dir = 0 === strpos($arg, '-a ') ? substr($arg, 3) : $arg;
        $lines = [];
        foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
            $full = $dir . '/' . $name;
            $lines[] = sprintf(
                '%s    1 0        0        %8d Dec 02 12:00 %s',
                is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--',
                is_dir($full) ? 4096 : filesize($full),
                $name
            );
        }
        return $lines;
    }
PHP
    ,
    true
);
// The nodes of the pass: enabled ones, with the filters of the real router.
\FOGTest\Route::$filter = true;

// The real replicateItems(), with a handle for each transfer. phpstan does not
// know its parent, which the harness makes with eval().
eval(<<<'PHP'
namespace FOG\SyncNowTest;
class Copier extends \FOGTest\Svc
{
    public $mayChange;

    public function mayChangeTarget(): bool
    {
        return ($this->mayChange)();
    }

    public function isRunning($proc)
    {
        return World::$runs[$proc]['running'] ?? false;
    }

    // The process table reads the exit code with the status (#4439).
    public function getProcStatus($proc)
    {
        $running = $this->isRunning($proc);
        return ['running' => $running, 'signaled' => false, 'exitcode' => $running ? -1 : 0, 'pid' => 0];
    }

    public function startTasking($cmd, $log, $i, $t, $n, $runAs = null, $stdin = null)
    {
        if (false === parent::startTasking($cmd, $log, $i, $t, $n, $runAs, $stdin)) {
            return false;
        }
        $proc = 'run' . count(World::$runs);
        preg_match('/10\.0\.0\.\d+/', (string)end($this->started), $m);
        World::$runs[$proc] = ['host' => $m[0] ?? '', 'log' => $log, 'running' => true];
        $this->procRef[$t][$n][$i] = $proc;
        return null;
    }
}
PHP
);

/**
 * Stands in for the API router, for the replicator itself.
 */
class Route
{
    /** @return object|null */
    public static function getItem(string $class, int $id)
    {
        return \FOGTest\Route::getItem($class, $id);
    }

    /** The items that match the flags of the filter, or the groups of an item. */
    public static function getIds(string $class, array $find = [], string $field = ''): array
    {
        if (in_array($class, ['image', 'imageassociation'], true)) {
            return [20, 21];
        }
        if ('syncpathassociation' === $class) {
            return array_values(array_filter((array)$find['syncpathID'], static function ($id) use ($find) {
                return in_array($find['storagegroupID'], World::$items[$id]['storagegroups'], true);
            }));
        }
        return 'syncpath' !== $class ? [] : array_keys(array_filter(World::$items, static function (array $item): bool {
            return $item['isEnabled'] && $item['toReplicate'];
        }));
    }

    public static function getCount(string $class, array $find = []): int
    {
        return count(self::getIds($class, $find));
    }

    public static function getList(string $class, array $find = []): array
    {
        if ('storagenode' === $class) {
            return array_values(array_intersect_key(\FOGTest\Route::$nodes, array_flip((array)$find['id'])));
        }
        return array_map(static function ($id): object {
            return (object)['id' => $id, 'name' => World::$items[$id]['name'] ?? 'image' . $id];
        }, array_values((array)$find['id']));
    }
}

/**
 * Stands in for the SyncPath model, with the constants of the real one.
 */
class SyncPath
{
    const EXCLUDED_SUFFIX = '.key';
    const EXCLUDED_REGEX = '.srvprivate';
    /** @var string What Svc::shortName() reports. */
    public $type = 'SyncPath';
    /** @var int */
    public $id;

    public function __construct(int $id)
    {
        $this->id = $id;
    }

    /** @return mixed */
    public function get(string $field)
    {
        return 'id' === $field ? $this->id : (World::$items[$this->id][$field] ?? '');
    }

    public function isBuiltIn(): bool
    {
        return false;
    }

    public static function isExcluded(string $path): bool
    {
        return self::EXCLUDED_SUFFIX === substr($path, -strlen(self::EXCLUDED_SUFFIX));
    }

    public static function getPrimaryGroup(int $groupID, int $itemID): bool
    {
        return $groupID === World::$items[$itemID]['storagegroups'][0];
    }
}

/**
 * An image of the image pass. Its copy is only noted.
 */
class Image
{
    /** @var int */
    public $id;

    public function __construct(int $id)
    {
        $this->id = $id;
    }

    /** @return mixed */
    public function get(string $field)
    {
        return 'id' === $field ? $this->id : 'image' . $this->id;
    }

    public static function isReplicationSource(int $groupID, int $itemID): bool
    {
        return false;
    }

    public static function replicationSourceGroupID(int $itemID): int
    {
        return 0;
    }
}

/**
 * Stands in for the real service base.
 */
abstract class FOGService
{
    /** @var object|null */
    public static $DB;
    /** @var object|null The connection that the copier uses too. */
    protected static $FOGFTP;
    /** @var string */
    public static $sleeptime = '';
    /** @var string */
    public static $logpath = '/var/log/fogtest/';
    /** @var string */
    public static $log = '';
    /** @var string */
    public static $dev = '';
    /** @var int */
    public static $zzz = 0;
    /** @var string */
    protected $transferLogPath = '';
    /** @var array Shared with the copier. */
    public $procRef = [];
    /** @var array */
    protected $binNeeds = [];
    /** @var array */
    protected $freedCopies = [];
    /** @var Copier The real replicateItems(). */
    private $_copier;

    public function __construct()
    {
        $this->_copier = World::$copier = new Copier();
        $this->procRef = &$this->_copier->procRef;
        $this->_copier->mayChange = function (): bool {
            return $this->mayChangeTarget();
        };
    }

    /** One FTP object for the service and the copier, as in the real base. */
    public static function useFtp(object $ftp): void
    {
        self::$FOGFTP = \FOGTest\Svc::$FOGFTP = $ftp;
    }

    protected function mayChangeTarget(): bool
    {
        return true;
    }

    public static function onStorageNodeInstall(): bool
    {
        return false;
    }

    public static function isMainServer(): bool
    {
        return true;
    }

    /**
     * @param mixed $keys One key or a list of them.
     *
     * @return mixed
     */
    public static function getSetting($keys)
    {
        return is_array($keys) ? ['', '', ''] : (World::$settings[$keys] ?? null);
    }

    /** @return object */
    public static function getClass(string $class, $data = null)
    {
        return new $class($data);
    }

    public static function outall(string $line): void
    {
        World::$log[] = $line;
    }

    public static function wlog(string $line, string $file): void
    {
    }

    protected static function serviceLogFile($setting, $value, $dir = '')
    {
        return self::$logpath . 'fogsyncreplicator.log';
    }

    protected function checkIfNodeMaster(): array
    {
        if (!World::$mine) {
            throw new \Exception('not a master');
        }
        return array_map(static function (int $id): object {
            return \FOGTest\Route::$nodes[$id];
        }, World::$mine);
    }

    protected function replicateItems(
        $groupID,
        $nodeID,
        $item,
        $master = false,
        $delete = true,
        array $pull = [],
        ?array $only = null
    ) {
        if ($item instanceof Image) {
            World::$images[] = [$item->id, $delete, basename($this->transferLogPath)];
            if (null !== World::$onImage) {
                (World::$onImage)();
            }
            return;
        }
        $this->_copier->transferLogPath = $this->transferLogPath;
        // The harness counts the listings of one call.
        \FOGTest\Svc::$syncCalls = 0;
        @$this->_copier->replicateItems($groupID, $nodeID, $item, $master, $delete, $pull, $only);
    }

    public function isRunning($proc)
    {
        return is_string($proc) && $this->_copier->isRunning($proc);
    }

    protected function stopTransfers($type, $key, ?int $index = null)
    {
        $proc = $this->procRef[$type][$key][$index] ?? null;
        if (null !== $proc) {
            World::$stopped[] = World::$runs[$proc]['host'];
            World::$runs[$proc]['running'] = false;
        }
    }

    protected function pinOwnMasters(array $nodes)
    {
    }

    protected function imagePullPass()
    {
    }

    protected function pullingNodeIDs($groupID, $item)
    {
        return [];
    }

    public function serviceRun()
    {
    }

    protected function waitUntilDue($nextrun)
    {
    }

    public function waitDbReady()
    {
    }

    protected function releaseDbWhileIdle()
    {
        World::$released++;
    }
}

/**
 * The table of the requests in memory, with the same answers as the real one.
 * take() of the real one also checks each row again. A test does that itself:
 * it takes the row away, as a row that failed is not returned.
 */
class SyncNow
{
    const WAITING = 'waiting';
    const CHECKING = 'checking';
    const COPYING = 'copying';
    const DONE = 'done';
    const FAILED = 'failed';

    public static function take(array $masterIDs): array
    {
        World::$takes[] = $masterIDs;
        if (World::$takeError) {
            throw new \RuntimeException('deadlock');
        }
        return array_values(array_filter(World::$requests, static function (array $row) use ($masterIDs): bool {
            return in_array($row['source'], $masterIDs, true);
        }));
    }

    public static function report(int $rowID, array $masterIDs, string $state, string $message = ''): bool
    {
        if (!World::$takesReports || !isset(World::$requests[$rowID])) {
            return false;
        }
        World::$reports[] = [$rowID, $state, $message];
        World::$requests[$rowID]['state'] = $state;
        World::$requests[$rowID]['message'] = $message;
        if (in_array($state, [self::DONE, self::FAILED], true)) {
            unset(World::$requests[$rowID]);
        }
        return true;
    }

    public static function storable(string $message): string
    {
        return $message;
    }
}

/**
 * The database of SyncItemLock: only the list of the node records.
 */
class LockDb
{
    public function dbName(): string
    {
        return 'fog';
    }

    public function link(): self
    {
        return $this;
    }

    public function query(string $sql): self
    {
        return $this;
    }

    public function prepare(string $sql): self
    {
        return $this;
    }

    public function execute(array $values = []): bool
    {
        return true;
    }

    public function fetchAll(int $mode = 0): array
    {
        return array_keys(\FOGTest\Route::$nodes);
    }
}

/** The remote picks are not a part of this test. */
class RemoteSnapinPick
{
    public static function disabledCopiesInGroup(int $group): array
    {
        return [];
    }

    public static function hasDue(): bool
    {
        return false;
    }
}

/** The main server, as a storage node sees it: it answers from SyncNow. */
class Client extends \FOG\Service\NodeReportClient
{
    /** @var int What the main server answers: 200, 404 or 0 for nothing. */
    public static $code = 200;
    /** @var array The operations that arrived. */
    public static $ops = [];
    /** @var int How many operations syncNow were sent, answered or not. */
    public static $tries = 0;

    public function lastCode(): int
    {
        return self::$code;
    }

    /** The operations syncNow that arrived. */
    public static function syncNow(): array
    {
        return array_values(array_filter(self::$ops, static function (array $op): bool {
            return 'syncNow' === $op['op'];
        }));
    }

    /** How many operations syncNow were sent, read through a call. */
    public static function tries(): int
    {
        return self::$tries;
    }

    public function send(array $ops, array $ok = []): ?array
    {
        self::$tries += count(array_keys(array_column($ops, 'op'), 'syncNow', true));
        if (200 !== self::$code) {
            return null;
        }
        return array_map(static function (array $op): array {
            self::$ops[] = $op;
            if ('syncNow' !== $op['op']) {
                return ['ok' => true];
            }
            return 'take' === $op['kind']
                ? ['ok' => true, 'rows' => SyncNow::take($op['nodes'])]
                : ['ok' => SyncNow::report($op['row'], [1], $op['state'], $op['message'])];
        }, $ops);
    }

    public function note(string $line): void
    {
    }
}

class_alias(Route::class, 'FOG\\Router\\Route');
class_alias(SyncPath::class, 'FOG\\Items\\SyncPath');
class_alias(Image::class, 'FOG\\Items\\StubImage');
class_alias('FOGTest\\StorageNode', 'FOG\\Items\\StorageNode');
class_alias(FOGService::class, 'FOG\\Service\\FOGService');
class_alias(RemoteSnapinPick::class, 'FOG\\Service\\RemoteSnapinPick');
class_alias(SyncNow::class, 'FOG\\Util\\SyncNow');

use FOG\Service\NodeWrites;
use FOG\Service\SyncItemLock;

/**
 * The real service, with its protected steps open for the test.
 */
class Service extends \FOG\Service\SyncReplicator
{
    /** No snapin pass, and the stub above as the model of the image pass. */
    protected function descriptors()
    {
        list($sync, , $image) = parent::descriptors();
        return [$sync, ['model' => 'StubImage'] + $image];
    }

    /** One turn of the wait between two passes. */
    public function wait(): void
    {
        $this->waitUntilDue(new \DateTime('+10 minutes'));
    }

    /** One turn of the wait, when a look is due by its time. */
    public function look(): void
    {
        $this->age(3600);
        $this->wait();
    }

    /** Moves the last look back. */
    public function age(int $seconds): void
    {
        self::_property('_syncNowLooked')->setValue($this, time() - $seconds);
    }

    /** Moves the last check of the request of this compare back. */
    public function ageCompare(int $seconds): void
    {
        $now = self::_property('_syncNowNow')->getValue($this);
        $now['next'] = time() + 60 - $seconds;
        self::_property('_syncNowNow')->setValue($this, $now);
    }

    /** Ends the wait after a look that got no answer. */
    public function retryNow(): void
    {
        self::_property('_syncNowRetry')->setValue($this, time());
    }

    /** What the service knows of a request. */
    public function known(int $rowID): ?array
    {
        return self::_property('_syncNow')->getValue($this)[$rowID] ?? null;
    }

    /** Changes one value of what the service knows of a request. */
    public function setKnown(int $rowID, string $key, int $value): void
    {
        $all = self::_property('_syncNow')->getValue($this);
        $all[$rowID][$key] = $value;
        self::_property('_syncNow')->setValue($this, $all);
    }

    private static function _property(string $name): \ReflectionProperty
    {
        $property = new \ReflectionProperty(\FOG\Service\SyncReplicator::class, $name);
        $property->setAccessible(true);
        return $property;
    }

    /** One pass. */
    public function pass(): void
    {
        $this->serviceRun();
    }
}

World::$work = (string)tempnam(sys_get_temp_dir(), 'fog-snsvc-');
unlink(World::$work);
register_shutdown_function(static function (): void {
    wipe(World::$work);
});

/** Deletes a folder. */
function wipe(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (array_diff((array)scandir($dir), ['.', '..']) as $name) {
        $path = "$dir/$name";
        is_dir($path) && !is_link($path) ? wipe($path) : unlink($path);
    }
    rmdir($dir);
}

/** The path of a file of a node. */
function at(int $node, string $file): string
{
    return World::$work . "/n$node/$file";
}

/** Writes one file of a node, two hours old. */
function put(int $node, string $file, string $content): void
{
    $path = at($node, $file);
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
    touch($path, time() - 7200);
}

/** The files of an item on a node: [file => content]. */
function files(int $node, string $item = 'tools'): array
{
    $out = [];
    $dir = at($node, $item);
    foreach (is_dir($dir) ? array_diff((array)scandir($dir), ['.', '..']) : [] as $name) {
        $out[$name] = (string)file_get_contents("$dir/$name");
    }
    return $out;
}

/**
 * A new world: group 1 with the master 1 (this machine) and the members 2, 3
 * and 4, and group 2 with the master 5. Sync item 7 belongs to both groups;
 * item 8 has Replicate off.
 */
function world(): Service
{
    wipe(World::$work);
    \FOGTest\Route::$nodes = [];
    foreach ([1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 2] as $id => $group) {
        mkdir(at($id, ''), 0777, true);
        \FOGTest\Route::$nodes[$id] = (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id", 'online' => true,
            'isMaster' => 1 === $id || 5 === $id, 'storagegroupID' => $group,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => rtrim(at($id, ''), '/'), 'snapinpath' => '/snaps'
        ];
    }
    $item = ['isEnabled' => true, 'toReplicate' => true, 'deleteOnTarget' => 1, 'storagegroups' => [1, 2]];
    World::$items = [
        7 => ['name' => 'Tools', 'path' => 'tools'] + $item,
        8 => ['name' => 'Manual', 'path' => 'manual', 'toReplicate' => false] + $item
    ];
    put(1, 'tools/a.txt', 'new');
    put(1, 'manual/m.txt', 'manual');
    World::$mine = [1];
    World::$settings = ['SYNCREPLICATORGLOBALENABLED' => 1, 'SYNCREPLICATORIMAGESENABLED' => 0, 'IMAGEVERIFYGLOBALENABLED' => 1];
    World::$requests = World::$reports = World::$takes = World::$log = World::$runs = World::$stopped = [];
    World::$deleted = World::$down = World::$badLogin = World::$dialed = World::$images = World::$locks = [];
    World::$takesReports = true;
    World::$lockError = false;
    World::$onImage = World::$onHash = null;
    World::$released = World::$closed = 0;
    \FogTestHarness::setStatic('FOG\Service\SyncItemLock', '_held', []);
    NodeWrites::useForTest(null, false);
    \FOGTest\SyncStateManager::$calls = [];
    \FileHashFakes::$rows = [];
    FOGService::useFtp(new \FOGTest\Ftp());
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    return started();
}

/** A service that made its first pass, with nothing to copy in it. */
function started(): Service
{
    $service = new Service();
    $off = World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] ?? null;
    World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] = 0;
    $service->pass();
    World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] = $off;
    World::$log = [];
    return $service;
}

/** A request for one node. The row has the ID of the node. */
function ask(int $node, int $item = 7, array $more = []): void
{
    World::$requests[$node] = $more + [
        'id' => $node, 'item' => $item, 'itemName' => World::$items[$item]['name'], 'node' => $node,
        'name' => "node$node", 'source' => 1, 'group' => 1, 'master' => 5 === $node, 'state' => 'waiting',
        'message' => '', 'time' => '2026-01-01 00:00:00', 'age' => 0, 'enabled' => World::$items[$item]['isEnabled'], 'hold' => false
    ];
}

/** Takes a request away: it is not active any more. */
function drop(int $row): void
{
    unset(World::$requests[$row]);
}

/**
 * Ends the transfer to a node.
 *
 * @param int         $node The target.
 * @param string|null $item The folder that lftp copied, null when it failed.
 */
function finish(int $node, ?string $item = 'tools'): void
{
    foreach (World::$runs as $proc => $run) {
        if ($run['running'] && "10.0.0.$node" === $run['host']) {
            World::$runs[$proc]['running'] = false;
        }
    }
    foreach (null === $item ? [] : files(1, $item) as $name => $content) {
        put($node, "$item/$name", $content);
    }
}

/** The states that a request went through, without repeats. */
function states(int $row): array
{
    $out = [];
    foreach (World::$reports as list($id, $state)) {
        if ($id === $row && end($out) !== $state) {
            $out[] = $state;
        }
    }
    return $out;
}

/** The last report of a request: [state, message]. */
function last(int $row): array
{
    foreach (array_reverse(World::$reports) as $report) {
        if ($report[0] === $row) {
            return [$report[1], $report[2]];
        }
    }
    return ['', ''];
}

/** The target nodes that a syncStates row was written for. */
function recorded(): array
{
    $nodes = array_values(array_unique(array_column(\FOGTest\SyncStateManager::$calls, 2)));
    sort($nodes);
    return $nodes;
}

/** The name of an item lock. */
function lockName(string $kind, int $item, int $master): string
{
    return SyncItemLock::name($kind, $item, $master);
}

\FogTestHarness::setStatic('FOGBase', 'DB', new LockDb());
FOGService::$DB = new LockDb();
SyncItemLock::$lockFn = static function (string $op, array $names): bool {
    if (World::$lockError) {
        throw new \RuntimeException('the lock query failed');
    }
    $holder = World::$locks[$names[0]] ?? null;
    if ('any' === $op) {
        return [] !== array_intersect_key(World::$locks, array_flip($names));
    }
    if ('mine' === $op) {
        return 'me' === $holder;
    }
    if ('release' === $op) {
        unset(World::$locks[$names[0]]);
        return true;
    }
    if (null !== $holder) {
        return false;
    }
    World::$locks[$names[0]] = 'me';
    return true;
};
const SCHEDULED = SyncItemLock::SCHEDULED;
const MANUAL = SyncItemLock::MANUAL;
$t = new \FogChecks();

// ---------------------------------------------------------------------------
// One of three members is chosen.
// ---------------------------------------------------------------------------
$service = world();
foreach ([2, 3, 4] as $node) {
    put($node, 'tools/a.txt', 'old');
    put($node, 'tools/extra.txt', 'only here');
}
ask(3);
$service->look();
$t->check('the chosen node gets a copy, and no other node', [3] === World::running() && 1 === count(World::now('runs')));
$t->check(
    'a file is deleted on the chosen node only',
    [at(3, 'tools/a.txt'), at(3, 'tools/extra.txt')] === array_values(array_unique(World::now('deleted')))
);
$t->check(
    'the other two nodes keep every file',
    ['a.txt' => 'old', 'extra.txt' => 'only here'] === files(2) && files(2) === files(4)
);
$t->check('no other node gets a syncStates row', [3] === recorded());
$t->check('the row: checking, then copying', ['checking', 'copying'] === states(3));
$service->look();
$t->check('a look while the copy runs starts nothing', 1 === count(World::now('runs')) && 'copying' === last(3)[0]);
$t->check('the connection stays open while the lock is held', 0 === World::now('released') && [lockName(MANUAL, 7, 1)] === array_keys(World::now('locks')));
finish(3);
$service->age(0);
$service->wait();
$t->check('the end of a copy is seen at once, and compared', ['checking', 'copying', 'checking', 'done'] === states(3));
$t->check('done: the files are the same', files(1) === files(3) && [] === World::now('requests'));
$t->check('done: the lock is free and the connection may close', [] === World::now('locks') && World::now('released') > 0);
$t->check('and the other two nodes got nothing at all', ['a.txt' => 'old', 'extra.txt' => 'only here'] === files(2) && files(2) === files(4) && [3] === recorded());

$service = world();
put(3, 'tools/a.txt', 'new');
ask(3);
$service->look();
$t->check('a node that has the files: done with no copy', ['checking', 'done'] === states(3) && [] === World::now('runs'));

$service = world();
put(3, 'tools/a.txt', 'new');
put(3, 'tools/extra.txt', 'only here');
ask(3);
$service->look();
$t->check('only an extra file is deleted: compared again', [at(3, 'tools/extra.txt')] === World::now('deleted') && 'checking' === last(3)[0]);
$service->look();
$t->check('and then done, with no copy', 'done' === last(3)[0] && [] === World::now('runs'));

$service = world();
ask(5);
$service->look();
finish(5);
$service->look();
$t->check('the master of another group gets a copy too', ['checking', 'copying', 'checking', 'done'] === states(5) && [5] === recorded());

// ---------------------------------------------------------------------------
// Replicate off.
// ---------------------------------------------------------------------------
$service = world();
$service->pass();
$t->check('a pass copies the item with Replicate on to each target', [2, 3, 4, 5] === World::running());
$t->check('and never the item with Replicate off', [] === files(3, 'manual') && [] === preg_grep('/Manual/', \FOGTest\Svc::$out));
ask(3, 8);
$service->look();
$t->check('a request copies the item with Replicate off', 5 === count(World::now('runs')) && ['checking', 'copying'] === states(3));

// ---------------------------------------------------------------------------
// Three copies at most.
// ---------------------------------------------------------------------------
$service = world();
put(3, 'tools/extra.txt', 'comes back');
ask(3);
for ($copy = 1; $copy <= 3; $copy++) {
    $service->look();
    $t->check("copy $copy runs", $copy === count(World::now('runs')) && [3] === World::running());
    // Something on the node changes the file, and makes the extra one again.
    finish(3);
    put(3, 'tools/a.txt', 'changed on the node');
    put(3, 'tools/extra.txt', 'comes back');
}
World::$deleted = [];
$service->look();
$t->check('the files differ after the third copy: failed', ['failed', 'The files still differ after 3 copies.'] === last(3));
$t->check(
    'the compare after the third copy deletes nothing and starts nothing',
    [] === World::now('deleted') && 3 === count(World::now('runs')) && ['a.txt' => 'changed on the node', 'extra.txt' => 'comes back'] === files(3)
);
foreach ([
    'a missing file' => static function (): void {
        unlink(at(3, 'tools/a.txt'));
    },
    'an extra file' => static function (): void {
        put(3, 'tools/extra.txt', 'comes back');
    },
    'a changed file' => static function (): void {
        put(3, 'tools/a.txt', 'old');
    }
] as $what => $change) {
    $service = world();
    put(1, 'tools/b.txt', 'b');
    ask(3);
    for ($copy = 1; $copy <= 3; $copy++) {
        $service->look();
        finish(3);
        // The first two copies leave more to do, the third one only this.
        $copy < 3 ? put(3, 'tools/b.txt', 'old') : $change();
    }
    World::$deleted = [];
    $has = files(3);
    $service->look();
    $t->check(
        "$what after the third copy: failed, and nothing is changed",
        'failed' === last(3)[0] && [] === World::now('deleted') && 3 === count(World::now('runs')) && $has === files(3)
    );
}
$service = world();
ask(3);
foreach ([1, 2, 3] as $copy) {
    $service->look();
    finish(3, 3 === $copy ? 'tools' : null);
}
$service->look();
$t->check('the third copy is right: done', 'done' === last(3)[0] && 3 === count(World::now('runs')));

// ---------------------------------------------------------------------------
// Two at once.
// ---------------------------------------------------------------------------
$service = world();
$service->pass();
ask(3);
$service->look();
$waiting = ['waiting', 'A scheduled copy of this item runs.'];
$t->check('a scheduled copy of the item runs here: the request waits', $waiting === last(3) && 4 === count(World::now('runs')));
foreach ([2, 3, 4, 5] as $node) {
    finish($node);
}
$service->look();
$t->check('it ended: the request goes on', 'done' === last(3)[0]);

$service = world();
World::$locks[lockName(SCHEDULED, 7, 5)] = 'other';
ask(3);
$service->look();
$t->check('a scheduled copy runs on another master: the request waits', $waiting === last(3) && [] === World::now('runs'));
$t->check('and the service keeps no lock', [lockName(SCHEDULED, 7, 5) => 'other'] === World::now('locks'));
World::$locks = [];
$service->look();
$t->check('it ended: the copy starts', [3] === World::running());

World::$log = [];
$service->pass();
$t->check(
    'a pass while the request runs skips the item, and says so',
    1 === count(World::now('runs')) && [] !== preg_grep('/Tools: a Sync now of this item runs, so this pass skips it/', World::now('log'))
);
finish(3);
$service->look();
$service->pass();
$t->check('the next pass copies it again', [2, 4, 5] === World::running());

$service = world();
World::$locks[lockName(MANUAL, 7, 5)] = 'other';
$service->pass();
$t->check(
    'a pass while a request runs on another master skips the item, with no compare',
    [] === World::now('runs') && 1 === count(World::now('locks')) && [] === recorded()
);

$service = world();
ask(2);
ask(3);
$service->look();
$t->check('two requests for two nodes: both are copied', [2, 3] === World::running());
ask(4);
$service->look();
$t->check('a third one joins while they run', [2, 3, 4] === World::running() && 3 === count(World::now('runs')));
finish(2);
$service->look();
$t->check(
    'each node ends for itself, and the lock stays until the last one',
    'done' === last(2)[0] && 'copying' === last(3)[0] && isset(World::now('locks')[lockName(MANUAL, 7, 1)])
);

$service = world();
ask(3);
$service->look();
World::$locks = [];
$service->look();
$t->check('a lost connection took the lock: the next look takes it again', [lockName(MANUAL, 7, 1) => 'me'] === World::now('locks') && [3] === World::running());

// The lock is lost while the service compares.
$busy = 'Another copy of this item runs, or FOG could not lock the item. Nothing is changed on node3 now.';
$lost = [
    'the other side took the item' => static function (string $other): void {
        World::$locks = [lockName($other, 7, 5) => 'other'];
    },
    'the database is gone' => static function (string $other): void {
        World::$locks = [];
        World::$lockError = true;
    }
];
foreach ($lost as $how => $lose) {
    foreach (['a delete' => 'old', 'the start of lftp' => null] as $what => $content) {
        foreach ([MANUAL => SCHEDULED, SCHEDULED => MANUAL] as $mine => $other) {
            $service = world();
            \FOGTest\Svc::$FOGURLRequests = new HashUrl();
            // The first file is equal. Its hash comes, and then the lock is gone.
            put(1, 'tools/b.txt', 'b');
            put(3, 'tools/a.txt', 'new');
            null !== $content && put(3, 'tools/b.txt', $content);
            foreach ([2, 4, 5] as $node) {
                \FOGTest\Route::$nodes[$node]->online = false;
            }
            World::$onHash = static function () use ($lose, $other): void {
                World::$onHash = null;
                $lose($other);
            };
            $has = files(3);
            if (MANUAL === $mine) {
                ask(3);
                $service->look();
            } else {
                $service->pass();
            }
            $t->check(
                "$how before $what of a $mine copy: nothing is changed",
                null === World::now('onHash') && $has === files(3) && [] === World::now('deleted') && [] === World::now('runs')
            );
            if (MANUAL === $mine) {
                $t->check("$how before $what: the request goes on later", ['checking', $busy] === last(3));
                World::$lockError = false;
                World::$locks = [];
                $service->look();
                $t->check("$how before $what: and then it is copied", [3] === World::running());
            }
        }
    }
}
$service = world();
\FOGTest\Svc::$FOGURLRequests = new HashUrl();
put(3, 'tools/a.txt', 'old');
World::$onHash = static function (): void {
    World::$locks = [];
};
ask(3);
$service->look();
$t->check(
    'the lock is lost in a compare, and still free: it is taken again, and the copy starts',
    [3] === World::running() && [lockName(MANUAL, 7, 1) => 'me'] === World::now('locks')
);

foreach ([MANUAL => SCHEDULED, SCHEDULED => MANUAL] as $mine => $other) {
    // The other side holds its lock for a moment, to look.
    $service = world();
    \FOGTest\Svc::$FOGURLRequests = new HashUrl();
    put(3, 'tools/a.txt', 'old');
    World::$onHash = static function () use ($other): void {
        World::$locks[lockName($other, 7, 5)] = 'other';
    };
    ask(3);
    if (MANUAL === $mine) {
        $service->look();
    } else {
        World::$requests = [];
        $service->pass();
    }
    $t->check("the other side looks while a $mine copy has its lock: the copy goes on", in_array(3, World::running(), true));

    // The lock is lost at the first of two targets.
    $service = world();
    \FOGTest\Svc::$FOGURLRequests = new HashUrl();
    put(2, 'tools/a.txt', 'old');
    put(3, 'tools/a.txt', 'old');
    \FOGTest\Route::$nodes[4]->online = \FOGTest\Route::$nodes[5]->online = false;
    World::$onHash = static function () use ($other): void {
        World::$onHash = null;
        World::$locks = [lockName($other, 7, 5) => 'other'];
    };
    ask(2);
    ask(3);
    if (MANUAL === $mine) {
        $service->look();
    } else {
        World::$requests = [];
        $service->pass();
    }
    $t->check(
        "the other side took a $mine copy: the targets after it stay as they are too",
        [] === World::now('runs') && [] === World::now('deleted') && null === World::now('onHash')
    );
}

// A compare takes hours. A second item, or another kind of target, comes after it.
$meanwhile = [
    'the request of the next item ended' => [2, 8, static function (): void {
        drop(2);
    }],
    'the next item was disabled' => [2, 8, static function (): void {
        World::$requests[2]['enabled'] = false;
    }],
    'the request of the next item is a new one' => [2, 8, static function (): void {
        World::$requests[2]['time'] = '2026-01-02 00:00:00';
    }],
    'the request for the next target ended' => [5, 7, static function (): void {
        drop(5);
    }],
    'the main server gives no answer' => [2, 8, static function (): void {
        Client::$code = 0;
    }]
];
foreach ($meanwhile as $what => list($node, $item, $change)) {
    $service = world();
    NodeWrites::useForTest(new Client([]), true);
    Client::$code = 200;
    \FOGTest\Svc::$FOGURLRequests = new HashUrl();
    put(3, 'tools/a.txt', 'old');
    ask(3);
    ask($node, $item);
    World::$onHash = static function () use ($change): void {
        World::$onHash = null;
        $change();
    };
    $service->look();
    $t->check("$what during a compare: it is not copied", null === World::now('onHash') && [3] === World::running());
    Client::$code = 200;
    $service->look();
    $t->check(
        "$what: the next look goes on from there",
        'the next item was disabled' === $what
            ? ['failed', 'The sync item is disabled.'] === last(2)
            : isset(World::now('requests')[$node]) === in_array($node, World::running(), true)
    );
}
NodeWrites::useForTest(null, false);

$service = world();
\FOGTest\Svc::$FOGURLRequests = new HashUrl();
put(2, 'tools/a.txt', 'new');
put(3, 'manual/m.txt', 'MANUAL');
ask(2);
ask(3, 8);
$during = [];
World::$onHash = static function () use (&$during): void {
    $during[] = array_keys(World::$locks);
};
$service->look();
$t->check(
    'an item that is done gives its lock back before the next item',
    [[lockName(MANUAL, 7, 1)], [lockName(MANUAL, 8, 1)]] === $during && 'done' === last(2)[0] && [3] === World::running()
);

// ---------------------------------------------------------------------------
// Errors.
// ---------------------------------------------------------------------------
$service = world();
World::$lockError = true;
ask(3);
$service->look();
$t->check('the lock query fails: no copy, and the request stays', [] === World::now('runs') && [] === World::now('reports') && isset(World::now('requests')[3]));
$service->pass();
$t->check('and no scheduled copy either', [] === World::now('runs'));
World::$lockError = false;
$service->look();
$t->check('it works again: the copy starts', [3] === World::running());

$service = world();
World::$takesReports = false;
ask(3);
$service->look();
$t->check('a report that is not taken: no copy starts', [] === World::now('runs') && [] === World::now('deleted'));

$service = world();
World::$copier->startReturn = false;
ask(3);
$service->look();
$t->check('lftp does not start: failed, with the reason', 'failed' === last(3)[0] && '' !== last(3)[1]);

foreach (['missing', 'empty'] as $source) {
    foreach ([[], ['a.txt' => 'old']] as $has) {
        $service = world();
        unlink(at(1, 'tools/a.txt'));
        if ('missing' === $source) {
            rmdir(at(1, 'tools'));
        }
        foreach ($has as $name => $content) {
            put(3, "tools/$name", $content);
        }
        ask(3);
        $service->look();
        $t->check(
            "the source folder is $source, the target has " . count($has) . ' files: failed, nothing is deleted: ' . implode(' ', last(3)),
            'failed' === last(3)[0] && '' !== last(3)[1] && $has === files(3) && [] === World::now('runs') && [] === World::now('deleted')
        );
        $t->check("the source folder is $source: only the chosen node gets a syncStates row", [3] === recorded());
    }
}
$service = world();
$account = \FOGTest\Svc::$account;
\FOGTest\Svc::$account = null;
ask(3);
$service->look();
\FOGTest\Svc::$account = $account;
$t->check(
    'a rule refuses the item for every node: failed, and only the chosen node gets a syncStates row',
    'failed' === last(3)[0] && '' !== last(3)[1] && [3] === recorded()
);

$service = world();
World::$down = ['10.0.0.3'];
ask(3);
$service->look();
$t->check('no FTP connection: failed, with the reason', ['failed', 'Cannot connect to node3'] === last(3));

$service = world();
\FOGTest\Route::$nodes[1]->online = false;
ask(3);
$service->look();
$t->check('an exception in the compare: failed, with the reason', ['failed', 'This node does not appear to be online'] === last(3));

$service = world();
unset(\FOGTest\Route::$nodes[3]);
ask(3);
$service->look();
$t->check('the compare says nothing of a chosen node: failed', 'failed' === last(3)[0] && '' !== last(3)[1]);

// ---------------------------------------------------------------------------
// What stops a copy, and what does not.
// ---------------------------------------------------------------------------
$copying = static function (): Service {
    $service = world();
    ask(2);
    ask(3);
    $service->look();
    return $service;
};
$service = $copying();
drop(3);
$service->look();
$t->check(
    'a request that is not active any more: its copy stops, the other one goes on',
    ['10.0.0.3'] === World::now('stopped') && [2] === World::running() && null === $service->known(3)
);
$t->check(
    'the log says each step, and why the copy stopped',
    [
        ' * Sync now of Tools to node3 (checking)',
        ' * Sync now of Tools to node3 (copying)',
        ' * Stopping the copy of Tools to node3, because its request ended.'
    ] === array_values((array)preg_grep('/node3/', World::now('log')))
);
$service = $copying();
drop(3);
World::$lockError = true;
$service->look();
$t->check(
    'the lock query fails while copies run: the copy of an ended request stops, the other one goes on',
    ['10.0.0.3'] === World::now('stopped') && [2] === World::running()
);
$service = $copying();
World::$requests[3]['time'] = '2026-01-02 00:00:00';
World::$requests[3]['state'] = 'waiting';
$service->look();
$t->check('a new request for the pair: the old copy stops, and the count starts again', ['10.0.0.3'] === World::now('stopped') && 1 === $service->known(3)['copies']);

$service = $copying();
World::$items[7]['name'] = 'New name';
World::$requests[2]['itemName'] = World::$requests[3]['itemName'] = 'New name';
$service->look();
$t->check('the item is renamed: the copy goes on', [] === World::now('stopped') && [2, 3] === World::running());
drop(3);
$service->look();
$t->check('and the service can still stop it', ['10.0.0.3'] === World::now('stopped'));
finish(2);
$service->look();
$t->check('and it still sees its end', 'done' === last(2)[0]);

$service = $copying();
World::$items[7]['isEnabled'] = false;
World::$requests[2]['enabled'] = World::$requests[3]['enabled'] = false;
$service->look();
$t->check('the item is disabled: a copy that runs goes on', [] === World::now('stopped') && [2, 3] === World::running());
finish(3, null);
$service->look();
$t->check('also when it needs a second copy', 3 === count(World::now('runs')));
finish(3);
$service->look();
$t->check('until it is done', 'done' === last(3)[0]);
// The other copy ends too, and a pass of another master is quicker.
World::$locks[lockName(SCHEDULED, 7, 5)] = 'other';
finish(2, null);
$service->look();
$t->check('a compare that waits after a copy', ['checking', 'A scheduled copy of this item runs.'] === last(2));
unset(World::$locks[lockName(SCHEDULED, 7, 5)]);
$service->look();
$t->check('goes on too, because its copy began before', [2] === World::running());
finish(2);
$service->look();
ask(4, 7, ['enabled' => false, 'state' => 'checking']);
$service->look();
$t->check('a copy that did not start does not start', ['failed', 'The sync item is disabled.'] === last(4));

$service = $copying();
World::$items[7]['toReplicate'] = false;
$service->look();
finish(3);
$service->look();
$t->check('Replicate is turned off: nothing changes for the request', [] === World::now('stopped') && 'done' === last(3)[0]);

$service = $copying();
\FOGTest\Route::$nodes[3]->online = false;
finish(3, null);
$service->look();
$t->check('the target went offline: lftp ended, and the compare fails', ['failed', 'server does not appear to be online'] === last(3) && [2] === World::running());

$service = $copying();
World::$runs = World::$locks = World::$reports = [];
\FogTestHarness::setStatic('FOG\Service\SyncItemLock', '_held', []);
$service = started();
$service->look();
$t->check(
    'a restart: it starts again with a compare, and copies again with a new count',
    ['checking', 'copying'] === states(3) && [2, 3] === World::running() && 1 === $service->known(3)['copies']
);

$service = world();
ask(3, 7, ['hold' => true]);
$service->look();
$t->check('the source node waits for the files itself: nothing starts', [] === World::now('runs') && [] === World::now('reports'));
World::$requests[3]['hold'] = false;
$service->look();
$t->check('it has them: the copy starts', [3] === World::running());

// ---------------------------------------------------------------------------
// The target goes away while its copy runs (#4080).
// ---------------------------------------------------------------------------
$gone = 'node3 does not answer. FOG keeps trying.';
$service = $copying();
\FOGTest\Route::$nodes[3]->ftpport = 2121;
World::$down = ['10.0.0.3'];
World::$reports = World::$dialed = [];
World::$closed = 0;
$service->look();
$t->check('the target does not answer: its row says so, and no other row', [[3, 'copying', $gone]] === World::now('reports'));
$t->check(
    'each target is dialed once, with its own login and port, and 5 seconds',
    [['10.0.0.2', 'u', 'p', 21, 5], ['10.0.0.3', 'u', 'p', 2121, 5]] === World::now('dialed')
);
$t->check('only the connection that was made is closed', 1 === World::now('closed'));
$service->look();
$t->check('it still does not answer: nothing new is reported', 1 === count(World::now('reports')));
World::$down = [];
$service->look();
$t->check('it answers again: the next look clears the message', [3, 'copying', ''] === (World::now('reports')[1] ?? null) && 2 === count(World::now('reports')));
$service->look();
$t->check('it still answers: nothing new is reported', 2 === count(World::now('reports')));
$t->check(
    'the test stops, starts and counts no copy',
    [] === World::now('stopped') && [2, 3] === World::running() && 2 === count(World::now('runs'))
        && 1 === $service->known(3)['copies']
);
finish(3);
$service->look();
$t->check('and the request ends as before', 'done' === last(3)[0]);

$service = $copying();
World::$badLogin = ['10.0.0.3'];
World::$reports = [];
World::$closed = 0;
$service->look();
$t->check('a refused login is an answer, and its connection is closed too', [] === World::now('reports') && 2 === World::now('closed'));

// The report of the start did not arrive, and the target went away.
$service = $copying();
World::$requests[3]['state'] = 'checking';
World::$down = ['10.0.0.3'];
$service->look();
$t->check('a row that is not copying yet gets the state and the message in one report', ['copying', $gone] === last(3));

// Two items go to one node.
$service = world();
ask(3);
$service->look();
World::$requests[33] = ['id' => 33, 'item' => 8, 'itemName' => 'Manual'] + World::$requests[3];
World::$requests[33]['state'] = 'waiting';
$service->look();
$t->check('two copies to one node run', [3, 3] === World::running());
World::$down = ['10.0.0.3'];
World::$reports = World::$dialed = [];
$service->look();
$t->check(
    'the node is tested once, and both rows say that it does not answer',
    1 === count(World::now('dialed')) && [[3, 'copying', $gone], [33, 'copying', $gone]] === World::now('reports')
);

// The node cannot be read.
foreach (['' => [], $gone => ['10.0.0.3']] as $said => $down) {
    $service = $copying();
    World::$down = $down;
    $service->look();
    World::$reports = [];
    unset(\FOGTest\Route::$nodes[3]);
    $service->look();
    $t->check(
        "a target that FOG cannot look up keeps its message '$said'",
        [] === World::now('reports') && $said === World::now('requests')[3]['message'] && [] === World::now('stopped')
    );
}

// ---------------------------------------------------------------------------
// A storage node asks the main server.
// ---------------------------------------------------------------------------
$service = world();
NodeWrites::useForTest(new Client([]), true);
Client::$code = 200;
Client::$ops = [];
ask(3);
$service->look();
$ops = Client::syncNow();
$t->check(
    'a storage node looks between two passes too, with the signed operation',
    ['op' => 'syncNow', 'kind' => 'take', 'nodes' => [1]] === $ops[0] && 'report' === $ops[1]['kind'] && [3] === World::running()
);
foreach ([0 => 'no answer', 404 => 'an older main server', 403 => 'a refusal'] as Client::$code => $label) {
    $service->look();
    $t->check("$label while a copy runs: nothing stops, nothing starts", [] === World::now('stopped') && [3] === World::running() && 1 === count(World::now('runs')));
}
finish(3);
$service->look();
$t->check('no answer after the copy: nothing starts, and the request is kept', 1 === count(World::now('runs')) && null !== $service->known(3));
Client::$code = 200;
$service->look();
$t->check('the main server answers again: done', 'done' === last(3)[0]);
NodeWrites::useForTest(null, false);

// ---------------------------------------------------------------------------
// A file over 10 MiB is done only after a full compare.
// ---------------------------------------------------------------------------
$big = str_repeat('0123456789abcdef', (int)(21 * 1048576 / 16));
$bad = $big;
$bad[(int)(10.5 * 1048576)] = 'X';
/** What FOGImageVerify on node 3 stores for the big file. */
$hashed = static function () {
    $path = at(3, 'tools/big.bin');
    clearstatcache();
    \FileHashFakes::$rows[\FileHashFakes::key(3, $path)] = [
        'size' => filesize($path), 'mtime' => filemtime($path), 'sha256' => hash_file('sha256', $path)
    ];
};
$service = world();
put(1, 'tools/big.bin', $big);
put(3, 'tools/a.txt', 'new');
put(3, 'tools/big.bin', $bad);
ask(3);
$service->look();
$t->check(
    'one byte in the middle differs, and no full hash is there: not done, the node is asked',
    ['checking', 'Copied. node3 checks the large files in full.'] === last(3) && [] === World::now('runs') && [] === World::now('deleted')
);
$hashed();
$service->look();
$t->check('the full hash differs: the file is copied', [3] === World::running() && [at(3, 'tools/big.bin')] === array_values(array_unique(World::now('deleted'))));
finish(3);
touch(at(3, 'tools/big.bin'), time() - 60);
$service->look();
$t->check('after the copy the old hash does not count', 'checking' === last(3)[0] && 1 === count(World::now('runs')));
$service->setKnown(3, 'since', time() - 300);
$service->look();
$looks = count(World::now('reports'));
$service->look();
$t->check('a long wait compares less often', $looks === count(World::now('reports')) && 'checking' === last(3)[0]);
$hashed();
$service->setKnown(3, 'next', 0);
$service->look();
$t->check('the full hash is equal: done', ['done', ''] === last(3) && files(3) === files(1));

$service = world();
put(1, 'tools/big.bin', $big);
put(3, 'tools/a.txt', 'new');
put(3, 'tools/big.bin', $bad);
World::$settings['IMAGEVERIFYGLOBALENABLED'] = 0;
ask(3);
$service->look();
$t->check(
    'no hash of the file came, and image verification is off: failed',
    ['failed', '1 file on node3 could not be compared: its hash could not be read, and image verification is off.'] === last(3)
);
\FOGTest\Svc::$FOGURLRequests = new HashUrl();
ask(3);
$service->look();
$t->check(
    'image verification is off: done, and it says what was not compared',
    ['done', 'Copied. 1 large file was compared only in part, because image verification is off.'] === last(3)
);

foreach ([0, 1] as $on) {
    foreach ([new \FOGTest\UrlRequests(), new HashUrl()] as $urls) {
        World::$settings['IMAGEVERIFYGLOBALENABLED'] = $on;
        \FOGTest\Svc::$FOGURLRequests = $urls;
        ask(3, 7, ['external' => true]);
        $service->look();
        $how = $urls instanceof HashUrl ? 'only in part' : 'by size only';
        $t->check(
            "an external target makes no full hash: done at once, and it says so (verification $on, $how)",
            ['done', "1 large file was compared $how, because node3 runs no FOG service."] === last(3)
        );
    }
}
// PHP cannot read a name with a # over FTP, so nothing compares this file.
\FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
put(1, 'tools/a#b.txt', 'good');
put(3, 'tools/a#b.txt', 'evil');
ask(3, 7, ['external' => true]);
$service->look();
$t->check(
    'a small file on an external target gave no hash: failed, not done',
    ['failed', '1 file on node3 could not be compared: its hash could not be read.'] === last(3)
);
unlink(at(1, 'tools/a#b.txt'));
unlink(at(3, 'tools/a#b.txt'));
\FOGTest\Svc::$FOGURLRequests = new HashUrl();

World::$settings['IMAGEVERIFYGLOBALENABLED'] = 1;
ask(3);
$service->look();
$service->setKnown(3, 'since', time() - 86401);
$service->setKnown(3, 'next', 0);
$service->look();
$t->check('the target does not answer for 24 hours: failed', ['failed', 'Copied, but node3 did not check the large files.'] === last(3));

ask(3);
$service->look();
$service = started();
World::$requests[3]['age'] = 86000;
$service->look();
$t->check('a restart in the 24 hours: it still waits', 'checking' === last(3)[0]);
$service = started();
World::$requests[3]['age'] = 86401;
$service->look();
$t->check('a restart after them: failed, the wait does not begin again', ['failed', 'Copied, but node3 did not check the large files.'] === last(3));
$service = started();
ask(3, 7, ['state' => 'checking', 'message' => 'Copied. FOG compares the files again.', 'age' => 86401]);
$service->look();
$t->check('a request that did not wait for the hashes before: its 24 hours begin now', 'checking' === last(3)[0]);

// ---------------------------------------------------------------------------
// When the service looks.
// ---------------------------------------------------------------------------
$service = world();
World::$takes = [];
$service->age(30);
$service->wait();
$t->check('30 seconds after a look: no look', [] === World::now('takes'));
$service->age(61);
$service->wait();
$t->check('after 60 seconds: a look, for the master of this machine', [[1]] === World::now('takes'));
foreach (['SYNCREPLICATORGLOBALENABLED', 'SYNCREPLICATORSYNCPATHSENABLED'] as $switch) {
    $service = world();
    World::$settings[$switch] = 0;
    World::$takes = [];
    ask(3);
    $service->look();
    $service->pass();
    $t->check("$switch is off: no look", [] === World::now('takes') && [] === World::now('runs'));
    World::$settings[$switch] = 1;
    $service->look();
    $t->check("$switch is on again: a look", [] !== World::now('takes') && [3] === World::running());
}
World::$mine = [];
$service = started();
World::$takes = [];
$service->look();
$t->check('a machine that is no master does not look', [] === World::now('takes'));

$service = world();
ask(3, 8);
World::$takes = [];
$service->pass();
$t->check('a pass looks at its start', [1] === World::now('takes')[0] && [2, 3, 3, 4, 5] === World::running());

// A look between two images leaves the image pass as it was.
$service = world();
World::$settings['SYNCREPLICATORIMAGESENABLED'] = 1;
World::$settings['SYNCREPLICATORSYNCPATHSENABLED'] = 1;
World::$items[7]['toReplicate'] = false;
World::$onImage = static function () use ($service): void {
    if (1 === count(World::now('images'))) {
        ask(3);
        $service->age(6);
    }
};
$service->pass();
$runs = World::now('runs');
$run = reset($runs);
$t->check('a request in the middle of a pass is served between two images', [3] === World::running() && 2 === count(World::now('images')));
$t->check(
    'the pass state is the same before and after it',
    [[20, true, 'fogreplicator.log'], [21, true, 'fogreplicator.log']] === World::now('images') && false === strpos((string)$run['log'], 'fogreplicator')
);

// A look can take hours. The next item of the pass is loaded after it.
$service = world();
\FOGTest\Svc::$FOGURLRequests = new HashUrl();
World::$items[9] = ['name' => 'Later', 'path' => 'later'] + World::$items[7];
put(1, 'later/l.txt', 'later');
foreach ([2, 3, 4, 5] as $node) {
    put($node, 'later/extra.txt', 'only here');
}
put(5, 'tools/a.txt', 'old');
put(3, 'manual/m.txt', 'MANUAL');
World::$onHash = static function () use ($service): void {
    if ('checking' === (World::$requests[3]['state'] ?? '')) {
        World::$items[9]['deleteOnTarget'] = 0;
    } elseif (!isset(World::$requests[3])) {
        ask(3, 8);
        $service->age(6);
    }
};
$service->pass();
$t->check('the look ran between two items of the pass', 0 === World::now('items')[9]['deleteOnTarget']);
$t->check(
    'the next item is copied with the delete setting of now',
    [] === preg_grep('#/later/extra#', World::now('deleted')) && ['extra.txt' => 'only here'] === files(2, 'later')
);

// A main server that gives no answer delays a pass once, not at each item.
$service = world();
World::$settings['SYNCREPLICATORIMAGESENABLED'] = 1;
World::$onImage = static function () use ($service): void {
    $service->age(6);
};
NodeWrites::useForTest(new Client([]), true);
Client::$code = 0;
Client::$tries = 0;
$service->pass();
$t->check('no answer: the pass does not ask at each item', 1 === Client::tries() && 2 === count(World::now('images')));
World::$images = [];
Client::$tries = 0;
World::$onImage = static function () use ($service): void {
    $service->age(6);
    $service->retryNow();
};
$service->pass();
$t->check('no answer: it asks again when the time to wait is over', 1 < Client::tries() && 2 === count(World::now('images')));
Client::$code = 200;
World::$images = [];
Client::$tries = 0;
World::$onImage = static function () use ($service): void {
    $service->age(6);
};
$service->pass();
$t->check('an answer: it asks between the items again', Client::tries() > 1 && 2 === count(World::now('images')));
NodeWrites::useForTest(null, false);

// A request that ended while another node, or its own, was compared.
$service = world();
\FOGTest\Svc::$FOGURLRequests = new HashUrl();
put(2, 'tools/a.txt', 'old');
put(3, 'tools/a.txt', 'old');
ask(2);
ask(3);
World::$onHash = static function (): void {
    drop(3);
};
$service->look();
$t->check(
    'a request that ended during the compare of another node: nothing is changed on its node',
    [2] === World::running() && ['a.txt' => 'old'] === files(3) && [2] === recorded()
);
$service = world();
\FOGTest\Svc::$FOGURLRequests = new HashUrl();
put(3, 'tools/a.txt', 'old');
ask(3);
World::$onHash = static function () use ($service): void {
    drop(3);
    $service->ageCompare(61);
};
$service->look();
$t->check('and during its own compare: the same', [] === World::now('runs') && ['a.txt' => 'old'] === files(3));

// No answer to that check does not stop a copy: a file is deleted already.
foreach (['no answer', 'an error', 'the item is disabled'] as $label) {
    $service = world();
    put(3, 'tools/a.txt', 'old');
    put(1, 'tools/b.txt', 'new');
    put(3, 'tools/b.txt', 'old');
    \FOGTest\Svc::$FOGURLRequests = new HashUrl();
    NodeWrites::useForTest(new Client([]), true);
    Client::$code = 200;
    ask(3);
    $hashes = 0;
    World::$onHash = static function () use ($service, $label, &$hashes): void {
        if (2 !== ++$hashes) {
            return;
        }
        $service->ageCompare(61);
        if ('no answer' === $label) {
            Client::$code = 0;
        } elseif ('an error' === $label) {
            World::$takeError = true;
        } else {
            World::$requests[3]['enabled'] = false;
        }
    };
    $service->look();
    $t->check(
        "$label after the first delete: the copy still starts",
        [at(3, 'tools/a.txt')] === array_slice(World::now('deleted'), 0, 1) && [3] === World::running()
    );
    World::$takeError = false;
    Client::$code = 200;
    NodeWrites::useForTest(null, false);
}

$t->finish();
