<?php
/**
 * Handles the fog linux services
 *
 * PHP version 7.4+
 *
 * @category FOGService
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\Snapin;
use FOG\Items\StorageNode;
use FOG\Items\SyncPath;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Managers\SyncStateManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Net\NetworkScopes;
use FOG\Net\NodeIdentity;
use FOG\Router\Route;
use FOG\Util\DeployPolicy;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageSource;
use FOG\Util\ServiceLog;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\StoreProof;
use FOG\Util\SyncPathRules;

/**
 * Handles the fog linux services
 *
 * @category FOGService
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class FOGService extends FOGBase
{
    /**
     * Longest a daemon sleeps in one go while waiting for its next pass.
     *
     * Bounds how stale a changed $sleeptime can be -- see waitUntilDue(). Five
     * seconds is well inside the 300 s settings cache the daemons already read
     * through, so it costs nothing in freshness and takes the idle wake rate
     * from 10Hz to 0.2Hz.
     *
     * Keep it between 1 and roughly 60 if you change it. Below 1 the wait loop
     * is back to spinning; far above the settings cache the bound stops
     * meaning anything, because the value it is protecting the freshness of is
     * itself stale by then.
     *
     * @var int
     */
    const IDLE_TICK_CAP = 5;

    /** Placement used by each running image push. */
    protected array $replicaPlacements = [];
    /**
     * The causes startTasking() leaves in $startFailure when it refuses.
     *
     * START_FAILED_LOG: the transfer log cannot be given to the account.
     * START_FAILED_LAUNCH: proc_open() cannot start the command.
     * START_FAILED_STDIN: the command cannot take its stdin text (#2392).
     *
     * @var string
     */
    const START_FAILED_LOG = 'log';
    const START_FAILED_LAUNCH = 'launch';
    const START_FAILED_STDIN = 'stdin';
    /**
     * The database user a storage-node install connects as: the schema
     * default of FOG_STORAGENODE_MYSQLUSER, which the installer also writes
     * for a node (lib/common/input.sh).
     *
     * @var string
     */
    const STORAGE_NODE_DB_USER = 'fogstorage';
    /**
     * The path for the log
     *
     * @var string
     */
    public static $logpath = '';
    /**
     * Device (tty) to output to
     *
     * @var string
     */
    public static $dev = '';
    /**
     * The log file name.
     *
     * @var string
     */
    public static $log = '';
    /**
     * The log paths and log name settings already reported as unusable, as
     * keys, so each is reported once in the life of the process.
     *
     * @var array
     */
    private static $_badLogs = [];
    /**
     * Sleep time
     *
     * @var int
     */
    public static $zzz = '';
    /**
     * Fallback sleep, in seconds, when $sleeptime's globalSetting is unset.
     *
     * Each daemon entry point used to carry its own literal here -- 60 for
     * FileDeleter, 3600 for ImageSize, and so on -- inside a copy of the
     * service loop that lived outside the analyzed tree. The value is a
     * property of the service, not of the script that starts it, so it sits
     * beside $sleeptime, which already names that service's globalSetting.
     *
     * @var int
     */
    public static $sleepdefault = 600;
    /**
     * Where the image integrity audit rows go (#2429, ADR 0021).
     *
     * Null writes through Audit::record(). A test sets a callable that takes
     * the row array, so it captures the rows with no database. The daemons
     * here have no injected $io like NetworkServiceRunner, so this static is
     * the injection point, in the way ImageVerify::$slotSleeper is for the
     * sleep.
     *
     * @var callable|null
     */
    public static $auditSink = null;
    /**
     * The once-only audit rows this process has written (_auditImageOnce()).
     *
     * Key => true for a row already written. A key ending in '|since' holds
     * instead the time (an int from time()) the replicator first saw a
     * source unverified: the nosource row waits one verify pass interval
     * from it. It lives in the process: a restart of the daemon starts it
     * empty, and then one more row is written for a condition that is still
     * true. That is accepted. A table to remember it for ever would cost
     * more than one repeated row.
     *
     * It grows by one entry for each image, node and reason in the life of
     * the process. _auditForget() clears an entry when its condition ends.
     * The growth is bounded by the images and nodes the site has, and it is
     * negligible.
     *
     * @var array
     */
    protected static $auditOnce = [];
    /**
     * The last image copy to each target, as this process saw it (#4439).
     *
     * 'imageID|nodeID' => [itemType, procKey, index], the place in $procRef,
     * while the copy runs, or the exit code once lftp ended (-1 after a
     * signal). No entry means that the copy was interrupted: FOG stopped it,
     * the target went away, or an earlier process started it. A repair uses
     * up an attempt only on an exit code. It lives in the process on purpose:
     * a restart stops the copies, and it empties this list too.
     *
     * @var array
     */
    protected static $imageCopies = [];
    /**
     * What the other masters of a storage group hold of an item, as the last
     * node pass found it (#4582): procKey => [stamp, copies].
     *
     * @var array
     */
    private $_masterCopies = [];
    /**
     * The newest copy of each sync item and snapin to each target (#4453).
     *
     * 'stateKind|stateItemID|nodeID' => [itemType, procKey, index], the place
     * in $procRef, while the copy runs. The end of the copy, seen or forced,
     * removes the entry (_takeSyncCopy()).
     *
     * @var array
     */
    private static $_syncCopies = [];
    /**
     * How a transfer ended that the running-transfer guard saw first (#4453).
     *
     * 'itemType|procKey|index' => the first getProcStatus() answer after the
     * end. PHP before 8.3 gives the exit code only once, so
     * _transferRunning() keeps it here for cleanupProcList().
     *
     * @var array
     */
    private $_endStatuses = [];
    /**
     * Process references
     *
     * @var array
     */
    public $procRef = [];
    /**
     * The log path that names the transfer logs of the running pass.
     *
     * Empty means the service log, static::$log. FOGReplicator sets it for a
     * pass whose descriptor has a transferLog key (#2336).
     *
     * @var string
     */
    protected $transferLogPath = '';
    /**
     * What the items in Recently Deleted need, as itemNeedingAt() of
     * RecycleBin keeps it for a push pass (#3834). FOGReplicator empties it
     * when a pass starts.
     *
     * @var array
     */
    protected $binNeeds = [];
    /**
     * The copies of an image that waited, and wait no more in this push pass
     * (#3834): "image ID|node ID" => true. No check has read them yet, so
     * they are no source until the next pass. Emptied with $binNeeds.
     *
     * @var array
     */
    protected $freedCopies = [];
    /**
     * Process pipes
     *
     * @var array
     */
    public $procPipes = [];
    /**
     * Why the last startTasking() returned false (a START_FAILED_* constant)
     *
     * @var string
     */
    public $startFailure = '';
    /**
     * Node IPs we have in the database to check in service startup
     *
     * Refreshed by waitInterfaceReady() on every pass, not filled once at
     * construction -- read loadKnownIps() before treating this as a value
     * that can be cached.
     *
     * @var array
     */
    public static $knownips = [];
    /**
     * Initializes the FOGService class
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        // FOG_LOG_DIR, not the SERVICE_LOG_PATH globalSetting.
        //
        // The two were independent and nothing kept them in step. FOG_LOG_DIR
        // is derived from the installer's base path, and so are $servicelogs
        // and the /var/log/fog symlink the log viewer reads through -- but the
        // setting stayed at whatever the schema seeded. Relocating the install
        // (GH-850) therefore left the daemons writing to /opt/fog/log while
        // everything else had moved, with nothing reporting it; editing the
        // setting in the UI produced the same split the other way round.
        //
        // The installer now records the setting from $servicelogs
        // (recordGitUpdateSettings), so it shows where logs go and stays true;
        // reading it back here would just reintroduce the second source of
        // truth it exists to document.
        self::$logpath = rtrim(FOG_LOG_DIR, DS) . DS;
    }
    /**
     * The addresses of every enabled storage node, read fresh.
     *
     * Deliberately a method rather than a value cached at construction.
     * waitInterfaceReady() calls it on every pass so an edit made in the UI
     * while a daemon is waiting is actually seen -- see the comment there for
     * why that is the difference between a ten-second wait and a permanent
     * one.
     *
     * @return array
     */
    public static function loadKnownIps()
    {
        // Canonical, so an IPv6 node row typed as FD00::1 or [fd00::1]
        // still matches this machine's own address list.
        return array_map(
            [self::class, 'canonicalIP'],
            (array)Route::getIds(
                'storagenode',
                ['isEnabled' => 1],
                'ip'
            )
        );
    }
    /**
     * Is this a storage-node install: one that connects to the database as
     * the storage node user? The setting FOG_STORAGENODE_MYSQLUSER, or its
     * default, names that user. An install with no database user defined is
     * not one.
     *
     * @return bool
     */
    protected static function isStorageNodeInstall()
    {
        $nodeUser = trim((string)self::getSetting('FOG_STORAGENODE_MYSQLUSER'));
        return defined('DATABASE_USERNAME')
            && in_array(
                (string)DATABASE_USERNAME,
                [$nodeUser, self::STORAGE_NODE_DB_USER],
                true
            );
    }
    /**
     * The public form of isStorageNodeInstall(), for a caller that is not a
     * service (the maintenance script, MasterPin). It reads no setting when
     * no database user is defined.
     *
     * @return bool
     */
    public static function onStorageNodeInstall()
    {
        return defined('DATABASE_USERNAME') && static::isStorageNodeInstall();
    }
    /**
     * Does a daemon of this class run on the main server only (#2998, #2999)?
     * Its writes and its reads (webhook secrets, plugin and retention state,
     * remote server tokens) are not the node account's. A class that sets it
     * does nothing on a storage node install: run() holds it idle.
     *
     * @var bool
     */
    protected static $masterOnly = false;
    /**
     * The one guard of the master-only daemons and passes: true when the
     * work runs on this machine, false on a storage node install.
     *
     * @return bool
     */
    public static function isMainServer()
    {
        return !static::onStorageNodeInstall();
    }
    /**
     * Is this storage node the machine running the daemon?
     *
     * The node's address is resolved and matched against this machine's
     * addresses. self::$ips is filled by getIPAddress(), so call that first.
     * One copy for checkIfNodeMaster() and the multicast daemon's site nodes.
     *
     * @param mixed $id The storage node id.
     *
     * @return bool
     */
    protected static function isLocalNode($id)
    {
        $nodeIP = Route::getIds('storagenode', ['id' => $id], 'ip');
        $ip = self::resolveHostname(
            (string)array_shift($nodeIP)
        );
        return in_array($ip, self::$ips);
    }
    /**
     * The storage node records at the addresses of this machine, masters or
     * not.
     *
     * @param array $where Which records to look at. The address of each one is
     *                     looked up, and a name that does not resolve can take
     *                     seconds.
     *
     * @return int[]
     */
    public static function ownNodeIDs(array $where = ['isEnabled' => 1]): array
    {
        self::getIPAddress();
        return array_values(
            array_filter(
                array_map('intval', (array)Route::getIds('storagenode', $where)),
                static function (int $id): bool {
                    return self::isLocalNode($id);
                }
            )
        );
    }
    /**
     * Which storage node records an installer step may write: the filter for
     * the records of this machine.
     *
     * The installer knows one address. The record of a main server with two
     * network cards can hold the other one (#4065), so there each address of
     * the machine counts. On a storage node install only the given one does.
     *
     * Narrower than ownNodeIDs(), because the caller writes credentials or
     * trusts a key: a record with a name never matches, as a wrong DNS entry
     * could point it here, and neither does an external node (a NAS).
     *
     * @param string $ip The address the installer uses.
     *
     * @return array
     */
    public static function installerNodeFilter(string $ip): array
    {
        $addresses = [$ip];
        if (!self::onStorageNodeInstall()) {
            foreach (self::getIPAddress() as $own) {
                if (filter_var($own, FILTER_VALIDATE_IP)) {
                    $addresses[] = $own;
                }
            }
        }
        return ['ip' => array_values(array_unique($addresses)), 'isExternal' => 0];
    }
    /**
     * Checks if the node runnning this is indeed the master
     *
     * @return array
     */
    protected function checkIfNodeMaster()
    {
        self::getIPAddress();
        // Ids and addresses first, full nodes only for the ones that are this
        // machine. Route::getList() and getItem() serialize a node, and the
        // serializer reads `online`, which opens a TCP connection to the
        // node's ssh port. Serializing every enabled master here therefore
        // probed every master in the estate on every call, and the multicast
        // loop calls this two or more times a pass: sshd logged "Connection
        // closed by <this server>" every few seconds (#1806). getIds()
        // serializes nothing.
        $MasterIDsFound = Route::getIds(
            'storagenode',
            [
                'isMaster' => 1,
                'isEnabled' => 1
            ]
        );
        $StorageNodes = [];
        // Initialized up front because it is handed to the hook below by
        // reference. A server that masters no node never entered the loop,
        // so $MasterIDs auto-vivified to null, and the Location plugin's
        // alterMasters() then called fastmerge() with it -- `array + null`,
        // a PHP 8 TypeError. Being an Error rather than an Exception it
        // walked past the service loop's catch and killed the child, which
        // was re-forked straight back into it. That is every non-master node
        // running the multicast daemon with the Location plugin on (#815).
        $MasterIDs = [];
        $unusable = [];
        foreach ($MasterIDsFound as $id) {
            if (!self::isLocalNode($id)) {
                continue;
            }
            // A node that is gone or does not load must not stop the other
            // masters of this machine. Refs #907, #4571.
            //
            // No `online` check. This node is the machine running the daemon,
            // so it is reachable by definition, and requiring an answer from
            // its sshd let a stopped sshd switch off multicast, which needs
            // no ssh at all. 1.5 never checked here.
            $StorageNode = self::storageNodeItem($id, $why);
            if (!$StorageNode) {
                if (null !== $why) {
                    $unusable[] = $why;
                }
                continue;
            }
            $StorageNodes[] = $StorageNode;
            $MasterIDs[] = $StorageNode->id;
            unset($StorageNode);
        }
        self::$HookManager->processEvent(
            'CHECK_NODE_MASTERS',
            [
                'StorageNodes' => &$StorageNodes,
                'FOGServiceClass' => &$this,
                'MasterIDs' => &$MasterIDs
            ]
        );
        if (count($StorageNodes) > 0) {
            return $StorageNodes;
        }
        throw new \Exception(
            count($unusable) > 0
                ? ' | ' . implode(' ', $unusable)
                : _(' | This is not the master node')
        );
    }
    /**
     * Wait to ensure the network interface is ready
     *
     * @return void
     */
    public function waitInterfaceReady()
    {
        for (;;) {
            self::getIPAddress(true);
            // Re-read on every pass, because this comparison has two sides
            // and only one of them used to be live.
            //
            // getIPAddress(true) forces a fresh read of what the machine
            // currently holds, so the loop already intends to re-poll. The
            // node addresses it is compared against, though, were read once
            // in the constructor and never again -- so if they did not match
            // when the daemon started, they could not begin to match, and the
            // loop below had no exit. The daemon then sat on sleep(10)
            // forever while systemd reported the unit active, which is the
            // failure mode that is hardest to notice.
            //
            // That is not hypothetical: it is what a re-IP looks like. The
            // server's address changes, every daemon comes up unable to match
            // itself against a storagenode row that still holds the old
            // address, and the admin corrects the row in the UI -- which is
            // exactly the fix, and which used to require restarting all ten
            // daemons before it took. Now the next pass sees it.
            self::$knownips = self::loadKnownIps();
            // A storage node address being up is enough, as in 1.5. Waiting
            // for FOG_WEB_HOST too never ends on a storage node: that is the
            // main server's address, not one of the node's own.
            if (count(self::$ips)
                && array_intersect(self::$knownips, self::$ips)
            ) {
                break;
            }
            self::outall(
                sprintf(
                    '%s: %s',
                    _('Interface not ready, waiting for it to come up'),
                    // The node addresses the loop waits for, not the main
                    // server's FOG_WEB_HOST, which it no longer waits for.
                    implode(', ', (array)self::$knownips)
                )
            );
            sleep(10);
        }
        foreach (self::$ips as &$ip) {
            self::outall(
                sprintf(_('Interface Ready with IP Address: %s'), $ip)
            );
            unset($ip);
        }
    }
    /**
     * Wait to ensure the DB is ready
     *
     * @return void
     */
    public function waitDbReady()
    {
        // A loop, not recursion, for the same reason waitInterfaceReady() is
        // one: every ten-second wait used to add a stack frame that was never
        // unwound, so the cost of waiting grew without bound. PHP has no tail
        // calls, so a database that stays down does not just block the daemon
        // -- it slowly consumes it.
        //
        // The test stays in its original positive form deliberately. Written
        // as `while (!getLink())` the analyzer calls the negation always-false,
        // because PDODB::link() is documented `@return object` while it in
        // fact returns false on a failed connect and null after a disconnect
        // -- the class guards on `!self::$_link` in a dozen places, so the
        // docblock is simply wrong. Correcting it is right but is not this
        // change: the accurate type immediately reaches
        // FOGManagerController::sqlexec(), which takes `@param resource $db`
        // and calls $db->prepare() with no guard, and deciding what that
        // should do when the link is false is a DataTables error-handling
        // question, not a daemon one.
        for (;;) {
            if (DatabaseManager::getLink()) {
                return;
            }
            self::outall(
                sprintf(
                    'FOGService: %s - %s',
                    self::shortName($this),
                    _('Waiting for mysql to be available')
                )
            );
            sleep(10);
        }
    }
    /**
     * Displays the banner for fog services
     *
     * @return void
     */
    public function getBanner()
    {
        // GH-497: this was twenty lines of ASCII art per start. Now that the
        // log survives a restart it is repeated noise rather than a one-off
        // header, and it pushed real output out of view in a `tail`. One line
        // keeps what the banner was actually useful for -- a visible marker of
        // where a restart begins, and which build is running.
        //
        // Called from run() now rather than from each entry point, so it is
        // emitted once per daemon start exactly as before. The signature is
        // unchanged: MulticastManager overrides run() and still calls it.
        self::outall(
            sprintf(
                '===== FOG %s -- %s starting =====',
                FOG_VERSION,
                self::shortName($this)
            )
        );
    }
    /**
     * Outputs the string passed
     *
     * @param string $string the string to output
     *
     * @return void
     */
    public static function outall($string)
    {
        self::wlog("$string\n", static::$log);
        return;
    }
    /**
     * Get's the current datetime
     *
     * @return string
     */
    public static function getDateTime()
    {
        return self::niceDate()->format('m-d-y g:i:s a');
    }
    /**
     * Rotates a service log that has reached its size limit.
     *
     * GH-497: this used to unlink the log outright, which threw away the
     * run you most likely wanted to read -- the one that had just filled
     * the file. Shift the numbered generations instead and drop only the
     * oldest, so there is always history behind the live file.
     *
     * Kept at a fixed five generations rather than a new setting. Disk cost
     * is SERVICE_LOG_SIZE * (KEEP + 1) and admins already control the first
     * term, so a second knob buys nothing and would cost a schema step on
     * both branches.
     *
     * Two writers can race here: the supervisor and its forked child share
     * a log, and both could see an oversize file and rotate. The loss is a
     * duplicated shift, not corruption, and wlog() holds its handle only
     * for the length of one write -- not worth a lock file.
     *
     * @param string $path the log path to rotate
     *
     * @return void
     */
    protected static function rotateLog($path)
    {
        $keep = 5;
        if (file_exists("{$path}.{$keep}")) {
            unlink("{$path}.{$keep}");
        }
        // Descending. Going the other way would overwrite .2 with .1 before
        // .2 itself had been moved up to .3.
        for ($i = $keep - 1; $i >= 1; $i--) {
            if (file_exists("{$path}.{$i}")) {
                rename("{$path}.{$i}", sprintf('%s.%d', $path, $i + 1));
            }
        }
        rename($path, "{$path}.1");
    }
    /**
     * Outputs the passed string to the log
     *
     * @param string $string the string to write to log
     * @param string $path   the log path to write to
     *
     * @return void
     */
    protected static function wlog($string, $path)
    {
        // An empty path has nowhere to write (PHP 8: file_exists('') and
        // fopen('') throw ValueError).
        if ('' === (string)$path) {
            return;
        }
        // A log that append() will refuse is not rotated either. That
        // includes a folder, such as web, whose name is a plain file name.
        if (ServiceLog::isSafe($path) && is_file($path)) {
            $filesize = (float)self::getFilesize($path);
            $max_size = (float)self::getSetting('SERVICE_LOG_SIZE');
            if (!$max_size) {
                $max_size = 500000;
            }
            if ($filesize >= $max_size) {
                self::rotateLog($path);
            }
        }
        $line = sprintf('[%s] %s', self::getDateTime(), $string);
        if (ServiceLog::append($path, $line)) {
            return;
        }
        // Said once for each log, or this would fill the service master log.
        if (!isset(self::$_badLogs[$path])) {
            self::$_badLogs[$path] = true;
            error_log(
                'The log ' . $path . ' is not written. It must be a regular'
                . ' file that this service can open, not a link, and for a'
                . ' service that runs as root its folder must belong to root.'
            );
        }
    }
    /**
     * The log file of a service, for its *LOGFILENAME setting (#3924).
     *
     * Every service gets its log from here. The setting is a file name and
     * never a path, so no service joins it to a folder itself. For a value
     * that is not a plain file name the service uses its default name, and
     * says so in that log, once for each setting.
     *
     * @param string      $setting the setting
     * @param string|null $value   its stored value
     * @param string      $dir     the folder, with the separator at the end;
     *                             '' for FOG's log folder
     *
     * @return string
     */
    protected static function serviceLogFile($setting, $value, $dir = '')
    {
        $name = ServiceLog::fileName($setting, $value);
        $path = ($dir ?: (self::$logpath ?: rtrim(FOG_LOG_DIR, DS) . DS))
            . $name;
        if (!ServiceLog::isFileName($value)
            && !isset(self::$_badLogs[$setting])
        ) {
            self::$_badLogs[$setting] = true;
            self::wlog(
                ' * ' . sprintf(
                    _('%1$s is not a plain file name, so this service logs to %2$s.'),
                    $setting,
                    $name
                ) . "\n",
                $path
            );
        }

        return $path;
    }
    /**
     * Attempts to start the service
     *
     * @return void
     */
    public function serviceStart()
    {
        self::outall(
            sprintf(
                ' * Starting %s Service',
                self::shortName($this)
            )
        );
        self::outall(
            sprintf(
                ' * Checking for new items every %s seconds',
                static::$zzz
            )
        );
        self::outall(' * Starting service loop');
        return;
    }
    /**
     * Runs the service
     *
     * @return void
     */
    public function serviceRun()
    {
        $this->waitDbReady();
        $tmpTime = (int) self::getSetting(static::$sleeptime);
        if (static::$zzz != $tmpTime) {
            static::$zzz = $tmpTime;
            self::outall(
                sprintf(
                    " | Sleep time has changed to %s seconds",
                    static::$zzz
                )
            );
        }
    }
    /**
     * The whole life of a daemon: bring it up, then run it until killed.
     *
     * This is the loop that used to be copy-pasted into each of the ten
     * entry points under packages/service/. Those files are named for their
     * systemd unit and so carry no extension, which put them outside every
     * *.php filter in the tree -- PHPStan's paths, bin/import-core-classes.php
     * and tests/no-bare-core-references.test.php alike. The PSR-4 sweep
     * therefore skipped all ten, each kept a bare `FOGCore::niceDate()` that
     * no longer resolved, and every daemon died one iteration in while systemd
     * reported the unit active (GH-1498).
     *
     * Living here instead of there is the actual fix for that class of bug:
     * this file is analyzed, swept and deployed by the same paths as the rest
     * of core, and what remains in packages/service/ is a five-line stub with
     * no logic left to drift. ExecStart deliberately still points at that
     * stub rather than into the webroot -- eight of the ten units run as root
     * with Restart=always, and the webroot is writable by the web user.
     *
     * @return void
     */
    public function run()
    {
        $this->getBanner();
        $this->waitInterfaceReady();
        $this->waitDbReady();
        // A master-only daemon does nothing on a storage node install, and
        // holds no database connection while it waits (#2998, #2999).
        if (static::$masterOnly && !static::isMainServer()) {
            self::outall(
                ' * ' . _('This service runs on the main server only. This storage node install holds it idle.')
            );
            PDODB::disconnect();
            for (;;) {
                sleep(3600);
            }
        }
        $this->serviceStart();
        $nextrun = null;
        // for(;;) rather than while(true), matching Service_persist()'s own
        // supervisor loop in packages/service/lib/service_lib.php.
        for (;;) {
            if (!static::$zzz) {
                static::$zzz = static::$sleepdefault;
            }
            if (null === $nextrun) {
                // A storage node keeps its own secrets from the main server
                // (#2998); this is a no-op on the main server.
                NodeCredsCache::refreshIfStale(time());
                NetworkScopes::forgetAddresses();
                $this->serviceRun();
                $nextrun = $this->nextRunAfterPass($this->scheduleNextRun());
                $this->releaseDbWhileIdle();
            }
            if (self::niceDate() < $nextrun) {
                $this->waitUntilDue($nextrun);
                continue;
            }
            // Reconnect for the pass. Not every serviceRun() override calls
            // the parent, which is where waitDbReady() otherwise runs.
            $this->waitDbReady();
            $nextrun = $this->scheduleNextRun();
            NodeCredsCache::refreshIfStale(time());
            NetworkScopes::forgetAddresses();
            $this->serviceRun();
            $nextrun = $this->nextRunAfterPass($nextrun);
            $this->releaseDbWhileIdle();
        }
    }
    /**
     * Close the database connection until the next pass (forum 18345).
     *
     * A daemon used to keep its connection for its whole life, asleep or
     * not. Every FOG server runs eleven daemons, storage nodes included, and
     * all of them connect to the main server's database. A main server with
     * twenty storage nodes then held several hundred idle connections, past
     * MariaDB's default max_connections of 151. Once full, the web UI and the
     * agents could not connect at all.
     *
     * Kept while a transfer is live: waitUntilDue() reaps it through
     * doHousekeeping(), which can query. The idle wait otherwise reads
     * nothing from the database, and run() reconnects before the next pass.
     * ImageVerify, SyncReplicator and FileDeleter are the exceptions: their
     * waitUntilDue() overrides look for work every minute, so they reconnect
     * for that look (waitDbReady()) and call this method again when the look
     * is done.
     *
     * @return void
     */
    protected function releaseDbWhileIdle()
    {
        if (!empty($this->procRef)) {
            return;
        }
        PDODB::disconnect();
    }
    /**
     * The next run, once the pass is over. The interval is taken from the
     * START of a pass (scheduleNextRun() runs before serviceRun()), so a
     * pass cannot use scheduleNextRun() to bring the next one forward on
     * what it just found. A service that must bring the next run forward
     * overrides this. The default changes nothing.
     *
     * @param \DateTime $nextrun the run scheduled before the pass
     *
     * @return \DateTime
     */
    protected function nextRunAfterPass($nextrun)
    {
        return $nextrun;
    }
    /**
     * Idle until the next pass is due, reaping transfers while any are live.
     *
     * The loop used to wake ten times a second unconditionally -- usleep(100000)
     * plus a doHousekeeping() -- whatever the service was waiting for. Measured
     * on an idle server that is 43 s of CPU per day per daemon, 432 s across the
     * ten, none of it doing anything: ImageSize spends an hour between passes and
     * woke 36,000 times to get there.
     *
     * The 100ms tick is not arbitrary, though, and this is why the rate is
     * conditional rather than simply longer. cleanupProcList() is what notices a
     * finished replication transfer, closes its pipes and proc_close()s it; at a
     * slower rate a completed transfer sits unreaped, and its "Copy finished"
     * line arrives late. So: tick at the old rate exactly while there is
     * something in $procRef to reap, and idle properly when there is not.
     *
     * $procRef is populated only by startTasking(), i.e. only by the two
     * replicators and MulticastManager, and only while a transfer is actually
     * running. Every other daemon, and those three between transfers, take the
     * cheap path -- which is the case that was costing everything.
     *
     * The cap keeps a long interval from becoming a long blind spot:
     * serviceRun() re-reads $sleeptime each pass, so an admin shortening a
     * 3600 s interval would otherwise not be noticed until the pass after next.
     * Shutdown does not depend on it -- the child clears its signal handlers in
     * Service_persist(), so SIGTERM ends it mid-sleep.
     *
     * @param \DateTime $nextrun when the next pass is due
     *
     * @return void
     */
    protected function waitUntilDue($nextrun)
    {
        if (!empty($this->procRef)) {
            usleep(100000);
            $this->doHousekeeping();
            // The last transfer may just have been reaped: release now,
            // not only at the end of the next pass.
            $this->releaseDbWhileIdle();
            return;
        }
        $nap = self::idleNap($nextrun->getTimestamp() - time());
        if ($nap < 1) {
            usleep(100000);
            return;
        }
        sleep($nap);
    }
    /**
     * Whole seconds to sleep, given the seconds left before the next pass.
     *
     * Split out from waitUntilDue() so the arithmetic can be tested without a
     * database, a service instance or a five-second wait -- the surrounding
     * method is all side effects, and a test of it could only ever assert on
     * elapsed wall-clock, which is exactly the kind of assertion that goes
     * flaky and then gets deleted.
     *
     * 0 means "do not sleep": the pass is due now, or its deadline has
     * already gone by, and the caller should tick straight through.
     *
     * @param int $remaining seconds until the next pass is due
     *
     * @return int
     */
    public static function idleNap($remaining)
    {
        if ($remaining < 1) {
            return 0;
        }
        return (int)min($remaining, self::IDLE_TICK_CAP);
    }
    /**
     * When the next pass is due: now, plus this service's sleep time.
     *
     * The pluralization this replaces was inverted -- `$zzz != 1 ? '' : 's'`
     * appended the "s" only when the interval was exactly one second, giving
     * "+1 seconds" and "+600 second". DateTime::modify() accepts either form,
     * so nothing misbehaved; dropping the ternary removes the trap rather
     * than inverting it.
     *
     * @return \DateTime
     */
    protected function scheduleNextRun()
    {
        return self::niceDate()->modify(
            sprintf('+%d seconds', (int)static::$zzz)
        );
    }
    /**
     * The files of a sync item or an image on this node, hidden files
     * included.
     *
     * Regular files only. A symlink is never listed and never entered, and
     * one whose target cannot be read is logged for an image. For a
     * sync item, a path that SyncPath::isExcluded() names is left out, as the
     * lftp options leave it out. FOGFTP::listrecursive() with its sync flag
     * does the same on the target.
     *
     * @param string $path       The real path of the folder.
     * @param string $rel        The part below $path, for the recursion.
     * @param bool   $incomplete Set to true when a folder or an entry could
     *                           not be read, so the list can lack files that
     *                           are there. Never set to false here.
     * @param bool   $every      True for an image: no name is left out.
     * @param array  $notFiles   Gets the absolute path of each symlink, and
     *                           of anything else that is no file and no
     *                           folder.
     *
     * @return array The absolute file paths.
     */
    protected static function syncLocalFiles(
        $path,
        $rel = '',
        &$incomplete = false,
        $every = false,
        array &$notFiles = []
    ) {
        $dir = $rel === '' ? $path : "$path/$rel";
        $files = [];
        if (SyncPathRules::isPoolAliasPath($dir) || SyncPathRules::isPoolAliasPath(realpath($dir) ?: $dir)) {
            return $files;
        }
        $names = @scandir($dir);
        if (false === $names) {
            // An unreadable folder has no files to list. Casting false to an
            // array would give [false], which names "$dir/" again: the same
            // folder, for ever.
            self::outall(
                ' | ' . sprintf(
                    _('Cannot read the folder %s, so it is not listed.'),
                    $dir
                )
            );
            $incomplete = true;
            return $files;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || SyncPathRules::isPoolAliasPath($name)) {
                continue;
            }
            $full = "$dir/$name";
            $relName = $rel === '' ? $name : "$rel/$name";
            if (!$every && SyncPath::isExcluded($relName)) {
                continue;
            }
            if (!$every && is_link($full)) {
                $notFiles[] = $full;
                continue;
            }
            if (!file_exists($full)) {
                // The folder names it and it cannot be read: a mount that
                // does not answer looks like this. So does a symlink to it.
                self::outall(
                    ' | ' . sprintf(
                        is_link($full)
                            ? _('The target of the symlink %s cannot be read.')
                            : _('Cannot read %s, so it is not listed.'),
                        addcslashes($full, "\0..\37\177")
                    )
                );
                $incomplete = true;
            }
            if (is_link($full)) {
                $notFiles[] = $full;
            } elseif (is_dir($full)) {
                $files = self::fastmerge(
                    $files,
                    self::syncLocalFiles($path, $relName, $incomplete, $every, $notFiles)
                );
            } elseif (is_file($full)) {
                $files[] = $full;
            } elseif (file_exists($full)) {
                $notFiles[] = $full;
            }
        }
        return $files;
    }
    /** Resolve an image placement after checking the live engine state. */
    protected function imageReplicaPlacement(Image $image, $node, bool $local): array
    {
        $refusal = Image::changingRefusal((int)$image->get('id'));
        if ('' !== $refusal) {
            throw new \RuntimeException($refusal);
        }
        $placement = StoragePaths::placement($image, new StorageNode((int)$node->id), $local);
        if ('' === trim($placement['ftppath']) && (!$local || !$placement['managed'])) {
            throw new \RuntimeException(_('The image storage alias is unavailable'));
        }
        if ($local && !$placement['managed']) {
            $placement['path'] = $placement['ftppath'];
        }
        return $placement;
    }

    /**
     * Why the pool of an image on a target takes no new files now
     * (StoragePools::copySpaceRefusal()).
     *
     * @throws \RuntimeException when the image has no usable place there
     *
     * @return array{text: string, log: string, isNews: bool}|null
     */
    protected function copySpaceRefusal(Image $image, int $nodeID): ?array
    {
        return StoragePools::copySpaceRefusal($image, $nodeID);
    }

    /** Read the source generation's authoritative whole-file hashes. */
    protected function replicaSourceManifest(int $imageID, int $generation): array
    {
        return (new ImageManifestFileManager())->forGeneration($imageID, $generation);
    }

    /**
     * Ask the selected recipient to confirm one managed replica file.
     *
     * The file is confirmed when 'sha256' is set. Otherwise 'why' is the
     * reason for the log, and 'code' its code in
     * ImageCopyWaitManager::reasonText(). 'size' is the size the recipient
     * sees now, null when it is not known. 'all' is true when the reason holds
     * for every file of the image, so there is no use in asking about the next
     * one.
     *
     * @return array{size: int|null, sha256: string|null, code: string, why: string, all: bool}
     */
    protected function replicaFileInfo($source, $target, int $imageID, string $path): array
    {
        // $why is for a reason whose log line says more than its code.
        $unconfirmed = static function (string $code, bool $all, ?int $size = null, ?string $why = null): array {
            return [
                'size' => $size,
                'sha256' => null,
                'code' => $code,
                'why' => $why ?? (string)ImageCopyWaitManager::reasonText($code),
                'all' => $all
            ];
        };
        $pin = trim((string)$target->tlsPin);
        $sourceIP = trim((string)$source->ip);
        if (!FosTlsPin::isPin($pin)) {
            return $unconfirmed('pin', true);
        }
        if (!filter_var($sourceIP, FILTER_VALIDATE_IP)) {
            return $unconfirmed('address', true);
        }
        // The target answers 400 to such a name, as an older version does.
        if (ContentEndpoint::REPLICA_IMAGE_FILE !== $path && !ImageArchiveStore::validNewPath($path)) {
            return $unconfirmed('name', false);
        }
        $op = ContentEndpoint::REPLICA_FILE_INFO;
        $senderID = (string)(int)$source->id;
        $recipientID = (string)(int)$target->id;
        $time = (string)time();
        $signature = NodeIdentity::signText(
            NodeIdentity::keyFile(),
            ContentEndpoint::nodeText($op, (string)$imageID, $recipientID, $path, $senderID, $time)
        );
        if (null === $signature) {
            return $unconfirmed('key', true);
        }
        $query = ['op' => $op, 'imageid' => $imageID, 'nodeid' => $recipientID, 'path' => $path];
        $url = ContentToken::urlFor(trim((string)$target->ip), (string)$target->webroot)
            . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $body = '';
        $answer = ImagePull::fetch(
            $url,
            [
                CURLOPT_PINNEDPUBLICKEY => 'sha256//' . $pin,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_CONNECTTIMEOUT => ImagePull::CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_INTERFACE => $sourceIP,
                CURLOPT_NOPROXY => '*',
                CURLOPT_HTTPHEADER => [
                    'X-FOG-Node-Id: ' . $senderID,
                    'X-FOG-Node-Time: ' . $time,
                    'X-FOG-Node-Sig: ' . $signature
                ]
            ],
            static function (string $chunk, int $status) use (&$body): bool {
                if (!in_array($status, [200, 202], true) || strlen($body) + strlen($chunk) > 1024) {
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        $status = (int)($answer['status'] ?? 0);
        if (in_array($status, [400, 404], true)) {
            return $unconfirmed('older', true, null, sprintf(_('the target runs an older FOG version (HTTP %d)'), $status));
        }
        if (in_array($status, [401, 403], true)) {
            // An older version asks for the master of the group first: 403.
            return $unconfirmed(
                'refused',
                true,
                null,
                sprintf(_('the target refused the request, or runs an older FOG version (HTTP %d)'), $status)
            );
        }
        $unable = sprintf(_('the target could not answer (HTTP %d)'), $status);
        if (0 !== $status && !in_array($status, [200, 202], true)) {
            return $unconfirmed('unable', false, null, $unable);
        }
        if (0 === $status || 0 !== ($answer['errno'] ?? 0)) {
            return $unconfirmed('silent', true);
        }
        $result = json_decode($body, true);
        $size = $result['size'] ?? null;
        $size = is_int($size) && $size >= 0 ? $size : null;
        if (202 === $status) {
            return $unconfirmed('reading', false, $size);
        }
        $sha256 = $result['sha256'] ?? null;
        if (null === $size || !is_string($sha256) || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $sha256)) {
            return $unconfirmed('unable', false, null, $unable);
        }
        return ['size' => $size, 'sha256' => $sha256, 'code' => '', 'why' => '', 'all' => false];
    }

    /**
     * Replicates data without having to keep repeating
     *
     * @param int    $myStorageGroupID this servers groupid
     * @param int    $myStorageNodeID  this servers nodeid
     * @param object $Obj              that is trying to send data
     * @param bool   $master           master->master or master->nodes
     * @param bool   $deleteTargetOnlyFiles delete a file that exists only on
     *                                      the target; false keeps it (#2322).
     * @param array  $pullNodeIDs      the target nodes that pull this image
     *                                 over HTTPS, so get no FTP push (ADR
     *                                 0046, step 2).
     * @param array|null $only         null, or a Sync now of a sync item
     *                                 (#3848), for some of the targets:
     *                                 'nodes' => int[], the chosen node IDs;
     *                                 the pass touches no other node.
     *                                 'checkOnly' => bool, compare only:
     *                                 nothing is deleted and nothing starts.
     *                                 'outcome' => callable(int $nodeID,
     *                                 string $state, string $message, array
     *                                 $detail): what the pass did with a
     *                                 chosen node. $state is one that
     *                                 syncStates has, or `differs` from a
     *                                 compare only. $detail has the count
     *                                 `partial` for a pending target with the
     *                                 right files, some compared in part
     *                                 only; `unread`, how many of these gave
     *                                 no hash, so that only the size is
     *                                 compared; `unreadSmall`, how many of
     *                                 those are smaller than 10 MiB;
     *                                 `removed` for a pending
     *                                 target that lost its extra files;
     *                                 `blocked` for a pending target that
     *                                 mayChangeTarget() refused; and
     *                                 `transfer`, the keys in procRef, for
     *                                 copying.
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
        // Compared as text. An array key would turn the name 1 into a number,
        // and array_filter() without a test drops the name 0 (#3475).
        $unique = function ($item) {
            return array_values(array_unique($item, SORT_STRING));
        };
        $itemType = $master ? 'group' : 'node';
        $groupID = $myStorageGroupID;
        if ($master) {
            // Resolve the groups BEFORE $find is built. Between 2018 and
            // this fix the assignment sat inside the second `if ($master)`
            // below, after $find had already copied $groupID by value -- so
            // it was a dead write and master->master replication searched
            // the replicator's OWN group. A group has one master, the loop
            // below then skips it as self, and the count check reported
            // "There are no members to sync to" on every cycle of every
            // install. Group->Nodes was never affected: it wants exactly
            // this group and does not enter the branch.
            $groupID = $Obj->get('storagegroups');
        }
        $find = [
            'isEnabled' => [1],
            'storagegroupID' => $groupID
        ];
        if ($master) {
            $find['isMaster'] = [1];
        }
        // The throws below are what this method already uses to report "cannot
        // sync from here", and a node that is gone or does not load belongs
        // with them rather than exiting. Refs #907, #4571.
        $myStorageNode = self::storageNodeItem($myStorageNodeID, $why);
        if (!$myStorageNode) {
            throw new \Exception($why ?? _('This node could not be found'));
        }
        if (!$myStorageNode->isMaster) {
            throw new \Exception(_('This is not the master for this group'));
        }
        if (!$myStorageNode->online) {
            throw new \Exception(_('This node does not appear to be online'));
        }
        $StorageNodes = Route::getList('storagenode', $find);
        // Short name: compared to 'Snapin' below to pick between the
        // snapin path fields and the image path fields.
        $objType = self::shortName($Obj);
        // A sync item (#2336) never copies a symlink or a key file, and it
        // lists hidden files: every file of ssl/CA is a dotfile.
        $isSyncItem = 'SyncPath' === $objType;
        // A snapin is one file in the node's snapin folder. It gets the same
        // rules as a sync item: its file name and both folders are checked
        // on every pass, and lftp runs as root.
        $isSnapin = 'Snapin' === $objType;
        $groupOrNodeCount = count($StorageNodes);
        $counttest = 2;
        if (!$master) {
            $groupOrNodeCount--;
            $counttest--;
        }
        $name = $Obj->get('name');
        // A name can hold a newline, which would forge a log line. The log
        // lines below show it escaped; the raw name stays the key. A literal
        // mask, not a constant: the tests lift this method out of the class.
        $shownName = addcslashes((string)$name, "\0..\37\177");
        // The key of this item in the process table. One daemon now runs a
        // sync path and a snapin in turn (#2336), and the two can share a
        // name, so the kind is part of the key.
        $procKey = $objType . ':' . $name;
        // The Storage Sync overview shows what this pass decided for each
        // sync item and snapin on each target node (schema 533). An image
        // keeps imageVerifications and writes no row here. A write that fails
        // is logged and never ends the pass.
        $stateKind = $isSyncItem ? 'syncpath' : ($isSnapin ? 'snapin' : null);
        $stateItemID = (int)$Obj->get('id');
        $recordState = function ($nodeID, $state, $message = '', array $detail = []) use ($stateKind, $stateItemID, $only) {
            if (null !== $only) {
                ($only['outcome'])((int)$nodeID, $state, (string)$message, $detail);
            }
            // The overview has no state for a compare that copies nothing.
            $state = 'differs' === $state ? 'failed' : $state;
            if (null === $stateKind) {
                return;
            }
            self::_recordSyncState(
                $stateKind,
                $stateItemID,
                (int)$nodeID,
                $state,
                (string)$message
            );
        };
        // Whether a Sync now leaves a node out.
        $notChosen = function ($nodeID) use ($only) {
            return null !== $only && !in_array((int)$nodeID, $only['nodes'], true);
        };
        // The same state for every target node of the item: the nodes of
        // the pass but this one, and, for a group to group pass, but the
        // nodes of this group.
        $targets = array_filter(
            $StorageNodes,
            function ($target) use ($master, $myStorageNodeID, $myStorageGroupID, $notChosen) {
                return $target->id != $myStorageNodeID
                    && !($master && $target->storagegroupID == $myStorageGroupID)
                    && !$notChosen($target->id);
            }
        );
        $recordTargets = function ($state, $message) use ($recordState, $targets) {
            foreach ($targets as $target) {
                $recordState($target->id, $state, $message);
            }
        };
        // Shows on the image page why the image is not copied to a node; null
        // takes that back. A copy that is right keeps its row: it waits for
        // nothing, and a Failed row can stop the deploys from the node. One
        // with the problems of a check is not right, whatever its state says
        // now (#4338).
        $showRefused = function ($nodeID, $reason) use ($Obj, $myStorageNodeID) {
            try {
                $rows = new ImageVerificationManager();
                $imageID = (int)$Obj->get('id');
                $generation = (int)$Obj->get('generation');
                if (null === $reason) {
                    $isRefused = $rows->isRefused($imageID, $nodeID);
                    if ($isRefused) {
                        $this->freedCopies[$imageID . '|' . $nodeID] = true;
                    }
                    $rows->clearRefused($imageID, $nodeID, $isRefused);
                } else {
                    // A running copy that the refusal stops gets its attempt
                    // back (#4446), so this runs before stopTransfers(). With
                    // no transfer of its own, as on the target's machine or
                    // after a restart, the process stops nothing.
                    $copy = self::$imageCopies[$imageID . '|' . $nodeID] ?? null;
                    $ended = !is_array($copy) || null === $this->_transferRunning(...$copy);
                    // Another server sends the copies to this node. While a
                    // repair is open, that server must end it: only it knows
                    // whether it stops a copy, and gives the attempt back
                    // then (#4459). With automatic repair off, no attempt
                    // counts, and the refusal holds this node back as a source.
                    if ((int)$nodeID === (int)$myStorageNodeID
                        && self::_repairEnabled('Image')
                        && $rows->isRepairOpen($imageID, (int)$nodeID, $generation)
                    ) {
                        return;
                    }
                    // A copy that reads as confirmed can be half copied.
                    if (!$ended
                        || !self::copyConfirmed($imageID, $nodeID, $generation, true)
                        || $rows->sourceFailed($imageID, $nodeID, $generation)
                    ) {
                        $rows->markRefused($imageID, $nodeID, $reason, $ended);
                    }
                }
            } catch (\Throwable $e) {
                self::outall(
                    ' * ' . sprintf(
                        _('Could not record the sync state of node %1$d: %2$s'),
                        $nodeID,
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
            }
        };
        // Keeps the row that says since when the newest copy of the image waits
        // for a node, and why (#4190). $code is a code of
        // ImageCopyWaitManager::reasonText(), and null removes the row. A
        // confirmed copy is the newest one, so it waits for nothing, unless
        // $differs: then a file of it is not the one of the source now. No
        // failure here ends the pass.
        $keepWait = function (int $nodeID, ?string $code, bool $differs = false) use ($Obj, $shownName): void {
            try {
                $imageID = (int)$Obj->get('id');
                $waits = new ImageCopyWaitManager();
                $wrote = null === $code
                    || (!$differs && self::copyConfirmed($imageID, $nodeID, (int)$Obj->get('generation'), true))
                    ? $waits->clear($imageID, $nodeID)
                    : $waits->store($imageID, $nodeID, $code);
                $error = false === $wrote ? _('the write failed') : null;
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
            if (null !== $error) {
                self::outall(
                    ' * ' . sprintf(
                        _('%1$s: could not record whether the copy on node %2$d waits: %3$s'),
                        $shownName,
                        $nodeID,
                        addcslashes($error, "\0..\37\177")
                    )
                );
            }
        };
        // Whether an image in Recently Deleted needs the files that a copy of
        // this image to a node would replace (#3834): a restore would find
        // other files. It logs the reason and shows it at the node. The reason
        // names no image. $destination is where the copy goes on that node
        // (imageReplicaPlacement()), and $left is what Image::copyRefusal()
        // takes.
        $imageRefused = function ($StorageNode, array $destination, ?array $left) use ($Obj, $shownName, $showRefused) {
            $reason = Image::copyRefusal(
                $StorageNode,
                (string)$destination['ftppath'],
                (string)$Obj->get('path'),
                (int)$Obj->get('id'),
                $left,
                $this->binNeeds
            );
            if (null !== $reason) {
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: not copying to %2$s: %3$s'),
                        $shownName,
                        addcslashes((string)$StorageNode->name, "\0..\37\177"),
                        addcslashes((string)Image::refusalText($reason, (string)$Obj->get('path')), "\0..\37\177")
                    )
                );
                $showRefused((int)$StorageNode->id, $reason);
            }
            return null !== $reason;
        };
        // The nodes of a group often wait for the same entry in Recently
        // Deleted. A pass whose source cannot send ends before it asks for
        // them, so each shows its reason, or loses an old one, here. With no
        // place for the copy there is nothing to ask: its transfer stops, as
        // in the pass, and the row stays as it is.
        $showWaiting = function () use ($targets, $Obj, $shownName, $imageRefused, $showRefused, $itemType, $procKey) {
            foreach ($targets as $i => $target) {
                try {
                    $destination = $this->imageReplicaPlacement($Obj, $target, false);
                } catch (\RuntimeException $error) {
                    $this->stopTransfers($itemType, $procKey, $i);
                    self::outall(
                        ' | ' . sprintf(
                            _('%1$s: not copying to %2$s: %3$s'),
                            $shownName,
                            addcslashes((string)$target->name, "\0..\37\177"),
                            addcslashes($error->getMessage(), "\0..\37\177")
                        )
                    );
                    continue;
                }
                if ($imageRefused($target, $destination, null)) {
                    $this->stopTransfers($itemType, $procKey, $i);
                } else {
                    $showRefused((int)$target->id, null);
                }
            }
        };
        // This node waited for its own copy when another node was the source
        // (#3834). Nothing copies to a source, so nothing else takes the old
        // reason back. The files here can be older than the image, so a check
        // is due, and no copy leaves this node in the pass that asks for it:
        // an image is asked for its groups and then for its nodes, and the
        // pass of another group can take the reason back first.
        $free = 'Image' === $objType && isset($this->freedCopies[(int)$Obj->get('id') . '|' . (int)$myStorageNodeID]);
        $waits = 'Image' === $objType && !$free
            && (new ImageVerificationManager())->isRefused((int)$Obj->get('id'), (int)$myStorageNodeID);
        if ($waits) {
            try {
                $free = null === Image::copyRefusal(
                    $myStorageNode,
                    (string)$this->imageReplicaPlacement($Obj, $myStorageNode, false)['ftppath'],
                    (string)$Obj->get('path'),
                    (int)$Obj->get('id'),
                    null,
                    $this->binNeeds
                );
            } catch (\RuntimeException $error) {
                // No place for the copy: the row stays, as for a target.
                self::outall(' | ' . $shownName . ': ' . addcslashes($error->getMessage(), "\0..\37\177"));
            }
            if ($free) {
                $showRefused((int)$myStorageNodeID, null);
            }
        } elseif ('Image' === $objType && !$free && !Image::isReplicationSource($myStorageGroupID, (int)$Obj->get('id'))
            && !self::copyConfirmed((int)$Obj->get('id'), (int)$myStorageNodeID, (int)$Obj->get('generation'))
            && !self::_sourceFailed($objType, $Obj, $myStorageNodeID)
        ) {
            // The pass of the group that this copy comes from can be later in
            // the cycle, or on another machine. The files here can still be
            // those of the deleted image, so do not wait for its answer.
            try {
                $waits = $imageRefused($myStorageNode, $this->imageReplicaPlacement($Obj, $myStorageNode, false), null);
            } catch (\RuntimeException $error) {
                $waits = true;
                self::outall(' | ' . $shownName . ': ' . addcslashes($error->getMessage(), "\0..\37\177"));
            }
        }
        if ($free) {
            $showWaiting();
            self::outall(
                ' * ' . sprintf(
                    _('%s: nothing stops the copy on this node any more. It is replicated from here in a later pass.'),
                    $shownName
                )
            );
            return;
        }
        if ($waits) {
            // Whatever generation the reason is of (#3834).
            $showWaiting();
            self::outall(
                ' * ' . sprintf(
                    _('%s: this node waits for its own copy, so it is not replicated from here. The image page says why.'),
                    $shownName
                )
            );
            return;
        }
        // Nothing copies to a source, so nothing else takes back the reason
        // from the time when another node was the source (#4338). Asked before
        // the count: the last node of a group is a source too.
        $sourceFailed = self::_sourceFailed($objType, $Obj, $myStorageNodeID);
        if ($sourceFailed
            && Image::isReplicationSource($myStorageGroupID, (int)$Obj->get('id'))
        ) {
            $showRefused((int)$myStorageNodeID, null);
        }
        if ($groupOrNodeCount < $counttest) {
            self::outall(
                ' * ' . _('Not syncing') . ' ' . $objType . ' '
                . _('between') . ' ' . _($itemType) . 's'
            );
            self::outall(
                ' | ' . $objType . ' ' . _('Name') . ': ' . $shownName
            );
            self::outall(
                ' | ' . _('There are no members to sync to')
            );
            return;
        }
        // Two enabled masters in one group (#4582). FOG does not know which one
        // has the newest copy. So a node that lacks the item gets it, and a
        // different copy is never replaced. With one master in each group
        // nothing below changes.
        $mastersOf = [];
        $ownMasters = [];
        foreach ($StorageNodes as $target) {
            if (1 !== (int)$target->isMaster) {
                continue;
            }
            $mastersOf[(int)$target->storagegroupID][] = addcslashes((string)$target->name, "\0..\37\177");
            if ($target->storagegroupID == $myStorageGroupID) {
                $ownMasters[(int)$target->id] = $target;
            }
        }
        $ownMasters += [(int)$myStorageNodeID => $myStorageNode];
        $isShared = count($ownMasters) > 1;
        $mastersOf = array_filter(
            $mastersOf,
            static function ($names) {
                return count($names) > 1;
            }
        );
        // What the other masters of this group hold, as the node pass finds
        // it: lacks, same, differs or unknown. The group pass uses what the
        // last node pass found, and waits for it after a restart. A new
        // capture or a new snapin file starts it over.
        $copyStamp = $objType . '|' . (int)$Obj->get('generation') . '|' . $Obj->get('hash');
        $copies = array_fill_keys(array_keys($ownMasters), 'unknown');
        unset($copies[(int)$myStorageNodeID]);
        $isWaiting = $isShared && $master;
        if ($copyStamp === ($this->_masterCopies[$procKey]['stamp'] ?? null)) {
            $copies = array_intersect_key($this->_masterCopies[$procKey]['copies'], $copies) + $copies;
            $isWaiting = false;
        }
        // Whether this node sends the item to a target that lacks it. Null:
        // another master sends it, or this pass has to wait.
        $maySend = function ($targetID) use (&$copies, $ownMasters, $myStorageNodeID, $isWaiting): ?bool {
            if ($isWaiting) {
                return null;
            }
            $others = array_diff_key($copies, [(int)$targetID => true]);
            if (array_intersect($others, ['differs', 'unknown'])) {
                return false;
            }
            $having = array_keys($others, 'same', true);
            $having[] = (int)$myStorageNodeID;
            // The first by name: the list is in that order.
            return (int)$myStorageNodeID === key(array_intersect_key($ownMasters, array_flip($having))) ? true : null;
        };
        // The targets that keep what they have, for one log line.
        $held = [];
        $holdTarget = function ($node) use (&$held, $recordState, $objType, $keepWait) {
            if ('Image' === $objType) {
                // No copy comes, so the target does not wait for one.
                $keepWait((int)$node->id, null);
            }
            $held[] = addcslashes((string)$node->name, "\0..\37\177");
            $recordState(
                $node->id,
                'refused',
                _('A storage group has more than one master node, and FOG does not know which copy is current. Nothing is replaced. Keep only the master node that has the current copy.')
            );
        };
        // The other masters first: what they hold decides about the rest.
        if ($isShared && !$master) {
            $first = array_filter(
                $StorageNodes,
                static function ($target) use ($ownMasters) {
                    return isset($ownMasters[(int)$target->id]);
                }
            );
            $StorageNodes = $first + $StorageNodes;
        }
        // #2366: lftp runs as the storage account through setpriv. Refuse
        // the whole transfer here, before the compare loop deletes any
        // node file. Refusing later would delete a mismatched file every
        // cycle and never send its replacement. Never fall back to root.
        $runAs = self::_runAsAccount();
        $setpriv = self::_setprivPath();
        $refusal = self::runAsRefusal($runAs, $setpriv, $objType, $shownName);
        if ('' !== $refusal) {
            self::outall(' * ' . $refusal);
            $recordTargets('refused', $refusal);
            return;
        }
        // How a command starts that runs as the storage account.
        $asAccount = [
            $setpriv,
            '--reuid=' . $runAs['uid'],
            '--regid=' . $runAs['gid'],
            '--init-groups',
            '--'
        ];
        // The key of the once-only "no trusted source" row (#2429, ADR 0021):
        // an image on this node. Built for every item; only the Image
        // guards below use it.
        $noSourceKey = 'nosource|' . (int)$Obj->get('id') . '|'
            . (int)$myStorageNodeID . '|';
        // #2429: a copy FOGImageVerify recorded as Failed is not the truth.
        // Without this guard the cached hash of the corrupt master makes
        // every good replica file a mismatch: it is deleted and the corrupt
        // file is uploaded, and a file the master lacks is deleted on every
        // replica. Skip the image for this cycle, before any delete or
        // transfer. Only a failure at the current generation blocks, until a
        // check passes.
        if ($sourceFailed) {
            $showWaiting();
            self::outall(
                ' * ' . sprintf(
                    _('%s: the copy on this node failed verification; it is not replicated until it verifies'),
                    $shownName
                )
            );
            // Every cycle meets this until the copy verifies: one row for
            // the source, the generation and the reason.
            self::_auditImageOnce(
                $noSourceKey . (int)$Obj->get('generation') . '|failed',
                Audit::IMAGE_REPAIR_NOSOURCE,
                Audit::SOURCE_REPLICATOR,
                (int)$Obj->get('id'),
                (string)$Obj->get('name'),
                sprintf(
                    'Replication skipped: the copy on node %s failed verification',
                    self::_nodeLabel($myStorageNode->name, $myStorageNodeID)
                ),
                Audit::FAILED
            );
            return;
        }
        // #2429, IMAGEVERIFYREPAIR: with the setting on, this node is a
        // trusted source only while its own copy is Verified at the image's
        // current generation. Expired, Pending, Stale, never verified and
        // Unavailable all count as not verified, as in the deploy policy. A
        // copy that was never checked must not overwrite a replica that
        // may be the good one. A capture that is queued or running is writing
        // the folder, so it defers too. Off (the default) reads nothing here.
        $repairOn = self::_repairEnabled($objType);
        if ($repairOn) {
            if (!self::_sourceVerified($Obj, $myStorageNodeID)) {
                $showWaiting();
                self::outall(
                    ' * ' . sprintf(
                        _('%s: the copy on this node is not verified; it is not replicated until it verifies'),
                        $shownName
                    )
                    // Then no master records the files of a new capture (#4582).
                    . ($isShared ? '. ' . _('The storage group has more than one master node, so FOG does not check a new capture. Keep only the master node that has the current copy.') : '')
                );
                // As for a Failed source above: once, not every cycle. Not
                // until the source has stayed unverified for one verify pass
                // interval: a new capture waits for its own verify (the
                // handoff marks it; a large image hashes for minutes), which
                // is expected, so the log line above is enough. After that
                // the source is truly stuck (FOGImageVerify off or stopped on
                // this node, for example), and the row is written. The first
                // sighting is kept in the memo under the same prefix, so it
                // is forgotten when the source verifies. (Not the capture
                // time: images.imageLastDeploy is written by every deploy.)
                $unverifiedKey = $noSourceKey . (int)$Obj->get('generation')
                    . '|unverified';
                $sinceKey = $unverifiedKey . '|since';
                if (!isset(self::$auditOnce[$sinceKey])) {
                    self::$auditOnce[$sinceKey] = time();
                }
                if (time() - self::$auditOnce[$sinceKey]
                    >= self::_verifyPassSeconds()
                ) {
                    self::_auditImageOnce(
                        $unverifiedKey,
                        Audit::IMAGE_REPAIR_NOSOURCE,
                        Audit::SOURCE_REPLICATOR,
                        (int)$Obj->get('id'),
                        (string)$Obj->get('name'),
                        sprintf(
                            'Replication skipped: the copy on node %s is not verified',
                            self::_nodeLabel($myStorageNode->name, $myStorageNodeID)
                        ),
                        Audit::FAILED
                    );
                }
                return;
            }
            // The source is trusted again: a later skip is a new event.
            self::_auditForget($noSourceKey);
            if (ImageIntegrity::isBeingCaptured((int)$Obj->get('id'))) {
                $showWaiting();
                self::outall(
                    ' * ' . sprintf(
                        _('%s: a capture is queued or running; it is not replicated until the capture ends'),
                        $shownName
                    )
                );
                return;
            }
        } elseif ('Image' === $objType) {
            // Setting off: only the Failed guard above can skip an image,
            // and it did not.
            self::_auditForget($noSourceKey);
        }
        if (null !== $only) {
            $groupOrNodeCount = count($targets);
        }
        self::outall(
            ' * ' . _('Found') . ' ' . _($objType) . ' ' . _('to transfer to')
            . ' ' . $groupOrNodeCount . ' '
            . (
                $groupOrNodeCount == 1 ?
                _($itemType) :
                _($itemType) . 's'
            )
        );
        self::outall(
            ' | ' . _($objType)
            . ' ' . _('Name') . ': ' . $shownName
        );
        $pathField = 'ftppath';
        $fileField = 'path';
        if ($objType == 'Snapin') {
            $pathField = 'snapinpath';
            $fileField = 'file';
        }
        $sourcePlacement = null;
        if ('Image' === $objType) {
            try {
                $sourcePlacement = $this->imageReplicaPlacement($Obj, $myStorageNode, true);
            } catch (\RuntimeException $error) {
                $this->stopTransfers($itemType, $procKey);
                $showWaiting();
                self::outall(' | ' . addcslashes($error->getMessage(), "\0..\37\177"));
                return;
            }
        }
        $myDir = '/' . trim($sourcePlacement['path'] ?? $myStorageNode->{$pathField}, '/') . '/';
        $myFile = $Obj->get($fileField);
        $myAdd = "{$myDir}{$myFile}";
        // A sync item path is refused with a log line (#2336): one for the
        // item when the master refuses it, one per node when a target does,
        // naming the node that is skipped. The row can be edited in the
        // database directly, so every pass checks it again. A log line, not
        // UI: the reason is a whole sentence that names the path, as data.
        // A snapin uses the same closure, with its own whole-sentence line.
        // $nodeID is the target the refusal is about. A refusal with no node
        // and no $nodeID refuses the item for every target node; with a
        // $nodeID it is recorded for that node only (the late symlink check).
        $refuseSync = function ($reason, $node = null, $nodeID = null) use ($Obj, $shownName, $isSnapin, $recordState, $recordTargets) {
            // A reason can quote a path or a node field. Escape it too, so
            // no value can forge a log line. The escape skips `\`, so an
            // already escaped value stays as it is.
            $reason = addcslashes((string)$reason, "\0..\37\177");
            if (null !== $nodeID) {
                $recordState($nodeID, 'refused', $reason);
            } else {
                $recordTargets('refused', $reason);
            }
            if (null === $node) {
                $format = $isSnapin
                    ? _('Not syncing snapin %1$s (id %2$d): %3$s')
                    : _('Not syncing sync path %1$s (id %2$d): %3$s');
                self::outall(
                    ' * ' . sprintf(
                        $format,
                        $shownName,
                        $Obj->get('id'),
                        $reason
                    )
                );
                return;
            }
            $node = addcslashes((string)$node, "\0..\37\177");
            $format = $isSnapin
                ? _('Not syncing snapin %1$s (id %2$d) to %3$s: %4$s')
                : _('Not syncing sync path %1$s (id %2$d) to %3$s: %4$s');
            self::outall(
                ' * ' . sprintf(
                    $format,
                    $shownName,
                    $Obj->get('id'),
                    $node,
                    $reason
                )
            );
        };
        // The reason when rule D finds a symlink on the master, here and in
        // the late re-check before lftp starts.
        $symlinkReason = $isSnapin
            ? sprintf(
                _('The snapin file %s is a symlink, or a folder in its path is.'),
                $myFile
            )
            : sprintf(
                _('A folder in the path %s is a symlink.'),
                $myFile
            );
        // The master's real path of a sync item, once rule D has checked it.
        $realAdd = false;
        if ($isSyncItem || $isSnapin) {
            $reason = null;
            if ($isSnapin) {
                // Rule A: the file is one plain name. A row can be edited in
                // the database, so ../../tftpboot/ipxe.efi is checked here.
                $reason = SyncPathRules::snapinFileRefusal((string)$myFile);
            } else {
                // Rule A: the stored path is in its canonical form. This
                // refuses `..`, a leading `/`, a dot-folder and a key file
                // name.
                try {
                    if (SyncPathRules::normalize((string)$myFile) !== $myFile) {
                        $reason = sprintf(
                            _('The path %s is not in its canonical form.'),
                            $myFile
                        );
                    }
                } catch (\InvalidArgumentException $e) {
                    $reason = $e->getMessage();
                }
            }
            // Rule D: the master's real path is base/rel, so no component is
            // a symlink (the base itself may be one), the deny list holds on
            // the real path, and the item is a folder (a sync item) or a
            // regular file (a snapin). A path that is not there is left to
            // the "cannot be reached" check below.
            if (null === $reason && file_exists($myAdd)) {
                // realpath() answers from PHP's realpath cache, which another
                // process's rename or symlink does not clear. The daemon is
                // long-lived, so read the file system, not the cache.
                clearstatcache(true);
                $realDir = realpath($myDir);
                $realAdd = realpath($myAdd);
                if (false === $realDir || false === $realAdd
                    || $realAdd !== rtrim($realDir, '/') . '/' . $myFile
                ) {
                    $reason = $symlinkReason;
                } elseif ($isSnapin) {
                    $reason = SyncPathRules::snapinBaseRefusal($realDir);
                    if (null === $reason && !is_file($realAdd)) {
                        $reason = sprintf(
                            _('The snapin file %s is not a regular file.'),
                            $myFile
                        );
                    }
                } else {
                    $reason = SyncPathRules::fullPathRefusal($realDir, $myFile);
                    if (null === $reason && !is_dir($realAdd)) {
                        $reason = sprintf(
                            _('The path %s is not a folder.'),
                            $myFile
                        );
                    }
                }
            }
            if (null !== $reason) {
                $refuseSync($reason);
                return;
            }
        }
        // A group to group push of an image must not write into a group a
        // capture is pending into, and must come from the group that holds
        // the newest copy (#2961, ADR 0060). The pending set is read once
        // for the pass, and pushAllowed() asks again right before a file is
        // deleted or lftp starts: a capture or a flag change can land during
        // the compare, which takes minutes for a large image. Snapins and
        // sync items never ask. $pushBlocked answers true, and logs it, when
        // the push into $StorageNode must stop now.
        $guardPush = 'Image' === $objType && $master;
        $imageIDForPush = (int)$Obj->get('id');
        // With two masters a capture can land on a target of the own group too
        // (#4582).
        try {
            $pendingGroups = $guardPush || ($isShared && 'Image' === $objType)
                ? ImageSource::pendingCaptureGroupIDs($imageIDForPush)
                : [];
        } catch (\Throwable $e) {
            self::outall(
                ' | ' . sprintf(
                    _('%1$s: nothing is deleted or copied in this pass: could not check whether a capture is pending: %2$s'),
                    $shownName,
                    addcslashes($e->getMessage(), "\0..\37\177")
                )
            );
            return;
        }
        // A non-primary group that holds the newest copy is a temporary
        // sender: it pushes to the primary group's master only, and gives
        // the source back (handBack()) once that copy is confirmed equal.
        // $branchHubGroupID is the primary group in that case, else 0.
        // The generation is read before any compare, so a recapture during
        // the compare stops the hand-back.
        $branchHubGroupID = $guardPush
            ? ImageSource::branchHubGroupID(
                $imageIDForPush,
                (int)$myStorageGroupID
            )
            : 0;
        $generationAtCompare = (int)$Obj->get('generation');
        // The copy on the primary master is the copy on this node: the branch
        // gives the source back (#2961). One conditional UPDATE; a moved
        // generation or a pending capture keeps the branch as the source. A
        // storage node writes nothing (ADR 0062): the main server decides
        // (ImageSource::handBackVerified()). $hold: one of the two groups has
        // more than one master.
        $handBack = function (bool $hold) use (
            $branchHubGroupID,
            $imageIDForPush,
            $myStorageGroupID,
            $generationAtCompare,
            $shownName
        ): void {
            if ($branchHubGroupID > 0 && $hold) {
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: a storage group has more than one master node, so the primary group does not become the source again'),
                        $shownName
                    )
                );
            } elseif ($branchHubGroupID > 0
                && static::onStorageNodeInstall()
            ) {
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: the primary group becomes the source again when Image Verify has verified the copies on both group masters'),
                        $shownName
                    )
                );
            } elseif ($branchHubGroupID > 0
                && ImageSource::handBack(
                    $imageIDForPush,
                    (int)$myStorageGroupID,
                    $generationAtCompare
                )
            ) {
                self::outall(
                    ' * ' . sprintf(
                        _('%1$s: the primary group holds the newest copy again'),
                        $shownName
                    )
                );
            }
        };
        $sourceManifest = null;
        // A landing flag (2) that never confirmed stays the source and never
        // hands back, so the image is not copied to the other groups. Say so
        // once per cycle, on the master of the stuck group (#2961). This only
        // logs: the pass still sends to the primary master only.
        $stuckLanding = $guardPush
            ? ImageSource::stuckLanding($imageIDForPush)
            : null;
        if (null !== $stuckLanding
            && (int)$stuckLanding['group'] === (int)$myStorageGroupID
        ) {
            self::outall(
                ' | ' . sprintf(
                    _('%1$s: the capture into group %2$s never confirmed landing (since %3$s). %2$s stays the only sender and the image is not copied to the other groups. Check the image folder on %4$s, then use Confirm branch copy or Use primary copy on the image\'s Storage Groups tab.'),
                    $shownName,
                    addcslashes((string)$stuckLanding['name'], "\0..\37\177"),
                    $stuckLanding['since'],
                    addcslashes((string)$stuckLanding['node'], "\0..\37\177")
                )
            );
        }
        // With two masters a capture can land on the other one, which changes
        // no source: then the generation tells, in the own group too (#4582).
        $guardFill = 'Image' === $objType && $isShared;
        $pushBlocked = function ($StorageNode, $nodename, ?array $destination) use (
            $guardPush,
            $guardFill,
            $generationAtCompare,
            $myFile,
            $imageIDForPush,
            $myStorageGroupID,
            $shownName,
            $Obj,
            $myStorageNode,
            $sourcePlacement,
            $recordState
        ) {
            if (!$this->mayChangeTarget()) {
                $why = sprintf(
                    _('Another copy of this item runs, or FOG could not lock the item. Nothing is changed on %s now.'),
                    $nodename
                );
                self::outall(' | ' . $shownName . ': ' . $why);
                $recordState($StorageNode->id, 'pending', $why, ['blocked' => true]);
                return true;
            }
            if (null !== $sourcePlacement) {
                try {
                    $same = $sourcePlacement === $this->imageReplicaPlacement($Obj, $myStorageNode, true)
                        && $destination === $this->imageReplicaPlacement($Obj, $StorageNode, false);
                } catch (\RuntimeException $error) {
                    $same = false;
                }
                if (!$same) {
                    self::outall(' | ' . _('The image storage placement is no longer available'));
                    return true;
                }
            }
            try {
                if ((!$guardPush || ImageSource::pushAllowed($imageIDForPush, (int)$StorageNode->storagegroupID, (int)$myStorageGroupID))
                    && (!$guardFill || ImageSource::fillAllowed($imageIDForPush, $StorageNode, (string)$myFile, $generationAtCompare))
                ) {
                    return false;
                }
            } catch (\Throwable $e) {
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: not copying to %2$s now: could not check whether a capture is pending: %3$s'),
                        $shownName,
                        $nodename,
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
                return true;
            }
            self::outall(
                ' | ' . sprintf(
                    _('%1$s: the source or a pending capture changed; not copying to %2$s now'),
                    $shownName,
                    $nodename
                )
            );
            return true;
        };
        $myAddItem = false;
        // What the storage account cannot read below the item, asked once for
        // all targets, as name => true: null before the first, false when it is
        // not known.
        $accountUnreadable = null;
        // The files FTP cannot carry, logged once for all targets.
        $unsentLogged = [];
        // The regex that matches one name. lftp puts ./ before a name that
        // starts with ~, at the top of the item only. It runs in the C locale,
        // so each byte stands for itself. A newline ends an lftp command even
        // in quotes, so a newline and a carriage return are written as "no
        // other byte" (#3475).
        $nameRegex = function ($name) {
            return '^(\./)?' . str_replace(
                ["\n", "\r"],
                ["[^\x01-\x09\x0B-\xFF]", "[^\x01-\x0C\x0E-\xFF]"],
                preg_replace('/[.\[\](){}*+?|^$\\\\]/', '\\\\$0', $name)
            );
        };
        // Whether a set, as name => true, has a file or a folder it is in.
        // The name '' stands for the whole item.
        $within = function ($filename, array $names) {
            if ([] === $names || isset($names[''])) {
                return [] !== $names;
            }
            for ($at = strlen($filename); false !== $at; $at = strrpos($filename, '/')) {
                $filename = substr($filename, 0, $at);
                if (isset($names[$filename])) {
                    return true;
                }
            }
            return false;
        };
        // Not known is not "not there" (#3475): nothing is deleted and
        // nothing is sent.
        $notKnown = function ($nodeID, $nodename, $reason) use ($shownName, $recordState) {
            self::outall(
                ' | ' . sprintf(
                    _('%1$s: nothing is deleted or copied on %2$s in this pass: %3$s'),
                    $shownName,
                    $nodename,
                    $reason
                )
            );
            $recordState($nodeID, 'failed', $reason);
        };
        // A value of the lftp commands has a control character.
        $refuseValue = function ($nodeID, $nodename, $reason) use ($objType, $shownName, $recordState) {
            self::outall(
                ' * ' . sprintf(
                    _('Not syncing %1$s %2$s to %3$s: %4$s'),
                    $objType,
                    $shownName,
                    addcslashes($nodename, "\0..\37\177"),
                    $reason
                )
            );
            $recordState($nodeID, 'refused', $reason);
        };
        // The other images whose folder is in this image's folder (#3549).
        // Their files are not this image's, and nor is a copy that a capture
        // kept. They are not compared, not deleted and not sent. When the
        // read fails, it is not known whose the files are. The image then
        // waits for the next pass.
        $nested = [];
        if ('Image' === $objType) {
            // With no folder name in its path, the folder of the image is the
            // image store. Every other image would be a part of it. A path
            // with .. can lead there too; only an old row can have one.
            if ('' === StorageNode::plainPath((string)$myFile)
                || in_array('..', explode('/', StorageNode::plainPath((string)$myFile)), true)
            ) {
                self::outall(
                    ' * ' . sprintf(
                        _('%s: not replicated: its image path names no folder of its own in the image store. Nothing is deleted or copied. Change the image path to a folder name.'),
                        $shownName
                    )
                );
                return;
            }
            try {
                $nested = array_column(
                    Image::foldersInside((string)$myFile, (int)$Obj->get('id')),
                    'below'
                );
            } catch (\Throwable $e) {
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: nothing is deleted or copied in this pass: could not check whether the folder of another image is inside its folder: %2$s'),
                        $shownName,
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
                return;
            }
        }
        if ([] !== $nested) {
            self::outall(
                ' | ' . sprintf(
                    _('%1$s: these folders inside its folder belong to other images, so they are left out: %2$s'),
                    $shownName,
                    addcslashes(implode(', ', $nested), "\0..\37\177")
                )
            );
        }
        // The same folders for the lftp excludes, as name => true, with each
        // spelling the source has: its disk can ignore letter case.
        $nestedNames = array_fill_keys($nested, true);
        // Whether an item in Recently Deleted needs the files that a copy to
        // this node would replace (#3834). The compare takes minutes, so this
        // is asked again before each delete, and before lftp starts for an
        // image.
        $binRefuses = function ($StorageNode, ?array $destination) use ($isSnapin, $myFile, $nested, $refuseSync, $imageRefused) {
            if (null !== $destination) {
                return $imageRefused($StorageNode, $destination, $nested);
            }
            if (!$isSnapin) {
                return false;
            }
            $reason = null;
            try {
                // Most files are in no entry: then the places are not read.
                $places = RecycleBin::itemNeedsPath('snapin', (string)$myFile, $this->binNeeds, true)
                    ? StoragePaths::snapinPlaces($StorageNode)
                    : [];
                foreach ($places as list($group, $ip, $folder)) {
                    if (null !== RecycleBin::itemNeedingAt('snapin', (string)$myFile, $group, $ip, $folder, $this->binNeeds, true)) {
                        $reason = _('A snapin in Recently Deleted still needs the file %s on this node. Delete it there for good, or give this snapin a file with another name. If you do not see it there, ask an administrator. The file is not replaced.');
                        break;
                    }
                }
            } catch (\Throwable $e) {
                self::logFault(sprintf('Check of Recently Deleted for the snapin file %s: %s', $myFile, $e->getMessage()));
                $reason = RecycleBin::OLD_VIEWS === $e->getCode()
                    ? _('This storage node cannot check whether a snapin in Recently Deleted needs the file %s on this node: its view of the database is from an older version of FOG. Update the main FOG server first. If it is up to date, run its installer again. The file is not replaced.')
                    : _('FOG could not check whether a snapin in Recently Deleted needs the file %s on this node. The FOG error log has the cause. The file is not replaced.');
            }
            if (null !== $reason) {
                $refuseSync(sprintf($reason, $myFile), $StorageNode->name, (int)$StorageNode->id);
            }
            return null !== $reason;
        };
        foreach ($StorageNodes as $i => &$StorageNode) {
            if ($StorageNode->id == $myStorageNodeID) {
                continue;
            }
            // Here, not in the list: $i is the key of a running transfer.
            if ($notChosen($StorageNode->id)) {
                continue;
            }
            $isOwnMaster = !$master && isset($copies[(int)$StorageNode->id]);
            if ($isOwnMaster) {
                $copies[(int)$StorageNode->id] = 'unknown';
            }
            // The node pulls this image over HTTPS (ADR 0046, step 2). No
            // FTP push, and no fallback to one: a failed pull shows on the
            // node's own verification row. A push that began before the node
            // could pull stops here: it writes into the folder that the pull
            // puts its verified copy in.
            if (in_array((int)$StorageNode->id, $pullNodeIDs, true)) {
                $this->stopTransfers($itemType, $procKey, $i);
                self::outall(
                    ' * ' . sprintf(
                        _('Image %1$s: %2$s pulls over HTTPS, no FTP push'),
                        $shownName,
                        addcslashes((string)$StorageNode->name, "\0..\37\177")
                    )
                );
                continue;
            }
            // Take the FTP credential off the LIST row, before the re-fetch
            // below replaces the object. It is the row this loop actually
            // selected on, and reading it here means the credential does not
            // depend on what a second trip through the router hands back.
            //
            // It used to be load-bearing rather than tidy: getItem() went
            // through getter(), which stripped storagenode pass and key at
            // the source, so the re-fetched object had no password on it and
            // every replication login was refused -- reported as a stale
            // password for the node when the stored one was correct all
            // along. That asymmetry is gone; getItem() and getList() now both
            // hand internal callers the whole object and the API emitter is
            // the only thing that removes secrets.
            $nodeUser = $StorageNode->user;
            $nodePass = $StorageNode->pass;
            // A storage node reads no password from the database (#2998, ADR
            // 0063): the main server hands it the login of its push targets
            // only. An old main server answers nothing, and the row is read.
            if (static::onStorageNodeInstall()) {
                $cached = NodeCredsCache::target((int)$StorageNode->id);
                if (null !== $cached) {
                    $nodeUser = $cached['user'];
                    $nodePass = $cached['pass'];
                }
            }
            // A second fetch, because `online` is computed by getter() and is
            // not carried on a list row. A node that is gone is skipped
            // (#907). One that does not load is a failed target, and the
            // other targets go on (#4571).
            $listed = $StorageNode;
            $StorageNode = self::storageNodeItem($listed->id, $why);
            if (!$StorageNode) {
                if (null === $why
                    || ($master && $listed->storagegroupID == $myStorageGroupID)
                ) {
                    continue;
                }
                self::outall(' | ' . $why);
                $recordState($listed->id, 'failed', $why);
                // As for a node that is offline, below.
                $this->_transferRunning($itemType, $procKey, $i);
                self::_forgetFailedCopy($objType, $Obj, $listed->id);
                continue;
            }
            if ($master && $StorageNode->storagegroupID == $myStorageGroupID) {
                continue;
            }
            // The branch sender copies to the primary group's master only
            // (#2961). The other groups get the image from the primary
            // group after the hand-back, so the branch uplink carries one
            // copy.
            if ($branchHubGroupID > 0
                && (int)$StorageNode->storagegroupID !== $branchHubGroupID
            ) {
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: the newest copy goes to the primary group first; not copying to %2$s'),
                        $shownName,
                        addcslashes((string)$StorageNode->name, "\0..\37\177")
                    )
                );
                continue;
            }
            if (!$StorageNode->online) {
                self::outall(
                    ' | ' . $StorageNode->name . ' '
                    . _('server does not appear to be online')
                );
                $recordState(
                    $StorageNode->id,
                    'offline',
                    _('server does not appear to be online')
                );
                // The copy can end after the last housekeeping, so its end is
                // noted here first.
                $this->_transferRunning($itemType, $procKey, $i);
                self::_forgetFailedCopy($objType, $Obj, $StorageNode->id);
                continue;
            }
            // A capture of this image is pending into the target's group:
            // its files are about to be the newest copy, so nothing copies
            // into that group now, and a transfer already running into it
            // stops (#2961). This runs before the running-transfer skip
            // below, which would otherwise leave the old copy writing.
            if (in_array((int)$StorageNode->storagegroupID, $pendingGroups, true)) {
                $this->stopTransfers($itemType, $procKey, $i);
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: a capture into storage group %2$s is pending; not copying to %3$s'),
                        $shownName,
                        (int)$StorageNode->storagegroupID,
                        addcslashes((string)$StorageNode->name, "\0..\37\177")
                    )
                );
                continue;
            }
            $destination = null;
            $placementKey = null;
            if (null !== $sourcePlacement) {
                try {
                    $destination = $this->imageReplicaPlacement($Obj, $StorageNode, false);
                } catch (\RuntimeException $error) {
                    $this->stopTransfers($itemType, $procKey, $i);
                    $refuseValue((int)$StorageNode->id, $StorageNode->name, addcslashes($error->getMessage(), "\0..\37\177"));
                    continue;
                }
                $placementKey = [$StorageNode->id, $StorageNode->ip, $sourcePlacement, $destination];
                // Before the running-transfer skip, as for a pending capture:
                // a transfer that began before the delete still writes there.
                if ($binRefuses($StorageNode, $destination)) {
                    $this->stopTransfers($itemType, $procKey, $i);
                    continue;
                }
                $showRefused((int)$StorageNode->id, null);
            }
            // Skip an item whose transfer is still going. Without this the
            // checks below see the half-copied remote file, delete it for a
            // size mismatch, and killTasking() restarts lftp from nothing.
            $running = $this->_transferRunning($itemType, $procKey, $i);
            if (null !== $running && null !== $placementKey
                && ($this->replicaPlacements[$itemType][$procKey][$i] ?? $placementKey) !== $placementKey
            ) {
                $this->stopTransfers($itemType, $procKey, $i);
                $running = null;
            }
            if (null !== $running) {
                self::outall(
                    ' | ' . _('Replication already running with PID')
                    . ': ' . $running
                );
                $recordState($StorageNode->id, 'running');
                if ($isOwnMaster) {
                    $copies[(int)$StorageNode->id] = 'lacks';
                }
                continue;
            }
            // Two masters (#4582): this target gets the item only when it has
            // none. A copy that stopped does not go on: its part can be the
            // folder of a capture that just landed.
            $hold = $isShared || isset($mastersOf[(int)$StorageNode->storagegroupID]);
            $mayFill = true;
            if ($hold) {
                $may = $maySend($StorageNode->id);
                $mayFill = true === $may;
                if (!$mayFill && !$isOwnMaster) {
                    if (false === $may) {
                        $holdTarget($StorageNode);
                    }
                    continue;
                }
            }
            // #2429, IMAGEVERIFYREPAIR: a target that a client images from
            // right now keeps its files, and only that target is skipped. A
            // target that already failed its repair three times at this
            // generation is left as it is: another delete and recopy would
            // only repeat the failure. An administrator fixes the copy and
            // clicks Verify Image, and a Verified result clears the count.
            // An interrupted copy is no failed repair (#4439). So a third
            // attempt that was interrupted goes on: the files are compared,
            // and a copy that is in sync is left alone.
            if ($repairOn) {
                if (ImageIntegrity::isBeingDeployedTo(
                    (int)$Obj->get('id'),
                    (int)$StorageNode->id
                )) {
                    self::outall(
                        ' | ' . sprintf(
                            _('%s: a deploy is running; replication waits'),
                            $StorageNode->name
                        )
                    );
                    continue;
                }
                $capKey = 'repairfailed|' . (int)$Obj->get('id') . '|'
                    . (int)$StorageNode->id . '|';
                if (self::_repairCapReached($Obj, $StorageNode->id)) {
                    self::outall(
                        ' | ' . sprintf(
                            _('%1$s: repair stopped after %2$d attempts'),
                            $StorageNode->name,
                            ImageVerificationManager::REPAIR_MAX_ATTEMPTS
                        )
                    );
                    // The cap stays reached on every cycle after this one,
                    // so the row is written once for the target at this
                    // generation (the memo is the process's; a restart
                    // writes one more, see $auditOnce). Only once the last
                    // attempt has a Failed result at this generation: until
                    // then it may still verify (a slow transfer, or a large
                    // image still hashing), and "failed" then "succeeded"
                    // would both be in the log. The memo is set only when
                    // the row is written, so a later cycle writes it.
                    $capRow = (new ImageVerificationManager())->currentRow(
                        (int)$Obj->get('id'),
                        (int)$StorageNode->id
                    );
                    if (null !== $capRow
                        && ImageIntegrity::FAILED === $capRow['state']
                        && (int)$Obj->get('generation') === $capRow['generation']
                    ) {
                        self::_auditImageOnce(
                            $capKey . (int)$Obj->get('generation'),
                            Audit::IMAGE_REPAIR_FAILED,
                            Audit::SOURCE_REPLICATOR,
                            (int)$Obj->get('id'),
                            (string)$Obj->get('name'),
                            sprintf(
                                'Repair stopped on node %s after %d attempts',
                                self::_nodeLabel($StorageNode->name, $StorageNode->id),
                                ImageVerificationManager::REPAIR_MAX_ATTEMPTS
                            ),
                            Audit::FAILED
                        );
                    }
                    continue;
                }
                // Below the cap again (a Verified result cleared the count):
                // a later failure at the cap is a new event.
                self::_auditForget($capKey);
            }
            // A copy that Image Verify confirmed at the current generation is
            // not replaced from a copy that it has not confirmed: a member
            // that became the master, or a group that became the primary, can
            // hold the old files. The wait ends when Image Verify has checked
            // this node's copy: Verified sends it, and Failed stops it in
            // _sourceFailed(). Until then the target has the right files. A
            // new capture has a new generation, at which no target is
            // Verified, so it is sent at once.
            if ('Image' === $objType
                && (int)$Obj->get('generation') > 0
                && self::copyConfirmed((int)$Obj->get('id'), (int)$StorageNode->id, (int)$Obj->get('generation'), true)
                && !self::copyConfirmed((int)$Obj->get('id'), (int)$myStorageNodeID, (int)$Obj->get('generation'))
            ) {
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: the copy on %2$s is verified and the copy on %3$s is not; nothing is sent to %2$s until Image Verify has checked the copy on %3$s'),
                        $shownName,
                        addcslashes((string)$StorageNode->name, "\0..\37\177"),
                        addcslashes((string)$myStorageNode->name, "\0..\37\177")
                    )
                );
                // The target has the newest copy, so it does not wait for one.
                $keepWait((int)$StorageNode->id, null);
                continue;
            }
            // A sync item or snapin that was not there for rule D is not
            // there now.
            if (!file_exists($myAdd) || !is_readable($myAdd)
                || (($isSyncItem || $isSnapin) && false === $realAdd)
            ) {
                self::outall(
                    ' * ' . _('Not syncing') . ' ' . $objType
                    . ' ' . _('between') . ' ' . _($itemType) . 's'
                );
                self::outall(
                    ' | ' . _($objType)
                    . ' ' . _('Name') . ': ' . $shownName
                );
                self::outall(
                    ' | ' . _('File or path cannot be reached')
                );
                $recordState(
                    $StorageNode->id,
                    'failed',
                    _('File or path cannot be reached')
                );
                continue;
            }
            // The file was a regular file for rule D. If it is not now, there
            // is nothing to copy as a snapin.
            if ($isSnapin && !is_file($realAdd)) {
                $refuseSync(
                    sprintf(
                        _('The snapin file %s is not a regular file.'),
                        $myFile
                    ),
                    $StorageNode->name,
                    $StorageNode->id
                );
                continue;
            }
            // Rule C on this node's path text, before any connection. A sync
            // item: fullPathRefusal() refuses a `..` in ftppath, and resolves
            // `.` and `//` in the text. A snapin: snapinBaseRefusal() on the
            // snapinpath.
            if ($isSyncItem || $isSnapin) {
                $reason = $isSnapin
                    ? SyncPathRules::snapinBaseRefusal(
                        (string)$StorageNode->{$pathField}
                    )
                    : SyncPathRules::fullPathRefusal(
                        (string)$StorageNode->{$pathField},
                        (string)$myFile
                    );
                if (null !== $reason) {
                    $refuseSync($reason, $StorageNode->name, $StorageNode->id);
                    continue;
                }
            }
            // Another snapin can name this file on this node and get it from
            // another group (#2926). The copy would replace its file, so the
            // push is refused, before any connection. A failed check refuses
            // too.
            if ($isSnapin) {
                try {
                    $owner = Snapin::replicaOwner(
                        (string)$myFile,
                        (int)$Obj->get('id'),
                        (string)$Obj->get('hash'),
                        (int)$myStorageGroupID,
                        (bool)$master,
                        (int)$StorageNode->storagegroupID,
                        (string)$StorageNode->ip,
                        trim((string)$StorageNode->snapinpath, '/')
                    );
                } catch (\Throwable $e) {
                    $refuseSync(
                        sprintf(
                            _('Could not check whether another snapin names the file %1$s on this node: %2$s. The file is not replaced.'),
                            $myFile,
                            $e->getMessage()
                        ),
                        $StorageNode->name,
                        $StorageNode->id
                    );
                    continue;
                }
                if (null !== $owner) {
                    $refuseSync(
                        sprintf(
                            _('Snapin %1$s (id %2$d) names the file %3$s on this node and gets it from another storage group. The file is not replaced.'),
                            $owner['name'],
                            $owner['id'],
                            $myFile
                        ),
                        $StorageNode->name,
                        $StorageNode->id
                    );
                    continue;
                }
            }
            $username = self::$FOGFTP->username = $nodeUser;
            $password = self::$FOGFTP->password = $nodePass;
            $ip = self::$FOGFTP->host = $StorageNode->ip;
            $sizeurl = sprintf(
                '%s://%s/fog/status/getsize.php',
                'http',
                // Bracket an IPv6 literal: URL host part. $ip stays bare
                // because it is also the FTP host.
                self::urlHost($ip)
            );
            $hashurl = sprintf(
                '%s://%s/fog/status/gethash.php',
                'http',
                self::urlHost($ip)
            );
            $nodename = $StorageNode->name;
            // This target node's own ftp port (0 = FOG_FTP_PORT, then 21).
            // $StorageNode is a router row, not a StorageNode, so the static
            // resolver is used. The lftp call below dials the same port.
            $ftpPort = StorageNode::resolveFtpPort($StorageNode->ftpport ?? 0);
            $connected = self::$FOGFTP->connect('', $ftpPort);
            // The cached login of a storage node can be older than the
            // target's (#3481): read it again, once, and try once more.
            if (!$connected && static::onStorageNodeInstall()
                && self::$FOGFTP->lastFailure() === 'login'
            ) {
                $renewed = NodeCredsCache::renew((int)$StorageNode->id, time());
                if (null !== $renewed) {
                    $username = self::$FOGFTP->username = $renewed['user'];
                    $password = self::$FOGFTP->password = $renewed['pass'];
                    $connected = self::$FOGFTP->connect('', $ftpPort);
                }
            }
            if (!$connected) {
                // A refused login used to be reported as "Cannot connect",
                // which points at the network when the cause is nearly always
                // a stale password for this node. Each master keeps its own
                // copy of every peer's credential and nothing syncs them, so
                // say which of the two actually failed.
                if (self::$FOGFTP->lastFailure() === 'login') {
                    self::outall(
                        ' * ' . sprintf(
                            _('FTP login rejected by %1$s for user %2$s'),
                            $nodename,
                            $username
                        )
                    );
                    self::outall(
                        ' | ' . _('Check the password stored for this node')
                    );
                    $recordState(
                        $StorageNode->id,
                        'failed',
                        // The stored message omits the FTP user name: the
                        // Overview shows it to anyone with syncpath.view.
                        sprintf(_('FTP login rejected by %s'), $nodename)
                    );
                } else {
                    self::outall(
                        ' * ' . sprintf(_('Cannot connect to %s'), $nodename)
                    );
                    $recordState(
                        $StorageNode->id,
                        'failed',
                        sprintf(_('Cannot connect to %s'), $nodename)
                    );
                }
                self::_forgetFailedCopy($objType, $Obj, $StorageNode->id);
                continue;
            }
            // Rule C again, on the real path of this node's ftppath: the text
            // above cannot see an ftppath that is a symlink (to / say). A
            // link to a real store, /images -> /mnt/store/images, still
            // syncs. Then rule E below the real path: a symlink in any folder
            // of the path, or anywhere below it, skips the node, because lftp
            // writes through it. A folder that cannot be listed skips the node
            // too: what is in it is unknown.
            // The same two rules run for a snapin: the real path of its
            // snapinpath passes the base rule, and the file on the target is
            // no symlink. A regular file there is fine (the third argument
            // of hasSymlinkIn()).
            $syncTargetDir = '';
            if ($isSyncItem || $isSnapin) {
                $reason = null;
                $realBase = self::$FOGFTP->realDir(
                    '/' . trim($StorageNode->{$pathField}, '/')
                );
                if (false === $realBase) {
                    $reason = $isSnapin
                        ? sprintf(
                            _('The snapin path %s cannot be entered.'),
                            $StorageNode->{$pathField}
                        )
                        : sprintf(
                            _('The storage path %s cannot be entered.'),
                            $StorageNode->{$pathField}
                        );
                } else {
                    $reason = $isSnapin
                        ? SyncPathRules::snapinBaseRefusal($realBase)
                        : SyncPathRules::fullPathRefusal($realBase, $myFile);
                }
                if (null === $reason) {
                    try {
                        if (self::$FOGFTP->hasSymlinkIn(
                            $realBase,
                            $myFile,
                            $isSnapin
                        )) {
                            $reason = $isSnapin
                                ? sprintf(
                                    _('The snapin file %s on the target is a symlink.'),
                                    $myFile
                                )
                                : sprintf(
                                    _('A folder in the path %s, or something below it, is a symlink.'),
                                    $myFile
                                );
                        }
                    } catch (\RuntimeException $e) {
                        $reason = $e->getMessage();
                    }
                }
                if (null !== $reason) {
                    $refuseSync($reason, $nodename, $StorageNode->id);
                    continue;
                }
                $syncTargetDir = rtrim((string)$realBase, '/') . '/';
            }
            $removeDir = '/' . trim($destination['ftppath'] ?? $StorageNode->{$pathField}, '/') . '/';
            $effective = self::$FOGFTP->realDir($removeDir);
            if (SyncPathRules::isPoolAliasPath($removeDir) || SyncPathRules::isPoolAliasPath($effective ?: '')) {
                $refuseValue((int)$StorageNode->id, $nodename, _('The storage folder uses the reserved NFS pool alias path.'));
                continue;
            }
            if ($destination['managed'] ?? false) {
                // The alias is "/" for an FTP account whose root is the pool.
                $alias = rtrim($removeDir, '/') ?: '/';
                $reason = null;
                if (false !== $effective
                    && !in_array($effective, [$alias, rtrim($destination['path'], '/') ?: '/'], true)
                ) {
                    $reason = sprintf(
                        _('FOG expected the storage pool folder %1$s, but the server reported %2$s'),
                        addcslashes($alias, "\0..\37\177"),
                        addcslashes($effective, "\0..\37\177")
                    );
                } elseif (false === $effective || !self::$FOGFTP->exists($removeDir . '.mntcheck')) {
                    $reason = _('The assigned storage pool is unavailable');
                }
                if (null !== $reason) {
                    $refuseValue((int)$StorageNode->id, $nodename, $reason);
                    continue;
                }
            }
            $encpassword = urlencode($password);
            // A sync item or snapin is compared and copied to the real path
            // it was checked on, not the ftppath text.
            if ($isSyncItem || $isSnapin) {
                $removeDir = $syncTargetDir;
            }
            $removeFile = $myFile;
            $limitmain = self::byteconvert($myStorageNode->bandwidth);
            $limitsend = self::byteconvert($StorageNode->bandwidth);
            $limitset = "";
            if ($limitmain > 0) {
                $limitset = "set net:limit-total-rate 0:$limitmain;";
            }
            if ($limitsend > 0) {
                $limitset .= "set net:limit-total-rate 0:$limitsend;";
            }
            unset($limit);
            $limit = $limitset;
            unset($limitset, $remItem, $includeFile);
            // The port is in the URL too: file_exists() and the hash_file()
            // fallback open ftp:// streams that would otherwise dial 21.
            // urlHost() brackets an IPv6 node address. $ip stays bare,
            // because FOGFTP->host takes the plain address.
            $ftpstart = "ftp://{$username}:{$encpassword}@"
                . self::urlHost($ip) . ":{$ftpPort}";
            // Both lists are reset per NODE, not per item. Neither branch
            // below assigns unconditionally -- the remote one only fires
            // when the file is already there, and the local one writes
            // index 0 -- so without this they carry the previous node's
            // listing into the next node's comparison, and on the very
            // first replication of a file $remotefilescheck is never
            // assigned at all. natcasesort() then gets null, which under
            // PHP 8 stops the transfer dead before a single byte moves:
            // the daemon's last log line is the item name and nothing
            // says why. dev-branch resets $remotefilescheck here for the
            // same reason; the 2018 rework of this method (49c1c87a9)
            // dropped it on this line.
            $localfilescheck = [];
            $remotefilescheck = [];
            // Why a sync item deletes nothing on this target in this pass;
            // '' when the item's own option decides.
            $keepReason = '';
            // What an image holds that is no file and no folder, relative to
            // the image. The target can have real files there.
            $notFiles = [];
            // True when the folder on this node could not be read in full.
            $incomplete = false;
            // The files the source has and cannot read, relative to the item,
            // as name => true.
            $unreadable = [];
            // The files the transfer leaves out, in the same form.
            $unsent = [];
            $remItem = '';
            $includeFile = '';
            // True when the item is one file (a snapin): its hash key has no
            // file part below the item.
            $singleFile = false;
            // A sync item is always a folder (rule D above), so it never
            // takes the single-file branch.
            // A snapin lists and sends the real path that rule D checked,
            // not the joined text.
            $srcAdd = $isSnapin ? $realAdd : $myAdd;
            if (!$isSyncItem && is_file($srcAdd)) {
                $singleFile = true;
                $remItem = dirname("{$removeDir}{$removeFile}");
                // $path is the MASTER's folder: it strips the local names
                // and builds the local file name below. The target's folder
                // is $remItem. They differ when the nodes' snapin paths do,
                // and the old $path = $remItem then matched no local name
                // and read the target's file as the local one, so the file
                // was deleted and sent again on every pass.
                $path = dirname($srcAdd);
                $removeFile = basename($removeFile);
                $opts = '-R -i';
                $includeFile = basename($myFile);
                // lftp reads -i as an unanchored regex, so the bare name
                // would also send every file whose name contains it, and a
                // name such as `i+1` would not match itself. So the whole
                // name, with each regex metacharacter escaped.
                $includeFile = $nameRegex($includeFile) . '$';
                if (!$myAddItem) {
                    $myAddItem = dirname($srcAdd);
                }
                $localfilescheck[0] = $srcAdd;
                // vsftpd has no command that makes a symlink, so lftp sends
                // nothing for one. Rule D answers for a snapin.
                if (!$isSnapin && is_link($srcAdd)) {
                    $notKnown(
                        $StorageNode->id,
                        $nodename,
                        _('The image file on this node is a symlink, and a symlink is not copied.')
                    );
                    continue;
                }
                // The listing, not an ftp:// URL: PHP cuts a URL at a # or a ?.
                if (self::$FOGFTP->exists($remItem . '/' . $removeFile)) {
                    $remotefilescheck[0] = $remItem . '/' . $removeFile;
                } elseif (false === self::$FOGFTP->size($remItem . '/' . $removeFile)) {
                    $notKnown(
                        $StorageNode->id,
                        $nodename,
                        sprintf(
                            _('The folder %s cannot be listed.'),
                            addcslashes($remItem, "\0..\37\177")
                        )
                    );
                    continue;
                }
            } elseif (!$isSnapin && is_dir($myAdd)) {
                // A snapin is a regular file (rule D), so it never takes
                // this branch.
                $remItem = "{$removeDir}{$removeFile}";
                $path = realpath($myAdd);
                // A sync item lists and sends the real path that rule D
                // checked, not a path that resolves again. Residual: a folder
                // of that real path that is swapped for a symlink after the
                // check, and before lftp reads it, is still followed, and
                // lftp runs as the storage account (#2366), so it reads only
                // what that account can. Closing the swap needs an open by
                // folder handle, which lftp does not take.
                if ($isSyncItem) {
                    $path = $realAdd;
                }
                // A sync item lists hidden files and leaves out a symlink and
                // what the lftp options below exclude, so the compare and
                // the transfer agree. The listing of an image on the target
                // has no hidden name, so an image leaves them out here too.
                if ($isSyncItem) {
                    $localfilescheck = self::syncLocalFiles($path, '', $incomplete, false, $notFiles);
                    foreach ($notFiles as $index => $entry) {
                        $notFiles[$index] = substr($entry, strlen($path) + 1);
                    }
                } else {
                    // The target lists regular files only, so this list is
                    // the same (#3443). An image that could not be read in
                    // full is not in sync, so it is not handed back either.
                    // Nor has it a file of another image (#3549).
                    $shown = function ($entry) use ($path, $objType, $nested, &$nestedNames) {
                        $folder = 'Image' === $objType
                            ? Image::insideFolder((string)substr($entry, strlen($path) + 1), $nested)
                            : null;
                        if (null !== $folder) {
                            $nestedNames[$folder] = true;
                            return false;
                        }
                        return false === strpos(substr($entry, strlen($path)), '/.');
                    };
                    $localfilescheck = array_filter(
                        self::syncLocalFiles($path, '', $incomplete, true, $notFiles),
                        $shown
                    );
                    // vsftpd has no command that makes a symlink, so lftp
                    // never copies one: it is no missing file.
                    $notFiles = array_filter($notFiles, $shown);
                    foreach ($notFiles as $index => $entry) {
                        $notFiles[$index] = substr($entry, strlen($path) + 1);
                        self::outall(
                            ' | ' . sprintf(
                                _('%1$s: %2$s is a symlink or a special file, so it is not copied to %3$s'),
                                $shownName,
                                addcslashes($notFiles[$index], "\0..\37\177"),
                                $nodename
                            )
                        );
                    }
                }
                // An image folder with no file is no image: there is nothing
                // to send, and the delete below would take every file of the
                // target.
                if (!$isSyncItem && [] === $localfilescheck) {
                    self::outall(
                        ' | ' . sprintf(
                            _('%1$s: the folder on this node holds no file; the copy on %2$s stays as it is'),
                            $shownName,
                            $nodename
                        )
                    );
                    continue;
                }
                // The target shows the files of this node: there is nothing to
                // copy, and a compare could delete a file that is also the
                // source (#4248). Without the proof the pass goes on.
                if ('Image' === $objType && !$incomplete && StoreProof::isSame(
                    self::$FOGFTP,
                    (int)$myStorageNodeID,
                    (string)$sourcePlacement['ftppath'],
                    (string)$path,
                    (int)$StorageNode->id,
                    (string)$destination['ftppath'],
                    $remItem,
                    $asAccount,
                    static::_runAsEnv($runAs)
                )) {
                    if ($pushBlocked($StorageNode, $nodename, $destination)) {
                        continue;
                    }
                    $keepWait((int)$StorageNode->id, null);
                    if ($isOwnMaster) {
                        $copies[(int)$StorageNode->id] = 'same';
                    }
                    self::outall(
                        ' | ' . sprintf(
                            _('%1$s: %2$s uses the same image store as this node, so nothing is copied'),
                            $shownName,
                            addcslashes((string)$nodename, "\0..\37\177")
                        )
                    );
                    $recordState($StorageNode->id, 'insync');
                    $handBack($hold);
                    continue;
                }
                try {
                    $remotefilescheck = self::$FOGFTP->listrecursive(
                        $remItem,
                        $isSyncItem
                    );
                } catch (\RuntimeException $e) {
                    $notKnown(
                        $StorageNode->id,
                        $nodename,
                        addcslashes($e->getMessage(), "\0..\37\177")
                    );
                    continue;
                }
                // The files of another image on the target, and a kept copy,
                // are not this image's to compare or delete (#3549).
                if ('Image' === $objType) {
                    $remotefilescheck = array_filter(
                        $remotefilescheck,
                        function ($entry) use ($remItem, $nested) {
                            return null === Image::insideFolder((string)substr($entry, strlen($remItem) + 1), $nested);
                        }
                    );
                }
                // A sync folder with no file at all is what a missing mount
                // looks like, so it never empties a target, whatever the
                // item's delete option says. A Sync now must not call an
                // empty target done either.
                if ($isSyncItem
                    && [] === $localfilescheck
                    && (null !== $only || [] !== array_filter((array)$remotefilescheck))
                ) {
                    self::outall(
                        ' | ' . sprintf(
                            _('%1$s: the folder on this node holds no file; the files on %2$s stay as they are'),
                            $shownName,
                            $nodename
                        )
                    );
                    $recordState(
                        $StorageNode->id,
                        'pending',
                        _('The source folder holds no file')
                    );
                    continue;
                }
                // A list that can lack files proves no file gone.
                if ($incomplete && $deleteTargetOnlyFiles) {
                    $keepReason = sprintf(
                        _('%1$s: a part of the folder on this node could not be read; no file that exists only on %2$s is deleted in this pass'),
                        $shownName,
                        $nodename
                    );
                    self::outall(' | ' . $keepReason);
                }
                $opts = '-R';
                if (!$myAddItem) {
                    $myAddItem = $isSyncItem ? $realAdd : $myAdd;
                }
            }
            if ($isOwnMaster && [] === $remotefilescheck) {
                // Known from here on, also when the copy cannot start.
                $copies[(int)$StorageNode->id] = 'lacks';
            }
            if ([] === $remotefilescheck && !$mayFill) {
                // Another master can have it too: the next pass knows.
                continue;
            }
            // Files that are there are not replaced, and none is added.
            $isKept = $hold && [] !== $remotefilescheck;
            $isHeldBack = false;
            // Only the folder in front goes: a folder below the item can have
            // the same text in its path (#3475).
            $below = function ($file, $folder) {
                return 0 === strpos($file, "$folder/")
                    ? substr($file, strlen($folder) + 1)
                    : $file;
            };
            foreach ($localfilescheck as $lin => &$lfn) {
                $localfilescheck[$lin] = $below($lfn, $path);
                unset($lfn, $lin);
            }
            // FTP has one line for each name, and a telnet line at that: a
            // newline or a carriage return in a name splits the line, and the
            // byte 0xFF is doubled. So the target never lists such a name as
            // it is, and the file was missing, and sent, on every pass.
            foreach ($localfilescheck as $lin => $entry) {
                if (false === strpbrk($entry, "\r\n\xFF")) {
                    continue;
                }
                unset($localfilescheck[$lin]);
                $unsent[$entry] = true;
                // What the target lists for a copy that is there: the name,
                // or its first line. It stays.
                $notFiles[] = $entry;
                $notFiles[] = rtrim(explode("\n", $entry)[0], "\r");
                if (!isset($unsentLogged["n$entry"])) {
                    $unsentLogged["n$entry"] = true;
                    self::outall(
                        ' | ' . sprintf(
                            _('%1$s: FTP cannot carry the name %2$s, so the file is not copied'),
                            $shownName,
                            addcslashes($entry, "\0..\37\177\377")
                        )
                    );
                }
            }
            @natcasesort($localfilescheck);
            foreach ($remotefilescheck as $rin => &$rfn) {
                $remotefilescheck[$rin] = $below($rfn, $remItem);
                unset($rfn, $rin);
            }
            @natcasesort($remotefilescheck);
            $filescheck = $unique(self::fastmerge($localfilescheck, $remotefilescheck));
            $isNotFile = function ($filename) use ($notFiles) {
                foreach ($notFiles as $entry) {
                    if (0 === strpos("$filename/", "$entry/")) {
                        return true;
                    }
                }
                return false;
            };
            // lftp reads the files as the storage account, and this daemon is
            // root. Ask that account, once for the item. A folder in the
            // answer stands for all that is below it.
            if (null === $accountUnreadable && [] !== $localfilescheck) {
                $accountUnreadable = static::_unreadableByAccount(
                    $singleFile ? (string)realpath($srcAdd) : ($path ?? ''),
                    $runAs,
                    $setpriv
                );
                if (is_array($accountUnreadable)) {
                    $accountUnreadable = array_fill_keys($accountUnreadable, true);
                }
            }
            if (false === $accountUnreadable) {
                $notKnown(
                    $StorageNode->id,
                    $nodename,
                    _('it is not known which files the storage account can read on this node')
                );
                continue;
            }
            // Whether the source cannot read a file: its hash is empty, or
            // the storage account cannot read it. Such a file is skipped, and
            // its copy on the target stays (#3475).
            $skipUnreadable = function ($filename, $localhash) use (&$unreadable, $accountUnreadable, $within, $shownName, $nodename) {
                $byAccount = '' !== $localhash;
                if ($byAccount && !$within($filename, $accountUnreadable ?? [])) {
                    return false;
                }
                $unreadable[$filename] = true;
                self::outall(
                    ' | ' . sprintf(
                        $byAccount
                            ? _('%1$s: the storage account cannot read %2$s on this node, so it is skipped; a copy on %3$s stays as it is')
                            : _('%1$s: cannot read %2$s on this node, so it is skipped; a copy on %3$s stays as it is'),
                        $shownName,
                        addcslashes($filename, "\0..\37\177"),
                        $nodename
                    )
                );
                return true;
            };
            // Whether an --exclude of the transfer matches a file, or a folder
            // it is in. lftp would not send such a file, so its copy on the
            // target is never deleted, whatever the compare says.
            $lftpSkips = function ($filename) use (&$unreadable, &$unsent, $accountUnreadable, $within) {
                return $within($filename, $unreadable)
                    || $within($filename, $unsent)
                    || $within($filename, $accountUnreadable ?? [])
                    || 1 === preg_match('~' . SyncPath::EXCLUDED_REGEX . '~', $filename);
            };
            $keepUnsent = function ($filename) use (&$unsent, $lftpSkips, $shownName, $nodename) {
                if (!$lftpSkips($filename)) {
                    return false;
                }
                $unsent[$filename] = true;
                self::outall(
                    ' | ' . sprintf(
                        _('%1$s: the transfer leaves out %2$s; a copy on %3$s stays as it is'),
                        $shownName,
                        addcslashes($filename, "\0..\37\177"),
                        $nodename
                    )
                );
                return true;
            };
            $logname = self::_transferLogName(
                empty($this->transferLogPath) ?
                static::$log :
                $this->transferLogPath,
                $objType,
                $name,
                $nodename
            );
            // Every value lftp gets, before a file is deleted: a value with a
            // control character is refused, and lftp then sends nothing.
            try {
                array_map(
                    [self::class, '_lftpQuote'],
                    [$logname, $includeFile, $myAddItem, $remItem, "{$username},{$password}", $ip]
                );
            } catch (\InvalidArgumentException $e) {
                $refuseValue($StorageNode->id, $nodename, $e->getMessage());
                continue;
            }
            $testavail = -1;
            $testavail = array_filter(
                self::$FOGURLRequests->isAvailable($ip, 1, 80, 'tcp')
            );
            $avail = !($destination['managed'] ?? false);
            if (!$testavail) {
                $avail = false;
            }
            $testavail = array_shift($testavail);
            $allsynced = true;
            // Set once the target is marked as Pending in this cycle, so a
            // copy that deletes three files adds one attempt, not three
            // (IMAGEVERIFYREPAIR), and is marked once with the setting off.
            $repairMarkedThisCycle = false;
            // True when a file is missing on the target or differs, so lftp
            // must run. An unconfirmed file clears $allsynced but needs no
            // transfer: its size matches and lftp would skip it.
            $transfer = false;
            // Files that matched in size and in the compared part only.
            $unconfirmedCount = 0;
            // Those of them that gave no hash: only the size is compared.
            $unhashedCount = 0;
            // How many of these the partial compare covers in full.
            $unhashedSmall = 0;
            // Files whose size on the target is not known.
            $unsizedCount = 0;
            // Files that were only on the target, and are deleted now.
            $removedCount = 0;
            // A compare only ends at the first difference, before a file is
            // deleted or sent.
            $stopHere = function () use ($only, $StorageNode, $nodename, $recordState) {
                if (null === $only || !$only['checkOnly']) {
                    return false;
                }
                $recordState(
                    $StorageNode->id,
                    'differs',
                    sprintf(_('The files on %s differ from the source.'), $nodename)
                );
                return true;
            };
            // Whether the pool of an image on this target has no room for new
            // files (#4097). It is asked once for the target, when the first
            // file needs a copy: before a file is deleted, and before the
            // copy is marked as repairing. The next pass asks again.
            $askedSpace = false;
            $refusesSpace = function () use (
                &$askedSpace,
                $objType,
                $Obj,
                $StorageNode,
                $nodename,
                $shownName,
                $refuseValue,
                $recordState
            ) {
                if ($askedSpace || 'Image' !== $objType) {
                    return false;
                }
                $askedSpace = true;
                try {
                    $noSpace = $this->copySpaceRefusal($Obj, (int)$StorageNode->id);
                } catch (\RuntimeException $error) {
                    $refuseValue((int)$StorageNode->id, $nodename, addcslashes($error->getMessage(), "\0..\37\177"));
                    return true;
                }
                if (null === $noSpace) {
                    return false;
                }
                if ($noSpace['isNews']) {
                    self::outall(
                        ' | ' . sprintf(
                            _('%1$s: not copying to %2$s: %3$s'),
                            $shownName,
                            addcslashes((string)$nodename, "\0..\37\177"),
                            addcslashes($noSpace['log'], "\0..\37\177")
                        )
                    );
                }
                $recordState($StorageNode->id, 'pending', $noSpace['text']);
                return true;
            };
            // Confirm all managed target files before doing any deletions
            // (ADR 0063, D15). $managedComparisons has the files that are
            // decided. While one file is not confirmed, nothing is deleted or
            // sent, also when the size of another file differs: the copy would
            // hold the files of two versions (#4183).
            $managed = $destination['managed'] ?? false;
            $managedComparisons = [];
            // Why a file is not confirmed, as reason => its code.
            $managedWaits = [];
            if ($managed) {
                $sourceFolder = isset($path) ? realpath($path) : false;
                if (false === $sourceFolder) {
                    continue;
                }
                clearstatcache(true);
                $sourceManifest = $sourceManifest ?? $this->replicaSourceManifest($imageIDForPush, $generationAtCompare);
                $confirmed = [];
                $mayAsk = true;
                // A source file that is not the one its manifest names.
                $notInManifest = null;
                foreach (array_intersect($remotefilescheck, $localfilescheck) as $filename) {
                    $size = self::getFilesize($sourceFolder . '/' . $filename);
                    if (isset($sourceManifest[$filename]) && $sourceManifest[$filename]['size'] !== $size) {
                        $notInManifest = $filename;
                        break;
                    }
                    if (!$mayAsk) {
                        continue;
                    }
                    $remote = $this->replicaFileInfo(
                        $myStorageNode,
                        $StorageNode,
                        $imageIDForPush,
                        $singleFile ? ContentEndpoint::REPLICA_IMAGE_FILE : $filename
                    );
                    if (null !== $remote['size'] && $remote['size'] !== $size) {
                        $managedComparisons[$filename] = [
                            'local' => ['size' => $size, 'sha256' => null],
                            'remote' => ['size' => $remote['size'], 'sha256' => $remote['sha256']]
                        ];
                    } elseif (null !== $remote['sha256']) {
                        $confirmed[$filename] = ['size' => $remote['size'], 'sha256' => $remote['sha256']];
                    } else {
                        $managedWaits[$remote['why']] = $remote['code'];
                        $mayAsk = !$remote['all'];
                    }
                }
                // Read the source only when no answer is missing: it can take
                // hours, and FileHashCache keeps the hash.
                $hashed = [];
                foreach (null === $notInManifest && [] === $managedWaits ? $confirmed : [] as $filename => $remote) {
                    $filename = (string)$filename;
                    $local = $sourceManifest[$filename] ?? null;
                    if (null === $local || $local['sha256'] !== $remote['sha256']) {
                        // The manifest alone does not prove that the target is
                        // wrong: the source can have changed since.
                        $read = FileHashCache::hashFor(
                            $myStorageNodeID,
                            (string)realpath($sourceFolder . '/' . $filename),
                            false,
                            $singleFile ? null : FileHashCache::normalizePath($myAdd . '/' . $filename)
                        );
                        if (null === $read) {
                            $managedWaits[(string)ImageCopyWaitManager::reasonText('source')] = 'source';
                            continue;
                        }
                        if (null !== $local && $read['sha256'] !== $local['sha256']) {
                            $notInManifest = $filename;
                            break;
                        }
                        $local = ['size' => $read['size'], 'sha256' => $read['sha256']];
                    }
                    $hashed[$filename] = ['local' => $local, 'remote' => $remote];
                }
                if (null !== $notInManifest) {
                    $reason = sprintf(
                        _('%1$s on this node does not match the manifest of the image, so nothing is deleted or copied on %2$s in this pass'),
                        addcslashes($notInManifest, "\0..\37\177"),
                        $nodename
                    );
                    self::outall(' | ' . $shownName . ': ' . $reason);
                    $recordState($StorageNode->id, 'failed', $reason);
                    continue;
                }
                // lftp could not send a file that the storage account cannot
                // read, so the old one would stay beside the new files.
                $differs = false;
                foreach ($managedComparisons + $hashed as $filename => $pair) {
                    if ($pair['local'] === $pair['remote']) {
                        continue;
                    }
                    $differs = true;
                    if ($within((string)$filename, $accountUnreadable ?? [])) {
                        $managedWaits[sprintf(
                            _('the storage account cannot read %s on this node'),
                            addcslashes((string)$filename, "\0..\37\177")
                        )] = 'source';
                        break;
                    }
                    // A file with another size was not read above.
                    if ([] === $managedWaits && null === $pair['local']['sha256']
                        && '' === self::getHash($sourceFolder . '/' . $filename)
                    ) {
                        $managedWaits[(string)ImageCopyWaitManager::reasonText('source')] = 'source';
                        break;
                    }
                }
                // Before the copy: it can stop for another reason, such as no
                // space, and the answer about the files stays true.
                $keepWait(
                    (int)$StorageNode->id,
                    [] === $managedWaits ? null : reset($managedWaits),
                    $differs
                );
                if ([] !== $managedWaits) {
                    $reason = sprintf(
                        _('the copy on %1$s is not confirmed: %2$s'),
                        $nodename,
                        implode('; ', array_keys($managedWaits))
                    );
                    self::outall(' | ' . $shownName . ': ' . $reason);
                    $recordState($StorageNode->id, 'pending', $reason);
                    continue;
                }
                $managedComparisons += $hashed;
            } elseif ('Image' === $objType) {
                // Only a copy in an extra pool waits. The image left it.
                $keepWait((int)$StorageNode->id, null);
            }
            foreach ($filescheck as $j => &$filename) {
                $filesequal = false;
                // True when the hashes agree but only a part of the file was
                // compared. The file stays, and the log says so. Reset for
                // every file, so a size mismatch never reads the last file's.
                $unconfirmed = false;
                $lindex = array_search($filename, $localfilescheck, true);
                $rindex = array_search($filename, $remotefilescheck, true);
                $localfilename = sprintf('%s/%s', $path, $filename);
                $remotefilename = sprintf('%s/%s', $remItem, $filename);
                // The key of the target's hash row. FileHashCache owns the
                // text, so the target's own ImageVerify stores the row under
                // the same one.
                $remoteKey = $singleFile
                    ? FileHashCache::remoteKey($removeDir, $myFile)
                    : FileHashCache::remoteKey($removeDir, $myFile, $filename);
                if (!is_int($rindex)) {
                    $allsynced = false;
                    if ($skipUnreadable($filename, self::getHash($localfilename))
                        || $keepUnsent($filename)
                    ) {
                        continue;
                    }
                    if ($isKept) {
                        $isHeldBack = true;
                        break;
                    }
                    if ($refusesSpace()) {
                        continue 2;
                    }
                    $transfer = true;
                    self::outall(
                        '  # '
                        . $shownName
                        . ': '
                        . _('File does not exist')
                        . ' '
                        . $filename
                        . '(' . $nodename . ')'
                    );
                    if ($stopHere()) {
                        continue 2;
                    }
                    // The copy on the target is incomplete: Pending is the
                    // true state until the transfer is verified, so it is
                    // marked before the transfer starts (#2429, #4321). Once
                    // for the target in a cycle.
                    if ($repairOn) {
                        self::_markImageRepairing(
                            $Obj,
                            $StorageNode->id,
                            $repairMarkedThisCycle,
                            $StorageNode->name
                        );
                    } else {
                        self::_markImageDue(
                            $objType,
                            $Obj,
                            $StorageNode->id,
                            $repairMarkedThisCycle,
                            false
                        );
                    }
                    continue;
                } elseif (!is_int($lindex)) {
                    if (!$deleteTargetOnlyFiles || '' !== $keepReason
                        || $isNotFile($filename) || $lftpSkips($filename)
                    ) {
                        // A file that exists only on the target stays in
                        // place (#2322). A same-named file is still replaced
                        // by the source copy. There is nothing local to
                        // compare, so skip the rest. A file in the place of
                        // a symlink, or one the transfer leaves out, stays
                        // too: lftp could not send it again.
                        self::outall(
                            sprintf(
                                '  # %s: %s',
                                $shownName,
                                sprintf(
                                    _('File exists only on the target, keeping it: %s on %s'),
                                    $filename,
                                    $nodename
                                )
                            )
                        );
                        continue;
                    }
                    if ($isKept) {
                        $isHeldBack = true;
                        break;
                    }
                    if ($stopHere()) {
                        continue 2;
                    }
                    self::outall(
                        '  # '
                        . $shownName
                        . ': '
                        . _('File does not exist on master node, deleting')
                        . ' '
                        . $filename
                        . ' on '
                        . $nodename
                    );
                    // Mark before the delete (#2429, #4321): between the
                    // delete and a later mark the row would still say
                    // Verified while the file is gone.
                    // The source or a pending capture may have changed since
                    // the compare began (#2961): stop before the delete.
                    if ($pushBlocked($StorageNode, $nodename, $destination) || $binRefuses($StorageNode, $destination)) {
                        continue 2;
                    }
                    if ($repairOn) {
                        self::_markImageRepairing(
                            $Obj,
                            $StorageNode->id,
                            $repairMarkedThisCycle,
                            $StorageNode->name
                        );
                    } else {
                        self::_markImageDue(
                            $objType,
                            $Obj,
                            $StorageNode->id,
                            $repairMarkedThisCycle
                        );
                    }
                    self::$FOGFTP->delete($remotefilename);
                    // The cached hash described the file just deleted.
                    FileHashCache::forget($StorageNode->id, $remoteKey, strtolower($objType), (int)$Obj->get('id'));
                    // The target is not in sync this cycle (#2961): an extra
                    // file was there. There is nothing local to compare, so
                    // the compare below must not run on the missing file: it
                    // reads two missing sizes and two missing hashes as equal.
                    $allsynced = false;
                    $removedCount++;
                    continue;
                }
                $localsize = $managed ? $managedComparisons[$filename]['local']['size'] : self::getFilesize($localfilename);
                $remotesize = $managed ? $managedComparisons[$filename]['remote']['size'] : null;
                if ($avail) {
                    $rsize = self::$FOGURLRequests->process(
                        $sizeurl,
                        'POST',
                        ['file' => base64_encode($remotefilename)]
                    );
                    $rsize = trim((string)array_shift($rsize));
                    // getsize.php answers with the size as text. is_int()
                    // never matched a response body, so this answer was
                    // never used and every size came from the FTP listing.
                    if (ctype_digit($rsize)) {
                        $remotesize = (int)$rsize;
                    } else {
                        // we should re-try HTTPS because we don't know about the storage node setup
                        // and letting curl follow the redirect doesn't work for POST requests
                        $sizeurl = sprintf(
                            '%s://%s/fog/status/getsize.php',
                            'https',
                            self::urlHost($ip)
                        );
                        $rsize = self::$FOGURLRequests->process(
                            $sizeurl,
                            'POST',
                            ['file' => base64_encode($remotefilename)]
                        );
                        $rsize = trim((string)array_shift($rsize));
                        if (ctype_digit($rsize)) {
                            $remotesize = (int)$rsize;
                        }
                    }
                }
                if (is_null($remotesize)) {
                    $remotesize = self::$FOGFTP->size($remotefilename);
                }
                // The hash of this file, once the compare has read it.
                $localhash = null;
                $fresh = false;
                if ($managed) {
                    $local = $managedComparisons[$filename]['local'];
                    $remote = $managedComparisons[$filename]['remote'];
                    $localhash = $local['sha256'];
                    $filesequal = $local === $remote;
                    $errorMsg = '  # ' . $shownName . ': '
                        . ($localsize === $remotesize ? _('File hash mismatch') : _('File size mismatch'))
                        . ' - ' . $filename;
                } elseif (false === $remotesize) {
                    // The listing failed, so there is no size to compare.
                    $unconfirmed = true;
                    $unsizedCount++;
                } elseif ($localsize == $remotesize) {
                    // #2429: compare the whole file, not only its first and
                    // last 10 MiB. The master's own service-side cache gives
                    // the full sha256 of the local file. The target's row is
                    // FRESH when the size and the mtime it recorded are the
                    // target file's now: the target node's FOGImageVerify
                    // hashed that file, and the FTP mdtm is its mtime now.
                    // A fresh row decides the compare. Without one, the
                    // partial compare below is only a quick filter.
                    // The target's row is looked up first, and the local file
                    // is hashed in full only when the row can decide: a
                    // snapin has no row and never pays for a whole-file hash.
                    // A file of a sync item has one when the target's
                    // FOGImageVerify hashed the item: in its hourly pass, or
                    // within a minute or two for a Sync now (#2429, #3848).
                    // The key is normalized by lookup(), the same way the
                    // node's own service keys the row.
                    $localfull = null;
                    $remoterow = FileHashCache::lookup(
                        $StorageNode->id,
                        $remoteKey
                    );
                    if (null !== $remoterow
                        && $remoterow['size'] == $remotesize
                    ) {
                        $mdtm = self::$FOGFTP->mdtm($remotefilename);
                        if (is_int($mdtm)
                            && $mdtm > 0
                            && $remoterow['mtime'] == $mdtm
                        ) {
                            $realLocal = realpath($localfilename);
                            if (false !== $realLocal) {
                                // The master's row is keyed by the ftppath
                                // text of the file, as its own ImageVerify
                                // keys it, not by the real path: with a
                                // symlinked ftppath the two differ and the
                                // file would be hashed and stored twice.
                                // Only an item folder has that text; a single
                                // file keeps its real path.
                                $localkey = null;
                                if (!$isSyncItem && !$isSnapin && is_dir($myAdd)) {
                                    $localkey = FileHashCache::normalizePath(
                                        $myAdd . '/' . $filename
                                    );
                                }
                                $localfull = FileHashCache::hashFor(
                                    $myStorageNodeID,
                                    $realLocal,
                                    false,
                                    $localkey
                                );
                            }
                            $fresh = null !== $localfull;
                        }
                    }
                    // The partial hash covers the whole file below 10 MiB.
                    $partialIsFull = $localsize < 10485760;
                    $remotehash = null;
                    if ($fresh) {
                        $localhash = $localfull['sha256'];
                        $remotehash = $remoterow['sha256'];
                    } else {
                        $localhash = self::getHash($localfilename);
                    }
                    if (!$fresh && $avail) {
                        $rhash = self::$FOGURLRequests->process(
                            $hashurl,
                            'POST',
                            ['file' => base64_encode($remotefilename)]
                        );
                        $rhash = array_shift($rhash);
                        if (is_string($rhash) && strlen($rhash) == 64) {
                            $remotehash = $rhash;
                        } else {
                            // we should re-try HTTPS because we don't know about the storage node setup
                            // and letting curl follow the redirect doesn't work for POST requests
                            $hashurl = sprintf(
                                '%s://%s/fog/status/gethash.php',
                                'https',
                                self::urlHost($ip)
                            );
                            $rhash = self::$FOGURLRequests->process(
                                $hashurl,
                                'POST',
                                ['file' => base64_encode($remotefilename)]
                            );
                            $rhash = array_shift($rhash);
                            if (is_string($rhash) && strlen($rhash) == 64) {
                                $remotehash = $rhash;
                            }
                        }
                    }
                    if (is_null($remotehash)) {
                        if ($partialIsFull) {
                            // PHP cuts the name at a # or a ?, writes _ for a
                            // control character, and does not decode a name
                            // that is encoded, so such a name reads another
                            // file or none. A hash that cannot be read is not
                            // a mismatch (#3475). The @: the warning would
                            // print the URL with the login.
                            $remotehash = 0 === preg_match('/[\x00-\x1F\x7F#?]/', $remotefilename)
                                ? @hash_file('sha256', $ftpstart.$remotefilename)
                                : false;
                            $unconfirmed = false === $remotehash;
                        } else {
                            // No hash came back for a file larger than the
                            // partial compare covers. It used to count as
                            // equal. Nothing was compared, so it is logged
                            // as unconfirmed and left in place.
                            $unconfirmed = true;
                        }
                        $unhashedCount += $unconfirmed ? 1 : 0;
                        $unhashedSmall += $unconfirmed && $partialIsFull ? 1 : 0;
                    }
                    // Strict: a hash that is missing ('' or false) never equals
                    // another missing hash, and two numeric-looking strings
                    // are not compared as numbers (#2961).
                    if (is_string($localhash) && '' !== $localhash
                        && $localhash === $remotehash
                        && !$unconfirmed
                    ) {
                        // A whole-file hash decided it, or the partial hash
                        // covers the whole file. Otherwise only a part of the
                        // file matched.
                        if ($fresh || $partialIsFull) {
                            $filesequal = true;
                        } else {
                            $unconfirmed = true;
                        }
                    } elseif (!$unconfirmed) {
                        $errorMsg = '  # '
                            . $shownName
                            . ':'
                            . ' '
                            . _('File hash mismatch')
                            . ' - '
                            . $filename
                            . ': '
                            . $localhash
                            . ' != '
                            . $remotehash;
                    }
                } else {
                    $errorMsg = '  # '
                        . $shownName
                        . ':'
                        . ' '
                        . _('File size mismatch')
                        . ' - '
                        . $filename
                        . ': '
                        . $localsize
                        . ' != '
                        . $remotesize;
                }
                if (!$filesequal
                    && $skipUnreadable(
                        $filename,
                        null === $localhash || $fresh
                            ? self::getHash($localfilename)
                            : $localhash
                    )
                ) {
                    $allsynced = false;
                    continue;
                }
                if ($unconfirmed) {
                    // Do not claim the file is equal, and do not copy it
                    // again: the size matches and the compared part matches.
                    // The item is not "All files synced" either (R8); one
                    // summary line after the loop says how many.
                    $allsynced = false;
                    $unconfirmedCount++;
                    continue;
                }
                if ($filesequal) {
                    self::outall(
                        ' | ' . $shownName . ': ' . _('No need to sync')
                        . ' ' . $filename . ' ' . _('file to')
                        . ' ' . $nodename
                    );
                    continue;
                }
                // Before the line below: a pool with no room gets one line in
                // an hour. A file that is never sent needs no room.
                if (!$isKept && !$lftpSkips($filename) && $refusesSpace()) {
                    continue 2;
                }
                self::outall($errorMsg);
                $allsynced = false;
                if ($keepUnsent($filename)) {
                    continue;
                }
                if ($isKept) {
                    $isHeldBack = true;
                    break;
                }
                $transfer = true;
                if ($stopHere()) {
                    continue 2;
                }
                self::outall(
                    ' | ' . _('Deleting remote file') . ': '
                    . $filename
                );
                // An image on the target is due for a check now, not at the
                // next full pass. A snapin or a sync file has no
                // verification row: its hash row is only forgotten, and the
                // next full pass hashes a sync file again. That wait is
                // accepted. For a Sync now the target hashes it at its next
                // look (ImageVerify::_hashSyncNow(), #3848). The mark
                // comes before the delete (#2429, #4321): the row must
                // not say Verified while the file is gone.
                // The source or a pending capture may have changed since the
                // compare began (#2961): stop before the delete.
                if ($pushBlocked($StorageNode, $nodename, $destination) || $binRefuses($StorageNode, $destination)) {
                    continue 2;
                }
                if ($repairOn) {
                    self::_markImageRepairing(
                        $Obj,
                        $StorageNode->id,
                        $repairMarkedThisCycle,
                        $StorageNode->name
                    );
                } else {
                    self::_markImageDue(
                        $objType,
                        $Obj,
                        $StorageNode->id,
                        $repairMarkedThisCycle
                    );
                }
                self::$FOGFTP->delete($remotefilename);
                // The recopy brings a new file. A row of the old one would
                // keep describing it (a same size and mtime would pass the
                // freshness test), so the next compare would use a stale
                // hash and delete the new copy again.
                FileHashCache::forget($StorageNode->id, $remoteKey, strtolower($objType), (int)$Obj->get('id'));
                unset($filename);
            }
            if ($isHeldBack) {
                if ($isOwnMaster) {
                    $copies[(int)$StorageNode->id] = 'differs';
                }
                $holdTarget($StorageNode);
                continue;
            }
            $unconfirmedText = $keepReason;
            if ($incomplete || [] !== $unsent || (!$isSyncItem && [] !== $notFiles)) {
                // What could not be read is not compared, and what is behind
                // a symlink of an image is not on the target. A sync item
                // never copies a symlink, so one does not hold it back.
                $allsynced = false;
            }
            if ($incomplete && '' === $keepReason) {
                $unconfirmedText = _('A part of the folder on this node could not be read');
            }
            if ($unconfirmedCount > 0) {
                $unconfirmedText = sprintf(
                    ngettext(
                        '%1$d file not yet confirmed by a full hash on %2$s',
                        '%1$d files not yet confirmed by a full hash on %2$s',
                        $unconfirmedCount
                    ),
                    $unconfirmedCount,
                    $nodename
                );
                self::outall(
                    ' | ' . $shownName . ': ' . $unconfirmedText
                );
            }
            if ([] !== $unreadable) {
                $unconfirmedText = sprintf(
                    ngettext(
                        '%1$d file on this node could not be read, so it is not copied to %2$s',
                        '%1$d files on this node could not be read, so they are not copied to %2$s',
                        count($unreadable)
                    ),
                    count($unreadable),
                    $nodename
                );
            }
            if ([] !== $unsent) {
                $unconfirmedText = sprintf(
                    ngettext(
                        '%1$d file cannot be copied to %2$s',
                        '%1$d files cannot be copied to %2$s',
                        count($unsent)
                    ),
                    count($unsent),
                    $nodename
                );
            }
            if ($isOwnMaster) {
                $copies[(int)$StorageNode->id] = $transfer ? 'lacks' : 'same';
            }
            if (!$transfer) {
                // Nothing to copy. "All files synced" is true only when no
                // file was left unconfirmed.
                if ($managed && $allsynced && $pushBlocked($StorageNode, $nodename, $destination)) {
                    continue;
                }
                if ($allsynced) {
                    self::outall(
                        ' * ' . _('All files synced for this item')
                    );
                    $recordState($StorageNode->id, 'insync');
                    // Every file of the primary master's copy is confirmed
                    // equal by a whole-file hash, nothing is missing or
                    // extra, and no transfer runs or started.
                    $handBack($hold);
                } else {
                    // Only an unconfirmed file or a source that could not be
                    // read in full gets here with no transfer: a file could
                    // not be read, or the sizes match and the full hash, or
                    // the list, is not complete. A Sync now waits for a full
                    // hash, and it checks again after a delete. Nothing else
                    // here ends by itself.
                    $settled = !$incomplete && [] === $unsent && [] === $unreadable && 0 === $unsizedCount;
                    $recordState(
                        $StorageNode->id,
                        'pending',
                        $unconfirmedText,
                        [
                            'partial' => $settled ? $unconfirmedCount : 0,
                            'unread' => $unhashedCount,
                            'unreadSmall' => $unhashedSmall,
                            'removed' => $settled ? $removedCount : 0
                        ]
                    );
                }
                continue;
            }
            if (!$i) {
                self::outall(
                    ' * ' . _('Starting Sync Actions')
                );
            }
            $this->killTasking(
                $i,
                $itemType,
                $procKey
            );
            /**
             * GHSA-2hqx-5ffg-w4c3: this used to build one shell string and
             * hand it to proc_open(), which runs it through `/bin/sh -c`.
             * The storage node's ftpUser, ftpPass and ip went in raw --
             * `-u {$username},'{$password}' $ip` -- so a single quote in the
             * password, or anything at all in the username or ip, escaped
             * into the shell and executed as root, the uid this daemon runs
             * under. RBAC gates who may edit a storage node on this branch,
             * but that only raises the bar to reach the primitive; it does
             * not remove it.
             *
             * The argv is built as an ARRAY instead, so proc_open() execs
             * lftp directly and no shell ever parses these values. That
             * removes the class of bug rather than escaping this instance.
             *
             * The paths still need quoting, but for lftp's own script
             * parser -- see _lftpQuote(). The previous code called
             * escapeshellarg(), stripped the single quotes it had just added
             * and re-wrapped the result in double quotes, which threw the
             * escaping away and left `$`, backtick and backslash live again.
             * $logname keeps its bare form now, which also stops wlog()
             * creating transfer logs with literal double quotes in the name.
             */
            // The commands go to lftp on stdin (#2392). lftp ends a command
            // at a newline even inside double quotes, so a value with one
            // would run an injected lftp command (as root before #2366, as
            // the storage account now). _lftpQuote() therefore refuses a
            // control character. Any item kind can reach this (an image name
            // sits in $logname), so a refusal skips the node.
            try {
                $script = 'set xfer:log 1; set xfer:log-file '
                    . self::_lftpQuote($logname) . ';';
                // use-utf8 is off: in the C locale lftp writes each non-ASCII
                // byte of a name as ? to a UTF-8 server.
                $script .= "set ftp:list-options -a;set ftp:use-utf8 no;set net:max-retries ";
                $script .= "10;set net:timeout 30;$limit mirror -c --parallel=20 ";
                $script .= "$opts ";
                if (!empty($includeFile)) {
                    $script .= self::_lftpQuote($includeFile) . ' ';
                }
                // The --exclude is SyncPath::EXCLUDED_REGEX, which the
                // listings of a sync item skip too.
                $script .= "--ignore-time -vvv --exclude \".srvprivate\" ";
                $aliasRegex = str_replace('.', '[.]', \FOG\Util\ImageChunker::POOL_ALIAS_PREFIX);
                $script .= '--exclude ' . self::_lftpQuote('(^|/)' . $aliasRegex . '[^/]*(/|$)') . ' ';
                // A store can be in the folder of an image. A copy of its ID
                // would name another folder (#4177).
                $idFiles = str_replace('.', '[.]', \FOG\Util\StoreId::FILE . '|' . \FOG\Util\StoreId::COPY);
                if ('Image' === $objType) {
                    // The probe file of StoreProof, which is in an image only.
                    $idFiles .= '|' . \FOG\Util\StoreId::PROBE_PATTERN;
                }
                $script .= '--exclude ' . self::_lftpQuote('(^|/)(' . $idFiles . ')/?$') . ' ';
                // lftp removes a target file that is larger than the source
                // file before it opens the source (#3475). So it gets the
                // regex of each file the source cannot read, or FTP cannot
                // carry. The answer of the storage account has names the
                // compare does not list, such as a hidden file. The quoting
                // is that of _lftpQuote(), which refuses each control
                // character: $nameRegex leaves no newline here, and any other
                // one is plain text in lftp's quotes. lftp puts a slash after
                // the name of a folder. The folder of another image is left out
                // in the same way (#3549).
                foreach ($unreadable + $unsent + ($accountUnreadable ?? []) + $nestedNames as $entry => $true) {
                    $regex = '' === $entry ? '^' : $nameRegex((string)$entry) . '/?$';
                    $script .= '--exclude "' . addcslashes($regex, '"\\') . '" ';
                }
                // The copies that a capture kept, as Image::foreignPatterns()
                // has them. By pattern: a capture can make one after the
                // listing above.
                $kept = [];
                if ('Image' === $objType) {
                    $kept[] = '[^/]' . Image::keptPattern(true) . '/?$';
                }
                foreach ($nested as $folder) {
                    $kept[] = $nameRegex($folder) . Image::keptPattern() . '/?$';
                }
                foreach ($kept as $regex) {
                    $script .= '--exclude "' . addcslashes($regex, '"\\') . '" ';
                }
                // A sync item or a snapin never copies a symlink. The master's
                // ssl/CA holds links into /opt/fog/pki. A sync item also
                // leaves out a key file. The options are fixed text, never
                // built from item data.
                if ($isSyncItem || $isSnapin) {
                    $script .= '--no-symlinks ';
                }
                if ($isSyncItem) {
                    $script .= '--exclude-glob '
                        . self::_lftpQuote('*' . SyncPath::EXCLUDED_SUFFIX) . ' ';
                }
                $script .= self::_lftpQuote($myAddItem)
                    . ' '
                    . self::_lftpQuote($remItem)
                    . ';';
                $script .= 'exit';
                // #2392: the login goes to lftp on stdin, not on its argv.
                // Any local user can read /proc/<pid>/cmdline, so a
                // credential in argv shows to every account on the server
                // for the length of the transfer. A pipe is private to the
                // two processes. The environment is not an option, because
                // #2398 replaces it with a clean set. A file would put the
                // credential on disk. lftp splits -u at the FIRST comma, so
                // a comma in the password is safe; user and password are
                // quoted together as one word for lftp's parser.
                $stdin = 'open -u '
                    . self::_lftpQuote("{$username},{$password}")
                    . ' -p ' . (int)$ftpPort . ' '
                    . self::_lftpQuote($ip) . "\n"
                    . $script . "\n";
            } catch (\InvalidArgumentException $e) {
                $refuseValue($StorageNode->id, $nodename, $e->getMessage());
                continue;
            }
            // Rule D again, just before lftp starts. The compare loop above
            // can take a long time, and the storage account owns this tree on
            // the master, so a folder of the checked path could have been
            // swapped for a symlink since. lftp would follow it, as the
            // storage account (#2366). This narrows that window; it cannot
            // close it. The cache is cleared first: a swap by the storage
            // account does not clear it, and the cached answer would still
            // match. A snapin is also still a regular file.
            if ($isSyncItem || $isSnapin) {
                clearstatcache(true);
                if ($isSnapin
                    ? (realpath($myAdd) !== $realAdd || !is_file($realAdd))
                    : realpath($myAddItem) !== $myAddItem
                ) {
                    // No node in the log line, as before; the state is for
                    // this node only, because the loop goes on with the next.
                    $refuseSync($symlinkReason, null, $StorageNode->id);
                    continue;
                }
            }
            // The port was never passed here, so replication always dialed
            // port 21 while FOGFTP::connect() -- the other half of the same
            // replication pass -- honored the setting. A node with vsftpd
            // moved off 21 failed to replicate. $ftpPort is the target
            // node's own port (else FOG_FTP_PORT, else 21), resolved above
            // for the FOGFTP connect, so both halves dial the same port.
            // #2366: lftp runs as the storage account, not as root. That
            // account owns the image and snapin trees, so it can swap a
            // folder for a symlink after the checks above. A root lftp would
            // follow the link and upload any file on this server. As the
            // account, lftp cannot read what the account cannot read.
            // setpriv execs in place, so the tracked pid is still lftp's.
            // The account and setpriv are checked at the top of this method,
            // before any remote delete: there is no fallback to root.
            $cmd = array_merge($asAccount, ['lftp']);
            // The log shows the commands lftp reads from stdin, with the
            // password redacted. The text in $stdin is never logged.
            self::outall(
                " | CMD: $setpriv --reuid={$runAs['uid']} --regid={$runAs['gid']}"
                . " --init-groups -- lftp (commands on stdin:"
                . " open -u $username,[redacted] -p $ftpPort $ip;"
                . " $script)"
            );
            // The last look before lftp starts (#2961): the compare above can
            // take minutes, and a capture may be pending into the target's
            // group, or the source may have moved, since it began. A snapin
            // file that is not there replaces nothing, and the delete above
            // asked for one that is.
            if ($pushBlocked($StorageNode, $nodename, $destination)
                || (!$isSnapin && $binRefuses($StorageNode, $destination))
            ) {
                continue;
            }
            unset($includeFile, $remItem);
            // Not unset: the pass for the next node reads it.
            $myAddItem = false;
            $started = $this->startTasking(
                $cmd,
                $logname,
                $i,
                $itemType,
                $procKey,
                $runAs,
                $stdin
            );
            unset($stdin);
            if (false !== $started && null !== $placementKey) {
                $this->replicaPlacements[$itemType][$procKey][$i] = $placementKey;
            }
            if (false === $started) {
                // One line per cause of the refusal (see startTasking()).
                if (self::START_FAILED_LAUNCH === $this->startFailure) {
                    $why = _('Not syncing %1$s %2$s to %3$s: lftp could not be started.');
                } elseif (self::START_FAILED_STDIN === $this->startFailure) {
                    $why = _('Not syncing %1$s %2$s to %3$s: lftp did not accept its commands.');
                } else {
                    $why = _('Not syncing %1$s %2$s to %3$s: cannot give the transfer log to the storage account.');
                }
                self::outall(
                    ' * ' . sprintf(
                        $why,
                        $objType,
                        $shownName,
                        $nodename
                    )
                );
                $recordState(
                    $StorageNode->id,
                    'failed',
                    sprintf($why, $objType, $shownName, $nodename)
                );
                continue;
            }
            self::outall(
                ' * '
                . _('Started sync for')
                . ' '
                . $objType
                . ' '
                . $shownName
                . ' - '
                . print_r($this->procRef[$itemType][$procKey][$i], true)
            );
            // A snapin and a sync item have no verification row, so no repair
            // asks how their copy ended.
            if ('Image' === $objType) {
                self::$imageCopies[(int)$Obj->get('id') . '|' . (int)$StorageNode->id]
                    = [$itemType, $procKey, $i];
            }
            // lftp runs in the background and this pass does not wait for
            // it. cleanupProcList() records how the copy ended: a failed copy
            // becomes failed at once, and a finished copy stays copying. Only
            // the compare of the next pass says insync, or starts the copy
            // again.
            $recordState($StorageNode->id, 'copying', '', ['transfer' => [$itemType, $procKey, $i]]);
            if (null !== $stateKind) {
                self::$_syncCopies[$stateKind . '|' . $stateItemID . '|' . (int)$StorageNode->id]
                    = [$itemType, $procKey, $i];
            }
            unset($StorageNode);
        }
        // A pass for chosen nodes did not look at each master.
        if ($isShared && !$master && null === $only) {
            $this->_masterCopies[$procKey] = ['stamp' => $copyStamp, 'copies' => $copies];
        }
        if ([] !== $held) {
            self::outall(
                ' | ' . sprintf(
                    _('%1$s: not copied to %2$s. A storage group has more than one master node (%3$s), and FOG does not know which copy is current. Nothing is replaced. Keep only the master node that has the current copy.'),
                    $shownName,
                    implode(', ', $held),
                    implode(', ', array_merge(...array_values($mastersOf)))
                )
            );
        }
    }
    /**
     * Writes the live pin of this machine's web key to each master record it
     * serves (ADR 0046, step 2). See MasterPin. A failure is logged and never
     * ends the cycle.
     *
     * @param array $StorageNodes The master records checkIfNodeMaster() found.
     *
     * @return void
     */
    protected function pinOwnMasters(array $StorageNodes)
    {
        try {
            // MasterPin::defaultIo() logs through FOGService::outall().
            MasterPin::refresh($StorageNodes);
        } catch (\Throwable $e) {
            static::outall(
                ' * ' . sprintf(
                    _('Could not record the pin of this master: %s'),
                    addcslashes($e->getMessage(), "\0..\37\177")
                )
            );
        }
    }
    /**
     * The nodes of a group that pull an image over HTTPS (ADR 0046, step 2).
     * The group-to-node pass pushes nothing to them over FTP.
     *
     * @param int    $groupID The storage group.
     * @param object $Obj     The item of the pass.
     *
     * @return array node ids; empty for an item that is not an image
     */
    protected function pullingNodeIDs($groupID, $Obj)
    {
        if ('Image' !== self::shortName($Obj)) {
            return [];
        }
        $ids = [];
        foreach ((array)Route::getIds(
            'storagenode',
            [
                'storagegroupID' => $groupID,
                'isEnabled' => 1,
                'pullHttps' => 1
            ]
        ) as $id) {
            if ((new StorageNode($id))->pullsImageOverHttps($Obj)) {
                $ids[] = (int)$id;
            }
        }
        return $ids;
    }
    /**
     * The image pull pass of this machine (ADR 0046, step 2): every record
     * here that is not a master and has pullHttps = 1 pulls its group's
     * eligible images over HTTPS. It obeys SYNCREPLICATORIMAGESENABLED like
     * the image push; a missing row is on. The writer runs as the storage
     * account through setpriv, as the lftp push does (#2366). The same pass
     * then pulls the linked images of the remote FOG servers (ADR 0055),
     * inside one PULL_PASS_SECONDS budget, even when no node here pulls.
     *
     * @return void
     */
    protected function imagePullPass()
    {
        $kindOn = self::getSetting('SYNCREPLICATORIMAGESENABLED');
        if (null !== $kindOn && (int)$kindOn < 1) {
            return;
        }
        try {
            // No node here pulls does not end the pass: the remote pass
            // (ADR 0055) runs on its own, and the sweep of each storage root
            // runs once after both.
            $nodes = ImagePull::localPullNodes();
            static::imagePull(
                function ($line) {
                    static::outall($line);
                }
            )->run($nodes);
        } catch (\Throwable $e) {
            // A failed pull pass must not end the daemon child.
            static::outall(
                ' * ' . sprintf(
                    _('The image pull pass stopped: %s'),
                    addcslashes($e->getMessage(), "\0..\37\177")
                )
            );
        }
    }
    /**
     * The image pull of this machine, with what its child needs to run as the
     * storage account. The snapin pick (#3089) writes its file with the same
     * child.
     *
     * @param callable $log fn(string $line)
     *
     * @return ImagePull
     */
    public static function imagePull(callable $log): ImagePull
    {
        $runAs = static::_runAsAccount();
        // The installed imagepull.php, beside the daemon's own script.
        $self = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $script = false === $self ? '' : dirname($self) . '/imagepull.php';
        $script = '' !== $script && !is_link($script) && is_file($script)
            ? $script
            : null;
        return new ImagePull(
            $runAs,
            static::_setprivPath(),
            $runAs ? static::_runAsEnv($runAs) : [],
            $script,
            $log
        );
    }
    /**
     * The refusal line when a transfer cannot run as the storage account
     * (#2366): no account, an account that is root, or no setpriv. The
     * replicator's push and the image pull (ADR 0046, step 2) both use it.
     *
     * The account name goes into the line, so a report from the field shows
     * which name the lookup failed on (forum 18350).
     *
     * @param array|null  $runAs     _runAsAccount()
     * @param string|null $setpriv   _setprivPath()
     * @param string      $objType   Image, Snapin or SyncPath
     * @param string      $shownName The item name, escaped
     *
     * @return string the line; '' when the transfer may run
     */
    public static function runAsRefusal($runAs, $setpriv, $objType, $shownName)
    {
        if (!$runAs) {
            $format = _('Not syncing %1$s %2$s: cannot run as the storage account, because the storage account "%3$s" does not exist on this server.');
        } elseif (0 === (int)$runAs['uid'] || 0 === (int)$runAs['gid']) {
            $format = _('Not syncing %1$s %2$s: cannot run as the storage account, because the storage account is root.');
        } elseif (!$setpriv) {
            $format = _('Not syncing %1$s %2$s: cannot run as the storage account, because the setpriv command is not installed.');
        } else {
            return '';
        }
        $name = addcslashes(
            defined('STORAGE_FTP_USERNAME') ? (string)STORAGE_FTP_USERNAME : '',
            "\0..\37\177"
        );
        return sprintf($format, $objType, $shownName, $name);
    }
    /**
     * Looks up the account the replication lftp runs as (#2366).
     *
     * The storage account is STORAGE_FTP_USERNAME. The lookup is made at
     * each launch, so an account added or removed takes effect at once.
     *
     * @return array|null ['uid', 'gid', 'name', 'dir'], or null when there is
     *                    no such account. The caller refuses uid or gid 0.
     */
    protected static function _runAsAccount()
    {
        // An undefined or empty name finds no account: posix_getpwnam('')
        // is false, so those cases refuse the transfer like a missing user.
        $pw = defined('STORAGE_FTP_USERNAME')
            ? posix_getpwnam(STORAGE_FTP_USERNAME)
            : false;
        if (!$pw) {
            return null;
        }
        return [
            'uid' => (int)$pw['uid'],
            'gid' => (int)$pw['gid'],
            'name' => $pw['name'],
            'dir' => $pw['dir']
        ];
    }
    /**
     * Finds setpriv, the command that drops root before lftp runs (#2366).
     *
     * A busybox setpriv is skipped. On Alpine /bin/setpriv is a link to
     * busybox, and that applet has no --init-groups, so it would fail every
     * transfer. The util-linux one lives in /usr/bin. The installer's
     * findSetpriv() in lib/common/functions.sh keeps the same list and skip;
     * change both together.
     *
     * @param array|null $candidates the paths to try; null for the system's.
     *
     * @return string|null the full path, or null when none is usable.
     */
    protected static function _setprivPath($candidates = null)
    {
        if (null === $candidates) {
            $candidates = [
                '/usr/bin/setpriv',
                '/usr/sbin/setpriv',
                '/bin/setpriv',
                '/sbin/setpriv'
            ];
        }
        foreach ($candidates as $path) {
            if (!is_executable($path)) {
                continue;
            }
            if ('busybox' === basename((string)realpath($path))) {
                continue;
            }
            return $path;
        }
        return null;
    }
    /**
     * The clean environment of a command that runs as the storage account
     * (#2366). The daemon's own environment is root's and must not reach the
     * command. This replaces setpriv --reset-env, which EL8's util-linux 2.32
     * lacks. The lftp of startTasking() and chunk-index.php (#2487) both run
     * with it, so the two cannot drift apart.
     *
     * @param array $runAs ['uid', 'gid', 'name', 'dir'], from _runAsAccount().
     *
     * @return array
     */
    protected static function _runAsEnv(array $runAs)
    {
        return [
            'HOME' => (string)$runAs['dir'],
            'USER' => (string)$runAs['name'],
            'LOGNAME' => (string)$runAs['name'],
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LANG' => 'C'
        ];
    }
    /**
     * What the storage account cannot read at or below a path (#3475).
     *
     * lftp reads the item as that account (#2366), and root reads every
     * file, so root cannot answer this. One PHP process walks the path as
     * the account: `find ! -readable` is GNU only, and Alpine has busybox.
     *
     * A folder that the account cannot list or enter is one entry, and is not
     * entered. A symlink is not followed and not named, as in
     * syncLocalFiles().
     *
     * @param string $path    The file or folder.
     * @param array  $runAs   _runAsAccount()
     * @param string $setpriv _setprivPath()
     *
     * @return array|false Names relative to $path, '' for $path itself. False
     *                     when the check failed, so nothing is known.
     */
    protected static function _unreadableByAccount($path, array $runAs, $setpriv)
    {
        // The last line is '/', which is no name: without it the walk did not
        // end. The daemon can reap the child first, so the exit status that
        // proc_close() gives is not the proof.
        $walk = '$alias = $argv[2]; $w = function ($p, $r) use (&$w, $alias) {'
            . ' if (is_link($p) || 0 === strpos(basename($p), $alias)) { return; }'
            . ' $d = is_dir($p);'
            . ' $n = is_readable($p) && (!$d || is_executable($p)) ? ($d ? @scandir($p) : []) : false;'
            . ' if (false === $n) { echo $r, "\0"; return; }'
            . ' foreach ($n as $e) { if ("." !== $e && ".." !== $e) { $w("$p/$e", "" === $r ? $e : "$r/$e"); } } };'
            . ' if (!file_exists($argv[1])) { exit(1); }'
            . ' $w($argv[1], ""); echo "/\0";';
        $proc = @proc_open(
            [
                $setpriv,
                '--reuid=' . $runAs['uid'],
                '--regid=' . $runAs['gid'],
                '--init-groups',
                '--',
                PHP_BINARY,
                '-n',
                '-r',
                $walk,
                '--',
                (string)$path,
                \FOG\Util\ImageChunker::POOL_ALIAS_PREFIX
            ],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['file', '/dev/null', 'w']
            ],
            $pipes,
            '/',
            static::_runAsEnv($runAs)
        );
        if (!is_resource($proc)) {
            return false;
        }
        $names = explode("\0", (string)stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        proc_close($proc);
        // The text ends in a NUL, so the last part is empty.
        if ('' !== array_pop($names) || '/' !== array_pop($names)) {
            return false;
        }
        return $names;
    }
    /**
     * Names one item's transfer log: <log>.<item>.transfer.<node>.log.
     *
     * FOGSyncReplicator runs sync paths, snapins and images in one process,
     * so its name also carries the kind: a sync path and a snapin with the
     * same name must not share one log. Images keep the old name, because
     * their pass names its transfer logs after fogreplicator.log (the
     * transferLog descriptor key). The Log Viewer reads both forms.
     *
     * The file stays in the folder of the service log. A node name can hold
     * a slash, so only its last part is used. The four characters of ".log"
     * come off the file name, not the path, and a name with nothing left
     * keeps them (LogViewerManagement::_transferLogs() does the same).
     *
     * @param string $log      the service log file, e.g. fogreplicator.log
     * @param string $objType  the item's short class name
     * @param string $name     the item name
     * @param string $nodename the target node name
     *
     * @return string
     */
    protected static function _transferLogName($log, $objType, $name, $nodename)
    {
        $file = basename($log);

        return substr($log, 0, strlen($log) - strlen($file))
            . (rtrim(substr($file, 0, -4), '.') ?: $file)
            . ('Image' === $objType ? '' : '.' . strtolower($objType))
            . '.' . basename($name)
            . '.transfer.' . basename($nodename) . '.log';
    }
    /**
     * Marks an image due for a check on a target node before a file of it is
     * deleted or sent there, with IMAGEVERIFYREPAIR off (#2429, #4321).
     *
     * The node's ImageVerify serves the mark on its next 60 second look, so
     * the recopied file is hashed and compared without waiting for the full
     * pass. While Image Verify is on, the copy is also Pending, so Require
     * Verified refuses it until that check. No attempt is counted. While it
     * is off no check would end Pending, so the row keeps its state. A snapin
     * or a sync item has no verification row, so it is left.
     *
     * @param string $objType         The short class name of the item.
     * @param object $Obj             The item the replicator handles.
     * @param int    $nodeID          The target storage node.
     * @param bool   $markedThisCycle See _markImageRepairing().
     * @param bool   $deletes         False for a file that is only missing on
     *                                the target: with Image Verify off, that
     *                                marks nothing.
     *
     * @return void
     */
    protected static function _markImageDue(
        $objType,
        $Obj,
        $nodeID,
        &$markedThisCycle = false,
        $deletes = true
    ) {
        if ('Image' !== $objType) {
            return;
        }
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') > 0) {
            self::_markImageRepairing($Obj, $nodeID, $markedThisCycle, '', false);
            return;
        }
        if (!$deletes) {
            return;
        }
        (new ImageVerificationManager())->markDue(
            (int)$Obj->get('id'),
            (int)$nodeID
        );
    }
    /**
     * Marks a target copy as being replaced (#2429, #4321).
     *
     * The copy is Pending (so Require Verified refuses it while a file is
     * gone) and its repair window opens. The caller marks before it deletes
     * a file or starts a transfer, so the row never says Verified while a
     * file is gone. The mark is once for the target in one cycle.
     *
     * Only a mark on a row at the image's current generation is a repair: it
     * counts an attempt and writes image.repair.started. A row at an older
     * generation (or none) is the distribution of a new capture, which every
     * replica goes through: no attempt, no row (markRepairing() says which).
     * With IMAGEVERIFYREPAIR off, $count is false: never an attempt or a row.
     *
     * The mark says whether the last copy to the target ended ($imageCopies).
     * An interrupted copy uses up no attempt (#4439). The mark then forgets
     * that copy: the next answer is about the copy that starts now.
     *
     * @param object $Obj             The image the replicator handles.
     * @param int    $nodeID          The target storage node.
     * @param bool   $markedThisCycle Set true once the target is marked;
     *                                a later call then does nothing.
     * @param string $nodeName        The target's name, for the audit row.
     * @param bool   $count           See markRepairing().
     *
     * @return void
     */
    protected static function _markImageRepairing(
        $Obj,
        $nodeID,
        &$markedThisCycle,
        $nodeName,
        $count = true
    ) {
        if ($markedThisCycle) {
            return;
        }
        $markedThisCycle = true;
        $ended = self::_imageCopyEnded((int)$Obj->get('id'), $nodeID);
        unset(self::$imageCopies[(int)$Obj->get('id') . '|' . (int)$nodeID]);
        $repair = (new ImageVerificationManager())->markRepairing(
            (int)$Obj->get('id'),
            (int)$nodeID,
            (int)$Obj->get('generation'),
            $count,
            $ended
        );
        if (!$repair) {
            return;
        }
        // One row for each target and cycle: the guard above lets the first
        // mark through only (#2429, ADR 0021).
        self::auditRepairStarted(
            (int)$Obj->get('id'),
            (string)$Obj->get('name'),
            $nodeID,
            $nodeName
        );
    }
    /**
     * Writes the image.repair.started row of a copy (#2429, ADR 0021).
     *
     * Public for NodeReportOps: the main server writes the row when it
     * applies the repair mark of a storage node (#3443).
     *
     * @param int    $imageID   The image.
     * @param string $imageName The image's name.
     * @param int    $nodeID    The target storage node.
     * @param string $nodeName  The target's name.
     *
     * @return void
     */
    public static function auditRepairStarted($imageID, $imageName, $nodeID, $nodeName)
    {
        self::_auditImage(
            Audit::IMAGE_REPAIR_STARTED,
            Audit::SOURCE_REPLICATOR,
            $imageID,
            $imageName,
            sprintf(
                'Repair started on node %s',
                self::_nodeLabel($nodeName, $nodeID)
            )
        );
    }
    /**
     * One full FOGImageVerify pass interval, in seconds (#2429).
     *
     * IMAGEVERIFYSLEEPTIME, an hour by default (ImageVerify::$sleepdefault).
     * The replicator reads it by name: its own static::$sleeptime is the
     * replicator's setting, not the verify service's.
     *
     * @return int
     */
    protected static function _verifyPassSeconds()
    {
        return (int)self::getSetting('IMAGEVERIFYSLEEPTIME') ?: 3600;
    }
    /**
     * How a node reads in an audit row: its name, or #id when it has none.
     *
     * @param string $nodeName The node's name.
     * @param int    $nodeID   The node.
     *
     * @return string
     */
    protected static function _nodeLabel($nodeName, $nodeID)
    {
        return '' !== (string)$nodeName ? (string)$nodeName : '#' . (int)$nodeID;
    }
    /**
     * Writes one image integrity row as the server itself (#2429, ADR 0021).
     *
     * The actor is Audit::MACHINE_ACTOR and the authSource names the service,
     * as the VLAN rows of NetworkServiceRunner do. The text is untranslated
     * (ADR 0021 Decision 5) and is bounded. A write that fails is not the
     * work's failure: the log says it and the daemon goes on. A sink is a
     * test's, and it is called outside the try, so its exception is seen.
     *
     * A storage node writes nothing (ADR 0062). The main server writes the
     * row when it applies the node's verify or baseline report (#3443).
     * IMAGE_REPAIR_FAILED and IMAGE_REPAIR_NOSOURCE have no report, so on a
     * node they are in the replicator's log only.
     *
     * @param string $type       An Audit::IMAGE_* constant.
     * @param string $authSource Audit::SOURCE_IMAGE_VERIFY or
     *                           Audit::SOURCE_REPLICATOR.
     * @param int    $imageID    The image.
     * @param string $imageName  The image's name, for the label.
     * @param string $text       What happened, untranslated.
     * @param string $outcome    Audit::ALLOWED, or Audit::FAILED for a row
     *                           that says something went wrong.
     *
     * @return void
     */
    protected static function _auditImage(
        $type,
        $authSource,
        $imageID,
        $imageName,
        $text,
        $outcome = Audit::ALLOWED
    ) {
        if (NodeWrites::active()) {
            return;
        }
        $row = [
            'type' => $type,
            'subjectType' => 'image',
            'subjectID' => (int)$imageID,
            'subjectLabel' => (string)$imageName,
            'outcome' => $outcome,
            'affectedCount' => 1,
            'renderable' => 1,
            'text' => mb_substr((string)$text, 0, Audit::MAX_DETAIL),
            'createdBy' => Audit::MACHINE_ACTOR,
            'authSource' => $authSource
        ];
        if (null !== self::$auditSink) {
            (self::$auditSink)($row);
            return;
        }
        try {
            Audit::record($row);
        } catch (\Throwable $e) {
            self::outall(
                ' * The image audit row was not stored: ' . $e->getMessage()
            );
        }
    }
    /**
     * Writes an image integrity row once for a condition (#2429).
     *
     * A condition the replicator meets every cycle (a source that is not
     * verified, a target at the attempt cap) must not write a row every
     * cycle. The key names the condition. _auditForget() clears it when the
     * condition ends, so the next time it starts it is written again.
     *
     * @param string $key        The condition.
     * @param string $type       An Audit::IMAGE_* constant.
     * @param string $authSource Audit::SOURCE_IMAGE_VERIFY or
     *                           Audit::SOURCE_REPLICATOR.
     * @param int    $imageID    The image.
     * @param string $imageName  The image's name, for the label.
     * @param string $text       What happened, untranslated.
     * @param string $outcome    See _auditImage().
     *
     * @return void
     */
    protected static function _auditImageOnce(
        $key,
        $type,
        $authSource,
        $imageID,
        $imageName,
        $text,
        $outcome = Audit::ALLOWED
    ) {
        if (isset(self::$auditOnce[$key])) {
            return;
        }
        self::$auditOnce[$key] = true;
        self::_auditImage(
            $type,
            $authSource,
            $imageID,
            $imageName,
            $text,
            $outcome
        );
    }
    /**
     * Ends the conditions whose key starts with a prefix (_auditImageOnce()).
     *
     * @param string $prefix The start of the keys.
     *
     * @return void
     */
    protected static function _auditForget($prefix)
    {
        foreach (array_keys(self::$auditOnce) as $key) {
            if (0 === strpos($key, $prefix)) {
                unset(self::$auditOnce[$key]);
            }
        }
    }
    /**
     * Is IMAGEVERIFYREPAIR on, for this item (#2429)?
     *
     * Only an Image has a verification row. A snapin or a sync item is never
     * affected, whatever the setting says.
     *
     * @param string $objType The short class name of the item.
     *
     * @return bool
     */
    protected static function _repairEnabled($objType)
    {
        return 'Image' === $objType
            && (int)self::getSetting('IMAGEVERIFYREPAIR') > 0;
    }
    /**
     * Is this machine's own copy of an image Verified now (#2429)?
     *
     * The rule is the deploy policy's (DeployPolicy::nodeStates()), so a copy
     * that deploys under Require Verified is a copy that replicates. Expired,
     * Pending, Stale, Failed, Unavailable, never verified and no row all
     * answer false.
     *
     * @param object $Obj    The image.
     * @param int    $nodeID This machine's storage node.
     *
     * @return bool
     */
    protected static function _sourceVerified($Obj, $nodeID)
    {
        $states = DeployPolicy::nodeStates((int)$Obj->get('id'), [(int)$nodeID]);
        return !empty($states[(int)$nodeID]['verified']);
    }
    /**
     * Has Image Verify confirmed a copy of an image at its generation?
     *
     * A row that is due says no: a file of the copy was replaced or deleted
     * after the check (with Image Verify off the state stays). Its age does
     * not count: an Expired copy was right at this generation.
     *
     * An administrator's request sets every copy of the image to Pending
     * (ImageIntegrity::request()). That says nothing about the files, so a
     * target that was Verified at this generation stays confirmed until its
     * new result is written. A source must be Verified now: its last result
     * may have been Failed, and the request hides that.
     *
     * The same holds for a target that is Unavailable: Image Verify could not
     * read it, for example while its disk was not mounted.
     *
     * Neither holds for a target in which a check found problems since: no
     * check has passed after it, so the copy is bad (#4341).
     *
     * @param int  $imageID    The image.
     * @param int  $nodeID     The storage node of the copy.
     * @param int  $generation The image's generation now.
     * @param bool $target     True for the copy that a push or a pull would
     *                         replace.
     *
     * @return bool
     */
    public static function copyConfirmed(int $imageID, int $nodeID, int $generation, bool $target = false): bool
    {
        $rows = new ImageVerificationManager();
        $row = $rows->currentRow($imageID, $nodeID);
        if (null === $row || $generation !== $row['generation']) {
            return false;
        }
        if ($target
            && ((ImageIntegrity::PENDING === $row['state']
                && ImageIntegrity::REQUESTED === $row['requested'])
                || (ImageIntegrity::UNAVAILABLE === $row['state']
                && ImageIntegrity::DUE !== $row['requested']))
        ) {
            return $generation === $row['lastSuccessGeneration']
                && !$rows->sourceFailed($imageID, $nodeID, $generation);
        }
        return ImageIntegrity::VERIFIED === $row['state']
            && ImageIntegrity::DUE !== $row['requested'];
    }
    /**
     * Has a target used up its repair attempts at the image's generation?
     *
     * The last attempt must be over (#4439). It is when its copy ended by
     * itself, with success or not, or when the row is no longer an open
     * repair (ImageVerificationManager::isOpenRepair()). An attempt that a
     * restart interrupted is still open.
     *
     * @param object $Obj    The image.
     * @param int    $nodeID The target storage node.
     *
     * @return bool
     */
    protected static function _repairCapReached($Obj, $nodeID)
    {
        $rows = new ImageVerificationManager();
        $imageID = (int)$Obj->get('id');
        $generation = (int)$Obj->get('generation');
        if ($rows->repairAttempts($imageID, (int)$nodeID, $generation)
            < ImageVerificationManager::REPAIR_MAX_ATTEMPTS
        ) {
            return false;
        }
        if (self::_imageCopyEnded($imageID, $nodeID)) {
            return true;
        }
        return !$rows->isRepairOpen($imageID, (int)$nodeID, $generation);
    }
    /**
     * Did the last copy of an image to a target end by itself (#4439)?
     *
     * Any exit code of lftp is an end, and so is a signal. So a copy that fails on every cycle
     * (the target is full, or it refuses chmod) counts each time, and the
     * limit stops it, whatever Image Verify records.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The target storage node.
     *
     * @return bool false also when this process did not see it end
     */
    private static function _imageCopyEnded($imageID, $nodeID)
    {
        return is_int(self::$imageCopies[(int)$imageID . '|' . (int)$nodeID] ?? null);
    }
    /**
     * Forgets a copy that ended with an error, because the target cannot be
     * reached now (#4439).
     *
     * lftp gives the same exit code for a full disk and for a target that
     * went away. A target that is away on a later pass is taken as the cause,
     * so the copy was interrupted. A copy that runs, or that ended with exit
     * code 0, stays.
     *
     * @param string $objType The short class name of the item.
     * @param object $Obj     The item the replicator handles.
     * @param int    $nodeID  The target storage node.
     *
     * @return void
     */
    private static function _forgetFailedCopy($objType, $Obj, $nodeID)
    {
        // A snapin or a sync item can have the ID of an image.
        if ('Image' !== $objType) {
            return;
        }
        $key = (int)$Obj->get('id') . '|' . (int)$nodeID;
        $copy = self::$imageCopies[$key] ?? null;
        if (is_int($copy) && 0 !== $copy) {
            unset(self::$imageCopies[$key]);
        }
    }
    /**
     * Notes that the transfer at a place in $procRef is over (#4439).
     *
     * It keeps the exit code, and -1 for a copy that a signal ended. That is
     * an end too: a crash or the out-of-memory killer can end every copy of
     * the same file, and the limit must stop that. Only a copy that FOG
     * stopped is forgotten. The caller passes the status: PHP before 8.3
     * gives the exit code of a process only once. A transfer that is no
     * image copy has no entry.
     *
     * @param string     $itemType The item type, as startTasking() was given it.
     * @param string     $procKey  The item's key in the process table.
     * @param mixed      $index    The transfer's index.
     * @param array|bool $status   What getProcStatus() returned; false when
     *                             FOG stopped the transfer.
     *
     * @return void
     */
    private static function _imageCopyOver($itemType, $procKey, $index, $status)
    {
        $key = array_search([$itemType, $procKey, $index], self::$imageCopies, true);
        if (false === $key) {
            return;
        }
        if (!is_array($status)) {
            unset(self::$imageCopies[$key]);
            return;
        }
        self::$imageCopies[$key] = empty($status['signaled'])
            ? (int)$status['exitcode']
            : -1;
    }
    /**
     * Forgets the copy of a sync item or a snapin at a place in $procRef
     * (#4453).
     *
     * @param string $itemType The item type, as startTasking() was given it.
     * @param string $procKey  The item's key in the process table.
     * @param mixed  $index    The transfer's index.
     *
     * @return array|null [stateKind, stateItemID, nodeID] of the copy; null
     *                    when the place does not hold the newest copy of a
     *                    sync item or a snapin to a target.
     */
    private static function _takeSyncCopy($itemType, $procKey, $index)
    {
        $key = array_search([$itemType, $procKey, $index], self::$_syncCopies, true);
        if (false === $key) {
            return null;
        }
        unset(self::$_syncCopies[$key]);
        list($kind, $itemID, $nodeID) = explode('|', $key);
        return [$kind, (int)$itemID, (int)$nodeID];
    }
    /**
     * Records a sync state. A write that fails is logged, and never ends the
     * service.
     *
     * @param string $kind    syncpath or snapin.
     * @param int    $itemID  The sync item or the snapin.
     * @param int    $nodeID  The target storage node.
     * @param string $state   One of SyncStateManager::STATES.
     * @param string $message The reason, as the log line carries it.
     *
     * @return void
     */
    private static function _recordSyncState($kind, $itemID, $nodeID, $state, $message)
    {
        try {
            // 0 is no failure: a storage node hands the write to the main
            // server.
            if (false !== (new SyncStateManager())->record($kind, $itemID, $nodeID, $state, $message)) {
                return;
            }
            $why = _('the database refused the write');
        } catch (\Throwable $e) {
            $why = addcslashes($e->getMessage(), "\0..\37\177");
        }
        self::outall(
            ' * ' . sprintf(
                _('Could not record the sync state of node %1$d: %2$s'),
                $nodeID,
                $why
            )
        );
    }
    /**
     * Is this machine's own copy of an image recorded as Failed (#2429)?
     *
     * The replicator treats its node as the source of truth. A copy that
     * FOGImageVerify found corrupt must not be copied to the replicas, and a
     * file it lacks must not be deleted from them. Only an Image has a row; a
     * snapin or a sync item is never blocked. The image's current generation
     * counts, until a check of the failed copy passes
     * (ImageVerificationManager::sourceFailed()).
     *
     * @param string $objType The short class name of the item.
     * @param object $Obj     The item the replicator handles.
     * @param int    $nodeID  This machine's storage node.
     *
     * @return bool
     */
    protected static function _sourceFailed($objType, $Obj, $nodeID)
    {
        if ('Image' !== $objType) {
            return false;
        }
        return (new ImageVerificationManager())->sourceFailed(
            (int)$Obj->get('id'),
            (int)$nodeID,
            (int)$Obj->get('generation')
        );
    }
    /**
     * Quotes a value for lftp's own script parser.
     *
     * The replication script passed to `lftp -e` is parsed by lftp, not by
     * a shell, so shell escaping is the wrong tool for it (and was actively
     * harmful -- see replicate_items). lftp treats a double-quoted string as
     * one word and honors backslash escapes inside it, so escaping the
     * backslash and the double quote is sufficient to keep a path with
     * spaces, quotes or metacharacters from splitting into extra lftp
     * commands. Introduced with GHSA-2hqx-5ffg-w4c3.
     *
     * That is not enough for a newline. lftp splits its -e script at a
     * newline even inside double quotes, so a value with one starts a new
     * command, and `!cmd` runs a shell command as root. No escape of a
     * newline survives lftp's parser, so a value with any control character
     * (a newline, a carriage return, NUL, DEL) is refused, not quoted.
     *
     * @param string $value the value to quote
     *
     * @throws \InvalidArgumentException When the value has a control
     *                                   character. The message does not
     *                                   repeat the value.
     *
     * @return string
     */
    protected static function _lftpQuote($value)
    {
        // The same test as SyncPathRules::hasControlChar(). It stays a
        // literal here because the tests lift this method alone.
        if (1 === preg_match('/[\x00-\x1F\x7F]/', (string)$value)) {
            throw new \InvalidArgumentException(
                _('A value in the lftp command has a control character, so it is not sent.')
            );
        }
        return '"'
            . str_replace(
                ['\\', '"'],
                ['\\\\', '\\"'],
                (string)$value
            )
            . '"';
    }
    /**
     * Starts taskings
     *
     * @param string|array $cmd The command to start. An array is exec'd
     *                          directly by proc_open() with no shell,
     *                          which is how any command built from
     *                          user-controlled values must be passed.
     * @param string $logname  The name of the log to write to
     * @param int    $index    The index to store tasking reference
     * @param mixed  $itemType The type of the item
     * @param mixed  $filename Filename extra
     * @param mixed  $runAs    null, or the account the command runs as:
     *                         ['uid', 'gid', 'name', 'dir']. The transfer
     *                         log is given to it, and the command gets a
     *                         clean environment (#2366).
     *
     * @param string|null $stdin null, or the text the command reads on stdin
     *                         (#2392). It is written to the pipe after the
     *                         start and never logged. replicateItems() sends
     *                         the lftp login this way, so no credential is
     *                         in the argv that /proc shows to every user.
     *
     * @return bool false when the transfer log cannot be given to the
     *              account, the command cannot start (only when $stdin is
     *              given), or the stdin text cannot be written, and
     *              nothing was left running; true otherwise. The cause is
     *              left in $startFailure, as one of the START_FAILED_*
     *              constants.
     */
    public function startTasking(
        $cmd,
        $logname,
        $index = 0,
        $itemType = false,
        $filename = false,
        $runAs = null,
        $stdin = null
    ) {
        if (isset($this->altLog)) {
            $log = $this->altLog;
        } else {
            $log = static::$log;
        }
        // A caller reads the cause only after a false return, but a stale
        // cause from an earlier call must never show.
        $this->startFailure = '';
        self::wlog(_('Task started'), $logname);
        if (is_array($runAs)) {
            // Root made the log, so the account cannot write it. Only this
            // file changes owner: the log directory stays root's, so the
            // account cannot plant a link there, and lchown() follows none.
            // In a folder of another
            // account root changes no owner, and the command still runs:
            // lftp goes on when it cannot open its log, and a lost log must
            // not stop replication.
            if (is_link($logname)
                || (
                    ServiceLog::isSafe($logname)
                    && (
                        !@lchown($logname, (int)$runAs['uid'])
                        || !@lchgrp($logname, (int)$runAs['gid'])
                    )
                )
            ) {
                $this->startFailure = self::START_FAILED_LOG;
                return false;
            }
        }
        // proc_open() opens the log itself and follows a link. So a link, or a
        // log in a folder of another account, is not opened, and the command
        // still runs. A missing folder fails the start, as it always did.
        if (is_dir(dirname($log)) && !ServiceLog::isSafe($log)) {
            $log = '/dev/null';
        }
        $descriptor = [
            0 => ['pipe', 'r'],
            2 => ['file', $log, 'a']
        ];
        // A command that runs as the account gets a clean environment
        // (_runAsEnv()). null keeps the old behavior: the child inherits
        // the daemon's.
        $env = null;
        if (is_array($runAs)) {
            $env = self::_runAsEnv($runAs);
        }
        $proc = proc_open($cmd, $descriptor, $pipes, null, $env);
        if (null !== $stdin && !is_resource($proc)) {
            $this->startFailure = self::START_FAILED_LAUNCH;
            return false;
        }
        if (null !== $stdin) {
            // Write the whole text, then close, so the command sees EOF.
            // fwrite() may take only part of it, so loop. A write that
            // fails, or takes nothing, ends the command: it would wait on
            // a login that never comes.
            $sent = isset($pipes[0])
                && $this->_writeAll($pipes[0], (string)$stdin);
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            if (!$sent) {
                proc_terminate($proc);
                $this->_closePipes($pipes);
                proc_close($proc);
                $this->startFailure = self::START_FAILED_STDIN;
                return false;
            }
        }
        if ($itemType === false) {
            $this->procRef[$index] = $proc;
            $this->procPipes[$index] = $pipes;
        } else {
            $this->procRef[$itemType][$filename][$index] = $proc;
            $this->procPipes[$itemType][$filename][$index] = $pipes;
        }
        return true;
    }
    /**
     * Writes all of a string to a stream, across partial writes.
     *
     * @param resource $stream The stream to write to.
     * @param string   $text   The text to write.
     *
     * @return bool true when every byte was written.
     */
    private function _writeAll($stream, $text)
    {
        $length = strlen($text);
        for ($done = 0; $done < $length;) {
            $n = @fwrite($stream, substr($text, $done));
            if (false === $n || 0 === $n) {
                return false;
            }
            $done += $n;
        }
        return true;
    }
    /**
     * Signals a process and every descendant, parent first
     *
     * The tree is read from /proc once, then signaled by _signalTree().
     * $pid itself is always signaled, even when /proc has no entry for it.
     *
     * @param int   $pid the root of the tree
     * @param mixed $sig the signal to kill with
     *
     * @return void
     */
    public function killAll($pid, $sig)
    {
        $pid = (int)$pid;
        $tree = $this->_procTree($pid);
        $this->_signalTree($tree, $sig);
        // The pid itself is always signaled, even if it was not in /proc.
        if (!isset($tree[$pid])) {
            posix_kill($pid, $sig);
        }
    }
    /**
     * Signals every live process of a snapshot, parent first.
     *
     * Parent first is deliberate: the parent is an sh chaining one
     * udp-sender per partition, and killing a sender first would let sh
     * start the next one. A pid that is gone or recycled is skipped, so a
     * stranger that inherited the number is never signaled.
     *
     * @param array $tree pid => start time, from _procTree().
     * @param mixed $sig  The signal to send.
     *
     * @return void
     */
    private function _signalTree(array $tree, $sig)
    {
        foreach ($tree as $pid => $start) {
            if (!$this->_pidGone($pid, $start)) {
                posix_kill($pid, $sig);
            }
        }
    }
    /**
     * Reads one pid's state, parent and start time from /proc.
     *
     * The comm field is parenthesized and may hold spaces and parens, so the
     * rest of the line is parsed from the LAST ')'. No shell is involved.
     *
     * @param int $pid The pid to read.
     *
     * @return array|null ['state', 'ppid', 'start'], or null when it is gone.
     */
    private function _procStat($pid)
    {
        $stat = @file_get_contents(sprintf('/proc/%d/stat', (int)$pid));
        if (false === $stat || '' === $stat) {
            return null;
        }
        $end = strrpos($stat, ')');
        if (false === $end) {
            return null;
        }
        // After ')' field 3 (state) is index 0, so ppid is 1 and the
        // start time (field 22) is index 19.
        $fields = preg_split('/\s+/', trim(substr($stat, $end + 1)));
        if (count($fields) < 20) {
            return null;
        }
        return [
            'state' => $fields[0],
            'ppid' => (int)$fields[1],
            'start' => $fields[19]
        ];
    }
    /**
     * Snapshots a process and every descendant of it.
     *
     * Taken BEFORE anything is signaled: once the parent dies its children
     * are reparented to pid 1 and can no longer be found by walking down.
     * The start time is kept so a recycled pid is not mistaken for the
     * original.
     *
     * @param int $pid The root pid.
     *
     * @return array pid => start time, parent before child. Empty when the
     *               root is already gone.
     */
    private function _procTree($pid)
    {
        $pid = (int)$pid;
        $root = $pid > 0 ? $this->_procStat($pid) : null;
        if (null === $root) {
            return [];
        }
        $kids = [];
        $start = [$pid => $root['start']];
        foreach ((array)glob('/proc/[0-9]*', GLOB_ONLYDIR) as $dir) {
            $child = (int)substr($dir, 6);
            $stat = $this->_procStat($child);
            if (null === $stat || $child === $pid) {
                continue;
            }
            $kids[$stat['ppid']][] = $child;
            $start[$child] = $stat['start'];
        }
        $tree = [$pid => $root['start']];
        $queue = [$pid];
        while (null !== ($cur = array_shift($queue))) {
            foreach ((array)($kids[$cur] ?? []) as $childPid) {
                if (isset($tree[$childPid])) {
                    continue;
                }
                $tree[$childPid] = $start[$childPid];
                $queue[] = $childPid;
            }
        }
        return $tree;
    }
    /**
     * Is a snapshotted process gone?
     *
     * Gone is: no /proc entry, a zombie (holds no port), or a different
     * start time (the pid was recycled by something else).
     *
     * @param int    $pid   The pid.
     * @param string $start Its start time at snapshot.
     *
     * @return bool
     */
    private function _pidGone($pid, $start)
    {
        $stat = $this->_procStat($pid);
        return null === $stat
            || 'Z' === $stat['state']
            || $stat['start'] !== $start;
    }
    /**
     * Is every process in a snapshot gone?
     *
     * @param array $tree pid => start time, from _procTree().
     *
     * @return bool
     */
    private function _treeGone(array $tree)
    {
        foreach ($tree as $pid => $start) {
            if (!$this->_pidGone($pid, $start)) {
                return false;
            }
        }
        return true;
    }
    /**
     * Is a pid still present, and still running what we started?
     *
     * /proc is read rather than posix_kill($pid, 0) because a pid can be
     * recycled between the kill and the check. Matching the cmdline means a
     * reused pid running something else answers "gone", which is the honest
     * answer -- and a zombie, whose cmdline is empty, answers "gone" too,
     * correctly: it holds no port and no file.
     *
     * @param int    $pid   The pid to test.
     * @param string $match Substring the cmdline must contain, if any.
     *
     * @return bool
     */
    public function isPidAlive($pid, $match = '')
    {
        $pid = (int)$pid;
        if ($pid < 1) {
            return false;
        }
        $cmdline = @file_get_contents(
            sprintf('/proc/%d/cmdline', $pid)
        );
        if (empty($cmdline)) {
            return false;
        }
        if ('' === $match) {
            return true;
        }
        return false !== strpos(
            str_replace("\0", ' ', $cmdline),
            $match
        );
    }
    /**
     * Waits, bounded, for a handle to exit and its whole tree to go.
     *
     * @param resource $procRef The proc_open() handle.
     * @param array    $tree    pid => start time snapshot of its tree.
     * @param int      $tenths  How many tenths of a second to wait.
     *
     * @return bool True if everything is gone within the window.
     */
    private function _waitForTree($procRef, array $tree, $tenths = 30)
    {
        for ($i = 0; $i < $tenths; $i++) {
            if (!$this->isRunning($procRef) && $this->_treeGone($tree)) {
                return true;
            }
            usleep(100000);
        }
        return !$this->isRunning($procRef) && $this->_treeGone($tree);
    }
    /**
     * Terminates a process tree and reports whether it is actually gone.
     *
     * SIGTERM the tree, wait, then SIGKILL what is left. Both halves matter:
     *
     * - proc_close() BLOCKS until the child is reaped, so a process that
     *   ignored SIGTERM used to hang the daemon inside the kill itself.
     * - the answer is only honest once the process has had a chance to go,
     *   and callers act on it: MulticastTask only releases its ownership
     *   row when the sender is really gone.
     *
     * The handle is deliberately NOT closed when the process survives
     * everything -- proc_close() would block forever waiting to reap it.
     * Leaking one handle beats wedging the daemon, and the caller is told.
     *
     * @param resource $procRef The proc_open() handle.
     *
     * @return bool True when nothing is left running.
     */
    private function _terminateProc($procRef)
    {
        if (!is_resource($procRef)) {
            return true;
        }
        if (!$this->isRunning($procRef)) {
            // Already exited; proc_close() only reaps it.
            proc_close($procRef);
            return true;
        }
        $pid = (int)$this->getPID($procRef);
        // Snapshot the whole tree before any signal. The handle is an sh
        // chaining one udp-sender per partition; sh dies on SIGTERM at once,
        // so waiting on the handle alone said "gone" while a sender that
        // ignored SIGTERM lived on as an orphan holding its port base.
        $tree = $this->_procTree($pid);
        $this->_signalTree($tree, SIGTERM);
        proc_terminate($procRef, SIGTERM);
        $gone = $this->_waitForTree($procRef, $tree);
        if (!$gone) {
            $this->_signalTree($tree, SIGKILL);
            proc_terminate($procRef, SIGKILL);
            $gone = $this->_waitForTree($procRef, $tree);
        }
        // The wait re-checks the handle and every snapshotted pid last.
        if (!$gone) {
            return false;
        }
        proc_close($procRef);
        return true;
    }
    /**
     * Closes out a set of proc_open() pipes.
     *
     * @param mixed $pipes The stored pipe set, if any.
     *
     * @return void
     */
    private function _closePipes($pipes)
    {
        foreach ((array)$pipes as &$close) {
            if (is_resource($close)) {
                fclose($close);
            }
            unset($close);
        }
    }
    /**
     * Kills the tasking.
     *
     * Returns whether the process is GONE by the time the call finishes:
     * true when nothing is left running, false when it survived SIGTERM
     * and SIGKILL. That is the only question a caller can act on, and it
     * was previously unanswerable -- the old code returned false after a
     * SUCCESSFUL kill, returned !$isRunning ("was it already dead") from
     * the itemType branch, and fell off the end returning null when the
     * process had already exited. MulticastTask::killTask() discarded it
     * and hardcoded true, which left the "could not be killed" arms in
     * MulticastManager unreachable.
     *
     * @param int    $index    the index for the item to look into
     * @param mixed  $itemType the type of the item
     * @param string $filename the filename to close out
     *
     * @return bool True when the process is gone.
     */
    public function killTasking(
        $index = 0,
        $itemType = false,
        $filename = false
    ) {
        if ($itemType === false) {
            // isset guard: killTask() is also called on a task whose start
            // FAILED, where no pipes were ever stored -- MulticastManager
            // does exactly that. Unguarded this warned on every failed
            // multicast start under PHP 8.
            if (isset($this->procPipes[$index])) {
                $this->_closePipes($this->procPipes[$index]);
                unset($this->procPipes[$index]);
            }
            // procRef may be an array keyed by $index or a single resource
            // (the multicast path collapses it to one resource via
            // array_shift). Resolve to a single reference so we never index
            // into a resource, which emits a warning under PHP 8.
            $procRef = is_array($this->procRef)
                ? ($this->procRef[$index] ?? null)
                : $this->procRef;
            return $this->_terminateProc($procRef);
        }
        if (!isset($this->procRef[$itemType][$filename][$index])) {
            return true;
        }
        $procRef = $this->procRef[$itemType][$filename][$index];
        if (isset($this->procPipes[$itemType][$filename][$index])) {
            $this->_closePipes(
                $this->procPipes[$itemType][$filename][$index]
            );
            unset($this->procPipes[$itemType][$filename][$index]);
        }
        // Both sides of the pair are dropped, not just the pipes: the
        // handle is closed below, and cleanupProcList() walks procRef
        // expecting a live resource with matching pipes still beside it.
        unset($this->procRef[$itemType][$filename][$index]);
        if (isset($this->replicaPlacements[$itemType][$filename][$index])) {
            unset($this->replicaPlacements[$itemType][$filename][$index]);
            if ([] === $this->replicaPlacements[$itemType][$filename]) {
                unset($this->replicaPlacements[$itemType][$filename]);
            }
        }
        // A copy that is stopped here did not end by itself (#4439), and the
        // next copy at this place must not get its result (#4453).
        self::_imageCopyOver($itemType, $filename, $index, false);
        self::_takeSyncCopy($itemType, $filename, $index);
        unset($this->_endStatuses[$itemType . '|' . $filename . '|' . $index]);
        return $this->_terminateProc($procRef);
    }
    /**
     * Stops the running transfers of one item (#2961).
     *
     * The replicator calls this when an image is no longer the one a group
     * copies from, or when a capture is pending into a target's group: a
     * transfer that began before either was true would write old files into
     * the folder of the new capture.
     *
     * @param string   $itemType the item type, as startTasking() was given it
     * @param string   $procKey  the item's key in the process table
     * @param int|null $index    one transfer's index, null for every one
     *
     * @return void
     */
    protected function stopTransfers($itemType, $procKey, ?int $index = null)
    {
        if (!isset($this->procRef[$itemType][$procKey])) {
            return;
        }
        $indexes = null === $index
            ? array_keys((array)$this->procRef[$itemType][$procKey])
            : [$index];
        foreach ($indexes as $each) {
            $this->killTasking($each, $itemType, $procKey);
        }
    }
    /**
     * May the running pass change a target now?
     *
     * replicateItems() asks right before each delete and before lftp starts:
     * the compare before that can take hours. The replicator of the sync items
     * answers no when it lost the lock of the item (#3848).
     *
     * @return bool
     */
    protected function mayChangeTarget(): bool
    {
        return true;
    }
    /**
     * Gets the pid of the running reference
     *
     * @param resouce $procRef the reference to check
     *
     * @return int
     */
    public function getPID($procRef)
    {
        if (!is_resource($procRef)) {
            return false;
        }
        $ar = proc_get_status($procRef);
        return $ar['pid'];
    }
    /**
     * Checks if the passed reference is still running
     *
     * @param resource $procRef the reference to check
     *
     * @return bool
     */
    public function isRunning($procRef)
    {
        if (!is_resource($procRef)) {
            return false;
        }
        $ar = proc_get_status($procRef);
        return $ar['running'];
    }
    /**
     * The PID of the still-running transfer for one item, or null.
     *
     * One status read gives the answer, the PID and the exit code. A second
     * read could find that the process ended in between, and would lose the
     * exit code (getProcStatus()). A transfer that is over is noted here: it
     * can end after the last housekeeping and before this pass (#4439). The
     * first status after the end is kept for cleanupProcList(), which logs
     * it. No sync state is written here: the pass that asks compares the
     * files, and records a newer state (#4453).
     *
     * Reads the path startTasking() writes: procRef[type][name][index].
     * The guard in replicateItems() used to test procRef[type][index], a key
     * nothing writes, so it never saw a running transfer (forum 18301).
     *
     * @param string $itemType the item type, as startTasking() was given it
     * @param string $name     the item name
     * @param mixed  $index    the transfer index
     *
     * @return int|null the PID, or null
     */
    private function _transferRunning($itemType, $name, $index)
    {
        if (!isset($this->procRef[$itemType][$name][$index])) {
            return null;
        }
        $status = $this->getProcStatus($this->procRef[$itemType][$name][$index]);
        if (!empty($status['running'])) {
            return (int)$status['pid'];
        }
        $this->_endStatuses += [$itemType . '|' . $name . '|' . $index => $status];
        self::_imageCopyOver($itemType, $name, $index, $status);
        self::_takeSyncCopy($itemType, $name, $index);
        return null;
    }
    /**
     * Returns the full process status (running flag and exit code).
     *
     * Unlike isRunning()/getPID(), this exposes the exit code. PHP's
     * proc_get_status only reports a real exitcode on the FIRST call
     * after the process terminates (subsequent calls return -1), so a
     * caller that needs the exit code must read it through this method
     * INSTEAD of calling isRunning() first -- otherwise isRunning()
     * consumes it.
     *
     * @param resource $procRef the reference to check
     *
     * @return array|bool the proc_get_status array, or false if no ref
     */
    public function getProcStatus($procRef)
    {
        if (!is_resource($procRef)) {
            return false;
        }
        return proc_get_status($procRef);
    }
    /**
     * Local file glob recursive getter.
     *
     * @param string $pattern a Pattern for globbing onto.
     * @param mixed  $flags   any required flags.
     *
     * @return array
     */
    public static function globrecursive(
        $pattern,
        $flags = 0
    ) {
        $files = glob($pattern, $flags);
        foreach (glob(dirname($pattern).'/*', GLOB_ONLYDIR|GLOB_NOSORT) as &$dir) {
            $files = self::fastmerge(
                (array)$files,
                self::globrecursive(
                    $dir . '/' . basename($pattern),
                    $flags
                )
            );
            unset($dir);
        }
        return $files;
    }
    /**
     * Do some housekeeping jobs in between the replication.
     *
     * @return void
     */
    public function doHousekeeping()
    {
        $this->cleanupProcList();
    }
    /**
     * Cleans up our process lists.
     *
     * @return array
     */
    public function cleanupProcList()
    {
        // Iterated over key SNAPSHOTS, with every read and write going to
        // $this->procRef / $this->procPipes by full path.
        //
        // The obvious form -- foreach ((array)$this->procRef as &$x) -- does
        // not work: casting produces a TEMPORARY, so &$x binds into the copy
        // and every unset() through it is silently discarded. A finished
        // transfer then stays in the list forever, and since housekeeping
        // runs every 100ms the daemon re-reports it about ten times a
        // second for the life of the process, filling the log while
        // proc_close() is called again and again on the same handle. The
        // casts were added for PHP 8 null safety and are still wanted;
        // array_keys() gives that plus a stable iteration order that is
        // safe to unset from.
        //
        // count() on a missing key is a TypeError under PHP 8, not a
        // warning -- an uncaught one, in a daemon, so the replicator would
        // die outright and the unit would simply stop syncing. empty() is
        // null-safe and means the same thing at every site here: no entry
        // and an entry holding nothing both want the key dropped. The two
        // structures are kept in step by startTasking() and killTasking(),
        // but nothing enforces that, and this is not the place to find out.
        foreach (array_keys((array)$this->procRef) as $item) {
            foreach (array_keys((array)$this->procRef[$item]) as $image) {
                foreach (array_keys((array)$this->procRef[$item][$image]) as $i) {
                    $proc = $this->procRef[$item][$image][$i];
                    // Not isRunning(): it would use up the exit code, and a
                    // repair needs to know how its copy ended (#4439). The
                    // guard may have read it already (_transferRunning()).
                    $place = $item . '|' . $image . '|' . $i;
                    $status = $this->_endStatuses[$place] ?? $this->getProcStatus($proc);
                    if (!empty($status['running'])) {
                        continue;
                    }
                    self::_imageCopyOver($item, $image, $i, $status);
                    $code = is_array($status) && empty($status['signaled'])
                        ? (int)$status['exitcode']
                        : -1;
                    if (0 === $code) {
                        $ended = _('Copy finished, the next check compares the files');
                    } elseif ($code > 0) {
                        $ended = sprintf(_('Copy failed with exit code %d'), $code);
                    } else {
                        $ended = _('Copy ended without a result');
                    }
                    self::outall(' | ' . $ended . ' - ' . print_r($proc, true));
                    $pipes = (array)($this->procPipes[$item][$image][$i] ?? []);
                    foreach (array_keys($pipes) as $j) {
                        if (is_resource($pipes[$j])) {
                            fclose($pipes[$j]);
                        }
                    }
                    unset($this->procPipes[$item][$image][$i]);
                    if (is_resource($proc)) {
                        proc_close($proc);
                    }
                    unset(
                        $this->procRef[$item][$image][$i],
                        $this->replicaPlacements[$item][$image][$i],
                        $this->_endStatuses[$place]
                    );
                    $copy = self::_takeSyncCopy($item, $image, $i);
                    if (null === $copy) {
                        continue;
                    }
                    // Only a comparison writes insync.
                    list($kind, $itemID, $nodeID) = $copy;
                    self::_recordSyncState(
                        $kind,
                        $itemID,
                        $nodeID,
                        0 === $code ? 'copying' : 'failed',
                        0 === $code
                            ? _('The copy ended. The next check compares the files.')
                            : $ended
                    );
                }
                if (empty($this->procRef[$item][$image])) {
                    unset($this->procRef[$item][$image], $this->replicaPlacements[$item][$image]);
                }
                if (empty($this->procPipes[$item][$image])) {
                    unset($this->procPipes[$item][$image]);
                }
            }
            if (empty($this->procRef[$item])) {
                unset($this->procRef[$item]);
            }
            if (empty($this->procPipes[$item])) {
                unset($this->procPipes[$item]);
            }
        }
    }
}
