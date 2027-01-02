<?php
/**
 * Writes the files of an image a storage node pulls over HTTPS (ADR 0046,
 * step 2).
 *
 * FOGSyncReplicator starts this script through setpriv, as the storage
 * account (STORAGE_FTP_USERNAME), never as root:
 *
 *   php imagepull.php
 *
 * It boots no FOG, opens no database and makes no network request. The root
 * daemon reads the database, makes every HTTP request and holds the secret;
 * this script only reads, hashes and writes files under the node's ftppath.
 * The two talk over stdin and stdout, one JSON line per message:
 *
 *  - daemon -> child, once: {"job": {"image", "root", "folder", "manifest",
 *    "nested": [folders], "foreign": [patterns], "cached",
 *    "sources": [{"folder"}], "class", "vacant", "unlink", "stage"}} or
 *    {"sweep": {"root", "keep", "own", "known", "rest"}}.
 *    "sources" are the image folders chunks may come from, this image first.
 *    "class" is the installed ImageChunker.php. "nested" are the folders of
 *    other images in this image's folder, relative to it and in lower case.
 *    "foreign" are the patterns of those folders and of the copies that a
 *    capture kept (Image::foreignPatterns()). Nothing that matches is deleted
 *    or counted. The daemon leaves such files out of "manifest". "vacant" is
 *    true when the job may replace no file that is in the image folder.
 *    "unlink" is true when the source is not the master of the node. Without
 *    it the child removes no symlink before "move", because it can be one of
 *    the master on a shared NAS (#4248). A file behind a symlink is needed
 *    then. "stage" is the name of the temporary folder in .fog-pull, the image
 *    ID when it is absent;
 *  - child -> daemon, only for a "vacant" job: {"occupied": true} when the
 *    image folder holds a file (#3647). It comes before the first reply below
 *    or in place of "ready". Nothing in the image folder has changed, the
 *    temporary folder stays, and the child exits 0;
 *  - child -> daemon, for each manifest file: {"have": path, "size",
 *    "mtime", "ctime", "sha256"} (live and right), {"staged": path} (checked
 *    in the temporary folder, not live) or {"need": path}, with {"hashing":
 *    path} at least every HASHING_EVERY seconds while a file is hashed or a
 *    local index is scanned, then {"listed": n}, with "chunked": [paths] when
 *    a local index with the current chunk parameters exists for the needs, and
 *    with "link" and "behind" as in "ready" when a symlink can be why a file is
 *    needed ("link" is '' for one in the image folder).
 *    When the needs do not fit in the free space (their size and
 *    FREE_RESERVE), {"nospace": {"need": bytes, "free": bytes}} replaces
 *    "listed", the temporary folder stays and the child exits 0;
 *  - daemon -> child, for each need: {"file": path, "size": S} and exactly S
 *    raw bytes; or, for a path in "chunked": {"chunked": path, "size": S,
 *    "index": N} and exactly N bytes of the master's index of the file;
 *  - child -> daemon, for a chunked file: {"refused": path} (the index is not
 *    valid, or its need-set would not fit in memory) or {"nolocal": path}
 *    (no local index holds a chunk of it); the daemon then sends a "file"
 *    frame. Otherwise,
 *    for each run of missing chunks, {"fetch": path, "offset": o, "length":
 *    l}. The daemon answers {"range": path, "offset": o, "length": l} and
 *    exactly l bytes, or {"abandon": path}, which ends the chunked try
 *    (the daemon then sends a "file" frame). The file ends with "wrote" or
 *    {"mismatch": path}; the daemon then sends a "file" frame, once;
 *  - child -> daemon, for each file: {"wrote": path, "size", "sha256"} (a
 *    chunked file adds "local", "downloaded" chunks and "bytes" downloaded)
 *    or {"error": path, "message"}. The file is checked and staged in the
 *    temporary folder. Nothing goes in the image folder yet;
 *  - child -> daemon when no need is left: {"ready": {"staged": n, "extra":
 *    m}}: n files wait to move and m files of the image folder are not named
 *    by the manifest. "link" is there when a symlink is on the way to the
 *    image folder: its path below the root. Nothing behind it was listed, and
 *    "move" replaces it with a folder. "behind" says whether the image folder
 *    is there behind it: root can be unable to see that. The daemon answers one
 *    line {"move": true}; end of input keeps the staged files and ends the job
 *    with no reply;
 *  - child -> daemon, for each staged file it moves: {"moved": path, "size",
 *    "mtime", "ctime", "sha256"}, the lstat() after the rename;
 *  - child -> daemon at the end: {"done": true} after the moves and the
 *    deletes, or {"failed": message}.
 *
 * A job can have "wim": {"index", "appliedBytes", "file", "capture",
 * "captureMax", "classes"}. The child then reads the file that will be live
 * before "ready". It sends {"badwim": {"why"}} instead, and nothing moves,
 * when the file does not serve the pull: it cannot be read, or has no such
 * index ("why" is then ''). With appliedBytes above 0 (an imported file), also
 * when FOG cannot deploy the edition, or when its applied size differs ("why"
 * is then '' and "bytes" is the size in the file). "ready" carries "capture",
 * the text of the capture file in base64.
 *
 * End of input where a file frame is due ends the job with no reply: the
 * daemon paused the pull or stopped it. Input that ends inside a frame
 * removes that frame's temporary file, keeps the others and exits 3; the
 * daemon handles that as a cut or a crash. A move that stops half way is
 * finished by the next job: a moved file is then "have".
 *
 * The manual pick of a remote snapin (#3089, FOG\Service\RemoteSnapinPick)
 * uses the same script for the snapin folder of the node:
 *
 *  - {"snapin": {"root", "id", "file", "size", "sha512"}}. The child answers
 *    {"ready": true}, or {"nospace": {"need", "free"}}. The daemon then sends
 *    exactly "size" raw bytes. The child checks them and answers {"wrote":
 *    true}. The daemon answers one line {"publish": true}. The child links the
 *    file at its name and answers {"published": true}, or {"taken": true} when
 *    that name exists. End of input at any time keeps <id>.part: "snapindrop"
 *    removes it;
 *  - {"snapindrop": {"root", "id", "files": [names]}}. The child removes
 *    <id>.part, and each named file of the snapin folder that is the same file
 *    (device and inode). It answers {"done": true};
 *  - {"snapinleft": {"root"}}. The child answers {"left": [{"id", "files":
 *    [names]}]}: each <id>.part that is there, with the names in the snapin
 *    folder that are the same file.
 *
 * Each one can answer {"failed": message} instead.
 *
 * PHP version 7.4+
 *
 * @category ImagePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
declare(strict_types=1);

/**
 * The writer of an HTTPS pull. One instance runs one job or one sweep.
 *
 * Safety. The image folder must resolve below the real ftppath. No symlink is
 * followed: each folder and file is checked with lstat(), and a symlink
 * where a file or a folder is expected is deleted. The temporary files live
 * in <ftppath>/.fog-pull/<image id>, or <image id>.<node id> for a pull from
 * the master of a node, because two machines can share one <ftppath> (#4248).
 * That is outside every image folder. A file is
 * checked there against its size and sha256 and kept as <sha256 of the
 * path>.ok with a sidecar <sha256 of the path>.ok.json (path, size, sha256 and
 * the lstat() of the .ok file). No file goes in the image folder until every
 * file of the manifest is staged and the daemon says "move": a cut pull
 * leaves the image folder at the old generation.
 *
 * @category ImagePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImagePullChild
{
    /**
     * The folder of the temporary files, under the node's ftppath. The same
     * name as FOG\Service\ImagePull::PULL_DIR.
     *
     * @var string
     */
    const PULL_DIR = '.fog-pull';
    /**
     * The folder of the temporary files of a snapin pick, under the node's
     * snapin path. The same name as
     * FOG\Util\SyncPathRules::SNAPIN_PICK_STAGE.
     *
     * @var string
     */
    const SNAPIN_DIR = '.fog-snapin-pick';
    /**
     * The most seconds between two {"hashing"} lines while a file is hashed.
     *
     * @var int
     */
    const HASHING_EVERY = 60;
    /**
     * The bytes that must stay free on the storage root on top of the files
     * the pull fetches: 256 MiB.
     *
     * @var int
     */
    const FREE_RESERVE = 268435456;
    /**
     * The mode of a pulled file: the mode a file of an FTP-pushed image has.
     *
     * @var int
     */
    const FILE_MODE = 0644;
    /**
     * The mode of a folder the pull creates in an image: the mode a folder
     * of an FTP-pushed image has.
     *
     * @var int
     */
    const DIR_MODE = 0755;
    /**
     * The size of one read, in bytes.
     *
     * @var int
     */
    const CHUNK = 1048576;
    /**
     * One chunk line of an index: offset, length, sha256 and "\n". The one
     * form every reader of a master index uses.
     *
     * @var string
     */
    const INDEX_LINE = '/^(\d{1,15}) (\d{1,15}) ([0-9a-f]{64})\n$/D';
    /**
     * The bytes of memory the need-set holds for one index line. Measured at
     * about 160 B per entry; 200 gives a margin.
     *
     * @var int
     */
    const NEED_ENTRY_BYTES = 200;
    /**
     * The part of the memory headroom the need-set may use. The rest is the
     * margin for the other buffers of the process.
     *
     * @var float
     */
    const HEADROOM_USABLE = 0.75;
    /**
     * The part of the free RAM (MemAvailable) a need-set may raise
     * memory_limit into. Half leaves room for the page cache the copy
     * itself uses and for the other services on the node.
     *
     * @var float
     */
    const MEM_AVAILABLE_SHARE = 0.5;
    /**
     * The deepest index folder _walkIdx() enters: a bound that stops a loop.
     *
     * @var int
     */
    const WALK_DEPTH = 16;
    /**
     * _scan() sends a keepalive check once in 1024 entries. A mask, so a
     * power of two less one.
     *
     * @var int
     */
    const TICK_MASK = 1023;
    /**
     * The most chunks of one run, so a run of tiny chunks cannot hold the
     * daemon's request open.
     *
     * @var int
     */
    const RUN_CHUNKS = 4096;
    /**
     * The most open source files at one time.
     *
     * @var int
     */
    const MAX_HANDLES = 16;
    /**
     * The clock, in Unix seconds: fn(): int. A test replaces it to make a
     * scan look slow.
     *
     * @var callable
     */
    public $clock;
    /**
     * The chmod of a file or folder: fn(string $path, int $mode): bool. A
     * test replaces it to see the calls.
     *
     * @var callable
     */
    public $chmod = 'chmod';
    /**
     * The link of a snapin file at its name: fn(string $from, string $to):
     * bool. A test replaces it to change the file between the check and the
     * link.
     *
     * @var callable
     */
    public $link = 'link';
    /**
     * The device of a path: fn(string $path): int|false. A test replaces it
     * to stand for a second file system.
     *
     * @var callable
     */
    public $devOf;
    /**
     * The free bytes on the file system of a path: fn(string $path):
     * float|int|false. A test replaces it to stand for a full disk.
     *
     * @var callable
     */
    public $freeOf = 'disk_free_space';
    /**
     * The bytes of memory this process may still use: fn(): int. The
     * memory_limit this process started with (not a raised one) less what is
     * in use now; PHP_INT_MAX when there is no limit. A test replaces it to make the need-set not fit.
     *
     * @var callable
     */
    public $headroom;
    /**
     * The bytes of RAM the kernel says are free: fn(): int, from
     * /proc/meminfo MemAvailable; 0 when it cannot be read, so the limit is
     * never raised blind. A test replaces it.
     *
     * @var callable
     */
    public $memAvailable;
    /**
     * The uid this script runs as: the owner a temporary folder must have.
     * A test replaces it to stand for another owner.
     *
     * @var int
     */
    public $uid;
    /**
     * The input stream.
     *
     * @var resource
     */
    private $_in;
    /**
     * The output stream.
     *
     * @var resource
     */
    private $_out;
    /**
     * The real ftppath of the running job.
     *
     * @var string
     */
    private $_realRoot = '';
    /**
     * The image folder of the running job.
     *
     * @var string
     */
    private $_jobFolder = '';
    /**
     * The folders of other images in the image folder, relative to it and in
     * lower case (#3549).
     *
     * @var string[]
     */
    private $_nested = [];
    /**
     * The patterns of what is in the image folder and is not this job's to
     * delete: those folders, and the copies that a capture kept (#3549).
     *
     * @var string[]
     */
    private $_foreign = [];
    /**
     * Whether a symlink in the way may be removed. Not before the daemon knows
     * that the folder is not the one of the master (#4248).
     *
     * @var bool
     */
    private $_mayUnlink = false;
    /**
     * The symlink on the way to the image folder that was left there, '' for
     * none.
     *
     * @var string
     */
    private $_linkInWay = '';
    /**
     * Whether a symlink in the image folder was left where a manifest file goes.
     *
     * @var bool
     */
    private $_isFileLinked = false;
    /**
     * The folders chunks may come from, in order; empty when this process
     * cannot read an index (no class file).
     *
     * @var string[]
     */
    private $_srcFolders = [];
    /**
     * The real path of each source folder, by folder.
     *
     * @var array
     */
    private $_folderReal = [];
    /**
     * Open source files of the chunked file in progress, by source number.
     *
     * @var array
     */
    private $_handles = [];
    /**
     * The path a keepalive names, and when the last line went out.
     *
     * @var string
     */
    private $_busy = '';
    /**
     * See _busy.
     *
     * @var int
     */
    private $_tickAt = 0;
    /**
     * Builds the writer.
     *
     * @param resource $in  The daemon's messages.
     * @param resource $out The replies.
     */
    public function __construct($in, $out)
    {
        $this->_in = $in;
        $this->_out = $out;
        $this->devOf = function (string $path) {
            $st = @stat($path);
            return false === $st ? false : (int)$st['dev'];
        };
        // Against the limit this process started with, not a raised one, so
        // every file over it passes the free-RAM check again. A raise is not
        // undone after its file: PHP keeps the freed need-set in its pools,
        // so ini_set refuses to lower the limit below the memory it holds.
        $baseLimit = self::_iniBytes((string)ini_get('memory_limit'));
        $this->headroom = function () use ($baseLimit): int {
            return $baseLimit < 0 ? PHP_INT_MAX : max(0, $baseLimit - memory_get_usage(true));
        };
        $this->memAvailable = function (): int {
            $info = (string)@file_get_contents('/proc/meminfo');
            return 1 === preg_match('/^MemAvailable:\s+(\d+) kB$/m', $info, $m)
                ? (int)$m[1] * 1024
                : 0;
        };
        $this->uid = posix_geteuid();
        $this->clock = function (): int {
            return time();
        };
    }
    /**
     * Whether a manifest path is safe as text: relative, with no `.`, `..`
     * or empty segment, no backslash, and only [A-Za-z0-9._/-]. The daemon
     * refuses a manifest with the same rule (FOG\Service\ImagePull).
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
     * A php.ini byte value ("128M", "1G", "-1") as bytes.
     *
     * @param string $value The value.
     *
     * @return int The bytes; -1 for no limit.
     */
    private static function _iniBytes(string $value): int
    {
        $value = trim($value);
        $bytes = (int)$value;
        switch (strtolower(substr($value, -1))) {
            case 'g':
                $bytes *= 1024;
                // no break
            case 'm':
                $bytes *= 1024;
                // no break
            case 'k':
                $bytes *= 1024;
        }
        return $bytes;
    }
    /**
     * Reads the first message and runs it.
     *
     * @return int The exit status: 0 when the protocol ended as it should.
     */
    public function run(): int
    {
        $line = fgets($this->_in);
        $msg = false === $line ? null : json_decode($line, true);
        if (is_array($msg) && isset($msg['sweep']) && is_array($msg['sweep'])) {
            return $this->_sweep($msg['sweep']);
        }
        if (is_array($msg) && isset($msg['job']) && is_array($msg['job'])) {
            return $this->_job($msg['job']);
        }
        foreach (['snapin' => '_snapin', 'snapindrop' => '_snapinDrop', 'snapinleft' => '_snapinLeft'] as $key => $method) {
            if (is_array($msg) && isset($msg[$key]) && is_array($msg[$key])) {
                return $this->$method($msg[$key]);
            }
        }
        $this->_send(['failed' => 'Image pull helper got no job']);
        return 2;
    }
    /**
     * Sends one message.
     *
     * @param array $msg The message.
     *
     * @return void
     */
    private function _send(array $msg): void
    {
        fwrite($this->_out, json_encode($msg, JSON_UNESCAPED_SLASHES) . "\n");
        fflush($this->_out);
    }
    /**
     * Ends a job as failed: empties the temporary folder and says why.
     *
     * @param string $tmp     The temporary folder of the image, or ''.
     * @param string $message Why.
     *
     * @return int 0
     */
    private function _fail(string $tmp, string $message): int
    {
        if ('' !== $tmp) {
            $this->_remove($tmp);
        }
        $this->_send(['failed' => $message]);
        return 0;
    }
    /**
     * The real image folder, which this makes when it is not there.
     *
     * @param string $realRoot The real ftppath.
     * @param string $folder   The image folder, relative to it.
     *
     * @return string|null null when it cannot be used, or when _linkInWay names
     *                     a symlink on the way that may not be removed
     */
    private function _imageFolder(string $realRoot, string $folder): ?string
    {
        $this->_linkInWay = '';
        $folderAbs = $this->_ensureDirs($realRoot, $folder);
        clearstatcache();
        $realFolder = null === $folderAbs ? false : realpath($folderAbs);
        return false === $realFolder || 0 !== strpos($realFolder, rtrim($realRoot, '/') . '/') ? null : $realFolder;
    }
    /**
     * What a message says about a symlink on the way to the image folder.
     *
     * @param string $realRoot The real ftppath.
     * @param string $folder   The image folder, relative to it.
     * @param string $link     The symlink.
     *
     * @return array link and behind
     */
    private static function _behind(string $realRoot, string $folder, string $link): array
    {
        $root = rtrim($realRoot, '/') . '/';
        clearstatcache(true);
        return ['link' => substr($link, strlen($root)), 'behind' => is_dir($root . $folder)];
    }
    /**
     * Runs one image.
     *
     * @param array $job image, root, folder, manifest, nested, cached.
     *
     * @return int The exit status.
     */
    private function _job(array $job): int
    {
        $imageID = (int)($job['image'] ?? 0);
        $root = (string)($job['root'] ?? '');
        $folder = trim((string)($job['folder'] ?? ''), '/');
        $manifest = [];
        foreach ((array)($job['manifest'] ?? []) as $file) {
            $path = (string)($file['path'] ?? '');
            if (!self::safePath($path)) {
                return $this->_fail('', 'The manifest names a path that is not safe');
            }
            $manifest[$path] = [
                'size' => (int)($file['size'] ?? -1),
                'sha256' => (string)($file['sha256'] ?? '')
            ];
        }
        $cached = (array)($job['cached'] ?? []);
        $this->_nested = array_map('strval', (array)($job['nested'] ?? []));
        $this->_foreign = array_map('strval', (array)($job['foreign'] ?? []));
        $this->_mayUnlink = true === ($job['unlink'] ?? null);
        $realRoot = realpath($root);
        if ($imageID < 1 || false === $realRoot || !is_dir($realRoot)
            || '' === $folder || false !== strpos($folder, "\0")
            || array_intersect(explode('/', $folder), ['', '.', '..'])
        ) {
            return $this->_fail('', 'The image folder cannot be used');
        }
        // An image folder that resolves outside the ftppath is refused, not
        // replaced: it may be the admin's link to another disk.
        clearstatcache();
        $before = realpath(rtrim($realRoot, '/') . '/' . $folder);
        if (false !== $before
            && 0 !== strpos($before, rtrim($realRoot, '/') . '/')
        ) {
            return $this->_fail('', 'The image folder resolves outside the storage path');
        }
        $link = $this->_linkToNested(rtrim($realRoot, '/'), $folder, $manifest);
        if (null !== $link) {
            return $this->_fail(
                '',
                sprintf(
                    '%s is a symlink, and the folder of another image is behind it. Nothing was changed. Replace the symlink with a folder, or give that image a path outside this one',
                    addcslashes($link, "\0..\37\177")
                )
            );
        }
        // Before the listing: that already deletes a symlink on its way.
        $vacant = true === ($job['vacant'] ?? null);
        if ($vacant && false !== $before) {
            $end = $this->_stopForFiles('', $before);
            if (null !== $end) {
                return $end;
            }
        }
        // Null with a link in the way: the image then has no folder of its own
        // here, so every file is needed, and "move" makes the folder.
        $realFolder = $this->_imageFolder($realRoot, $folder);
        $link = $this->_linkInWay;
        if (null === $realFolder && '' === $link) {
            return $this->_fail('', 'The image folder resolves outside the storage path');
        }
        // The temporary folder: never a link (a link is deleted and a folder
        // made), 0700, owned by this account. An existing folder with another
        // mode or owner is refused (_ensureDirs()).
        $pullRoot = $this->_ensureDirs($realRoot, self::PULL_DIR, 0700);
        $tmp = null === $pullRoot
            ? null
            : $this->_ensureDirs($pullRoot, self::_stageName($job['stage'] ?? null) ?? (string)$imageID, 0700);
        // No folder can be made when the storage is read-only or full. That
        // matters only when a file is needed (#4725).
        $noFolder = '';
        if (null === $tmp) {
            if ('' === $this->_mkdirError) {
                return $this->_fail(
                    '',
                    'The temporary folder cannot be used: it must be a folder of mode 0700 owned by the storage account'
                );
            }
            $noFolder = 'The temporary folder cannot be made: ' . $this->_mkdirError;
            $tmp = '';
        }
        // The listing: what is live and right, what is staged and right, and
        // what is needed. A part file and a staged file the manifest does not
        // name are removed first.
        if ('' !== $tmp) {
            $this->_cleanStaging($tmp, $manifest);
        }
        $needs = [];
        $staged = [];
        foreach ($manifest as $path => $want) {
            // A key of digits only is an int in PHP.
            $path = (string)$path;
            $have = null === $realFolder ? null : $this->_have($realFolder, $path, $want, (array)($cached[$path] ?? []));
            if (null !== $have) {
                // A live file that is right makes a staged copy useless.
                if ('' !== $tmp) {
                    $this->_dropStaged($tmp, $path);
                }
                $this->_send(['have' => $path] + $have);
                continue;
            }
            if ('' === $tmp) {
                return $this->_fail('', $noFolder);
            }
            if ($this->_staged($tmp, $path, $want)) {
                $staged[$path] = true;
                $this->_send(['staged' => $path]);
                continue;
            }
            $needs[$path] = true;
            $this->_send(['need' => $path]);
        }
        // rename() must stay on one file system, so it is atomic and never
        // fails with EXDEV.
        if (($needs || $staged) && ($this->devOf)($tmp) !== ($this->devOf)($realFolder ?? dirname($link))) {
            return $this->_fail(
                $tmp,
                sprintf(
                    'Image folder is on another file system than %s; an HTTPS pull needs one file system',
                    addcslashes($root, "\0..\37\177")
                )
            );
        }
        // The files to fetch must fit before the first byte is fetched. No
        // in-place fallback: the staged copy is the only way a cut pull
        // leaves the old generation whole. The staged files stay.
        $need = 0;
        foreach (array_keys($needs) as $path) {
            $need += $manifest[(string)$path]['size'];
        }
        $free = $needs ? ($this->freeOf)($tmp) : false;
        if (false !== $free && (float)$free < $need + self::FREE_RESERVE) {
            $this->_send(['nospace' => ['need' => $need, 'free' => (int)$free]]);
            return 0;
        }
        $this->_realRoot = $realRoot;
        $this->_jobFolder = $folder;
        $this->_srcFolders = $this->_loadSources($job);
        // The needs the daemon may fetch an index for: a usable local index
        // exists, and the file is not empty.
        $chunked = [];
        if ($needs && [] !== $this->_srcFolders) {
            $first = (string)key($needs);
            $this->_busyStart($first);
            if ($this->_anySource($first)) {
                foreach (array_keys($needs) as $path) {
                    if ($manifest[(string)$path]['size'] > 0) {
                        $chunked[(string)$path] = true;
                    }
                }
            }
        }
        $links = null === $realFolder ? self::_behind($realRoot, $folder, $link) : ['link' => '', 'behind' => true];
        $this->_send(
            ['listed' => count($manifest)]
            + ($needs && (null === $realFolder || $this->_isFileLinked) ? $links : [])
            + ([] === $chunked ? [] : ['chunked' => array_map('strval', array_keys($chunked))])
        );
        $tried = [];
        while ($needs) {
            $line = fgets($this->_in);
            if (false === $line) {
                // Paused or stopped by the daemon: no reply, no deletes.
                return 0;
            }
            $frame = json_decode($line, true);
            if (is_array($frame) && isset($frame['chunked'])) {
                $end = $this->_chunkedFrame($frame, $tmp, $manifest, $chunked, $needs, $staged, $tried);
                if (null !== $end) {
                    return $end;
                }
                continue;
            }
            $path = is_array($frame) ? (string)($frame['file'] ?? '') : '';
            $size = is_array($frame) ? ($frame['size'] ?? null) : null;
            if (!isset($needs[$path]) || !is_int($size)
                || $size !== $manifest[$path]['size']
            ) {
                return $this->_fail($tmp, 'The image pull helper got a frame it did not ask for');
            }
            $wrote = $this->_write($tmp, $path, $size, $manifest[$path]);
            if (null === $wrote) {
                // The input ended inside the frame: _write() removed that
                // part file; the staged files stay for the next pass.
                return 3;
            }
            if (isset($wrote['error'])) {
                $this->_send(['error' => $path, 'message' => $wrote['error']]);
                return $this->_fail($tmp, $wrote['error']);
            }
            unset($needs[$path]);
            $staged[$path] = true;
            $this->_send(['wrote' => $path] + $wrote);
        }
        // The files can also arrive while the pull fetches.
        if ($vacant && null !== $realFolder) {
            $end = $this->_stopForFiles($tmp, $realFolder);
            if (null !== $end) {
                return $end;
            }
        }
        // Every file is staged. A WIM image must hold the index that the
        // source named, before anything moves (#3577). The temporary folder
        // stays: a half-moved image is retried, and the sweep of the daemon
        // empties it for a failed one.
        $ready = [
            'staged' => count($staged),
            'extra' => null === $realFolder ? 0 : $this->_deleteExtra($realFolder, '', $manifest, true)
        ];
        if (null === $realFolder) {
            $ready += self::_behind($realRoot, $folder, $link);
        }
        // A file that is too much cannot be deleted there either.
        if ('' === $tmp && $ready['extra'] > 0) {
            return $this->_fail('', $noFolder);
        }
        $wim = $job['wim'] ?? null;
        if (is_array($wim)) {
            // The file that will be live after the move: the staged one, or
            // the one that is there and right.
            $at = function (string $path) use ($staged, $tmp, $realFolder): string {
                return isset($staged[$path]) ? self::_stagePath($tmp, $path, '.ok') : $realFolder . '/' . $path;
            };
            $file = (string)($wim['file'] ?? '');
            $bad = isset($manifest[$file])
                ? $this->_wimRefusal($wim, $at($file))
                : ['why' => 'the source sent no ' . $file];
            if (null !== $bad) {
                $this->_send(['badwim' => $bad]);
                return 0;
            }
            // '' is no text of a capture: absent, too long or unreadable.
            $capture = (string)($wim['capture'] ?? '');
            $max = (int)($wim['captureMax'] ?? 0);
            $ready['capture'] = base64_encode(
                isset($manifest[$capture]) && $manifest[$capture]['size'] <= $max
                    ? (string)@file_get_contents($at($capture), false, null, 0, $max)
                    : ''
            );
        }
        $this->_send(['ready' => $ready]);
        $line = fgets($this->_in);
        $answer = false === $line ? null : json_decode($line, true);
        if (!is_array($answer) || true !== ($answer['move'] ?? null)) {
            // Paused or stopped by the daemon: no reply, nothing moved.
            return 0;
        }
        // "move" means that the daemon found no reason to keep the folder as it is.
        $this->_mayUnlink = true;
        $realFolder = $realFolder ?? $this->_imageFolder($realRoot, $folder);
        if (null === $realFolder) {
            return $this->_fail($tmp, 'The image folder resolves outside the storage path');
        }
        $error = $this->_move($realFolder, $tmp, $manifest, array_keys($staged));
        if (null !== $error) {
            return $this->_fail($tmp, $error);
        }
        // Not when there was nothing to change: the daemon did not ask then,
        // and a file that came in since is possibly one of the master.
        if ($ready['staged'] > 0 || $ready['extra'] > 0) {
            $this->_deleteExtra($realFolder, '', $manifest);
        }
        if ('' !== $tmp) {
            $this->_remove($tmp);
        }
        $this->_send(['done' => true]);
        return 0;
    }
    /**
     * Why a WIM file does not serve this pull. WimImport reads the editions
     * of an imported file with the same parser.
     *
     * @param array  $wim  index, appliedBytes and classes: the daemon's
     *                     HTTPResponseCodes.php and WimFile.php, loaded as the
     *                     chunker is.
     * @param string $path The file.
     *
     * @return array|null the badwim message: why is the reason; '' when the
     *                    file has no such index, or, with bytes, when the
     *                    edition has another applied size. Null when the file
     *                    serves the pull.
     */
    private function _wimRefusal(array $wim, string $path): ?array
    {
        $classes = [
            \FOG\Router\HTTPResponseCodes::class => '/src/Router/HTTPResponseCodes.php',
            \FOG\Util\WimFile::class => '/src/Util/WimFile.php'
        ];
        $files = array_values((array)($wim['classes'] ?? []));
        foreach (array_keys($classes) as $i => $class) {
            if (!$this->_loadClass($class, (string)($files[$i] ?? ''), $classes[$class])) {
                return ['why' => 'the WIM reader is not installed'];
            }
        }
        clearstatcache(true, $path);
        $st = @lstat($path);
        $fh = false !== $st && 0100000 === ($st['mode'] & 0170000) ? @fopen($path, 'rb') : false;
        if (false === $fh) {
            return ['why' => 'it cannot be read'];
        }
        try {
            $editions = \FOG\Util\WimFile::parse(
                static function (int $offset, int $length) use ($fh): string {
                    $data = 0 === fseek($fh, $offset) ? stream_get_contents($fh, $length) : false;
                    if (false === $data || strlen($data) !== $length) {
                        throw new \RuntimeException('it cannot be read');
                    }
                    return $data;
                },
                (int)$st['size']
            );
        } catch (\Exception $e) {
            return ['why' => $e->getMessage()];
        } finally {
            fclose($fh);
        }
        $index = (int)($wim['index'] ?? 0);
        $edition = array_column($editions, null, 'index')[$index] ?? null;
        if (null === $edition) {
            return ['why' => ''];
        }
        // An imported file is deployed at this index, with this size. A FOG
        // capture (0) takes both from its own image.json.
        $applied = (int)($wim['appliedBytes'] ?? 0);
        if ($applied < 1) {
            return null;
        }
        if ('' !== $edition['refusal']) {
            return ['why' => $edition['refusal']];
        }
        return $applied === $edition['appliedBytes'] ? null : ['why' => '', 'bytes' => $edition['appliedBytes']];
    }
    /**
     * The path of a staged file or of its sidecar.
     *
     * @param string $tmp    The temporary folder of the image.
     * @param string $path   The manifest path.
     * @param string $suffix .ok, .ok.json or .part.
     *
     * @return string
     */
    private static function _stagePath(string $tmp, string $path, string $suffix): string
    {
        return $tmp . '/' . hash('sha256', $path) . $suffix;
    }
    /**
     * Removes the staged file and the sidecar of a path.
     *
     * @param string $tmp  The temporary folder of the image.
     * @param string $path The manifest path.
     *
     * @return void
     */
    private function _dropStaged(string $tmp, string $path): void
    {
        @unlink(self::_stagePath($tmp, $path, '.ok'));
        @unlink(self::_stagePath($tmp, $path, '.ok.json'));
    }
    /**
     * Removes every part and index file of the temporary folder, and every
     * staged file or sidecar the manifest does not name. A sidecar with no
     * staged file goes too. What the manifest names is judged by _staged().
     *
     * @param string $tmp      The temporary folder of the image.
     * @param array  $manifest path => size, sha256.
     *
     * @return void
     */
    private function _cleanStaging(string $tmp, array $manifest): void
    {
        $named = [];
        foreach (array_keys($manifest) as $path) {
            $named[hash('sha256', (string)$path)] = true;
        }
        foreach ((array)@scandir($tmp) as $name) {
            if (1 !== preg_match('/^([0-9a-f]{64})\.(part|idx|ok|ok\.json)$/D', (string)$name, $m)) {
                continue;
            }
            $drop = 'part' === $m[2] || 'idx' === $m[2] || !isset($named[$m[1]])
                || ('ok.json' === $m[2] && !is_file($tmp . '/' . $m[1] . '.ok'));
            if ($drop) {
                @unlink($tmp . '/' . $name);
            }
        }
    }
    /**
     * Whether a manifest file is staged and right. The sidecar must name the
     * path, size and sha256 of the manifest, and the staged file is hashed
     * again at every listing: it is kept only if its sha256 matches. One that
     * fails is removed.
     *
     * @param string $tmp  The temporary folder of the image.
     * @param string $path The manifest path.
     * @param array  $want size, sha256.
     *
     * @return bool
     */
    private function _staged(string $tmp, string $path, array $want): bool
    {
        $ok = self::_stagePath($tmp, $path, '.ok');
        clearstatcache(true, $ok);
        $st = @lstat($ok);
        $side = is_array($st) && 0100000 === ($st['mode'] & 0170000)
            ? json_decode((string)@file_get_contents($ok . '.json'), true)
            : null;
        if (is_array($side) && ($side['path'] ?? null) === $path
            && ($side['size'] ?? null) === $want['size'] && (int)$st['size'] === $want['size']
            && is_string($side['sha256'] ?? null) && hash_equals($want['sha256'], $side['sha256'])
        ) {
            // The stat is never trusted: lstat() has a 1 s resolution, so it
            // cannot prove a file is unchanged. Only a hash of the bytes can
            // say it is right. Staged files are the changed files only.
            $sha = $this->_hash($ok, $path, $st);
            if (null !== $sha && hash_equals($want['sha256'], $sha)) {
                return $this->_writeSidecar($ok, $path, $want) === null;
            }
        }
        $this->_dropStaged($tmp, $path);
        return false;
    }
    /**
     * The fields of a staged file's lstat() the sidecar keeps.
     *
     * @param array $st The lstat().
     *
     * @return array dev, ino, mtime, ctime
     */
    private function _sideStat(array $st): array
    {
        return [
            'dev' => (int)$st['dev'],
            'ino' => (int)$st['ino'],
            'mtime' => (int)$st['mtime'],
            'ctime' => (int)$st['ctime']
        ];
    }
    /**
     * Writes the sidecar of a staged file, from the file's own lstat().
     *
     * @param string $ok   The staged file.
     * @param string $path The manifest path.
     * @param array  $want size, sha256.
     *
     * @return string|null an error message; null when it is written
     */
    private function _writeSidecar(string $ok, string $path, array $want): ?string
    {
        clearstatcache(true, $ok);
        $st = @lstat($ok);
        if (false === $st) {
            return 'The file cannot be put in place';
        }
        $body = json_encode(
            ['path' => $path, 'size' => $want['size'], 'sha256' => $want['sha256']] + $this->_sideStat($st),
            JSON_UNESCAPED_SLASHES
        );
        return strlen($body) === @file_put_contents($ok . '.json', $body)
            ? null
            : 'The temporary file cannot be written';
    }
    /**
     * Moves every staged file into the image folder: renames it over its
     * target, reads the target with lstat(), and sends it as moved. The
     * sidecar goes after the line, so a move that stops here leaves no
     * staged file that is already live.
     *
     * @param string $folder   The real image folder.
     * @param string $tmp      The temporary folder of the image.
     * @param array  $manifest path => size, sha256.
     * @param array  $paths    The staged manifest paths.
     *
     * @return string|null an error message; null when every file moved
     */
    private function _move(string $folder, string $tmp, array $manifest, array $paths): ?string
    {
        foreach ($paths as $path) {
            $path = (string)$path;
            $dir = dirname($path);
            if (null === $this->_ensureDirs($folder, '.' === $dir ? '' : $dir)) {
                return 'A folder of the file cannot be created';
            }
            $ok = self::_stagePath($tmp, $path, '.ok');
            $target = $folder . '/' . $path;
            if (!@rename($ok, $target)) {
                return 'The file cannot be put in place';
            }
            clearstatcache(true, $target);
            $st = @lstat($target);
            if (false === $st) {
                return 'The file cannot be put in place';
            }
            $this->_send(
                [
                    'moved' => $path,
                    'size' => (int)$st['size'],
                    'mtime' => (int)$st['mtime'],
                    'ctime' => (int)$st['ctime'],
                    'sha256' => $manifest[$path]['sha256']
                ]
            );
            @unlink($ok . '.json');
        }
        return null;
    }
    /**
     * Handles one {"chunked"} frame of a job: checks it, builds the file from
     * chunks and sends the result.
     *
     * @param array  $frame      The frame.
     * @param string $tmp        The temporary folder of the image.
     * @param array  $manifest   path => size, sha256.
     * @param array  $chunked    The paths the daemon may send an index for.
     * @param array  $needs      The paths still needed; a written one is removed.
     * @param array  $staged     The staged paths; a written one is added.
     * @param array  $tried      The paths that had a chunked frame; updated.
     *
     * @return int|null The exit status when the job ends; null to read the
     *                  next frame.
     */
    private function _chunkedFrame(
        array $frame,
        string $tmp,
        array $manifest,
        array $chunked,
        array &$needs,
        array &$staged,
        array &$tried
    ): ?int {
        $path = (string)$frame['chunked'];
        $size = $frame['size'] ?? null;
        $bytes = $frame['index'] ?? null;
        // Once per file: after a refusal, an abandon or a mismatch the daemon
        // sends a whole file frame. $chunked is not empty only when the class
        // file loaded, so the class constant is safe to read here.
        if (!isset($chunked[$path], $needs[$path]) || isset($tried[$path])
            || !is_int($size) || $size !== $manifest[$path]['size']
            || !is_int($bytes) || $bytes < 1 || $bytes > \FOG\Util\ImageChunker::INDEX_MAX
        ) {
            return $this->_fail($tmp, 'The image pull helper got a frame it did not ask for');
        }
        $tried[$path] = true;
        $res = $this->_chunked($tmp, $path, $bytes, $manifest[$path]);
        if (isset($res['eof'])) {
            // The input ended inside the frame: _build() removed that part
            // file; the staged files stay for the next pass.
            return 3;
        }
        if (isset($res['frame'])) {
            return $this->_fail($tmp, 'The image pull helper got a frame it did not ask for');
        }
        if (isset($res['error'])) {
            $this->_send(['error' => $path, 'message' => $res['error']]);
            return $this->_fail($tmp, $res['error']);
        }
        foreach (['refused', 'nolocal', 'mismatch'] as $kind) {
            if (isset($res[$kind])) {
                $this->_send([$kind => $path]);
            }
        }
        if (isset($res['wrote'])) {
            unset($needs[$path]);
            $staged[$path] = true;
            $this->_send(['wrote' => $path] + $res['wrote']);
        }
        return null;
    }
    /**
     * Why the last _ensureDirs() could not make a folder; '' when it could, or
     * when it refused one that is there.
     *
     * @var string
     */
    private $_mkdirError = '';
    /**
     * Makes sure each folder of a relative path exists below a base, as a
     * real folder. A symlink is deleted and replaced with a folder; it is
     * never followed.
     *
     * @param string $base A real folder.
     * @param string $rel  The folders below it, '/' separated; '' for none.
     * @param int    $mode The mode of a folder this creates. 0700 marks a
     *                     temporary folder: one that exists must also be
     *                     0700 and owned by $this->uid.
     *
     * @return string|null The full path; null when a part is not a folder
     */
    private function _ensureDirs(string $base, string $rel, int $mode = self::DIR_MODE): ?string
    {
        $this->_mkdirError = '';
        $path = rtrim($base, '/');
        foreach ('' === $rel ? [] : explode('/', $rel) as $part) {
            $path .= '/' . $part;
            clearstatcache(true, $path);
            $st = @lstat($path);
            if (false !== $st && 0120000 === ($st['mode'] & 0170000)) {
                // 0700 is a temporary folder, which no image has files in.
                if (0700 !== $mode && !$this->_mayUnlink) {
                    $this->_linkInWay = $path;
                    return null;
                }
                if (!@unlink($path)) {
                    return null;
                }
                $st = false;
            }
            if (false === $st) {
                error_clear_last();
                if (!@mkdir($path, $mode)) {
                    // Such as "Read-only file system".
                    $this->_mkdirError = preg_replace('/^mkdir\(\): /', '', (string)(error_get_last()['message'] ?? 'unknown error'));
                    return null;
                }
                ($this->chmod)($path, $mode);
                continue;
            }
            if (0040000 !== ($st['mode'] & 0170000)) {
                return null;
            }
            // A temporary folder that already exists must be private to
            // this account, as the one made above is: mode 0700, owned by
            // this uid. Another owner or mode is refused, not repaired.
            if (0700 === $mode
                && (0700 !== ($st['mode'] & 07777) || (int)$st['uid'] !== (int)$this->uid)
            ) {
                return null;
            }
        }
        return $path;
    }
    /**
     * Finds a symlink that this job would delete although the folder of
     * another image is behind it (#3549). _ensureDirs() and _lookup() delete
     * each symlink on the way to the image folder and to a manifest file.
     *
     * @param string $realRoot The real ftppath, with no slash at the end.
     * @param string $folder   The image folder, relative to it.
     * @param array  $manifest path => size, sha256.
     *
     * @return string|null The symlink; null when there is none
     */
    private function _linkToNested(string $realRoot, string $folder, array $manifest): ?string
    {
        if ([] === $this->_nested) {
            return null;
        }
        clearstatcache();
        $full = $realRoot;
        foreach (explode('/', $folder) as $part) {
            $full .= '/' . $part;
            if (is_link($full)) {
                return $full;
            }
        }
        foreach (array_keys($manifest) as $path) {
            $rel = '';
            foreach (explode('/', (string)$path) as $part) {
                $rel .= $part;
                if (!$this->_isAboveNested($rel)) {
                    break;
                }
                if (is_link($full . '/' . $rel)) {
                    return $full . '/' . $rel;
                }
                $rel .= '/';
            }
        }
        return null;
    }
    /**
     * Whether the folder of another image is below a path. Without letter
     * case, as FOG compares two image paths: the node's disk can ignore it.
     *
     * @param string $rel A path, relative to the image folder.
     *
     * @return bool
     */
    private function _isAboveNested(string $rel): bool
    {
        foreach ($this->_nested as $nested) {
            if (0 === strpos($nested, mb_strtolower($rel, 'UTF-8') . '/')) {
                return true;
            }
        }
        return false;
    }
    /**
     * Looks a path up below a folder without following a symlink. A symlink
     * on the way is deleted.
     *
     * @param string $folder The real image folder.
     * @param string $path   The manifest path.
     * @param bool   $unlink False to leave a symlink in place: a chunk source
     *                       in the folder of another image is not this pull's
     *                       to clean.
     *
     * @return array|null The lstat() of a regular file; null when it is not
     *                    one
     */
    private function _lookup(string $folder, string $path, bool $unlink = true): ?array
    {
        $parts = explode('/', $path);
        $full = $folder;
        foreach ($parts as $i => $part) {
            $full .= '/' . $part;
            clearstatcache(true, $full);
            $st = @lstat($full);
            if (false === $st) {
                return null;
            }
            if (0120000 === ($st['mode'] & 0170000)) {
                // Left there, the file behind it is needed all the same, and
                // _move() replaces the link.
                if ($unlink && $this->_mayUnlink) {
                    @unlink($full);
                } elseif ($unlink) {
                    $this->_isFileLinked = true;
                }
                return null;
            }
            $last = $i === count($parts) - 1;
            $type = $st['mode'] & 0170000;
            if (($last && 0100000 !== $type) || (!$last && 0040000 !== $type)) {
                return null;
            }
            if ($last) {
                return $st;
            }
        }
        return null;
    }
    /**
     * Whether a manifest file is present and right.
     *
     * @param string $folder The real image folder.
     * @param string $path   The manifest path.
     * @param array  $want   size, sha256.
     * @param array  $row    The cached hash row, or [].
     *
     * @return array|null size, mtime, ctime, sha256; null when it is needed
     */
    private function _have(string $folder, string $path, array $want, array $row): ?array
    {
        $st = $this->_lookup($folder, $path);
        if (null === $st || (int)$st['size'] !== $want['size']) {
            return null;
        }
        $stat = [
            'size' => (int)$st['size'],
            'mtime' => (int)$st['mtime'],
            'ctime' => (int)$st['ctime']
        ];
        if (isset($row['sha256'])
            && (int)($row['size'] ?? -1) === $stat['size']
            && (int)($row['mtime'] ?? -1) === $stat['mtime']
            && (int)($row['ctime'] ?? -1) === $stat['ctime']
        ) {
            $sha = (string)$row['sha256'];
        } else {
            $sha = $this->_hash($folder . '/' . $path, $path, $st);
        }
        if (null === $sha || !hash_equals($want['sha256'], $sha)) {
            return null;
        }
        return $stat + ['sha256' => $sha];
    }
    /**
     * The sha256 of a file, with a {"hashing"} line at least every
     * HASHING_EVERY seconds.
     *
     * @param string $full The file.
     * @param string $path The manifest path, for the progress line.
     * @param array  $st   Its lstat(): the open file must be the same one.
     *
     * @return string|null
     */
    private function _hash(string $full, string $path, array $st): ?string
    {
        $fh = @fopen($full, 'rb');
        if (false === $fh) {
            return null;
        }
        $fst = fstat($fh);
        if (false === $fst || $fst['ino'] !== $st['ino'] || $fst['dev'] !== $st['dev']) {
            fclose($fh);
            return null;
        }
        $ctx = hash_init('sha256');
        $this->_busyStart($path);
        while (!feof($fh)) {
            $chunk = fread($fh, self::CHUNK);
            if (false === $chunk) {
                fclose($fh);
                return null;
            }
            hash_update($ctx, $chunk);
            $this->_tick();
        }
        fclose($fh);
        return hash_final($ctx);
    }
    /**
     * Writes one file frame to a temporary file, checks it and stages it.
     *
     * @param string $tmp    The temporary folder of the image.
     * @param string $path   The manifest path.
     * @param int    $size   The frame size: the manifest size.
     * @param array  $want   size, sha256.
     *
     * @return array|null size, sha256, or error => message; null when the
     *                    input ended inside the frame
     */
    private function _write(string $tmp, string $path, int $size, array $want): ?array
    {
        list($fh, $part, $error) = $this->_openPart($tmp, $path);
        $ctx = hash_init('sha256');
        // A failed write keeps reading, so the frame is drained.
        $complete = $this->_readPieces($size, function (string $chunk) use ($ctx, &$fh, $part, &$error): bool {
            hash_update($ctx, $chunk);
            if (false !== $fh && strlen($chunk) !== fwrite($fh, $chunk)) {
                fclose($fh);
                @unlink($part);
                $fh = false;
                $error = 'The temporary file cannot be written';
            }
            return true;
        });
        if (!$complete) {
            if (false !== $fh) {
                fclose($fh);
                @unlink($part);
            }
            return null;
        }
        if (false === $fh) {
            return ['error' => (string)$error];
        }
        fclose($fh);
        if (!hash_equals($want['sha256'], hash_final($ctx))) {
            @unlink($part);
            return ['error' => 'The file does not match the manifest'];
        }
        return $this->_stage($tmp, $path, $want);
    }
    /**
     * Opens the temporary file of a path. The folders of the file in the
     * image folder are made later, by the move.
     *
     * @param string $tmp  The temporary folder of the image.
     * @param string $path The manifest path.
     *
     * @return array [handle or false, the temporary path, an error or null]
     */
    private function _openPart(string $tmp, string $path): array
    {
        $error = null;
        $part = self::_stagePath($tmp, $path, '.part');
        $fh = $this->_freshFile($part);
        if (false === $fh) {
            $error = 'The temporary file cannot be created';
        }
        return [$fh, $part, $error];
    }
    /**
     * Opens a new file for writing. A leftover, or a planted symlink, is
     * removed and never followed; 'x' then refuses any file that is there.
     *
     * @param string $file The file.
     *
     * @return resource|false
     */
    private function _freshFile(string $file)
    {
        clearstatcache(true, $file);
        if (false !== @lstat($file)) {
            @unlink($file);
        }
        return @fopen($file, 'x');
    }
    /**
     * Reads exactly $bytes bytes from the input in CHUNK pieces and gives each
     * piece to a callback.
     *
     * @param int      $bytes How many bytes.
     * @param callable $each  fn(string $piece): bool; false stops the read.
     *
     * @return bool false when the input ended before $bytes were read; true
     *              when they were, or when the callback stopped the read
     */
    private function _readPieces(int $bytes, callable $each): bool
    {
        $left = $bytes;
        while ($left > 0) {
            $piece = fread($this->_in, min(self::CHUNK, $left));
            if (false === $piece || '' === $piece) {
                return false;
            }
            $left -= strlen($piece);
            if (!$each($piece)) {
                return true;
            }
        }
        return true;
    }
    /**
     * Stages a checked temporary file: mode 0644, renamed to .ok in the same
     * folder, with its sidecar. Nothing goes in the image folder.
     *
     * @param string $tmp  The temporary folder of the image.
     * @param string $path The manifest path.
     * @param array  $want size, sha256.
     *
     * @return array size, sha256, or error => message
     */
    private function _stage(string $tmp, string $path, array $want): array
    {
        $part = self::_stagePath($tmp, $path, '.part');
        $ok = self::_stagePath($tmp, $path, '.ok');
        ($this->chmod)($part, self::FILE_MODE);
        if (!@rename($part, $ok)) {
            @unlink($part);
            return ['error' => 'The file cannot be put in place'];
        }
        $error = $this->_writeSidecar($ok, $path, $want);
        if (null !== $error) {
            $this->_dropStaged($tmp, $path);
            return ['error' => $error];
        }
        return ['size' => $want['size'], 'sha256' => $want['sha256']];
    }
    /**
     * Starts a long read of one path: a keepalive line goes out now, and
     * _tick() sends the next ones.
     *
     * @param string $path The manifest path the keepalive names.
     *
     * @return void
     */
    private function _busyStart(string $path): void
    {
        $this->_busy = $path;
        $this->_tickAt = ($this->clock)();
        $this->_send(['hashing' => $path]);
    }
    /**
     * Sends {"hashing"} when HASHING_EVERY seconds have passed since the
     * last line, so the daemon's stall timer never runs out on a slow read.
     *
     * @return void
     */
    private function _tick(): void
    {
        $now = ($this->clock)();
        if ($now - $this->_tickAt >= self::HASHING_EVERY) {
            $this->_send(['hashing' => $this->_busy]);
            $this->_tickAt = $now;
        }
    }
    /**
     * Loads ImageChunker.php, as chunk-index.php does: the installed class
     * file by its name, not a link. The daemon names it in the job.
     *
     * @param string $classFile The absolute path.
     *
     * @return bool whether the class can be used
     */
    private function _loadChunker(string $classFile): bool
    {
        return $this->_loadClass(\FOG\Util\ImageChunker::class, $classFile, '/src/Util/ImageChunker.php')
            && \FOG\Util\ImageChunker::isSupported();
    }
    /**
     * Loads one installed class file that the daemon names: the file it is
     * said to be, by its path, and not a link. Nothing else is loaded.
     *
     * @param string $class     The class.
     * @param string $classFile The absolute path.
     * @param string $suffix    How the path of this class ends.
     *
     * @return bool whether the class is there
     */
    private function _loadClass(string $class, string $classFile, string $suffix): bool
    {
        if (class_exists($class, false)) {
            return true;
        }
        if ('/' !== substr($classFile, 0, 1)
            || $suffix !== substr($classFile, -strlen($suffix))
            || is_link($classFile)
            || !is_file($classFile)
        ) {
            return false;
        }
        require $classFile;
        return true;
    }
    /**
     * The folders chunks may come from, in the daemon's order, each checked
     * as text. Empty when the class cannot be loaded.
     *
     * @param array $job The job.
     *
     * @return string[]
     */
    private function _loadSources(array $job): array
    {
        if (!$this->_loadChunker((string)($job['class'] ?? ''))) {
            return [];
        }
        $out = [];
        foreach ((array)($job['sources'] ?? []) as $source) {
            $f = trim((string)(is_array($source) ? ($source['folder'] ?? '') : ''), '/');
            $top = explode('/', $f)[0];
            if (!self::safePath($f) || \FOG\Util\ImageChunker::CHUNK_DIR === $top
                || self::PULL_DIR === $top || in_array($f, $out, true)
            ) {
                continue;
            }
            $out[] = $f;
        }
        return $out;
    }
    /**
     * Whether a path is a real folder: not a link.
     *
     * @param string $path The path.
     *
     * @return bool
     */
    private function _isRealDir(string $path): bool
    {
        clearstatcache(true, $path);
        $st = @lstat($path);
        return false !== $st && 0040000 === ($st['mode'] & 0170000);
    }
    /**
     * The files below a folder of the index that have an index, as paths
     * below the image folder. No link is followed.
     *
     * @param string $dir    The index folder.
     * @param string $prefix The folders below the image folder so far.
     * @param int    $depth  The depth so far.
     *
     * @return \Generator
     */
    private function _walkIdx(string $dir, string $prefix, int $depth): \Generator
    {
        foreach ((array)@scandir($dir) as $name) {
            $name = (string)$name;
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $full = $dir . '/' . $name;
            clearstatcache(true, $full);
            $st = @lstat($full);
            if (false === $st) {
                continue;
            }
            $rel = '' === $prefix ? $name : $prefix . '/' . $name;
            $type = $st['mode'] & 0170000;
            if (0040000 === $type && $depth < self::WALK_DEPTH) {
                foreach ($this->_walkIdx($full, $rel, $depth + 1) as $found) {
                    yield $found;
                }
            } elseif (0100000 === $type && '.idx' === substr($name, -4)
                && self::safePath(substr($rel, 0, -4))
            ) {
                yield substr($rel, 0, -4);
            }
        }
    }
    /**
     * The files of an image folder that have an index.
     *
     * @param string $folder The image folder, relative to the root.
     *
     * @return \Generator
     */
    private function _indexed(string $folder): \Generator
    {
        $dir = $this->_realRoot;
        $parts = array_merge(
            [\FOG\Util\ImageChunker::CHUNK_DIR, \FOG\Util\ImageChunker::INDEX_DIR],
            explode('/', $folder)
        );
        foreach ($parts as $part) {
            $dir .= '/' . $part;
            if (!$this->_isRealDir($dir)) {
                return;
            }
        }
        foreach ($this->_walkIdx($dir, '', 0) as $rel) {
            yield $rel;
        }
    }
    /**
     * Every file a chunk may come from: the earlier copy of this file, then
     * the other files of this image, then the files of every other image.
     * The order matters: the same file shares the most chunks, so it gives
     * the most hits; the same image comes next; other images come last.
     *
     * @param string $path The file being built.
     *
     * @return \Generator yields [image folder, file below it]
     */
    private function _candidates(string $path): \Generator
    {
        yield [$this->_jobFolder, $path];
        foreach ($this->_srcFolders as $folder) {
            foreach ($this->_indexed($folder) as $rel) {
                if ($folder !== $this->_jobFolder || $rel !== $path) {
                    yield [$folder, $rel];
                }
            }
        }
    }
    /**
     * Opens a source file: the no-follow lookup (a link is left alone), then
     * 'rbn' and an fstat() that must show the same regular file.
     *
     * @param string $folder The image folder.
     * @param string $rel    The file below it.
     *
     * @return array|null [handle, fstat]
     */
    private function _openSource(string $folder, string $rel): ?array
    {
        if (!isset($this->_folderReal[$folder])) {
            $real = realpath($this->_realRoot . '/' . $folder);
            $this->_folderReal[$folder] = false !== $real && is_dir($real)
                && 0 === strpos($real . '/', $this->_realRoot . '/')
                ? $real
                : false;
        }
        $real = $this->_folderReal[$folder];
        $st = false === $real ? null : $this->_lookup($real, $rel, false);
        if (null === $st) {
            return null;
        }
        $fh = @fopen($real . '/' . $rel, 'rbn');
        if (false === $fh) {
            return null;
        }
        $fst = fstat($fh);
        if (false === $fst || 0100000 !== ($fst['mode'] & 0170000)
            || $fst['ino'] !== $st['ino'] || $fst['dev'] !== $st['dev']
        ) {
            fclose($fh);
            return null;
        }
        return [$fh, $fst];
    }
    /**
     * Whether a source's index is current: its header has the chunk
     * parameters and the source's own size and mtime.
     *
     * @param string $folder The image folder.
     * @param string $rel    The file below it.
     * @param array  $fst    The open source's fstat().
     *
     * @return bool
     */
    private function _headerOk(string $folder, string $rel, array $fst): bool
    {
        $header = \FOG\Util\ImageChunker::readIndexHeader($this->_realRoot, $folder, $rel);
        return null !== $header
            && !\FOG\Util\ImageChunker::isStale($header, (int)$fst['size'], (int)$fst['mtime']);
    }
    /**
     * Whether any source has a current index.
     *
     * @param string $path The file being built.
     *
     * @return bool
     */
    private function _anySource(string $path): bool
    {
        foreach ($this->_candidates($path) as list($folder, $rel)) {
            $open = $this->_openSource($folder, $rel);
            if (null === $open) {
                continue;
            }
            fclose($open[0]);
            $this->_tick();
            if ($this->_headerOk($folder, $rel, $open[1])) {
                return true;
            }
        }
        return false;
    }
    /**
     * Takes the master's index from the input into a temporary file.
     *
     * @param string $idxFile The temporary file.
     * @param int    $bytes   How many bytes follow.
     *
     * @return int|null the line count when kept (counted as the bytes pass,
     *                  so the index is read once here); -1 when it cannot
     *                  be written; null when the input ended
     */
    private function _takeIndex(string $idxFile, int $bytes): ?int
    {
        $out = $this->_freshFile($idxFile);
        $lines = 0;
        // A failed write keeps reading, so the frame is drained.
        $complete = $this->_readPieces($bytes, function (string $chunk) use (&$out, &$lines): bool {
            $lines += substr_count($chunk, "\n");
            if (false !== $out && strlen($chunk) !== fwrite($out, $chunk)) {
                fclose($out);
                $out = false;
            }
            return true;
        });
        if (!$complete) {
            if (false !== $out) {
                fclose($out);
            }
            return null;
        }
        if (false === $out) {
            return -1;
        }
        fclose($out);
        return $lines;
    }
    /**
     * Makes room for the need-set of an index, and says whether it has room.
     * Not a pure check: it can raise memory_limit. The line count times
     * NEED_ENTRY_BYTES, against HEADROOM_USABLE of the headroom. When it does
     * not fit under memory_limit (128M on a stock CLI: about 35 GB of image
     * file) but fits in MEM_AVAILABLE_SHARE of the RAM the kernel says is
     * free, the limit is raised for this process. Without that, every image
     * file over about 35 GB would always come whole.
     *
     * @param int $lines The index line count.
     *
     * @return bool
     */
    private function _reserveNeed(int $lines): bool
    {
        $need = $lines * self::NEED_ENTRY_BYTES;
        if ($need <= ($this->headroom)() * self::HEADROOM_USABLE) {
            return true;
        }
        if ($need > ($this->memAvailable)() * self::MEM_AVAILABLE_SHARE) {
            return false;
        }
        $target = memory_get_usage(true) + (int)ceil($need / self::HEADROOM_USABLE);
        $limit = self::_iniBytes((string)ini_get('memory_limit'));
        // Only ever raised: no limit (-1), or one already above the target,
        // stays as it is.
        if ($limit < 0 || $limit >= $target) {
            return true;
        }
        return false !== ini_set('memory_limit', (string)$target);
    }
    /**
     * Checks the master's index and builds the set of hashes the file needs,
     * as 32-byte binary keys. One line is in memory at a time.
     *
     * @param string $idxFile The index.
     * @param array  $want    size, sha256 of the manifest.
     *
     * @return array|null hash => true; null when the index is not valid
     */
    private function _masterNeed(string $idxFile, array $want): ?array
    {
        $fh = @fopen($idxFile, 'rb');
        if (false === $fh) {
            return null;
        }
        try {
            $head = fgets($fh, \FOG\Util\ImageChunker::HEADER_MAX);
            $h = is_string($head) && "\n" === substr($head, -1) ? json_decode($head, true) : null;
            if (!is_array($h)
                || ($h['format'] ?? null) !== \FOG\Util\ImageChunker::FORMAT
                || ($h['params'] ?? null) !== \FOG\Util\ImageChunker::params()
                || ($h['size'] ?? null) !== $want['size']
                || ($h['sha256'] ?? null) !== $want['sha256']
            ) {
                return null;
            }
            $expect = 0;
            $need = [];
            while (false !== ($line = fgets($fh, \FOG\Util\ImageChunker::LINE_MAX))) {
                if (1 !== preg_match(self::INDEX_LINE, $line, $m)) {
                    return null;
                }
                $len = (int)$m[2];
                if ((int)$m[1] !== $expect || $len < 1 || $len > \FOG\Util\ImageChunker::MAX_SIZE) {
                    return null;
                }
                $expect += $len;
                if ($expect > $want['size']) {
                    return null;
                }
                $need[(string)hex2bin($m[3])] = true;
                $this->_tick();
            }
            return $expect === $want['size'] && [] !== $need ? $need : null;
        } finally {
            fclose($fh);
        }
    }
    /**
     * Streams each source index, in order, and records the first source for
     * each needed hash. The value of a hash is then 12 bytes: the source
     * number and the offset. No index is held whole.
     *
     * @param array $need     hash => true (see _masterNeed()); updated.
     * @param array $srcTable The sources that hold a hash; filled.
     * @param string $path    The file being built.
     *
     * @return void
     */
    private function _scan(array &$need, array &$srcTable, string $path): void
    {
        $left = count($need);
        $chunker = new \FOG\Util\ImageChunker($this->_realRoot, function (string $line): void {
        });
        foreach ($this->_candidates($path) as list($folder, $rel)) {
            $open = $this->_openSource($folder, $rel);
            if (null === $open) {
                continue;
            }
            fclose($open[0]);
            if (!$this->_headerOk($folder, $rel, $open[1])) {
                continue;
            }
            $number = null;
            $seen = 0;
            try {
                foreach ($chunker->entries($folder, $rel) as list($offset, $length, $hex)) {
                    if (0 === (++$seen & self::TICK_MASK)) {
                        $this->_tick();
                    }
                    $bin = (string)hex2bin($hex);
                    if (true !== ($need[$bin] ?? null)) {
                        continue;
                    }
                    if (null === $number) {
                        $number = count($srcTable);
                        $srcTable[] = [$folder, $rel];
                    }
                    $need[$bin] = pack('NJ', $number, $offset);
                    if (0 === --$left) {
                        return;
                    }
                }
            } catch (\RuntimeException $e) {
                // A source index that is not valid is skipped; what it gave
                // before the bad line is checked chunk by chunk when read.
                continue;
            }
            $this->_tick();
        }
    }
    /**
     * Reads one chunk of a source and checks its sha256.
     *
     * @param array  $srcTable The sources.
     * @param string $ref      The 12 bytes _scan() stored.
     * @param int    $length   The chunk length of the master's index.
     * @param string $hex      The chunk sha256.
     *
     * @return string|null the bytes; null when they do not match
     */
    private function _readLocal(array $srcTable, string $ref, int $length, string $hex): ?string
    {
        $at = unpack('Nn/Jo', $ref);
        $n = (int)$at['n'];
        if (!array_key_exists($n, $this->_handles)) {
            if (count($this->_handles) >= self::MAX_HANDLES) {
                $this->_closeHandles();
            }
            $open = $this->_openSource($srcTable[$n][0], $srcTable[$n][1]);
            $this->_handles[$n] = null === $open ? false : $open[0];
        }
        $fh = $this->_handles[$n];
        if (false === $fh || 0 !== fseek($fh, (int)$at['o'])) {
            return null;
        }
        $data = '';
        while (strlen($data) < $length) {
            $piece = fread($fh, $length - strlen($data));
            if (false === $piece || '' === $piece) {
                return null;
            }
            $data .= $piece;
        }
        return hash_equals($hex, hash('sha256', $data)) ? $data : null;
    }
    /**
     * Closes every open source file.
     *
     * @return void
     */
    private function _closeHandles(): void
    {
        foreach ($this->_handles as $fh) {
            if (is_resource($fh)) {
                fclose($fh);
            }
        }
        $this->_handles = [];
    }
    /**
     * Asks the daemon for the pending run of missing chunks and writes the
     * bytes it sends.
     *
     * @param string   $path The manifest path.
     * @param resource $fh   The temporary file.
     * @param \HashContext $ctx The whole-file hash.
     * @param array    $s    written, bytes, start, len, n; updated.
     *
     * @return array|null null when the run is written; else a result:
     *                    abandon, eof, frame or error
     */
    private function _flushRun(string $path, $fh, $ctx, array &$s): ?array
    {
        if (0 === $s['len']) {
            return null;
        }
        $this->_send(['fetch' => $path, 'offset' => $s['start'], 'length' => $s['len']]);
        $line = fgets($this->_in);
        if (false === $line) {
            return ['eof' => true];
        }
        $m = json_decode($line, true);
        if (is_array($m) && isset($m['abandon']) && (string)$m['abandon'] === $path) {
            return ['abandon' => true];
        }
        if (!is_array($m) || ($m['range'] ?? null) !== $path
            || ($m['offset'] ?? null) !== $s['start'] || ($m['length'] ?? null) !== $s['len']
        ) {
            return ['frame' => true];
        }
        $error = null;
        $complete = $this->_readPieces($s['len'], function (string $chunk) use ($ctx, $fh, &$error): bool {
            hash_update($ctx, $chunk);
            if (strlen($chunk) !== fwrite($fh, $chunk)) {
                $error = 'The temporary file cannot be written';
                return false;
            }
            $this->_tick();
            return true;
        });
        if (!$complete) {
            return ['eof' => true];
        }
        if (null !== $error) {
            return ['error' => $error];
        }
        $s['written'] += $s['len'];
        $s['bytes'] += $s['len'];
        $s['len'] = 0;
        $s['n'] = 0;
        return null;
    }
    /**
     * Builds one file from the master's index: the chunks a source holds are
     * copied (each checked), the others come from the daemon in runs.
     *
     * @param string $tmp      The temporary folder of the image.
     * @param string $path     The manifest path.
     * @param string $idxFile  The master's index.
     * @param array  $need     hash => true or a source reference.
     * @param array  $srcTable The sources.
     * @param array  $want     size, sha256.
     *
     * @return array wrote => stat and counts; or refused, abandon, mismatch,
     *               eof, frame, error
     */
    private function _build(
        string $tmp,
        string $path,
        string $idxFile,
        array $need,
        array $srcTable,
        array $want
    ): array {
        list($fh, $part, $error) = $this->_openPart($tmp, $path);
        if (false === $fh) {
            return ['error' => (string)$error];
        }
        $ih = @fopen($idxFile, 'rb');
        if (false === $ih) {
            fclose($fh);
            @unlink($part);
            return ['error' => 'The temporary file cannot be read'];
        }
        fgets($ih, \FOG\Util\ImageChunker::HEADER_MAX);
        $ctx = hash_init('sha256');
        $s = ['written' => 0, 'bytes' => 0, 'start' => 0, 'len' => 0, 'n' => 0];
        $local = 0;
        $down = 0;
        $result = null;
        while (null === $result && false !== ($line = fgets($ih, \FOG\Util\ImageChunker::LINE_MAX))) {
            if (1 !== preg_match(self::INDEX_LINE, $line, $m)) {
                // _masterNeed() checked every line; a failure here is a
                // changed file, so the whole file comes instead.
                $result = ['refused' => true];
                break;
            }
            $offset = (int)$m[1];
            $length = (int)$m[2];
            $ref = $need[(string)hex2bin($m[3])] ?? null;
            $data = is_string($ref) ? $this->_readLocal($srcTable, $ref, $length, $m[3]) : null;
            $this->_tick();
            if (null === $data) {
                // Missing, or the local copy did not match: download it.
                if ($s['len'] > 0
                    && ($s['len'] + $length > \FOG\Util\ImageChunker::RANGE_MAX || $s['n'] >= self::RUN_CHUNKS)
                ) {
                    $result = $this->_flushRun($path, $fh, $ctx, $s);
                }
                if (null === $result) {
                    $s['start'] = 0 === $s['len'] ? $offset : $s['start'];
                    $s['len'] += $length;
                    $s['n']++;
                    $down++;
                }
                continue;
            }
            $result = $this->_flushRun($path, $fh, $ctx, $s);
            if (null === $result) {
                if (strlen($data) !== fwrite($fh, $data)) {
                    $result = ['error' => 'The temporary file cannot be written'];
                    continue;
                }
                hash_update($ctx, $data);
                $s['written'] += $length;
                $local++;
            }
        }
        $result = $result ?? $this->_flushRun($path, $fh, $ctx, $s);
        fclose($ih);
        fclose($fh);
        if (null !== $result) {
            @unlink($part);
            return $result;
        }
        if ($s['written'] !== $want['size'] || !hash_equals($want['sha256'], hash_final($ctx))) {
            @unlink($part);
            return ['mismatch' => true];
        }
        $placed = $this->_stage($tmp, $path, $want);
        if (isset($placed['error'])) {
            return $placed;
        }
        return ['wrote' => $placed + ['local' => $local, 'downloaded' => $down, 'bytes' => $s['bytes']]];
    }
    /**
     * Builds one file from chunks (a {"chunked"} frame).
     *
     * @param string $tmp    The temporary folder of the image.
     * @param string $path   The manifest path.
     * @param int    $bytes  The size of the master's index that follows.
     * @param array  $want   size, sha256.
     *
     * @return array See _build(). refused when the index is not valid or its
     *               need-set has no room; nolocal when no local index holds a
     *               chunk of the file.
     */
    private function _chunked(string $tmp, string $path, int $bytes, array $want): array
    {
        $this->_busyStart($path);
        $idxFile = $tmp . '/' . hash('sha256', $path) . '.idx';
        try {
            $lines = $this->_takeIndex($idxFile, $bytes);
            if (null === $lines) {
                return ['eof' => true];
            }
            if ($lines < 0) {
                return ['error' => 'The temporary file cannot be created'];
            }
            // A need-set that cannot fit in memory must not crash the child:
            // the file comes whole instead.
            if (!$this->_reserveNeed($lines)) {
                return ['refused' => true];
            }
            $need = $this->_masterNeed($idxFile, $want);
            if (null === $need) {
                return ['refused' => true];
            }
            $srcTable = [];
            $this->_scan($need, $srcTable, $path);
            // The master's index is fine; nothing local shares a chunk.
            if ([] === $srcTable) {
                return ['nolocal' => true];
            }
            return $this->_build($tmp, $path, $idxFile, $need, $srcTable, $want);
        } finally {
            $this->_closeHandles();
            @unlink($idxFile);
        }
    }
    /**
     * Whether a path is in the folder of another image or in a copy that a
     * capture kept (#3549).
     *
     * @param string $rel A path, relative to the image folder.
     *
     * @return bool
     */
    private function _isForeign(string $rel): bool
    {
        // Without letter case, see _isAboveNested().
        $plain = mb_strtolower($rel, 'UTF-8');
        foreach ($this->_foreign as $pattern) {
            if (1 === preg_match('/^' . $pattern . '$/Di', $plain)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Ends a "vacant" job when the image folder holds a file (#3647).
     *
     * @param string $tmp    The temporary folder of the image, or ''.
     * @param string $folder The real image folder.
     *
     * @return int|null The exit status when the job ends; null to go on
     */
    private function _stopForFiles(string $tmp, string $folder): ?int
    {
        clearstatcache();
        $holds = $this->_holdsFiles($folder, '');
        if (null === $holds) {
            return $this->_fail($tmp, 'The image folder, or a folder in it, cannot be read');
        }
        if ($holds) {
            $this->_send(['occupied' => true]);
            return 0;
        }
        return null;
    }
    /**
     * Whether a folder holds a file that a pull would replace or delete: all
     * but folders and what _deleteExtra() leaves alone. Its dry mode is not
     * enough here: that reads a folder it cannot open as empty.
     *
     * @param string $folder The real image folder.
     * @param string $rel    The folder below it now, '' for the top.
     *
     * @return bool|null null when no file is found and a folder cannot be read
     */
    private function _holdsFiles(string $folder, string $rel): ?bool
    {
        $dir = '' === $rel ? $folder : $folder . '/' . $rel;
        $names = @scandir($dir);
        if (false === $names) {
            return null;
        }
        $found = false;
        foreach ($names as $name) {
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $child = '' === $rel ? $name : $rel . '/' . $name;
            $st = @lstat($folder . '/' . $child);
            if (false === $st) {
                // Gone since the scan, or this account may not look.
                $found = is_executable($dir) ? $found : null;
                continue;
            }
            if ($this->_isForeign($child)) {
                continue;
            }
            $type = $st['mode'] & 0170000;
            if (0120000 === $type && $this->_isAboveNested($child)) {
                continue;
            }
            $holds = 0040000 === $type ? $this->_holdsFiles($folder, $child) : true;
            if (true === $holds) {
                return true;
            }
            $found = null === $holds ? null : $found;
        }
        return $found;
    }
    /**
     * Deletes every file below a folder that the manifest does not name, and
     * every folder that holds no manifest path, once it is empty. A symlink
     * is deleted, never followed.
     *
     * The folder of another image is not entered, and nor is a copy that a
     * capture kept (#3549). A folder that holds one is not empty, so it stays
     * too. A symlink on the way to the folder of another image also stays.
     *
     * @param string $folder   The real image folder.
     * @param string $rel      The folder below it now, '' for the top.
     * @param array  $manifest path => size, sha256.
     * @param bool   $dry      True to delete nothing and only count.
     *
     * @return int The files the manifest does not name.
     */
    private function _deleteExtra(string $folder, string $rel, array $manifest, bool $dry = false): int
    {
        $count = 0;
        $dir = '' === $rel ? $folder : $folder . '/' . $rel;
        foreach ((array)@scandir($dir) as $name) {
            $name = (string)$name;
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $child = '' === $rel ? $name : $rel . '/' . $name;
            $full = $folder . '/' . $child;
            $st = @lstat($full);
            if (false === $st) {
                continue;
            }
            if ($this->_isForeign($child)) {
                continue;
            }
            if (0120000 === ($st['mode'] & 0170000) && $this->_isAboveNested($child)) {
                continue;
            }
            if (0040000 !== ($st['mode'] & 0170000)) {
                if (!isset($manifest[$child])) {
                    $count++;
                    $dry || @unlink($full);
                }
                continue;
            }
            $count += $this->_deleteExtra($folder, $child, $manifest, $dry);
            $holds = false;
            foreach (array_keys($manifest) as $path) {
                if (0 === strpos((string)$path, $child . '/')) {
                    $holds = true;
                    break;
                }
            }
            if (!$holds && !$dry) {
                @rmdir($full);
            }
        }
        return $count;
    }
    /**
     * Removes a file or a folder and all below it. A symlink is deleted,
     * never followed.
     *
     * @param string $path The path.
     *
     * @return void
     */
    private function _remove(string $path): void
    {
        clearstatcache(true, $path);
        $st = @lstat($path);
        if (false === $st) {
            return;
        }
        if (0040000 !== ($st['mode'] & 0170000)) {
            @unlink($path);
            return;
        }
        foreach ((array)@scandir($path) as $name) {
            if ('.' !== $name && '..' !== $name) {
                $this->_remove($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
    /**
     * The name of a temporary folder in a message: "<image id>.<node id>".
     *
     * @param mixed $name The name.
     *
     * @return string|null null when it is no such name
     */
    private static function _stageName($name): ?string
    {
        return is_string($name) && 1 === preg_match('/^[1-9]\d{0,9}\.[1-9]\d{0,9}$/D', $name) ? $name : null;
    }
    /**
     * Removes what is in <ftppath>/.fog-pull and is not kept. On a shared NAS,
     * another machine has its staged files there too (#4248): a folder with the
     * ID of another node is removed only when that node has no record any more,
     * and one with no node ID only when the daemon says that this machine is
     * the one that made it.
     *
     * @param array $sweep root, keep (names), own (the node IDs of this
     *                     machine), known (those of all records, empty when
     *                     they could not be read), rest (whether what has
     *                     no node ID goes too).
     *
     * @return int 0
     */
    private function _sweep(array $sweep): int
    {
        $realRoot = realpath((string)($sweep['root'] ?? ''));
        if (false === $realRoot) {
            $this->_send(['done' => true]);
            return 0;
        }
        $keep = array_map('strval', (array)($sweep['keep'] ?? []));
        $own = array_map('strval', (array)($sweep['own'] ?? []));
        $known = array_map('strval', (array)($sweep['known'] ?? []));
        $rest = true === ($sweep['rest'] ?? null);
        $pullRoot = rtrim($realRoot, '/') . '/' . self::PULL_DIR;
        clearstatcache(true, $pullRoot);
        $st = @lstat($pullRoot);
        if (false !== $st && 0040000 !== ($st['mode'] & 0170000)) {
            $rest && @unlink($pullRoot);
        } elseif (false !== $st) {
            foreach ((array)@scandir($pullRoot) as $name) {
                $name = (string)$name;
                if ('.' === $name || '..' === $name) {
                    continue;
                }
                $nodeID = null === self::_stageName($name) ? null : explode('.', $name)[1];
                $isOurs = null === $nodeID
                    ? $rest
                    : in_array($nodeID, $own, true) || ($known && !in_array($nodeID, $known, true));
                if (!$isOurs) {
                    continue;
                }
                $full = $pullRoot . '/' . $name;
                $est = @lstat($full);
                if (in_array($name, $keep, true) && false !== $est
                    && 0040000 === ($est['mode'] & 0170000)
                ) {
                    continue;
                }
                $this->_remove($full);
            }
        }
        $this->_send(['done' => true]);
        return 0;
    }
    /**
     * The real snapin folder of a snapin message.
     *
     * @param array $job root.
     *
     * @return string|null null when it cannot be used
     */
    private function _snapinRoot(array $job): ?string
    {
        $root = (string)($job['root'] ?? '');
        $real = '' === $root ? false : realpath($root);
        return false === $real || '/' === $real || !is_dir($real) ? null : $real;
    }
    /**
     * Whether a name can be the file of a pick: Snapin::sanitizeSnapinFileName()
     * leaves only these characters.
     *
     * @param string $name The name.
     *
     * @return bool
     */
    private static function _snapinName(string $name): bool
    {
        return 1 === preg_match('/^[\w.-]+$/D', $name) && !in_array($name, ['.', '..', self::SNAPIN_DIR], true);
    }
    /**
     * Whether two stats show one regular file.
     *
     * @param array|false $a A stat.
     * @param array|false $b A stat.
     *
     * @return bool
     */
    private static function _sameFile($a, $b): bool
    {
        return is_array($a) && is_array($b) && 0100000 === ($a['mode'] & 0170000)
            && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
    }
    /**
     * Stages and publishes the file of one snapin pick (#3089).
     *
     * @param array $job root, id, file, size, sha512.
     *
     * @return int The exit status: 3 when the input ended inside the file.
     */
    private function _snapin(array $job): int
    {
        $root = $this->_snapinRoot($job);
        $id = (int)($job['id'] ?? 0);
        $name = (string)($job['file'] ?? '');
        $size = $job['size'] ?? null;
        $sha512 = (string)($job['sha512'] ?? '');
        if (null === $root || $id < 1 || !self::_snapinName($name) || !is_int($size) || $size < 0) {
            return $this->_fail('', 'The snapin folder or the file name cannot be used');
        }
        // An installer run gives every folder below the snapin path another
        // mode. A folder that this account owns is made private again.
        $stage = $root . '/' . self::SNAPIN_DIR;
        clearstatcache(true, $stage);
        $st = @lstat($stage);
        if (false !== $st && 0040000 === ($st['mode'] & 0170000) && (int)$st['uid'] === (int)$this->uid) {
            ($this->chmod)($stage, 0700);
        }
        if (null === $this->_ensureDirs($root, self::SNAPIN_DIR, 0700)) {
            return $this->_fail('', 'The temporary folder cannot be used: it must be a folder owned by the storage account');
        }
        $free = ($this->freeOf)($stage);
        if (false !== $free && (float)$free < (float)$size + self::FREE_RESERVE) {
            $this->_send(['nospace' => ['need' => $size, 'free' => (int)$free]]);
            return 0;
        }
        $part = $stage . '/' . $id . '.part';
        $fh = $this->_freshFile($part);
        if (false === $fh) {
            return $this->_fail('', 'The temporary file cannot be created');
        }
        $this->_send(['ready' => true]);
        $ctx = hash_init('sha512');
        $written = true;
        // A failed write keeps reading, so the frame is drained.
        $complete = $this->_readPieces($size, function (string $chunk) use ($ctx, $fh, &$written): bool {
            hash_update($ctx, $chunk);
            $written = $written && strlen($chunk) === fwrite($fh, $chunk);
            return true;
        });
        if (!$complete) {
            return 3;
        }
        if (!$written || !fflush($fh)) {
            return $this->_fail('', 'The temporary file cannot be written');
        }
        if (!hash_equals($sha512, hash_final($ctx))) {
            return $this->_fail('', 'The file does not match its SHA-512');
        }
        ($this->chmod)($part, self::FILE_MODE);
        $this->_send(['wrote' => true]);
        $line = fgets($this->_in);
        $answer = false === $line ? null : json_decode($line, true);
        if (!is_array($answer) || true !== ($answer['publish'] ?? null)) {
            return 0;
        }
        // link() refuses a name that exists, so no file is replaced.
        $dest = $root . '/' . $name;
        if (!@($this->link)($part, $dest)) {
            clearstatcache(true, $dest);
            if (false !== @lstat($dest)) {
                $this->_send(['taken' => true]);
                return 0;
            }
            return $this->_fail('', 'The file cannot be put in place');
        }
        // The name must be the file whose bytes were checked: the open one.
        clearstatcache();
        $there = @lstat($dest);
        if (!self::_sameFile(fstat($fh), $there)) {
            // The link made it from a changed temporary file: it goes. A
            // symlink counts too. Any other file is an upload that took the
            // name after the link, and it stays.
            $from = @lstat($part);
            if ($there && $from && $there['dev'] === $from['dev'] && $there['ino'] === $from['ino']) {
                @unlink($dest);
                return $this->_fail('', 'Another file was put in place of the checked file, so it was removed');
            }
            return $this->_fail('', 'Another file took the name while the checked file was put in place');
        }
        $this->_send(['published' => true]);
        // The open file stays the proof until the daemon ends the job.
        fgets($this->_in);
        return 0;
    }
    /**
     * Removes the temporary file of a pick, and what was published of it.
     *
     * @param array $job root, id, files.
     *
     * @return int 0
     */
    private function _snapinDrop(array $job): int
    {
        $root = $this->_snapinRoot($job);
        $stage = $root . '/' . self::SNAPIN_DIR;
        if (null === $root || !$this->_isRealDir($stage)) {
            $this->_send(['done' => true]);
            return 0;
        }
        $part = $stage . '/' . (int)($job['id'] ?? 0) . '.part';
        clearstatcache();
        $from = @lstat($part);
        foreach ((array)($job['files'] ?? []) as $name) {
            $full = $root . '/' . $name;
            if (self::_snapinName((string)$name) && self::_sameFile($from, @lstat($full)) && !@unlink($full)) {
                return $this->_fail('', 'The incomplete snapin file cannot be removed');
            }
        }
        if (false !== $from && !@unlink($part)) {
            return $this->_fail('', 'The temporary file cannot be removed');
        }
        // Only an empty folder goes. The installer then never finds one.
        @rmdir($stage);
        $this->_send(['done' => true]);
        return 0;
    }
    /**
     * Lists the temporary files of picks, and what was published of each.
     *
     * @param array $job root.
     *
     * @return int 0
     */
    private function _snapinLeft(array $job): int
    {
        $root = $this->_snapinRoot($job);
        $stage = $root . '/' . self::SNAPIN_DIR;
        $left = [];
        if (null !== $root && $this->_isRealDir($stage)) {
            clearstatcache();
            foreach ((array)@scandir($stage) as $part) {
                if (1 !== preg_match('/^([1-9]\d{0,9})\.part$/D', (string)$part, $m)) {
                    continue;
                }
                $from = @lstat($stage . '/' . $part);
                $files = [];
                // One link is the temporary file alone.
                foreach (is_array($from) && $from['nlink'] > 1 ? (array)@scandir($root) : [] as $name) {
                    if (self::_snapinName((string)$name) && self::_sameFile($from, @lstat($root . '/' . $name))) {
                        $files[] = $name;
                    }
                }
                $left[] = ['id' => (int)$m[1], 'files' => $files];
            }
            if ([] === $left) {
                @rmdir($stage);
            }
        }
        $this->_send(['left' => $left]);
        return 0;
    }
}

// Run only as the script, not when a test requires this file.
if ('cli' === PHP_SAPI
    && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__
) {
    // Root never writes under the ftppath, which the storage account owns.
    if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
        fwrite(STDERR, "Image pull helper refuses to run as root\n");
        exit(1);
    }
    exit((new ImagePullChild(STDIN, STDOUT))->run());
}
