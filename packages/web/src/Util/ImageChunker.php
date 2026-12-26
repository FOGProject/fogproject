<?php
/**
 * The content-defined chunk index of the image files on a storage node.
 *
 * PHP version 7.4+
 *
 * @category ImageChunker
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
declare(strict_types=1);

namespace FOG\Util;

/**
 * The chunk index of a storage node (#2487, phase A1 of #2331).
 *
 * For each image file a node holds, the index records how the file, as
 * stored, cuts into content-defined chunks: the offset, the length and the
 * sha256 of each chunk, plus the size, the mtime and the sha256 of the whole
 * file. The image file stays the only copy of the bytes. There is no chunk
 * store. FOS compresses with zstdmt --rsyncable, so the stored bytes of two
 * captures of one image share most chunks; phase A2 sends only the chunks a
 * node lacks.
 *
 * The on-disk format (FORMAT 1). Changing any of it changes every boundary,
 * so a change needs a new FORMAT:
 * - The gear table: entry i is the first 4 bytes, big endian, of
 *   sha256(SEED . i), for i 0..255.
 * - The cut: per byte, once the chunk with that byte is at least MIN_SIZE
 *   long, h = ((h << 1) + gear[byte]) & 0xffffffff. The chunk ends at that
 *   byte when the low MASK_BITS bits of h are 0 or the chunk is MAX_SIZE
 *   long. h is 0 at the start of each chunk. The last chunk ends at EOF.
 * - The index file: <root>/.chunks/index/<image path>/<file>.idx. Line 1 is
 *   a JSON header (format, params, file, size, mtime, sha256); each next line
 *   is "<offset> <length> <sha256hex>\n". A reader reads it line by line and
 *   decodes the header line only, so a 37 MB index of a 27 GB image never has
 *   to fit in memory.
 *
 * Safety. chunk-index.php runs this class as the storage account, never as
 * root (A19): root never writes inside a tree the FTP account can change.
 * Every path the class writes, renames, reads or deletes is built from
 * validated parts, its parent must resolve inside <root>/.chunks, and no
 * directory from .chunks down may be a symlink.
 *
 * No FOG dependency but _() (gettext): chunk-index.php requires this one
 * file and boots nothing else, so the storage account never reads the FOG
 * config. That is why the path checks of ImageVerify::imageFolder() are
 * copied here rather than called.
 *
 * Needs 64-bit PHP: (h << 1) + gear overflows a 32-bit integer.
 *
 * @category ImageChunker
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageChunker
{
    /**
     * The version of the index format. A reader rebuilds an index of another.
     *
     * @var int
     */
    const FORMAT = 1;
    /**
     * The seed of the gear table.
     *
     * @var string
     */
    const SEED = 'fog-cdc-v1-';
    /**
     * The low bits of h that must be 0 for a cut: 16, a 64 KiB average.
     *
     * @var int
     */
    const MASK_BITS = 16;
    /**
     * The shortest chunk, but the last.
     *
     * @var int
     */
    const MIN_SIZE = 16384;
    /**
     * The longest chunk.
     *
     * @var int
     */
    const MAX_SIZE = 262144;
    /**
     * The read size.
     *
     * @var int
     */
    const BLOCK = 1048576;
    /**
     * The folder of the index, below the node's ftppath.
     *
     * @var string
     */
    const CHUNK_DIR = '.chunks';

    // The installer reads this declaration from the shipped file.
    public const POOL_ALIAS_PREFIX = '.fog-pools-';

    /**
     * Whether a file or directory path crosses the reserved NFS alias space.
     *
     * @param string $path Absolute or relative path.
     * @return bool
     */
    public static function isPoolAliasPath(string $path): bool
    {
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if (0 === strpos($part, self::POOL_ALIAS_PREFIX)) {
                return true;
            }
        }
        return false;
    }
    /**
     * The folder of the index files, below CHUNK_DIR.
     *
     * @var string
     */
    const INDEX_DIR = 'index';
    /**
     * A .tmp file older than this many seconds is a leftover of a crash.
     * A live one is written all the time, so its mtime stays young.
     *
     * @var int
     */
    const TMP_MAX_AGE = 3600;
    /**
     * The most bytes a reader reads for the header line.
     *
     * @var int
     */
    const HEADER_MAX = 65536;
    /**
     * The bytes of chunk lines held before one write to the index file. Not
     * related to HEADER_MAX.
     *
     * @var int
     */
    const WRITE_BUFFER = 65536;
    /**
     * The most bytes of one chunk line, its "\n" included.
     *
     * @var int
     */
    const LINE_MAX = 128;
    /**
     * The most bytes of a master's chunk index a pull takes. A larger index
     * means the file downloads whole. The daemon and the child both read it.
     *
     * @var int
     */
    const INDEX_MAX = 268435456;
    /**
     * The most bytes of one Range request of a pull, which merges adjacent
     * missing chunks. The daemon and the child both read it.
     *
     * @var int
     */
    const RANGE_MAX = 16777216;
    /**
     * The sha256 of the header until the read pass ends: an index that still
     * holds it was not finished, and is stale.
     *
     * @var string
     */
    const ZERO_SHA = '0000000000000000000000000000000000000000000000000000000000000000';
    /**
     * The gear table, built once.
     *
     * @var int[]|null
     */
    private static $_gear = null;
    /**
     * The node's ftppath, as given.
     *
     * @var string
     */
    private $_root;
    /**
     * Writes one log line.
     *
     * @var callable|null
     */
    private $_logger;
    /**
     * How many refusals and errors were logged.
     *
     * @var int
     */
    private $_errors = 0;
    /**
     * The id of the parent process the child started under; 0 when the
     * object does not stop with its parent (see stopWithParent()).
     *
     * @var int
     */
    private $_parentPid = 0;
    /**
     * Makes a long run stop when its parent is gone. chunk-index.php runs as
     * a child of the service worker. When the worker dies, the supervisor
     * forks a new one with an empty child slot, and a child still running
     * from the old worker would break the one-child rule. Every loop of a
     * child checks parentGone() and stops at a safe point.
     *
     * @param int $pid The parent's id at the start; 0 turns the check off.
     *
     * @return void
     */
    public function stopWithParent(int $pid): void
    {
        $this->_parentPid = $pid;
    }
    /**
     * Whether the parent process is not the one the child started under.
     * The child's own parent changes only when the parent exits.
     *
     * @param int $startPid The parent's id at the start; 0 never gone.
     *
     * @return bool
     */
    public static function parentChanged(int $startPid): bool
    {
        return $startPid > 0 && function_exists('posix_getppid')
            && (int)posix_getppid() !== $startPid;
    }
    /**
     * Whether this object was told to stop with its parent and it is gone.
     *
     * @return bool
     */
    public function parentGone(): bool
    {
        return self::parentChanged($this->_parentPid);
    }
    /**
     * Sets the root.
     *
     * @param string        $root   The node's ftppath.
     * @param callable|null $logger fn(string $line): void; null writes each
     *                              line to stderr, which FOGImageVerify reads
     *                              from chunk-index.php.
     */
    public function __construct(string $root, ?callable $logger = null)
    {
        $this->_root = $root;
        $this->_logger = $logger;
    }
    /**
     * Whether this PHP can chunk: 64-bit integers are needed.
     *
     * @return bool
     */
    public static function isSupported(): bool
    {
        return 8 === PHP_INT_SIZE;
    }
    /**
     * Whether an effective uid is root. chunk-index.php refuses to write as
     * root (A19); the uid is a parameter so a test can pass a stub.
     *
     * @param int $euid The effective uid.
     *
     * @return bool
     */
    public static function isRoot(int $euid): bool
    {
        return 0 === $euid;
    }
    /**
     * The chunker parameters, as the index header records them.
     *
     * @return array
     */
    public static function params(): array
    {
        return [
            'seed' => self::SEED,
            'mask_bits' => self::MASK_BITS,
            'min' => self::MIN_SIZE,
            'max' => self::MAX_SIZE
        ];
    }
    /**
     * How many refusals and errors this instance logged.
     *
     * @return int
     */
    public function errorCount(): int
    {
        return $this->_errors;
    }
    /**
     * The gear table, from sha256 alone: the daemon's PRNG is not touched.
     *
     * @return int[]
     */
    private static function _gear(): array
    {
        if (null === self::$_gear) {
            $gear = [];
            for ($i = 0; $i < 256; $i++) {
                $gear[$i] = unpack(
                    'N',
                    substr(hash('sha256', self::SEED . $i, true), 0, 4)
                )[1];
            }
            self::$_gear = $gear;
        }
        return self::$_gear;
    }
    /**
     * Opens a file to chunk. Protected so a test can count the opens.
     *
     * @param string $path The file.
     *
     * @return resource|false
     */
    protected function openFile(string $path)
    {
        // "n" opens without blocking: a FIFO put in place of the file after
        // the stat cannot stop the read. self::_isRegular() then refuses it.
        return @fopen($path, 'rbn');
    }
    /**
     * True when an open handle is a regular file: not a FIFO, a device or a
     * socket, whatever the path showed before the open.
     *
     * @param resource $fh The handle.
     *
     * @return bool
     */
    private static function _isRegular($fh): bool
    {
        $stat = fstat($fh);
        return false !== $stat && 0100000 === ($stat['mode'] & 0170000);
    }
    /**
     * Runs between the read pass and the second stat. A test changes the
     * file here; it does nothing in use.
     *
     * @param string $path The image file.
     *
     * @return void
     */
    protected function afterChunking(string $path): void
    {
    }
    /**
     * The chunks of a file, in file order.
     *
     * Reads BLOCK bytes at a time. The generator returns the sha256 of the
     * whole file (getReturn()), so one read gives both.
     *
     * @param string $path The file.
     *
     * @return \Generator yields [offset, length, sha256hex]
     *
     * @throws \RuntimeException when the file cannot be opened or read
     */
    public function chunks(string $path): \Generator
    {
        $fh = $this->openFile($path);
        if (is_resource($fh) && !self::_isRegular($fh)) {
            fclose($fh);
            $fh = false;
        }
        if (!is_resource($fh)) {
            throw self::_pathError(_('Chunk index cannot read the file'), $path);
        }
        $gear = self::_gear();
        $mask = (1 << self::MASK_BITS) - 1;
        $whole = hash_init('sha256');
        $ctx = hash_init('sha256');
        // The file offset of the chunk, its length so far, and h.
        $offset = 0;
        $len = 0;
        $h = 0;
        try {
            for (;;) {
                // A block is 1 MiB: the check costs nothing, and the caller
                // (indexFile(), ingest) cleans up what it wrote.
                if ($this->parentGone()) {
                    throw new \RuntimeException(_('Chunk index stopped: the service is gone'));
                }
                $block = fread($fh, self::BLOCK);
                if (false === $block) {
                    throw self::_pathError(_('Chunk index cannot read the file'), $path);
                }
                $n = strlen($block);
                if (0 === $n) {
                    if (feof($fh)) {
                        break;
                    }
                    throw self::_pathError(_('Chunk index cannot read the file'), $path);
                }
                hash_update($whole, $block);
                // $p: the next byte of the block. $seg: where the part of
                // the chunk that is not in $ctx yet starts in the block.
                $p = 0;
                $seg = 0;
                while ($p < $n) {
                    // Below MIN_SIZE no byte is hashed: skip to the byte
                    // that makes the chunk MIN_SIZE long.
                    if ($len < self::MIN_SIZE - 1) {
                        $skip = min(self::MIN_SIZE - 1 - $len, $n - $p);
                        $p += $skip;
                        $len += $skip;
                        continue;
                    }
                    // Hash until a cut, MAX_SIZE, or the end of the block.
                    // \ord(): a namespaced ord() is looked up at run time
                    // on every byte, and this loop is the whole cost.
                    $stop = min($n, $p + (self::MAX_SIZE - $len));
                    $start = $p;
                    $cut = false;
                    while ($p < $stop) {
                        $h = (($h << 1) + $gear[\ord($block[$p])]) & 0xffffffff;
                        $p++;
                        if (0 === ($h & $mask)) {
                            $cut = true;
                            break;
                        }
                    }
                    $len += $p - $start;
                    if ($cut || self::MAX_SIZE === $len) {
                        hash_update($ctx, substr($block, $seg, $p - $seg));
                        yield [$offset, $len, hash_final($ctx)];
                        $offset += $len;
                        $len = 0;
                        $h = 0;
                        $seg = $p;
                        $ctx = hash_init('sha256');
                    }
                }
                if ($seg < $n) {
                    hash_update($ctx, substr($block, $seg));
                }
            }
            if ($len > 0) {
                yield [$offset, $len, hash_final($ctx)];
            }
        } finally {
            fclose($fh);
        }
        return hash_final($whole);
    }
    /**
     * Indexes one image file, or returns its index when it is current.
     *
     * A current index (size, mtime, format and params match, a real sha256)
     * is returned from its header line alone: the image file is not opened.
     * Otherwise the file is chunked into <index>.<pid>.tmp, which is renamed
     * into place. The size and the mtime are taken before the read and
     * again after it: when either changed, the file is still being written
     * (a capture, a replication), so no index is written and the next pass
     * tries again. That is not an error.
     *
     * @param string        $imagePath The image path, relative to the root.
     * @param string        $file      The file, relative to the image folder.
     * @param callable|null $isCurrent The worker's final placement check.
     *
     * @return array|null The header; null on a refusal, an error, or a file
     *                    that changed during the read
     */
    public function indexFile(string $imagePath, string $file, ?callable $isCurrent = null): ?array
    {
        $rel = self::_relPath($imagePath, $file);
        $realRoot = $this->_realRoot();
        if (null === $rel || null === $realRoot) {
            $this->_refuse($imagePath . '/' . $file);
            return null;
        }
        $src = $realRoot . '/' . $rel['path'];
        $before = $this->_imageStat($src);
        if (null === $before) {
            return null;
        }
        $dir = $this->_indexDir($rel['dirs'], true);
        if (null === $dir) {
            return null;
        }
        $idx = $dir . '/' . $rel['name'] . '.idx';
        if (is_link($idx)) {
            $this->_refuse($idx);
            return null;
        }
        $header = $this->_readHeader($idx);
        if (null !== $header
            && !self::isStale($header, $before['size'], $before['mtime'])
        ) {
            return $header;
        }
        $tmp = $idx . '.' . getmypid() . '.tmp';
        if (!$this->_parentOk($tmp)) {
            $this->_refuse($tmp);
            return null;
        }
        // A leftover of an earlier run with the same pid; 'x' below
        // refuses an existing name, so a planted link is never followed.
        if (is_link($tmp) || is_file($tmp)) {
            @unlink($tmp);
        }
        $out = @fopen($tmp, 'xb');
        if (!is_resource($out)) {
            $this->_fail(_('Chunk index cannot write the file'), $tmp);
            return null;
        }
        $header = [
            'format' => self::FORMAT,
            'params' => self::params(),
            'file' => $rel['file'],
            'size' => $before['size'],
            'mtime' => $before['mtime'],
            'sha256' => self::ZERO_SHA
        ];
        $line = json_encode(
            $header,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ) . "\n";
        // The sha256 is the last field. Its 64 zeros are overwritten in
        // place once the read ends, so the header keeps its length.
        $shaAt = strrpos($line, '"sha256":"' . self::ZERO_SHA . '"');
        $done = false;
        try {
            if (false === $shaAt || !self::_write($out, $line)) {
                throw self::_pathError(_('Chunk index cannot write the file'), $tmp);
            }
            $shaAt += strlen('"sha256":"');
            $chunks = $this->chunks($src);
            $buffer = '';
            $total = 0;
            foreach ($chunks as $chunk) {
                $buffer .= $chunk[0] . ' ' . $chunk[1] . ' ' . $chunk[2] . "\n";
                $total += $chunk[1];
                if (strlen($buffer) >= self::WRITE_BUFFER) {
                    if (!self::_write($out, $buffer)) {
                        throw self::_pathError(_('Chunk index cannot write the file'), $tmp);
                    }
                    $buffer = '';
                }
            }
            if (!self::_write($out, $buffer)) {
                throw self::_pathError(_('Chunk index cannot write the file'), $tmp);
            }
            $sha = (string)$chunks->getReturn();
            $this->afterChunking($src);
            $after = $this->_imageStat($src);
            if (null === $after || $after !== $before || $total !== $before['size']) {
                $this->_log(
                    self::_line(
                        _('Chunk index skipped a file that changed during the read; the next pass tries again'),
                        $src
                    )
                );
                return null;
            }
            if (0 !== fseek($out, $shaAt)
                || !self::_write($out, $sha)
                || !fflush($out)
            ) {
                throw self::_pathError(_('Chunk index cannot write the file'), $tmp);
            }
            fclose($out);
            $out = null;
            if ($this->parentGone() || (null !== $isCurrent && !$isCurrent())) {
                return null;
            }
            // The parent can take time to answer. Check the source and its
            // index directory again before publishing the temporary file.
            clearstatcache(true);
            if ($this->_realRoot() !== $realRoot || $this->_imageStat($src) !== $before) {
                return null;
            }
            if (null === $this->_indexDir($rel['dirs'], false)
                || !$this->_parentOk($idx)
            ) {
                $this->_refuse($idx);
                return null;
            }
            if (!@rename($tmp, $idx)) {
                throw self::_pathError(_('Chunk index cannot write the file'), $idx);
            }
            $done = true;
        } catch (\RuntimeException $e) {
            $this->_fail($e->getMessage(), '');
            return null;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (!$done && !is_link($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }
        $header['sha256'] = $sha;
        return $header;
    }
    /**
     * Whether an image file needs an index: it can be indexed, and its index
     * is missing or stale. Reads the header line only and writes nothing,
     * so the root daemon can choose the next image with it.
     *
     * @param string $imagePath The image path, relative to the root.
     * @param string $file      The file, relative to the image folder.
     *
     * @return bool false for a file that cannot be indexed
     */
    public function needsIndex(string $imagePath, string $file): bool
    {
        $rel = self::_relPath($imagePath, $file);
        $realRoot = $this->_realRoot();
        if (null === $rel || null === $realRoot) {
            return false;
        }
        $stat = $this->_imageStat($realRoot . '/' . $rel['path'], false);
        if (null === $stat) {
            return false;
        }
        $dir = $this->_indexDir($rel['dirs'], false);
        if (null === $dir) {
            return true;
        }
        $header = $this->_readHeader($dir . '/' . $rel['name'] . '.idx');
        return null === $header
            || self::isStale($header, $stat['size'], $stat['mtime']);
    }

    /**
     * Inspect one known manifest file using the native header check.
     * An inaccessible or refused path has an unknown state.
     *
     * @param string $imagePath The image path, relative to the storage root.
     * @param string $file      The file, relative to the image folder.
     *
     * @return string One of indexed, outdated, missing or unknown.
     */
    public function indexStatus(string $imagePath, string $file): string
    {
        $rel = self::_relPath($imagePath, $file);
        $root = $this->_realRoot();
        if (null === $rel || null === $root) {
            return 'unknown';
        }
        $stat = $this->_imageStat($root . '/' . $rel['path'], false);
        if (null === $stat) {
            return 'unknown';
        }
        $missing = false;
        $dir = $this->_indexDir($rel['dirs'], false, $missing);
        if (null === $dir) {
            return $missing ? 'missing' : 'unknown';
        }
        $path = $dir . '/' . $rel['name'] . '.idx';
        clearstatcache();
        if (!file_exists($path) && !is_link($path)) {
            return is_readable($dir) && is_executable($dir) ? 'missing' : 'unknown';
        }
        $fh = $this->_openIndex($path);
        if (null === $fh) {
            return 'unknown';
        }
        $line = fgets($fh, self::HEADER_MAX);
        fclose($fh);
        $header = self::_decodeHeader($line);
        return null === $header || self::isStale($header, $stat['size'], $stat['mtime'])
            ? 'outdated'
            : 'indexed';
    }
    /**
     * The absolute path of the index file of an image file, by the rule
     * indexFile() writes it with: <real root>/.chunks/index/<image path>/<file>.idx.
     * The folders from .chunks down are checked, and none may be a link.
     * Nothing is logged (see _silent()). The file itself need not exist.
     *
     * @param string $root      The storage root (ftppath, or ContentSender::root()).
     * @param string $imagePath The image path, relative to the root.
     * @param string $file      The file, relative to the image folder.
     *
     * @return string|null null when a refusal applies: a path that is not
     *                     valid, a missing or linked folder, or a linked file
     */
    public static function indexPath(string $root, string $imagePath, string $file): ?string
    {
        $chunker = self::_silent($root);
        $rel = self::_relPath($imagePath, $file);
        if (null === $rel) {
            return null;
        }
        $dir = $chunker->_indexDir($rel['dirs'], false);
        if (null === $dir) {
            return null;
        }
        $idx = $dir . '/' . $rel['name'] . '.idx';
        clearstatcache();
        if (is_link($idx) || !$chunker->_parentOk($idx)) {
            return null;
        }
        return $idx;
    }
    /**
     * The header of the index file of an image file, from its first line.
     * The index is opened without blocking and must be a regular file, as
     * the writer's own reads do.
     *
     * @param string $root      The storage root (ftppath, or ContentSender::root()).
     * @param string $imagePath The image path, relative to the root.
     * @param string $file      The file, relative to the image folder.
     *
     * @return array|null null when there is no index, or it cannot be read
     *                    safely (a link, a FIFO, a linked folder)
     */
    public static function readIndexHeader(string $root, string $imagePath, string $file): ?array
    {
        $idx = self::indexPath($root, $imagePath, $file);
        if (null === $idx) {
            return null;
        }
        return self::readHeaderAt($root, $idx);
    }
    /**
     * The header of an index file whose path indexPath() already resolved,
     * so a caller that reads and then sends the file walks the link chain
     * once. Opened as readIndexHeader() opens it.
     *
     * @param string $root The storage root.
     * @param string $idx  The path indexPath() returned.
     *
     * @return array|null null when it cannot be read safely
     */
    public static function readHeaderAt(string $root, string $idx): ?array
    {
        return self::_silent($root)->_readHeader($idx);
    }
    /**
     * A chunker that logs nothing: the web endpoint answers 404 and says
     * nothing more.
     *
     * @param string $root The storage root.
     *
     * @return self
     */
    private static function _silent(string $root): self
    {
        return new self($root, function (string $line): void {
        });
    }
    /**
     * The chunk lines of an index, streamed: one line in memory at a time.
     *
     * @param string $imagePath The image path, relative to the root.
     * @param string $file      The file, relative to the image folder.
     *
     * @return \Generator yields [offset, length, sha256hex]; nothing when
     *                    the index is missing, refused or has no header
     *
     * @throws \RuntimeException on a malformed chunk line
     */
    public function entries(string $imagePath, string $file): \Generator
    {
        $rel = self::_relPath($imagePath, $file);
        if (null === $rel) {
            $this->_refuse($imagePath . '/' . $file);
            return;
        }
        $dir = $this->_indexDir($rel['dirs'], false);
        if (null === $dir) {
            return;
        }
        $idx = $dir . '/' . $rel['name'] . '.idx';
        $fh = $this->_openIndex($idx);
        if (null === $fh) {
            return;
        }
        try {
            if (null === self::_decodeHeader(fgets($fh, self::HEADER_MAX))) {
                return;
            }
            while (false !== ($line = fgets($fh, self::LINE_MAX))) {
                $f = explode(' ', rtrim($line, "\n"));
                if ("\n" !== substr($line, -1)
                    || 3 !== count($f)
                    || !ctype_digit($f[0])
                    || !ctype_digit($f[1])
                    || 1 !== preg_match('/^[0-9a-f]{64}$/D', $f[2])
                ) {
                    throw self::_pathError(_('Chunk index line is not valid'), $idx);
                }
                yield [(int)$f[0], (int)$f[1], $f[2]];
            }
        } finally {
            fclose($fh);
        }
    }
    /**
     * Whether an index header is stale for a file of this size and mtime:
     * another format or params, another size or mtime, or the sha256 still
     * the zeros of an unfinished write.
     *
     * @param array $header The header.
     * @param int   $size   The image file's size.
     * @param int   $mtime  The image file's mtime.
     *
     * @return bool
     */
    public static function isStale(array $header, int $size, int $mtime): bool
    {
        return ($header['format'] ?? null) !== self::FORMAT
            || ($header['params'] ?? null) !== self::params()
            || ($header['size'] ?? null) !== $size
            || ($header['mtime'] ?? null) !== $mtime
            || !is_string($header['sha256'] ?? null)
            || 1 !== preg_match('/^[0-9a-f]{64}$/D', $header['sha256'])
            || self::ZERO_SHA === $header['sha256'];
    }
    /**
     * Deletes the index of an image file that is gone, and a .tmp older
     * than TMP_MAX_AGE. Nothing else: no other name, no folder, and no link,
     * which is never followed either.
     *
     * @return int How many files were deleted
     */
    public function sweep(): int
    {
        $realRoot = $this->_realRoot();
        if (null === $realRoot) {
            $this->_refuse($this->_root);
            return 0;
        }
        $dir = $this->_indexDir([], false);
        if (null === $dir) {
            return 0;
        }
        return $this->_sweepDir($realRoot, $dir, '');
    }
    /**
     * Sweeps one index folder and the folders below it.
     *
     * @param string $realRoot The real root.
     * @param string $dir      The folder.
     * @param string $rel      The folder below .chunks/index; '' for it.
     *
     * @return int How many files were deleted
     */
    private function _sweepDir(string $realRoot, string $dir, string $rel): int
    {
        $dh = @opendir($dir);
        if (false === $dh) {
            $this->_fail(_('Chunk index cannot read the folder'), $dir);
            return 0;
        }
        $names = [];
        while (false !== ($name = readdir($dh))) {
            if ('.' !== $name && '..' !== $name && !self::isPoolAliasPath($name)) {
                $names[] = $name;
            }
        }
        closedir($dh);
        sort($names, SORT_STRING);
        $deleted = 0;
        foreach ($names as $name) {
            // The service is gone: stop. What is left goes with the next sweep.
            if ($this->parentGone()) {
                $this->_fail(_('Chunk index stopped: the service is gone'), $dir);
                return $deleted;
            }
            $path = $dir . '/' . $name;
            $sub = '' === $rel ? $name : $rel . '/' . $name;
            clearstatcache();
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                if (realpath($path) === $path && $this->_parentOk($path)) {
                    $deleted += $this->_sweepDir($realRoot, $path, $sub);
                }
                continue;
            }
            if (!is_file($path)) {
                continue;
            }
            if ('.tmp' === substr($name, -4)) {
                $mtime = @filemtime($path);
                if (false !== $mtime && $mtime < time() - self::TMP_MAX_AGE) {
                    $deleted += $this->_delete($path);
                }
                continue;
            }
            if ('.idx' !== substr($name, -4)) {
                continue;
            }
            $image = $realRoot . '/' . substr($sub, 0, -4);
            if (is_link($image) || !is_file($image)) {
                $deleted += $this->_delete($path);
            }
        }
        return $deleted;
    }
    /**
     * Deletes one file of the index.
     *
     * @param string $path The file.
     *
     * @return int 1 when deleted, else 0
     */
    private function _delete(string $path): int
    {
        clearstatcache();
        if (is_link($path) || !$this->_parentOk($path)) {
            $this->_refuse($path);
            return 0;
        }
        if (!@unlink($path)) {
            $this->_fail(_('Chunk index cannot delete the file'), $path);
            return 0;
        }
        return 1;
    }
    /**
     * The parts of an image file's path, or null when they are not valid:
     * the checks of ImageVerify::imageFolder() (an empty path, a ".." part),
     * for the image path and the file alike, plus a first folder .chunks,
     * which is the index itself. Empty and "." parts are dropped.
     *
     * @param string $imagePath The image path.
     * @param string $file      The file, relative to the image folder.
     *
     * @return array|null ['path', 'dirs', 'name', 'file']: the path below the
     *                    root, its folders, its file name, and the file below
     *                    the image folder
     */
    private static function _relPath(string $imagePath, string $file): ?array
    {
        $parts = [];
        foreach ([$imagePath, $file] as $i => $text) {
            $text = trim($text, '/');
            if ('' === $text || false !== strpos($text, "\0")) {
                return null;
            }
            $kept = [];
            foreach (explode('/', $text) as $part) {
                if ('..' === $part || self::isPoolAliasPath($part)) {
                    return null;
                }
                if ('' !== $part && '.' !== $part) {
                    $kept[] = $part;
                }
            }
            if (count($kept) < 1) {
                return null;
            }
            $parts[$i] = $kept;
        }
        if (self::CHUNK_DIR === $parts[0][0]) {
            return null;
        }
        $all = array_merge($parts[0], $parts[1]);
        $name = (string)array_pop($all);
        return [
            'path' => implode('/', array_merge($all, [$name])),
            'dirs' => $all,
            'name' => $name,
            'file' => implode('/', $parts[1])
        ];
    }
    /**
     * The real path of the root.
     *
     * @return string|null
     */
    private function _realRoot(): ?string
    {
        $real = realpath($this->_root);
        return false === $real || !is_dir($real) || self::isPoolAliasPath($real) ? null : $real;
    }
    /**
     * The size and mtime of an image file, after clearstatcache(). The file
     * must be a regular file at exactly this path: no link, and no folder
     * on the way that is a link.
     *
     * @param string $path The image file, built from the real root.
     * @param bool   $log  False to say nothing (the daemon's choice).
     *
     * @return array|null ['size' => int, 'mtime' => int]
     */
    private function _imageStat(string $path, bool $log = true): ?array
    {
        clearstatcache();
        if (!file_exists($path) && !is_link($path)) {
            if ($log) {
                $this->_log(self::_line(_('Chunk index found no file'), $path));
            }
            return null;
        }
        if (is_link($path) || !is_file($path) || realpath($path) !== $path) {
            if ($log) {
                $this->_refuse($path);
            }
            return null;
        }
        $st = @stat($path);
        if (false === $st) {
            if ($log) {
                $this->_fail(_('Chunk index cannot read the file'), $path);
            }
            return null;
        }
        return ['size' => (int)$st['size'], 'mtime' => (int)$st['mtime']];
    }
    /**
     * The index folder <real root>/.chunks/index/<dirs>, checked part by part
     * from the root: no part a link, each a folder, and each parent inside
     * .chunks (the root, for .chunks itself).
     *
     * @param string[]  $dirs    The folders below .chunks/index.
     * @param bool      $create  True to create a missing folder.
     * @param bool|null $missing Whether a checked directory is absent.
     *
     * @return string|null The folder; null when it is missing (no log) or
     *                     refused (logged)
     */
    private function _indexDir(array $dirs, bool $create, ?bool &$missing = null): ?string
    {
        $realRoot = $this->_realRoot();
        if (null === $realRoot) {
            $this->_refuse($this->_root);
            return null;
        }
        $path = $realRoot;
        foreach (array_merge([self::CHUNK_DIR, self::INDEX_DIR], $dirs) as $part) {
            $path .= '/' . $part;
            clearstatcache();
            if (is_link($path) || !$this->_parentOk($path)) {
                $this->_refuse($path);
                return null;
            }
            if (!file_exists($path)) {
                if (!$create) {
                    if (null !== $missing) {
                        $missing = is_readable(dirname($path)) && is_executable(dirname($path));
                    }
                    return null;
                }
                if (!@mkdir($path, 0755) && !is_dir($path)) {
                    $this->_fail(_('Chunk index cannot create the folder'), $path);
                    return null;
                }
                clearstatcache();
            }
            if (is_link($path) || !is_dir($path) || realpath($path) !== $path) {
                $this->_refuse($path);
                return null;
            }
        }
        return $path;
    }
    /**
     * Whether the real parent of a path is inside <real root>/.chunks; for
     * .chunks itself, whether it is the real root.
     *
     * @param string $path The path, built from the real root.
     *
     * @return bool
     */
    private function _parentOk(string $path): bool
    {
        $realRoot = $this->_realRoot();
        $parent = realpath(dirname($path));
        if (null === $realRoot || false === $parent) {
            return false;
        }
        $chunks = $realRoot . '/' . self::CHUNK_DIR;
        if ($chunks === $path) {
            return $realRoot === $parent;
        }
        return 0 === strpos($parent . '/', $chunks . '/');
    }
    /**
     * Opens an index file to read: a regular file, no link, its parent
     * inside .chunks.
     *
     * @param string $idx The index file.
     *
     * @return resource|null
     */
    private function _openIndex(string $idx)
    {
        clearstatcache();
        if (is_link($idx)) {
            $this->_refuse($idx);
            return null;
        }
        if (!is_file($idx)) {
            return null;
        }
        if (!$this->_parentOk($idx)) {
            $this->_refuse($idx);
            return null;
        }
        // The daemon reads the index as root, and the storage account owns
        // the folder: a FIFO put in place after is_file() must not hang the
        // daemon. "n" opens without blocking; a handle that is not a regular
        // file is refused.
        $fh = @fopen($idx, 'rbn');
        if (!is_resource($fh)) {
            return null;
        }
        if (!self::_isRegular($fh)) {
            fclose($fh);
            $this->_refuse($idx);
            return null;
        }
        return $fh;
    }
    /**
     * The header of an index file, from its first line only.
     *
     * @param string $idx The index file.
     *
     * @return array|null
     */
    private function _readHeader(string $idx): ?array
    {
        $fh = $this->_openIndex($idx);
        if (null === $fh) {
            return null;
        }
        $line = fgets($fh, self::HEADER_MAX);
        fclose($fh);
        return self::_decodeHeader($line);
    }
    /**
     * Decodes a header line: the one JSON decode of an index.
     *
     * @param string|false $line The first line, from a bounded fgets().
     *
     * @return array|null
     */
    private static function _decodeHeader($line): ?array
    {
        if (!is_string($line) || "\n" !== substr($line, -1)) {
            return null;
        }
        $header = json_decode($line, true);
        return is_array($header) ? $header : null;
    }
    /**
     * Writes all of a string.
     *
     * @param resource $fh   The stream.
     * @param string   $text The text.
     *
     * @return bool
     */
    private static function _write($fh, string $text): bool
    {
        $length = strlen($text);
        for ($done = 0; $done < $length;) {
            $n = fwrite($fh, substr($text, $done));
            if (false === $n || 0 === $n) {
                return false;
            }
            $done += $n;
        }
        return true;
    }
    /**
     * Logs a refused path: an error.
     *
     * @param string $path The path.
     *
     * @return void
     */
    private function _refuse(string $path): void
    {
        $this->_fail(_('Chunk index path refused'), $path);
    }
    /**
     * Logs an error, which makes chunk-index.php exit non-zero.
     *
     * @param string $message The message.
     * @param string $path    The path; '' for none.
     *
     * @return void
     */
    private function _fail(string $message, string $path): void
    {
        $this->_errors++;
        $this->_log(self::_line($message, $path));
    }
    /**
     * The one format of a log line about a path: "<message>: <path>".
     *
     * @param string $message The message.
     * @param string $path    The path; '' for none.
     *
     * @return string
     */
    private static function _line(string $message, string $path): string
    {
        return '' === $path ? $message : sprintf('%s: %s', $message, $path);
    }
    /**
     * An error about a path, to throw (a read, a write, or a line that is
     * not valid): its message is the log line, so the catch logs it as it
     * is.
     *
     * @param string $message The message.
     * @param string $path    The path.
     *
     * @return \RuntimeException
     */
    private static function _pathError(string $message, string $path): \RuntimeException
    {
        return new \RuntimeException(self::_line($message, $path));
    }
    /**
     * Writes one log line, with no control character in it.
     *
     * @param string $line The line.
     *
     * @return void
     */
    private function _log(string $line): void
    {
        $line = (string)preg_replace('/[\x00-\x1f\x7f]/', '?', $line);
        if (null !== $this->_logger) {
            ($this->_logger)($line);
            return;
        }
        fwrite(STDERR, $line . "\n");
    }
}
