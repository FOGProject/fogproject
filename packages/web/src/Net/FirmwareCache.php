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
use FOG\Items\TaskState;
use FOG\Items\TaskType;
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
        $metadata = in_array($file, self::METADATA, true);
        // The names are checked first: a bad name costs no database query.
        if (!$metadata
            && (1 !== preg_match(self::CAB_NAME, $file)
            || 1 !== preg_match(self::SHA256, $sha256))
        ) {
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
        return $metadata
            ? $this->_metadata($file)
            : $this->_cab($file, $sha256);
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
        if (!$Host->isValid()) {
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
        if (!$this->_pairIsFresh()) {
            $this->_locked(
                'metadata.lock',
                function () {
                    // Checked again under the lock: the request that held it
                    // may have refreshed the pair, or failed to.
                    if (!$this->_pairIsFresh()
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
        clearstatcache(true, $path);
        return is_file($path)
            && hash_equals($sha256, (string)hash_file('sha256', $path));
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
     *
     * @return mixed what the work returns, or null when there is no lock
     */
    private function _locked(string $name, callable $work)
    {
        $fh = @fopen($this->_path($name), 'c');
        if (false === $fh) {
            $this->_fault(sprintf('cannot open the lock %s', $this->_path($name)));
            return null;
        }
        try {
            return flock($fh, LOCK_EX) ? $work() : null;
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
