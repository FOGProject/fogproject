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
use FOG\Managers\FileHashManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Router\Route;
use FOG\Util\ImageChunker;
use FOG\Util\ImageIntegrity;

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
 * ftppath. The protocol between the two is in imagepull.php.
 *
 * Results. A pull that checks every file of the manifest records Verified at
 * the manifest's generation. A failure records Failed, unless the image is no
 * longer eligible: then nothing is written, and the next cycle takes the image
 * by whichever path is then eligible. A pull is not retried over FTP.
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
     * array ['status' => int, 'error' => string, 'headers' => array]. The
     * headers are those of the final response, by lower-case name. $onBody(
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
            $StorageNode = Route::getItem('storagenode', $id);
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
        foreach ($nodes as $node) {
            $keep = [];
            // The sweep runs on an exception too (a database error in
            // record(), say): it empties every .fog-pull/<id> but a paused
            // one, and a child still running is killed first.
            try {
                if (!$this->_timeUp()) {
                    $keep = $this->pullNode($node);
                }
            } finally {
                $this->_killChild();
                $this->sweep($node, $keep);
            }
        }
    }
    /**
     * Pulls the eligible images of one record, by id.
     *
     * @param object $node The record: id, name, ftppath, storagegroupID.
     *
     * @return array the ids of a paused image, whose temporary folder stays
     */
    public function pullNode($node): array
    {
        $master = $this->masterRow((int)$node->storagegroupID);
        if (null === $master) {
            return [];
        }
        foreach ($this->imageIDs((int)$node->storagegroupID) as $imageID) {
            if (!$this->eligible((int)$node->id, (int)$imageID)) {
                continue;
            }
            $result = $this->pullImage($node, $master, (int)$imageID);
            if ('paused' === $result) {
                return [(int)$imageID];
            }
        }
        return [];
    }
    /**
     * Pulls one image: the manifest, the child's listing, each needed file,
     * and the result.
     *
     * @param object $node    The record that pulls.
     * @param array  $master  The group's master (StorageNode::groupMasterRow()).
     * @param int    $imageID The image.
     *
     * @return string done, failed, paused or stopped
     */
    public function pullImage($node, array $master, int $imageID): string
    {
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
            return $this->_failed($node, $imageID, $name, $generation, $refusal, $started);
        }
        $folder = ImageVerify::imageFolder((string)$node->ftppath, (string)$image['path']);
        if (null === $folder) {
            return $this->_failed($node, $imageID, $name, $generation, _('The image path cannot be used'), $started);
        }
        // The manifest.
        $body = '';
        $answer = $this->_request(
            $node,
            $master,
            'manifest',
            $imageID,
            '',
            function ($chunk, $status) use (&$body) {
                if (200 !== $status || strlen($body) + strlen($chunk) > self::MANIFEST_MAX) {
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        if (200 !== $answer['status'] || '' !== $answer['error']) {
            return $this->_failed(
                $node,
                $imageID,
                $name,
                $generation,
                sprintf(_('The manifest request failed: %s'), self::_httpReason($answer)),
                $started
            );
        }
        $manifest = json_decode($body, true);
        $files = is_array($manifest) ? ($manifest['files'] ?? null) : null;
        if (!is_array($files) || !isset($manifest['generation'])
            || !is_int($manifest['generation'])
        ) {
            return $this->_failed($node, $imageID, $name, $generation, _('The manifest cannot be read'), $started);
        }
        $generation = (int)$manifest['generation'];
        $sizes = [];
        foreach ($files as $file) {
            $path = is_array($file) ? ($file['path'] ?? null) : null;
            if (!is_string($path) || !self::safePath($path)
                || !is_int($file['size'] ?? null) || $file['size'] < 0
                || !is_string($file['sha256'] ?? null)
                || 1 !== preg_match('/^[0-9a-f]{64}$/', $file['sha256'])
                || isset($sizes[$path])
            ) {
                return $this->_failed($node, $imageID, $name, $generation, _('The manifest names a path that is not safe'), $started);
            }
            $sizes[$path] = $file['size'];
        }
        // The cached hash rows, read only: a lookup never touches the file.
        $cached = [];
        foreach (array_keys($sizes) as $path) {
            $row = $this->lookupHash((int)$node->id, FileHashCache::remoteKey($folder, '', (string)$path));
            if (null !== $row) {
                $cached[(string)$path] = $row;
            }
        }
        if (!$this->_startChild()) {
            return $this->_failed($node, $imageID, $name, $generation, _('The image pull helper could not be started'), $started);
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
                            'root' => (string)$node->ftppath,
                            'folder' => trim((string)$image['path'], '/'),
                            'manifest' => $files,
                            'cached' => (object)$cached,
                            'sources' => $this->chunkSources($node, $imageID, (string)$image['path']),
                            'class' => $this->chunkerClassFile()
                        ]
                    ],
                    JSON_UNESCAPED_SLASHES
                ) . "\n"
            );
            $needs = [];
            $chunkable = [];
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
                    break;
                }
                if (isset($msg['failed'])) {
                    return $this->_failed($node, $imageID, $name, $generation, (string)$msg['failed'], $started);
                }
                if (isset($msg['need']) && isset($sizes[(string)$msg['need']])) {
                    $needs[] = (string)$msg['need'];
                    continue;
                }
                if (isset($msg['have']) && isset($sizes[(string)$msg['have']])) {
                    $path = (string)$msg['have'];
                    $this->_store($node, $folder, $path, $msg);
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
            foreach ($needs as $path) {
                if ($this->_timeUp()) {
                    $this->_endChild();
                    return $this->_paused($name);
                }
                if (!$this->eligible((int)$node->id, $imageID)) {
                    $this->_endChild();
                    return $this->_stopped($name);
                }
                // A file with a local index is built from chunks. The try
                // returns null when it fell back, and the file then comes
                // whole, once.
                $why = 'nolocal';
                $msg = isset($chunkable[$path]) && $sizes[$path] > 0
                    ? $this->_pullChunked($node, $master, $imageID, $path, $sizes[$path], $why)
                    : null;
                if (null === $msg) {
                    // One line says why chunk mode was skipped. An empty
                    // file is never chunked, so it has nothing to say.
                    if ($sizes[$path] > 0) {
                        $this->_line($this->_wholeReason($name, $path, $why));
                    }
                    $failure = $this->_sendFile($node, $master, $imageID, $path, $sizes[$path]);
                    if (null !== $failure) {
                        $this->_endChild();
                        return $this->_failed($node, $imageID, $name, $generation, $failure, $started);
                    }
                    $msg = $this->_readMessage();
                }
                if (isset($msg['error'])) {
                    $last = $this->_readMessage();
                    $this->_endChild();
                    return $this->_failed(
                        $node,
                        $imageID,
                        $name,
                        $generation,
                        (string)($last['failed'] ?? $msg['message'] ?? ''),
                        $started
                    );
                }
                if (!isset($msg['wrote']) || $path !== (string)$msg['wrote']) {
                    throw new \RuntimeException('an unexpected reply', self::CRASH);
                }
                $this->_store($node, $folder, $path, $msg);
                $fetched++;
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
            $msg = $this->_readMessage();
            if (isset($msg['failed'])) {
                $this->_endChild();
                return $this->_failed($node, $imageID, $name, $generation, (string)$msg['failed'], $started);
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
                $node,
                $imageID,
                $name,
                $generation,
                sprintf(_('Image pull helper stopped: %s'), $e->getMessage()),
                $started
            );
        }
        if (!$this->eligible((int)$node->id, $imageID)) {
            return $this->_stopped($name);
        }
        $now = self::storageNow();
        $this->record(
            $imageID,
            (int)$node->id,
            [
                'generation' => $generation,
                'state' => ImageIntegrity::VERIFIED,
                'lastAttempt' => $now,
                'duration' => max(0, $this->now() - $started),
                'failures' => ImageIntegrity::encodeFailures([]),
                'message' => '',
                'lastSuccess' => $now,
                'lastSuccessGeneration' => $generation,
                'readAt' => null === $readAt ? $now : min($readAt, $now),
                'repairAt' => null,
                'repairAttempts' => 0
            ]
        );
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
     * Starts the child once more to remove every <ftppath>/.fog-pull/<id>
     * folder not in $keep.
     *
     * @param object $node The record.
     * @param array  $keep The image ids whose folder stays.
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
                    ['sweep' => ['root' => (string)$node->ftppath, 'keep' => array_values(array_map('intval', $keep))]],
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
            'generation' => (int)$Image->get('generation')
        ];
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
            if (null !== $row) {
                $add((string)$row['path']);
            }
        }
        return $out;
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
        $key = FileHashCache::normalizePath($key);
        (new FileHashManager())->store(
            $nodeID,
            $key,
            hash('sha256', $key),
            (int)$stat['size'],
            (int)$stat['mtime'],
            (int)$stat['ctime'],
            (string)$stat['sha256']
        );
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
        return [
            (string)$this->_setpriv,
            '--reuid=' . (int)$this->_runAs['uid'],
            '--regid=' . (int)$this->_runAs['gid'],
            '--init-groups',
            '--',
            PHP_BINARY,
            (string)$this->_script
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
     * Logs an image that is no longer eligible.
     *
     * @param string $name The image name, escaped.
     *
     * @return string stopped
     */
    private function _stopped(string $name): string
    {
        $this->_line(sprintf(_('Image %s: no longer eligible, pull stopped'), $name));
        return 'stopped';
    }
    /**
     * Ends an image as failed: Failed is recorded while the image is still
     * eligible; otherwise nothing is written.
     *
     * @param object $node       The record.
     * @param int    $imageID    The image.
     * @param string $name       The image name, escaped.
     * @param int    $generation The manifest's generation, or the image's.
     * @param string $message    Why, one line.
     * @param int    $started    When the image started.
     *
     * @return string failed or stopped
     */
    private function _failed($node, int $imageID, string $name, int $generation, string $message, int $started): string
    {
        $this->_killChild();
        if (!$this->eligible((int)$node->id, $imageID)) {
            return $this->_stopped($name);
        }
        $message = addcslashes($message, "\0..\37\177");
        $this->record(
            $imageID,
            (int)$node->id,
            [
                'generation' => $generation,
                'state' => ImageIntegrity::FAILED,
                'lastAttempt' => self::storageNow(),
                'duration' => max(0, $this->now() - $started),
                'failures' => ImageIntegrity::encodeFailures([]),
                'message' => mb_substr($message, 0, 1000)
            ]
        );
        $this->_line(sprintf(_('Image %1$s: pull failed: %2$s'), $name, $message));
        return 'failed';
    }
    /**
     * One signed request to the master's content.php. The MAC is made just
     * before the request is sent.
     *
     * @param object   $node    The record that pulls.
     * @param array    $master  The group's master.
     * @param string   $op      manifest, file or index.
     * @param int      $imageID The image.
     * @param string   $path    The file path; '' for the manifest.
     * @param callable $onBody  fn(string $chunk, int $status): bool.
     * @param array    $extra   More curl options, such as CURLOPT_RANGE.
     *
     * @return array status, error, headers
     */
    private function _request(
        $node,
        array $master,
        string $op,
        int $imageID,
        string $path,
        callable $onBody,
        array $extra = []
    ): array {
        $query = [
            'op' => $op,
            'imageid' => (string)$imageID,
            'nodeid' => (string)(int)$master['ngmID']
        ];
        if ('manifest' !== $op) {
            $query['path'] = $path;
        }
        $url = ContentToken::urlFor(
            trim((string)$master['ngmHostname']),
            (string)$master['ngmWebroot']
        ) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $time = (string)$this->now();
        $id = (string)(int)$node->id;
        // The master refuses a source address that is not this record's ip
        // (ContentEndpoint::_nodeRequest()). Send from that address, so a
        // node with more than one address is not refused with 403.
        $sourceIP = trim((string)$node->ip);
        $mac = ContentEndpoint::nodeMac(
            $this->secret(),
            $op,
            $query['imageid'],
            $query['nodeid'],
            $path,
            $id,
            $time
        );
        $options = [
            CURLOPT_PINNEDPUBLICKEY => 'sha256//' . trim((string)$master['ngmTlsPin']),
            // The pin is the check (ADR 0046): a node's certificate is
            // signed by the installer's CA, which no CA bundle carries.
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_LIMIT,
            CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_TIME,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_INTERFACE => $sourceIP,
            CURLOPT_HTTPHEADER => [
                'X-FOG-Node-Id: ' . $id,
                'X-FOG-Node-Time: ' . $time,
                'X-FOG-Node-Mac: ' . $mac
            ]
        ] + $extra;
        $fetcher = self::$fetcher ?: [self::class, 'curlFetch'];
        $answer = (array)$fetcher($url, $options, $onBody);
        $error = (string)($answer['error'] ?? '');
        // curl cannot bind: the registered address is not on this machine.
        // The reason stays untranslated, as curl's own errors do: it goes
        // inside one translated sentence (_httpReason()).
        if (self::CURL_BIND_FAILED === (int)($answer['errno'] ?? 0)) {
            $error = sprintf(
                'cannot send from %1$s, the registered address of this node, because it is not an address of this machine (%2$s)',
                addcslashes($sourceIP, "\0..\37\177"),
                $error
            );
        }
        return [
            'status' => (int)($answer['status'] ?? 0),
            'error' => $error,
            'headers' => (array)($answer['headers'] ?? [])
        ];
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
     *               name => value)
     */
    public static function curlFetch(string $url, array $options, callable $onBody): array
    {
        $ch = curl_init($url);
        if (false === $ch) {
            return ['status' => 0, 'error' => 'curl_init failed', 'errno' => 0, 'headers' => []];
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
        curl_close($ch);
        if (null !== $thrown) {
            throw $thrown;
        }
        return ['status' => $status, 'error' => $error, 'errno' => $errno, 'headers' => $headers];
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
     * @param object $node    The record.
     * @param array  $master  The group's master.
     * @param int    $imageID The image.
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
    private function _pullChunked($node, array $master, int $imageID, string $path, int $size, string &$why): ?array
    {
        // The index goes to a stream, never a string: a large index spools to
        // a file, so memory stays small whatever the file size.
        $spool = fopen('php://temp/maxmemory:' . self::INDEX_SPOOL_MEMORY, 'w+');
        if (false === $spool) {
            $why = 'noindex';
            return null;
        }
        $held = 0;
        $answer = $this->_request(
            $node,
            $master,
            'index',
            $imageID,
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
            $bytes = $this->_fetchRange($node, $master, $imageID, $path, $offset, $length, $size);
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
     * @param object $node    The record.
     * @param array  $master  The group's master.
     * @param int    $imageID The image.
     * @param string $path    The manifest path.
     * @param int    $offset  The first byte.
     * @param int    $length  How many bytes.
     * @param int    $size    The manifest size.
     *
     * @return string|null the bytes; null when the answer is not right
     */
    private function _fetchRange($node, array $master, int $imageID, string $path, int $offset, int $length, int $size): ?string
    {
        $end = $offset + $length - 1;
        $got = '';
        $answer = $this->_request(
            $node,
            $master,
            'file',
            $imageID,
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
     * @param object $node    The record.
     * @param array  $master  The group's master.
     * @param int    $imageID The image.
     * @param string $path    The manifest path.
     * @param int    $size    The manifest size.
     *
     * @return string|null a failure message for an HTTP error before any
     *                     byte was sent; null when the frame was sent whole
     */
    private function _sendFile($node, array $master, int $imageID, string $path, int $size): ?string
    {
        $sent = 0;
        $started = false;
        $tooLong = false;
        $frame = json_encode(['file' => $path, 'size' => $size], JSON_UNESCAPED_SLASHES) . "\n";
        $answer = $this->_request(
            $node,
            $master,
            'file',
            $imageID,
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
            return sprintf(_('The request for %1$s failed: %2$s'), $path, self::_httpReason($answer));
        }
        if (0 === $size && !$started && '' === $answer['error']) {
            $this->_writeAll($frame);
            return null;
        }
        if ($sent !== $size) {
            throw new \RuntimeException('the HTTP body was short', self::CRASH);
        }
        return null;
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
