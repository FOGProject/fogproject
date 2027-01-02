<?php
/**
 * Image verification service for images.
 *
 * PHP version 7.4+
 *
 * @category ImageVerify
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Db\PDODB;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\FileHashManager;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\UploadToken;
use FOG\Router\Route;
use FOG\Util\CaptureLeftovers;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageSource;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\StorePlaces;
use FOG\Util\SyncNow;
use FOG\Util\SyncPathRules;
use FOG\Util\Timer;
use FOG\Util\WimImport;

/**
 * Image verification service for images (#2429).
 *
 * Every node this machine is runs a pass, master or not. For each enabled
 * image associated with the node's storage group, the pass hashes every file
 * in the image folder (FileHashCache reads a file again only when its size,
 * mtime or ctime changed) and compares the result with the manifest of the image's
 * current generation.
 *
 * The manifest is recorded by the master of the group that holds the image's
 * newest copy: its primary storage group, or the group a capture landed in
 * (ImageSource). That is the node a capture lands on. It records the manifest on its
 * first pass after a capture. An image captured before this existed has
 * generation 0, and for it only an administrator's Verify request records the
 * first manifest. Every other node, and a master with no manifest yet, only
 * compares or reports "no manifest yet".
 *
 * The same pass also hashes the node's snapin files and Storage Sync files,
 * so the replicator can compare them in full. Those get hash rows only.
 *
 * ivRequested is 1 for an administrator's request (every file is hashed
 * again, the row shows Pending) and 2 for "due" (a capture landed there, or
 * the replicator recopies a file there; only the files that changed are
 * hashed). The replicator's mark also sets Pending, before it changes a file
 * (markRepairing()). The 60 second look serves a 1 always, and a 2 for one
 * full pass interval after it was set; after that the full pass serves the
 * image.
 * A 3 is "scheduled": IMAGEVERIFYSCHEDULE came due, every file is hashed
 * again as for a 1, and the row keeps its state (no Pending). The look serves
 * a 1 before a 3, and a 3 for seven days after it was set.
 *
 * The result of one image on one node is one imageVerifications row. A row
 * that is verified or failed for an older generation than the image's is
 * "stale"; that is derived when the row is shown, and is not stored.
 *
 * The messages are literal _() calls, for the reason given in ImageSize.
 *
 * @category ImageVerify
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageVerify extends FOGService
{
    /**
     * Seconds between two looks for a verify request: an administrator's,
     * or a due mark from the replicator. The full pass runs on
     * IMAGEVERIFYSLEEPTIME, an hour by default, and neither must wait for it.
     *
     * @var int
     */
    const REQUEST_TICK = 60;
    /**
     * How long a pass waits for the preparation of a deploy, in seconds. A
     * computer waits for it, and nobody waits for the pass. The limit is for a
     * preparation that hangs.
     *
     * @var int
     */
    const DEPLOY_WAIT = 900;
    /**
     * When the next look for a request is due (unix time), 0 for now.
     *
     * @var int
     */
    private $_nextRequestTick = 0;
    /**
     * When lookForDeploys() may look again, unix time (#4367).
     *
     * @var int
     */
    private $_nextDeployTick = 0;
    /**
     * Longest look-back for the schedule, in seconds: the 7 days a scheduled
     * flag stays work (ImageVerificationManager::SCHEDULED_DAYS). A look that
     * was blocked longer than the pass of one image (a long pass) must still
     * mark the minute it missed, because markScheduled() is idempotent and a
     * late mark is harmless. A minute older than the flag could live is not.
     *
     * @var int
     */
    const SCHEDULE_CATCH_UP = ImageVerificationManager::SCHEDULED_DAYS * 86400;
    /**
     * Seconds to wait for a free verification slot before trying again.
     *
     * @var int
     */
    const SLOT_WAIT = 15;
    /**
     * Seconds a verification waits for busy image files before it drops its
     * result, so a clash of a moment does not cost a hash of hours.
     *
     * @var int
     */
    const FILES_WAIT = 5;
    /**
     * The most times one look serves an image: once, and once more for a
     * REQUESTED flag that is still set (serveNodeRequests()).
     *
     * @var int
     */
    const MAX_SERVES_PER_LOOK = 2;

    /**
     * Seconds until an image that waits for the check of the master is looked
     * at again (#4248). Each look costs some queries for each such image.
     */
    const MASTER_LOOK = 300;

    /**
     * Seconds in which a master that is off is not asked again. Each question
     * to it can take half a minute, for each image.
     */
    const MASTER_OFF = 900;
    /**
     * Seconds to wait, as sleep() by default; a test replaces it.
     *
     * @var callable|null
     */
    public static $slotSleeper = null;
    /**
     * When the schedule was last looked at (unix time); null before the first
     * look. It is the start of the next window.
     *
     * @var int|null
     */
    private $_lastScheduleLook = null;
    /**
     * The schedule value that was last logged as invalid, so a bad value is
     * logged once and not every minute.
     *
     * @var string|null
     */
    private $_badScheduleLogged = null;
    /**
     * The chunk-index.php child (#2487), or null when there is none:
     * ['proc' => the proc_open() handle, 'stderr' => its stderr pipe (not
     * blocking), 'log' => its log lines (see _chunkIndexLog()), 'node' and
     * 'image' => the ids (image 0 for a sweep), 'buffer' => the start of a
     * stderr line not ended yet, 'job' => the archive job it runs (#2331),
     * or null for the chunk index. The job kinds and what each carries:
     * - 'ingest': 'id' => the imageArchive row, 'imageID' and 'generation'
     *   => int, 'ftppath' and 'serverDir' => string;
     * - 'sweep': 'ftppath' => string;
     * - 'claim' (#2857): 'ftppath' => string;
     * - 'place': 'id' => the imageRestore row, 'ftppath' and 'serverDir'
     *   => string;
     * - 'restore': 'id' => the imageRestore row, 'ftppath' and 'serverDir'
     *   => string].
     *
     * The archive jobs and the chunk index share this one place: at most
     * one child runs on the machine.
     *
     * One child per service, started and not waited for. Not in $procRef:
     * releaseDbWhileIdle() keeps the database connection open while $procRef
     * holds anything, and this child needs no database. Only
     * reapChunkIndex() sets it back to null.
     *
     * @var array|null
     */
    protected $chunkIndexProc = null;

    /** @var array|null Placement and node to pass to the index child record. */
    private $startingIndex = null;

    /** @var array<int, array<int, bool>> Images whose busy files are logged, by node id. */
    private $busyLogged = [];

    /** @var array<int, array<int, string>> Why the pool of an image is unusable, as logged, by node id. */
    private $poolRefused = [];

    /** @var array<int, array<int, array>> Managed placements verified in this pass. */
    private $verifiedPlacements = [];

    /**
     * An exited deployment child whose result has yet to reach the database.
     *
     * @var array|null
     */
    private $deploymentResult = null;
    /**
     * The images whose last chunk-index child failed: node id => image id
     * => true. The choice skips them, so one image that always fails cannot
     * keep the images after it from their index. A pass that finds nothing
     * else to index on the node forgets them, so the next pass tries them
     * again. In memory only: a restart tries them again too.
     *
     * @var array
     */
    protected $chunkIndexFailed = [];
    /**
     * The imageArchive rows whose last ingest child failed: row id => true.
     * The choice skips them until the ftppath has nothing else to ingest,
     * as $chunkIndexFailed does, so one generation that always fails keeps
     * neither the others nor the sweep from their turn. In memory only.
     *
     * @var array
     */
    protected $archiveFailed = [];
    /**
     * The pending folders of rows completed from their .done while the
     * folder was still there: ftppath => [pending path => true]. The next
     * sweep of the ftppath deletes them. In memory only: after a restart the
     * sweep's 24 hour rule for a folder no pending row names deletes them.
     *
     * @var array
     */
    protected $archiveDeletePending = [];
    /**
     * When _archivePoolWaits() last logged each storage pool (#3999): pool ID
     * => unix time. In memory only, one line per ImageArchiveStore::CLAIM_RETRY.
     *
     * @var int[]
     */
    protected $archivePoolLogged = [];
    /**
     * When the last archive-claim child of each ftppath failed (#2857):
     * ftppath => unix time. The claim is not started again before
     * ImageArchiveStore::CLAIM_RETRY has passed, so the log gets one line per
     * hour and not one per pass. In memory only: a restart tries again.
     *
     * @var int[]
     */
    protected $archiveClaimFailed = [];
    /**
     * When the pass last logged the missing .mntcheck of each ftppath
     * (#2857): ftppath => unix time. The line is logged once per
     * ImageArchiveStore::CLAIM_RETRY, not once per pass. In memory only.
     *
     * @var int[]
     */
    protected $archiveMntLogged = [];
    /**
     * The pending folders _archiveLogKept() logged (#3494): path =>
     * true. In memory only, so each is logged once per service run.
     *
     * @var bool[]
     */
    protected $archiveKept = [];
    /**
     * The reasons _poolWaits() logged: "<pool ID> <reason>" => true. In
     * memory only, so each is logged once per service run.
     *
     * @var bool[]
     */
    protected $poolWaits = [];
    /**
     * The archived generations whose manifest _archiveManifests() could not
     * record (#3525): "<image>/<generation>" => true. In memory only, so each
     * is tried and logged once per service run, and cannot keep the others
     * from their turn.
     *
     * @var bool[]
     */
    protected $archiveNoManifest = [];
    /**
     * The inputs of the last archive sweep started per ftppath: ftppath =>
     * [hash of its keep list, hash of its pending folders to delete, hash of
     * its restores to delete, and the unix time when that sweep failed]. A
     * sweep with the same keep list, and no folder to delete or the same
     * ones as last time, has nothing to do, and running it on every pass
     * would keep the chunk index sweep, which comes after it, from ever
     * starting. An ingest that wrote .done or a generation archived forgets
     * it, so the next pass sweeps; an ingest that failed before .done does
     * not. A failed sweep runs again with the same inputs only after
     * ImageArchiveStore::CLAIM_RETRY, so a failure that repeats cannot hold
     * the place. In memory only: a restart sweeps once.
     *
     * @var array
     */
    protected $archiveSwept = [];
    /**
     * How many times this service started the place child of each restore
     * (restore id => count) without a placed result. The child counts its own
     * starts in the result file, but a child that never gets to write there
     * (the write fails, the claim is refused, it dies first) counts nothing,
     * so this stops the restart after PLACE_TRIES. In memory only: a restart
     * of the service counts again.
     *
     * @var int[]
     */
    protected $placeStarts = [];
    /**
     * The key of the store of the last archive job (_archiveStores()), so the
     * stores of one machine take turns.
     *
     * @var string
     */
    private $_archiveLast = '';
    /**
     * The job of the last restore or place child that was reaped, until
     * _restoreFollow() ran the next step of that ftppath. Set by the reap,
     * which does no database work.
     *
     * @var array|null
     */
    protected $restoreFollow = null;
    /**
     * The nodes of this pass with every index current, which are due a
     * sweep: node id => pool id => ['ftppath' => string, 'label' => the label
     * of the log, escaped]. Pool 0 is the node's own folder, and each extra
     * storage pool has its own index (#4000). The sweep starts at the end
     * of the pass, so the sweep of one node never keeps the next node of the
     * same machine from its index child.
     *
     * @var array
     */
    private $_chunkSweepDue = [];
    /**
     * The images of this pass that are in the folder of the master, on one
     * image store (#4248): node id => image id => the root of the store here.
     * The master builds their chunk index, and sweeps that root.
     *
     * @var array<int, array<int, string>>
     */
    private $_ofMaster = [];

    /** @var array<int, array<int, int>> node => image => when to look again at an image that waits for the check of the master */
    private $_waits = [];

    /** @var array<int, int> node => until when its master, which did not answer for a long time, is not asked */
    private $_masterOff = [];

    /** @var int seconds: a question that fails after this time is not asked again for MASTER_OFF */
    protected $slowAnswer = 10;
    /**
     * The node id and the pool id of the last sweep, so the folders and the
     * pools of one machine take turns.
     *
     * @var int[]
     */
    private $_chunkSweepLast = [0, 0];
    /**
     * When _captureSweep() last ran (unix time), 0 for never. In memory only:
     * a restart of the service looks again.
     *
     * @var int
     */
    protected $captureSweepAt = 0;
    /**
     * True once "needs 64-bit PHP" is logged.
     *
     * @var bool
     */
    private $_chunk32Logged = false;
    /**
     * Where to get the services sleeptime
     *
     * @var string
     */
    public static $sleeptime = 'IMAGEVERIFYSLEEPTIME';
    /**
     * Fallback sleep when the globalSetting above is unset.
     *
     * @var int
     */
    public static $sleepdefault = 3600;
    /**
     * Initializes the service.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        // The schedule window starts at service start, not at the first
        // look: the first full pass runs before it, and a schedule minute
        // that falls inside that pass must still fire (#2429).
        $this->_lastScheduleLook = time();
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting(
            [
                'IMAGEVERIFYDEVICEOUTPUT',
                'IMAGEVERIFYLOGFILENAME',
                static::$sleeptime
            ]
        );
        static::$log = self::serviceLogFile('IMAGEVERIFYLOGFILENAME', $log);
        static::$dev = (
            $dev ?
            $dev :
            '/dev/tty7'
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            3600
        );
    }
    /**
     * The regular files of an image folder, by path relative to the folder.
     *
     * A symlink is not followed and is not listed, and a file that resolves
     * outside the folder is skipped. So a link in an image folder cannot make
     * the pass read, or hash, a file elsewhere.
     *
     * @param string $folder The image folder.
     *
     * @return array|null relative path => absolute real path; null when the
     *                    folder, or an entry below it, cannot be read
     */
    public static function walk($folder)
    {
        $root = realpath((string)$folder);
        if (false === $root || !is_dir($root)) {
            return null;
        }
        $files = [];
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $root,
                    \FilesystemIterator::SKIP_DOTS
                )
            );
            foreach ($it as $item) {
                if ($item->isLink() || !$item->isFile()) {
                    // The folder names it and it does not answer, as a mount
                    // that is gone does. A manifest or a result without its
                    // files would be wrong.
                    if (!$item->isLink() && !file_exists($item->getPathname())) {
                        return null;
                    }
                    continue;
                }
                $real = $item->getRealPath();
                if (false === $real
                    || 0 !== strpos($real, $root . DIRECTORY_SEPARATOR)
                ) {
                    continue;
                }
                $files[substr($real, strlen($root) + 1)] = $real;
            }
        } catch (\UnexpectedValueException $e) {
            return null;
        }
        ksort($files, SORT_STRING);
        return $files;
    }
    /**
     * What differs between a manifest and the files of a node.
     *
     * @param array $manifest relative path => ['size', 'sha256']
     * @param array $actual   relative path => ['size', 'sha256']
     *
     * @return array each ['path' => string, 'problem' => string] with problem
     *               missing, size, checksum or extra, in path order
     */
    public static function compare(array $manifest, array $actual)
    {
        $failures = [];
        foreach ($manifest as $path => $want) {
            $path = (string)$path;
            if (!isset($actual[$path])) {
                $failures[] = ['path' => $path, 'problem' => 'missing'];
                continue;
            }
            if ((int)$actual[$path]['size'] !== (int)$want['size']) {
                $failures[] = ['path' => $path, 'problem' => 'size'];
                continue;
            }
            if ($actual[$path]['sha256'] !== $want['sha256']) {
                $failures[] = ['path' => $path, 'problem' => 'checksum'];
            }
        }
        foreach ($actual as $path => $have) {
            if (!isset($manifest[$path])) {
                $failures[] = ['path' => (string)$path, 'problem' => 'extra'];
            }
        }
        usort(
            $failures,
            function ($a, $b) {
                return strcmp($a['path'], $b['path']);
            }
        );
        return $failures;
    }
    /**
     * Verifies one image folder on one node.
     *
     * @param int                      $nodeID    The node's id.
     * @param int                      $imageID   The image's id.
     * @param int                      $generation The image's generation now.
     * @param string                   $folder    The image folder, as the
     *                                            replicator names it: the
     *                                            node's ftppath text joined
     *                                            with the image path. Each
     *                                            hash row is keyed by it.
     * @param string                   $root      The node's ftppath. The
     *                                            folder must resolve below it.
     * @param bool                     $force     True to hash every file again.
     *                                            An administrator's request
     *                                            and the schedule both do.
     * @param bool                     $canBuild  True on the master of the
     *                                            group that holds the newest
     *                                            copy (the primary group when
     *                                            none does).
     * @param object                   $manifests The manifest store: an
     *                                            ImageManifestFileManager.
     * @param callable|null            $isCurrent Answers whether the image is
     *                                            still at $generation. The
     *                                            manifest is not written when
     *                                            it answers false.
     * @param bool                     $baseline  True only for an
     *                                            administrator's REQUESTED pass.
     *                                            Only then is the first
     *                                            manifest of a generation 0
     *                                            image built. A scheduled pass
     *                                            must not baseline a copy that
     *                                            may already be corrupt.
     * @param array                    $nested    The folders of other images
     *                                            in the image folder, relative
     *                                            to it. Replication does not
     *                                            copy their files, nor a kept
     *                                            copy. So these files are not
     *                                            recorded and not compared
     *                                            (Image::insideFolder(),
     *                                            #3549).
     * @param array|null               $imported  ['size', 'mtime'] of the
     *                                            image.wim that the import of
     *                                            this generation read (#3574);
     *                                            [] when none is on record,
     *                                            null for an image with no
     *                                            imported file. The first
     *                                            manifest is made only from
     *                                            that same file.
     * @param string                   $engine    The engine of the image. A
     *                                            WIM image needs an import or
     *                                            the image.json of a capture
     *                                            (WimImport::isUnknown()).
     * @param string                   $noManifest Why no node records a
     *                                            manifest, for the message;
     *                                            '' when one does.
     *
     * @return array state, failures (the compare() list), message; readAt
     *               (the oldest file read time, Verified only); built => true
     *               when this pass wrote the manifest (Verified or Failed
     *               only); superseded => true when the image changed
     *               generation; and final => true when a later look cannot
     *               give another result by itself
     */
    public static function verifyFolder(
        $nodeID,
        $imageID,
        $generation,
        $folder,
        $root,
        $force,
        $canBuild,
        $manifests,
        $isCurrent = null,
        $baseline = false,
        array $nested = [],
        ?array $imported = null,
        string $engine = ImagingEngine::PARTCLONE,
        string $noManifest = ''
    ) {
        // realpath('') is the current directory.
        $realRoot = '' === trim((string)$root) ? false : realpath((string)$root);
        $realFolder = realpath((string)$folder);
        if (false === $realRoot || false === $realFolder) {
            return [
                'state' => ImageIntegrity::UNAVAILABLE,
                'failures' => [],
                'message' => _('The image folder cannot be read on this node.')
            ];
        }
        // A symlinked image folder can lead out of the storage path. The
        // pass would hash, and a recorded manifest would describe, what is
        // not this node's image.
        if (0 !== strpos($realFolder, rtrim($realRoot, '/') . '/')) {
            return [
                'state' => ImageIntegrity::UNAVAILABLE,
                'failures' => [],
                'message' => _('The image folder resolves outside the storage path.')
            ];
        }
        $single = is_file($realFolder);
        $paths = $single && !is_link($folder)
            ? [basename($realFolder) => $realFolder]
            : self::walk($realFolder);
        if (null === $paths) {
            return [
                'state' => ImageIntegrity::UNAVAILABLE,
                'failures' => [],
                'message' => _('The image folder cannot be read on this node.')
            ];
        }
        $isOwn = function ($rel) use ($nested) {
            return null === Image::insideFolder((string)$rel, $nested);
        };
        $paths = array_filter($paths, $isOwn, ARRAY_FILTER_USE_KEY);
        $actual = [];
        $unhashed = 0;
        // The datetime each file was last read. The oldest is when the copy
        // was last read in full, which the validity period counts from.
        $hashedAts = [];
        // The image.wim that was hashed, to compare with $imported.
        $wimFile = null;
        // Read once for the folder: the rate of this verification.
        $readLimit = self::_readLimit();
        foreach ($paths as $rel => $abs) {
            // The row is keyed by the text the replicator builds for the
            // same file, not by the real path (#2429 R3).
            $hash = FileHashCache::hashFor(
                $nodeID,
                $abs,
                $force,
                $single ? $folder : FileHashCache::remoteKey($folder, '', $rel),
                $readLimit
            );
            if (null === $hash) {
                $unhashed++;
                continue;
            }
            $actual[$rel] = [
                'size' => $hash['size'],
                'sha256' => $hash['sha256']
            ];
            if (WimImport::FILE === (string)$rel) {
                $wimFile = ['size' => (int)$hash['size'], 'mtime' => (int)$hash['mtime']];
            }
            if (!empty($hash['hashedAt'])) {
                $hashedAts[] = (string)$hash['hashedAt'];
            }
        }
        // A file with no read time makes the whole copy's read time unknown.
        // The datetimes are Y-m-d H:i:s, so min() orders them.
        $readAt = count($hashedAts) > 0 && count($hashedAts) === count($actual)
            ? min($hashedAts)
            : null;
        // A file that could not be hashed is neither present nor missing, so
        // no result is better than a wrong one.
        if ($unhashed > 0) {
            return [
                'state' => ImageIntegrity::UNAVAILABLE,
                // How many files this pass did read: a scheduled pass that
                // read some is done with them (serveImage() demotes it).
                'read' => count($actual),
                'failures' => [],
                // hashFor() gives null for an unreadable file and for a young
                // one, so the message names both and says how to retry.
                'message' => sprintf(
                    ngettext(
                        '%1$d file could not be hashed. It is unreadable, or it changed in the last %2$d seconds. If the image was just captured or replicated, wait %2$d seconds and verify again.',
                        '%1$d files could not be hashed. They are unreadable, or they changed in the last %2$d seconds. If the image was just captured or replicated, wait %2$d seconds and verify again.',
                        $unhashed
                    ),
                    $unhashed,
                    FileHashCache::YOUNG_SECONDS
                )
            ];
        }
        $has = $manifests->hasGeneration($imageID, $generation);
        // True when this pass wrote the manifest: serveImage() audits it
        // (image.baseline.created, #2429).
        $built = false;
        // One name that the database cannot hold means no manifest, so the
        // result names the file (#3469). It is final: to wait does not help.
        foreach ($has || !$canBuild ? [] : array_keys($actual) as $rel) {
            if (!FileHashManager::storablePath($rel)) {
                return [
                    'state' => ImageIntegrity::UNAVAILABLE,
                    'final' => true,
                    'failures' => [],
                    'message' => sprintf(
                        _('FOG cannot record the file name %s, so it cannot verify this image. Rename or remove the file, and verify again.'),
                        mb_substr(self::shownName((string)$rel), 0, 500)
                    )
                ];
            }
        }
        // Generation 0 was captured before this existed: the first manifest
        // is recorded only when $baseline allows it (see the docblock).
        if (!$has && $canBuild && count($actual) > 0
            && ($generation > 0 || $baseline)
        ) {
            // The pass can be long. A recapture during it makes these hashes
            // the old generation's, so nothing is written for the image.
            if (null !== $isCurrent && !$isCurrent()) {
                return [
                    'state' => ImageIntegrity::NOT_VERIFIED,
                    'failures' => [],
                    'message' => '',
                    'superseded' => true
                ];
            }
            // The index and the applied size are of the file that the import
            // read (#3574). A manifest of another file would let a deploy
            // apply that index of it, after the disk is erased. Only the
            // first manifest asks: later passes compare the SHA-256. Both
            // times are whole seconds of the clock of this node, whatever
            // its time zone is. An import with no file on record, from
            // before this check, counts as changed: a new import costs less
            // than a wrong index. The copy of a new master node can have
            // another time, and it is refused too.
            if (null !== $imported && $imported !== $wimFile) {
                return [
                    'state' => ImageIntegrity::NOT_VERIFIED,
                    'final' => true,
                    'failures' => [],
                    'message' => WimImport::changedText()
                ];
            }
            $refused = self::_refuseUnknownWim($engine, $imported, $actual, $paths);
            if (null !== $refused) {
                return $refused;
            }
            $manifests->replace($imageID, $generation, $actual);
            // A node's report can be refused: then nothing was written, and
            // there is no manifest to compare against.
            $has = $manifests->hasGeneration($imageID, $generation);
            $built = $has;
        }
        // A manifest made before #3549 can name files that are not this
        // image's. It can name nothing else, for a folder with no file of
        // this image. That proves nothing, so it must not read as Verified.
        $manifest = $has
            ? array_filter(
                $manifests->forGeneration($imageID, $generation),
                $isOwn,
                ARRAY_FILTER_USE_KEY
            )
            : [];
        if (!$has || ([] === $manifest && [] === $actual)) {
            return [
                'state' => ImageIntegrity::NOT_VERIFIED,
                'failures' => [],
                'message' => count($actual) > 0
                    ? ('' === $noManifest ? _('There is no manifest yet.') : $noManifest)
                    : _('The image folder holds no files.')
            ];
        }
        // A manifest from before this rule, or of a restore, which sees only
        // the names. The sizes are those of the manifest: a copy with a bad
        // image.wim has failed. When the image.json is not the one of the
        // manifest, compare() says so.
        $capture = $manifest[WimImport::CAPTURE_FILE]['sha256'] ?? null;
        if (null === $capture || $capture === ($actual[WimImport::CAPTURE_FILE]['sha256'] ?? null)) {
            $refused = self::_refuseUnknownWim($engine, $imported, $manifest, $paths);
            if (null !== $refused) {
                return $refused;
            }
        }
        $failures = self::compare($manifest, $actual);
        if (count($failures) < 1) {
            return [
                'state' => ImageIntegrity::VERIFIED,
                'failures' => [],
                'message' => '',
                'readAt' => $readAt,
                'built' => $built
            ];
        }
        return [
            'state' => ImageIntegrity::FAILED,
            'built' => $built,
            'failures' => $failures,
            'message' => sprintf(
                ngettext(
                    '%d problem found.',
                    '%d problems found.',
                    count($failures)
                ),
                count($failures)
            )
        ];
    }
    /**
     * The result for a WIM image that FOG did not capture or import (#3619).
     *
     * @param string     $engine   The engine of the image.
     * @param array|null $imported See verifyFolder().
     * @param array      $files    The files, relative path => ['size', ...].
     * @param string[]   $paths    Relative path => the path on this node.
     *
     * @return array|null as verifyFolder(); null when there is no objection
     */
    private static function _refuseUnknownWim(string $engine, ?array $imported, array $files, array $paths): ?array
    {
        $size = $files[WimImport::CAPTURE_FILE]['size'] ?? null;
        $text = '';
        // An import has an index on record, and no image.json of its own.
        // Text that is too long is not the file of a capture.
        if (ImagingEngine::WIM === $engine && null === $imported
            && null !== $size && $size <= WimImport::CAPTURE_MAX
        ) {
            $text = @file_get_contents($paths[WimImport::CAPTURE_FILE], false, null, 0, WimImport::CAPTURE_MAX);
            if (false === $text || strlen($text) !== (int)$size) {
                return [
                    'state' => ImageIntegrity::UNAVAILABLE,
                    // The files were hashed, as in verifyFolder().
                    'read' => count($files),
                    'failures' => [],
                    'message' => _('The image.json of this image cannot be read on this node.')
                ];
            }
        }
        if (!WimImport::isUnknown($engine, null === $imported ? 0 : 1, $files, $text)) {
            return null;
        }
        return [
            'state' => ImageIntegrity::NOT_VERIFIED,
            'final' => true,
            'failures' => [],
            'message' => WimImport::unknownText()
        ];
    }
    /**
     * The enabled storage nodes this machine is, masters or not. Protected so
     * a test of the look can stand in for the DNS and the node table, as it
     * can for _verifyImage().
     *
     * @throws \Exception When this machine is a node, but none of its records
     *                    can be used.
     *
     * @return array the node objects
     */
    protected function _myNodes()
    {
        $nodes = [];
        $unusable = [];
        foreach (self::ownNodeIDs() as $id) {
            $StorageNode = self::storageNodeItem($id, $why);
            if (!$StorageNode) {
                if (null !== $why) {
                    $unusable[] = $why;
                }
                continue;
            }
            $nodes[] = $StorageNode;
        }
        if (count($nodes) < 1 && count($unusable) > 0) {
            throw new \Exception(' | ' . implode(' ', $unusable));
        }
        return $nodes;
    }
    /**
     * The folder of an image on a node, as the replicator names it.
     *
     * The image path is one relative name, as the capture and the replicator
     * treat it. A path that climbs out of the node's folder is refused. The
     * text is the node's ftppath joined with the image path
     * (FOGService::replicateItems()): every hash row is keyed by it.
     *
     * @param string $ftppath   The node's ftppath.
     * @param string $imagePath The image's path.
     *
     * @return string|null The folder text; null for a path that is empty or
     *                     holds a ".." part
     */
    public static function imageFolder($ftppath, $imagePath)
    {
        $imagePath = trim((string)$imagePath, '/');
        if ('' === $imagePath
            || in_array('..', explode('/', $imagePath), true)
        ) {
            return null;
        }
        return FileHashCache::remoteKey($ftppath, $imagePath);
    }
    /**
     * Hashes one snapin file of a node and stores its row (#2429).
     *
     * The replicator on the master looks the row up by the same key
     * (FileHashCache::remoteKey()), so a snapin over 10 MiB is compared in
     * full. No manifest and no verification row: the hash row is all.
     *
     * Same safety as the replicator's rules for a snapin: the snapin path and
     * the file name pass SyncPathRules, the file is no symlink, and its real
     * path is the snapin path's real path joined with the name. A file
     * younger than FileHashCache::YOUNG_SECONDS is left for the next pass.
     *
     * @param int    $nodeID     The node's id.
     * @param string $snapinpath The node's snapinpath.
     * @param string $file       The snapin's file name.
     *
     * @return int 1 when a row is stored or current, else 0
     */
    public static function hashSnapin($nodeID, $snapinpath, $file)
    {
        $file = (string)$file;
        $realBase = realpath((string)$snapinpath);
        if (false === $realBase
            || null !== SyncPathRules::snapinBaseRefusal($realBase)
            || null !== SyncPathRules::snapinFileRefusal($file)
        ) {
            return 0;
        }
        $full = rtrim($realBase, '/') . '/' . $file;
        if (is_link($full) || !is_file($full) || realpath($full) !== $full) {
            return 0;
        }
        $hash = FileHashCache::hashFor(
            $nodeID,
            $full,
            false,
            FileHashCache::remoteKey($realBase, $file),
            self::_readLimit()
        );
        return null === $hash ? 0 : 1;
    }
    /**
     * Hashes every file of one Storage Sync item on a node and stores the
     * rows (#2429).
     *
     * The listing is the replicator's own (FOGService::syncLocalFiles()), so
     * the two agree on what a sync item holds: no symlink, and nothing the
     * item excludes. The key of each row is built from the real path of the
     * node's ftppath, which is the text the master gets from the target's FTP
     * server (realDir()). That holds while the FTP server is not chrooted. A
     * chrooted server shows the master another base, and the rows are not
     * found: the compare stays "not yet confirmed", as it was.
     *
     * @param int    $nodeID  The node's id.
     * @param string $ftppath The node's ftppath.
     * @param string $path    The sync item's path, relative to the ftppath.
     * @param callable|null $afterFile fn() run after each file: a folder can
     *                                 take hours.
     *
     * @return int How many files have a row now
     */
    public static function hashSyncItem($nodeID, $ftppath, $path, ?callable $afterFile = null)
    {
        $realBase = realpath((string)$ftppath);
        if (false === $realBase) {
            return 0;
        }
        try {
            $item = SyncPathRules::normalize((string)$path);
        } catch (\InvalidArgumentException $e) {
            // The replicator refuses this item by the same rule and logs it,
            // so nothing compares these files.
            return 0;
        }
        if ($item !== (string)$path
            || null !== SyncPathRules::fullPathRefusal($realBase, $item)
        ) {
            return 0;
        }
        $root = rtrim($realBase, '/') . '/' . $item;
        if (is_link($root) || !is_dir($root) || realpath($root) !== $root) {
            return 0;
        }
        $count = 0;
        foreach (self::syncLocalFiles($root) as $abs) {
            $real = realpath($abs);
            if (false === $real || 0 !== strpos($real, $root . '/')) {
                continue;
            }
            $hash = FileHashCache::hashFor(
                $nodeID,
                $real,
                false,
                FileHashCache::remoteKey(
                    $realBase,
                    $item,
                    substr($real, strlen($root) + 1)
                ),
                self::_readLimit()
            );
            if (null !== $hash) {
                $count++;
            }
            if (null !== $afterFile) {
                $afterFile();
            }
        }
        return $count;
    }
    /**
     * The read rate of one verification, from IMAGEVERIFYREADLIMIT.
     *
     * Only this service's hashing is limited. The replicator's whole-file
     * compare reads through FileHashCache::hashFor() with no limit.
     *
     * @return int MiB per second; 0 for no limit.
     */
    private static function _readLimit()
    {
        return max(0, (int)self::getSetting('IMAGEVERIFYREADLIMIT'));
    }
    /**
     * The repair window (#2429): one full pass interval, in seconds.
     *
     * @return int
     */
    private static function _repairWindowSeconds()
    {
        return (int)self::getSetting(static::$sleeptime)
            ?: static::$sleepdefault;
    }
    /**
     * The generation of an image now, read from the database.
     *
     * @param int $imageID The image.
     *
     * @return int
     */
    public static function currentGeneration($imageID)
    {
        $gen = Route::getIds('image', ['id' => (int)$imageID], 'generation');
        return (int)array_shift($gen);
    }
    /**
     * Looks, while the service waits for its next full pass, for a verify an
     * administrator requested or a due mark, and serves only those images.
     *
     * run() calls waitUntilDue() every few seconds between passes. The
     * full pass is IMAGEVERIFYSLEEPTIME apart, an hour by default, and a
     * request would otherwise wait that long. In the usual case a look is one
     * anyRequested() query. Only an open request makes it read the nodes. No
     * new setting: REQUEST_TICK is fixed.
     *
     * @param \DateTime $nextrun When the next full pass is due.
     *
     * @return void
     */
    protected function waitUntilDue($nextrun)
    {
        // Reap without blocking. Only a due deployment or restore follow-up
        // can start a child between full passes.
        $this->reapChunkIndex();
        // A restore or place child that ended: its next step runs now, not
        // a pass from now (S3). Still one child at a time.
        $this->_restoreFollow();
        parent::waitUntilDue($nextrun);
        if (time() < $this->_nextRequestTick) {
            return;
        }
        $this->_nextRequestTick = time() + self::REQUEST_TICK;
        // The wait released the database connection; the look needs it.
        $this->waitDbReady();
        try {
            $nodes = $this->_myNodes();
            $this->_checkDeployments($nodes);
            // First the schedule, so a minute that came due is served by this
            // same look.
            $this->_markSchedule();
            // Before the images: one of them can take hours to read.
            $this->_hashSyncNow($nodes);
            $this->_serveRequests();
            $this->serveReplicaHashes();
        } catch (\Throwable $e) {
            self::outall(sprintf(' * %s', $e->getMessage()));
        }
        $this->releaseDbWhileIdle();
    }
    /**
     * The window of one schedule look: (since, until].
     *
     * The first look covers the last 60 seconds. After that the window starts
     * where the last one ended, so every matching minute is seen exactly once.
     * A window longer than SCHEDULE_CATCH_UP (7 days) is cut short. Within it
     * the window is as long as the look was late, and the schedule fires at
     * most once for the look, however many minutes it holds.
     *
     * @param int|null $last The end of the last window; null for the first.
     * @param int      $now  The end of this window.
     *
     * @return int[] [since, until]
     */
    public static function scheduleWindow($last, $now)
    {
        if (null === $last) {
            return [$now - self::REQUEST_TICK, $now];
        }
        return [max((int)$last, $now - self::SCHEDULE_CATCH_UP), $now];
    }
    /**
     * Did a minute of the schedule fall in the window?
     *
     * @param string $cron  IMAGEVERIFYSCHEDULE, already through
     *                      ImageIntegrity::normalizeSchedule(); not empty.
     * @param int    $since The window start (exclusive).
     * @param int    $until The window end (inclusive).
     *
     * @return bool
     */
    public static function scheduleFired($cron, $since, $until)
    {
        $f = explode(' ', trim((string)$cron));
        return (new Timer($f[0], $f[1], $f[2], $f[3], $f[4]))
            ->shouldRunNow($since, $until);
    }
    /**
     * Marks this machine's nodes for a full re-read when the schedule is due.
     *
     * IMAGEVERIFYSCHEDULE is a cron value. Each node's own service looks in its
     * 60 second tick, and sets the durable SCHEDULED flag on its own nodes'
     * images (markScheduled()). The flag survives a restart and the next look
     * serves it. An empty value is off. An invalid value is also off, and is
     * logged once for each distinct value: the settings page refuses one, so
     * it comes from the REST API or a hand edit.
     *
     * @return void
     */
    private function _markSchedule()
    {
        $now = time();
        list($since, $until) = self::scheduleWindow(
            $this->_lastScheduleLook,
            $now
        );
        // Set before anything can return: a value turned on later must not
        // fire for minutes that passed while it was off.
        $this->_lastScheduleLook = $now;
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1) {
            return;
        }
        $value = (string)self::getSetting('IMAGEVERIFYSCHEDULE');
        try {
            $cron = ImageIntegrity::normalizeSchedule($value);
        } catch (\Exception $e) {
            if ($this->_badScheduleLogged !== $value) {
                $this->_badScheduleLogged = $value;
                self::outall(
                    sprintf(
                        ' * %s: %s',
                        _('The image verification schedule is not valid and is off'),
                        $e->getMessage()
                    )
                );
            }
            return;
        }
        if ('' === $cron || !self::scheduleFired($cron, $since, $until)) {
            return;
        }
        $ids = [];
        foreach ($this->_myNodes() as $StorageNode) {
            $ids[] = (int)$StorageNode->id;
        }
        if (count($ids) < 1) {
            return;
        }
        (new ImageVerificationManager())->markScheduled($ids);
        self::outall(
            sprintf(' * %s', _('The image verification schedule is due'))
        );
    }
    /**
     * Verifies the images that have a request on a node this machine is.
     * Protected so a test can count the looks.
     *
     * @return void
     */
    protected function _serveRequests()
    {
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1) {
            return;
        }
        $verifications = new ImageVerificationManager();
        // A due flag is work for one full pass interval; after that the full
        // pass serves the image, or nothing does and the flag is inert.
        // run() falls back to $sleepdefault when the setting is 0 or unset;
        // the window must use the same interval, or no due flag is work.
        $dueSeconds = (int)self::getSetting(static::$sleeptime)
            ?: static::$sleepdefault;
        // The usual look finds nothing, so it must not resolve every node's
        // address to learn that.
        if (!$verifications->anyRequested($dueSeconds)) {
            return;
        }
        foreach ($this->_myNodes() as $StorageNode) {
            $this->serveNodeRequests($verifications, $StorageNode, $dueSeconds);
        }
    }
    /**
     * Serves the open requests of one node, one image at a time.
     *
     * The list is read again after every image. A scheduled re-read of a
     * hundred images takes hours, and an administrator's Verify (flag 1) that
     * arrives meanwhile is first in the next read, so it waits for one image
     * and not for the whole list. An image is served once for each look: a
     * flag that stays (a young file kept for a retry) does not make the look
     * loop on it. Protected so a test of the look can drive it.
     *
     * @param object $verifications The ImageVerificationManager.
     * @param object $StorageNode   The node this machine is.
     * @param int    $dueSeconds    See ImageVerificationManager::anyRequested().
     *
     * @return void
     */
    protected function serveNodeRequests($verifications, $StorageNode, $dueSeconds)
    {
        /** @var array<int, int> $served image id => times this look served it */
        $served = [];
        /** @var array<int, bool> $disabled a disabled image: never served */
        $disabled = [];
        for (;;) {
            // The requests of an administrator are first in the list. After one
            // served image without such a request, no later one has it.
            $isPast = false;
            // The manager's order is the order to serve: an administrator's
            // request, then the scheduled ones, then the due ones.
            $ids = array_values(
                array_filter(
                    $verifications->requestedImageIDs(
                        (int)$StorageNode->id,
                        $dueSeconds
                    ),
                    function ($id) use ($served, $disabled, $verifications, $StorageNode, &$isPast) {
                        if (isset($disabled[(int)$id])) {
                            return false;
                        }
                        $isWaiting = ($this->_waits[(int)$StorageNode->id][(int)$id] ?? 0) > time();
                        if (!$isWaiting && !isset($served[(int)$id])) {
                            return true;
                        }
                        // An image served in this look comes back once, when
                        // its flag is REQUESTED: an administrator's Verify
                        // pressed since, or a request the pass could not
                        // serve (a capture running). A second serve is the
                        // last; the rest waits for the next look, not a loop.
                        if ($isPast || ($served[(int)$id] ?? 0) >= self::MAX_SERVES_PER_LOOK) {
                            return false;
                        }
                        $isPast = ImageIntegrity::REQUESTED !== (int)$verifications
                            ->requestedFlag((int)$id, (int)$StorageNode->id);
                        return !$isPast;
                    }
                )
            );
            if (count($ids) < 1) {
                return;
            }
            // A disabled image is not verified by the full pass either. The
            // enabled ids come back in id order, so the first of $ids that
            // is enabled is the next to serve.
            $enabled = $this->enabledImageIDs($ids);
            $next = null;
            foreach ($ids as $id) {
                if (in_array((int)$id, $enabled, true)) {
                    $next = (int)$id;
                    break;
                }
                $disabled[(int)$id] = true;
            }
            if (null === $next) {
                return;
            }
            $served[$next] = ($served[$next] ?? 0) + 1;
            if (false === $this->_verifyImage($StorageNode, $next, true)) {
                // An error is not tried again in this look.
                $served[$next] = self::MAX_SERVES_PER_LOOK;
            }
            $this->serveReplicaHashes();
            $this->lookForDeploys();
        }
    }
    /**
     * Looks for a waiting deploy of an archived generation between two images
     * or two files of a long loop, at most once for each REQUEST_TICK (#4367).
     *
     * A preparation that ends within DEPLOY_WAIT is recorded here, and the
     * next waiting deploy starts. Without the wait, a computer would stay at
     * "preparing" until the next image is read, and that can take hours.
     * Restores do not move on here: a queue of them would take the one child
     * place before a deploy gets it.
     *
     * @return void
     */
    protected function lookForDeploys(): void
    {
        if (time() < $this->_nextDeployTick) {
            return;
        }
        $until = time() + self::DEPLOY_WAIT;
        try {
            do {
                // The server can end the connection during a long read. Then
                // each read here is empty, and that looks like "no deploy
                // waits": a preparation that runs would be stopped.
                self::$DB->ping();
                $this->waitDbReady();
                // All nodes: a deploy can wait on any of them.
                $nodes = $this->_myNodes();
                if (!$nodes) {
                    break;
                }
                $this->_checkDeployments($nodes);
                if (null !== $this->deploymentResult) {
                    // Not recorded, because of an error: the next look tries.
                    break;
                }
                // Ask again each REQUEST_TICK: a deploy can be canceled.
                $next = time() + self::REQUEST_TICK;
                while ($this->_childNeedsReap() && time() < $next) {
                    usleep(250000);
                    $this->reapChunkIndex();
                }
            } while (null !== $this->deploymentResult
                || ($this->_childNeedsReap() && time() < $until));
        } catch (\Throwable $e) {
            // The loop that called must still run to its end.
            self::outall(sprintf(' * %s', addcslashes($e->getMessage(), "\0..\37\177")));
        }
        $this->_nextDeployTick = time() + self::REQUEST_TICK;
    }
    /**
     * Is the running child one that must not be left until the next image?
     *
     * A deploy preparation, or an index child for which this process holds
     * the lock of the image files: a capture of that image would find it busy.
     *
     * @return bool
     */
    private function _childNeedsReap(): bool
    {
        $child = $this->chunkIndexProc;
        return null !== $child
            && ('deploy-prepare' === ($child['job']['kind'] ?? null)
                || null !== ($child['free'] ?? null));
    }
    /**
     * Hashes the replica files that the master of a group waits for (ADR 0063,
     * D15). Also between two images: a pass over many images takes hours, and
     * the master sends nothing meanwhile. Protected so a test can count it.
     *
     * @return void
     */
    protected function serveReplicaHashes()
    {
        try {
            $errors = ReplicaFileHash::process(self::_readLimit(), ReplicaFileHash::directory());
        } catch (\Throwable $e) {
            $errors = [$e->getMessage()];
        }
        foreach ($errors as $error) {
            self::outall(
                ' | ' . sprintf(
                    _('Could not hash a replica file for the master: %s'),
                    addcslashes($error, "\0..\37\177")
                )
            );
        }
    }
    /**
     * Which of these images are enabled. Protected so a test of the look can
     * stand in for the images table.
     *
     * @param int[] $ids The image ids.
     *
     * @return int[]
     */
    protected function enabledImageIDs(array $ids)
    {
        return array_map(
            'intval',
            (array)Route::getIds('image', ['id' => $ids, 'isEnabled' => 1])
        );
    }
    /**
     * One pass over every node this machine is.
     *
     * @return void
     */
    private function _commonOutput()
    {
        try {
            $this->serveReplicaHashes();
            // Re-read every pass: a daemon must notice the setting being
            // turned off without needing a restart.
            if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1) {
                throw new \Exception(
                    _(' * Image verification is globally disabled')
                );
            }
            $nodes = $this->_myNodes();
            if (count($nodes) < 1) {
                throw new \Exception(_(' | This is not a storage node'));
            }
            $this->_chunkSweepDue = [];
            $this->_checkDeployments($nodes);
            // After the deployments, which must not wait for a delete, and
            // before the images, which can take hours to read.
            $this->_captureSweep($nodes);
            foreach ($nodes as $StorageNode) {
                $this->_verifyNode($StorageNode);
            }
            // The archive tier (#2331), before the index sweep: that sweep
            // can take the child's place at the end of every pass, so an
            // archive step after it would never start.
            $this->_archivePass($nodes);
            // After every node's index child had its chance (#2487).
            $this->_chunkIndexSweep();
            self::outall(
                sprintf(
                    ' * %s.',
                    _('Completed')
                )
            );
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
     * Deletes the files that failed HTTPS captures left in the stores and the
     * storage pools of this machine, once a day.
     *
     * CaptureLeftovers judges what is on the disk. This side asks for the
     * tasks, and asks again just before each delete: a capture has a queued
     * task before it writes, so one that starts meanwhile is seen. A read that
     * fails ends the sweep of this day. dev/<MAC> of the NFS captures is not
     * looked at.
     *
     * @param array $nodes The node objects this machine is.
     *
     * @return void
     */
    private function _captureSweep(array $nodes): void
    {
        if (time() - $this->captureSweepAt < 86400) {
            return;
        }
        $this->captureSweepAt = time();
        try {
            $nodeIDs = [];
            $own = [];
            foreach ($nodes as $node) {
                $nodeIDs[] = (int)$node->id;
                $root = rtrim((string)$node->ftppath, '/');
                if ('' !== $root) {
                    $own[$root] = [];
                }
            }
            $inUse = $this->captureFoldersInUse();
            // A folder that is a pool too gets the stricter check of the pool.
            foreach (StoragePaths::archivePools($nodeIDs)['extra'] + $own as $root => $pools) {
                $this->_captureSweepStore((string)$root, $pools, $inUse);
            }
        } catch (\Throwable $e) {
            self::outall(sprintf(
                ' * %s: %s',
                _('Old files of failed captures are not deleted now'),
                addcslashes($e->getMessage(), "\0..\37\177")
            ));
        }
    }
    /**
     * _captureSweep() in one store.
     *
     * @param string          $root  The store.
     * @param array<int, int> $pools Pool ID => node ID of the pools there; empty
     *                               for the own folder of a node.
     * @param array           $inUse From captureFoldersInUse().
     *
     * @throws \Throwable when a read of the database fails
     *
     * @return void
     */
    private function _captureSweepStore(string $root, array $pools, array $inUse): void
    {
        $shown = addcslashes($root, "\0..\37\177");
        $uuid = null;
        clearstatcache(true);
        foreach ($pools as $poolID => $nodeID) {
            try {
                // The recorded disk of the pool must be the one mounted there.
                $uuid = StoragePaths::archiveStore($nodeID, $poolID, true, true)['uuid'];
                break;
            } catch (\PDOException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                self::outall(sprintf(
                    ' * %s: %s',
                    sprintf(_('Old files of failed captures are not looked for in %s'), $shown),
                    addcslashes($e->getMessage(), "\0..\37\177")
                ));
            }
        }
        if ($pools && null === $uuid) {
            return;
        }
        if (!CaptureLeftovers::isMounted($root)) {
            self::outall(sprintf(
                ' * %s: %s',
                sprintf(_('Old files of failed captures are not looked for in %s'), $shown),
                _('no .mntcheck file (is the storage mounted?)')
            ));
            return;
        }
        $names = CaptureLeftovers::names($root);
        if (null === $names) {
            self::outall(sprintf(
                ' * %s',
                sprintf(_('The capture folder %s cannot be read'), $shown . '/' . CaptureLeftovers::STAGING)
            ));
            return;
        }
        foreach ($names as $name) {
            if (isset($inUse[$name])) {
                continue;
            }
            $path = $shown . '/' . CaptureLeftovers::STAGING . '/' . addcslashes($name, "\0..\37\177");
            $facts = CaptureLeftovers::look($root, $name);
            if (CaptureLeftovers::OTHER_CONTENT === $facts['why']) {
                self::outall(sprintf(
                    ' * %s',
                    sprintf(_('The capture folder %s stays: it holds something that is not a regular file'), $path)
                ));
            } elseif (CaptureLeftovers::UNREADABLE === $facts['why']) {
                self::outall(sprintf(' * %s', sprintf(_('The capture folder %s cannot be read'), $path)));
            }
            if ('' !== $facts['why']) {
                continue;
            }
            $host = self::_captureHost($name);
            if (isset($this->captureFoldersInUse()[$name])) {
                continue;
            }
            $why = $this->_captureDrop($root, $name, $uuid);
            // Many old folders take time. The next one is looked at after this.
            $this->serveReplicaHashes();
            if ('' !== $why) {
                self::outall(sprintf(
                    ' * %s: %s',
                    sprintf(_('The capture folder %s was not deleted'), $path),
                    addcslashes($why, "\0..\37\177")
                ));
                continue;
            }
            self::outall(sprintf(
                ' * %s',
                sprintf(
                    _('Deleted the files of a failed capture: MAC %1$s, host %2$s, %3$d files, %4$s, %5$d days old'),
                    implode(':', str_split($name, 2)),
                    '' === $host ? _('unknown') : addcslashes($host, "\0..\37\177"),
                    count($facts['files']),
                    self::formatByteSize($facts['size']),
                    intdiv($facts['age'], 86400)
                )
            ));
        }
    }
    /**
     * The folder names that a live capture task can write to: every MAC of its
     * host, and the MAC of a task that has no host.
     *
     * Plain SQL through link(): PDODB::query() hides an error, and a list that
     * is empty by mistake would let a running upload go. Protected so a test
     * can act between the two reads.
     *
     * @throws \Throwable when a read fails
     *
     * @return array<string, true>
     */
    protected function captureFoldersInUse(): array
    {
        $types = TaskType::captureIDs(TaskType::OR_THROW);
        $states = TaskState::getLiveStates();
        $marks = static function (array $ids): string {
            return implode(',', array_fill(0, count($ids), '?'));
        };
        $tasks = self::$DB->link()->prepare(
            'SELECT `taskMAC`, `hmMAC` FROM `tasks` LEFT JOIN `hostMAC` ON `hmHostID` = `taskHostID`'
            . ' WHERE `taskTypeID` IN (' . $marks($types) . ') AND `taskStateID` IN (' . $marks($states) . ')'
        );
        $tasks->execute(array_merge($types, $states));
        $inUse = [];
        foreach ($tasks->fetchAll(\PDO::FETCH_NUM) as $macs) {
            foreach ($macs as $mac) {
                $inUse[UploadToken::macDir((string)$mac)] = true;
            }
        }
        return $inUse;
    }
    /**
     * The name of the host that has a MAC now, for the log only: nothing is
     * decided by it. So SQL takes the separators out, as UploadToken::macDir()
     * does, and the MACs of every host are not read here.
     *
     * @param string $name The folder name: the MAC with no separators.
     *
     * @return string '' when no host has it
     */
    private static function _captureHost(string $name): string
    {
        $host = self::$DB->link()->prepare(
            'SELECT `hostName` FROM `hosts` INNER JOIN `hostMAC` ON `hmHostID` = `hostID`'
            . " WHERE REPLACE(REPLACE(REPLACE(`hmMAC`, ':', ''), '-', ''), '.', '') = ?"
        );
        $host->execute([$name]);
        return (string)($host->fetchAll(\PDO::FETCH_COLUMN)[0] ?? '');
    }
    /**
     * Deletes one folder as the storage account, never as root, and waits for
     * it: the task list that allows the delete must not get old in a queue.
     *
     * It does not take the one child place of startChunkIndex(), which an
     * archive job can hold for hours.
     *
     * @param string      $root The store.
     * @param string      $name The folder name.
     * @param string|null $uuid The recorded filesystem of a storage pool.
     *
     * @return string '' when the folder is gone, else why it is not
     */
    private function _captureDrop(string $root, string $name, ?string $uuid): string
    {
        $launch = self::_chunkIndexLaunch($root, ['capture-drop', $name], $uuid);
        if ('' !== $launch['refusal']) {
            return 'account' === $launch['refusal'] ? _('no storage account') : _('the delete could not start');
        }
        $proc = proc_open(
            $launch['cmd'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $launch['env']
        );
        if (!is_resource($proc)) {
            return _('the delete could not start');
        }
        $why = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        proc_close($proc);
        // The daemon can reap the child first, so the exit status is no proof.
        // Neither is a folder that is gone alone: the disk can be gone too.
        clearstatcache();
        if ('' === $why && false !== @lstat($root . '/' . CaptureLeftovers::STAGING . '/' . $name)) {
            $why = _('the delete did not end');
        }
        return $why;
    }
    /**
     * Verifies every image associated with one node's group.
     *
     * @param object $StorageNode The node this machine is.
     *
     * @return void
     */
    private function _verifyNode($StorageNode)
    {
        self::outall(
            sprintf(
                ' * %s.',
                _('Starting Image Verification Service')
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
        $assocIDs = (array)Route::getIds(
            'imageassociation',
            ['storagegroupID' => $StorageNode->storagegroupID],
            'imageID'
        );
        $imageIDs = count($assocIDs) < 1 ? [] : (array)Route::getIds(
            'image',
            ['id' => $assocIDs, 'isEnabled' => 1]
        );
        if (count($imageIDs) < 1) {
            self::outall(
                sprintf(
                    ' * %s.',
                    _('No images associated with this group')
                )
            );
        }
        unset($this->verifiedPlacements[(int)$StorageNode->id], $this->_ofMaster[(int)$StorageNode->id]);
        $this->verifyImages($StorageNode, $imageIDs);
        // After the loop, and only from the full pass: never from
        // serveImage(), _verifyImage() or the 60 second look (#2487).
        $this->_chunkIndexNode($StorageNode, $imageIDs);
        $this->_hashItemFiles($StorageNode);
    }
    /**
     * Verifies the images of a full pass, and between two of them serves the
     * open requests.
     *
     * A pass over many images takes hours. An administrator's Verify, or the
     * mark of a capture that just finished, must not wait for its end. Nor must
     * a deploy of an archived generation: see lookForDeploys(). At most one
     * look for each REQUEST_TICK, as between the passes. Protected so a test
     * can drive it.
     *
     * @param object $StorageNode The node this machine is.
     * @param array  $imageIDs    The images.
     *
     * @return void
     */
    protected function verifyImages($StorageNode, array $imageIDs)
    {
        foreach ($imageIDs as $imageID) {
            $this->_verifyImage($StorageNode, (int)$imageID);
            $this->serveReplicaHashes();
            $this->lookForDeploys();
            if (time() >= $this->_nextRequestTick) {
                $this->_nextRequestTick = time() + self::REQUEST_TICK;
                try {
                    $this->_serveRequests();
                } catch (\Throwable $e) {
                    // The rest of the pass must still run.
                    self::outall(sprintf(' * %s', $e->getMessage()));
                }
            }
        }
    }
    /**
     * Starts the next chunk-index child for one node, if one is due (#2487).
     *
     * Off unless IMAGECHUNKINDEX is 1. The child runs in the background, as
     * the storage account, outside the IMAGEVERIFYMAXJOBS slots: a 27 GB
     * image takes about 15 minutes, and the 60 second look must keep serving
     * requests meanwhile. While a child runs, nothing starts. Otherwise the
     * first qualifying image, by id, with a missing or stale index gets one
     * child; when there is none, the node is due a sweep, which
     * _chunkIndexSweep() starts at the end of the pass.
     *
     * @param object $StorageNode The node this machine is.
     * @param array  $imageIDs    The enabled images of the node's group.
     *
     * @return void
     */
    private function _chunkIndexNode($StorageNode, array $imageIDs)
    {
        if ((int)self::getSetting('IMAGECHUNKINDEX') < 1) {
            return;
        }
        if (!ImageChunker::isSupported()) {
            if (!$this->_chunk32Logged) {
                $this->_chunk32Logged = true;
                self::outall(sprintf(' * %s', _('Chunk index needs 64-bit PHP')));
            }
            return;
        }
        // A child that ended during the pass frees its place first.
        $this->reapChunkIndex();
        if (null !== $this->chunkIndexProc) {
            return;
        }
        $nodeID = (int)$StorageNode->id;
        $ftppath = (string)$StorageNode->ftppath;
        // A name can hold a control character, which would forge a log line.
        $nodeLabel = addcslashes(
            self::_nodeLabel((string)$StorageNode->name, $nodeID),
            "\0..\37\177"
        );
        $deferred = false;
        foreach ($this->chunkIndexImages($nodeID, $imageIDs) as $imageID => $candidate) {
            $path = $candidate['path'];
            $imageID = (int)$imageID;
            if (isset($this->_ofMaster[$nodeID][$imageID])) {
                continue;
            }
            $placement = $this->imageWorkPlacement(new Image($imageID), $StorageNode);
            if (null === $placement
                || $path !== $placement['path']
                || $candidate['generation'] !== $placement['generation']
            ) {
                // The sweep of the own folder reads the legacy root only, so
                // an image with a pool of its own does not stop it.
                $deferred = $deferred || !StoragePaths::isAssigned($imageID, $nodeID);
                continue;
            }
            if ($placement['managed'] && $placement !== ($this->verifiedPlacements[$nodeID][$imageID] ?? null)) {
                continue;
            }
            $target = self::chunkIndexTarget(
                $placement['root'],
                [$imageID => $path],
                array_column(Image::foldersInside($path, $imageID), 'below')
            );
            if (null === $target) {
                continue;
            }
            // The child asks for the placement again before each read, and the
            // image files are locked only while an index is put in place.
            $this->startingIndex = ['placement' => $placement, 'node' => $StorageNode];
            try {
                $this->startChunkIndex(
                    $placement['root'],
                    array_merge(['index-checked', $target['path']], $target['files']),
                    self::_chunkIndexLog($nodeLabel, addcslashes($target['path'], "\0..\37\177"), $imageID),
                    $nodeID,
                    $imageID,
                    null,
                    null,
                    $placement['uuid']
                );
            } finally {
                $this->startingIndex = null;
            }
            return;
        }
        // The sweep of the own folder only knows the legacy root, and an
        // unresolved placement does not prove that root is due. A pool keeps
        // its index in its own root, which has a sweep of its own (#4000).
        unset($this->chunkIndexFailed[$nodeID]);
        $ofMaster = $this->_ofMaster[$nodeID] ?? [];
        if (!$deferred && !in_array(rtrim($ftppath, '/'), $ofMaster, true)) {
            $this->_chunkSweepDue[$nodeID][0] = [
                'ftppath' => $ftppath,
                'label' => $nodeLabel
            ];
        }
        // An error here must not stop the rest of the pass.
        try {
            foreach (StoragePaths::archivePools([$nodeID])['extra'] as $root => $pools) {
                if (in_array(rtrim((string)$root, '/'), $ofMaster, true)) {
                    continue;
                }
                foreach (array_keys($pools) as $poolID) {
                    $this->_chunkSweepDue[$nodeID][$poolID] = [
                        'ftppath' => (string)$root,
                        'label' => $nodeLabel . ', ' . addcslashes((string)$root, "\0..\37\177")
                    ];
                }
            }
        } catch (\Throwable $error) {
            self::outall(sprintf(
                ' * %s: %s',
                _('Chunk index sweep of the storage pools skipped'),
                addcslashes($error->getMessage(), "\0..\37\177")
            ));
        }
    }
    /**
     * Starts one sweep at the end of a full pass (#2487): for a node of this
     * pass with every index current, and only when no child runs. The own
     * folders and the storage pools of one machine take turns, by node id and
     * pool id. A pool that cannot be used now gives its turn to the next one.
     *
     * @return void
     */
    private function _chunkIndexSweep()
    {
        $due = $this->_chunkSweepDue;
        $this->_chunkSweepDue = [];
        if (count($due) < 1
            || (int)self::getSetting('IMAGECHUNKINDEX') < 1
        ) {
            return;
        }
        $this->reapChunkIndex();
        if (null !== $this->chunkIndexProc) {
            return;
        }
        $turns = [];
        foreach ($due as $nodeID => $stores) {
            foreach ($stores as $poolID => $store) {
                $turns[] = ['id' => [(int)$nodeID, (int)$poolID]] + $store;
            }
        }
        // Those after the last one come first.
        $last = $this->_chunkSweepLast;
        usort($turns, static function (array $a, array $b) use ($last): int {
            return [$a['id'] <= $last, $a['id']] <=> [$b['id'] <= $last, $b['id']];
        });
        foreach ($turns as $turn) {
            [$nodeID, $poolID] = $turn['id'];
            $uuid = null;
            if ($poolID > 0) {
                // This logs why a pool cannot be used.
                $store = $this->_poolStore($turn['ftppath'], [$poolID => $nodeID]);
                if (null === $store) {
                    continue;
                }
                $uuid = $store['uuid'];
            }
            $this->_chunkSweepLast = $turn['id'];
            $this->startChunkIndex(
                $turn['ftppath'],
                ['sweep'],
                self::_chunkIndexLog($turn['label']),
                $nodeID,
                0,
                null,
                null,
                $uuid
            );
            return;
        }
    }
    /**
     * The archive tier's step of a full pass (#2331, S2).
     *
     * The work is per store (_archiveStores()): a distinct ftppath of this
     * machine's nodes, or a storage pool (#3999). It is never per node row:
     * two node rows of one machine can share one ftppath, and the store and
     * the recipes belong to the ftppath. For each, the database
     * is first brought in line with the files (_archiveSettle()), then one
     * archive child may start (_archiveStart()), then the store statistics
     * of the last sweep are copied (_archiveStats()). The child shares the one
     * place of the chunk index ($chunkIndexProc), so at most one child runs
     * on the machine, and at most one archive job starts per pass. The
     * stores take turns. Only reads and the database here: every file is
     * written by the child, as the storage account.
     *
     * A pool is used only while its recorded disk is mounted (_poolStore()).
     * Its restores and takeovers run before the stores, in _managedRestores()
     * and _takeOverManagedArchives().
     *
     * @param array $nodes The node objects this machine is.
     *
     * @return void
     */
    private function _archivePass(array $nodes)
    {
        if (!ImageChunker::isSupported()) {
            return;
        }
        // A child that ended frees its place first. The pass itself settles
        // and starts the restore steps, so a pending follow-up is moot.
        $this->reapChunkIndex();
        $this->restoreFollow = null;
        $paths = [];
        foreach ($nodes as $StorageNode) {
            $paths[(string)$StorageNode->ftppath][] = (int)$StorageNode->id;
        }
        $archives = new ImageArchiveManager();
        // Everything the archive writes lives in one folder per FOG server,
        // .chunks/fog-<ID>, <ID> from FOG_UUID. No ID, no machine id: no
        // archive work, and the capture keeps the copy beside the image.
        $uuid = (string)self::getSetting('FOG_UUID');
        $serverDir = ImageArchiveStore::serverDir($uuid);
        $machineId = static::_archiveMachineId();
        if ('' === $serverDir || '' === $machineId) {
            self::outall(
                sprintf(
                    ' * %s',
                    '' === $serverDir
                        ? _('Archive step skipped: the FOG_UUID setting gives no folder name')
                        : _('Archive step skipped: this machine has no id')
                )
            );
            return;
        }
        if ($paths) {
            $localNodeIDs = array_merge(...array_values($paths));
            // An error here must not stop the work of the node's own folders.
            try {
                $this->_takeOverManagedArchives($archives, $localNodeIDs, $serverDir, $machineId);
            } catch (\Throwable $error) {
                self::outall(sprintf(
                    ' * %s: %s',
                    _('Managed archive takeover skipped'),
                    addcslashes($error->getMessage(), "\0..\37\177")
                ));
            }
            try {
                if (null === $this->chunkIndexProc) {
                    $this->_managedRestores($archives, $localNodeIDs, $serverDir, $uuid);
                }
            } catch (\Throwable $error) {
                self::outall(sprintf(
                    ' * %s: %s',
                    _('Restores from storage pools skipped'),
                    addcslashes($error->getMessage(), "\0..\37\177")
                ));
            }
        }
        // The archive is on when the global keep number is above 0 or any
        // image has its own (#2857): one cheap read per pass. With it off
        // nothing below makes a folder.
        // A database error (the images.imageArchiveKeep column is missing
        // before schema step 565, say) counts as "archive off" for this pass
        // and is logged once; it must not abort the pass.
        $archiveOn = (int)self::getSetting('IMAGEARCHIVEGENERATIONS') > 0;
        if (!$archiveOn) {
            try {
                $archiveOn = $archives->anyImageKeeps();
            } catch (\Throwable $e) {
                self::outall(
                    sprintf(
                        ' * %s: %s',
                        _('Archive step: the image keep numbers cannot be read; the archive counts as off this pass'),
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
            }
        }
        $stores = $this->_archiveStores($paths);
        $names = array_map('strval', array_keys($stores));
        sort($names, SORT_STRING);
        $last = $this->_archiveLast;
        $after = array_filter($names, function ($name) use ($last) {
            return strcmp($name, $last) > 0;
        });
        foreach (array_unique(array_merge($after, $names)) as $name) {
            $store = $stores[$name];
            $ftppath = $store['root'];
            $isPool = [] !== $store['pools'];
            try {
                if ($isPool) {
                    $store = $this->_poolStore($ftppath, $store['pools']);
                    if (null === $store) {
                        continue;
                    }
                }
                // Only one machine sweeps a folder. When the owner file
                // names another machine, this ftppath gets no archive work
                // at all: no row change, no child. Two FOG servers cloned
                // from one database share a FOG_UUID and so a folder; on one
                // node machine that is one sweeper, so it stays consistent
                // and the second server's pending folders have no row here
                // (_archiveOrphans()): that costs the second server the
                // feature, never the first server's history.
                // An empty owner file names nobody (#3494). With the archive
                // on it goes to the claim below, which replaces it once it
                // is old enough to be a crash leftover.
                $claim = ImageArchiveStore::claimedBy($ftppath, $serverDir, $machineId);
                $emptyOwner = $archiveOn && ImageArchiveStore::ownerEmpty($ftppath, $serverDir);
                if (null !== $claim && !$emptyOwner) {
                    $reason = sprintf(
                        _('Archive folder claimed by another FOG server (%1$s): %2$s'),
                        addcslashes($claim, "\0..\37\177"),
                        addcslashes($ftppath, "\0..\37\177")
                    );
                    if ($isPool) {
                        $this->_archivePoolWaits($store['poolIDs'][0], $ftppath, $reason);
                    } else {
                        self::outall(sprintf(' * %s', $reason));
                    }
                    continue;
                }
                // #2857: the claim comes before any other archive work. With
                // no owner file this ftppath gets the claim child, or waits
                // for the place or the retry time, and nothing else this
                // pass. A copy that a capture put in the folder waits for a
                // later pass (#3494).
                if ($emptyOwner
                    || ($archiveOn && !ImageArchiveStore::ownerExists($ftppath, $serverDir))
                ) {
                    // Storage that is not mounted is left untouched: the
                    // installer's mount marker (.mntcheck, which FOS also
                    // needs) must be there, or the claim would make the
                    // folder on the disk under an empty mountpoint. Nothing
                    // starts; one line per ftppath per hour says why. A
                    // claim that is not due is asked first and logs nothing.
                    if (!$this->_isArchiveClaimDue($archives, $store) || !$this->_archiveMounted($ftppath)) {
                        continue;
                    }
                    if ($this->_archiveClaim($store, $serverDir, $uuid)) {
                        $this->_archiveLast = $name;
                    }
                    continue;
                }
                if (!$isPool) {
                    $this->_archiveTakeOver(
                        $archives,
                        $ftppath,
                        $serverDir,
                        min($store['nodeIDs']),
                        array_merge(...array_values($paths))
                    );
                }
                $this->_archiveSettle($archives, $store, $serverDir);
                // The main server takes a manifest from a storage node only for
                // the current generation, and these are older (ADR 0059).
                if (!static::isStorageNodeInstall()) {
                    $this->_archiveManifests($archives, $store, $serverDir);
                }
                // The restart rules (S3): only with no child running, so
                // no live job can be mistaken for a dead one.
                if (!$isPool && null === $this->chunkIndexProc) {
                    $this->_restoreSettle($ftppath, $serverDir, $store['nodeIDs']);
                }
                if (null === $this->chunkIndexProc
                    && $this->_archiveStart($archives, $store, $serverDir, $uuid)
                ) {
                    $this->_archiveLast = $name;
                }
                // Last, so a statistics error never holds up the archive.
                // Each pool has a row of its own (#4000).
                if (!$isPool) {
                    $this->_archiveStats($archives, $store, $serverDir, $store['nodeIDs']);
                }
                foreach ($store['pools'] as $poolID => $nodeID) {
                    $this->_archiveStats($archives, $store, $serverDir, [$nodeID], $poolID);
                }
            } catch (\Throwable $e) {
                self::outall(
                    sprintf(
                        ' * %s: %s',
                        sprintf(
                            _('Archive step failed for %s'),
                            addcslashes($ftppath, "\0..\37\177")
                        ),
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
            }
        }
    }

    /**
     * The archive stores of this machine (#3999): each ftppath of its nodes,
     * and each storage pool that is not the own folder of its node. The key is
     * the root, and the stores take turns in the order of the keys.
     *
     * A store is ['root' => string, 'nodeIDs' => int[], 'poolIDs' => int[] (0
     * for a row that names no pool), 'pools' => [pool ID => node ID], empty in
     * the own folder, 'uuid' => string|null, null in the own folder]. A pool
     * is not checked here: _poolStore() gives its nodes, pool IDs and UUID
     * when its turn comes.
     *
     * @param array $paths ftppath => the IDs of its nodes on this machine.
     *
     * @return array<string, array>
     */
    private function _archiveStores(array $paths): array
    {
        $pools = ['own' => [], 'extra' => []];
        try {
            $pools = StoragePaths::archivePools(array_merge([], ...array_values($paths)));
        } catch (\Throwable $error) {
            // The own folders go on with the rows that name no pool.
            self::outall(sprintf(
                ' * %s: %s',
                _('Archive work in storage pools skipped'),
                addcslashes($error->getMessage(), "\0..\37\177")
            ));
        }
        $stores = [];
        foreach ($paths as $ftppath => $nodeIDs) {
            $own = array_intersect_key($pools['own'], array_flip($nodeIDs));
            $stores[$ftppath] = [
                'root' => (string)$ftppath,
                'nodeIDs' => $nodeIDs,
                'poolIDs' => array_merge([0], ...array_values($own)),
                'pools' => [],
                'uuid' => null
            ];
        }
        foreach ($pools['extra'] as $root => $nodeOf) {
            // The pool of one node can be the own folder of another one here.
            $stores[isset($stores[$root]) ? $root . "\0" : $root] = [
                'root' => (string)$root,
                'nodeIDs' => [],
                'poolIDs' => [],
                'pools' => $nodeOf,
                'uuid' => null
            ];
        }
        return $stores;
    }

    /**
     * The store of a storage pool, when its recorded disk is mounted there now
     * (#3999). Two node records of one machine can have a pool at one root:
     * they share the store. A pool that cannot be used is left out, and the log
     * says why.
     *
     * @param string          $root  The SFTP root.
     * @param array<int, int> $pools Pool ID => node ID of the pools there.
     *
     * @return array|null As in _archiveStores(); null when no pool can be used.
     */
    private function _poolStore(string $root, array $pools): ?array
    {
        $here = [];
        $uuid = null;
        // realpath() and stat() must not answer from before an unmount.
        clearstatcache(true);
        foreach ($pools as $poolID => $nodeID) {
            try {
                $store = StoragePaths::archiveStore($nodeID, $poolID, true, true);
            } catch (\PDOException $error) {
                throw $error;
            } catch (\RuntimeException $error) {
                $this->_archivePoolWaits($poolID, $root, $error->getMessage());
                continue;
            }
            // Else the paths changed during the pass: the next one sees it.
            if ($poolID === $store['poolID'] && $root === $store['ftppath']) {
                $here[$poolID] = $nodeID;
                $uuid = $store['uuid'];
            }
        }
        return $here ? [
            'root' => $root,
            'nodeIDs' => array_values(array_unique($here)),
            'poolIDs' => array_keys($here),
            'pools' => $here,
            'uuid' => $uuid
        ] : null;
    }

    /**
     * Whether what is there now, or missing, is that of the store. In a pool it
     * is only while the disk of the start of the turn is still mounted (#3999).
     *
     * @param array $store The store (_archiveStores()).
     * @param array $row   Only its 'poolID' is read: a row from
     *                     ImageArchiveManager::rowsInState(), or just that key.
     *
     * @return bool
     */
    private function _isArchiveStoreHere(array $store, array $row): bool
    {
        if (!$store['pools']) {
            return true;
        }
        $poolID = (int)$row['poolID'];
        $here = $this->_poolStore($store['root'], [$poolID => $store['pools'][$poolID]]);
        return null !== $here && $here['uuid'] === $store['uuid'];
    }

    /**
     * Logs that a storage pool waits (#3999), once per pool and
     * ImageArchiveStore::CLAIM_RETRY.
     *
     * @param int    $poolID The pool.
     * @param string $root   Its SFTP root.
     * @param string $reason Why.
     *
     * @return void
     */
    private function _archivePoolWaits(int $poolID, string $root, string $reason): void
    {
        if (time() - ($this->archivePoolLogged[$poolID] ?? 0) < ImageArchiveStore::CLAIM_RETRY) {
            return;
        }
        $this->archivePoolLogged[$poolID] = time();
        self::outall(
            sprintf(
                ' * %s',
                sprintf(
                    _('The archive step of the storage pool %1$s (ID %2$d) waits: %3$s'),
                    addcslashes($root, "\0..\37\177"),
                    $poolID,
                    addcslashes($reason, "\0..\37\177")
                )
            )
        );
    }

    /**
     * Whether a store that nobody owns may be claimed. A disabled pool starts
     * no new work (#3999): it is claimed only when a copy already waits there.
     *
     * @param ImageArchiveManager $archives The rows.
     * @param array               $store    The store (_archiveStores()).
     *
     * @return bool
     */
    private function _isArchiveClaimDue($archives, array $store): bool
    {
        foreach ($store['pools'] as $poolID => $nodeID) {
            if (in_array($poolID, StoragePaths::enabledPools($nodeID), true)) {
                return true;
            }
        }
        return !$store['pools'] || $archives->rowsInState($store['nodeIDs'], 'pending', $store['poolIDs']);
    }

    /**
     * Run pending deployment work through the existing chunk-index child slot.
     * Protected so a test can count the looks.
     *
     * @param array $nodes The local storage node objects.
     * @return void
     */
    protected function _checkDeployments(array $nodes): void
    {
        try {
            $this->_deploymentPass($nodes);
        } catch (\Throwable $error) {
            self::outall(sprintf(' * %s', addcslashes($error->getMessage(), "\0..\37\177")));
        }
    }

    /**
     * Reconcile deployment sources and prepare or clean up one local tree.
     *
     * @param array $nodes The local storage node objects.
     * @return void
     */
    private function _deploymentPass(array $nodes): void
    {
        if (!ImageChunker::isSupported()) {
            return;
        }
        $this->reapChunkIndex();
        $nodeIDs = [];
        foreach ($nodes as $node) {
            $nodeIDs[] = (int)$node->id;
        }
        $archives = new ImageArchiveManager();
        if (!static::isStorageNodeInstall()) {
            $archives->reconcileDeploymentOwners();
        }
        $sources = $archives->deploymentSources($nodeIDs);
        $running = $this->chunkIndexProc['job'] ?? null;
        if (is_array($running) && 'deploy-prepare' === $running['kind']
            && 'preparing' !== ($sources[$running['id']]['idsState'] ?? null)
            && empty($running['signaled'])
        ) {
            $this->chunkIndexProc['job']['signaled'] = proc_terminate($this->chunkIndexProc['proc']);
        }
        if (null !== $this->deploymentResult) {
            $result = $this->deploymentResult;
            if ('preparing' === ($sources[$result['id']]['idsState'] ?? null)) {
                $state = $result['state'];
                if ('ready' === $state) {
                    try {
                        $this->_deploymentRoot($sources[$result['id']]);
                    } catch (\RuntimeException $error) {
                        self::outall(sprintf(' * %s', addcslashes($error->getMessage(), "\0..\37\177")));
                        $state = 'failed';
                    }
                }
                static::archiveWrites($nodeIDs)->deploymentPrepared($result['id'], $result['nodeID'], $state, $result['poolID'] ?? null);
            }
            $this->deploymentResult = null;
            $sources = $archives->deploymentSources($nodeIDs);
        }
        if (null !== $this->chunkIndexProc || !$nodeIDs) {
            return;
        }
        $uuid = (string)static::getSetting('FOG_UUID');
        $serverDir = ImageArchiveStore::serverDir($uuid);
        $machine = static::_archiveMachineId();
        if ('' === $serverDir || '' === $machine) {
            return;
        }
        foreach ($sources as $id => $row) {
            if ('preparing' !== $row['idsState']) {
                continue;
            }
            $nodeID = (int)$row['iaNodeID'];
            $poolID = isset($row['iaPathID']) ? (int)$row['iaPathID'] : null;
            $imageID = (int)$row['iaImageID'];
            $generation = (int)$row['iaGeneration'];
            try {
                $store = $this->_deploymentRoot($row);
                $path = $store['ftppath'];
                if (!is_file(rtrim($path, '/') . '/.mntcheck')
                    || !ImageArchiveStore::ownerExists($path, $serverDir)
                    || null !== ImageArchiveStore::claimedBy($path, $serverDir, $machine)
                ) {
                    throw new \RuntimeException(_('The archived deployment storage is unavailable'));
                }
                // A generation that was archived before Image Verify recorded
                // its files has no manifest yet (#3525). A storage node cannot
                // record it: see _archivePass().
                if (!static::isStorageNodeInstall()) {
                    $this->_archiveManifest(
                        $path,
                        $serverDir,
                        [$nodeID],
                        $imageID,
                        $generation,
                        function () use ($row, $store): bool {
                            return $store === $this->_deploymentRoot($row);
                        }
                    );
                }
                $manifest = (new ImageManifestFileManager())->forGeneration($imageID, $generation);
                if (!$manifest) {
                    throw new \RuntimeException(_('Nothing to check against'));
                }
                $files = [];
                foreach ($manifest as $name => $info) {
                    $files[] = ['path' => $name, 'size' => (int)$info['size'], 'sha256' => (string)$info['sha256']];
                }
                $payload = json_encode($files, JSON_THROW_ON_ERROR);
                if (strlen($payload) > ImageArchiveStore::RESTORE_MAX) {
                    throw new \RuntimeException(_('The archived deployment manifest is too large'));
                }
            } catch (\RuntimeException | \JsonException $error) {
                self::outall(sprintf(' * %s', addcslashes($error->getMessage(), "\0..\37\177")));
                static::archiveWrites($nodeIDs)->deploymentPrepared($id, $nodeID, 'failed', $poolID);
                continue;
            }
            $this->startChunkIndex(
                $path,
                ['archive-deploy-prepare', $serverDir, $uuid, $imageID, $generation, $id],
                self::_deploymentLog($id),
                $nodeID,
                0,
                ['kind' => 'deploy-prepare', 'id' => $id, 'nodeID' => $nodeID, 'poolID' => $poolID],
                $payload,
                $store['uuid']
            );
            return;
        }
        $roots = [];
        foreach ($nodes as $node) {
            $roots[(string)$node->ftppath] = [];
        }
        foreach ($roots + StoragePaths::archivePools($nodeIDs)['extra'] as $path => $pools) {
            $path = (string)$path;
            if (!is_file(rtrim($path, '/') . '/.mntcheck')
                || !ImageArchiveStore::ownerExists($path, $serverDir)
                || null !== ImageArchiveStore::claimedBy($path, $serverDir, $machine)
            ) {
                continue;
            }
            foreach (ImageArchiveStore::deploymentDirectories($path, $serverDir) as $id) {
                if ($archives->deploymentSourceOpen($id)) {
                    continue;
                }
                $store = $pools ? $this->_poolStore($path, $pools) : ['uuid' => null];
                if (null === $store) {
                    break;
                }
                $this->startChunkIndex(
                    $path,
                    ['archive-deploy-drop', $serverDir, $uuid, $id],
                    self::_deploymentLog($id, true),
                    0,
                    0,
                    null,
                    null,
                    $store['uuid']
                );
                return;
            }
        }
    }

    /**
     * The current local store for the source's pinned root.
     *
     * @return array{path: string, ftppath: string, poolID: ?int, uuid: ?string}
     */
    private function _deploymentRoot(array $source): array
    {
        $image = new Image((int)$source['iaImageID']);
        if ((int)$image->get('id') < 1 || 'archived' !== $source['iaState']) {
            throw new \RuntimeException(_('The archived deployment storage is unavailable'));
        }
        $root = StoragePaths::archiveStore(
            (int)$source['iaNodeID'],
            isset($source['iaPathID']) ? (int)$source['iaPathID'] : null,
            true
        );
        $local = realpath($root['path']);
        if ($root['path'] !== $source['idsRoot'] || false === $local || $local !== realpath($root['ftppath'])) {
            throw new \RuntimeException(_('The archived deployment storage is unavailable'));
        }
        return $root;
    }

    /**
     * Native child log lines for an archived deployment source.
     *
     * @return array<string, string>
     */
    private static function _deploymentLog(int $id, bool $drop = false): array
    {
        $subject = sprintf(_('Archived deployment source %d'), $id);
        return [
            'subject' => $subject,
            'started' => sprintf($drop ? _('%s: cleanup started') : _('%s: preparation started'), $subject),
            'done' => sprintf($drop ? _('%s: cleanup finished') : _('%s: preparation verified'), $subject),
            'failed' => sprintf($drop ? _('%s: cleanup failed') : _('%s: preparation failed'), $subject),
        ];
    }
    /**
     * Starts the archive-claim child for a store, if it may (#2857): no
     * child runs, and the last claim of this root did not fail within
     * ImageArchiveStore::CLAIM_RETRY. The child writes the owner file as the
     * storage account; this parent writes no file.
     *
     * @param array  $store     The store (_archiveStores()).
     * @param string $serverDir The per-server archive folder.
     * @param string $uuid      The FOG_UUID setting.
     *
     * @return bool True when the child started
     */
    private function _archiveClaim(array $store, $serverDir, $uuid)
    {
        $ftppath = $store['root'];
        if (null !== $this->chunkIndexProc
            || time() - ($this->archiveClaimFailed[$ftppath] ?? 0) < ImageArchiveStore::CLAIM_RETRY
        ) {
            return false;
        }
        // A path can hold a control character, which would forge a log line.
        $path = addcslashes((string)$ftppath, "\0..\37\177");
        $started = $this->startChunkIndex(
            $ftppath,
            ['archive-claim', $serverDir, $uuid],
            [
                'subject' => sprintf(_('archive claim of %s'), $path),
                'started' => sprintf(_('Archive folder claim started for %s'), $path),
                'done' => sprintf(_('Archive folder claimed on %s'), $path),
                // 'failed' is the line of a start that did not happen (the
                // early returns of startChunkIndex()); 'exited' is the line
                // of a child that ran and exited non-zero.
                'failed' => sprintf(_('Archive folder claim could not start for %s'), $path),
                'exited' => sprintf(
                    _('Archive folder cannot be claimed on %s; the line before this one says why. Replaced copies wait there until it is claimed.'),
                    $path
                )
            ],
            $store['nodeIDs'][0],
            0,
            ['kind' => 'claim', 'ftppath' => $ftppath],
            null,
            $store['uuid']
        );
        // The child is not busy here (checked above), so a false return is a
        // start failure: it waits the hour too, like a failed child.
        if (!$started) {
            $this->archiveClaimFailed[$ftppath] = time();
        }
        return $started;
    }
    /**
     * Copies the store statistics of one store into imageArchiveStats
     * (S6). The sweep child writes stats.json; the reap reads no database,
     * so the copy happens here. Each of this machine's node rows on the
     * ftppath gets one row, since they share the one store; node rows of
     * other machines are not this machine's to write. A storage pool gets a
     * row of its own, and only from its recorded disk (#4000). Nothing is
     * written while every row already has the file's `at`.
     *
     * @param ImageArchiveManager $archives  The rows.
     * @param array               $store     The store (_archiveStores()).
     * @param string              $serverDir The per-server archive folder.
     * @param int[]               $nodeIDs   Its nodes on this machine.
     * @param int|null            $poolID    The pool; null for the own folder.
     *
     * @return void
     */
    private function _archiveStats($archives, array $store, $serverDir, array $nodeIDs, ?int $poolID = null)
    {
        $stats = ImageArchiveStore::readStats($store['root'], $serverDir);
        if (null === $stats) {
            return;
        }
        $at = $archives->statsAt($nodeIDs, $poolID ?? 0);
        foreach ($nodeIDs as $nodeID) {
            if (($at[(int)$nodeID] ?? null) !== $stats['at']) {
                // Another disk here can have numbers of its own.
                if (!$this->_isArchiveStoreHere($store, ['poolID' => $poolID])) {
                    return;
                }
                $writes = static::archiveWrites($nodeIDs);
                $writes->stats($nodeIDs, $stats, $poolID);
                $writes->flush();
                return;
            }
        }
    }
    /**
     * The writer of the archive and restore results (#2974, ADR 0059).
     *
     * The main server writes the database. A storage node has no right to
     * write those rows: it reports each result to the main server, signed with
     * its own key. This method is the test seam: a test double overrides it.
     *
     * @param int[] $nodeIDs The node records of this machine.
     *
     * @return ArchiveWrites
     */
    protected static function archiveWrites(array $nodeIDs)
    {
        return static::isStorageNodeInstall()
            ? new ApiArchiveWrites($nodeIDs)
            : new DbArchiveWrites();
    }
    /**
     * The id of this machine, the identity of the archive's owner file: the
     * first non-empty of /etc/machine-id, /var/lib/dbus/machine-id and
     * /etc/hostname. The capture hand-off reads the same files on the node
     * over SFTP, so both sides name the same machine.
     * This method is the test seam: a test double overrides it.
     *
     * @return string '' when there is none
     */
    protected static function _archiveMachineId()
    {
        return ImageArchiveStore::localMachineId();
    }
    /**
     * Brings the archive rows of one store in line with its files.
     *
     * - A broken row whose waiting copy or .done is there goes back to pending
     *   (#3494). The copy is whole (ImageArchiveManager::brokenPaths()): a
     *   boot without the mount, or one failed read on NFS, marked the row
     *   broken. Only the main server does this. A storage node may not write
     *   it (NodeReportEndpoint), so there the copy is kept and logged.
     * - A pending row whose .done exists is archived from it, whether or
     *   not its pending folder is still there (a crash after the .done, a
     *   failed delete); a folder still there goes to the next sweep. Then
     *   the image's archived generations beyond the newest
     *   IMAGEARCHIVEGENERATIONS become `deleting` (0 or none trims nothing).
     * - A pending row with no .done and no pending folder is broken.
     * - A deleting row whose recipe folder the sweep removed loses its
     *   manifest rows and its archive row. Its waiting copy must go first,
     *   and the storage must be mounted (.mntcheck). A copy that
     *   _archiveHeld() keeps does not hold the row, unless its check failed.
     *
     * In a pool, a row changes to archived, broken or gone only while the disk
     * of the start of the turn is still there (_isArchiveStoreHere()).
     *
     * @param ImageArchiveManager $archives  The rows.
     * @param array               $store     The store (_archiveStores()).
     * @param string              $serverDir The per-server archive folder.
     *
     * @return void
     */
    private function _archiveSettle($archives, array $store, $serverDir)
    {
        $ftppath = $store['root'];
        $nodeIDs = $store['nodeIDs'];
        $label = addcslashes($ftppath, "\0..\37\177");
        $writes = static::archiveWrites($nodeIDs);
        foreach ($archives->rowsInState($nodeIDs, 'broken', $store['poolIDs']) as $row) {
            if ('' === $row['pendingPath']) {
                // A restore marked it broken: it was archived long ago.
                continue;
            }
            $there = ImageArchiveStore::pendingExists($ftppath, $serverDir, $row['pendingPath']);
            if (!$there
                && null === ImageArchiveStore::readDone($ftppath, $serverDir, $row['imageID'], $row['generation'])
            ) {
                continue;
            }
            if (static::isStorageNodeInstall()) {
                $this->_archiveLogKept(
                    $ftppath,
                    $row['pendingPath'],
                    $there
                        ? _('Waiting copy kept, its history entry is marked broken: %s')
                        : _('Copy archived, but its history entry is marked broken: %s')
                );
            } elseif ($archives->putBack($row['id'])) {
                self::outall(
                    sprintf(
                        ' * %s',
                        sprintf(
                            $there
                                ? _('The waiting copy of generation %1$d of image ID %2$d on %3$s is there again: its history entry is pending again')
                                : _('Generation %1$d of image ID %2$d on %3$s was archived after all: its history entry is pending again'),
                            $row['generation'],
                            $row['imageID'],
                            $label
                        )
                    )
                );
            }
        }
        foreach ($archives->rowsInState($nodeIDs, 'pending', $store['poolIDs']) as $row) {
            $done = ImageArchiveStore::readDone(
                $ftppath,
                $serverDir,
                $row['imageID'],
                $row['generation']
            );
            if (null !== $done) {
                // Another disk here can have a .done of the same generation.
                // An archived row names no copy, so the sweep would delete
                // the real one (#4000).
                if (!$this->_isArchiveStoreHere($store, $row)) {
                    continue;
                }
                // The main server also trims the image to its keep number
                // (the image's own number, else the global setting, S5).
                // The line is logged when the write took: at once on the
                // main server, when it answers ok on a node.
                $bytes = $done['bytes'];
                $gen = $row['generation'];
                $imageID = $row['imageID'];
                $writes->archived(
                    $row['id'],
                    $bytes,
                    $imageID,
                    static function () use ($gen, $imageID, $label, $bytes) {
                        self::outall(
                            sprintf(
                                ' * %s',
                                sprintf(
                                    _('Archived generation %1$d of image ID %2$d on %3$s: %4$d bytes stored'),
                                    $gen,
                                    $imageID,
                                    $label,
                                    $bytes
                                )
                            )
                        );
                    },
                    $row['poolID']
                );
                unset($this->archiveFailed[$row['id']]);
                // A new generation is due a sweep even when the inputs
                // read the same (it can be gone by cascade already).
                unset($this->archiveSwept[$ftppath]);
                if (ImageArchiveStore::pendingExists($ftppath, $serverDir, $row['pendingPath'])) {
                    $this->archiveDeletePending[$ftppath][$row['pendingPath']] = true;
                }
                continue;
            }
            // With no pending folder at all (the storage not mounted), a
            // missing folder says nothing: the row waits.
            if (ImageArchiveStore::pendingRootExists($ftppath, $serverDir)
                && !ImageArchiveStore::pendingExists($ftppath, $serverDir, $row['pendingPath'])
                && $this->_isArchiveStoreHere($store, $row)
            ) {
                $writes->broken($row['id'], $row['poolID']);
                self::outall(
                    sprintf(
                        ' * %s',
                        sprintf(
                            _('Archive of generation %1$d of image ID %2$d on %3$s is broken: its pending folder is gone'),
                            $row['generation'],
                            $row['imageID'],
                            $label
                        )
                    )
                );
            }
        }
        // With the storage not mounted nothing is there, which says nothing:
        // the deleting rows wait. Asked before and after the looks at a row,
        // so a mount that comes or goes during them is seen too.
        $deleting = $archives->rowsInState($nodeIDs, 'deleting', $store['poolIDs']);
        if ($deleting && !$this->_archiveMounted($ftppath)) {
            $deleting = [];
        }
        foreach ($deleting as $row) {
            if (ImageArchiveStore::recipeExists($ftppath, $serverDir, $row['imageID'], $row['generation'])) {
                continue;
            }
            // The copy of a deleted broken generation still waits. With the
            // row gone nothing would know the copy, and it would stay for
            // ever, so the sweep takes the copy first.
            if ('' !== $row['pendingPath']
                && ImageArchiveStore::pendingExists($ftppath, $serverDir, $row['pendingPath'])
            ) {
                $isKnown = true;
                if (!$this->_archiveHeld($ftppath, $row['pendingPath'], $row['imageID'], $isKnown)) {
                    $this->archiveDeletePending[$ftppath][$row['pendingPath']] = true;
                    continue;
                }
                // Only a copy that is really held lets the row go (#4000).
                // After a failed check the next pass asks again.
                if (!$isKnown) {
                    continue;
                }
            }
            if (!$this->_archiveMounted($ftppath)) {
                break;
            }
            if (!$this->_isArchiveStoreHere($store, $row)) {
                continue;
            }
            $gen = $row['generation'];
            $imageID = $row['imageID'];
            $writes->drop(
                $row,
                static function () use ($gen, $imageID, $label) {
                    self::outall(
                        sprintf(
                            ' * %s',
                            sprintf(
                                _('Deleted archived generation %1$d of image ID %2$d on %3$s'),
                                $gen,
                                $imageID,
                                $label
                            )
                        )
                    );
                }
            );
        }
        $writes->flush();
    }
    /**
     * Records the manifest of the archived generations that have none (#3525),
     * the highest generation number first: those the pass has just archived,
     * and those archived by an earlier release. At most
     * ImageArchiveStore::MANIFESTS_PER_PASS of them, so a long history cannot
     * hold up the pass. Only the main server runs this.
     *
     * @param ImageArchiveManager $archives  The rows.
     * @param array               $store     The store (_archiveStores()).
     * @param string              $serverDir The per-server archive folder.
     *
     * @return void
     */
    private function _archiveManifests($archives, array $store, $serverDir)
    {
        $ftppath = $store['root'];
        $nodeIDs = $store['nodeIDs'];
        $manifests = new ImageManifestFileManager();
        $left = ImageArchiveStore::MANIFESTS_PER_PASS;
        foreach (array_reverse($archives->rowsInState($nodeIDs, 'archived', $store['poolIDs'])) as $row) {
            $key = $row['imageID'] . '/' . $row['generation'];
            if (isset($this->archiveNoManifest[$key])
                || $manifests->hasGeneration($row['imageID'], $row['generation'])
            ) {
                continue;
            }
            if (--$left < 0) {
                return;
            }
            try {
                $this->_archiveManifest(
                    $ftppath,
                    $serverDir,
                    $nodeIDs,
                    $row['imageID'],
                    $row['generation'],
                    function () use ($store, $row): bool {
                        return $this->_isArchiveStoreHere($store, $row);
                    }
                );
            } catch (\Throwable $e) {
                // The disk of a pool went away: the next pass tries again.
                if (!$this->_isArchiveStoreHere($store, $row)) {
                    return;
                }
                // Not fatal: a restore uses the .done, and a deployment of
                // the generation tries again.
                $this->archiveNoManifest[$key] = true;
                self::outall(
                    sprintf(
                        ' * %s',
                        sprintf(
                            _('The checksums of archived generation %1$d of image ID %2$d on %3$s are not recorded: %4$s'),
                            $row['generation'],
                            $row['imageID'],
                            addcslashes($ftppath, "\0..\37\177"),
                            addcslashes($e->getMessage(), "\0..\37\177")
                        )
                    )
                );
            }
        }
    }
    /**
     * Records the manifest of one archived generation from its archive, when
     * it has none (#3525): the checksums of the .done and the sizes of the
     * recipes. Image Verify may never have read the generation: it was
     * replaced too soon after its capture, or it is older than Image Verify.
     * A deployment and the HTTPS content need these rows. They are as good as
     * Image Verify's own first manifest: both hash the stored files after the
     * capture. And as there, an imported file gets none when it changed or
     * when its settings are lost (#3619).
     *
     * Rows that exist are never replaced. Only the main server runs this.
     *
     * @param string $ftppath    The ftppath.
     * @param string $serverDir  The per-server archive folder.
     * @param int[]  $nodeIDs    Its nodes on this machine.
     * @param int    $imageID    The image.
     * @param int    $generation The generation, in the state `archived`.
     * @param callable $isHere   Whether the disk is still the one of the row.
     *
     * @return void
     *
     * @throws \RuntimeException when it has no manifest and none was recorded
     */
    private function _archiveManifest($ftppath, $serverDir, array $nodeIDs, $imageID, $generation, callable $isHere)
    {
        $nodeID = (int)min($nodeIDs);
        $manifests = static::archiveWrites($nodeIDs)->manifests($nodeID);
        if ($manifests->hasGeneration($imageID, $generation)) {
            return;
        }
        $done = ImageArchiveStore::readDone($ftppath, $serverDir, $imageID, $generation);
        if (null === $done || !$done['files']) {
            throw new \RuntimeException(_('Nothing to check against'));
        }
        $why = (new ImageArchiveManager())->whyNotDeployable((int)$imageID, (int)$generation, $done['files']);
        if ('' !== $why) {
            throw new \RuntimeException($why);
        }
        foreach (array_keys($done['files']) as $name) {
            if (!FileHashManager::storablePath($name)) {
                throw new \RuntimeException(
                    sprintf(_('FOG cannot record the file name %s'), self::shownName((string)$name))
                );
            }
        }
        $files = ImageArchiveStore::doneManifest($ftppath, $serverDir, $imageID, $generation, $done);
        // The recipes take time to read. Look at both sides again, so the rows
        // never mix two archives and never replace a manifest.
        if ($manifests->hasGeneration($imageID, $generation)) {
            return;
        }
        if ($done !== ImageArchiveStore::readDone($ftppath, $serverDir, $imageID, $generation)) {
            throw new \RuntimeException(_('The archived generation changed while its checksums were read'));
        }
        // Another disk here can have the same generation, with other checksums.
        // They would stay, because rows that exist are never replaced (#4000).
        if (!$isHere()) {
            throw new \RuntimeException(_('The archived deployment storage is unavailable'));
        }
        $manifests->replace($imageID, $generation, $files);
        self::auditBaseline(
            $imageID,
            (string)(new Image($imageID))->get('name'),
            $generation,
            $nodeID,
            (string)(new StorageNode($nodeID))->get('name')
        );
        self::outall(
            sprintf(
                ' * %s',
                sprintf(
                    _('Recorded the checksums of archived generation %1$d of image ID %2$d on %3$s'),
                    $generation,
                    $imageID,
                    addcslashes((string)$ftppath, "\0..\37\177")
                )
            )
        );
    }
    /**
     * Starts one archive child for a store, if one is due: the ingest of
     * the oldest pending generation (lowest generation, then row id), or
     * else a sweep. A row whose last ingest failed waits until the ftppath
     * has nothing else to ingest; that pass sweeps instead, and the next
     * tries the row again. A folder that _archiveHeld() keeps is neither
     * ingested nor deleted.
     *
     * The sweep runs only when the per-server folder has an archive, store
     * or pending folder, so a node that never archived gets no folder and no
     * child. It keeps the recipe folder of every row of every node row with
     * this ftppath or a storage pool on this disk (enabled or not) but the
     * `deleting` ones, and of each image in Recently Deleted (#3158; it does
     * not sweep when those cannot be read), and deletes the pending folders
     * of completed rows plus the leftovers of _archiveOrphans(). It does not
     * run again with the same inputs (see $archiveSwept).
     *
     * _managedRestores() starts the restores of a storage pool. A sweep of a
     * pool starts only when the pool passes StoragePaths::archiveStore() again
     * and the owner file is ours, right before the child (#4000).
     *
     * @param ImageArchiveManager $archives  The rows.
     * @param array               $store     The store (_archiveStores()).
     * @param string              $serverDir The per-server archive folder.
     * @param string              $uuid      The FOG_UUID setting.
     *
     * @return bool True when a child started
     */
    private function _archiveStart($archives, array $store, $serverDir, $uuid)
    {
        $ftppath = $store['root'];
        $nodeIDs = $store['nodeIDs'];
        $nodeID = (int)min($nodeIDs);
        $pending = $archives->rowsInState($nodeIDs, 'pending', $store['poolIDs']);
        // Only a row whose folder is there: with the storage not mounted,
        // _archiveSettle() leaves the row pending, and no child can ingest it.
        $ready = array_values(
            array_filter($pending, function ($row) use ($ftppath, $serverDir) {
                return !isset($this->archiveFailed[$row['id']])
                    && ImageArchiveStore::pendingExists($ftppath, $serverDir, $row['pendingPath']);
            })
        );
        foreach ($ready as $row) {
            // The child deletes the folder after it archived the files.
            if ($this->_archiveHeld($ftppath, $row['pendingPath'], (int)$row['imageID'])) {
                continue;
            }
            return $this->startChunkIndex(
                $ftppath,
                [
                    'archive-ingest',
                    $serverDir,
                    $uuid,
                    $row['pendingPath'],
                    (string)$row['imageID'],
                    (string)$row['generation']
                ],
                self::_archiveLog($ftppath, $row['imageID'], $row['generation']),
                $nodeID,
                0,
                [
                    'kind' => 'ingest',
                    'id' => $row['id'],
                    'imageID' => (int)$row['imageID'],
                    'generation' => (int)$row['generation'],
                    'ftppath' => $ftppath,
                    'serverDir' => $serverDir
                ],
                null,
                $store['uuid']
            );
        }
        // Nothing else to ingest: the failed rows get another try next pass.
        foreach ($pending as $row) {
            unset($this->archiveFailed[$row['id']]);
        }
        // A restore (S3) takes the place before the sweep, as an ingest does.
        // The restores of a pool had their turn: the restores of the node's
        // own folder have no files below a pool.
        if (!$store['pools'] && $this->_restoreStart($archives, $ftppath, $serverDir, $uuid, $nodeIDs)) {
            return true;
        }
        if (!ImageArchiveStore::hasTree($ftppath, $serverDir)) {
            return false;
        }
        $delete = [];
        foreach (array_keys($this->archiveDeletePending[$ftppath] ?? []) as $rel) {
            if (ImageArchiveStore::pendingExists($ftppath, $serverDir, (string)$rel)) {
                $delete[(string)$rel] = true;
            } else {
                unset($this->archiveDeletePending[$ftppath][$rel]);
            }
        }
        // The archives of an image in Recently Deleted stay until its entry
        // goes (#3158, D5). When a list cannot be read, nothing is swept. Both
        // are read twice, in turn: an image that is deleted, restored or both
        // in between is then in one of the lists (#3523).
        $named = $keep = [];
        try {
            $sharing = array_values(array_unique(array_merge(
                $nodeIDs,
                $archives->nodeIDsWithPath($ftppath),
                $archives->nodeIDsWithDisk($ftppath, $store['uuid'])
            )));
            $changing = [$archives->changingImagesForSweep(), []];
            foreach ($archives->rowsInState($sharing, 'deleting') as $row) {
                $changing[1][$row['imageID'] . '/' . $row['generation']] = true;
            }
            for ($read = 0; $read < 2; ++$read) {
                $binned = $archives->binnedKeep($sharing);
                $named = array_merge(
                    $named,
                    $binned['pending'],
                    array_column($archives->rowsInState($sharing, 'pending'), 'pendingPath'),
                    $archives->brokenPaths()
                );
                $keep = array_merge($keep, $binned['keep'], $archives->keepList($sharing));
            }
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    _('Archive sweep skipped: the lists of archives to keep cannot be read'),
                    addcslashes($e->getMessage(), "\0..\37\177")
                )
            );
            return false;
        }
        foreach ($this->_archiveOrphans($archives, $ftppath, $serverDir, $named, $changing) as $rel) {
            $delete[$rel] = true;
        }
        foreach (array_keys($delete) as $rel) {
            // The name has the ID of the image that the copy is of.
            $own = '/\.img(\d+)\.gen\d+(' . preg_quote(ImageArchiveStore::DROP, '/') . ')?$/D';
            $imageID = preg_match($own, (string)$rel, $id) ? (int)$id[1] : 0;
            $pending = substr((string)$rel, strlen(ImageArchiveStore::pendingPrefix($serverDir)));
            // A path that another row names is a copy that waits.
            if (in_array((string)$rel, $named, true)
                || self::pendingOfChangingImage($pending, $changing)
                || $this->_archiveHeld($ftppath, (string)$rel, $imageID)
            ) {
                unset($delete[$rel]);
            }
        }
        $delete = array_map('strval', array_keys($delete));
        sort($delete, SORT_STRING);
        $keep = array_values(array_unique($keep));
        sort($keep, SORT_STRING);
        // The restores whose folder and result file go (S3): every id there
        // that is not `running` or `placing`, so a failed, a done and a
        // gone restore are all swept.
        $active = array_flip((new ImageRestoreManager())->activeIDs());
        $deleteRestore = array_map(
            'strval',
            array_values(
                array_filter(
                    ImageArchiveStore::restoreEntries($ftppath, $serverDir),
                    function ($id) use ($active) {
                        return !isset($active[$id]);
                    }
                )
            )
        );
        $inputs = [
            sha1(implode("\n", $keep)),
            sha1(implode("\n", $delete)),
            sha1(implode("\n", $deleteRestore))
        ];
        // Nothing to do: the keep list is the last sweep's, and there is no
        // folder to delete or the same ones failed last time. A delete list
        // that emptied because the last sweep did its work is not a change.
        // A sweep that failed is tried again after the retry time.
        $last = $this->archiveSwept[$ftppath] ?? null;
        if (is_array($last) && $last[0] === $inputs[0]
            && (!isset($last[3]) || time() - $last[3] < ImageArchiveStore::CLAIM_RETRY)
            && (!$delete || $last[1] === $inputs[1])
            && (!$deleteRestore || ($last[2] ?? null) === $inputs[2])
        ) {
            return false;
        }
        // The lists take time to read. The pool must be what it was at the
        // start of the turn, and this machine must own its archive folder.
        if ($store['pools']) {
            if ($store !== $this->_poolStore($ftppath, $store['pools'])) {
                return false;
            }
            if (!ImageArchiveStore::ownerExists($ftppath, $serverDir)
                || null !== ImageArchiveStore::claimedBy($ftppath, $serverDir, static::_archiveMachineId())
            ) {
                $this->_archivePoolWaits($store['poolIDs'][0], $ftppath, _('This machine does not own the archive folder'));
                return false;
            }
        }
        $started = $this->startChunkIndex(
            $ftppath,
            array_merge(
                ['archive-sweep', $serverDir, $uuid, '--keep'],
                $keep,
                ['--delete-pending'],
                $delete,
                count($deleteRestore) > 0 ? array_merge(['--delete-restore'], $deleteRestore) : []
            ),
            self::_archiveLog($ftppath),
            $nodeID,
            0,
            ['kind' => 'sweep', 'ftppath' => $ftppath],
            null,
            $store['uuid']
        );
        if ($started) {
            $this->archiveSwept[$ftppath] = $inputs;
        }
        return $started;
    }
    /**
     * Whether the installer's mount marker (.mntcheck) is in the storage. One
     * line per ftppath per hour says when it is not.
     *
     * @param string $ftppath The storage folder.
     *
     * @return bool
     */
    private function _archiveMounted(string $ftppath): bool
    {
        $marker = rtrim($ftppath, '/') . '/.mntcheck';
        clearstatcache(true, $marker);
        if (is_file($marker)) {
            return true;
        }
        if (time() - ($this->archiveMntLogged[$ftppath] ?? 0) >= ImageArchiveStore::CLAIM_RETRY) {
            $this->archiveMntLogged[$ftppath] = time();
            self::outall(
                sprintf(
                    ' * %s',
                    sprintf(
                        _('Archive step skipped on %s: no .mntcheck file (is the storage mounted?)'),
                        addcslashes($ftppath, "\0..\37\177")
                    )
                )
            );
        }
        return false;
    }
    /**
     * Whether a pending folder is a copy of an image whose engine changes, so
     * it stays. A copy whose own row is `deleting` does not: the engine job
     * waits until it is gone.
     *
     * The ID in the name decides. A name from before the ID was in it goes by
     * the image path. A folder above a copy is not one: _archiveJudge() keeps
     * it for what is below it.
     *
     * @param string $pending  The path below the pending folder.
     * @param array  $changing [image ID => path of the images whose engine
     *                         changes, "<imageID>/<generation>" => true of
     *                         the `deleting` rows].
     *
     * @return bool
     */
    private static function pendingOfChangingImage(string $pending, array $changing): bool
    {
        list($images, $deleting) = $changing;
        $end = '\.gen(\d+)(?:' . preg_quote(ImageArchiveStore::DROP, '/') . ')?$/D';
        if (1 === preg_match('/\.img(\d+)' . $end, $pending, $copy)) {
            return isset($images[(int)$copy[1]]) && !isset($deleting[(int)$copy[1] . '/' . (int)$copy[2]]);
        }
        if (1 !== preg_match('/^(.+)' . $end, $pending, $copy)) {
            return false;
        }
        foreach ($images as $id => $path) {
            if (StorageNode::plainPath((string)$path) === StorageNode::plainPath($copy[1])
                && !isset($deleting[$id . '/' . (int)$copy[2]])
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * The pending folders of one ftppath that no pending or broken row names
     * and that the sweep may delete (#3494): each is over ORPHAN_AGE old, and
     * its image is gone, or the history entry of its generation is past
     * `pending`.
     * The image is the ID in the folder's name, whatever its path is now. A
     * name from before the ID was in it goes by the image path. A folder that
     * is no copy goes whole when nothing below it must stay.
     *
     * Any other copy can be the only one of a generation: the capture could
     * not write its row and could not put it back. It stays, and one line per
     * service run names it.
     *
     * So does a copy that was there before this machine claimed the folder: a
     * second FOG server with the same FOG_UUID (a cloned database) can have
     * put it there, and its images are not in this database. The ctime of
     * the copy says when it came, unless a recursive chown set it later.
     * Such a chown touches the owner file in the same run, so a copy counts
     * as older up to ORPHAN_AGE after the owner file's ctime.
     *
     * A folder with the end ImageArchiveStore::DROP is a copy that a capture
     * began to delete. It is no copy any more, so none of this keeps it.
     *
     * Not told apart: a copy the second server put there after the claim,
     * when both servers use this one machine as their node.
     *
     * @param ImageArchiveManager $archives  The rows.
     * @param string              $ftppath   The ftppath.
     * @param string              $serverDir The per-server archive folder.
     * @param string[]            $named     The paths that a pending or a
     *                                       broken row names.
     * @param array               $changing  As for pendingOfChangingImage().
     *
     * @return string[] the paths, relative to the ftppath
     */
    private function _archiveOrphans($archives, $ftppath, $serverDir, array $named, array $changing)
    {
        // The images are read only when there is something to judge.
        if ([] === ImageArchiveStore::pendingEntries($ftppath, $serverDir)) {
            return [];
        }
        return $this->_archiveJudge(
            $ftppath,
            $serverDir,
            $named,
            $archives->pathsAndSettled(),
            ImageArchiveStore::ownerTime($ftppath, $serverDir),
            $changing
        )[0];
    }
    /**
     * Judges the entries of one folder for _archiveOrphans(), and of the
     * folders below it.
     *
     * @param string   $ftppath   The ftppath.
     * @param string   $serverDir The per-server archive folder.
     * @param string[] $named     The paths that a row names.
     * @param array    $known     ImageArchiveManager::pathsAndSettled().
     * @param int|null $claimed   The ctime of the owner file.
     * @param array    $changing  As for pendingOfChangingImage().
     * @param string   $folder    Below the pending folder; '' for the pending
     *                            folder itself.
     *
     * @return array [string[] the paths to delete, bool whether that is every
     *               entry, so the folder can go whole]
     */
    private function _archiveJudge(
        $ftppath,
        $serverDir,
        array $named,
        array $known,
        $claimed,
        array $changing,
        $folder = ''
    ) {
        list($paths, $settled) = $known;
        $orphans = [];
        $entries = ImageArchiveStore::pendingEntries($ftppath, $serverDir, $folder);
        $all = null !== $entries;
        foreach ($entries ?? [] as $name => $ctime) {
            $name = ('' === $folder ? '' : $folder . '/') . $name;
            $rel = ImageArchiveStore::pendingPrefix($serverDir) . $name;
            if ($ctime > time() - ImageArchiveStore::ORPHAN_AGE
                || !ImageArchiveStore::validPending($serverDir, $rel)
                || in_array($rel, $named, true)
                || self::pendingOfChangingImage($name, $changing)
            ) {
                $all = false;
                continue;
            }
            // The capture names a copy <image path>.img<ID>.gen<generation>.
            // Before #3494 it was <image path>.gen<generation>, and an
            // image path can itself end in ".img7", so both are asked.
            if (1 === preg_match('/^(.+)\.gen(\d+)$/D', $name, $copy)) {
                $ids = $paths[StorageNode::plainPath($copy[1])] ?? [];
                if (1 === preg_match('/\.img(\d+)$/D', $copy[1], $id)
                    && in_array((int)$id[1], array_merge([], ...array_values($paths)), true)
                ) {
                    $ids[] = $id[1];
                }
                foreach ($ids as $imageID) {
                    if (!isset($settled[(int)$imageID . '/' . (int)$copy[2]])) {
                        $this->_archiveLogKept($ftppath, $rel, _('Replaced copy kept, no history entry names it: %s'));
                        $all = false;
                        continue 2;
                    }
                }
                if (null === $claimed || $ctime <= $claimed + ImageArchiveStore::ORPHAN_AGE) {
                    $this->_archiveLogKept($ftppath, $rel, _('Replaced copy kept, it can belong to another FOG server: %s'));
                    $all = false;
                    continue;
                }
            }
            // A folder can hold copies of images with a "/" in the path.
            // It goes whole only when nothing below it stays, and no
            // image path goes through it.
            list($below, $whole) = $this->_archiveJudge($ftppath, $serverDir, $named, $known, $claimed, $changing, $name);
            $prefix = StorageNode::plainPath($name) . '/';
            foreach (array_keys($paths) as $path) {
                $whole = $whole && 0 !== strpos((string)$path, $prefix);
            }
            if ($whole) {
                $orphans[] = $rel;
            } else {
                $orphans = array_merge($orphans, $below);
                $all = false;
            }
        }
        return [$orphans, $all];
    }
    /**
     * Whether a folder that waits for the archive must stay (#3834): it holds
     * a kept copy of another image, live or in Recently Deleted. A capture
     * does not put such a copy there any more (TaskQueue::_archiveCopy()), but
     * one of an older build can wait. The child that deletes the folder has no
     * database, so this is asked before it starts.
     *
     * A check that fails keeps the folder too. The next pass asks again.
     *
     * @param string $ftppath The ftppath.
     * @param string $rel     The folder, relative to it.
     * @param int    $imageID The image that the copy is of. Its own kept copies
     *                        do not count.
     * @param bool   $isKnown Becomes false when the check failed.
     *
     * @return bool
     */
    private function _archiveHeld($ftppath, $rel, $imageID, &$isKnown = true)
    {
        $folder = $ftppath . '/' . $rel;
        try {
            // No storage group and no address: a kept copy is found by the
            // image ID in its name, wherever it is.
            if (null === Image::keptCopyInside(self::_localDisk(), $folder, 0, '', (string)$ftppath, $imageID)) {
                return false;
            }
            $why = _('Waiting copy kept, a kept copy of another image is inside it: %s');
        } catch (\Throwable $e) {
            $isKnown = false;
            if (!isset($this->archiveKept[$folder])) {
                // Not in the log line: the cause can name an image.
                self::logFault(sprintf('Check of the waiting copy %s for a kept copy of another image: %s', $folder, $e->getMessage()));
            }
            $why = _('Waiting copy kept, FOG could not check whether a kept copy of another image is inside it. The FOG error log has the cause: %s');
        }
        $this->_archiveLogKept($ftppath, $rel, $why);
        return true;
    }
    /**
     * The disk of this node, as Image::keptCopyInside() asks an SSH session.
     *
     * @return object with sftp_lstat(), isGone() and listDir() of FOGSSH
     */
    private static function _localDisk()
    {
        return new class {
            /**
             * What is at a path.
             *
             * @param string $path The path.
             *
             * @return array|false the lstat() array; false for nothing
             */
            public function sftp_lstat(string $path)
            {
                clearstatcache(true, $path);
                return @lstat($path);
            }
            /**
             * Whether nothing is at a path. A folder that cannot be listed
             * does not say so.
             *
             * @param string $path The path.
             *
             * @return bool
             */
            public function isGone(string $path): bool
            {
                // Not basename(): it reads the bytes of a name by the locale.
                $slash = (int)strrpos($path, '/');
                $names = $this->listDir(substr($path, 0, $slash) . '/');
                return false === $this->sftp_lstat($path)
                    && null !== $names
                    && !in_array(substr($path, $slash + 1), $names, true);
            }
            /**
             * The names in a folder.
             *
             * @param string $path The folder.
             *
             * @return string[]|null null when it cannot be read
             */
            public function listDir(string $path): ?array
            {
                $names = @scandir($path);
                return false === $names ? null : array_values(array_diff($names, ['.', '..']));
            }
        };
    }
    /**
     * Logs once per service run why a pending folder is left alone.
     *
     * @param string $ftppath The ftppath.
     * @param string $rel     The folder, relative to it.
     * @param string $why     The translated text, with %s for the path.
     *
     * @return void
     */
    private function _archiveLogKept($ftppath, $rel, $why)
    {
        $path = $ftppath . '/' . $rel;
        if (!isset($this->archiveKept[$path])) {
            $this->archiveKept[$path] = true;
            self::outall(sprintf(' * %s', sprintf($why, addcslashes($path, "\0..\37\177"))));
        }
    }
    /**
     * Takes over the waiting copies of other nodes that are in this
     * machine's own archive folder (#3494): two nodes of this FOG server on
     * one storage share the folder, only the machine that claimed it works
     * on it, and a row of the other node would wait forever.
     *
     * Only the main server does this. A storage node may write only the rows
     * of its own nodes (NodeReportEndpoint), so there the row keeps waiting.
     *
     * Two nodes with storage of their own can have the same path in it, so
     * the time must agree too: the capture moves the folder, which sets its
     * ctime, and then writes the row. The row's time is in the storage zone
     * and becomes a timestamp here. A later chown sets the ctime again, and
     * the clocks of the storage and of the web server can differ. The row is
     * then left alone: it keeps waiting, and its copy stays.
     *
     * @param ImageArchiveManager $archives  The rows.
     * @param string              $ftppath   The ftppath.
     * @param string              $serverDir The per-server archive folder.
     * @param int                 $nodeID    The node that gets the rows.
     * @param int[]               $mine      Every node of this machine.
     *
     * @return void
     */
    private function _archiveTakeOver($archives, $ftppath, $serverDir, $nodeID, array $mine)
    {
        if (static::isStorageNodeInstall()
            || !ImageArchiveStore::ownerExists($ftppath, $serverDir)
        ) {
            return;
        }
        foreach ($archives->pendingElsewhere($mine) as $row) {
            $this->_takeOverWaitingCopy($archives, $ftppath, $serverDir, $row, $nodeID, null);
        }
    }

    /**
     * The main server can take a managed copy only when both pool bindings
     * prove the same mounted store and this machine owns its archive folder.
     *
     * @param int[] $nodeIDs
     */
    private function _takeOverManagedArchives(
        ImageArchiveManager $archives,
        array $nodeIDs,
        string $serverDir,
        string $machineId
    ): void {
        if (static::isStorageNodeInstall()) {
            return;
        }
        $rows = $archives->pendingElsewhere($nodeIDs, true);
        if (!$rows) {
            return;
        }
        $stores = [];
        foreach (StoragePaths::archivePoolCandidates($nodeIDs) as $pool) {
            $owner = (int)$pool['snpNodeID'];
            $poolID = (int)$pool['snpID'];
            try {
                $store = StoragePaths::archiveStore($owner, $poolID, true, true);
            } catch (\RuntimeException $error) {
                // No copy goes to a pool that cannot be used now. The rows
                // stay pending, and the next pass asks again.
                continue;
            }
            $root = $store['ftppath'];
            if ($poolID === $store['poolID'] && $this->_archiveMounted($root)
                && ImageArchiveStore::ownerExists($root, $serverDir)
                && null === ImageArchiveStore::claimedBy($root, $serverDir, $machineId)
            ) {
                $stores[] = [$owner, $poolID, $root];
            }
        }
        if (!$stores) {
            return;
        }
        $destinations = [];
        foreach ($rows as $row) {
            $key = $row['nodeID'] . '/' . $row['poolID'];
            if (!array_key_exists($key, $destinations)) {
                $destinations[$key] = null;
                try {
                    $source = StoragePaths::archiveStore($row['nodeID'], $row['poolID'], true, true);
                } catch (\RuntimeException $error) {
                    // Where the copy waits is not known now, so the row stays
                    // pending as it is. The next pass asks again.
                    continue;
                }
                if ($source['poolID'] === $row['poolID']) {
                    foreach ($stores as $target) {
                        if ($archives::sameMountedStore($source['ftppath'], $target[2])) {
                            $destinations[$key] = $target;
                            break;
                        }
                    }
                }
            }
            if (null !== $destinations[$key]) {
                [$owner, $poolID, $root] = $destinations[$key];
                try {
                    $this->_takeOverWaitingCopy($archives, $root, $serverDir, $row, $owner, $poolID);
                } catch (\Throwable $error) {
                    self::outall(sprintf(
                        ' * %s',
                        sprintf(
                            _('Takeover of the waiting copy %1$s of node ID %2$d, pool ID %3$d failed: %4$s'),
                            addcslashes($root . '/' . $row['pendingPath'], "\0..\37\177"),
                            $row['nodeID'],
                            $row['poolID'],
                            addcslashes($error->getMessage(), "\0..\37\177")
                        )
                    ));
                }
            }
        }
    }

    /**
     * Transfer a waiting copy only when its folder and recorded time agree.
     *
     * @param array{id: int, nodeID: int, poolID: ?int, pendingPath: string, created: string} $row
     */
    private function _takeOverWaitingCopy(
        ImageArchiveManager $archives,
        string $ftppath,
        string $serverDir,
        array $row,
        int $nodeID,
        ?int $poolID
    ): void {
        $moved = ImageArchiveStore::pendingTime($ftppath, $serverDir, $row['pendingPath']);
        if (null === $moved) {
            return;
        }
        if (abs($moved - self::niceDate($row['created'])->getTimestamp()) > ImageArchiveStore::TAKE_OVER_SLACK) {
            $this->_archiveLogKept(
                $ftppath,
                $row['pendingPath'],
                _('Waiting copy of another node left alone, its time is not that of its history entry: %s')
            );
            return;
        }
        if ($archives->takeOver($row['id'], $row['nodeID'], $nodeID, $row['poolID'], $poolID)) {
            self::outall(
                sprintf(
                    ' * %s',
                    sprintf(
                        _('Waiting copy of node ID %1$d is in this archive folder, node ID %2$d takes it: %3$s'),
                        $row['nodeID'],
                        $nodeID,
                        addcslashes($ftppath . '/' . $row['pendingPath'], "\0..\37\177")
                    )
                )
            );
        }
    }
    /**
     * The restart rules and the end of the Place (S3), for one ftppath, run
     * only with no child (the slot is the one place of the child tracker).
     *
     * - A restore whose archive row is gone is failed.
     * - A `running` restore with no result file is `failed`: interrupted.
     *   One whose result says not ok is `failed` with the child's message,
     *   and a chunk cause also marks the source generation `broken`. One
     *   whose result says ok waits for _restoreStart(), which places it.
     * - A `placing` restore becomes `done` (manifest rows, image enabled)
     *   when the placed list in its result (hashed by the place child, so
     *   this reads no image file) holds exactly the expected files, else
     *   `failed`. With no placed list it stays, and _restoreStart() starts
     *   the place again.
     *
     * @param string $ftppath   The ftppath.
     * @param string $serverDir The per-server archive folder.
     * @param int[]  $nodeIDs   Its nodes on this machine.
     *
     * @return void
     */
    private function _restoreSettle($ftppath, $serverDir, array $nodeIDs, ?int $poolID = null)
    {
        $restores = new ImageRestoreManager();
        $writes = static::archiveWrites($nodeIDs);
        // Only the main server runs this; a node's writer does nothing.
        $writes->failOrphans(_('The archived generation is gone'));
        foreach ($restores->rowsForNodes($nodeIDs, ['running'], [$poolID ?? 0]) as $row) {
            if ('' !== Image::changingRefusal($row['sourceImageID']) || '' !== Image::changingRefusal($row['newImageID'])) {
                continue;
            }
            $result = ImageArchiveStore::readRestoreResult($ftppath, $serverDir, $row['id'], $poolID);
            if (null === $result) {
                $this->_restoreFail($writes, $row, _('The restore was interrupted'));
            } elseif (!$result['ok']) {
                if ('chunk' === $result['cause']) {
                    $writes->brokenArchived($row['sourceImageID'], $row['generation'], $row['nodeID'], $poolID);
                }
                $this->_restoreFail($writes, $row, $result['message']);
            }
        }
        foreach ($restores->rowsForNodes($nodeIDs, ['placing'], [$poolID ?? 0]) as $row) {
            if ('' !== Image::changingRefusal($row['sourceImageID']) || '' !== Image::changingRefusal($row['newImageID'])) {
                continue;
            }
            $New = new Image($row['newImageID']);
            $want = $New->isValid() ? $this->_restoreExpected($row, $ftppath, $serverDir) : null;
            if (null === $want) {
                $this->_restoreFail($writes, $row, _('Nothing to check against'));
                continue;
            }
            // The place child hashed the placed files and wrote the list in
            // the result; this only compares it. No placed list yet: the
            // child stopped before it wrote one, and _restoreStart() starts
            // the place again.
            $result = ImageArchiveStore::readRestoreResult($ftppath, $serverDir, $row['id'], $poolID);
            if (null === $result || null === $result['placed']) {
                continue;
            }
            if (false === $result['placed']) {
                $this->_restoreFail($writes, $row, $result['message']);
                continue;
            }
            $seen = ImageArchiveStore::placedMatches($result['placed'], $want['files']);
            if (null === $seen) {
                $this->_restoreFail($writes, $row, _('The placed files do not match the expected files'));
                continue;
            }
            // The place counter has done its work once a list is in.
            unset($this->placeStarts[$row['id']]);
            try {
                // On a node the main server takes the new image and its
                // generation from its own rows, and checks the files.
                $writes->finishPlace(
                    $row['id'],
                    $row['newImageID'],
                    (int)$New->get('generation'),
                    $seen,
                    $want['checked'],
                    $row['nodeID'],
                    $poolID
                );
                self::outall(
                    sprintf(
                        ' * %s',
                        sprintf(
                            _('Restored generation %1$d of image ID %2$d as image ID %3$d'),
                            $row['generation'],
                            $row['sourceImageID'],
                            $row['newImageID']
                        )
                    )
                );
            } catch (\Throwable $e) {
                $this->_restoreRefused($writes, $row, $e);
            }
        }
        $writes->flush();
    }
    /**
     * Ends a restore whose step was refused, or lets it wait.
     *
     * It waits, unchanged, while the main server does not answer. A restore
     * from a pool also waits while the pool is unavailable, and when the
     * database asks to run the step again. The next pass tries it. Every other
     * reason is final. The image stays disabled; the folder stays as its files.
     *
     * @param ArchiveWrites $writes The writer.
     * @param array         $row    The restore, in the state it was read in.
     * @param \Throwable    $e      The refusal.
     *
     * @return void
     */
    private function _restoreRefused($writes, array $row, \Throwable $e): void
    {
        if (null === $row['poolID']) {
            if (ApiArchiveWrites::E_UNAVAILABLE === $e->getCode()) {
                return;
            }
        } elseif (in_array($e->getCode(), [ApiArchiveWrites::E_UNAVAILABLE, ImageRestoreManager::E_POOL_WAITS], true)
            || PDODB::askedToRestart($e)
        ) {
            $this->_poolWaits($row, $e->getMessage());
            return;
        }
        $told = $e instanceof \RuntimeException && !$e instanceof \PDOException
            && (null !== $row['poolID'] || 'placing' !== $row['state']);
        $this->_restoreFail($writes, $row, $told ? $e->getMessage() : _('The database refused the result'));
    }
    /**
     * Logs why the restores of a pool wait, once per reason while the
     * service runs.
     *
     * @param array  $row    A restore of the pool.
     * @param string $reason Why.
     *
     * @return void
     */
    private function _poolWaits(array $row, string $reason): void
    {
        $key = $row['poolID'] . ' ' . $reason;
        if (isset($this->poolWaits[$key])) {
            return;
        }
        $this->poolWaits[$key] = true;
        self::outall(
            sprintf(
                ' * %s',
                sprintf(
                    _('Restores from the pool %1$s (ID %2$d) of node ID %3$d wait: %4$s'),
                    addcslashes($row['poolPath'], "\0..\37\177"),
                    $row['poolID'],
                    $row['nodeID'],
                    addcslashes($reason, "\0..\37\177")
                )
            )
        );
    }
    /**
     * Fails a restore and logs it.
     *
     * @param ArchiveWrites $writes  The writer.
     * @param array         $row     The restore.
     * @param string        $message Why.
     *
     * @return void
     */
    private function _restoreFail($writes, array $row, $message)
    {
        unset($this->placeStarts[$row['id']]);
        $writes->restoreFail($row['id'], $message, $row['nodeID'], $row['poolID']);
        self::outall(
            sprintf(
                ' * %s',
                sprintf(
                    _('Restore of generation %1$d of image ID %2$d failed: %3$s'),
                    $row['generation'],
                    $row['sourceImageID'],
                    addcslashes((string)$message, "\0..\37\177")
                )
            )
        );
    }
    /**
     * What a restore's files are checked against: the manifest rows of the
     * generation when there are any, else the ingest's .done list.
     *
     * @param array  $row       The restore.
     * @param string $ftppath   The ftppath.
     * @param string $serverDir The per-server archive folder.
     *
     * @return array|null ['files' => [path => ['size' => int|null,
     *                    'sha256' => string]], 'checked' => 'manifest' or
     *                    'ingest']; null when there is nothing, which fails
     *                    the restore
     */
    private function _restoreExpected(array $row, $ftppath, $serverDir)
    {
        $manifest = (new ImageManifestFileManager())->forGeneration(
            $row['sourceImageID'],
            $row['generation']
        );
        $expected = [];
        foreach ($manifest as $path => $info) {
            $expected[(string)$path] = ['size' => (int)$info['size'], 'sha256' => (string)$info['sha256']];
        }
        if (count($expected) > 0) {
            return ['files' => $expected, 'checked' => 'manifest'];
        }
        $done = ImageArchiveStore::readDone($ftppath, $serverDir, $row['sourceImageID'], $row['generation']);
        foreach ((null === $done ? [] : $done['files']) as $path => $sha) {
            $expected[(string)$path] = ['size' => null, 'sha256' => (string)$sha];
        }
        return count($expected) > 0 ? ['files' => $expected, 'checked' => 'ingest'] : null;
    }
    /**
     * Starts the next restore job of an ftppath (S3): the Place of a
     * `running` restore whose result is ok, else the Start of the oldest
     * `queued` one. A restore that cannot start is failed, and the next is
     * tried; at most one child starts.
     *
     * @param ImageArchiveManager $archives  The rows.
     * @param string              $ftppath   The ftppath.
     * @param string              $serverDir The per-server archive folder.
     * @param string              $uuid      The FOG_UUID setting.
     * @param int[]               $nodeIDs   Its nodes on this machine.
     * @param int|null            $poolID    The pool of the restores; null for
     *                                       those that name none.
     * @param string|null         $poolUuid  As for startChunkIndex().
     *
     * @return bool True when a child started
     */
    private function _restoreStart(
        $archives,
        $ftppath,
        $serverDir,
        $uuid,
        array $nodeIDs,
        ?int $poolID = null,
        ?string $poolUuid = null
    ) {
        $restores = new ImageRestoreManager();
        $writes = static::archiveWrites($nodeIDs);
        $nodeID = (int)min($nodeIDs);
        $poolArg = null === $poolID ? [] : [(string)$poolID];
        // A `placing` restore with no placed list: the place child stopped
        // before it wrote one (the service stopped). Start it again; it
        // resumes without a move. No result at all leaves nothing to resume.
        foreach ($restores->rowsForNodes($nodeIDs, ['placing'], [$poolID ?? 0]) as $row) {
            if ('' !== Image::changingRefusal($row['sourceImageID']) || '' !== Image::changingRefusal($row['newImageID'])) {
                continue;
            }
            $result = ImageArchiveStore::readRestoreResult($ftppath, $serverDir, $row['id'], $poolID);
            if (null === $result) {
                $this->_restoreFail($writes, $row, _('The restore was interrupted'));
                continue;
            }
            if (null !== $result['placed']) {
                unset($this->placeStarts[$row['id']]);
                continue;
            }
            $New = new Image($row['newImageID']);
            $path = $New->isValid() ? (string)$New->get('path') : '';
            if (!$New->isValid() || !ImageArchiveStore::validNewPath($path)) {
                $this->_restoreFail($writes, $row, _('The new image is gone'));
                continue;
            }
            // A child that never counts a try itself (it cannot write the
            // result, or the claim is refused) is stopped here, or this
            // loop, which comes first, would start it for ever and starve
            // every other restore and the sweep.
            if (($this->placeStarts[$row['id']] ?? 0) >= ImageArchiveStore::PLACE_TRIES) {
                // The same text as ImageArchiveStore::place() writes.
                $this->_restoreFail($writes, $row, _('The place was interrupted too often'));
                continue;
            }
            $started = $this->startChunkIndex(
                $ftppath,
                array_merge(['archive-place', $serverDir, $uuid, (string)$row['id'], $path], $poolArg),
                self::_restoreLog($ftppath, $row),
                $nodeID,
                0,
                ['kind' => 'place', 'id' => $row['id'], 'ftppath' => $ftppath, 'serverDir' => $serverDir, 'poolID' => $poolID],
                null,
                $poolUuid
            );
            // Only a child that started counts: no run-as account for a few
            // passes is not an interrupted place.
            if ($started) {
                $this->placeStarts[$row['id']] = ($this->placeStarts[$row['id']] ?? 0) + 1;
            }
            $writes->flush();
            return $started;
        }
        foreach ($restores->rowsForNodes($nodeIDs, ['running'], [$poolID ?? 0]) as $row) {
            if ('' !== Image::changingRefusal($row['sourceImageID']) || '' !== Image::changingRefusal($row['newImageID'])) {
                continue;
            }
            $result = ImageArchiveStore::readRestoreResult($ftppath, $serverDir, $row['id'], $poolID);
            if (null === $result || !$result['ok']) {
                continue;
            }
            // The Place: the restore row and both images must still exist.
            $New = new Image($row['newImageID']);
            $Source = new Image($row['sourceImageID']);
            $path = $New->isValid() ? (string)$New->get('path') : '';
            if (!$New->isValid() || !$Source->isValid() || !ImageArchiveStore::validNewPath($path)) {
                $this->_restoreFail($writes, $row, _('The new image or the source image is gone'));
                continue;
            }
            try {
                $moved = $writes->restoreMove($row['id'], 'running', 'placing', '', $row['nodeID'], $poolID);
            } catch (\PDOException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                $this->_restoreRefused($writes, $row, $e);
                continue;
            }
            if (!$moved) {
                continue;
            }
            $started = $this->startChunkIndex(
                $ftppath,
                array_merge(['archive-place', $serverDir, $uuid, (string)$row['id'], $path], $poolArg),
                self::_restoreLog($ftppath, $row),
                $nodeID,
                0,
                ['kind' => 'place', 'id' => $row['id'], 'ftppath' => $ftppath, 'serverDir' => $serverDir, 'poolID' => $poolID],
                null,
                $poolUuid
            );
            if (!$started) {
                $writes->restoreMove($row['id'], 'placing', 'running', '', $row['nodeID'], $poolID);
            } else {
                // The first start of the place counts too.
                $this->placeStarts[$row['id']] = 1;
            }
            $writes->flush();
            return $started;
        }
        foreach ($restores->rowsForNodes($nodeIDs, ['queued'], [$poolID ?? 0]) as $row) {
            if ('' !== Image::changingRefusal($row['sourceImageID']) || '' !== Image::changingRefusal($row['newImageID'])) {
                continue;
            }
            $state = null;
            foreach ($archives->forImage($row['sourceImageID']) as $archive) {
                if ($archive['generation'] === $row['generation']) {
                    $state = $archive;
                }
            }
            if (null === $state || 'archived' !== $state['state']) {
                $this->_restoreFail($writes, $row, _('The generation is not archived'));
                continue;
            }
            if (!(new Image($row['newImageID']))->isValid()) {
                $this->_restoreFail($writes, $row, _('The new image is gone'));
                continue;
            }
            $want = $this->_restoreExpected($row, $ftppath, $serverDir);
            if (null === $want) {
                $this->_restoreFail($writes, $row, _('Nothing to check against'));
                continue;
            }
            $list = [];
            foreach ($want['files'] as $path => $info) {
                $list[] = ['path' => (string)$path, 'size' => $info['size'], 'sha256' => $info['sha256']];
            }
            if (!$writes->restoreMove($row['id'], 'queued', 'running', '', $row['nodeID'], $poolID)) {
                continue;
            }
            $started = $this->startChunkIndex(
                $ftppath,
                array_merge([
                    'archive-restore',
                    $serverDir,
                    $uuid,
                    (string)$row['sourceImageID'],
                    (string)$row['generation'],
                    (string)$row['id']
                ], $poolArg),
                self::_restoreLog($ftppath, $row),
                $nodeID,
                0,
                ['kind' => 'restore', 'id' => $row['id'], 'ftppath' => $ftppath, 'serverDir' => $serverDir, 'poolID' => $poolID],
                (string)json_encode($list, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                $poolUuid
            );
            if (!$started) {
                $writes->restoreMove($row['id'], 'running', 'queued', '', $row['nodeID'], $poolID);
            }
            $writes->flush();
            return $started;
        }
        $writes->flush();
        return false;
    }
    /**
     * Runs the next step of a restore right after its child was reaped (S3):
     * the restart rules, then the start of the next job. It needs the
     * database, so it runs from the look, after the wait, and never from
     * the reap. At most one child starts. Ingest and sweep stay on the pass.
     *
     * @return void
     */
    protected function _restoreFollow()
    {
        $job = $this->restoreFollow;
        if (null === $job || null !== $this->chunkIndexProc) {
            return;
        }
        $this->restoreFollow = null;
        $this->waitDbReady();
        try {
            $uuid = (string)self::getSetting('FOG_UUID');
            $ftppath = (string)$job['ftppath'];
            $serverDir = ImageArchiveStore::serverDir($uuid);
            $nodeIDs = [];
            foreach ($this->_myNodes() as $StorageNode) {
                if (isset($job['poolID']) || (string)$StorageNode->ftppath === $ftppath) {
                    $nodeIDs[] = (int)$StorageNode->id;
                }
            }
            // The same claim check as the pass: a folder another machine
            // claimed since the pass gets no restore work from here either,
            // or each queued restore would start, be refused and fail.
            if ($nodeIDs && '' !== $serverDir && $serverDir === $job['serverDir']) {
                $archives = new ImageArchiveManager();
                if (isset($job['poolID'])) {
                    $this->_managedRestores($archives, $nodeIDs, $serverDir, $uuid, (int)$job['poolID'], $ftppath);
                } elseif (null === ImageArchiveStore::claimedBy($ftppath, $serverDir, static::_archiveMachineId())) {
                    $this->_restoreSettle($ftppath, $serverDir, $nodeIDs);
                    if (null === $this->chunkIndexProc) {
                        $this->_restoreStart($archives, $ftppath, $serverDir, $uuid, $nodeIDs);
                    }
                }
            }
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s',
                    addcslashes($e->getMessage(), "\0..\37\177")
                )
            );
        }
        $this->releaseDbWhileIdle();
    }

    /**
     * Work only on mounted archive stores that hold an open restore. A
     * follow-up is restricted to the same pool and root as its child.
     */
    private function _managedRestores(
        ImageArchiveManager $archives,
        array $nodeIDs,
        string $serverDir,
        string $uuid,
        ?int $onlyPool = null,
        ?string $onlyRoot = null
    ): void {
        $restores = new ImageRestoreManager();
        $rows = $restores->rowsForNodes(
            $nodeIDs,
            ImageRestoreManager::OPEN_STATES,
            null === $onlyPool ? [] : [$onlyPool]
        );
        $seen = [];
        foreach ($rows as $row) {
            $poolID = $row['poolID'];
            $nodeID = $row['nodeID'];
            if (null === $poolID || isset($seen[$poolID])
                || '' !== Image::changingRefusal($row['sourceImageID']) || '' !== Image::changingRefusal($row['newImageID'])
            ) {
                continue;
            }
            $seen[$poolID] = true;
            // An error of one pool must not stop the others.
            try {
                $store = StoragePaths::archiveStore($nodeID, $poolID, true);
                $root = $store['ftppath'];
                if (null !== $onlyRoot && $root !== $onlyRoot) {
                    continue;
                }
                if (!$row['poolEnabled']) {
                    throw new \RuntimeException(_('The storage pool is disabled'));
                }
                // This logs a missing mount marker itself.
                if (!$this->_archiveMounted($root)) {
                    continue;
                }
                if (!ImageArchiveStore::ownerExists($root, $serverDir)
                    || null !== ImageArchiveStore::claimedBy($root, $serverDir, static::_archiveMachineId())
                ) {
                    throw new \RuntimeException(_('This machine does not own the archive folder'));
                }
                $this->_restoreSettle($root, $serverDir, [$nodeID], $poolID);
                if ($this->_restoreStart($archives, $root, $serverDir, $uuid, [$nodeID], $poolID, $store['uuid'])) {
                    return;
                }
            } catch (\Throwable $error) {
                $this->_poolWaits($row, $error->getMessage());
            }
        }
    }
    /**
     * The log lines of one restore child (S3): each a whole message.
     *
     * @param string $ftppath The ftppath.
     * @param array  $row     The restore.
     *
     * @return array ['subject', 'started', 'done', 'failed']
     */
    private static function _restoreLog($ftppath, array $row)
    {
        $path = addcslashes((string)$ftppath, "\0..\37\177");
        return [
            'subject' => sprintf(
                _('restore of generation %1$d of image ID %2$d on %3$s'),
                $row['generation'],
                $row['sourceImageID'],
                $path
            ),
            'started' => sprintf(
                _('Restore started for generation %1$d of image ID %2$d on %3$s'),
                $row['generation'],
                $row['sourceImageID'],
                $path
            ),
            'done' => sprintf(
                _('Restore child done for generation %1$d of image ID %2$d on %3$s'),
                $row['generation'],
                $row['sourceImageID'],
                $path
            ),
            'failed' => sprintf(
                _('Restore child failed for generation %1$d of image ID %2$d on %3$s'),
                $row['generation'],
                $row['sourceImageID'],
                $path
            )
        ];
    }
    /**
     * The log lines of one archive child (#2331): each a whole message.
     *
     * @param string $ftppath    The ftppath.
     * @param int    $imageID    The image; 0 for a sweep.
     * @param int    $generation The generation.
     *
     * @return array ['subject', 'started', 'done', 'failed']
     */
    private static function _archiveLog($ftppath, $imageID = 0, $generation = 0)
    {
        // A path can hold a control character, which would forge a log line.
        $path = addcslashes((string)$ftppath, "\0..\37\177");
        if ($imageID < 1) {
            return [
                'subject' => sprintf(_('archive sweep of %s'), $path),
                'started' => sprintf(_('Archive sweep started for %s'), $path),
                'done' => sprintf(_('Archive sweep done for %s'), $path),
                'failed' => sprintf(_('Archive sweep failed for %s'), $path)
            ];
        }
        return [
            'subject' => sprintf(
                _('archive of generation %1$d of image ID %2$d on %3$s'),
                $generation,
                $imageID,
                $path
            ),
            'started' => sprintf(
                _('Archive started for generation %1$d of image ID %2$d on %3$s'),
                $generation,
                $imageID,
                $path
            ),
            'done' => sprintf(
                _('Archive child done for generation %1$d of image ID %2$d on %3$s'),
                $generation,
                $imageID,
                $path
            ),
            'failed' => sprintf(
                _('Archive failed for generation %1$d of image ID %2$d on %3$s; the next pass tries again'),
                $generation,
                $imageID,
                $path
            )
        ];
    }
    /**
     * The log lines of one chunk-index child (#2487): each a whole message,
     * never a message built from translated parts.
     *
     * @param string      $node  The node's label, escaped.
     * @param string|null $path  The image path, escaped; null for a sweep.
     * @param int         $id    The image id.
     *
     * @return array ['subject', 'started', 'done', 'failed']
     */
    private static function _chunkIndexLog($node, $path = null, $id = 0)
    {
        if (null === $path) {
            return [
                'subject' => sprintf(_('sweep on node %s'), $node),
                'started' => sprintf(_('Chunk index started for the sweep on node %s'), $node),
                'done' => sprintf(_('Chunk index done for the sweep on node %s'), $node),
                'failed' => sprintf(_('Chunk index failed for the sweep on node %s'), $node)
            ];
        }
        return [
            'subject' => sprintf(
                _('image %1$s (ID %2$d) on node %3$s'),
                $path,
                $id,
                $node
            ),
            'started' => sprintf(
                _('Chunk index started for image %1$s (ID %2$d) on node %3$s'),
                $path,
                $id,
                $node
            ),
            'done' => sprintf(
                _('Chunk index done for image %1$s (ID %2$d) on node %3$s'),
                $path,
                $id,
                $node
            ),
            'failed' => sprintf(
                _('Chunk index failed for image %1$s (ID %2$d) on node %3$s'),
                $path,
                $id,
                $node
            )
        ];
    }
    /**
     * The images of a node that qualify for a chunk index (#2487): Verified
     * on this node at the image's current generation, no capture queued or
     * running, and no failed child since the last pass with nothing else to
     * index. Protected so a test can stand in for the database.
     *
     * @param int   $nodeID   The node.
     * @param array $imageIDs The enabled images of the node's group.
     *
     * @return array<int, array{path: string, generation: int}> by image id
     */
    protected function chunkIndexImages($nodeID, array $imageIDs)
    {
        $ids = array_map('intval', $imageIDs);
        sort($ids, SORT_NUMERIC);
        $verifications = new ImageVerificationManager();
        $images = [];
        foreach ($ids as $id) {
            if (isset($this->chunkIndexFailed[(int)$nodeID][$id])) {
                continue;
            }
            $row = $verifications->currentRow($id, $nodeID);
            if (null === $row
                || ImageIntegrity::VERIFIED !== $row['state']
                || $row['generation'] !== self::currentGeneration($id)
                || ImageIntegrity::isBeingCaptured($id)
            ) {
                continue;
            }
            $path = Route::getIds('image', ['id' => $id], 'path');
            $images[$id] = ['path' => (string)array_shift($path), 'generation' => $row['generation']];
        }
        return $images;
    }
    /**
     * The image the next chunk-index child indexes (#2487).
     *
     * The images go by id. For each, the files are listed with walk(), and
     * only the header line of each index is read: no hash work. The first
     * image with a file whose index is missing or stale (its file is
     * missing, its format or params differ, its size or mtime differ from
     * the file, or its sha256 is all zeros) is the one. An image whose
     * folder does not resolve to exactly <ftppath>/<image path> (a link) is
     * skipped, with a log line: chunk-index.php refuses it, so choosing it
     * would block the rest. Writes nothing.
     *
     * @param string $ftppath The node's ftppath.
     * @param array  $images  image id => image path: the qualifying images.
     * @param array  $nested  Folders owned by other images below this image.
     *
     * @return array|null ['id' => int, 'path' => string, 'files' =>
     *                    string[]], every file of the image; null when every
     *                    index is current
     */
    public static function chunkIndexTarget($ftppath, array $images, array $nested = [])
    {
        ksort($images, SORT_NUMERIC);
        $realRoot = realpath((string)$ftppath);
        if (false === $realRoot) {
            return null;
        }
        $chunker = new ImageChunker(
            (string)$ftppath,
            function ($line) {
                self::outall(sprintf(' | %s', $line));
            }
        );
        foreach ($images as $id => $path) {
            $path = trim((string)$path, '/');
            $folder = self::imageFolder($ftppath, $path);
            if (null === $folder) {
                continue;
            }
            if (realpath($folder) !== $realRoot . '/' . $path) {
                self::outall(
                    sprintf(
                        ' | %s: %s',
                        _('Chunk index skipped an image folder that resolves elsewhere'),
                        addcslashes($folder, "\0..\37\177")
                    )
                );
                continue;
            }
            $files = array_map('strval', array_keys((array)self::walk($folder)));
            $files = array_values(array_filter($files, static function ($file) use ($nested) {
                return null === Image::insideFolder($file, $nested);
            }));
            foreach ($files as $file) {
                if ($chunker->needsIndex($path, $file)) {
                    return ['id' => (int)$id, 'path' => $path, 'files' => $files];
                }
            }
        }
        return null;
    }
    /**
     * The command and the environment that run chunk-index.php as the storage
     * account. Every start of that script gets them here.
     *
     * The launch copies every rule of the replication lftp (#2366): the
     * account is STORAGE_FTP_USERNAME (_runAsAccount()), the command is
     * setpriv with --init-groups (_setprivPath()), the argv is an array (no
     * shell), and the environment is the clean one of _runAsEnv(). An
     * account that does not resolve, a uid or gid of 0, or no setpriv
     * refuses the start: there is no fallback to root (A19).
     *
     * @param string      $ftppath  The root that the script works in.
     * @param array       $args     The mode and its arguments.
     * @param string|null $poolUuid As for startChunkIndex().
     *
     * @return array{refusal: string, cmd: string[], env: array<string, string>}
     *               refusal is '' when it may start, 'account' when it cannot
     *               run as the account, 'script' when a file is not there
     */
    private static function _chunkIndexLaunch(string $ftppath, array $args, ?string $poolUuid): array
    {
        $runAs = static::_runAsAccount();
        $setpriv = static::_setprivPath();
        if (!$runAs || 0 === $runAs['uid'] || 0 === $runAs['gid'] || !$setpriv) {
            return ['refusal' => 'account', 'cmd' => [], 'env' => []];
        }
        $script = static::_chunkIndexScript();
        $classFile = static::_chunkerClassFile();
        if (null === $script || null === $classFile) {
            return ['refusal' => 'script', 'cmd' => [], 'env' => []];
        }
        return [
            'refusal' => '',
            'cmd' => array_merge(
                [
                    $setpriv,
                    '--reuid=' . $runAs['uid'],
                    '--regid=' . $runAs['gid'],
                    '--init-groups',
                    '--',
                    PHP_BINARY,
                    $script,
                    $classFile,
                    $ftppath
                ],
                array_map('strval', $args)
            ),
            // Root's environment must not reach a process that runs as the
            // account. The worker's own pid: a child whose worker died before
            // it first read its parent sees another parent and stops at once.
            'env' => (null === $poolUuid ? [] : ['FOG_POOL_UUID' => $poolUuid])
                + static::_runAsEnv($runAs) + ['FOG_CHUNK_PARENT' => (string)getmypid()]
        ];
    }
    /**
     * Starts chunk-index.php in the background, as the storage account
     * (#2487). It is never waited for: reapChunkIndex() collects it.
     * _chunkIndexLaunch() has the rules of the launch.
     *
     * @param string     $ftppath The node's ftppath: the root of its index.
     * @param array      $args    ['index', <image path>, <file>...],
     *                            ['sweep'], or an archive mode (#2331).
     * @param array      $log     The log lines, from _chunkIndexLog() or
     *                            _archiveLog().
     * @param int        $nodeID  The node id.
     * @param int        $imageID The image id; 0 for a sweep or an archive
     *                            job.
     * @param array|null $job     The archive job; null for the chunk index.
     * @param string|null $stdin  The child's standard input (the restore's
     *                            expected list); null for /dev/null.
     * @param string|null $poolUuid The recorded filesystem UUID of the storage
     *                            pool that $ftppath is (#3999). The child does
     *                            nothing on another disk. Null in the node's
     *                            own folder.
     *
     * @return bool True when the child started
     */
    protected function startChunkIndex(
        $ftppath,
        array $args,
        array $log,
        $nodeID = 0,
        $imageID = 0,
        $job = null,
        $stdin = null,
        ?string $poolUuid = null
    ) {
        // One child per service. A handle not reaped yet, running or ended,
        // holds the place, so its stderr is always read before the next.
        if (null !== $this->chunkIndexProc) {
            return false;
        }
        $launch = self::_chunkIndexLaunch((string)$ftppath, $args, $poolUuid);
        if ('' !== $launch['refusal']) {
            self::outall(sprintf(
                ' * %s',
                'account' === $launch['refusal'] ? _('Chunk index skipped: no storage account') : $log['failed']
            ));
            return false;
        }
        $index = $this->startingIndex ?? null;
        $descriptors = [
            0 => null === $stdin ? ['file', '/dev/null', 'r'] : ['pipe', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['pipe', 'w']
        ];
        $guard = null;
        if (null !== $index) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if (false === $pair) {
                return false;
            }
            [$guard, $descriptors[3]] = $pair;
        }
        try {
            $proc = proc_open(
                $launch['cmd'],
                $descriptors,
                $pipes,
                null,
                $launch['env']
            );
        } finally {
            if (null !== $guard) {
                fclose($descriptors[3]);
            }
        }
        if (!is_resource($proc)) {
            if (null !== $guard) {
                fclose($guard);
            }
            self::outall(sprintf(' * %s', $log['failed']));
            return false;
        }
        if (null !== $guard) {
            stream_set_blocking($guard, false);
        }
        // The restore's expected list. A child that ended early closes its
        // end, and the write then fails: its stderr says why.
        if (null !== $stdin) {
            for ($sent = 0, $total = strlen($stdin); $sent < $total;) {
                $n = @fwrite($pipes[0], substr($stdin, $sent));
                if (false === $n || 0 === $n) {
                    break;
                }
                $sent += $n;
            }
            fclose($pipes[0]);
        }
        stream_set_blocking($pipes[2], false);
        $this->chunkIndexProc = [
            'proc' => $proc,
            'stderr' => $pipes[2],
            'log' => $log,
            'node' => (int)$nodeID,
            'image' => (int)$imageID,
            'buffer' => '',
            'job' => $job,
            // The index child only: its placement, the socket it asks on, the
            // question without an answer, the release of the lock that its
            // last answer took, and whether that lock was busy.
            'index' => $index,
            'guard' => $guard,
            'asked' => '',
            'free' => null,
            'busy' => false
        ];
        self::outall(sprintf(' * %s', $log['started']));
        return true;
    }
    /**
     * Collects the chunk-index.php child when it has ended (#2487).
     *
     * The look calls this on every tick, and so does each full pass. It
     * never waits. Each call reads what the child wrote to stderr, so a long
     * child never blocks on a full pipe, and logs each whole line. When the
     * child has ended, it logs the rest, closes the handle and clears it. A
     * non-zero exit logs the "failed" line with the exit code, and the
     * choice skips that image until the node has nothing else to index; it
     * changes no verification result. A control character in a child line
     * is escaped, so the child cannot forge a line of the root log.
     *
     * @return void
     */
    protected function reapChunkIndex()
    {
        if (null === $this->chunkIndexProc) {
            return;
        }
        if (is_resource($this->chunkIndexProc['guard'] ?? null)) {
            $this->_answerIndexChild();
        }
        $child = $this->chunkIndexProc;
        // The exit code is in the first status that shows the end only.
        $status = proc_get_status($child['proc']);
        $ended = !$status['running'];
        $read = stream_get_contents($child['stderr']);
        $buffer = $child['buffer'] . (false === $read ? '' : $read);
        $lines = explode("\n", $buffer);
        // The last part has no "\n" yet, unless the child has ended. A line
        // that long is logged as it is.
        $rest = (string)array_pop($lines);
        if ($ended || strlen($rest) > 4096) {
            $lines[] = $rest;
            $rest = '';
        }
        foreach ($lines as $line) {
            if ('' !== trim($line)) {
                self::outall(
                    sprintf(
                        ' | %s: %s',
                        $child['log']['subject'],
                        addcslashes(rtrim($line), "\0..\37\177")
                    )
                );
            }
        }
        if (!$ended) {
            $this->chunkIndexProc['buffer'] = $rest;
            return;
        }
        if (null !== ($child['free'] ?? null)) {
            ($child['free'])();
        }
        if (is_resource($child['guard'] ?? null)) {
            fclose($child['guard']);
        }
        fclose($child['stderr']);
        proc_close($child['proc']);
        $this->chunkIndexProc = null;
        $job = $child['job'] ?? null;
        if (is_array($job) && 'deploy-prepare' === $job['kind']) {
            $this->deploymentResult = [
                'id' => $job['id'],
                'nodeID' => $job['nodeID'],
                'poolID' => $job['poolID'] ?? null,
                'state' => 0 === (int)$status['exitcode'] ? 'ready' : 'failed',
            ];
        }
        $ingest = is_array($job) && 'ingest' === $job['kind'];
        // A restore or place step ended, whatever its exit: the next step
        // of that restore is due (see _restoreFollow()). A flag only.
        if (is_array($job) && in_array($job['kind'], ['restore', 'place'], true)) {
            $this->restoreFollow = $job;
        }
        // An ingest that wrote .done forgets the last sweep's inputs, here
        // as well as in the settle, and whatever its exit (it exits 1 when
        // only the pending folder delete failed): the row can be removed by
        // cascade before any pass completes it, and its recipe folder must
        // still go with a sweep. A file read only, no database.
        $wroteDone = $ingest
            && (0 === (int)$status['exitcode']
                || null !== ImageArchiveStore::readDone(
                    $job['ftppath'],
                    $job['serverDir'],
                    $job['imageID'],
                    $job['generation']
                ));
        if ($wroteDone) {
            unset($this->archiveSwept[$job['ftppath']]);
        }
        // Busy files are no failure, and the log has the reason already. The
        // next pass tries the image again.
        if (!empty($child['busy'])) {
            return;
        }
        if (0 !== (int)$status['exitcode']) {
            if ($child['image'] > 0) {
                $this->chunkIndexFailed[$child['node']][$child['image']] = true;
            }
            // A failed ingest (#2331): the row stays pending and waits its
            // turn ($archiveFailed). The store files it left go with the
            // next sweep that runs. No database here: the look reaps with
            // the connection released, so the next pass completes rows from
            // .done.
            if ($ingest) {
                $this->archiveFailed[$job['id']] = true;
            }
            // A failed sweep waits for the retry time or for new inputs, so a
            // failure that repeats cannot take the one child place on every
            // pass. Without a retry a `deleting` row could stay for ever.
            if (is_array($job) && 'sweep' === $job['kind'] && isset($this->archiveSwept[$job['ftppath']])) {
                $this->archiveSwept[$job['ftppath']][3] = time();
            }
            // A failed claim (#2857) is not started again for an hour.
            if (is_array($job) && 'claim' === $job['kind']) {
                $this->archiveClaimFailed[$job['ftppath']] = time();
            }
            self::outall(
                sprintf(
                    ' * %s (%d)',
                    $child['log']['exited'] ?? $child['log']['failed'],
                    (int)$status['exitcode']
                )
            );
            return;
        }
        self::outall(sprintf(' * %s', $child['log']['done']));
    }
    /**
     * Answers what the index child asks on its socket: '?' before it reads a
     * file, '!' before it puts an index in place. '+' is yes, '-' is no.
     *
     * The '+' to '!' holds the lock on the image files until the next question
     * or the end of the child. Between passes the database connection is
     * closed: it is opened for the answers and closed again.
     *
     * @return void
     */
    private function _answerIndexChild(): void
    {
        $child = $this->chunkIndexProc;
        $isIdle = !PDODB::isConnected();
        // Each file has two questions, so stay while the next one comes
        // quickly. One tick apart, an image with many files would take hours.
        $until = microtime(true) + self::IDLE_TICK_CAP;
        $wait = 0;
        while (null !== $child['free'] || microtime(true) < $until) {
            if ('' === $child['asked']) {
                $read = [$child['guard']];
                $none = null;
                if (1 !== @stream_select($read, $none, $none, $wait)) {
                    break;
                }
                // A question, or the end of the child: the index is in place.
                if (null !== $child['free']) {
                    ($child['free'])();
                    $child['free'] = null;
                }
                $child['asked'] = (string)fread($child['guard'], 1);
                if ('' === $child['asked']) {
                    break;
                }
            }
            $answer = $this->_indexAnswer($child);
            // No answer now: the child waits, and the next look tries again.
            if ('' === $answer) {
                break;
            }
            $child['asked'] = '';
            @fwrite($child['guard'], $answer);
            $wait = 1;
        }
        $this->chunkIndexProc = $child;
        if ($isIdle) {
            $this->releaseDbWhileIdle();
        }
    }
    /**
     * The answer to one question of the index child.
     *
     * @param array $child The child record. A '+' to '!' sets 'free'.
     *
     * @return string '+', '-', or '' when the database gave no answer
     */
    private function _indexAnswer(array &$child): string
    {
        $placement = $child['index']['placement'];
        $node = $child['index']['node'];
        $free = null;
        try {
            $this->waitDbReady();
            if ('!' === $child['asked']) {
                $free = StorageNode::lockImageFiles(
                    $child['image'],
                    (string)$node->ip,
                    $placement['folder'] ?? $placement['root'],
                    0
                );
                if (null === $free) {
                    // A lock that the database could not give is not busy.
                    (new ImageVerificationManager())->dbNow();
                    $child['busy'] = true;
                    self::outall(
                        sprintf(
                            ' | %s: %s',
                            $child['log']['subject'],
                            _('Another process uses the image files, so no index is written; the next pass tries again')
                        )
                    );
                    return '-';
                }
            }
            if ($placement !== $this->imageWorkPlacement(new Image($child['image']), $node)) {
                // An image that could not be read looks like one that is
                // gone. This read throws when the database is the reason.
                (new ImageVerificationManager())->dbNow();
                self::outall(
                    sprintf(
                        ' | %s: %s',
                        $child['log']['subject'],
                        _('The image changed during the read, so no index is written')
                    )
                );
                return '-';
            }
            $child['free'] = $free;
            $free = null;
            return '+';
        } catch (\PDOException $e) {
            self::outall(sprintf(' | %s: %s', $child['log']['subject'], $e->getMessage()));
            return '';
        } catch (\Throwable $e) {
            self::outall(sprintf(' | %s: %s', $child['log']['subject'], $e->getMessage()));
            return '-';
        } finally {
            if (null !== $free) {
                $free();
            }
        }
    }
    /**
     * The installed chunk-index.php: <service dir>/lib, beside service_lib.php.
     * The daemon runs <service dir>/FOGImageVerify/FOGImageVerify, so the
     * path comes from the daemon's own script, as the installer laid it out.
     *
     * @return string|null null when it is missing or a link
     */
    protected static function _chunkIndexScript()
    {
        $self = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
        if (false === $self) {
            return null;
        }
        $script = dirname($self, 2) . '/lib/chunk-index.php';
        return !is_link($script) && is_file($script) ? $script : null;
    }
    /**
     * The real path of ImageChunker.php, from this daemon's own autoloader.
     * chunk-index.php requires it and nothing else.
     *
     * @return string|null
     */
    protected static function _chunkerClassFile()
    {
        $file = (new \ReflectionClass(ImageChunker::class))->getFileName();
        $real = is_string($file) ? realpath($file) : false;
        return false === $real ? null : $real;
    }
    /**
     * Hashes the snapin files and the Storage Sync files of one node (#2429).
     *
     * The replicator on the master compares a snapin or a sync file above
     * 10 MiB in full only when this node has a fresh row for it. The rows
     * are stored here and nothing else: no manifest and no verification row.
     * A file that did not change since the last pass is not read again.
     *
     * The snapins are the enabled ones the node's group is associated with.
     * The sync items are every enabled one that replicates: the replicator
     * copies each of them to every node (nodesInEveryGroup), associated or
     * not. An item with a Sync now for this node counts too, also when it
     * does not replicate by itself (#3848). On a storage node that is only one
     * that waits for its full hash: see _syncNowFolders().
     *
     * @param object $StorageNode The node this machine is.
     *
     * @return void
     */
    private function _hashItemFiles($StorageNode)
    {
        $nodeID = (int)$StorageNode->id;
        $snapinIDs = (array)Route::getIds(
            'snapingroupassociation',
            ['storagegroupID' => $StorageNode->storagegroupID],
            'snapinID'
        );
        $snapinIDs = count($snapinIDs) < 1 ? [] : (array)Route::getIds(
            'snapin',
            ['id' => $snapinIDs, 'isEnabled' => [1], 'toReplicate' => [1]]
        );
        $snapins = 0;
        foreach ($snapinIDs as $snapinID) {
            $file = (array)Route::getIds(
                'snapin',
                ['id' => (int)$snapinID],
                'file'
            );
            $snapins += self::hashSnapin(
                $nodeID,
                (string)$StorageNode->snapinpath,
                (string)array_shift($file)
            );
            $this->lookForDeploys();
        }
        $syncFiles = 0;
        $syncIDs = (array)Route::getIds(
            'syncpath',
            ['isEnabled' => [1], 'toReplicate' => [1]]
        );
        $paths = [];
        foreach ($syncIDs as $syncID) {
            $path = (array)Route::getIds(
                'syncpath',
                ['id' => (int)$syncID],
                'path'
            );
            $paths[(int)$syncID] = (string)array_shift($path);
        }
        foreach ($paths + self::_syncNowFolders($nodeID, false) as $path) {
            $syncFiles += self::hashSyncItem(
                $nodeID,
                (string)$StorageNode->ftppath,
                $path,
                function () {
                    $this->lookForDeploys();
                }
            );
        }
        self::outall(
            sprintf(
                ' * %s: %d, %s: %d',
                _('Snapin files with a hash'),
                $snapins,
                _('Sync files with a hash'),
                $syncFiles
            )
        );
    }
    /**
     * The sync items that have a Sync now for one node of this machine
     * (#3848).
     *
     * A storage node cannot read the requests. The main server names only
     * those that wait for a full hash, so there $due makes no difference.
     *
     * @param int  $nodeID The node.
     * @param bool $due    True for the items that wait for a full hash only.
     *
     * @return array [itemID => folder]; empty without an answer
     */
    private static function _syncNowFolders(int $nodeID, bool $due): array
    {
        try {
            if (NodeWrites::active()) {
                NodeWrites::route(['op' => 'syncNow', 'kind' => 'due', 'nodes' => [$nodeID]], $result);
                $folders = NodeWrites::accepted($result) ? (array)($result['folders'] ?? []) : [];
            } else {
                $folders = $due ? SyncNow::due([$nodeID]) : SyncNow::folders([$nodeID]);
            }
        } catch (\Throwable $e) {
            self::outall(' * ' . sprintf(_('Sync now: %s'), addcslashes($e->getMessage(), "\0..\37\177")));
            return [];
        }
        return array_map('strval', array_column($folders, 'path', 'item'));
    }
    /**
     * Hashes the files of each sync item that a Sync now waits for (#3848).
     * It is done only when these hashes are stored. The full pass is an hour
     * apart by default, so the 60 second look does it too. A file that did not
     * change since its last hash is not read again.
     *
     * @param array $StorageNodes The nodes this machine is.
     *
     * @return void
     */
    private function _hashSyncNow(array $StorageNodes): void
    {
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1) {
            return;
        }
        foreach ($StorageNodes as $StorageNode) {
            foreach (self::_syncNowFolders((int)$StorageNode->id, true) as $path) {
                self::hashSyncItem(
                    (int)$StorageNode->id,
                    (string)$StorageNode->ftppath,
                    $path,
                    function () {
                        $this->lookForDeploys();
                    }
                );
                // A storage node holds the rows back until this.
                FileHashCache::flush();
            }
        }
    }
    /**
     * Verifies one image on one node and records the result. Protected so a
     * test of the look can stand in for the image row and the node.
     *
     * @param object $StorageNode The node this machine is.
     * @param int    $imageID     The image.
     * @param bool   $tick        True from the 60 second look.
     *
     * @return bool False after an error that was logged
     */
    protected function _verifyImage($StorageNode, $imageID, $tick = false)
    {
        unset(
            $this->verifiedPlacements[(int)$StorageNode->id][$imageID],
            $this->_ofMaster[(int)$StorageNode->id][$imageID],
            $this->_waits[(int)$StorageNode->id][$imageID]
        );
        // Before the image is read: a request that comes after this moment
        // is not cleared below.
        $passStart = (new ImageVerificationManager())->dbNow();
        $Image = new Image($imageID);
        if (!$Image->isValid()) {
            return true;
        }
        $name = (string)$Image->get('name');
        $generation = (int)$Image->get('generation');
        $fromMaster = $this->_masterCheck($StorageNode, $imageID, $generation);
        if ('wait' === $fromMaster['do']) {
            // No line: the look comes here again and again. The flag stays.
            $this->_waits[(int)$StorageNode->id][$imageID] = time() + self::MASTER_LOOK;
            return true;
        }
        self::outall(
            sprintf(
                ' * %s: %s, %s: %d',
                _('Trying image verification for'),
                $name,
                _('ID'),
                $imageID
            )
        );
        // The shared answer: the replicator asks the same question
        // (ImageIntegrity::isBeingCaptured()).
        if (ImageIntegrity::isBeingCaptured($imageID)) {
            self::outall(
                sprintf(' | %s: %s', $name, _('A capture is queued or running'))
            );
            return true;
        }
        // Files in the folder are not of the image's engine, so a manifest
        // of them would let a deploy run (#3690). The request is answered:
        // without the clear, each look comes here again.
        if ('' !== ImagingEngine::dataRefusal($Image, false)) {
            self::outall(
                sprintf(' | %s: %s', $name, _('The image has no data: the imaging engine was changed'))
            );
            (new ImageVerificationManager())->clearRequested($imageID, (int)$StorageNode->id, $passStart);
            return true;
        }
        $nodeID = (int)$StorageNode->id;
        $free = null;
        $isBusy = false;
        try {
            $placement = $this->imageWorkPlacement($Image, $StorageNode);
            if (null === $placement) {
                // An unusable pool is not tried again in this look.
                return !isset($this->poolRefused[$nodeID][$imageID]);
            }
            $isCurrent = function () use ($StorageNode, $imageID, $placement) {
                return $placement === $this->imageWorkPlacement(new Image($imageID), $StorageNode);
            };
            // The last check and the writes after it hold the lock on the image
            // files. The hash before them does not: it can take hours, and a
            // capture or an engine change must not wait for it.
            $lockCurrent = function () use ($StorageNode, $imageID, $nodeID, $placement, $isCurrent, &$free, &$isBusy) {
                // A wait inside lockImageFiles() keeps the lock on the image while
                // it waits for the one on the folder. Here nothing is kept.
                for ($waited = 0; $waited <= self::FILES_WAIT && null === $free; $waited++) {
                    if ($waited > 0) {
                        sleep(1);
                    }
                    $free = StorageNode::lockImageFiles(
                        $imageID,
                        (string)$StorageNode->ip,
                        $placement['folder'] ?? $placement['root'],
                        0
                    );
                }
                if (null === $free) {
                    $isBusy = true;
                    throw new \RuntimeException(
                        _('Another process uses the image files, so no result is written; a later check tries again')
                    );
                }
                unset($this->busyLogged[$nodeID][$imageID]);
                return $isCurrent();
            };
            if ('take' === $fromMaster['do']
                && $this->_takeFromMaster($StorageNode, $imageID, $name, $generation, $placement, $fromMaster['master'], $passStart, $lockCurrent, $free)
            ) {
                return true;
            }
            $manifests = static::archiveWrites([$nodeID])->manifests($nodeID);
            self::withSlot(
                function () use (
                    $StorageNode,
                    $imageID,
                    $name,
                    $generation,
                    $placement,
                    $isCurrent,
                    $lockCurrent,
                    $tick,
                    $manifests,
                    $Image,
                    $nodeID,
                    &$free
                ) {
                    try {
                        // The wait for a slot can be long.
                        if (!$isCurrent()) {
                            self::outall(
                                sprintf(
                                    ' | %s: %s',
                                    $name,
                                    _('The image changed during the check, so no result is written')
                                )
                            );
                            return false;
                        }
                        $canBuild = null !== $placement['folder']
                            && 1 === (int)$StorageNode->isMaster
                            && ImageSource::isSource((int)$StorageNode->storagegroupID, $imageID)
                            && !ImageSource::isLanding($imageID);
                        // With two masters FOG does not know which one has
                        // the newest copy, so none records a manifest
                        // (#4582).
                        try {
                            $isShared = ImageSource::hasManyMasters($imageID);
                        } catch (\RuntimeException $e) {
                            // Only a node that records needs the answer. A
                            // group with no master is still compared.
                            if ($canBuild) {
                                throw $e;
                            }
                            $isShared = false;
                        }
                        $written = null;
                        $recorded = self::serveImage(
                            new ImageVerificationManager(),
                            $manifests,
                            $nodeID,
                            $imageID,
                            $name,
                            $generation,
                            $placement['folder'],
                            $placement['root'],
                            $canBuild && !$isShared,
                            $lockCurrent,
                            $tick,
                            (string)$StorageNode->name,
                            array_column(Image::foldersInside($placement['path'], $imageID), 'below'),
                            WimImport::importedIndex($Image) > 0
                                ? (new ImageArchiveManager())->importedWimFile($imageID, $generation)
                                : null,
                            $placement['engine'],
                            $written,
                            $isShared
                                ? _('Not checked: the storage group has more than one master node. Keep only the one that has the newest copy.')
                                : ''
                        );
                        // Only what this pass wrote: the row can still hold
                        // the Verified result of another pool.
                        if ($placement['managed'] && ImageIntegrity::VERIFIED === $written) {
                            $this->verifiedPlacements[$nodeID][$imageID] = $placement;
                        }
                        return $recorded;
                    } finally {
                        if (null !== $free) {
                            $free();
                        }
                        // Storage nodes report the file hashes of one image together (#2988).
                        FileHashCache::flush();
                    }
                },
                (int)self::getSetting('IMAGEVERIFYMAXJOBS'),
                $name
            );
        } catch (\Throwable $e) {
            // A refused baseline or a failed read leaves the next pass to try again.
            if (ApiArchiveWrites::E_UNAVAILABLE !== $e->getCode()) {
                // A request that waits for busy files comes here on every
                // look, so that line is logged once until they are free.
                if (!$isBusy || !isset($this->busyLogged[$nodeID][$imageID])) {
                    self::outall(sprintf(' | %s: %s', $name, $e->getMessage()));
                }
                if ($isBusy) {
                    $this->busyLogged[$nodeID][$imageID] = true;
                }
                return false;
            }
        }
        return true;
    }

    /**
     * What a node does about its own check when it has the image on the image
     * store of its master (#4248, ADR 0076): the files are read once.
     *
     * @param object $StorageNode The node this machine is.
     * @param int    $imageID     The image.
     * @param int    $generation  Its generation now.
     *
     * @return array{do: string, master: int} do: as
     *               ImageVerificationManager::masterCheck(), 'own' on each error
     */
    private function _masterCheck($StorageNode, int $imageID, int $generation): array
    {
        $own = ['do' => 'own', 'master' => 0];
        if (1 === (int)$StorageNode->isMaster) {
            return $own;
        }
        try {
            $nodeID = (int)$StorageNode->id;
            $master = StorageNode::groupMasterID((int)$StorageNode->storagegroupID);
            if (null === $master || $master === $nodeID) {
                return $own;
            }
            $do = (new ImageVerificationManager())->masterCheck($imageID, $nodeID, $master, $generation);
            return 'own' !== $do && StorePlaces::isImageShared($imageID, $nodeID, $master)
                ? ['do' => $do, 'master' => $master]
                : $own;
        } catch (\Throwable $e) {
            return $own;
        }
    }
    /**
     * Takes the Verified result of the master for a node that has the same
     * files now. The proof is for one generation and one folder, so both must be
     * the same after it, while the lock on the image files is held.
     *
     * @param object        $StorageNode The node this machine is.
     * @param int           $imageID     The image.
     * @param string        $name        Its name, for the log.
     * @param int           $generation  Its generation from before the proof.
     * @param array         $placement   imageWorkPlacement() from before it.
     * @param int           $masterID    The master.
     * @param string        $passStart   The database clock from before the proof.
     * @param callable      $lockCurrent Takes the lock, and says whether the
     *                                   placement is the same.
     * @param callable|null $free        Ends the lock; null while there is none.
     *
     * @return bool false when the node must check the files itself
     */
    private function _takeFromMaster(
        $StorageNode,
        int $imageID,
        string $name,
        int $generation,
        array $placement,
        int $masterID,
        string $passStart,
        callable $lockCurrent,
        ?callable &$free
    ): bool {
        $nodeID = (int)$StorageNode->id;
        if (null === $placement['folder']
            || $generation !== $placement['generation']
            || ($this->_masterOff[$nodeID] ?? 0) > time()
        ) {
            return false;
        }
        $asked = microtime(true);
        if (!$this->isFolderOfMaster($StorageNode, $imageID, $placement['folder'])) {
            if (microtime(true) - $asked >= $this->slowAnswer) {
                $this->_masterOff[$nodeID] = time() + self::MASTER_OFF;
            }
            return false;
        }
        $rows = new ImageVerificationManager();
        try {
            if (!$lockCurrent()) {
                return false;
            }
            // One second less: the clock gives whole seconds.
            $since = gmdate('Y-m-d H:i:s', (int)strtotime($passStart . ' UTC') - 1);
            if (false === $rows->takeVerified($imageID, $nodeID, $masterID, $generation, 0, $since)) {
                return false;
            }
            // It also answers 0 when it refused: a check found a problem here or
            // on the master, or one has a new mark of a repair. Then the node
            // reads the files itself.
            if (!$rows->hasResultOf($imageID, $nodeID, $masterID, $generation)
                || $rows->repairedAfter($imageID, $nodeID, $since)
            ) {
                return false;
            }
            $this->_ofMaster[$nodeID][$imageID] = rtrim($placement['root'], '/');
            // A storage node asks the main server for each write.
            if (0 !== $rows->requestedFlag($imageID, $nodeID)) {
                $rows->clearRequested($imageID, $nodeID, $passStart);
            }
        } finally {
            if (null !== $free) {
                $free();
                $free = null;
            }
        }
        self::outall(
            sprintf(
                ' | %s: %s',
                $name,
                _('This node uses the image store of its master, so the result of the master counts here')
            )
        );
        return true;
    }
    /**
     * ImagePull::isFolderOfMaster(). A test replaces it.
     *
     * @return bool
     */
    protected function isFolderOfMaster($StorageNode, int $imageID, string $folder): bool
    {
        return static::imagePull(static function ($line): void {
            self::outall($line);
        })->isFolderOfMaster($StorageNode, $imageID, $folder);
    }

    /**
     * The node-local placement of eligible image work, including the observed mount.
     *
     * @return array{root: string, folder: ?string, path: string, engine: string,
     *               generation: int, mount: array, managed: bool, alias: string,
     *               uuid: ?string}|null
     */
    protected function imageWorkPlacement(Image $image, object $node): ?array
    {
        $id = (int)$image->get('id');
        if (!$image->isValid()
            || 1 !== (int)$image->get('isEnabled')
            || '' !== Image::changingRefusal($id)
            || '' !== ImagingEngine::dataRefusal($image, false)
            || ImageIntegrity::isBeingCaptured($id)
        ) {
            unset($this->poolRefused[(int)$node->id][$id]);
            return null;
        }
        // Managed storage uses the proven local mount. Unmanaged storage has
        // historically used the FTP path here, including on chrooted nodes.
        clearstatcache(true);
        try {
            $pool = StoragePaths::placement($image, new StorageNode((int)$node->id), true);
            $root = $pool['managed'] ? $pool['path'] : $pool['ftppath'];
            // A node with no FTP path goes on: its result is Unavailable.
            $stat = @stat($root);
            if ($pool['managed'] && (false === $stat || !is_dir($root))) {
                throw new \RuntimeException(sprintf(_('Storage path %s is unavailable'), $root));
            }
        } catch (\PDOException $e) {
            // A database error says nothing about the placement.
            throw $e;
        } catch (\RuntimeException $e) {
            // Every look comes here, so the reason is logged once.
            if ($e->getMessage() !== ($this->poolRefused[(int)$node->id][$id] ?? null)) {
                $this->poolRefused[(int)$node->id][$id] = $e->getMessage();
                self::outall(sprintf(' | %s: %s', (string)$image->get('name'), $e->getMessage()));
            }
            return null;
        }
        unset($this->poolRefused[(int)$node->id][$id]);
        $path = (string)$image->get('path');
        return [
            'root' => $root,
            'folder' => self::imageFolder($root, $path),
            'path' => $path,
            'engine' => (string)$image->get('engine'),
            'generation' => (int)$image->get('generation'),
            'mount' => false === $stat ? [] : [$stat['dev'], $stat['ino']],
            'managed' => $pool['managed'],
            'alias' => $pool['ftppath'],
            'uuid' => $pool['uuid']
        ];
    }

    /**
     * A file name as a text column can hold it.
     *
     * A name that the database cannot hold is written as JSON: a byte that is
     * not UTF-8 is \ufffd, and a character above U+FFFF is its two \u codes.
     *
     * @param string $name The relative path.
     *
     * @return string
     */
    public static function shownName(string $name): string
    {
        return FileHashManager::storablePath($name)
            ? $name
            : (string)json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }
    /**
     * Runs one verification inside a cluster-wide slot (IMAGEVERIFYMAXJOBS).
     *
     * With the cap on and every slot taken, it waits SLOT_WAIT seconds and
     * tries again. The wait is logged once for each image, not each retry. The
     * slot is released in `finally`, so a throw from the verification cannot
     * keep it. The connection must stay open while the slot is held: a
     * silent reconnect drops the lock, which makes the cap soft and never
     * unsafe (see VerifySlots).
     *
     * @param callable $serve The verification: returns its own result.
     * @param int      $max   IMAGEVERIFYMAXJOBS; 0 is no cap.
     * @param string   $name  The image name, for the log.
     *
     * @return mixed What $serve returns
     */
    public static function withSlot(callable $serve, $max, $name)
    {
        $slot = VerifySlots::acquire($max);
        if (null === $slot) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $name,
                    _('All verification slots are in use, so this check waits for one')
                )
            );
        }
        while (null === $slot) {
            if (null !== self::$slotSleeper) {
                (self::$slotSleeper)(self::SLOT_WAIT);
            } else {
                sleep(self::SLOT_WAIT);
            }
            $slot = VerifySlots::acquire($max);
        }
        try {
            return $serve();
        } finally {
            VerifySlots::release($slot);
        }
    }
    /**
     * Verifies one image folder on one node and records the result.
     *
     * The part of _verifyImage() that reads the flag, hashes, and writes the
     * row. It takes its stores as arguments so a test drives the real code.
     *
     * A DUE pass (ImageIntegrity::DUE, served by the 60 second look: $tick)
     * can run before the copy that marked it is complete: the replicator
     * marks at delete time, and lftp copies after, and can stall on a retry.
     * A due pass records only a Verified result. Any other result (a file
     * missing, young, unreadable, or partial and failing on size or hash)
     * writes no row and leaves the flag. The row keeps its last state and the
     * next look retries. The full pass (not $tick) always records, so a copy that
     * genuinely fails is shown after at most one full pass.
     *
     * A SCHEDULED pass (ImageIntegrity::SCHEDULED) hashes every file again,
     * like a REQUESTED one, and records every result, from the look as well,
     * except Unavailable: a young file (a file still written, or just
     * recopied) gives that result, so the look keeps the flag and tries again.
     * A real Failed result is recorded. The row keeps its state until then,
     * so a deploy under Require Verified is not refused while the check runs.
     *
     * @param object        $verifications The ImageVerificationManager.
     * @param object        $manifests     The ImageManifestFileManager.
     * @param int           $nodeID        The node.
     * @param int           $imageID       The image.
     * @param string        $name          The image name, for the log.
     * @param int           $generation    The image's generation now.
     * @param string|null   $folder        See verifyFolder(); null when the
     *                                     image path is not valid.
     * @param string        $root          The node's ftppath.
     * @param bool          $canBuild      See verifyFolder().
     * @param callable|null $isCurrent     See verifyFolder().
     * @param bool          $tick          True from the 60 second look.
     * @param string        $nodeName      The node's name, for the audit rows.
     * @param array         $nested        See verifyFolder().
     * @param array|null    $imported      See verifyFolder().
     * @param string        $engine        See verifyFolder().
     * @param string|null   $written       Set to the state that this pass
     *                                     wrote; null when it wrote none, or
     *                                     the main server did not accept it.
     * @param string        $noManifest    See verifyFolder().
     *
     * @return bool True when a row was written
     */
    public static function serveImage(
        $verifications,
        $manifests,
        $nodeID,
        $imageID,
        $name,
        $generation,
        $folder,
        $root,
        $canBuild,
        $isCurrent,
        $tick,
        $nodeName,
        array $nested = [],
        ?array $imported = null,
        string $engine = ImagingEngine::PARTCLONE,
        ?string &$written = null,
        string $noManifest = ''
    ) {
        $written = null;
        // The clock of the database, taken before the flag is read: a
        // request that arrives later than this keeps its flag (R6).
        $passStart = $verifications->dbNow();
        $flag = $verifications->requestedFlag($imageID, $nodeID);
        // An administrator's request and the schedule both read every file
        // again. Only the request shows Pending; a scheduled pass keeps the
        // row's state until it has a result.
        $force = ImageIntegrity::REQUESTED === $flag
            || ImageIntegrity::SCHEDULED === $flag;
        $started = time();
        if (null === $folder) {
            $result = [
                'state' => ImageIntegrity::UNAVAILABLE,
                'failures' => [],
                'message' => _('The image path is not valid.')
            ];
        } else {
            $check = static function (bool $isForced) use ($nodeID, $imageID, $generation, $folder, $root, $canBuild, $manifests, $isCurrent, $flag, $nested, $imported, $engine, $noManifest): array {
                return self::verifyFolder(
                    $nodeID,
                    $imageID,
                    $generation,
                    $folder,
                    $root,
                    $isForced,
                    $canBuild,
                    $manifests,
                    $isCurrent,
                    ImageIntegrity::REQUESTED === $flag,
                    $nested,
                    $imported,
                    $engine,
                    $noManifest
                );
            };
            $result = $check($force);
            // The node had the newer result of its master (#4248), so the
            // hashes here are older than the read time that the row shows. To
            // write them would move that time back, and the copy could expire.
            if (!$force && ImageIntegrity::VERIFIED === $result['state'] && !empty($result['readAt'])) {
                $row = $verifications->currentRow($imageID, $nodeID);
                if (null !== $row && $generation === (int)$row['generation'] && (string)($row['readAt'] ?? '') > $result['readAt']) {
                    $result = $check(true);
                }
            }
        }
        // The manifest was written, whatever becomes of the result below, so
        // the row is written here (#2429, ADR 0021).
        if (!empty($result['built'])) {
            self::auditBaseline($imageID, $name, $generation, $nodeID, $nodeName);
        }
        // A recapture during the pass makes every hash above the old
        // generation's. Nothing is written for the image: the next pass
        // starts from the new generation (R6).
        if (!empty($result['superseded'])
            || (null !== $isCurrent && !$isCurrent())
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $name,
                    _('The image changed during the check, so no result is written')
                )
            );
            return false;
        }
        // A due pass from the look: the copy may still be on its way. A
        // missing file, a young file and a partial file that lftp left
        // waiting on a retry all look like a failure here, so the look
        // records only a Verified result. Anything else keeps the flag and
        // the last state: the next look tries again, and the full pass, which
        // always records, has the last word.
        // A scheduled pass is withheld for one result only: Unavailable,
        // which is what a young file gives (a file still being written, or
        // just recopied). A real Failed result from a scheduled pass is
        // recorded. The flag stays, so the look retries the young file.
        if ($tick
            && empty($result['final'])
            && (
                (ImageIntegrity::DUE === $flag
                    && ImageIntegrity::VERIFIED !== $result['state'])
                || (ImageIntegrity::SCHEDULED === $flag
                    && ImageIntegrity::UNAVAILABLE === $result['state'])
            )
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $name,
                    _('The copy is not confirmed yet, so no result is written; the next look tries again')
                )
            );
            // When the scheduled pass read files and only young ones are
            // left, its forced read is done: those files now have a fresh
            // hash. Keeping SCHEDULED would read the whole image again on
            // every look while the young file settles, so it drops to DUE,
            // which reads only what changed. A pass that read nothing (the
            // folder cannot be read) keeps SCHEDULED, so the forced read
            // still happens once the folder is back.
            if (ImageIntegrity::SCHEDULED === $flag
                && ($result['read'] ?? 0) > 0
            ) {
                $verifications->demoteScheduled($imageID, $nodeID);
            }
            return false;
        }
        // The repair window (#2429). After the replicator marked the copy to
        // delete or recopy a file here, the copy is on its way, and the pass
        // can read it before lftp is done. For one full pass interval any
        // pass, the full pass included, records only a Verified result. The
        // row stays Pending. When the window has passed, a Failed result is
        // recorded as usual. The row alone decides, whatever
        // IMAGEVERIFYREPAIR says (#4321).
        // An administrator's request (REQUESTED) is exempt: the administrator
        // asked for the truth, and a withheld forced pass would read every
        // file again on each 60 second look for the whole window.
        if (ImageIntegrity::VERIFIED !== $result['state']
            && empty($result['final'])
            && ImageIntegrity::REQUESTED !== $flag
            && $verifications->repairWindowOpen(
                $imageID,
                $nodeID,
                self::_repairWindowSeconds()
            )
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $name,
                    _('The copy is being repaired; no result is written yet')
                )
            );
            // A scheduled pass already read every file. Keeping SCHEDULED
            // would force that full read on every look, so it drops to DUE,
            // which reads only what changed (as for a young file above).
            if (ImageIntegrity::SCHEDULED === $flag) {
                $verifications->demoteScheduled($imageID, $nodeID);
            }
            return false;
        }
        $now = self::storageNow();
        $values = [
            'generation' => $generation,
            'state' => $result['state'],
            'lastAttempt' => $now,
            'duration' => max(0, time() - $started),
            // The true count and a capped list (ImageIntegrity).
            'failures' => ImageIntegrity::encodeFailures($result['failures']),
            'message' => mb_substr((string)$result['message'], 0, 1000)
        ];
        if (ImageIntegrity::VERIFIED === $result['state']) {
            $values['lastSuccess'] = $now;
            $values['lastSuccessGeneration'] = $generation;
            // When the oldest file of the copy was read. Only a Verified
            // result moves it, so a Failed pass keeps the last good read.
            $values['readAt'] = $result['readAt'] ?? null;
            // A Verified copy is repaired: the window closes and the count
            // starts over (#2429).
            $values['repairAt'] = null;
            $values['repairAttempts'] = 0;
        }
        if (ImageIntegrity::FAILED === $result['state']
            && !$verifications->repairWindowOpen(
                $imageID,
                $nodeID,
                self::_repairWindowSeconds()
            )
        ) {
            // A Failed result after the window ends the repair. Clear the
            // window, or a later Verified result (an admin's fix by hand)
            // would read as the end of a repair that is not running. The
            // count stays, so the cap holds. An administrator's Failed
            // INSIDE the window keeps it: lftp may still finish the recopy,
            // and the Verified result after it ends that repair.
            $values['repairAt'] = null;
        }
        // A Verified result is written only if the replicator did not mark
        // the copy after this pass began reading (#2429, #4321). The
        // pass read a file that may be deleted since, so its Verified result
        // would overwrite Pending, and the copy would show Verified with a
        // file missing. The test is in the one upsert (record()). The row
        // stays Pending and DUE, and the next look reads again.
        $guarded = ImageIntegrity::VERIFIED === $result['state'];
        // The row as it is before this result replaces it (auditResult()).
        $before = (ImageIntegrity::FAILED === $result['state']
            || ImageIntegrity::VERIFIED === $result['state'])
            ? $verifications->currentRow($imageID, $nodeID)
            : null;
        if (null !== $isCurrent && !$isCurrent()) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $name,
                    _('The image changed during the check, so no result is written')
                )
            );
            return false;
        }
        $isAccepted = false !== $verifications->record(
            $imageID,
            $nodeID,
            $values,
            $guarded ? $passStart : null
        );
        if ($guarded
            && $verifications->repairedAfter($imageID, $nodeID, $passStart)
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $name,
                    _('The copy changed during the check; no result is written')
                )
            );
            return false;
        }
        $written = $isAccepted ? $result['state'] : null;
        self::auditResult(
            $before,
            $result['state'],
            $generation,
            count($result['failures']),
            $result['failures'][0] ?? null,
            $imageID,
            $name,
            $nodeID,
            $nodeName
        );
        // Only the request this pass served: a later one keeps its flag.
        $verifications->clearRequested($imageID, $nodeID, $passStart);
        self::outall(
            sprintf(
                ' | %s: %s %s',
                $name,
                $result['state'],
                $result['message']
            )
        );
        return true;
    }
    /**
     * Writes the image.baseline.created row of a manifest (#2429, ADR 0021).
     *
     * Public for NodeReportEndpoint: the main server writes the row when it
     * applies the baseline report of a storage node (#3443).
     *
     * @param int    $imageID    The image.
     * @param string $name       The image name.
     * @param int    $generation The generation of the manifest.
     * @param int    $nodeID     The node that hashed the files.
     * @param string $nodeName   The node's name.
     *
     * @return void
     */
    public static function auditBaseline($imageID, $name, $generation, $nodeID, $nodeName)
    {
        self::_auditImage(
            Audit::IMAGE_BASELINE_CREATED,
            Audit::SOURCE_IMAGE_VERIFY,
            $imageID,
            $name,
            sprintf(
                'Baseline built for generation %d on node %s',
                $generation,
                self::_nodeLabel($nodeName, $nodeID)
            )
        );
    }
    /**
     * Writes the audit row of a recorded result, when it is an event (#2429,
     * ADR 0021).
     *
     * A Failed result is an event only when the copy was not already Failed
     * at this generation. A Verified result ends a repair only when a repair
     * was running: the row has an attempt at this generation and a window
     * time. A distribution has no attempt, and a repair that ended in Failed
     * after its window has no window time.
     *
     * Public for NodeReportOps: the main server writes the row when it
     * applies the verify record of a storage node (#3443).
     *
     * @param array|null $before     ImageVerificationManager::currentRow()
     *                               from before the result was written.
     * @param string     $state      The result.
     * @param int        $generation The generation of the result.
     * @param int        $problems   The number of problems. A Failed result
     *                               with none is a pull that stopped, not a
     *                               check, and writes no row.
     * @param array|null $first      The first problem: path, problem.
     * @param int        $imageID    The image.
     * @param string     $name       The image name.
     * @param int        $nodeID     The node.
     * @param string     $nodeName   The node's name.
     *
     * @return void
     */
    public static function auditResult(
        $before,
        $state,
        $generation,
        $problems,
        $first,
        $imageID,
        $name,
        $nodeID,
        $nodeName
    ) {
        $sameGeneration = null !== $before
            && (int)$generation === (int)$before['generation'];
        if (ImageIntegrity::FAILED === $state
            && $problems > 0
            && !($sameGeneration && ImageIntegrity::FAILED === $before['state'])
        ) {
            // The text names the node and the first problem, never the whole
            // list.
            self::_auditImage(
                Audit::IMAGE_VERIFY_FAILED,
                Audit::SOURCE_IMAGE_VERIFY,
                $imageID,
                $name,
                sprintf(
                    'Verification failed on node %s: %d problem(s), first: %s %s',
                    self::_nodeLabel($nodeName, $nodeID),
                    $problems,
                    $first['problem'] ?? '',
                    self::shownName((string)($first['path'] ?? ''))
                ),
                Audit::FAILED
            );
        }
        if (ImageIntegrity::VERIFIED === $state
            && $sameGeneration
            && $before['repairAttempts'] > 0
            && null !== $before['repairAt']
        ) {
            // The copy the replicator repaired has verified.
            self::_auditImage(
                Audit::IMAGE_REPAIR_SUCCEEDED,
                Audit::SOURCE_IMAGE_VERIFY,
                $imageID,
                $name,
                sprintf(
                    'Repair verified on node %s',
                    self::_nodeLabel($nodeName, $nodeID)
                )
            );
        }
    }
    /**
     * Runs the service.
     *
     * @return void
     */
    public function serviceRun()
    {
        $this->_commonOutput();
        parent::serviceRun();
    }
}
