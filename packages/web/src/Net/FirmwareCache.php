<?php
/**
 * The LVFS firmware cache of the FOG server.
 *
 * PHP version 7.4+
 *
 * @category FirmwareCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Agent\SoftwareCache;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Items\Host;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\TaskHandling\MaintenanceInventory;
use FOG\Util\FirmwareApproval;

/**
 * The files of a Firmware Update or a Secure Boot dbx Update task, fetched
 * from the LVFS (#2465, #2489).
 *
 * FOS downloads the fwupd metadata and the firmware CABs from
 * service/firmware-cache.php, so the client needs no internet access. The
 * endpoint asks resolve() which file to send. Every rule is here, so a test
 * drives the real code with a stub fetcher and a temp directory.
 *
 * WHO MAY ASK. The endpoint has no credential: FOS cannot present one.
 * resolve() answers only for a MAC whose host has a Firmware Update task or
 * a Secure Boot dbx Update task in progress (#2489). Any other caller gets
 * null, and nothing is fetched.
 *
 * WHAT IS TRUSTED. FOS checks the LVFS PKCS#7 signature on the metadata,
 * then the SHA-256 of each CAB from that metadata. This server checks
 * nothing about the trust. Its SHA-256 check guards the cache: a CAB is
 * stored only when it matches the hash the request names, so a bad download
 * never reaches a later request.
 *
 * THE FILES, all in one directory:
 *   firmware.xml.zst, firmware.xml.zst.jcat  the metadata pair
 *   metadata.lock                            serializes a refresh
 *   metadata.attempt                         the time of a refresh that
 *                                            has not succeeded
 *   <name>.cab, <name>.cab.lock              a CAB, and the lock of its fetch
 *   .cab-<digest>.attempt                    a failed fetch time, keyed by
 *                                            CAB name and expected SHA-256
 *   .<name>.<random>.part                    a download in progress
 * A part name starts with a dot and no served name can, so a download in
 * progress is never sent. A part that a killed request left behind is
 * deleted by the next fetch of the same name.
 *
 * A file that is not fetched or stored after the gate is logged with
 * FOGBase::logFault(), so blocked egress to the LVFS leaves a trace.
 *
 * @category FirmwareCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class FirmwareCache
{
    /**
     * Where the LVFS serves the metadata and the CABs. The LVFS answers a CAB
     * URL with a 302 to r2.fwupd.org; FOGURLRequests follows it.
     *
     * @var string
     */
    const CDN = 'https://cdn.fwupd.org/downloads/';
    /**
     * The metadata pair: the metadata, and the signature FOS checks it with.
     * A refresh fetches both before it replaces either, so the pair on disk
     * matches. FOS still reads the two in two requests, and a refresh
     * between them gives it a pair that does not match. FOS checks the
     * signature, so that fails closed, and fetching the pair again gets a
     * matching one.
     *
     * @var array
     */
    const METADATA = ['firmware.xml.zst', 'firmware.xml.zst.jcat'];
    /**
     * The age in seconds after which the metadata pair is fetched again.
     *
     * @var int
     */
    const MAX_AGE = 86400;
    /**
     * The seconds to wait before retrying a failed metadata or CAB fetch.
     *
     * @var int
     */
    const RETRY_AFTER = 900;
    /**
     * A CAB name. A letter or a digit first, so no path, no dot file and no
     * download in progress matches. D: `$` is the end of the name, not the
     * place before a trailing newline.
     *
     * @var string
     */
    const CAB_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.cab$/D';
    /**
     * A SHA-256 as the LVFS metadata writes it: 64 lowercase hex digits.
     *
     * @var string
     */
    const SHA256 = '/^[0-9a-f]{64}$/D';
    /**
     * A download that moves no byte for this many seconds stops. The fetch
     * runs under a lock other requests wait on, and FOG_URL_BASE_TIMEOUT
     * defaults to a day, so a stalled transfer must not hold the lock that
     * long.
     *
     * @var int
     */
    const STALL_SECONDS = 60;
    /**
     * The largest file the cache keeps by default: 512 MiB.
     *
     * @var int
     */
    const MAX_BYTES = 536870912;
    /**
     * The setting that lets a host take firmware CABs from a site storage
     * node. 1 is on; a missing row or any other value is off.
     *
     * @var string
     */
    const NODE_SETTING = 'FOG_FIRMWARECACHE_NODES';
    /**
     * The offline mode setting. 1 keeps this server from contacting the LVFS.
     *
     * @var string
     */
    const OFFLINE_SETTING = 'FOG_FIRMWARECACHE_OFFLINE';
    /**
     * The largest export manifest, in bytes.
     *
     * @var int
     */
    const MANIFEST_MAX = 4194304;
    /**
     * The largest signature catalog (jcat) accepted, in bytes.
     *
     * @var int
     */
    const CATALOG_MAX = 2097152;
    /**
     * The lock file held while the active generation changes.
     *
     * @var string
     */
    const CACHE_LOCK = '.publication.lock';
    /**
     * The link that names the active cache generation.
     *
     * @var string
     */
    const ACTIVE = '.current';
    /**
     * The directory name of a published generation.
     *
     * @var string
     */
    const GENERATION = '/^\.cache-[0-9a-f]{24}$/D';
    /**
     * The directory name of a pull in progress.
     *
     * @var string
     */
    const STAGING = '/^\.pull-[0-9a-f]{24}$/D';
    /**
     * The two hostinfo variables of the node offer.
     *
     * @var array
     */
    const FIELDS = ['fwcacheurl', 'fwcachepin'];
    /**
     * The URL shape FOS accepts for fwcacheurl. The same pattern is in the
     * FOS repository: Buildroot/board/FOG/FOS/rootfs_overlay/usr/share/fog/
     * lib/fwupd-funcs.sh, fwLoadCacheNode. FOS also refuses a `/./` or a
     * `/../` in the URL; hostinfoFields() checks both too. Keep the two
     * patterns equal: a URL that FOS refuses turns the node off with no
     * error.
     *
     * @var string
     */
    const NODE_URL = '#^https://([A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])(:[0-9]{1,5})?(/[A-Za-z0-9._~-]+)*/service/firmware-cache\.php$#D';
    /**
     * The cache directory, without a trailing separator.
     *
     * @var string
     */
    private $_dir;
    /**
     * Downloads a URL to a file: fn(string $url, string $dest): int, the
     * HTTP status, or 0 on a transport error.
     *
     * @var callable
     */
    private $_fetch;
    /**
     * Reads the free bytes of a directory: fn(string $dir), a number, or
     * false when it cannot be read.
     *
     * @var callable
     */
    private $_freeBytes;
    /**
     * The largest file kept, in bytes.
     *
     * @var int
     */
    private $_maxBytes;

    /**
     * The cache of one directory.
     *
     * @param string        $dir       the cache directory
     * @param callable|null $fetch     the fetcher; null is download()
     * @param callable|null $freeBytes the free-space reader; null is
     *                                 disk_free_space()
     * @param int           $maxBytes  the largest file kept, in bytes
     */
    public function __construct(
        string $dir,
        ?callable $fetch = null,
        ?callable $freeBytes = null,
        int $maxBytes = self::MAX_BYTES
    ) {
        $this->_dir = rtrim($dir, DIRECTORY_SEPARATOR);
        $this->_maxBytes = $maxBytes;
        $this->_fetch = $fetch ?? function (string $url, string $dest) use ($maxBytes) {
            return self::download($url, $dest, $maxBytes);
        };
        $this->_freeBytes = $freeBytes ?? function (string $dir) {
            return @disk_free_space($dir);
        };
    }

    /**
     * The cache directory of this server. The installer creates it.
     *
     * @return string
     */
    public static function storeDir()
    {
        return FOG_BASE_DIR . DIRECTORY_SEPARATOR . 'firmware';
    }

    /**
     * Whether this server serves only its local cache.
     *
     * @return bool
     */
    public static function isOffline(): bool
    {
        return '1' === trim((string)FOGBase::getSetting(self::OFFLINE_SETTING));
    }

    /**
     * Reports CAB availability using the expected hash of an approved release.
     *
     * @param string $file   CAB name
     * @param string $sha256 Expected digest
     *
     * @return string available, missing or invalid
     */
    public function cabState(string $file, string $sha256): string
    {
        if (!self::validCab($file, $sha256)) {
            return 'invalid';
        }
        $path = $this->_activeDir() . '/' . $file;
        if ($this->_holds($path, $sha256)) {
            return 'available';
        }
        return file_exists($path) || is_link($path) ? 'invalid' : 'missing';
    }

    /**
     * Fetches one CAB from a local approval after the UI has authorized the
     * operation and read the package identity from the decision table.
     *
     * @param string $file   CAB name
     * @param string $sha256 Expected digest
     *
     * @return string available, fetched, offline or failed
     */
    private function _fetchApprovedCab(string $file, string $sha256): string
    {
        if (!self::validCab($file, $sha256)) {
            return 'failed';
        }
        return $this->_withActiveCache(function () use ($file, $sha256): string {
            if ($this->_holds($this->_path($file), $sha256)) {
                return 'available';
            }
            if (self::isOffline()) {
                return 'offline';
            }
            return null === $this->_cab($file, $sha256) ? 'failed' : 'fetched';
        }) ?? 'failed';
    }

    /**
     * Warms the cache for the given local decisions without writing a decision.
     * Conflicting approval identities for the same name cannot share a file.
     *
     * @param array $decisions Local firmware decision rows
     *
     * @return array
     */
    public function fetchApproved(array $decisions): array
    {
        $packages = [];
        foreach ($decisions as $row) {
            if ($row['state'] === FirmwareApproval::APPROVED) {
                $packages[$row['cab']][$row['sha256']] = true;
            }
        }
        $count = ['fetched' => 0, 'available' => 0, 'failed' => 0, 'offline' => 0];
        foreach ($packages as $file => $hashes) {
            $status = count($hashes) === 1
                ? $this->_fetchApprovedCab((string)$file, (string)key($hashes))
                : 'failed';
            $count[$status]++;
        }
        return $count;
    }

    /**
     * Validates a package identity from FOS or a firmware decision.
     *
     * @param string $file   CAB name
     * @param string $sha256 Expected digest
     *
     * @return bool
     */
    public static function validCab(string $file, string $sha256): bool
    {
        return 1 === preg_match(self::CAB_NAME, $file)
            && 1 === preg_match(self::SHA256, $sha256);
    }

    /**
     * The pair status and age (the time since the upstream files were cached).
     *
     * @return array
     */
    public function readiness(): array
    {
        $dir = $this->_activeDir();
        $pair = self::_pairState($dir);
        $stamp = $pair === 'available' ? @filemtime($dir . '/' . self::METADATA[0]) : false;
        return [
            'metadata' => $pair,
            'age' => $stamp === false ? null : max(0, time() - $stamp),
            'count' => count(self::_cabNames($dir)),
        ];
    }

    /**
     * Builds the read-only export's manifest from cache files.
     *
     * @return array|null
     */
    public function manifest(): ?array
    {
        return $this->_withActiveCache(function (): ?array {
            if (self::_pairState($this->_dir) !== 'available') {
                return null;
            }
            $files = [];
            foreach (array_merge(self::METADATA, self::_cabNames($this->_dir)) as $name) {
                $info = self::_fileInfo($this->_path($name));
                if ($info === null) {
                    if (in_array($name, self::METADATA, true)) {
                        return null;
                    }
                    continue;
                }
                $files[$name] = $info;
            }
            return ['files' => $files];
        });
    }

    /**
     * Opens one exported cache file while its generation is pinned.
     *
     * @param string $name Cache file name
     *
     * @return resource|null
     */
    public function openExport(string $name)
    {
        if (!in_array($name, self::METADATA, true)
            && 1 !== preg_match(self::CAB_NAME, $name)
        ) {
            return null;
        }
        return $this->_withActiveCache(function () use ($name) {
            $path = $this->_path($name);
            return self::_fileSize($path) === null ? null : (@fopen($path, 'rb') ?: null);
        });
    }

    /**
     * Pulls a manifest's files with a caller-provided, authenticated fetcher.
     * The active generation only changes after all checks have succeeded.
     *
     * @param array    $manifest A document from the remote cache endpoint
     * @param callable $fetch    fn(string $name, resource $file, int $size): bool
     *
     * @return int Number of CABs supplied by the source
     */
    public function publishPull(array $manifest, callable $fetch): int
    {
        $files = $manifest['files'] ?? null;
        if (!is_array($files)
            || !isset($files[self::METADATA[0]], $files[self::METADATA[1]])
            || count($files) > 16000
        ) {
            throw new \RuntimeException(_('The source firmware cache manifest is incomplete.'));
        }
        $total = 0;
        foreach ($files as $name => $info) {
            if (!is_string($name)
                || !is_array($info)
                || !is_int($info['size'] ?? null)
                || !is_int($info['mtime'] ?? null)
                || !is_string($info['sha256'] ?? null)
                || 1 !== preg_match(self::SHA256, $info['sha256'])
                || (!in_array($name, self::METADATA, true) && 1 !== preg_match(self::CAB_NAME, $name))
                || $info['size'] < 1
                || $info['size'] > ($name === self::METADATA[1] ? self::CATALOG_MAX : self::MAX_BYTES)
                || $info['mtime'] < 1
                || $info['mtime'] > time() + 300
            ) {
                throw new \RuntimeException(_('The source firmware cache manifest is invalid.'));
            }
            $total += $info['size'];
        }
        $result = $this->_locked('.pull.lock', function () use ($files, $total, $fetch): int {
            foreach ((array)@scandir($this->_dir) as $entry) {
                $path = $this->_path($entry);
                if (preg_match(self::STAGING, $entry) === 1 && is_dir($path) && !is_link($path)) {
                    self::_discardGeneration($path);
                }
            }
            $free = call_user_func($this->_freeBytes, $this->_dir);
            if ($free === false || !SoftwareCache::hasRoom($free - $total)) {
                throw new \RuntimeException(_('There is not enough space to stage the firmware cache.'));
            }
            $id = bin2hex(random_bytes(12));
            $generation = '.cache-' . $id;
            $stage = $this->_path('.pull-' . $id);
            if (!@mkdir($stage, 0700)) {
                throw new \RuntimeException(_('The firmware cache staging directory could not be created.'));
            }
            try {
                foreach ($files as $name => $info) {
                    $path = $stage . '/' . $name;
                    $handle = @fopen($path, 'xb');
                    if ($handle === false) {
                        throw new \RuntimeException(_('The firmware cache could not stage a file.'));
                    }
                    try {
                        $received = $fetch($name, $handle, $info['size']);
                    } finally {
                        fclose($handle);
                    }
                    if (!$received || self::_fileSize($path) !== $info['size']
                        || !$this->_holds($path, $info['sha256'])
                        || !@touch($path, $info['mtime'])
                    ) {
                        throw new \RuntimeException(sprintf(_('Firmware transfer or SHA-256 verification failed for %s.'), $name));
                    }
                }
                if (self::_pairState($stage) !== 'available') {
                    throw new \RuntimeException(_('The source LVFS metadata and signature catalog do not form a complete pair.'));
                }
                $published = $this->_locked(self::CACHE_LOCK, function () use ($generation, $stage, $files): bool {
                    return $this->_publish($generation, $stage, $files);
                });
                if (!$published) {
                    throw new \RuntimeException(_('The verified firmware cache could not be published.'));
                }
            } finally {
                if (@readlink($this->_path(self::ACTIVE)) !== $generation) {
                    $path = is_dir($stage) ? $stage : $this->_path($generation);
                    self::_discardGeneration($path);
                }
            }
            return count($files) - count(self::METADATA);
        }, LOCK_EX | LOCK_NB);
        if ($result === null) {
            throw new \RuntimeException(_('The firmware cache is busy or unavailable.'));
        }
        return $result;
    }

    /**
     * Publishes the snapshot and carries forward CABs the source did not hold.
     *
     * @param string $generation New directory name
     * @param string $stage      Verified staged directory
     * @param array  $files      Source file manifest
     *
     * @return bool
     */
    private function _publish(string $generation, string $stage, array $files): bool
    {
        $previous = $this->_activeDir();
        foreach (self::_cabNames($previous) as $name) {
            if (isset($files[$name])) {
                continue;
            }
            // FOS cannot be served this file either, so it must not stop
            // the pull.
            if (!is_readable($previous . '/' . $name)) {
                $this->_fault(sprintf('%s is not readable; the pull leaves it out', $previous . '/' . $name));
                continue;
            }
            if (!$this->_carry($previous . '/' . $name, $stage . '/' . $name)) {
                return false;
            }
        }
        // A server that has newer LVFS metadata than the source keeps it:
        // older metadata can lack a release this server has approved.
        if (self::_pairState($previous) === 'available'
            && self::_pairTime($previous) > self::_pairTime($stage)
        ) {
            foreach (self::METADATA as $name) {
                if (!@unlink($stage . '/' . $name)
                    || !$this->_carry($previous . '/' . $name, $stage . '/' . $name)
                ) {
                    return false;
                }
            }
        }
        $next = $this->_path($generation);
        if (!@rename($stage, $next)) {
            return false;
        }
        $pointer = $this->_path($generation . '.link');
        if (!@symlink($generation, $pointer)) {
            return false;
        }
        if (!@rename($pointer, $this->_path(self::ACTIVE))) {
            @unlink($pointer);
            return false;
        }
        clearstatcache(true, $this->_path(self::ACTIVE));
        // Keep the preceding directory for FOS requests that already resolved
        // a path. Aging also allows already-open files to finish streaming.
        foreach ((array)@scandir($this->_dir) as $entry) {
            $dir = $this->_path($entry);
            if ($dir !== $previous && $dir !== $next
                && preg_match(self::GENERATION, $entry) === 1
                && !is_link($dir) && is_dir($dir)
                && (int)@filemtime($dir) < time() - 3600
            ) {
                self::_discardGeneration($dir);
            }
        }
        return true;
    }

    /**
     * Brings one file of the active cache into the next one.
     *
     * The kernel can refuse a hard link to a file that another user owns
     * (fs.protected_hardlinks), such as a CAB an administrator copied in as
     * root. The file is then copied.
     *
     * @param string $from the file in the active cache
     * @param string $to   its place in the next one
     *
     * @return bool
     */
    private function _carry(string $from, string $to): bool
    {
        if (@link($from, $to)) {
            return true;
        }
        $size = self::_fileSize($from);
        $time = @filemtime($from);
        $free = call_user_func($this->_freeBytes, $this->_dir);
        return $size !== null && $time !== false && $free !== false
            && SoftwareCache::hasRoom($free - $size)
            && @copy($from, $to)
            && self::_fileSize($to) === $size
            && @touch($to, $time);
    }

    /**
     * When the metadata pair was fetched from the LVFS: its older file.
     *
     * @param string $dir Cache generation
     *
     * @return int
     */
    private static function _pairTime(string $dir): int
    {
        return min(
            (int)@filemtime($dir . '/' . self::METADATA[0]),
            (int)@filemtime($dir . '/' . self::METADATA[1])
        );
    }

    /**
     * Deletes only files in a private cache generation owned by this feature.
     *
     * @param string $dir Generation directory
     *
     * @return void
     */
    private static function _discardGeneration(string $dir): void
    {
        foreach ((array)@scandir($dir) as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($dir . '/' . $name);
            }
        }
        @rmdir($dir);
    }

    /**
     * Checks catalog structure and its metadata SHA-256. Vendor signature
     * verification is performed by FOS against its installed LVFS trust.
     *
     * @param string $dir Cache generation
     *
     * @return string available, missing or invalid
     */
    private static function _pairState(string $dir): string
    {
        list($metadata, $catalog) = self::METADATA;
        $data = $dir . '/' . $metadata;
        $signature = $dir . '/' . $catalog;
        if ((!file_exists($data) && !is_link($data)) || (!file_exists($signature) && !is_link($signature))) {
            return 'missing';
        }
        $size = self::_fileSize($signature);
        if ($size === null || $size > self::CATALOG_MAX || self::_fileSize($data) === null
            || @file_get_contents($data, false, null, 0, 4) !== "\x28\xb5\x2f\xfd"
        ) {
            return 'invalid';
        }
        $compressed = @file_get_contents($signature, false, null, 0, self::CATALOG_MAX + 1);
        $json = $compressed === false ? false : @gzdecode($compressed, self::CATALOG_MAX);
        $doc = $json === false ? null : json_decode($json, true, 16);
        $digest = @hash_file('sha256', $data);
        foreach ((array)($doc['Items'] ?? []) as $item) {
            if (!is_array($item)
                || ($metadata !== ($item['Id'] ?? null) && !in_array($metadata, (array)($item['AliasIds'] ?? []), true))
            ) {
                continue;
            }
            $matches = false;
            $signed = false;
            foreach ((array)($item['Blobs'] ?? []) as $blob) {
                if (!is_array($blob) || !is_string($blob['Data'] ?? null)) {
                    continue;
                }
                $kind = $blob['Kind'] ?? null;
                $matches = $matches || ($kind === 1 && $digest !== false && hash_equals($digest, $blob['Data']));
                $signed = $signed || ($kind === 3 && strpos($blob['Data'], '-----BEGIN PKCS7-----') === 0);
            }
            if ($matches && $signed) {
                return 'available';
            }
        }
        return 'invalid';
    }

    /**
     * Lists the regular CAB files held by a cache generation.
     *
     * @param string $dir Cache generation
     *
     * @return array
     */
    private static function _cabNames(string $dir): array
    {
        $names = [];
        foreach ((array)@scandir($dir) as $name) {
            if (preg_match(self::CAB_NAME, $name) === 1
                && self::_fileSize($dir . '/' . $name) !== null
            ) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * Reads size and digest through one open file.
     *
     * @param string $path Cache file
     *
     * @return array|null
     */
    private static function _fileInfo(string $path): ?array
    {
        $handle = self::_fileSize($path) === null ? false : @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $info = fstat($handle);
            $hash = hash_init('sha256');
            return $info !== false && hash_update_stream($hash, $handle) === $info['size']
                ? ['size' => $info['size'], 'mtime' => $info['mtime'], 'sha256' => hash_final($hash)]
                : null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Accepts only nonempty regular cache files within the cache's size cap.
     *
     * @param string $path Cache file
     *
     * @return int|null
     */
    private static function _fileSize(string $path): ?int
    {
        clearstatcache(true, $path);
        $size = !is_link($path) && is_file($path) ? @filesize($path) : false;
        return $size !== false && $size > 0 && $size <= self::MAX_BYTES ? $size : null;
    }

    /**
     * The current generation or the existing flat cache before the first pull.
     *
     * @return string
     */
    private function _activeDir(): string
    {
        $pointer = $this->_path(self::ACTIVE);
        clearstatcache(true, $pointer);
        $target = @readlink($pointer);
        if ($target !== false && preg_match(self::GENERATION, $target) === 1) {
            return $this->_path($target);
        }
        return $this->_dir;
    }

    /**
     * Pins the active directory for a cache operation while publication waits.
     *
     * @param callable $work Cache operation
     *
     * @return mixed
     */
    private function _withActiveCache(callable $work)
    {
        return $this->_locked(self::CACHE_LOCK, function () use ($work) {
            $root = $this->_dir;
            $this->_dir = $this->_activeDir();
            try {
                return $work();
            } finally {
                $this->_dir = $root;
            }
        }, LOCK_SH);
    }

    /**
     * The file to send for a request, or null for a 404.
     *
     * @param string $mac    the MAC FOS sent
     * @param string $file   a metadata file name, or a CAB name
     * @param string $sha256 the SHA-256 of the CAB; not read for metadata
     *
     * @return string|null the absolute path of the file to send
     */
    public function resolve(string $mac, string $file, string $sha256): ?string
    {
        $path = $this->_resolve($mac, $file, $sha256, false);
        return is_string($path) ? $path : null;
    }

    /**
     * Opens a task-authorized file before releasing the publication lock.
     *
     * @param string $mac    The MAC FOS sent
     * @param string $file   Cache file name
     * @param string $sha256 Expected CAB digest
     *
     * @return resource|null
     */
    public function openResolved(string $mac, string $file, string $sha256)
    {
        $file = $this->_resolve($mac, $file, $sha256, true);
        return is_resource($file) ? $file : null;
    }

    /**
     * Open a catalog file for a checked-in registered Inventory task.
     *
     * @return resource|null
     */
    public function openInventoryMetadata(string $mac, string $file, string $token, int $taskID)
    {
        if (!in_array($file, self::METADATA, true)
            || !self::_inventoryTask($mac, $token, $taskID)
        ) {
            return null;
        }
        return $this->_withActiveCache(function () use ($mac, $file, $token, $taskID) {
            $path = $this->_metadata($file);
            return $path !== null && self::_inventoryTask($mac, $token, $taskID)
                ? (@fopen($path, 'rb') ?: null)
                : null;
        });
    }

    /**
     * Inventory authorizes only the metadata POST, never the CAB or node paths.
     */
    private static function _inventoryTask(string $mac, string $token, int $taskID): bool
    {
        if ($taskID < 1 || !trim($mac) || !preg_match('/\A[0-9a-f]{64}\z/', $token)
            || \FOG\Service\NodeWrites::active()
        ) {
            return false;
        }
        FOGBase::getHostItem(false, false, true, false, false, $mac);
        $host = FOGBase::$Host;
        if (!$host->isValid() || $host->isMaintenanceOnly()) {
            return false;
        }
        $task = new Task($taskID);
        return $task->isValid()
            && (int)$task->get('id') === $taskID
            && (int)$task->get('hostID') === (int)$host->get('id')
            && (int)$task->get('typeID') === TaskType::FIRMWARE_INVENTORY
            && (int)$task->get('stateID') === (int)TaskState::getProgressState()
            && '' === ReportToken::refusalForHash((string)$task->get('reportTokenHash'), $token);
    }

    /**
     * Return the fetch time and identity of the cached metadata without refreshing it.
     */
    public function catalog(): array
    {
        $read = $this->_withActiveCache(function () {
            return $this->_locked('metadata.lock', function () {
                $path = $this->_path(self::METADATA[0]);
                if (!is_file($path) || !is_file($this->_path(self::METADATA[1]))) {
                    return [];
                }
                clearstatcache(true, $path);
                $time = @filemtime($path);
                $hash = @hash_file('sha256', $path);
                return $time && $hash ? ['time' => $time, 'hash' => $hash] : [];
            }, LOCK_SH);
        });
        return $read ?? [];
    }

    /**
     * Temporary availability gets metadata. A checked-in temporary update
     * also needs approval of the exact reported release to get its CAB.
     *
     * @return resource|null
     */
    public function openMaintenanceMetadata(
        string $mac,
        string $file,
        string $proof,
        string $sha = '',
        string $version = ''
    ) {
        $metadata = in_array($file, self::METADATA, true);
        if (!$metadata && !self::validCab($file, $sha)) {
            return null;
        }
        $task = MaintenanceInventory::requestTask($mac, $proof);
        if (!$task) {
            return null;
        }
        $mode = MaintenanceInventory::mode($task);
        if ($mode !== MaintenanceInventory::UPDATE
            && (!$metadata || $mode !== MaintenanceInventory::AVAILABILITY)
        ) {
            return null;
        }
        if (!$metadata && !MaintenanceInventory::approvesFile($task, $version, $file, $sha)) {
            return null;
        }
        return $this->_withActiveCache(function () use ($task, $metadata, $file, $sha, $version, $mac, $proof) {
            $path = $metadata ? $this->_metadata($file) : $this->_cab($file, $sha);
            if (!$metadata) {
                // A download can block for minutes. Recheck the live task
                // and approval before opening either cached or fetched bytes.
                $live = MaintenanceInventory::requestTask($mac, $proof);
                if (!$live || (int)$live->get('id') !== (int)$task->get('id')
                    || MaintenanceInventory::mode($live) !== MaintenanceInventory::UPDATE
                    || !MaintenanceInventory::approvesFile($live, $version, $file, $sha)
                ) {
                    return null;
                }
            }
            return $path === null ? null : (@fopen($path, 'rb') ?: null);
        });
    }

    /**
     * Applies the same FOS task and CAB checks to both entry points.
     *
     * @param string $mac    The MAC FOS sent
     * @param string $file   Cache file name
     * @param string $sha256 Expected CAB digest
     * @param bool   $open   Open the file under the publication lock
     *
     * @return string|resource|null
     */
    private function _resolve(string $mac, string $file, string $sha256, bool $open)
    {
        $metadata = in_array($file, self::METADATA, true);
        // The names are checked first: a bad name costs no database query.
        if (!$metadata && !self::validCab($file, $sha256)) {
            return null;
        }
        $type = self::_updatingType($mac);
        if (0 === $type) {
            return null;
        }
        // Firmware approval (#2457, phase 3): a Firmware Update task gets a
        // CAB only when the decision rows allow it. The check reads the
        // host's active task, so it holds however the task was created. A
        // dbx task and a metadata request are not checked.
        if (!$metadata
            && TaskType::FIRMWARE_UPDATE === $type
            && FirmwareApproval::cabRefused(
                $file,
                $sha256,
                FirmwareApproval::modeForHost((int)FOGBase::$Host->get('id'))
            )
        ) {
            return null;
        }
        return $this->_withActiveCache(function () use ($metadata, $file, $sha256, $open) {
            $path = $metadata
                ? $this->_metadata($file)
                : $this->_cab($file, $sha256);
            return !$open || $path === null ? $path : (@fopen($path, 'rb') ?: null);
        });
    }

    /**
     * Download a URL to a file with FOG's own HTTP client, so the proxy and
     * timeout settings apply. TLS verification stays on.
     *
     * @param string $url      the URL
     * @param string $dest     the file to write
     * @param int    $maxBytes the largest body accepted, in bytes
     *
     * @return int the final HTTP status after redirects, or 0 on a
     *             transport error, which includes a body over $maxBytes
     */
    public static function download(string $url, string $dest, int $maxBytes): int
    {
        $fh = @fopen($dest, 'wb');
        if (false === $fh) {
            return 0;
        }
        $status = 0;
        try {
            (new FOGURLRequests(
                function ($output, $code) use (&$status) {
                    // curl_exec() is false on a transport error, and the code
                    // can still read 200 then: a cut transfer or the size cap
                    // below. A cut file must not count as a download.
                    $status = false === $output ? 0 : (int)$code;
                }
            ))->get(
                $url,
                null,
                [
                    // PHP applies the options in this order. RETURNTRANSFER
                    // set after FILE would send the body to standard output.
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_FILE => $fh,
                    // Stops a body whose Content-Length is over the cap
                    // before a byte arrives.
                    CURLOPT_MAXFILESIZE => $maxBytes,
                    // Stops a body with no Content-Length once it passes the
                    // cap. Only the PHP 7.4 constants: the _LARGE and
                    // XFERINFO forms are PHP 8.2 and later.
                    CURLOPT_NOPROGRESS => false,
                    CURLOPT_PROGRESSFUNCTION => function ($ch, $total, $now) use ($maxBytes) {
                        return $now > $maxBytes ? 1 : 0;
                    },
                    // Under 1 byte a second for STALL_SECONDS is a stall.
                    CURLOPT_LOW_SPEED_LIMIT => 1,
                    CURLOPT_LOW_SPEED_TIME => self::STALL_SECONDS,
                    // The LVFS answers by client name: no User-Agent is 429
                    // and a browser one is 403 (checked 2026-12-05). Name
                    // the client plainly, as fwupd does with its own.
                    CURLOPT_USERAGENT => 'FOG/' . FOG_VERSION,
                ]
            )->execute();
        } finally {
            fclose($fh);
        }
        return $status;
    }

    /**
     * Has the host of this MAC a Firmware Update or a Secure Boot dbx Update
     * task in progress?
     *
     * The dbx update is an fwupd update too, so FOS fetches its metadata and
     * CAB here (#2489). Every other task type is refused.
     *
     * @param string $mac the MAC FOS sent
     *
     * @return int the task type id, or 0 when the host has no such task
     */
    private static function _updatingType(string $mac): int
    {
        // getHostItem() reads the MAC from the request when its argument is
        // falsy, and in PHP that is '0' as well as ''. The same test here
        // stops both, so only the MAC given is ever looked up.
        $mac = trim($mac);
        if (!$mac) {
            return 0;
        }
        FOGBase::getHostItem(false, false, true, false, false, $mac);
        $Host = FOGBase::$Host;
        if (!$Host->isValid() || $Host->isMaintenanceOnly()) {
            return 0;
        }
        $type = 0;
        // The host can have another active task that sorts first (#4587).
        foreach ($Host->activeTaskIDs() as $id) {
            if (!$Host->useTask($id)) {
                continue;
            }
            $Task = $Host->get('task');
            if (!self::isCacheTask($Task)
                || TaskState::getProgressState() != $Task->get('stateID')
            ) {
                continue;
            }
            // A deploy with the firmware first flag takes the Firmware Update
            // path: the same files, and the same approval check (#2457). With
            // a dbx task beside it, the check stays.
            if (FirmwareApproval::isFirmwareTask($Task)) {
                return TaskType::FIRMWARE_UPDATE;
            }
            $type = (int)$Task->get('typeID');
        }
        return $type;
    }

    /**
     * Whether a task may fetch files through the firmware cache: a Firmware
     * Update task, a deploy with the firmware first flag, or a Secure Boot
     * dbx Update task. resolve() and hostinfoFields() share this one rule.
     *
     * @param object|null $Task the host's task
     *
     * @return bool
     */
    public static function isCacheTask($Task): bool
    {
        return $Task
            && (FirmwareApproval::isFirmwareTask($Task)
            || TaskType::DBX_UPDATE === (int)$Task->get('typeID'));
    }

    /**
     * The storage node FOS may fetch firmware CABs from (#2874, slice 5c).
     *
     * Both fields are always in the answer, and both are empty unless every
     * condition holds: the task is one isCacheTask() accepts, the setting
     * FOG_FIRMWARECACHE_NODES is '1', the address is not empty, and a site
     * node of the address is enabled, is not this machine, serves HTTPS and
     * has a valid TLS pin. The eligible node with the lowest id is the one.
     * FOS takes only CABs from it and checks each against the SHA-256 in the
     * signed metadata it reads from this server, so the node adds
     * availability and no trust. The metadata never comes from a node.
     *
     * Seams, each with a default: `switch` fn(): string, `nodes`
     * fn(string $ip): array of id => StorageNode, `url` fn(string $ip,
     * string $webroot): string, `isLocal` fn(string $host): bool.
     *
     * @param object|null $Task the host's task
     * @param string      $ip   the address FOS asked from
     * @param array       $io   seams that replace the defaults
     * @param Host|null   $Host the host when known: the scope it is pinned
     *                          to wins over its address (#2959); the `nodes`
     *                          seam is then called as fn($ip, ?Host)
     *
     * @return array fwcacheurl and fwcachepin
     */
    public static function hostinfoFields(
        $Task,
        string $ip,
        array $io = [],
        ?Host $Host = null
    ): array {
        $none = array_fill_keys(self::FIELDS, '');
        try {
            $io += [
                'switch' => function (): string {
                    return (string)FOGBase::getSetting(self::NODE_SETTING);
                },
                'nodes' => function (string $ip, ?Host $Host = null): array {
                    return NetworkScopes::siteNodesForHost($Host, $ip);
                },
                'url' => function (string $ip, string $webroot): string {
                    return ContentToken::serviceUrl(
                        'https',
                        $ip,
                        $webroot,
                        'service/firmware-cache.php'
                    );
                },
                'isLocal' => function (string $host): bool {
                    return FosTlsPin::isLocalHost($host);
                },
            ];
            if (!self::isCacheTask($Task)
                || self::isOffline()
                || '1' !== trim((string)$io['switch']())
                || '' === $ip
            ) {
                return $none;
            }
            $nodes = (array)$io['nodes']($ip, $Host);
            ksort($nodes);
            foreach ($nodes as $Node) {
                $host = (string)$Node->get('ip');
                $pin = (string)$Node->get('tlsPin');
                if (1 !== (int)$Node->get('isEnabled')
                    || '' === $host
                    || 1 !== (int)$Node->get('serveHttps')
                    || !FosTlsPin::isPin($pin)
                    || $io['isLocal']($host)
                ) {
                    continue;
                }
                $url = (string)$io['url'](
                    $host,
                    (string)$Node->get('webroot')
                );
                // FOS drops a URL it does not accept and then uses the FOG
                // server. Skip such a node here, so a node that FOS would
                // accept (a higher id) is offered instead of nothing.
                if (1 !== preg_match(self::NODE_URL, $url)
                    || false !== strpos($url, '/./')
                    || false !== strpos($url, '/../')
                ) {
                    continue;
                }
                return [
                    'fwcacheurl' => $url,
                    'fwcachepin' => $pin,
                ];
            }
        } catch (\Throwable $e) {
            // An answer that cannot be built sends no node: FOS then uses
            // this server, as it always did.
            return $none;
        }
        return $none;
    }

    /**
     * The metadata file, refreshed with its pair when the pair is due.
     *
     * @param string $file one of METADATA
     *
     * @return string|null
     */
    private function _metadata(string $file)
    {
        if (!self::isOffline() && !$this->_pairIsFresh()) {
            $this->_locked(
                'metadata.lock',
                function () {
                    // Checked again under the lock: the request that held it
                    // may have refreshed the pair, or failed to.
                    if (!$this->_pairIsFresh()
                        && !self::isOffline()
                        && !$this->_failedRecently($this->_path('metadata.attempt'))
                        && $this->_hasRoom()
                    ) {
                        $this->_refreshPair();
                    }
                }
            );
        }
        // A failed refresh leaves the older pair, and it is still served.
        foreach (self::METADATA as $name) {
            if (!is_file($this->_path($name))) {
                return null;
            }
        }
        return $this->_path($file);
    }

    /**
     * Fetch both metadata files, and put them in place only when both came.
     *
     * @return void
     */
    private function _refreshPair()
    {
        $this->_sweepParts(self::METADATA);
        $attempt = $this->_path('metadata.attempt');
        // Written first, so a refresh that dies half way also waits.
        @file_put_contents($attempt, (string)time());
        $parts = [];
        try {
            foreach (self::METADATA as $name) {
                $parts[$name] = $this->_partPath($name);
                if (!$this->_download(self::CDN . $name, $parts[$name], '')) {
                    return;
                }
            }
            foreach ($parts as $name => $part) {
                if (!@rename($part, $this->_path($name))) {
                    $this->_fault(sprintf('cannot move %s into place', $name));
                    return;
                }
            }
            @unlink($attempt);
        } finally {
            foreach ($parts as $part) {
                if (is_file($part)) {
                    @unlink($part);
                }
            }
        }
    }

    /**
     * The cached CAB, fetched first when the cache does not hold it.
     *
     * @param string $file   the CAB name, already checked
     * @param string $sha256 its SHA-256, already checked
     *
     * @return string|null
     */
    private function _cab(string $file, string $sha256)
    {
        $path = $this->_path($file);
        if ($this->_holds($path, $sha256)) {
            return $path;
        }
        return $this->_locked(
            $file . '.lock',
            function () use ($file, $path, $sha256) {
                // Another request may have fetched it while this one waited.
                if ($this->_holds($path, $sha256)) {
                    return $path;
                }
                if (self::isOffline()) {
                    $marker = $this->_path('.cab-' . hash('sha256', $file . ':' . $sha256) . '.offline');
                    $once = @fopen($marker, 'x');
                    if (false !== $once) {
                        fclose($once);
                        $this->_fault(sprintf('%s is missing or invalid in offline mode', $file));
                    }
                    return null;
                }
                // Hash both fields to keep the marker name short even for
                // the longest CAB name. Check and update it under the CAB lock.
                $attempt = $this->_path('.cab-' . hash('sha256', $file . ':' . $sha256) . '.attempt');
                if ($this->_failedRecently($attempt) || !$this->_hasRoom()) {
                    return null;
                }
                $this->_sweepParts([$file]);
                $part = $this->_partPath($file);
                $stored = false;
                try {
                    if (!$this->_download(self::CDN . $file, $part, $sha256)) {
                        return null;
                    }
                    $stored = @rename($part, $path);
                    if (!$stored) {
                        $this->_fault(sprintf('cannot move %s into place', $file));
                        return null;
                    }
                    return $path;
                } finally {
                    if (is_file($part)) {
                        @unlink($part);
                    }
                    if ($stored) {
                        @unlink($attempt);
                    } else {
                        @file_put_contents($attempt, (string)time());
                    }
                }
            }
        );
    }

    /**
     * Fetch a URL to a part file, and say whether the part may be kept: the
     * status is 200, the size is 1 to maxBytes, and the SHA-256 matches when
     * one is given. A part that may not be kept is logged, so blocked egress
     * or a proxy fault leaves a trace and not only a 404 at the client.
     *
     * @param string $url    the URL
     * @param string $part   the part file
     * @param string $sha256 the expected SHA-256, or '' for none
     *
     * @return bool
     */
    private function _download(string $url, string $part, string $sha256)
    {
        $status = (int)call_user_func($this->_fetch, $url, $part);
        clearstatcache(true, $part);
        $size = is_file($part) ? (int)filesize($part) : 0;
        if (200 !== $status) {
            $why = 0 === $status
                ? 'no HTTP answer (a transport error, a stall or the size cap)'
                : 'HTTP ' . $status;
        } elseif ($size < 1 || $size > $this->_maxBytes) {
            $why = sprintf('%d bytes, outside 1 to %d', $size, $this->_maxBytes);
        } elseif ('' !== $sha256 && !$this->_holds($part, $sha256)) {
            $why = 'the SHA-256 does not match';
        } else {
            return true;
        }
        $this->_fault(sprintf('%s: %s; not stored', $url, $why));
        return false;
    }

    /**
     * Does this file exist with this SHA-256?
     *
     * @param string $path   the file
     * @param string $sha256 the SHA-256
     *
     * @return bool
     */
    private function _holds(string $path, string $sha256)
    {
        $size = self::_fileSize($path);
        return $size !== null
            && $size <= $this->_maxBytes
            && hash_equals($sha256, (string)@hash_file('sha256', $path));
    }

    /**
     * Are both metadata files there, and younger than MAX_AGE?
     *
     * @return bool
     */
    private function _pairIsFresh()
    {
        foreach (self::METADATA as $name) {
            $path = $this->_path($name);
            clearstatcache(true, $path);
            $mtime = @filemtime($path);
            if (false === $mtime || time() - $mtime >= self::MAX_AGE) {
                return false;
            }
        }
        return true;
    }

    /**
     * Does the attempt marker still block a retry?
     *
     * @param string $attempt the absolute path of the marker
     *
     * @return bool
     */
    private function _failedRecently(string $attempt)
    {
        $last = trim((string)@file_get_contents($attempt));
        return ctype_digit($last) && time() - (int)$last < self::RETRY_AFTER;
    }

    /**
     * May the cache download now? The disk floor of the WinGet cache.
     *
     * @return bool
     */
    private function _hasRoom()
    {
        if (SoftwareCache::hasRoom(call_user_func($this->_freeBytes, $this->_dir))) {
            return true;
        }
        $this->_fault(sprintf('%s is below the free space floor; nothing is fetched', $this->_dir));
        return false;
    }

    /**
     * Run work under an exclusive lock on a file in the cache directory.
     *
     * @param string   $name the lock file name
     * @param callable $work the work
     * @param int      $mode flock operation
     *
     * @return mixed what the work returns, or null when there is no lock
     */
    private function _locked(string $name, callable $work, int $mode = LOCK_EX)
    {
        $fh = @fopen($this->_path($name), 'c');
        if (false === $fh) {
            $this->_fault(sprintf('cannot open the lock %s', $this->_path($name)));
            return null;
        }
        try {
            return flock($fh, $mode) ? $work() : null;
        } finally {
            fclose($fh);
        }
    }

    /**
     * A file in the cache directory.
     *
     * @param string $name the file name
     *
     * @return string
     */
    private function _path(string $name)
    {
        return $this->_dir . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * A new part file for a download of this name: a dot, the name, 16 hex
     * digits and `.part`. _sweepParts() matches exactly that shape.
     *
     * @param string $name the file name
     *
     * @return string
     */
    private function _partPath(string $name)
    {
        return $this->_path('.' . $name . '.' . bin2hex(random_bytes(8)) . '.part');
    }

    /**
     * Delete the part files of these names that a killed request left
     * behind. The caller holds the lock of the names, so no live download
     * owns one. Only the exact part shape of each name matches, so the part
     * of another name that starts with this one is never touched.
     *
     * @param array $names the file names
     *
     * @return void
     */
    private function _sweepParts(array $names)
    {
        foreach ((array)@scandir($this->_dir) as $entry) {
            foreach ($names as $name) {
                if (1 === preg_match(
                    '/^\.' . preg_quote($name, '/') . '\.[0-9a-f]{16}\.part$/D',
                    (string)$entry
                )) {
                    @unlink($this->_path((string)$entry));
                }
            }
        }
    }

    /**
     * Log why a file was not fetched or stored. Only a caller past the task
     * gate reaches a fetch, so a stranger cannot fill the log.
     *
     * @param string $what what failed
     *
     * @return void
     */
    private function _fault(string $what)
    {
        FOGBase::logFault('FOG: firmware cache: ' . $what);
    }
}
