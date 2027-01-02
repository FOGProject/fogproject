<?php
/**
 * A storage node pulls its group's verified images from its master over
 * HTTPS.
 *
 * PHP version 7.4+
 *
 * @category ImagePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentToken;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\ImageChunker;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\StorePlaces;
use FOG\Util\StoreProof;
use FOG\Util\WimFile;
use FOG\Util\WimImport;

/**
 * A storage node pulls its group's verified images from its master over
 * HTTPS (ADR 0046, step 2).
 *
 * FOGSyncReplicator runs one pull pass at the end of each cycle, in the
 * foreground, for each record on this machine that is not a master and has
 * pullHttps = 1. For each image where StorageNode::pullEligible() is true,
 * this class (root) reads the database, signs and makes every HTTP request
 * to the master's service/content.php, and decides. A child,
 * FOGSyncReplicator/imagepull.php, runs as the storage account through
 * setpriv and is the only process that opens a path under the node's
 * ftppath. The protocol between the two is in imagepull.php. To ask the
 * master whether both have one folder, StoreProof also makes and removes a
 * probe file in the image folder, with commands of the storage account.
 * Without a clear answer, nothing in that folder changes (askMaster()).
 *
 * Results. A pull that checks every file of the manifest records Verified at
 * the manifest's generation. A failure records Failed, unless the image is no
 * longer eligible: then nothing is written, and the next cycle takes the image
 * by whichever path is then eligible. A pull is not retried over FTP. A pull
 * whose folder is the one of the master reads no file: it takes the Verified
 * result of the master, with its read time, when there is one to take
 * (_takeVerified()).
 *
 * Time. The pass stops starting images and file frames PULL_PASS_SECONDS
 * after it began. The image in progress is paused: it writes no row, its
 * temporary folder is kept, and the next cycle resumes it, because every file
 * already written comes back as `have`.
 *
 * @category ImagePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImagePull extends FOGBase
{
    /**
     * The folder of the pull's temporary files under the node's ftppath.
     * Image::save() refuses an image path that starts with it.
     *
     * @var string
     */
    const PULL_DIR = '.fog-pull';
    /**
     * The bytes that must stay free on the storage root on top of the files
     * a pull fetches. The same value as the child's FREE_RESERVE.
     *
     * @var int
     */
    const FREE_RESERVE = 268435456;
    /**
     * The longest a machine's pull pass starts new images and files, in
     * seconds.
     *
     * @var int
     */
    const PULL_PASS_SECONDS = 900;
    /**
     * The longest no byte moves between the daemon and the child, in
     * seconds, before the child is killed.
     *
     * @var int
     */
    const STALL_SECONDS = 300;
    /**
     * The curl connect timeout, in seconds.
     *
     * @var int
     */
    const CONNECT_TIMEOUT = 30;
    /**
     * A request slower than LOW_SPEED_LIMIT bytes per second for
     * LOW_SPEED_TIME seconds is aborted.
     *
     * @var int
     */
    const LOW_SPEED_LIMIT = 1024;
    /**
     * See LOW_SPEED_LIMIT.
     *
     * @var int
     */
    const LOW_SPEED_TIME = 300;
    /**
     * curl's CURLE_INTERFACE_FAILED: it cannot bind the source address.
     * The curl extension defines no constant for it.
     *
     * @var int
     */
    const CURL_BIND_FAILED = 45;
    /**
     * The largest manifest body read, in bytes.
     *
     * @var int
     */
    const MANIFEST_MAX = 67108864;
    /**
     * The bytes of a chunk index kept in memory. A larger index spools to a
     * file in sys_get_temp_dir(), outside the storage tree (A19), so the
     * index is never held whole: PHP CLI's memory_limit is 128M.
     *
     * @var int
     */
    const INDEX_SPOOL_MEMORY = 2097152;
    /**
     * The size of one piece of the index copied to the child, in bytes.
     *
     * @var int
     */
    const COPY_PIECE = 1048576;
    /**
     * The exception code of a child crash. Its message is the reason, in
     * English and untranslated, like the child's own messages; the sentence
     * around it ("Image pull helper stopped: %s") is the one msgid.
     *
     * @var int
     */
    const CRASH = 46002;
    /**
     * The HTTP request: fn(string $url, array $curlOptions, callable $onBody):
     * array ['status' => int, 'error' => string, 'headers' => array,
     * 'connected' => bool]. A missing 'connected' reads as true. The headers
     * are those of the final response, by lower-case name. $onBody(
     * string $chunk, int $status): bool takes each piece of the body and
     * answers false to abort. A Range request sets CURLOPT_RANGE in the
     * options. Null uses curl. A test sets it.
     *
     * @var callable|null
     */
    public static $fetcher = null;
    /**
     * The stall timeout; a test lowers it.
     *
     * @var int
     */
    protected $stallSeconds = self::STALL_SECONDS;
    /**
     * When the pass began.
     *
     * @var int
     */
    private $_passStart = 0;
    /**
     * The storage roots of the pass: root => ['node' => a record of it,
     * 'keep' => the names of the temporary folders that stay].
     *
     * @var array
     */
    private $_roots = [];
    /**
     * The records of this machine that pull in this pass: the sweep removes
     * the temporary folders of these only.
     *
     * @var int[]
     */
    private $_ownIDs = [];
    /**
     * The receiver roots chunkSources() found in this pass: "node:image" =>
     * root, null when it cannot be used. It only picks chunk folders. A move
     * or a record must ask receiverRoot() again.
     *
     * @var array
     */
    private $_chunkRoots = [];
    /**
     * What the images in Recently Deleted need, as itemNeedingAt() of
     * RecycleBin keeps it for this pass (#3834).
     *
     * @var array
     */
    private $_binNeeds = [];
    /**
     * The record and the image of the pull in progress, once its receiver is
     * resolved: _failed() asks for the pool again. Null before that.
     *
     * @var array|null
     */
    private $_receiving = null;
    /**
     * The storage account, or null when there is none.
     *
     * @var array|null
     */
    private $_runAs;
    /**
     * The setpriv path, or null.
     *
     * @var string|null
     */
    private $_setpriv;
    /**
     * The child's environment.
     *
     * @var array
     */
    private $_env;
    /**
     * The installed imagepull.php, or null.
     *
     * @var string|null
     */
    private $_script;
    /**
     * The log: fn(string $line).
     *
     * @var callable
     */
    private $_log;
    /**
     * The running child: proc, in, out, buffer. Null when none runs.
     *
     * @var array|null
     */
    private $_child = null;
    /**
     * Builds the pass.
     *
     * @param array|null  $runAs   ['uid', 'gid', 'name', 'dir'] of the storage
     *                             account (FOGService::_runAsAccount())
     * @param string|null $setpriv The setpriv path (FOGService::_setprivPath())
     * @param array       $env     The child's clean environment
     * @param string|null $script  The installed imagepull.php
     * @param callable    $log     fn(string $line)
     *
     * @return void
     */
    public function __construct(
        ?array $runAs,
        ?string $setpriv,
        array $env,
        ?string $script,
        callable $log
    ) {
        $this->_runAs = $runAs;
        $this->_setpriv = $setpriv;
        $this->_env = $env;
        $this->_script = $script;
        $this->_log = $log;
    }
    /**
     * The records on this machine that pull: enabled, not a master, and
     * pullHttps = 1, found the way ImageVerify::_myNodes() finds a node.
     *
     * @return array the node objects
     */
    public static function localPullNodes(): array
    {
        self::getIPAddress();
        $nodes = [];
        foreach ((array)Route::getIds('storagenode', ['isEnabled' => 1, 'pullHttps' => 1]) as $id) {
            $nodeIP = Route::getIds('storagenode', ['id' => $id], 'ip');
            $ip = self::resolveHostname((string)array_shift($nodeIP));
            if (!in_array($ip, self::$ips)) {
                continue;
            }
            $StorageNode = self::storageNodeItem($id);
            if (!$StorageNode || 1 === (int)$StorageNode->isMaster) {
                continue;
            }
            $nodes[] = $StorageNode;
        }
        return $nodes;
    }
    /**
     * Whether a manifest path is safe as text. The same rule as the child's
     * ImagePullChild::safePath(): relative, no `.`, `..` or empty segment, no
     * backslash, only [A-Za-z0-9._/-].
     *
     * @param string $path The path.
     *
     * @return bool
     */
    public static function safePath(string $path): bool
    {
        if (1 !== preg_match('#^[A-Za-z0-9._/-]+$#', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ('' === $part || '.' === $part || '..' === $part) {
                return false;
            }
        }
        return true;
    }
    /**
     * Runs the pass for every pulling record of this machine.
     *
     * @param array $nodes The records (localPullNodes()).
     *
     * @return void
     */
    public function run(array $nodes): void
    {
        $this->_passStart = $this->now();
        $this->_roots = [];
        $this->_ownIDs = array_map('intval', array_column($nodes, 'id'));
        $this->_chunkRoots = [];
        $this->_binNeeds = [];
        // The images whose receiver cannot be resolved now. Any root can hold
        // their staged files, so every sweep of this pass keeps them.
        $unplaced = [];
        $complete = false;
        // The sweep runs once for each storage root, after both passes. It
        // empties every .fog-pull/<id> but a kept one. After an exception (a
        // database error in record(), say) the keep lists are not complete,
        // so it does not run, and the next good pass cleans up. A child still
        // running is killed in both cases.
        try {
            foreach ($nodes as $node) {
                $this->noteRoot($node);
                // Keep an interrupted image in its receiver pool.
                foreach ($this->_timeUp() ? $this->eligibleIDs($node) : $this->pullNode($node) as $imageID) {
                    $stage = self::_stageOf((int)$imageID, (int)$node->id);
                    try {
                        $receiver = $this->_receiver($node, (int)$imageID);
                    } catch (\RuntimeException $error) {
                        $unplaced[] = $stage;
                        continue;
                    }
                    $this->noteRoot($receiver);
                    $this->_roots[self::sweepKey($receiver)]['keep'][] = $stage;
                }
            }
            // The pull from independent FOG servers (ADR 0055). It runs when
            // no node pulls too.
            if (!$this->_timeUp()) {
                $this->remotePass();
            }
            $complete = true;
        } finally {
            $this->_killChild();
            if (!$complete) {
                $this->_line(_('The image pull pass stopped early. The cleanup of the staged files was skipped.'));
            }
            foreach ($complete ? $this->_roots : [] as $root => $entry) {
                try {
                    $keep = $this->remoteKeep((string)$root);
                } catch (\RuntimeException $error) {
                    $this->_line(_('The staged pulls could not be checked. The cleanup was skipped.'));
                    continue;
                }
                $this->sweep($entry['node'], array_merge($entry['keep'], $unplaced, $keep));
            }
        }
    }
    /**
     * The name of the temporary folder of an image that a node pulls from its
     * master. It has the ID of the node: on a shared NAS, two machines can have
     * files of one image in .fog-pull (#4248). A pull from an independent FOG
     * server uses the image ID alone, because only the main server makes one.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The record that pulls.
     *
     * @return string
     */
    private static function _stageOf(int $imageID, int $nodeID): string
    {
        return "$imageID.$nodeID";
    }
    /**
     * The storage root of a record: its ftppath without a trailing slash.
     * Two records with one root share one sweep.
     *
     * @param object $node The record.
     *
     * @return string
     */
    public static function rootOf($node): string
    {
        $root = rtrim((string)$node->ftppath, '/');
        return '' === $root ? '/' : $root;
    }
    /**
     * The key of a storage root in the sweep: the real path of the ftppath,
     * so a folder and a symlink to it are one root; the rootOf() text when
     * the path does not resolve.
     *
     * @param object $node The record.
     *
     * @return string
     */
    public static function sweepKey($node): string
    {
        $real = realpath((string)$node->ftppath);
        return false === $real ? self::rootOf($node) : $real;
    }
    /**
     * Notes a record whose storage root the sweep must visit. A record of a
     * root that is already noted adds nothing.
     *
     * @param object $node The record: ftppath, name.
     *
     * @return void
     */
    public function noteRoot($node): void
    {
        $root = self::sweepKey($node);
        if (!isset($this->_roots[$root])) {
            $this->_roots[$root] = ['node' => $node, 'keep' => []];
        }
    }
    /**
     * The ids of the images a record pulls now.
     *
     * @param object $node The record.
     *
     * @return array
     */
    public function eligibleIDs($node): array
    {
        $ids = [];
        foreach ($this->imageIDs((int)$node->storagegroupID) as $imageID) {
            if ($this->eligible((int)$node->id, (int)$imageID)) {
                $ids[] = (int)$imageID;
            }
        }
        return $ids;
    }
    /**
     * The values of the Verified row a finished pull records, for a source.
     *
     * @param int         $generation The generation the copy is verified at.
     * @param int         $started    When the image started, Unix seconds.
     * @param int         $clock      The pass's clock now, Unix seconds.
     * @param string|null $readAt     The oldest read time of the copy.
     *
     * @return array the fields of ImageVerificationManager::record()
     */
    public static function verifiedValues(int $generation, int $started, int $clock, $readAt): array
    {
        $now = self::storageNow();
        return [
            'generation' => $generation,
            'state' => ImageIntegrity::VERIFIED,
            'lastAttempt' => $now,
            'duration' => max(0, $clock - $started),
            'failures' => ImageIntegrity::encodeFailures([]),
            'message' => '',
            'lastSuccess' => $now,
            'lastSuccessGeneration' => $generation,
            'readAt' => null === $readAt ? $now : min($readAt, $now),
            'repairAt' => null,
            'repairAttempts' => 0
        ];
    }
    /**
     * Logs one line of the pass, for the remote pass.
     *
     * @param string $line The line, without the leading mark.
     *
     * @return void
     */
    public function line(string $line): void
    {
        $this->_line($line);
    }
    /**
     * The clock of the pass, in Unix seconds.
     *
     * @return int
     */
    public function clock(): int
    {
        return $this->now();
    }
    /**
     * Whether the pass has run PULL_PASS_SECONDS.
     *
     * @return bool
     */
    public function timeUp(): bool
    {
        return $this->_timeUp();
    }
    /**
     * The master of a node as the source of one image.
     *
     * @param object $node    The record.
     * @param array  $master  The group's master, as masterRow().
     * @param int    $imageID The image.
     *
     * @return ImagePullNodeSource
     */
    private function _nodeSource($node, array $master, int $imageID): ImagePullNodeSource
    {
        return new ImagePullNodeSource(
            $node,
            $master,
            $imageID,
            [
                'now' => function (): int {
                    return $this->now();
                },
                'secret' => function (): string {
                    return $this->secret();
                },
                'eligible' => function (int $nodeID, int $id): bool {
                    return $this->eligible($nodeID, $id);
                },
                'record' => function (int $id, int $nodeID, array $values): void {
                    $this->record($id, $nodeID, $values);
                },
                'log' => function (string $line): void {
                    $this->line($line);
                }
            ]
        );
    }
    /**
     * Whether the folder of an image on this node is the one of its master now,
     * with a live file (StoreProof). For ImageVerify, also on a node that pulls
     * nothing. The caller knows from the records that the two are one store. It
     * throws nothing: each doubt is a no.
     *
     * @param object $node    The record: id, storagegroupID.
     * @param int    $imageID The image.
     * @param string $folder  The folder of the image on this node.
     *
     * @return bool
     */
    public function isFolderOfMaster($node, int $imageID, string $folder): bool
    {
        try {
            $master = $this->masterRow((int)$node->storagegroupID);
            return null !== $master
                && null !== $this->_runAs
                && null !== $this->_setpriv
                && 1 === (int)$master['ngmServeHttps']
                && '' !== trim((string)$master['ngmTlsPin'])
                && StoreProof::SEEN === $this->askMaster($node, $this->_nodeSource($node, $master, $imageID), $imageID, $folder)[0];
        } catch (\Throwable $e) {
            return false;
        }
    }
    /**
     * Pulls the eligible images of one record, by id.
     *
     * @param object $node The record: id, name, ftppath, storagegroupID.
     *
     * @return array the ids whose temporary folder stays: every eligible
     *               image whose result was not done or failed (a cut, a
     *               pause, a wait or a stop keeps its staged files), and the eligible
     *               images after a paused one, which this pass did not reach
     */
    public function pullNode($node): array
    {
        $master = $this->masterRow((int)$node->storagegroupID);
        if (null === $master) {
            return [];
        }
        $keep = [];
        $paused = false;
        foreach ($this->imageIDs((int)$node->storagegroupID) as $imageID) {
            if (!$this->eligible((int)$node->id, (int)$imageID)) {
                continue;
            }
            if ($paused) {
                $keep[] = (int)$imageID;
                continue;
            }
            $result = $this->pullImage(
                $node,
                $this->_nodeSource($node, $master, (int)$imageID),
                (int)$imageID
            );
            if (!in_array($result, ['done', 'failed'], true)) {
                $keep[] = (int)$imageID;
            }
            // A cut ends one image; a pause ends the pass.
            $paused = 'paused' === $result;
        }
        return $keep;
    }
    /**
     * The pass of ADR 0055: the images pulled from independent FOG servers.
     * A test replaces it.
     *
     * @return void
     */
    protected function remotePass(): void
    {
        // Remote servers, their tokens and their link rows are the main
        // server's (#2999).
        if (!FOGService::isMainServer()) {
            return;
        }
        $this->remote()->pass();
    }
    /**
     * The local image ids the remote pass keeps staged files for on a
     * storage root: the linked images that are pulling or moving there
     * (ADR 0055, decision 11). The sweep of a root keeps these with the ids
     * pullNode() returns. A test replaces it.
     *
     * @param string $root The storage root.
     *
     * @return array
     */
    protected function remoteKeep(string $root): array
    {
        if (!FOGService::isMainServer()) {
            return [];
        }
        return $this->remote()->keepIds($root);
    }
    /**
     * The remote pass of this puller. A test replaces it.
     *
     * @return RemotePull
     */
    protected function remote(): RemotePull
    {
        return new RemotePull($this);
    }
    /**
     * Pulls one image: the manifest, the child's listing, each needed file,
     * and the result. The same for a node pull and a remote pull: the source
     * makes the requests and records the results.
     *
     * @param object          $target  The record that holds the image: id,
     *                                 ftppath, storagegroupID.
     * @param ImagePullSource $src     Where the bytes come from.
     * @param int             $imageID The local image.
     *
     * @return string done, failed, cut, paused, waiting or stopped
     */
    public function pullImage($target, ImagePullSource $src, int $imageID): string
    {
        try {
            return $this->_pullImage($target, $src, $imageID);
        } finally {
            // A storage node reports the hash rows of one image together
            // (#2988, ADR 0062). Nothing to send on the main server.
            $this->flushHashes();
        }
    }
    /**
     * The body of pullImage().
     *
     * @param object          $target  The target record.
     * @param ImagePullSource $src     Where the bytes come from.
     * @param int             $imageID The local image.
     *
     * @return string done, failed, cut, paused, waiting or stopped
     */
    private function _pullImage($target, ImagePullSource $src, int $imageID): string
    {
        $this->_receiving = null;
        $started = $this->now();
        $image = $this->imageRow($imageID);
        if (null === $image) {
            return 'stopped';
        }
        $name = addcslashes((string)$image['name'], "\0..\37\177");
        $generation = (int)$image['generation'];
        if ($this->_timeUp()) {
            return $this->_paused($name);
        }
        // The push's refusal (FOGService::runAsRefusal()): never root.
        $refusal = FOGService::runAsRefusal($this->_runAs, $this->_setpriv, 'Image', $name);
        if ('' === $refusal && null === $this->_script) {
            $refusal = sprintf(_('Not syncing %1$s %2$s: the image pull helper is not installed.'), 'Image', $name);
        }
        if ('' !== $refusal) {
            return $this->_failed($src, $name, $generation, $refusal, $started);
        }
        // An engine change ends, and an unmounted pool comes back. Neither is
        // a failure of the image: a Verified copy stays Verified, and a
        // remote link tries again by itself.
        $refusal = ImagingEngine::stateRefusal($image['dataState'] ?? null);
        if ('' !== $refusal) {
            return $this->_waiting($src, $name, $refusal);
        }
        try {
            $receiver = $this->_receiver($target, $imageID);
        } catch (\RuntimeException $error) {
            return $this->_waitingFor($src, $name, $error);
        }
        $this->_receiving = [$target, $imageID];
        $this->noteRoot($receiver);
        $folder = ImageVerify::imageFolder((string)$receiver->ftppath, (string)$image['path']);
        if (null === $folder) {
            return $this->_failed($src, $name, $generation, _('The image path cannot be used'), $started);
        }
        // The other images of this server whose folder is in the image folder
        // (#3549). Their files are not this image's, and nor is a copy that a
        // capture kept. When the read fails, it is not known whose the files
        // are. Nothing is recorded then, and the next pass tries again.
        try {
            $nested = $this->nestedFolders($imageID, (string)$image['path']);
        } catch (\Throwable $e) {
            $this->_line(sprintf(_('Image %1$s: %2$s'), $name, addcslashes($e->getMessage(), "\0..\37\177")));
            return $this->_waiting(
                $src,
                $name,
                _('could not check whether the folder of another image is inside its folder')
            );
        }
        if ([] !== $nested) {
            $this->_line(
                sprintf(
                    _('Image %1$s: these folders inside its folder belong to other images, so they are left out: %2$s'),
                    $name,
                    addcslashes(implode(', ', $nested), "\0..\37\177")
                )
            );
        }
        // A remote pull asks this in its own source, under its locks. A new
        // kind of source is asked here until it does the same.
        $asksHere = !$src instanceof ImagePullRemoteSource;
        $taken = $asksHere ? $this->folderRefusal($receiver, $imageID, (string)$image['path'], $nested) : null;
        if (null !== $taken) {
            return $this->_refused($src, (int)$target->id, $imageID, $name, $generation, (string)$image['path'], $taken);
        }
        if ($asksHere) {
            // A large image takes several passes: do not show an old reason.
            $this->showRefused($imageID, (int)$target->id, $generation, null);
        }
        // Only for two folders that are one store on record: a question costs
        // about a second, and most images have nothing to change. The others
        // are asked about before something changes (#4248).
        $isAsked = $this->_isAttachedToMaster($target, $src, $imageID, $folder);
        if ($isAsked
            && StoreProof::SEEN === $this->askMaster($target, $src, $imageID, $folder)[0]
        ) {
            return $this->_endAsSameStore($target, $src, $imageID, $image, $folder, $started);
        }
        // The manifest.
        $body = '';
        $tooBig = false;
        $answer = $src->request(
            'manifest',
            '',
            function ($chunk, $status) use (&$body, &$tooBig) {
                if (200 !== $status) {
                    return false;
                }
                if (strlen($body) + strlen($chunk) > self::MANIFEST_MAX) {
                    $tooBig = true;
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        if (200 !== $answer['status'] || '' !== $answer['error']) {
            // The network or the server dropping the request is a cut, and
            // the staged files stay (ADR 0055 D10). A refusal, or a body
            // that is too large, fails the image.
            return $this->_failed(
                $src,
                $name,
                $generation,
                !$tooBig && self::isCut($answer) && $src->pausesOnCut()
                    ? sprintf(_('Paused: the manifest request failed (%s). The next pass resumes the pull.'), self::_httpReason($answer))
                    : sprintf(_('The manifest request failed: %s'), self::_httpReason($answer)),
                $started,
                !$tooBig && self::isCut($answer)
            );
        }
        $refused = $src->checkManifest($body);
        if (null !== $refused) {
            return $this->_failed($src, $name, $generation, $refused, $started);
        }
        $manifest = json_decode($body, true);
        $files = is_array($manifest) ? ($manifest['files'] ?? null) : null;
        if (!is_array($files) || !isset($manifest['generation'])
            || !is_int($manifest['generation'])
        ) {
            return $this->_failed($src, $name, $generation, _('The manifest cannot be read'), $started);
        }
        $generation = (int)$manifest['generation'];
        $sizes = [];
        $own = [];
        foreach ($files as $file) {
            $path = is_array($file) ? ($file['path'] ?? null) : null;
            if (!is_string($path) || !self::safePath($path)
                || !is_int($file['size'] ?? null) || $file['size'] < 0
                || !is_string($file['sha256'] ?? null)
                || 1 !== preg_match('/^[0-9a-f]{64}$/', $file['sha256'])
                || isset($sizes[$path])
            ) {
                return $this->_failed($src, $name, $generation, _('The manifest names a path that is not safe'), $started);
            }
            // An older manifest can name the files of another image whose
            // folder is in this one, and those of a kept copy. They are left
            // out of the whole pull, so it never writes over them (#3549).
            if (null !== Image::insideFolder($path, $nested)) {
                continue;
            }
            $sizes[$path] = $file['size'];
            $own[] = $file;
        }
        // Nothing of this image is left. A pull would delete every file the
        // node has of it.
        if ([] === $own && [] !== $files) {
            return $this->_failed(
                $src,
                $name,
                $generation,
                _('The manifest names no file of this image, only files of other images or of kept copies inside its folder'),
                $started
            );
        }
        $files = $own;
        // The cached hash rows, read only: a lookup never touches the file.
        $cached = [];
        foreach (array_keys($sizes) as $path) {
            $row = $this->lookupHash((int)$target->id, FileHashCache::remoteKey($folder, '', (string)$path));
            if (null !== $row) {
                $cached[(string)$path] = $row;
            }
        }
        if (!$this->_startChild()) {
            return $this->_failed($src, $name, $generation, _('The image pull helper could not be started'), $started);
        }
        $kept = 0;
        $fetched = 0;
        // The oldest read time of the copy: a kept file's cached hash time,
        // else now.
        $readAt = null;
        try {
            $this->_writeAll(
                json_encode(
                    [
                        'job' => [
                            'image' => $imageID,
                            'root' => (string)$receiver->ftppath,
                            'folder' => trim((string)$image['path'], '/'),
                            'manifest' => $files,
                            'nested' => array_map([StorageNode::class, 'plainPath'], $nested),
                            'foreign' => Image::foreignPatterns($nested),
                            'cached' => (object)$cached,
                            'sources' => $this->chunkSources($receiver, $imageID, (string)$image['path']),
                            'class' => $this->chunkerClassFile(),
                            'vacant' => $src->keepsLocalFiles(),
                            // Not before the answer at "ready": it can be a
                            // link of the master.
                            'unlink' => !$src instanceof ImagePullNodeSource,
                            'stage' => $src instanceof ImagePullNodeSource ? self::_stageOf($imageID, (int)$target->id) : null,
                            'wim' => $this->_wimJob($src->wimEdition())
                        ]
                    ],
                    JSON_UNESCAPED_SLASHES
                ) . "\n"
            );
            $needs = [];
            $chunkable = [];
            $isLinked = false;
            for (;;) {
                $msg = $this->_readMessage();
                if (isset($msg['listed'])) {
                    if ((int)$msg['listed'] !== count($sizes)) {
                        throw new \RuntimeException('an unexpected reply', self::CRASH);
                    }
                    // The paths the child holds a local index for.
                    foreach ((array)($msg['chunked'] ?? []) as $chunkPath) {
                        $chunkable[(string)$chunkPath] = true;
                    }
                    $isLinked = isset($msg['link']) && !empty($msg['behind']);
                    break;
                }
                if (isset($msg['failed'])) {
                    return $this->_failed($src, $name, $generation, (string)$msg['failed'], $started);
                }
                if (isset($msg['occupied'])) {
                    return $this->_occupied($src, $name);
                }
                if (isset($msg['nospace']) && is_array($msg['nospace'])) {
                    // The child kept the staged files and exits 0; no
                    // in-place fallback.
                    return $this->_failed(
                        $src,
                        $name,
                        $generation,
                        sprintf(
                            _('Not enough free space on %1$s for the pull: it needs %2$s and %3$s is free'),
                            addcslashes((string)$receiver->ftppath, "\0..\37\177"),
                            self::formatByteSize((int)($msg['nospace']['need'] ?? 0) + self::FREE_RESERVE),
                            self::formatByteSize((int)($msg['nospace']['free'] ?? 0))
                        ),
                        $started
                    );
                }
                if (isset($msg['staged']) && isset($sizes[(string)$msg['staged']])) {
                    // Checked in the temporary folder by an earlier pass.
                    continue;
                }
                if (isset($msg['need']) && isset($sizes[(string)$msg['need']])) {
                    $needs[] = (string)$msg['need'];
                    continue;
                }
                if (isset($msg['have']) && isset($sizes[(string)$msg['have']])) {
                    $path = (string)$msg['have'];
                    $this->_store($target, $folder, $path, $msg);
                    $row = $cached[$path] ?? null;
                    $at = null !== $row
                        && (int)$row['size'] === (int)$msg['size']
                        && (int)$row['mtime'] === (int)$msg['mtime']
                        && (int)$row['ctime'] === (int)$msg['ctime']
                        && !empty($row['hashedAt'])
                        ? (string)$row['hashedAt']
                        : self::storageNow();
                    $readAt = null === $readAt ? $at : min($readAt, $at);
                    $kept++;
                    continue;
                }
                throw new \RuntimeException('an unexpected reply', self::CRASH);
            }
            foreach ($needs as $at => $path) {
                if ($this->_timeUp()) {
                    $this->_endChild();
                    return $this->_paused($name);
                }
                if (!$src->eligible()) {
                    $this->_endChild();
                    return $this->_stopped($name);
                }
                // A file behind a link is needed also when it is right. In the
                // folder of the master, it would come again in each pass.
                if (0 === $at && $isLinked && !$isAsked
                    && StoreProof::SEEN === $this->askMaster($target, $src, $imageID, $folder)[0]
                ) {
                    return $this->_endAsSameStore($target, $src, $imageID, $image, $folder, $started);
                }
                // Once, before the first file (#4097). The staged files stay
                // for the pass that finds the space. A pull that stops above
                // does not ask: that can use up the line of the hour.
                if (0 === $at) {
                    try {
                        $noSpace = $this->copySpaceRefusal($target, $imageID);
                    } catch (\RuntimeException $error) {
                        $this->_endChild();
                        return $this->_waitingFor($src, $name, $error);
                    }
                    if (null !== $noSpace) {
                        $this->_endChild();
                        return $this->_waiting($src, $name, $noSpace['text'], $noSpace['isNews'], $noSpace['log']);
                    }
                }
                // A file with a local index is built from chunks. The try
                // returns null when it fell back, and the file then comes
                // whole, once.
                $why = 'nolocal';
                $msg = isset($chunkable[$path]) && $sizes[$path] > 0
                    ? $this->_pullChunked($src, $path, $sizes[$path], $why)
                    : null;
                if (null === $msg) {
                    // One line says why chunk mode was skipped. An empty
                    // file is never chunked, so it has nothing to say.
                    if ($sizes[$path] > 0) {
                        $this->_line($this->_wholeReason($name, $path, $why));
                    }
                    $cut = false;
                    $failure = $this->_sendFile($src, $path, $sizes[$path], $cut);
                    if (null !== $failure) {
                        // Closing the child's input ends a frame it has
                        // begun: it removes that part file, keeps the
                        // staged ones and exits.
                        $this->_endChild();
                        return $this->_failed($src, $name, $generation, $failure, $started, $cut);
                    }
                    $msg = $this->_readMessage();
                }
                if (isset($msg['error'])) {
                    $last = $this->_readMessage();
                    $this->_endChild();
                    return $this->_failed(
                        $src,
                        $name,
                        $generation,
                        (string)($last['failed'] ?? $msg['message'] ?? ''),
                        $started
                    );
                }
                if (!isset($msg['wrote']) || $path !== (string)$msg['wrote']) {
                    throw new \RuntimeException('an unexpected reply', self::CRASH);
                }
                // Staged only: the hash row comes with the "moved" line.
                if (isset($msg['local'])) {
                    $this->_line(
                        sprintf(
                            _('Image %1$s: %2$s built from chunks: %3$d taken locally, %4$d downloaded, %5$d of %6$d bytes downloaded'),
                            $name,
                            $path,
                            (int)$msg['local'],
                            (int)($msg['downloaded'] ?? 0),
                            (int)($msg['bytes'] ?? 0),
                            $sizes[$path]
                        )
                    );
                }
            }
            // Every file is staged. The gate is the source's: a node pull
            // sets its row and goes on (ADR 0055 D8, amended); a remote pull
            // disables the image and waits when a task uses it.
            $msg = $this->_readMessage();
            if (isset($msg['failed'])) {
                $this->_endChild();
                return $this->_failed($src, $name, $generation, (string)$msg['failed'], $started);
            }
            if (isset($msg['occupied'])) {
                return $this->_occupied($src, $name);
            }
            // The child read the image.wim that is about to be live, and it
            // does not serve this pull (#3577).
            if (isset($msg['badwim'])) {
                $this->_endChild();
                $why = (string)($msg['badwim']['why'] ?? '');
                $edition = (array)$src->wimEdition();
                if ('' !== $why) {
                    $text = sprintf(_('The pulled image.wim cannot be used: %s'), $why);
                } elseif (isset($msg['badwim']['bytes'])) {
                    $text = sprintf(
                        _('Index %1$d of the pulled image.wim has an applied size of %2$d bytes, but the source says %3$d. Nothing was changed.'),
                        (int)($edition['index'] ?? 0),
                        (int)$msg['badwim']['bytes'],
                        (int)($edition['appliedBytes'] ?? 0)
                    );
                } else {
                    $text = sprintf(_('The pulled image.wim has no index %d. Nothing was changed.'), (int)($edition['index'] ?? 0));
                }
                return $this->_failed($src, $name, $generation, $text, $started);
            }
            if (!isset($msg['ready']) || !is_array($msg['ready'])) {
                throw new \RuntimeException('an unexpected reply', self::CRASH);
            }
            // The text of the pulled image.json, for done().
            $capture = isset($msg['ready']['capture'])
                ? (string)base64_decode((string)$msg['ready']['capture'])
                : null;
            if (!$src->eligible()) {
                $this->_endChild();
                return $this->_stopped($name);
            }
            // An independent pull checks a competing capture under its own
            // lock and records the conflict there. A node pull shares its
            // master's generation and must not publish the stale one.
            $nodePull = $src instanceof ImagePullNodeSource;
            $sameReceiver = function () use ($target, $imageID, $image, $receiver, $nodePull): bool {
                $latest = $this->imageRow($imageID);
                return null !== $latest
                    && (string)$latest['path'] === (string)$image['path']
                    && (!$nodePull || (int)$latest['generation'] === (int)$image['generation'])
                    && '' === ImagingEngine::stateRefusal($latest['dataState'] ?? null)
                    && $this->receiverRoot($target, $imageID) === $receiver->ftppath;
            };
            if ($src instanceof ImagePullNodeSource) {
                $src->setReceiverCheck($sameReceiver);
            } elseif ($src instanceof ImagePullRemoteSource) {
                $src->setReceiverFolder($folder, $sameReceiver, (string)$receiver->ftppath);
            } elseif (!$sameReceiver()) {
                $this->_endChild();
                return $this->_stopped($name);
            }
            // The symlink on the way to the image folder, below the root.
            $link = (string)($msg['ready']['link'] ?? '');
            $changes = (int)($msg['ready']['staged'] ?? 0) > 0 || (int)($msg['ready']['extra'] ?? 0) > 0 || '' !== $link;
            // Now the answer decides: what follows deletes files. Behind a
            // link, the image folder can be absent, and then only the question
            // about the link is left. The child says it: root can be unable to
            // see into a share.
            list($answer, $why) = $changes && ('' === $link || !empty($msg['ready']['behind']))
                ? $this->askMaster($target, $src, $imageID, $folder)
                : ['', ''];
            if (StoreProof::SEEN === $answer) {
                return $this->_endAsSameStore($target, $src, $imageID, $image, $folder, $started);
            }
            if ('' === $why && '' !== $link) {
                $why = $this->_linkRefusal($target, $src, $imageID, rtrim((string)$receiver->ftppath, '/') . '/' . $link);
            }
            if ('' !== $why) {
                // As a cut: the staged files stay, so the next pass only asks
                // again and does not fetch everything once more.
                return $this->_failed($src, $name, $generation, $why, $started, true);
            }
            // Again, directly before the files change: the pull can take
            // hours, and an image can be deleted or restored in that time.
            // Before beforeMove(): that records that the files move.
            $taken = $asksHere && $changes
                ? $this->folderRefusal($receiver, $imageID, (string)$image['path'], $nested)
                : null;
            if (null !== $taken) {
                return $this->_refused($src, (int)$target->id, $imageID, $name, $generation, (string)$image['path'], $taken);
            }
            if (!$src->beforeMove($changes)) {
                // The image is in use or changed here, or its folder is that
                // of another image. Input that ends at the gate keeps the
                // staged files, and the next pass asks again.
                $this->_endChild();
                $this->_line(sprintf(_('Image %s: not replaced. A task uses it, it changed on this server, or its folder has the files of another image'), $name));
                return 'waiting';
            }
            $this->_writeAll(json_encode(['move' => true]) . "\n");
            for (;;) {
                $msg = $this->_readMessage();
                if (isset($msg['moved']) && isset($sizes[(string)$msg['moved']])) {
                    $this->_store($target, $folder, (string)$msg['moved'], $msg);
                    $fetched++;
                    continue;
                }
                break;
            }
            if (isset($msg['failed'])) {
                $this->_endChild();
                return $this->_failed($src, $name, $generation, (string)$msg['failed'], $started);
            }
            if (empty($msg['done'])) {
                throw new \RuntimeException('an unexpected reply', self::CRASH);
            }
            $exit = $this->_endChild();
            if (0 !== $exit) {
                throw new \RuntimeException(sprintf('exit %d', $exit), self::CRASH);
            }
        } catch (\RuntimeException $e) {
            if (self::CRASH !== $e->getCode()) {
                throw $e;
            }
            $this->_killChild();
            return $this->_failed(
                $src,
                $name,
                $generation,
                sprintf(_('Image pull helper stopped: %s'), $e->getMessage()),
                $started
            );
        }
        $byPath = [];
        foreach ($files as $file) {
            $byPath[(string)$file['path']] = ['size' => (int)$file['size'], 'sha256' => (string)$file['sha256']];
        }
        // A source that is no longer eligible, or an image that changed on this
        // server, records nothing.
        $result = $src->done(
            $generation,
            $byPath,
            [
                'started' => $started,
                'readAt' => $readAt,
                'fetched' => $fetched,
                'kept' => $kept,
                'capture' => $capture
            ]
        );
        if ('done' !== $result) {
            return $this->_stopped($name);
        }
        $this->_line(
            sprintf(
                _('Image %1$s: pulled over HTTPS, %2$d fetched, %3$d kept'),
                $name,
                $fetched,
                $kept
            )
        );
        return 'done';
    }
    /**
     * Ends a pull whose image folder is the one of the master (#4248). Nothing
     * in it changes, and there is nothing to go on with.
     *
     * @param object          $target  The target record.
     * @param ImagePullSource $src     The source.
     * @param int             $imageID The image.
     * @param array           $image   Its imageRow() from before the question.
     * @param string          $folder  The folder that the master answered for.
     * @param int             $started When the image started.
     *
     * @return string done
     */
    private function _endAsSameStore($target, ImagePullSource $src, int $imageID, array $image, string $folder, int $started): string
    {
        $this->_endChild();
        $this->_line(sprintf(
            _('Image %1$s: this node uses the same image store as its master, so nothing is pulled'),
            addcslashes((string)$image['name'], "\0..\37\177")
        ));
        if ($src instanceof ImagePullNodeSource && $src->eligible() && $this->_isSameFolder($target, $imageID, $image, $folder)) {
            $this->_takeVerified($imageID, (int)$target->id, $src->masterID(), $started, (int)$image['generation']);
        }
        return 'done';
    }
    /**
     * Whether an image still has the folder on this node for which the master
     * answered. The answer says nothing about another one.
     *
     * @param object $target  The record that pulls.
     * @param int    $imageID The image.
     * @param array  $image   Its imageRow() from before the question.
     * @param string $folder  The folder of the question.
     *
     * @return bool
     */
    private function _isSameFolder($target, int $imageID, array $image, string $folder): bool
    {
        try {
            $path = (string)($this->imageRow($imageID)['path'] ?? '');
            return $path === (string)$image['path']
                && $folder === ImageVerify::imageFolder($this->receiverRoot($target, $imageID), $path);
        } catch (\RuntimeException $e) {
            return false;
        }
    }
    /**
     * Ends a pull whose image folder holds files that are not the source's to
     * replace (#3647). The child has changed nothing in the folder.
     *
     * @param ImagePullSource $src  The source.
     * @param string          $name The image name, for the log.
     *
     * @return string waiting
     */
    private function _occupied(ImagePullSource $src, string $name): string
    {
        $this->_endChild();
        $src->foundLocalFiles();
        $this->_line(sprintf(_('Image %s: not replaced, its folder holds files that no pull put there'), $name));
        return 'waiting';
    }
    /**
     * The text of an error for a link message. Every viewer of the link reads
     * it, so a database error gives a fixed sentence and not its own text.
     *
     * @param \Throwable $error The error.
     *
     * @return string
     */
    public static function reasonText(\Throwable $error): string
    {
        return $error instanceof \PDOException
            ? _('the database could not be read')
            : $error->getMessage();
    }
    /**
     * reasonText(), with the detail of a database error in the log only.
     *
     * @param \Throwable $error The error.
     * @param string     $name  The image name, escaped.
     *
     * @return string
     */
    private function _reason(\Throwable $error, string $name): string
    {
        if ($error instanceof \PDOException) {
            $this->_line(sprintf(_('Image %1$s: %2$s'), $name, addcslashes($error->getMessage(), "\0..\37\177")));
        }
        return self::reasonText($error);
    }
    /**
     * _waiting() for a refusal of the store. The stored text has no path: a
     * user who may not see the storage node can read it. The log has the path.
     */
    private function _waitingFor(ImagePullSource $src, string $name, \RuntimeException $error): string
    {
        $reason = $this->_reason($error, $name);
        return $this->_waiting($src, $name, StoragePaths::shortText($error) ?? $reason, true, $reason);
    }
    /**
     * Ends an image that cannot be pulled now. This records no result (see
     * _refused() for one that does), the sweep keeps its staged files, and the
     * next pass tries again.
     *
     * @param ImagePullSource $src    The source.
     * @param string          $name   The image name, escaped.
     * @param string          $reason Why, one line.
     * @param bool            $isNews False when the log has the reason already.
     * @param string|null     $log    The reason for the log, null for $reason.
     *
     * @return string waiting
     */
    private function _waiting(ImagePullSource $src, string $name, string $reason, bool $isNews = true, ?string $log = null): string
    {
        $text = static function (string $why): string {
            return sprintf(_('Waiting: %s'), addcslashes($why, "\0..\37\177"));
        };
        $src->waiting($text($reason));
        if ($isNews) {
            $this->_line(sprintf(_('Image %1$s: %2$s'), $name, $text($log ?? $reason)));
        }
        return 'waiting';
    }
    /**
     * The IDs of all node records. A test replaces it.
     *
     * @return int[] empty when they cannot be read
     */
    protected function nodeIDs(): array
    {
        try {
            return array_map('intval', array_column(ContentToken::rows('SELECT `ngmID` FROM `nfsGroupMembers`', []), 'ngmID'));
        } catch (\Throwable $e) {
            return [];
        }
    }
    /**
     * Starts the child once more to remove the temporary folders of this
     * machine that are not in $keep. On a shared NAS, .fog-pull also has those
     * of other machines (#4248): a folder with the ID of another node stays,
     * as long as that node has a record.
     * One with no node ID is of the main server, or of a node before 1.10. So a
     * storage node removes it only from a store that is its own on record.
     *
     * @param object $node The record.
     * @param array  $keep The names of the folders that stay (_stageOf()).
     *
     * @return void
     */
    public function sweep($node, array $keep): void
    {
        if ('' !== FOGService::runAsRefusal($this->_runAs, $this->_setpriv, 'Image', '')
            || null === $this->_script || !$this->_startChild()
        ) {
            return;
        }
        try {
            $this->_writeAll(
                json_encode(
                    ['sweep' => [
                        'root' => (string)$node->ftppath,
                        'keep' => array_values(array_map('strval', $keep)),
                        'own' => $this->_ownIDs,
                        'known' => $this->nodeIDs(),
                        'rest' => FOGService::isMainServer() || StorePlaces::isAlone((int)$node->id, (string)$node->ftppath)
                    ]],
                    JSON_UNESCAPED_SLASHES
                ) . "\n"
            );
            $msg = $this->_readMessage();
            if (empty($msg['done'])) {
                throw new \RuntimeException('an unexpected reply', self::CRASH);
            }
            $this->_endChild();
        } catch (\RuntimeException $e) {
            if (self::CRASH !== $e->getCode()) {
                throw $e;
            }
            $this->_killChild();
            $this->_line(
                sprintf(
                    _('Image pull sweep on %1$s stopped: %2$s'),
                    addcslashes((string)$node->name, "\0..\37\177"),
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * Starts the child for one snapin message (#3089). The child runs as the
     * storage account, like a pull. End it with snapinEnd(), whatever happens.
     *
     * @param string $name    The snapin name, for a refusal.
     * @param array  $message The first message; see imagepull.php.
     *
     * @throws \RuntimeException With the reason, when it cannot start.
     *
     * @return void
     */
    public function snapinStart(string $name, array $message): void
    {
        $name = addcslashes($name, "\0..\37\177");
        $refusal = FOGService::runAsRefusal($this->_runAs, $this->_setpriv, 'Snapin', $name);
        if ('' === $refusal && null === $this->_script) {
            $refusal = sprintf(_('Not syncing %1$s %2$s: the image pull helper is not installed.'), 'Snapin', $name);
        }
        if ('' !== $refusal) {
            throw new \RuntimeException($refusal);
        }
        if (!$this->_startChild()) {
            throw new \RuntimeException(_('The image pull helper could not be started'));
        }
        $this->snapinSend(json_encode($message, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }
    /**
     * Sends bytes to the child of snapinStart().
     *
     * @param string $data The bytes.
     *
     * @throws \RuntimeException With the reason, when the child stopped.
     *
     * @return void
     */
    public function snapinSend(string $data): void
    {
        try {
            $this->_writeAll($data);
        } catch (\RuntimeException $e) {
            $this->_snapinStopped($e);
        }
    }
    /**
     * Reads the next answer of the child of snapinStart().
     *
     * @throws \RuntimeException With the reason, when the child stopped.
     *
     * @return array
     */
    public function snapinRead(): array
    {
        try {
            return $this->_readMessage();
        } catch (\RuntimeException $e) {
            $this->_snapinStopped($e);
        }
    }
    /**
     * Ends the child of snapinStart(), if one runs. It removes nothing.
     *
     * @return void
     */
    public function snapinEnd(): void
    {
        $this->_endChild();
    }
    /**
     * Kills a child that broke the protocol and says why.
     *
     * @param \RuntimeException $e What _writeAll() or _readLine() threw.
     *
     * @throws \RuntimeException Always.
     *
     * @return never
     */
    private function _snapinStopped(\RuntimeException $e)
    {
        $this->_killChild();
        throw new \RuntimeException(sprintf(_('Image pull helper stopped: %s'), $e->getMessage()));
    }
    /**
     * The clock, in Unix seconds. A test replaces it.
     *
     * @return int
     */
    protected function now(): int
    {
        return time();
    }
    /**
     * Whether the node pulls the image now. A test replaces it.
     *
     * @param int $nodeID  The record.
     * @param int $imageID The image.
     *
     * @return bool
     */
    protected function eligible(int $nodeID, int $imageID): bool
    {
        return StorageNode::pullEligible($nodeID, $imageID, [ContentToken::class, 'rows']);
    }
    /**
     * The group's master. A test replaces it.
     *
     * @param int $groupID The storage group.
     *
     * @return array|null
     */
    protected function masterRow(int $groupID): ?array
    {
        return StorageNode::groupMasterRow($groupID, [ContentToken::class, 'rows']);
    }
    /**
     * The enabled, replicating images associated with a group, by id. A test
     * replaces it.
     *
     * @param int $groupID The storage group.
     *
     * @return array
     */
    protected function imageIDs(int $groupID): array
    {
        $ids = array_map(
            'intval',
            (array)Route::getIds('imageassociation', ['storagegroupID' => $groupID], 'imageID')
        );
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
    /**
     * The name, path and generation of an image. A test replaces it.
     *
     * @param int $imageID The image.
     *
     * @return array|null
     */
    protected function imageRow(int $imageID): ?array
    {
        $Image = new Image($imageID);
        if (!$Image->isValid()) {
            return null;
        }
        return [
            'name' => (string)$Image->get('name'),
            'path' => (string)$Image->get('path'),
            'generation' => (int)$Image->get('generation'),
            'dataState' => $Image->get('dataState')
        ];
    }
    /** Resolve the local receiver before the child accesses its files. */
    public function receiverRoot($node, int $imageID): string
    {
        $image = new Image($imageID);
        $refusal = ImagingEngine::dataRefusal($image, true);
        if ('' !== $refusal) {
            throw new \RuntimeException($refusal);
        }
        $placement = StoragePaths::placement($image, new StorageNode((int)$node->id), true);
        $root = $placement['managed'] ? $placement['path'] : $placement['ftppath'];
        if ('' === trim($root)) {
            throw new \RuntimeException(_('The image storage path is unavailable'));
        }
        return $root;
    }

    /** Give the file worker the selected root without changing the caller's node. */
    private function _receiver($node, int $imageID): object
    {
        $receiver = clone $node;
        $receiver->ftppath = $this->receiverRoot($node, $imageID);
        return $receiver;
    }

    /**
     * Why the pool of an image takes no new files now
     * (StoragePools::copySpaceRefusal()). A test replaces it.
     *
     * @param object $node    The record that pulls.
     * @param int    $imageID The image.
     *
     * @throws \RuntimeException when the image has no usable place there
     *
     * @return array{text: string, log: string, isNews: bool}|null
     */
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return StoragePools::copySpaceRefusal(new Image($imageID), (int)$node->id);
    }

    /**
     * The folders of the other images of this server inside the folder of an
     * image (Image::foldersInside()). A test replaces it.
     *
     * @param int    $imageID The image.
     * @param string $path    The image's path.
     *
     * @throws \Exception when the read fails
     *
     * @return string[] each folder, relative to the image folder
     */
    protected function nestedFolders(int $imageID, string $path): array
    {
        return array_column(Image::foldersInside($path, $imageID), 'below');
    }
    /**
     * Says why this node may not write into its folder of an image: an image
     * in Recently Deleted needs the files there (Image::copyRefusal(), #3834).
     * A test replaces it.
     *
     * @param object   $node    The record that pulls, with the root that it
     *                          writes to as ftppath (_receiver()).
     * @param int      $imageID The image.
     * @param string   $path    The image's path.
     * @param string[] $nested  The folders that the pull leaves out, from
     *                          nestedFolders().
     *
     * @return string|null a code of Image::refusalText(); null when the pull
     *                     may go on
     */
    protected function folderRefusal($node, int $imageID, string $path, array $nested): ?string
    {
        return Image::copyRefusal($node, (string)$node->ftppath, $path, $imageID, $nested, $this->_binNeeds);
    }
    /**
     * Shows on the image page why this node gets no files, or takes that back
     * (#3834), as for an FTP push that waits. A test replaces it.
     *
     * A copy that is right keeps its row: it waits for nothing, and a Failed
     * row can stop the deploys from this node. One with the problems of a
     * check is not right, whatever its state says now (#4338).
     *
     * A failed write is only logged. An exception would end the pass for the
     * other images too.
     *
     * @param int         $imageID    The image.
     * @param int         $nodeID     The record that pulls.
     * @param int         $generation The image's generation.
     * @param string|null $why        The answer of folderRefusal().
     *
     * @return void
     */
    protected function showRefused(int $imageID, int $nodeID, int $generation, ?string $why): void
    {
        try {
            $rows = new ImageVerificationManager();
            if (null === $why) {
                $rows->clearRefused($imageID, $nodeID);
            } elseif (!FOGService::copyConfirmed($imageID, $nodeID, $generation, true)
                || $rows->sourceFailed($imageID, $nodeID, $generation)
            ) {
                $rows->markRefused($imageID, $nodeID, $why);
            }
        } catch (\Throwable $e) {
            $this->_logNotRecorded($nodeID, $e);
        }
    }
    /**
     * Logs that the result of an image on a node could not be written.
     *
     * @param int        $nodeID The node.
     * @param \Throwable $e      Why.
     *
     * @return void
     */
    private function _logNotRecorded(int $nodeID, \Throwable $e): void
    {
        $this->_line(
            sprintf(
                _('Could not record the sync state of node %1$d: %2$s'),
                $nodeID,
                addcslashes($e->getMessage(), "\0..\37\177")
            )
        );
    }
    /**
     * The places of an image on the node and on its master.
     *
     * @param object              $target The record that pulls.
     * @param ImagePullNodeSource $src    The master.
     * @param Image               $image  The image.
     *
     * @throws \Throwable when one of them cannot be used now
     *
     * @return string[] the FTP folder of the store here, and there
     */
    private function _stores($target, ImagePullNodeSource $src, Image $image): array
    {
        return [
            StoragePaths::placement($image, new StorageNode((int)$target->id), true)['ftppath'],
            // This machine cannot check a mount of the master.
            StoragePaths::placement($image, new StorageNode($src->masterID()), false)['ftppath']
        ];
    }
    /**
     * Whether the image folder is there, and the records put it on the store of
     * the master. The parameters are those of askMaster().
     *
     * @return bool
     */
    private function _isAttachedToMaster($target, ImagePullSource $src, int $imageID, string $folder): bool
    {
        if (!$src instanceof ImagePullNodeSource || !is_dir($folder)) {
            return false;
        }
        try {
            list($store, $there) = $this->_stores($target, $src, new Image($imageID));
            return StorePlaces::isAttachedTogether((int)$target->id, $store, $src->masterID(), $there);
        } catch (\Throwable $e) {
            return false;
        }
    }
    /**
     * Why a symlink on the way to the image folder may not be replaced with a
     * folder. It is a name in the folder that holds it, so that folder is the
     * one to ask about: on a shared NAS it is a link of the master too, also
     * when it leads to another place there.
     *
     * @param object          $target  The record that pulls.
     * @param ImagePullSource $src     The source.
     * @param int             $imageID The image.
     * @param string          $link    The symlink.
     *
     * @return string '' when it may
     */
    private function _linkRefusal($target, ImagePullSource $src, int $imageID, string $link): string
    {
        list($answer, $why) = $this->askMaster($target, $src, $imageID, dirname($link));
        if (StoreProof::SEEN === $answer) {
            return sprintf(
                _('%s is a symlink on the way to the image folder. The master uses the same symlink, so FOG does not replace it with a folder. Nothing was changed. Check where it leads on this node and on the master.'),
                $link
            );
        }
        return '' === $why ? '' : sprintf(
            _('%1$s is a symlink on the way to the image folder, and FOG replaces it with a folder only when the master does not use it. %2$s'),
            $link,
            $why
        );
    }
    /**
     * Asks the master whether its folder of an image is the one of this node
     * (StoreProof, ADR 0076). Attached or not: a folder that FOG did not attach
     * yet can be a shared one too.
     *
     * @param object          $target  The record that pulls.
     * @param ImagePullSource $src     The source. Only a master can be asked:
     *                                 for another source the answer is UNSEEN.
     * @param int             $imageID The image.
     * @param string          $folder  The folder of the image on this node, or
     *                                 one above it in the store.
     *
     * @return string[] the answer (StoreProof::SEEN, UNSEEN, UNWRITTEN, REFUSED
     *                  or UNKNOWN), and why nothing in the folder may change, ''
     *                  when it may or when it is SEEN
     */
    protected function askMaster($target, ImagePullSource $src, int $imageID, string $folder): array
    {
        if (!$src instanceof ImagePullNodeSource) {
            return [StoreProof::UNSEEN, ''];
        }
        try {
            $image = new Image($imageID);
            list($store, $there) = $this->_stores($target, $src, $image);
        } catch (\Throwable $e) {
            return [
                StoreProof::UNKNOWN,
                sprintf(
                    _('FOG cannot find the folder of the image on the master (%s). So it does not know whether this node uses the same folder, and nothing in it was changed. Check the storage pools of the master.'),
                    StoragePaths::shortText($e) ?? self::reasonText($e)
                )
            ];
        }
        $said = '';
        $session = new class(function (string $file) use ($src, &$said): bool {
            return $this->_probeMaster($src, basename($file), $said);
        }) {
            /** @var callable */
            private $_ask;

            public function __construct(callable $ask)
            {
                $this->_ask = $ask;
            }

            public function exists(string $file): bool
            {
                return ($this->_ask)($file);
            }
        };
        $answer = StoreProof::ask(
            $session,
            (int)$target->id,
            $store,
            $folder,
            $src->masterID(),
            $there,
            rtrim($there, '/') . '/' . trim((string)$image->get('path'), '/'),
            $this->_asAccount(),
            $this->_env
        );
        if (in_array($answer, [StoreProof::SEEN, StoreProof::UNSEEN], true)) {
            return [$answer, ''];
        }
        if (StoreProof::UNKNOWN === $answer) {
            return [
                $answer,
                sprintf(
                    _('FOG asked the master whether this node uses the same image folder, and got no usable answer (%s). So nothing in the folder was changed. Check that the master can be reached and can read its folder of the image.'),
                    '' === $said ? _('a command of the storage account on this node did not end') : $said
                )
            ];
        }
        // The master cannot say it. Two stores on record are enough then.
        if (StorePlaces::isAttachedApart((int)$target->id, $store, $src->masterID(), $there)) {
            return [$answer, ''];
        }
        return [
            $answer,
            StoreProof::REFUSED === $answer
                ? sprintf(
                    _('FOG asked the master whether this node uses the same image folder, and the master refused the question (%s). So nothing in the folder was changed. Check that the master has the same FOG version, and that the key of this node is approved.'),
                    $said
                )
                : sprintf(
                    _('FOG could not write a test file into the folder %s of this node. So it does not know whether the master uses the same folder, and nothing in it was changed. Check the free space, and that the storage account can write into the folder.'),
                    $folder
                )
        ];
    }
    /**
     * Whether the master has the probe file in its folder of the image.
     *
     * @param ImagePullNodeSource $src  The master.
     * @param string              $name The name of the file.
     * @param string              $said Gets what the master said instead.
     *
     * @throws \DomainException  when the master refuses the question: it is
     *                           older, or this node has no approved key
     * @throws \RuntimeException when there is no usable answer
     *
     * @return bool
     */
    private function _probeMaster(ImagePullNodeSource $src, string $name, string &$said): bool
    {
        $body = '';
        $answer = $src->request('probe', $name, static function ($chunk, $status) use (&$body): bool {
            $body .= $chunk;
            return 200 === $status && strlen($body) <= 1024;
        });
        $json = strlen($body) <= 1024 ? json_decode($body, true) : null;
        $isSeen = is_array($json) ? ($json['seen'] ?? null) : null;
        if (200 === $answer['status'] && '' === $answer['error'] && is_bool($isSeen)) {
            return $isSeen;
        }
        $said = self::_httpReason($answer);
        if (in_array(
            $answer['status'],
            [HTTPResponseCodes::HTTP_BAD_REQUEST, HTTPResponseCodes::HTTP_FORBIDDEN, HTTPResponseCodes::HTTP_NOT_FOUND],
            true
        )) {
            throw new \DomainException($said);
        }
        throw new \RuntimeException($said);
    }
    /**
     * Records the Verified result of the master for this node, which has the
     * same files. A node with the problems of a check keeps them, and a result
     * whose read time is not known is not taken: it would look fresh.
     *
     * ImageVerificationManager::takeVerified() decides it. A failed write is
     * only logged, as in showRefused().
     *
     * @param int $imageID  The image.
     * @param int $nodeID   The record that pulls.
     * @param int $masterID The record of its master.
     * @param int $started  When the image started.
     * @param int $generation The generation from before the proof. A newer one
     *                        needs a proof of its own, so nothing is taken then.
     *
     * @return void
     */
    private function _takeVerified(int $imageID, int $nodeID, int $masterID, int $started, int $generation): void
    {
        try {
            $rows = new ImageVerificationManager();
            // When the image started, on the clock of the database, and so
            // before the proof. One second more, because both clocks give
            // whole seconds.
            $dbNow = (int)strtotime($rows->dbNow() . ' UTC');
            $duration = max(0, $this->now() - $started);
            $since = gmdate('Y-m-d H:i:s', $dbNow - $duration - 1);
            if (false === $rows->takeVerified($imageID, $nodeID, $masterID, $generation, $duration, $since)) {
                throw new \RuntimeException('the main server did not take the Verified result of the master');
            }
        } catch (\Throwable $e) {
            $this->_logNotRecorded($nodeID, $e);
        }
    }
    /**
     * The image folders the child may take chunks from, this image first,
     * then every other image of the node's group by id. Folder text only:
     * root opens nothing under the storage tree (A19), the child does. A
     * test replaces it.
     *
     * @param object $node    The record that pulls.
     * @param int    $imageID The image.
     * @param string $path    The image's path.
     *
     * @return array [['folder' => text]]
     */
    protected function chunkSources($node, int $imageID, string $path): array
    {
        $out = [];
        $seen = [];
        $add = function (string $imagePath) use ($node, &$out, &$seen) {
            if (null === ImageVerify::imageFolder((string)$node->ftppath, $imagePath)) {
                return;
            }
            $folder = trim($imagePath, '/');
            if (!isset($seen[$folder])) {
                $seen[$folder] = true;
                $out[] = ['folder' => $folder];
            }
        };
        $add($path);
        foreach ($this->imageIDs((int)$node->storagegroupID) as $other) {
            $row = (int)$other === $imageID ? null : $this->imageRow((int)$other);
            if (null === $row || '' !== ImagingEngine::stateRefusal($row['dataState'] ?? null)) {
                continue;
            }
            if ($this->_chunkRoot($node, (int)$other) === (string)$node->ftppath) {
                $add((string)$row['path']);
            }
        }
        return $out;
    }
    /**
     * The receiver root of another image, looked up once for each pass. Each
     * pulled image asks for all the others, and one lookup runs findmnt.
     *
     * @param object $node    The record that pulls.
     * @param int    $imageID The other image.
     *
     * @return string|null null when the root cannot be used
     */
    private function _chunkRoot($node, int $imageID): ?string
    {
        $key = (int)$node->id . ':' . $imageID;
        if (!array_key_exists($key, $this->_chunkRoots)) {
            try {
                $this->_chunkRoots[$key] = $this->receiverRoot($node, $imageID);
            } catch (\RuntimeException $error) {
                $this->_chunkRoots[$key] = null;
            }
        }
        return $this->_chunkRoots[$key];
    }
    /**
     * The real path of the installed ImageChunker.php for the child to
     * require, or '' when there is none. A test replaces it.
     *
     * @return string
     */
    protected function chunkerClassFile(): string
    {
        $file = (new \ReflectionClass(ImageChunker::class))->getFileName();
        $real = is_string($file) ? realpath($file) : false;
        return false === $real ? '' : $real;
    }
    /**
     * What the child needs to check a pulled WIM image (#3577): it boots no
     * FOG, so it gets the names and the two class files of the reader.
     *
     * @param array|null $edition ImagePullSource::wimEdition().
     *
     * @return array|null null when there is nothing to check
     */
    private function _wimJob(?array $edition): ?array
    {
        if (null === $edition) {
            return null;
        }
        $classes = [];
        foreach ([HTTPResponseCodes::class, WimFile::class] as $class) {
            $real = realpath((string)(new \ReflectionClass($class))->getFileName());
            $classes[] = false === $real ? '' : $real;
        }
        return [
            'index' => $edition['index'],
            'appliedBytes' => $edition['appliedBytes'],
            'file' => WimImport::FILE,
            'capture' => WimImport::CAPTURE_FILE,
            'captureMax' => WimImport::CAPTURE_MAX,
            'classes' => $classes
        ];
    }
    /**
     * The most bytes of a chunk index body taken. A test lowers it.
     *
     * @return int
     */
    protected function indexMax(): int
    {
        return ImageChunker::INDEX_MAX;
    }
    /**
     * The shared secret the requests are signed with. A test replaces it.
     *
     * @return string
     */
    protected function secret(): string
    {
        return (string)self::getSetting('FOG_STORAGENODE_MYSQLPASS');
    }
    /**
     * The cached hash row of a file, by key. A test replaces it.
     *
     * @param int    $nodeID The record.
     * @param string $key    FileHashCache::remoteKey().
     *
     * @return array|null
     */
    protected function lookupHash(int $nodeID, string $key): ?array
    {
        return FileHashCache::lookup($nodeID, $key);
    }
    /**
     * Stores a hash row. A test replaces it.
     *
     * @param int    $nodeID The record.
     * @param string $key    FileHashCache::remoteKey().
     * @param array  $stat   size, mtime, ctime, sha256.
     *
     * @return void
     */
    protected function storeHash(int $nodeID, string $key, array $stat): void
    {
        // The one shared manager holds the rows of a storage node until
        // flushHashes() (#2988). A manager made here would hold one row for
        // itself and never send it from a long-running process.
        FileHashCache::store($nodeID, $key, $stat);
    }
    /**
     * Sends the hash rows a storage node held back. A test replaces it.
     *
     * @return void
     */
    protected function flushHashes(): void
    {
        FileHashCache::flush();
    }
    /**
     * Records the result of an image on the node. A test replaces it.
     *
     * @param int   $imageID The image.
     * @param int   $nodeID  The record.
     * @param array $values  ImageVerificationManager::record() values.
     *
     * @return void
     */
    protected function record(int $imageID, int $nodeID, array $values): void
    {
        (new ImageVerificationManager())->record($imageID, $nodeID, $values);
    }
    /**
     * The child's command. A test replaces it.
     *
     * @return array the argv
     */
    protected function childCommand(): array
    {
        return array_merge($this->_asAccount(), [PHP_BINARY, (string)$this->_script]);
    }
    /**
     * The start of a command that runs as the storage account.
     *
     * @return string[]
     */
    private function _asAccount(): array
    {
        return [
            (string)$this->_setpriv,
            '--reuid=' . (int)$this->_runAs['uid'],
            '--regid=' . (int)$this->_runAs['gid'],
            '--init-groups',
            '--'
        ];
    }
    /**
     * Stores the hash row of a have or wrote line.
     *
     * @param object $node   The record.
     * @param string $folder The image folder text.
     * @param string $path   The manifest path.
     * @param array  $msg    The line: size, mtime, ctime, sha256.
     *
     * @return void
     */
    private function _store($node, string $folder, string $path, array $msg): void
    {
        // A stat taken in the current second cannot tell a later same-size
        // rewrite in that second from this file, so no row is stored: the
        // next pass hashes the file and stores then. Same reason as
        // FileHashCache::YOUNG_SECONDS, which guards that cache's own rows.
        $second = $this->statSecond();
        if ((int)($msg['ctime'] ?? 0) >= $second || (int)($msg['mtime'] ?? 0) >= $second) {
            return;
        }
        $this->storeHash(
            (int)$node->id,
            FileHashCache::remoteKey($folder, '', $path),
            [
                'size' => (int)($msg['size'] ?? 0),
                'mtime' => (int)($msg['mtime'] ?? 0),
                'ctime' => (int)($msg['ctime'] ?? 0),
                'sha256' => (string)($msg['sha256'] ?? '')
            ]
        );
    }
    /**
     * The current second, as a file stat measures it. It is separate from
     * now(): a test clock for the pass must not move it. A test replaces it.
     *
     * @return int
     */
    protected function statSecond(): int
    {
        return time();
    }
    /**
     * Whether the pass has run PULL_PASS_SECONDS.
     *
     * @return bool
     */
    private function _timeUp(): bool
    {
        return $this->now() - $this->_passStart >= self::PULL_PASS_SECONDS;
    }
    /**
     * Logs one line.
     *
     * @param string $line The line.
     *
     * @return void
     */
    private function _line(string $line): void
    {
        ($this->_log)(' * ' . $line);
    }
    /**
     * Logs a paused image.
     *
     * @param string $name The image name, escaped.
     *
     * @return string paused
     */
    private function _paused(string $name): string
    {
        $this->_line(sprintf(_('Image %s: pull paused, continues next cycle'), $name));
        return 'paused';
    }
    /**
     * Logs an image whose pull stopped.
     *
     * @param string $name The image name, escaped.
     *
     * @return string stopped
     */
    private function _stopped(string $name): string
    {
        $this->_line(sprintf(_('Image %s: no longer eligible or changed on this server, pull stopped'), $name));
        return 'stopped';
    }
    /**
     * Ends a pull that may not write into the image folder (#3834). The staged
     * files stay for the pass that may.
     *
     * @param ImagePullSource $src        The source.
     * @param int             $nodeID     The record that pulls.
     * @param int             $imageID    The image.
     * @param string          $name       The image name, for the log.
     * @param int             $generation The image's generation.
     * @param string          $path       The image's path.
     * @param string          $why        The answer of folderRefusal().
     *
     * @return string waiting, or stopped when the source is no longer eligible
     */
    private function _refused(
        ImagePullSource $src,
        int $nodeID,
        int $imageID,
        string $name,
        int $generation,
        string $path,
        string $why
    ): string {
        $this->_killChild();
        if (!$src->eligible()) {
            return $this->_stopped($name);
        }
        $this->showRefused($imageID, $nodeID, $generation, $why);
        return $this->_waiting($src, $name, (string)Image::refusalText($why, $path));
    }
    /**
     * Ends an image as failed: Failed is recorded while the image is still
     * eligible; otherwise nothing is written. A pool that went away is a
     * wait: see _waiting().
     *
     * @param ImagePullSource $src        The source, which writes the row.
     * @param string          $name       The image name, escaped.
     * @param int             $generation The manifest's generation, or the
     *                                    image's.
     * @param string          $message    Why, one line.
     * @param int             $started    When the image started.
     * @param bool            $cut        True for a pull the network cut
     *                                    (isCut()): the row and the line are
     *                                    the same, the result differs, and
     *                                    the staged files stay.
     *
     * @return string failed, cut, stopped, or waiting when the pool went away
     */
    private function _failed(
        ImagePullSource $src,
        string $name,
        int $generation,
        string $message,
        int $started,
        bool $cut = false
    ): string {
        $this->_killChild();
        // The pool can go away during the pull, and the child then fails on
        // its files. That is a wait. Only a throw says so: a pool that is
        // there, also another one than before, leaves the failure as it is.
        if (!$cut && null !== $this->_receiving) {
            try {
                $this->receiverRoot(...$this->_receiving);
            } catch (\RuntimeException $error) {
                return $this->_waitingFor($src, $name, $error);
            }
        }
        $message = addcslashes($message, "\0..\37\177");
        $result = $cut
            ? $src->cut($message, $generation, $started)
            : $src->failed($message, $generation, $started);
        if ('stopped' === $result) {
            return $this->_stopped($name);
        }
        // A source that shows a cut as a pause already says "Paused:" in the
        // message, so the line carries the message alone.
        $this->_line(
            $cut && $src->pausesOnCut()
                ? sprintf(_('Image %1$s: %2$s'), $name, $message)
                : sprintf(_('Image %1$s: pull failed: %2$s'), $name, $message)
        );
        return $result;
    }
    /**
     * Whether a failed request is a cut (ADR 0055 D8): the network or the
     * server dropped it, so the staged files stay and a later pass resumes.
     * A curl error number, status 0 or a 5xx status is a cut. A 4xx status
     * is not, even when curl reports an error number (it does when the body
     * handler aborts a 4xx answer): a refused request fails the image.
     *
     * @param array $answer status, errno.
     *
     * @return bool
     */
    public static function isCut(array $answer): bool
    {
        $status = (int)($answer['status'] ?? 0);
        if ($status >= 400 && $status < 500) {
            return false;
        }
        return 0 !== (int)($answer['errno'] ?? 0) || 0 === $status || $status >= 500;
    }
    /**
     * One HTTP request through the test seam or curl. Both sources send their
     * requests here, so a test replaces the outside world in one place.
     *
     * @param string                  $url       The URL.
     * @param array                   $options   The curl options.
     * @param callable                $onBody    fn(string $chunk, int $status): bool.
     * @param ImagePullRateLimit|null $rateLimit A shared budget for file and index data.
     *
     * @return array status, error, errno, headers, connected
     */
    public static function fetch(
        string $url,
        array $options,
        callable $onBody,
        ?ImagePullRateLimit $rateLimit = null
    ): array {
        $fetcher = self::$fetcher ?: [self::class, 'curlFetch'];
        if (null !== $rateLimit) {
            return (array)$fetcher(
                $url,
                $rateLimit->curlOptions() + $options,
                static function (string $chunk, int $status) use ($rateLimit, $onBody): bool {
                    if (200 === $status || 206 === $status) {
                        $rateLimit->receive(strlen($chunk));
                    }
                    return $onBody($chunk, $status);
                }
            );
        }
        return (array)$fetcher($url, $options, $onBody);
    }
    /**
     * The default request: curl, with the body handed to $onBody as it
     * arrives, never held whole.
     *
     * @param string   $url     The URL.
     * @param array    $options The curl options.
     * @param callable $onBody  fn(string $chunk, int $status): bool.
     *
     * @return array status, error, errno (the curl error number; 0 on
     *               success), headers (the final response's, lower-case
     *               name => value), connected (whether curl made a connection
     *               to the server)
     */
    public static function curlFetch(string $url, array $options, callable $onBody): array
    {
        $ch = curl_init($url);
        if (false === $ch) {
            return ['status' => 0, 'error' => 'curl_init failed', 'errno' => 0, 'headers' => [], 'connected' => false];
        }
        // An exception in the body handler (a child crash) aborts the
        // transfer and is thrown again once curl is closed.
        $thrown = null;
        $headers = [];
        curl_setopt_array(
            $ch,
            $options + [
                CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                    // A new status line starts a new response (a 100, say).
                    if (0 === strncmp($line, 'HTTP/', 5)) {
                        $headers = [];
                    } elseif (false !== strpos($line, ':')) {
                        list($name, $value) = explode(':', $line, 2);
                        $headers[strtolower(trim($name))] = trim($value);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($onBody, &$thrown) {
                    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    try {
                        return $onBody($chunk, $status) ? strlen($chunk) : 0;
                    } catch (\Throwable $e) {
                        $thrown = $e;
                        return 0;
                    }
                }
            ]
        );
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = false === $ok ? curl_error($ch) : '';
        $errno = false === $ok ? curl_errno($ch) : 0;
        $connected = curl_getinfo($ch, CURLINFO_CONNECT_TIME) > 0;
        curl_close($ch);
        if (null !== $thrown) {
            throw $thrown;
        }
        return [
            'status' => $status,
            'error' => $error,
            'errno' => $errno,
            'headers' => $headers,
            'connected' => $connected
        ];
    }
    /**
     * The reason a request failed, with no body in it: curl's error, or the
     * HTTP status. Untranslated, as curl's errors are; the caller puts it
     * in one whole translated sentence.
     *
     * @param array $answer status, error.
     *
     * @return string
     */
    private static function _httpReason(array $answer): string
    {
        // No answer, or a 200 that curl ended with an error.
        if (0 === $answer['status']
            || ('' !== $answer['error'] && 200 === $answer['status'])
        ) {
            return $answer['error'];
        }
        return sprintf('HTTP %d', $answer['status']);
    }
    /**
     * The log line that names why a file came whole and not from chunks.
     *
     * @param string $name   The image name, escaped.
     * @param string $path   The manifest path.
     * @param string $reason nolocal, noindex, refused, abandoned or mismatch.
     *
     * @return string
     */
    private function _wholeReason(string $name, string $path, string $reason): string
    {
        switch ($reason) {
            case 'noindex':
                $format = _('Image %1$s: %2$s downloaded whole: the master has no usable chunk index for it');
                break;
            case 'refused':
                $format = _('Image %1$s: %2$s downloaded whole: the chunk index of the master was refused');
                break;
            case 'abandoned':
                $format = _('Image %1$s: %2$s downloaded whole: a Range answer could not be used');
                break;
            case 'mismatch':
                $format = _('Image %1$s: %2$s downloaded whole: the copy built from chunks did not match');
                break;
            case 'nolocal':
                $format = _('Image %1$s: %2$s downloaded whole: this node has no usable local chunk index for it');
                break;
            default:
                // Every code is named above, so a misspelled one is caught
                // by a test, not logged as another reason.
                throw new \LogicException('unknown whole-download reason');
        }
        return sprintf($format, $name, $path);
    }
    /**
     * Builds one file from chunks: fetches the master's index of it, hands
     * it to the child, and answers each run the child asks for with a Range
     * request. Nothing here opens a path under the storage tree.
     *
     * @param ImagePullSource $src The source.
     * @param string $path    The manifest path.
     * @param int    $size    The manifest size.
     * @param string $why     Set when this returns null: noindex, refused,
     *                        nolocal, abandoned or mismatch.
     *
     * @return array|null the child's wrote or error line; null when the
     *                    file must come whole: no usable index, a refused
     *                    index, no shared local chunk, an abandoned range
     *                    or a mismatch
     */
    private function _pullChunked(ImagePullSource $src, string $path, int $size, string &$why): ?array
    {
        // The index goes to a stream, never a string: a large index spools to
        // a file, so memory stays small whatever the file size.
        $spool = fopen('php://temp/maxmemory:' . self::INDEX_SPOOL_MEMORY, 'w+');
        if (false === $spool) {
            $why = 'noindex';
            return null;
        }
        $held = 0;
        $answer = $src->request(
            'index',
            $path,
            function ($chunk, $status) use ($spool, &$held) {
                if (200 !== $status || $held + strlen($chunk) > $this->indexMax()
                    || strlen($chunk) !== fwrite($spool, $chunk)
                ) {
                    return false;
                }
                $held += strlen($chunk);
                return true;
            }
        );
        if (200 !== $answer['status'] || '' !== $answer['error'] || 0 === $held) {
            fclose($spool);
            $why = 'noindex';
            return null;
        }
        rewind($spool);
        try {
            // The header, then the stream in COPY_PIECE pieces: never joined
            // to it.
            $this->_writeAll(
                json_encode(['chunked' => $path, 'size' => $size, 'index' => $held], JSON_UNESCAPED_SLASHES)
                . "\n"
            );
            while ('' !== ($piece = (string)fread($spool, self::COPY_PIECE))) {
                $this->_writeAll($piece);
            }
        } finally {
            fclose($spool);
        }
        for (;;) {
            $msg = $this->_readMessage();
            foreach (['refused', 'nolocal', 'mismatch'] as $kind) {
                if (isset($msg[$kind]) && $path === (string)$msg[$kind]) {
                    $why = $kind;
                    return null;
                }
            }
            if ((isset($msg['wrote']) && $path === (string)$msg['wrote']) || isset($msg['error'])) {
                return $msg;
            }
            $offset = $msg['offset'] ?? null;
            $length = $msg['length'] ?? null;
            if (!isset($msg['fetch']) || $path !== (string)$msg['fetch']
                || !is_int($offset) || !is_int($length) || $offset < 0
                || $length < 1 || $length > ImageChunker::RANGE_MAX || $offset + $length > $size
            ) {
                throw new \RuntimeException('an unexpected reply', self::CRASH);
            }
            $bytes = $this->_fetchRange($src, $path, $offset, $length, $size);
            if (null === $bytes) {
                $this->_writeAll(json_encode(['abandon' => $path], JSON_UNESCAPED_SLASHES) . "\n");
                $why = 'abandoned';
                return null;
            }
            $this->_writeAll(
                json_encode(['range' => $path, 'offset' => $offset, 'length' => $length], JSON_UNESCAPED_SLASHES)
                . "\n" . $bytes
            );
        }
    }
    /**
     * One Range request on op=file. The answer is taken only when it is a
     * 206 with a Content-Range for exactly the bytes asked for, of a file of
     * the manifest's size, and a body of exactly that length. The body is
     * held (at most ImageChunker::RANGE_MAX), so nothing reaches the child until the
     * whole answer is checked. A 200 is aborted at its first body piece.
     *
     * @param ImagePullSource $src The source.
     * @param string $path    The manifest path.
     * @param int    $offset  The first byte.
     * @param int    $length  How many bytes.
     * @param int    $size    The manifest size.
     *
     * @return string|null the bytes; null when the answer is not right
     */
    private function _fetchRange(ImagePullSource $src, string $path, int $offset, int $length, int $size): ?string
    {
        $end = $offset + $length - 1;
        $got = '';
        $answer = $src->request(
            'file',
            $path,
            function ($chunk, $status) use (&$got, $length) {
                if (206 !== $status || strlen($got) + strlen($chunk) > $length) {
                    return false;
                }
                $got .= $chunk;
                return true;
            },
            [CURLOPT_RANGE => $offset . '-' . $end]
        );
        $range = (string)($answer['headers']['content-range'] ?? '');
        if (206 !== $answer['status'] || '' !== $answer['error'] || strlen($got) !== $length
            || 1 !== preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/D', $range, $m)
            || $m[1] !== (string)$offset || $m[2] !== (string)$end || $m[3] !== (string)$size
        ) {
            return null;
        }
        return $got;
    }
    /**
     * Streams one file to the child: the frame line, then exactly the size
     * in bytes, as the body arrives.
     *
     * @param ImagePullSource $src The source.
     * @param string $path    The manifest path.
     * @param int    $size    The manifest size.
     * @param bool   $cut    Set when this returns a message for a cut
     *                        (isCut()), before or in the body.
     *
     * @return string|null a failure message for an HTTP error before any
     *                     byte was sent, or for a cut body; null when the
     *                     frame was sent whole
     */
    private function _sendFile(ImagePullSource $src, string $path, int $size, bool &$cut): ?string
    {
        $sent = 0;
        $started = false;
        $tooLong = false;
        $frame = json_encode(['file' => $path, 'size' => $size], JSON_UNESCAPED_SLASHES) . "\n";
        $answer = $src->request(
            'file',
            $path,
            function ($chunk, $status) use (&$sent, &$started, &$tooLong, $size, $frame) {
                if (200 !== $status) {
                    return false;
                }
                if ($sent + strlen($chunk) > $size) {
                    $tooLong = true;
                    return false;
                }
                if (!$started) {
                    $this->_writeAll($frame);
                    $started = true;
                }
                $this->_writeAll($chunk);
                $sent += strlen($chunk);
                return true;
            }
        );
        if ($tooLong) {
            throw new \RuntimeException('the HTTP body was too long', self::CRASH);
        }
        if (!$started && 200 !== $answer['status']) {
            $cut = self::isCut($answer);
            return $this->_requestMessage($src, $path, $answer, $cut);
        }
        if (0 === $size && !$started && '' === $answer['error']) {
            $this->_writeAll($frame);
            return null;
        }
        if ($sent !== $size) {
            // A body that curl ended with an error is a cut: the frame is
            // left open and the caller closes the child's input.
            if (self::isCut($answer) && '' !== $answer['error']) {
                $cut = true;
                return $this->_requestMessage($src, $path, $answer, true);
            }
            throw new \RuntimeException('the HTTP body was short', self::CRASH);
        }
        return null;
    }
    /**
     * The message of a failed file request. A cut of a pull from another FOG
     * server is shown as paused (its link stays pulling); the node pull keeps
     * its Failed row text.
     *
     * @param ImagePullSource $src    The source.
     * @param string          $path   The file.
     * @param array           $answer The answer.
     * @param bool            $cut    Whether the request was cut.
     *
     * @return string
     */
    private function _requestMessage(ImagePullSource $src, string $path, array $answer, bool $cut): string
    {
        if (!$cut || !$src->pausesOnCut()) {
            return sprintf(_('The request for %1$s failed: %2$s'), $path, self::_httpReason($answer));
        }
        return sprintf(
            _('Paused: the request for %1$s failed (%2$s). The next pass resumes the pull.'),
            $path,
            self::_httpReason($answer)
        );
    }
    /**
     * Starts the child with its stdin and stdout as pipes.
     *
     * @return bool
     */
    private function _startChild(): bool
    {
        $proc = proc_open(
            $this->childCommand(),
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['file', '/dev/null', 'w']
            ],
            $pipes,
            null,
            $this->_env
        );
        if (!is_resource($proc)) {
            return false;
        }
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        $this->_child = [
            'proc' => $proc,
            'in' => $pipes[0],
            'out' => $pipes[1],
            'buffer' => ''
        ];
        return true;
    }
    /**
     * Writes to the child's stdin. Waits at most stallSeconds for each piece
     * to move.
     *
     * @param string $data The bytes.
     *
     * @return void
     */
    private function _writeAll(string $data): void
    {
        if (null === $this->_child || !is_resource($this->_child['in'])) {
            throw new \RuntimeException('broken pipe', self::CRASH);
        }
        while ('' !== $data) {
            $read = null;
            $write = [$this->_child['in']];
            $except = null;
            $ready = @stream_select($read, $write, $except, $this->stallSeconds);
            if (false === $ready) {
                throw new \RuntimeException('broken pipe', self::CRASH);
            }
            if (0 === $ready) {
                throw new \RuntimeException(
                    sprintf('no progress for %d s', $this->stallSeconds),
                    self::CRASH
                );
            }
            $n = @fwrite($this->_child['in'], $data);
            if (false === $n || 0 === $n) {
                throw new \RuntimeException('broken pipe', self::CRASH);
            }
            $data = (string)substr($data, $n);
        }
    }
    /**
     * Reads the next message from the child, skipping {"hashing"} lines.
     * Any byte read is progress.
     *
     * @return array
     */
    private function _readMessage(): array
    {
        for (;;) {
            $line = $this->_readLine();
            $msg = json_decode($line, true);
            if (!is_array($msg)) {
                throw new \RuntimeException('a line that is not JSON', self::CRASH);
            }
            if (isset($msg['hashing'])) {
                continue;
            }
            return $msg;
        }
    }
    /**
     * Reads one line from the child.
     *
     * @return string
     */
    private function _readLine(): string
    {
        if (null === $this->_child) {
            throw new \RuntimeException('it ended', self::CRASH);
        }
        for (;;) {
            $pos = strpos($this->_child['buffer'], "\n");
            if (false !== $pos) {
                $line = substr($this->_child['buffer'], 0, $pos);
                $this->_child['buffer'] = (string)substr($this->_child['buffer'], $pos + 1);
                return $line;
            }
            $read = [$this->_child['out']];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, $this->stallSeconds);
            if (0 === $ready) {
                throw new \RuntimeException(
                    sprintf('no progress for %d s', $this->stallSeconds),
                    self::CRASH
                );
            }
            $chunk = false === $ready ? false : fread($this->_child['out'], 65536);
            if (false === $chunk || ('' === $chunk && feof($this->_child['out']))) {
                throw new \RuntimeException('it ended', self::CRASH);
            }
            $this->_child['buffer'] .= $chunk;
        }
    }
    /**
     * Ends the child: closes its stdin, so a child waiting for a frame ends
     * with no reply, and waits for it.
     *
     * @return int its exit code; -1 when none ran
     */
    private function _endChild(): int
    {
        if (null === $this->_child) {
            return -1;
        }
        $child = $this->_child;
        $this->_child = null;
        if (is_resource($child['in'])) {
            fclose($child['in']);
        }
        // Drain until the child closes its stdout, so a child that writes a
        // last line is not blocked. A child that neither writes nor ends
        // within the stall time is killed.
        for (;;) {
            $read = [$child['out']];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, $this->stallSeconds);
            if (1 !== $ready) {
                proc_terminate($child['proc'], 9);
                break;
            }
            $chunk = fread($child['out'], 65536);
            if (false === $chunk || ('' === $chunk && feof($child['out']))) {
                break;
            }
        }
        fclose($child['out']);
        return proc_close($child['proc']);
    }
    /**
     * Kills the child, if one runs, and collects it.
     *
     * @return void
     */
    private function _killChild(): void
    {
        if (null === $this->_child) {
            return;
        }
        $child = $this->_child;
        $this->_child = null;
        if (is_resource($child['in'])) {
            fclose($child['in']);
        }
        proc_terminate($child['proc'], 9);
        fclose($child['out']);
        proc_close($child['proc']);
    }
}
