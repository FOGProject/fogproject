<?php
/**
 * The main server's check that a site node serves the same FOS boot files.
 *
 * PHP version 7.4+
 *
 * @category BootFileProbe
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Boot\FosTlsPin;
use FOG\Items\WinpeMedia;
use FOG\Managers\NetworkScopeManager;
use FOG\Net\NetworkScopes;
use FOG\Net\SiteBootFiles;
use FOG\Util\WinpeStore;

/**
 * Proves, for each site node of a scope that serves boot files, which FOS
 * kernel and init files the node serves byte for byte as this server does
 * (#2892, phase 2, decisions D2, D3 and D11).
 *
 * The main server is the only writer of bootFileNodes. A pass computes the
 * wanted set (the files in use, with this server's own SHA-256), fetches each
 * file from each node over HTTP and, when the node is HTTPS-capable, over
 * HTTPS, hashes the body as it streams, and records one row per node and
 * file: the SHA-256 the node served, a flag per scheme, the ETag per scheme
 * and the database clock. A boot reads those rows and offers a node only for
 * a row that matches this server's SHA-256, has the scheme's flag set and is
 * fresh. Any error clears that scheme's flag, so clients stay on this server.
 *
 * The HTTPS fetch is the proof that the node's certificate is FOG-issued: the
 * connection must match the node's stored pin, chain to the published root
 * and match the IP literal. A certificate an admin supplied by hand does not
 * chain to the root, so it never passes.
 *
 * @category BootFileProbe
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BootFileProbe extends FOGBase
{
    /**
     * The settings that name the FOS kernel and init per architecture.
     *
     * @var string[]
     */
    const ARCH_SETTINGS = [
        'FOG_TFTP_PXE_KERNEL',
        'FOG_TFTP_PXE_KERNEL_32',
        'FOG_TFTP_PXE_KERNEL_ARM',
        'FOG_PXE_BOOT_IMAGE',
        'FOG_PXE_BOOT_IMAGE_32',
        'FOG_PXE_BOOT_IMAGE_ARM',
    ];
    /**
     * The curl connect timeout, in seconds.
     *
     * @var int
     */
    const CONNECT_TIMEOUT = 10;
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
    const LOW_SPEED_TIME = 30;
    /**
     * The last state logged per node, file and scheme, so a line is written
     * once per change and not once per pass.
     *
     * @var array
     */
    private static $_noted = [];

    /**
     * The name prefix of the per-pass CA directory.
     *
     * @var string
     */
    const CAPATH_PREFIX = 'fog-bootprobe-capath-';

    /**
     * Whether a path is an empty directory that only this process's user can
     * use: a real directory (not a link), owned by this user, mode 0700, with
     * nothing in it. libcurl reads any <hash>.0 file in it as a trusted CA,
     * so a directory someone else made or can write to is refused.
     *
     * @param string $path the directory
     *
     * @return bool
     */
    public static function caDirIsPrivateAndEmpty(string $path): bool
    {
        clearstatcache(true, $path);
        $owner = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $stat = @lstat($path);
        return false !== $stat
            && is_dir($path)
            && !is_link($path)
            && $stat['uid'] === $owner
            && 0700 === ($stat['mode'] & 0777)
            && [] === array_diff((array)@scandir($path), ['.', '..']);
    }

    /**
     * Makes a fresh directory for CURLOPT_CAPATH, with a random name. It lasts
     * for one pass: a directory that lived for the life of the service could
     * be deleted by the system's temp cleaner and recreated by another user
     * with a CA in it. libcurl trusts its built-in CA path next to CURLOPT_CAINFO
     * unless one is named, so the empty directory is what keeps the system's
     * public CAs out of the probe.
     *
     * @return string the directory, or '' when none could be made private and
     *                empty (https probes then fail closed)
     */
    public static function makeCaDir(): string
    {
        try {
            $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR
                . self::CAPATH_PREFIX . bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
            return '';
        }
        if (!@mkdir($path, 0700)) {
            return '';
        }
        if (!self::caDirIsPrivateAndEmpty($path)) {
            @rmdir($path);
            return '';
        }
        return $path;
    }

    /**
     * Removes a directory makeCaDir() made. A path with another name is left
     * alone.
     *
     * @param string $dir the directory
     *
     * @return void
     */
    public static function removeCaDir(string $dir): void
    {
        if ('' !== $dir && 0 === strpos(basename($dir), self::CAPATH_PREFIX)) {
            @rmdir($dir);
        }
    }

    /**
     * Logs a state once, until it changes.
     *
     * @param callable $say the log writer
     * @param string   $key what the state belongs to
     * @param string   $now the state
     * @param string   $msg the line to write when the state changed
     *
     * @return void
     */
    private static function _noteOnce(callable $say, string $key, string $now, string $msg): void
    {
        if ((self::$_noted[$key] ?? null) === $now) {
            return;
        }
        self::$_noted[$key] = $now;
        $say($msg);
    }

    /**
     * The curl options of one probe request. Public so a test pins them.
     *
     * HTTPS: the node's pin, a verified chain to the published root only
     * (CAINFO is the root and CAPATH is an empty directory, so no system CA
     * counts) and a host match on the IP literal. No redirect is followed: a
     * node that redirects is not serving the file. The body is capped at one
     * byte more than this server's file, so a longer body fails.
     *
     * @param bool   $https   probe over HTTPS
     * @param string $pin     the node's tlsPin (bare base64 SHA-256)
     * @param string $ca      the published root certificate file
     * @param int    $maxSize this server's file size
     * @param string $etag    the ETag to send, or ''
     * @param string $capath  an empty directory for CURLOPT_CAPATH
     *
     * @return array curl options, without the write and header callbacks
     */
    public static function curlOptions(
        bool $https,
        string $pin,
        string $ca,
        int $maxSize,
        string $etag = '',
        string $capath = ''
    ): array {
        $opts = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXFILESIZE => $maxSize + 1,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_LIMIT,
            CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_TIME,
            CURLOPT_PROTOCOLS => $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
        ];
        if ($https) {
            $opts[CURLOPT_SSL_VERIFYPEER] = true;
            $opts[CURLOPT_SSL_VERIFYHOST] = 2;
            $opts[CURLOPT_CAINFO] = $ca;
            $opts[CURLOPT_CAPATH] = $capath;
            $opts[CURLOPT_PINNEDPUBLICKEY] = 'sha256//' . $pin;
        }
        if ('' !== $etag) {
            $opts[CURLOPT_HTTPHEADER] = ['If-None-Match: ' . $etag];
        }
        return $opts;
    }

    /**
     * Reads rows and refuses a failed read. A failed read throws, so no
     * caller treats an empty answer from a broken database as "no rows".
     *
     * @param string $sql    the statement
     * @param array  $params the named values
     *
     * @throws \RuntimeException when the read failed
     *
     * @return array
     */
    private static function _read(string $sql, array $params = []): array
    {
        $rows = self::$DB->query($sql, [], $params)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || !empty(self::$DB->error)) {
            throw new \RuntimeException(_('A database read failed'));
        }
        return $rows;
    }

    /**
     * Writes and refuses a failed write.
     *
     * @param string $sql    the statement
     * @param array  $params the named values
     *
     * @throws \RuntimeException when the write failed
     *
     * @return void
     */
    private static function _write(string $sql, array $params = []): void
    {
        self::$DB->query($sql, [], $params);
        if (!empty(self::$DB->error)) {
            throw new \RuntimeException(_('A database write failed'));
        }
    }

    /**
     * The seams a pass uses, each with its production default.
     *
     * @return array
     */
    private static function _io(): array
    {
        return [
            // Does any scope serve boot files from its site nodes?
            'switch' => function (): bool {
                $rows = self::_read(
                    'SELECT `nsID` FROM `networkScopes` '
                    . 'WHERE `nsBootFiles` = 1 LIMIT 1'
                );
                return [] !== $rows;
            },
            // name => ['sha' => this server's SHA-256, 'size' => bytes]
            'wanted' => function (): array {
                return self::_wanted();
            },
            // The site nodes of the scopes that serve boot files. Fields
            // only: a full node item opens an ssh connection (#1806).
            'nodes' => function (): array {
                return self::_nodes();
            },
            // Every bootFileNodes row.
            'held' => function (): array {
                return self::_read(
                    'SELECT `bfnNodeID`,`bfnName`,`bfnSHA256`,`bfnHttp`,'
                    . '`bfnHttps`,`bfnETagHttp`,`bfnETagHttps`,`bfnTlsPin` '
                    . 'FROM `bootFileNodes`'
                );
            },
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
            'ca' => function (): string {
                return FOG_WEB_DIR . '/management/other/ca.cert.pem';
            },
            // A fresh empty directory for CURLOPT_CAPATH, made for one pass,
            // or '' for none (https then fails closed).
            'capath' => function (): string {
                return self::makeCaDir();
            },
            // Removes what 'capath' made, at the end of the pass.
            'capathDone' => function (string $dir) {
                self::removeCaDir($dir);
            },
            'fetch' => function (string $url, array $opts): array {
                return self::_fetch($url, $opts);
            },
            // The time is the database server's UTC_TIMESTAMP(), the clock
            // the boot-time check compares with.
            'record' => function (
                int $node,
                string $name,
                string $sha,
                int $http,
                int $https,
                string $etagHttp,
                string $etagHttps,
                string $pin
            ) {
                self::_write(
                    'INSERT INTO `bootFileNodes` (`bfnNodeID`,`bfnName`,'
                    . '`bfnSHA256`,`bfnHttp`,`bfnHttps`,`bfnETagHttp`,'
                    . '`bfnETagHttps`,`bfnTlsPin`,`bfnCheckedAt`) '
                    . 'VALUES (:node,:name,:sha,:http,:https,:eh,:es,:pin,UTC_TIMESTAMP()) '
                    . 'ON DUPLICATE KEY UPDATE '
                    . '`bfnSHA256`=VALUES(`bfnSHA256`),'
                    . '`bfnHttp`=VALUES(`bfnHttp`),'
                    . '`bfnHttps`=VALUES(`bfnHttps`),'
                    . '`bfnETagHttp`=VALUES(`bfnETagHttp`),'
                    . '`bfnETagHttps`=VALUES(`bfnETagHttps`),'
                    . '`bfnTlsPin`=VALUES(`bfnTlsPin`),'
                    . '`bfnCheckedAt`=VALUES(`bfnCheckedAt`)',
                    [
                        ':node' => $node,
                        ':name' => $name,
                        ':sha' => $sha,
                        ':http' => $http,
                        ':https' => $https,
                        ':eh' => $etagHttp,
                        ':es' => $etagHttps,
                        ':pin' => $pin,
                    ]
                );
            },
            'delete' => function (int $node, string $name) {
                self::_write(
                    'DELETE FROM `bootFileNodes` '
                    . 'WHERE `bfnNodeID` = :node AND `bfnName` = :name',
                    [':node' => $node, ':name' => $name]
                );
            },
        ];
    }

    /**
     * The names of the files in use (D11): the six per-architecture settings
     * plus the distinct kernel and init names the hosts carry.
     *
     * @throws \RuntimeException when the read failed
     *
     * @return string[] names, not checked against the boot directory
     */
    public static function namesInUse(): array
    {
        $names = [];
        foreach (self::ARCH_SETTINGS as $key) {
            $names[] = basename(trim((string)self::getSetting($key)));
        }
        foreach (['hostKernel', 'hostInit'] as $col) {
            $rows = self::_read(
                'SELECT DISTINCT `' . $col . '` AS n FROM `hosts` '
                . 'WHERE `' . $col . '` <> \'\''
            );
            foreach ($rows as $row) {
                $names[] = basename(trim((string)$row['n']));
            }
        }
        return array_unique($names);
    }

    /**
     * The files in use, each with this server's SHA-256 and size.
     *
     * Each must be a plain name for a file in this server's boot directory
     * that bootFileInfo() classifies as a kernel or an init. bootFileInfo()
     * also refreshes the bootFile row the nodes compare against, so the node
     * mirror and the boot-time check read current hashes.
     *
     * @return array name => ['sha' => string, 'size' => int]
     */
    private static function _wanted(): array
    {
        $dir = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        if ('' === $dir) {
            $dir = FOG_WEB_DIR . '/service/ipxe';
        }
        $out = [];
        foreach (self::namesInUse() as $name) {
            if (!SiteBootFiles::validName($name)) {
                continue;
            }
            $info = FOGPage::bootFileInfo(rtrim($dir, '/') . '/' . $name);
            if (empty($info['exists'])
                || !in_array(
                    $info['role'],
                    [FOGPage::BOOT_ROLE_KERNEL, FOGPage::BOOT_ROLE_INIT],
                    true
                )
                || 1 !== preg_match('/^[0-9a-f]{64}$/', (string)$info['checksum'])
            ) {
                continue;
            }
            $out[$name] = [
                'sha' => (string)$info['checksum'],
                'size' => (int)$info['size'],
            ];
        }
        return $out + self::_wantedWinpe();
    }

    /**
     * The three files of each complete WinPE media that a menu entry uses
     * (#2914), each with winpeMedia's SHA-256 and size.
     *
     * An incomplete media is not wanted, so the pass deletes its rows.
     *
     * @return array name (winpe/<id>/<file>) => ['sha' => string, 'size' => int]
     */
    private static function _wantedWinpe(): array
    {
        $out = [];
        $media = self::_read(
            'SELECT DISTINCT m.`wpmID`, m.`wpmBcdSHA256`, m.`wpmBcdSize`, '
            . 'm.`wpmSdiSHA256`, m.`wpmSdiSize`, m.`wpmWimSHA256`, '
            . 'm.`wpmWimSize` FROM `winpeMedia` m '
            . 'JOIN `pxeMenu` p ON p.`pxeWinpeID` = m.`wpmID`'
        );
        foreach ($media as $row) {
            $values = [];
            foreach (WinpeStore::KEYS as $key) {
                $col = 'wpm' . ucfirst($key);
                $values[$key] = [
                    (string)$row[$col . 'SHA256'],
                    (int)$row[$col . 'Size'],
                ];
            }
            if (!WinpeMedia::valuesComplete($values)) {
                continue;
            }
            foreach (WinpeStore::KEYS as $key) {
                $out[SiteBootFiles::winpeFileName((int)$row['wpmID'], $key)] = [
                    'sha' => $values[$key][0],
                    'size' => $values[$key][1],
                ];
            }
        }
        return $out;
    }

    /**
     * The site nodes of every scope that serves boot files, as plain arrays.
     *
     * The node fields come from SiteBootFiles::nodeRows(), the one reader the
     * selector uses too, so both see the same trimmed ip and pin.
     *
     * @throws \RuntimeException when a read failed
     *
     * @return array each: id, ip, webroot, enabled, serveHttps, tlsPin
     */
    private static function _nodes(): array
    {
        $manager = new NetworkScopeManager();
        $addresses = null;
        $ids = [];
        foreach ($manager->all() as $scope) {
            if (empty($scope['bootFiles'])) {
                continue;
            }
            // DNS only for a scope with no explicit node list and no group.
            if (null === $addresses && NetworkScopes::needsAddresses($scope)) {
                $addresses = NetworkScopes::addressesByNode($manager->storageNodes());
            }
            $ids = array_merge($ids, NetworkScopes::siteNodeIDs($scope, (array)$addresses));
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ([] === $ids) {
            return [];
        }
        // One query for every field. A failed read throws inside nodeRows(),
        // so the pass ends with no writes instead of acting on a half-read
        // node. A node deleted since the scope list was read has no row and
        // is not probed.
        $rows = SiteBootFiles::nodeRows($ids);
        $byID = [];
        foreach ($rows as $row) {
            $byID[(int)$row['id']] = $row;
        }
        $nodes = [];
        foreach ($ids as $id) {
            if (!isset($byID[$id])) {
                continue;
            }
            $row = $byID[$id];
            $nodes[] = [
                'id' => $id,
                'ip' => (string)$row['ip'],
                'webroot' => (string)$row['webroot'],
                'enabled' => (int)$row['enabled'],
                'serveHttps' => (int)$row['serveHttps'],
                'tlsPin' => (string)$row['tlsPin'],
            ];
        }
        return $nodes;
    }

    /**
     * One GET, hashed as it streams. Never throws.
     *
     * @param string $url  the URL
     * @param array  $opts curlOptions() output; 'maxsize' is read from
     *                     CURLOPT_MAXFILESIZE
     *
     * @return array status (0 on a transport error), sha, etag, error
     */
    private static function _fetch(string $url, array $opts): array
    {
        $out = ['status' => 0, 'sha' => '', 'etag' => '', 'error' => ''];
        $ch = curl_init($url);
        if (false === $ch) {
            $out['error'] = 'curl_init failed';
            return $out;
        }
        $hash = hash_init('sha256');
        $total = 0;
        $limit = (int)($opts[CURLOPT_MAXFILESIZE] ?? 0);
        $status = 0;
        $opts[CURLOPT_HEADERFUNCTION] = function ($c, $line) use (&$out) {
            if (0 === stripos($line, 'etag:')) {
                $out['etag'] = substr(trim(substr($line, 5)), 0, 128);
            }
            return strlen($line);
        };
        // Only a 200 body is hashed. A longer body than the cap stops the
        // transfer: MAXFILESIZE needs a Content-Length, a chunked body has none.
        $opts[CURLOPT_WRITEFUNCTION] = function ($c, $chunk) use (&$total, $limit, $hash, &$status) {
            if (0 === $status) {
                $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            }
            if (200 !== $status) {
                return strlen($chunk);
            }
            $total += strlen($chunk);
            if ($limit > 0 && $total > $limit) {
                return 0;
            }
            hash_update($hash, $chunk);
            return strlen($chunk);
        };
        curl_setopt_array($ch, $opts);
        curl_exec($ch);
        $out['status'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (0 !== curl_errno($ch)) {
            $out['status'] = 0;
            $out['error'] = curl_error($ch);
        } elseif (200 === $out['status']) {
            $out['sha'] = hash_final($hash);
        }
        curl_close($ch);
        return $out;
    }

    /**
     * Probes one scheme of one file on one node.
     *
     * @param array    $io      the seams
     * @param array    $node    the node
     * @param string   $name    the file
     * @param array    $want    this server's sha and size
     * @param array    $row     the stored row, or []
     * @param bool     $https   the scheme
     * @param string   $ca      the published root file
     * @param string   $capath  an empty directory for CURLOPT_CAPATH
     *
     * @return array ok (flag), sha ('' when no body), etag, skip (a 304 that
     *               proves nothing: the scheme is not proven this pass), why
     */
    private static function _probeOne(
        array $io,
        array $node,
        string $name,
        array $want,
        array $row,
        bool $https,
        string $ca,
        string $capath
    ): array {
        $base = SiteBootFiles::nodeBase(
            $https ? 'https' : 'http',
            (string)$node['ip'],
            (string)$node['webroot']
        );
        if (null === $base) {
            return ['ok' => 0, 'sha' => '', 'etag' => '', 'skip' => false, 'why' => 'no usable URL'];
        }
        if ($https && '' === $capath) {
            return ['ok' => 0, 'sha' => '', 'etag' => '', 'skip' => false, 'why' => 'no empty CA directory'];
        }
        $flag = $https ? 'bfnHttps' : 'bfnHttp';
        $tag = $https ? 'bfnETagHttps' : 'bfnETagHttp';
        // The ETag goes out only when the stored hash is this server's and
        // the flag was set: a 304 then confirms bytes already proven equal.
        $etag = '';
        if (1 === (int)($row[$flag] ?? 0)
            && ($row['bfnSHA256'] ?? '') === $want['sha']
        ) {
            $etag = (string)($row[$tag] ?? '');
        }
        // The URL a client fetches (SiteBootFiles::nodeBase), so the probe
        // proves the file at that URL and no other.
        // A name that is neither a plain file nor a WinPE media file has no
        // path, and nothing is fetched.
        $path = SiteBootFiles::urlPath($name);
        if (null === $path) {
            return ['ok' => 0, 'sha' => '', 'etag' => '', 'skip' => false, 'why' => 'no usable URL'];
        }
        $url = $base . $path;
        $opts = self::curlOptions(
            $https,
            (string)$node['tlsPin'],
            $ca,
            (int)$want['size'],
            $etag,
            $capath
        );
        $res = $io['fetch']($url, $opts);
        $status = (int)($res['status'] ?? 0);
        if (304 === $status) {
            if ('' !== $etag) {
                return ['ok' => 1, 'sha' => $want['sha'], 'etag' => $etag, 'skip' => false, 'why' => ''];
            }
            // No ETag was sent, so a 304 proves nothing: record nothing.
            return ['ok' => 0, 'sha' => '', 'etag' => '', 'skip' => true, 'why' => 'unexpected 304'];
        }
        if (200 !== $status) {
            $why = '' !== (string)($res['error'] ?? '')
                ? (string)$res['error']
                : 'HTTP ' . $status;
            return ['ok' => 0, 'sha' => '', 'etag' => '', 'skip' => false, 'why' => $why];
        }
        $sha = (string)($res['sha'] ?? '');
        if ($sha !== $want['sha']) {
            return ['ok' => 0, 'sha' => $sha, 'etag' => '', 'skip' => false, 'why' => 'SHA-256 differs'];
        }
        return ['ok' => 1, 'sha' => $sha, 'etag' => (string)($res['etag'] ?? ''), 'skip' => false, 'why' => ''];
    }

    /**
     * One verification pass.
     *
     * A failed read of the switch, the wanted set, the nodes or the stored
     * rows ends the pass with no writes: an empty answer from a broken read
     * would delete rows that boots still trust. A failed write skips that
     * node for the pass (a node deleted mid-pass fails its foreign key).
     *
     * @param callable $say the log writer
     * @param array    $io  seams that replace the defaults: switch, wanted,
     *                      nodes, held, isLocal, ca, capath, capathDone, fetch,
     *                      record, delete
     *
     * @return array idle (reason or ''), failed, nodes, files, ready
     */
    public static function probe(callable $say, array $io = []): array
    {
        $io += self::_io();
        $counts = ['idle' => '', 'failed' => 0, 'nodes' => 0, 'files' => 0, 'ready' => 0];
        // The probe writes the proof rows: the main server only (#2999).
        if (!FOGService::isMainServer()) {
            $counts['idle'] = _('The boot file probe runs on the main server only');
            return $counts;
        }
        try {
            if (!$io['switch']()) {
                $counts['idle'] = _('No network scope serves boot files from its site nodes');
                return $counts;
            }
            $wanted = (array)$io['wanted']();
            $nodes = (array)$io['nodes']();
            $held = (array)$io['held']();
        } catch (\Throwable $e) {
            $counts['failed']++;
            $say(sprintf('%s: %s', _('The boot file check could not read its data'), $e->getMessage()));
            return $counts;
        }
        // One entry per eligible node: enabled, an IP literal, not this
        // machine. A node in two scopes is one set of rows.
        $eligible = [];
        foreach ($nodes as $node) {
            $id = (int)$node['id'];
            $ip = (string)$node['ip'];
            if (isset($eligible[$id])
                || 1 !== (int)$node['enabled']
                || false === filter_var($ip, FILTER_VALIDATE_IP)
                || $io['isLocal']($ip)
            ) {
                continue;
            }
            $eligible[$id] = $node;
        }
        $rows = [];
        foreach ($held as $row) {
            $rows[(int)$row['bfnNodeID']][(string)$row['bfnName']] = $row;
        }
        // Rows for a node or file no longer wanted go.
        foreach ($rows as $nodeID => $byName) {
            foreach (array_keys($byName) as $name) {
                if (isset($eligible[$nodeID]) && isset($wanted[$name])) {
                    continue;
                }
                try {
                    $io['delete']((int)$nodeID, (string)$name);
                } catch (\Throwable $e) {
                    $say(sprintf('%s: %s', _('Cannot remove a boot file row'), $e->getMessage()));
                }
            }
        }
        $ca = (string)$io['ca']();
        $caOk = '' !== $ca && is_readable($ca);
        // The CA directory exists for this pass only, and only when a node
        // will get an https request. It is removed on every way out.
        $needHttps = false;
        foreach ($eligible as $node) {
            $needHttps = $needHttps || (
                1 === (int)$node['serveHttps']
                && FosTlsPin::isPin((string)$node['tlsPin'])
                && $caOk
            );
        }
        $capath = $needHttps ? (string)$io['capath']() : '';
        try {
            return self::_verify($say, $io, $counts, $eligible, $rows, $wanted, $ca, $caOk, $capath);
        } finally {
            if ('' !== $capath) {
                $io['capathDone']($capath);
            }
        }
    }

    /**
     * The probing half of a pass, once the data is read and stale rows are
     * gone.
     *
     * @param callable $say      the log writer
     * @param array    $io       the seams
     * @param array    $counts   the counters
     * @param array    $eligible the nodes to probe, by id
     * @param array    $rows     the stored rows, by node and file
     * @param array    $wanted   the files in use
     * @param string   $ca       the published root file
     * @param bool     $caOk     the root file is readable
     * @param string   $capath   the CA directory of this pass, or ''
     *
     * @return array the counters
     */
    private static function _verify(
        callable $say,
        array $io,
        array $counts,
        array $eligible,
        array $rows,
        array $wanted,
        string $ca,
        bool $caOk,
        string $capath
    ): array {
        foreach ($eligible as $nodeID => $node) {
            $counts['nodes']++;
            $httpsOk = 1 === (int)$node['serveHttps']
                && FosTlsPin::isPin((string)$node['tlsPin'])
                && $caOk;
            foreach ($wanted as $name => $want) {
                $counts['files']++;
                $row = $rows[$nodeID][$name] ?? [];
                $http = self::_probeOne($io, $node, $name, $want, $row, false, $ca, $capath);
                $https = $httpsOk
                    ? self::_probeOne($io, $node, $name, $want, $row, true, $ca, $capath)
                    : ['ok' => 0, 'sha' => '', 'etag' => '', 'skip' => false, 'why' => 'HTTPS not available for this node'];
                foreach ([['http', $http], ['https', $https]] as $pair) {
                    $state = $pair[1]['ok'] ? 'ready' : 'not ready ' . $pair[1]['why'];
                    // One whole-phrase msgid per state, so a translation can
                    // reorder the words.
                    self::_noteOnce(
                        $say,
                        $nodeID . '/' . $name . '/' . $pair[0],
                        $state,
                        $pair[1]['ok']
                            ? sprintf(
                                _('Node %1$s: %2$s over %3$s is ready'),
                                $node['ip'],
                                $name,
                                $pair[0]
                            )
                            : sprintf(
                                _('Node %1$s: %2$s over %3$s is not ready (%4$s)'),
                                $node['ip'],
                                $name,
                                $pair[0],
                                $pair[1]['why']
                            )
                    );
                }
                if ($http['skip'] && $https['skip']) {
                    continue;
                }
                // The stored hash is the one a body produced, preferring a
                // mismatch so a wrong copy stays visible; with no body it keeps
                // the stored value.
                $sha = '';
                foreach ([$http, $https] as $r) {
                    if ('' !== $r['sha'] && ('' === $sha || $r['sha'] !== $want['sha'])) {
                        $sha = $r['sha'];
                    }
                }
                if ('' === $sha) {
                    $sha = (string)($row['bfnSHA256'] ?? '');
                }
                // A scheme whose 304 proved nothing (no If-None-Match went
                // out) is not proven this pass. Its flag is 0, never the
                // stored one: the row's check time and hash are new, and a
                // kept flag would claim a proof the master did not make.
                // The pin is the one the https check passed with, and only
                // an https success carries one.
                try {
                    $io['record'](
                        (int)$nodeID,
                        (string)$name,
                        $sha,
                        $http['skip'] ? 0 : $http['ok'],
                        $https['skip'] ? 0 : $https['ok'],
                        $http['skip'] ? '' : $http['etag'],
                        $https['skip'] ? '' : $https['etag'],
                        !$https['skip'] && $https['ok'] ? (string)$node['tlsPin'] : ''
                    );
                } catch (\Throwable $e) {
                    $counts['failed']++;
                    self::_noteOnce(
                        $say,
                        $nodeID . '/write',
                        $e->getMessage(),
                        sprintf('node %s: %s', $node['ip'], $e->getMessage())
                    );
                    // Skip the node's remaining files for this pass.
                    continue 2;
                }
                if ($http['ok'] && !$http['skip']) {
                    $counts['ready']++;
                }
            }
        }
        return $counts;
    }
}
