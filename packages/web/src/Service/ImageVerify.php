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

use FOG\Items\Image;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Router\Route;
use FOG\Util\ImageIntegrity;

/**
 * Image verification service for images (#2429).
 *
 * Every node this machine is runs a pass, master or not. For each enabled
 * image associated with the node's storage group, the pass hashes every file
 * in the image folder (FileHashCache reads a file again only when its size or
 * mtime changed) and compares the result with the manifest of the image's
 * current generation.
 *
 * The manifest is recorded by the master of the image's primary storage
 * group. That is the node a capture lands on. It records the manifest on its
 * first pass after a capture. An image captured before this existed has
 * generation 0, and for it only an administrator's Verify request records the
 * first manifest. Every other node, and a master with no manifest yet, only
 * compares or reports "no manifest yet".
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
     * Seconds between two looks for a verify request that an administrator
     * made. The full pass runs on IMAGEVERIFYSLEEPTIME, an hour by default,
     * and a request must not wait for it.
     *
     * @var int
     */
    const REQUEST_TICK = 60;
    /**
     * When the next look for a request is due (unix time), 0 for now.
     *
     * @var int
     */
    private $_nextRequestTick = 0;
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
        static::$log = sprintf(
            '%s%s',
            (
                self::$logpath ?
                self::$logpath :
                FOG_LOG_DIR . DS
            ),
            (
                $log ?
                $log :
                'fogimageverify.log'
            )
        );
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
     *                    folder cannot be read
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
     * @param bool                     $canBuild  True on the master of the
     *                                            image's primary group.
     * @param object                   $manifests The manifest store: an
     *                                            ImageManifestFileManager.
     * @param callable|null            $isCurrent Answers whether the image is
     *                                            still at $generation. The
     *                                            manifest is not written when
     *                                            it answers false.
     *
     * @return array state, failures (the compare() list), message; and
     *               superseded => true when the image changed generation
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
        $isCurrent = null
    ) {
        $realRoot = realpath((string)$root);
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
        $paths = self::walk($realFolder);
        if (null === $paths) {
            return [
                'state' => ImageIntegrity::UNAVAILABLE,
                'failures' => [],
                'message' => _('The image folder cannot be read on this node.')
            ];
        }
        $actual = [];
        $unhashed = 0;
        foreach ($paths as $rel => $abs) {
            // The row is keyed by the text the replicator builds for the
            // same file, not by the real path (#2429 R3).
            $hash = FileHashCache::hashFor(
                $nodeID,
                $abs,
                $force,
                $folder . '/' . $rel
            );
            if (null === $hash) {
                $unhashed++;
                continue;
            }
            $actual[$rel] = [
                'size' => $hash['size'],
                'sha256' => $hash['sha256']
            ];
        }
        // A file that could not be hashed is neither present nor missing, so
        // no result is better than a wrong one.
        if ($unhashed > 0) {
            return [
                'state' => ImageIntegrity::UNAVAILABLE,
                'failures' => [],
                'message' => sprintf(
                    ngettext(
                        '%d file could not be hashed. It is unreadable or still being written.',
                        '%d files could not be hashed. They are unreadable or still being written.',
                        $unhashed
                    ),
                    $unhashed
                )
            ];
        }
        $has = $manifests->hasGeneration($imageID, $generation);
        // Generation 0 was captured before this existed: the first manifest
        // is recorded only on an administrator's request.
        if (!$has && $canBuild && count($actual) > 0
            && ($generation > 0 || $force)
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
            $manifests->replace($imageID, $generation, $actual);
            $has = true;
        }
        if (!$has) {
            return [
                'state' => ImageIntegrity::NOT_VERIFIED,
                'failures' => [],
                'message' => count($actual) > 0
                    ? _('There is no manifest yet.')
                    : _('The image folder holds no files.')
            ];
        }
        $failures = self::compare(
            $manifests->forGeneration($imageID, $generation),
            $actual
        );
        if (count($failures) < 1) {
            return [
                'state' => ImageIntegrity::VERIFIED,
                'failures' => [],
                'message' => ''
            ];
        }
        return [
            'state' => ImageIntegrity::FAILED,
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
     * The enabled storage nodes this machine is, masters or not.
     *
     * @return array the node objects
     */
    private function _myNodes()
    {
        self::getIPAddress();
        $nodes = [];
        foreach ((array)Route::getIds('storagenode', ['isEnabled' => 1]) as $id) {
            $nodeIP = Route::getIds('storagenode', ['id' => $id], 'ip');
            $ip = self::resolveHostname((string)array_shift($nodeIP));
            if (!in_array($ip, self::$ips)) {
                continue;
            }
            $StorageNode = Route::getItem('storagenode', $id);
            if (!$StorageNode) {
                continue;
            }
            $nodes[] = $StorageNode;
        }
        return $nodes;
    }
    /**
     * Does an image have a capture queued or running?
     *
     * @param int $imageID The image.
     *
     * @return bool
     */
    private function _isBeingCaptured($imageID)
    {
        $states = self::fastmerge(
            TaskState::getQueuedStates(),
            [TaskState::getProgressState()]
        );
        return count(
            (array)Route::getIds(
                'task',
                [
                    'imageID' => $imageID,
                    'typeID' => [TaskType::CAPTURE, TaskType::CAPTURE_DEBUG],
                    'stateID' => $states
                ]
            )
        ) > 0;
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
        return FileHashCache::normalizePath(
            '/' . trim((string)$ftppath, '/') . '/' . $imagePath
        );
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
     * administrator requested, and serves only those images.
     *
     * run() calls waitUntilDue() every few seconds between passes. The
     * full pass is IMAGEVERIFYSLEEPTIME apart, an hour by default, and a
     * request would otherwise wait that long. A look is one query for each
     * node. No new setting: REQUEST_TICK is fixed.
     *
     * @param \DateTime $nextrun When the next full pass is due.
     *
     * @return void
     */
    protected function waitUntilDue($nextrun)
    {
        parent::waitUntilDue($nextrun);
        if (time() < $this->_nextRequestTick) {
            return;
        }
        $this->_nextRequestTick = time() + self::REQUEST_TICK;
        // The wait released the database connection; the look needs it.
        $this->waitDbReady();
        try {
            $this->_serveRequests();
        } catch (\Exception $e) {
            self::outall(sprintf(' * %s', $e->getMessage()));
        }
        $this->releaseDbWhileIdle();
    }
    /**
     * Verifies the images that have a request on a node this machine is.
     *
     * @return void
     */
    private function _serveRequests()
    {
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1) {
            return;
        }
        $verifications = new ImageVerificationManager();
        // The usual look finds nothing, so it must not resolve every node's
        // address to learn that.
        if (!$verifications->anyRequested()) {
            return;
        }
        foreach ($this->_myNodes() as $StorageNode) {
            $ids = $verifications->requestedImageIDs((int)$StorageNode->id);
            if (count($ids) < 1) {
                continue;
            }
            // A disabled image is not verified by the full pass either.
            $ids = (array)Route::getIds(
                'image',
                ['id' => $ids, 'isEnabled' => 1]
            );
            foreach ($ids as $imageID) {
                $this->_verifyImage($StorageNode, (int)$imageID);
            }
        }
    }
    /**
     * One pass over every node this machine is.
     *
     * @return void
     */
    private function _commonOutput()
    {
        try {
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
            foreach ($nodes as $StorageNode) {
                $this->_verifyNode($StorageNode);
            }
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
            return;
        }
        foreach ($imageIDs as $imageID) {
            $this->_verifyImage($StorageNode, (int)$imageID);
        }
    }
    /**
     * Verifies one image on one node and records the result.
     *
     * @param object $StorageNode The node this machine is.
     * @param int    $imageID     The image.
     *
     * @return void
     */
    private function _verifyImage($StorageNode, $imageID)
    {
        $Image = new Image($imageID);
        if (!$Image->isValid()) {
            return;
        }
        $name = (string)$Image->get('name');
        $generation = (int)$Image->get('generation');
        self::outall(
            sprintf(
                ' * %s: %s, %s: %d',
                _('Trying image verification for'),
                $name,
                _('ID'),
                $imageID
            )
        );
        if ($this->_isBeingCaptured($imageID)) {
            self::outall(
                sprintf(' | %s: %s', $name, _('A capture is queued or running'))
            );
            return;
        }
        $verifications = new ImageVerificationManager();
        $nodeID = (int)$StorageNode->id;
        // The clock of the database, taken before the flag is read: a
        // request that arrives later than this keeps its flag (R6).
        $passStart = $verifications->dbNow();
        $force = $verifications->isRequested($imageID, $nodeID);
        $started = time();
        $folder = self::imageFolder(
            (string)$StorageNode->ftppath,
            (string)$Image->get('path')
        );
        if (null === $folder) {
            $result = [
                'state' => ImageIntegrity::UNAVAILABLE,
                'failures' => [],
                'message' => _('The image path is not valid.')
            ];
        } else {
            $primaryGroups = array_map(
                'intval',
                (array)Route::getIds(
                    'imageassociation',
                    ['imageID' => $imageID, 'primary' => 1],
                    'storagegroupID'
                )
            );
            $canBuild = 1 === (int)$StorageNode->isMaster
                && in_array((int)$StorageNode->storagegroupID, $primaryGroups, true);
            $result = self::verifyFolder(
                $nodeID,
                $imageID,
                $generation,
                $folder,
                (string)$StorageNode->ftppath,
                $force,
                $canBuild,
                new ImageManifestFileManager(),
                function () use ($imageID, $generation) {
                    return self::currentGeneration($imageID) === $generation;
                }
            );
        }
        // A recapture during the pass makes every hash above the old
        // generation's. Nothing is written for the image: the next pass
        // starts from the new generation (R6).
        if (!empty($result['superseded'])
            || self::currentGeneration($imageID) !== $generation
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $name,
                    _('The image changed during the check, so no result is written')
                )
            );
            return;
        }
        $now = self::storageNow();
        $values = [
            'generation' => $generation,
            'state' => $result['state'],
            'lastAttempt' => $now,
            'duration' => max(0, time() - $started),
            'failures' => count($result['failures']) < 1
                ? null
                : json_encode(
                    array_slice(
                        $result['failures'],
                        0,
                        ImageIntegrity::MAX_FAILURES
                    )
                ),
            'message' => mb_substr((string)$result['message'], 0, 1000)
        ];
        if (ImageIntegrity::VERIFIED === $result['state']) {
            $values['lastSuccess'] = $now;
            $values['lastSuccessGeneration'] = $generation;
        }
        $verifications->record($imageID, $nodeID, $values);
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
