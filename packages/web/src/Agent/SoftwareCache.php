<?php
/**
 * This server's cache of WinGet installers, and the status of each entry.
 *
 * PHP version 7.4+
 *
 * @category SoftwareCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Net\ContentToken;
use FOG\Net\NetworkScopes;
use FOG\Router\Route;
use FOG\Service\AgentReleaseSync;
use FOG\Service\NodeWrites;

/**
 * The WinGet installer cache (FOGProject/fogproject#2236).
 *
 * A software entry with swCache set gets one softwareCache row. A pass
 * (sync()) follows the WinGet source's chain of hashes: the index (source2.msix)
 * pins versionData, versionData pins the manifest, and the manifest pins each
 * installer. Every step is verified before the next is trusted. The pure
 * static functions carry every decision; sync() does the I/O.
 *
 * Downloads, the index and the manifests live in the work directory, which
 * no vhost serves. Only an installer whose SHA-256 matched is renamed into
 * the store, which the web tier serves over plain HTTP, unauthenticated.
 * That is safe because a host never trusts the file: it gets the manifest,
 * with each InstallerSha256, over its authenticated channel (payloadFor()),
 * and winget refuses a file that does not match. A failed pass keeps the
 * last good files; prune removes only what no manifest on disk references.
 *
 * @category SoftwareCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SoftwareCache extends FOGBase
{
    /**
     * The first four bytes of a WinGet MSZIP file.
     *
     * @var string
     */
    const MSZIP_MAGIC = "\x0a\x51\xe5\xc0";

    /**
     * The CDN every index, versionData and manifest file comes from.
     *
     * @var string
     */
    const CDN = 'https://cdn.winget.microsoft.com/cache/';

    /**
     * The file extensions a cached installer keeps. Anything else is stored
     * with none, so a script type can never be named into the store.
     *
     * @var array
     */
    const EXTENSIONS = ['exe', 'msi', 'msix', 'msixbundle', 'appx', 'appxbundle', 'zip'];

    /**
     * The free space a pass needs on the store's disk before it starts each
     * new download. The store sits under FOG_BASE_DIR, usually the root disk
     * that also holds the database, so caching stops near this floor. One
     * download can still take the disk below it by that file's size.
     *
     * @var int
     */
    const MIN_FREE_BYTES = 5368709120;

    /**
     * The state of a softwareCacheNodes row whose node holds every installer
     * of the manifest named in the row, and served one back whole.
     *
     * @var string
     */
    const NODE_HELD = 'held';

    /**
     * The state of a softwareCacheNodes row whose last pass did not finish.
     *
     * @var string
     */
    const NODE_FAILED = 'failed';

    /**
     * The name of a stored installer: a SHA-256 and, at most, one extension
     * from EXTENSIONS. The one pattern for every check of a store name.
     *
     * @return string a PCRE
     */
    private static function _installerNamePattern()
    {
        return '/^[0-9a-f]{64}(\.(' . implode('|', self::EXTENSIONS) . '))?$/';
    }

    /**
     * Is serving the cache from storage nodes on? FOG_SOFTWARECACHE_NODES is
     * 0 by default, and a missing row is off.
     *
     * @return bool
     */
    private static function _nodesOn()
    {
        return 1 === (int)self::getSetting('FOG_SOFTWARECACHE_NODES');
    }

    /**
     * Reads rows, and refuses a failed read. PDODB::get() answers an empty
     * set after a failed query, so an empty answer alone is not "no rows":
     * a caller that prunes on it would delete everything. ->error is what
     * records the failure (FOGBase::getSetting() reads it the same way).
     *
     * @param string $sql    the statement
     * @param array  $params the named values
     *
     * @throws \RuntimeException when the read failed
     *
     * @return array the rows
     */
    private static function _read($sql, array $params = [])
    {
        $rows = self::$DB->query($sql, [], $params)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || !empty(self::$DB->error)) {
            throw new \RuntimeException(_('A database read failed'));
        }
        return $rows;
    }

    /**
     * Writes, and refuses a failed write. PDODB::query() answers itself on
     * failure and sets ->error.
     *
     * @param string $sql    the statement
     * @param array  $params the named values
     *
     * @throws \RuntimeException when the write failed
     *
     * @return bool true: a failed write throws
     */
    private static function _write($sql, array $params = []): bool
    {
        self::$DB->query($sql, [], $params);
        if (!empty(self::$DB->error)) {
            throw new \RuntimeException(_('A database write failed'));
        }
        return true;
    }

    /**
     * Writes the softwareCacheNodes row of one node, with the database
     * server's UTC_TIMESTAMP(), the clock the holder query compares with. The
     * main server's write: a storage node asks for it through the node report
     * (NodeReportOps, #2988).
     *
     * @param int    $id      The software id.
     * @param int    $nodeID  The node.
     * @param string $sha     The manifest hash.
     * @param string $state   The state.
     * @param string $message The reason.
     *
     * @return bool true when it was written
     */
    public static function recordNode(int $id, int $nodeID, string $sha, string $state, string $message): bool
    {
        return self::_write(
            'INSERT INTO `softwareCacheNodes` (`scnSoftwareID`,`scnNodeID`,'
            . '`scnManifestSHA256`,`scnState`,`scnMessage`,`scnCheckedAt`) '
            . 'VALUES (:id,:node,:sha,:state,:msg,UTC_TIMESTAMP()) '
            . 'ON DUPLICATE KEY UPDATE '
            . '`scnManifestSHA256`=VALUES(`scnManifestSHA256`),'
            . '`scnState`=VALUES(`scnState`),`scnMessage`=VALUES(`scnMessage`),'
            . '`scnCheckedAt`=VALUES(`scnCheckedAt`)',
            [
                ':id' => $id,
                ':node' => $nodeID,
                ':sha' => $sha,
                ':state' => $state,
                ':msg' => mb_substr($message, 0, 255)
            ]
        );
    }

    /**
     * Keeps a held row fresh; writes nothing else.
     *
     * @param int    $id     The software id.
     * @param int    $nodeID The node.
     * @param string $sha    The manifest hash the row must hold.
     *
     * @return bool true when it was written
     */
    public static function restampNode(int $id, int $nodeID, string $sha): bool
    {
        return self::_write(
            'UPDATE `softwareCacheNodes` SET `scnCheckedAt`=UTC_TIMESTAMP() '
            . 'WHERE `scnSoftwareID`=:id AND `scnNodeID`=:node AND '
            . '`scnManifestSHA256`=:sha AND `scnState`=:state',
            [
                ':id' => $id,
                ':node' => $nodeID,
                ':sha' => $sha,
                ':state' => self::NODE_HELD
            ]
        );
    }

    /**
     * Decodes a WinGet MSZIP file (versionData.mszyml).
     *
     * Layout: 4 bytes of magic, a u32 this code ignores, a u64 LE total
     * uncompressed size, then blocks of a u64 LE uncompressed size, a u32 LE
     * compressed size (it counts the 2-byte "CK" marker) and "CK" plus raw
     * deflate data. Every file seen has one block. A second block needs the
     * deflate dictionary chained from the first, which is not verified, so a
     * file with more than one block is refused rather than guessed at.
     *
     * @param string $bytes the file bytes
     *
     * @throws \RuntimeException when the file is not a single-block MSZIP
     *
     * @return string the decoded text
     */
    public static function mszipDecode($bytes)
    {
        $bytes = (string)$bytes;
        if (strlen($bytes) < 30 || self::MSZIP_MAGIC !== substr($bytes, 0, 4)) {
            throw new \RuntimeException(_('Not a WinGet MSZIP file'));
        }
        $total = unpack('P', substr($bytes, 8, 8))[1];
        $size = unpack('P', substr($bytes, 16, 8))[1];
        $csize = unpack('V', substr($bytes, 24, 4))[1];
        if ('CK' !== substr($bytes, 28, 2) || $csize < 2) {
            throw new \RuntimeException(_('Not a WinGet MSZIP file'));
        }
        if ($size !== $total || 28 + $csize !== strlen($bytes)) {
            throw new \RuntimeException(_('multi-block MSZIP not supported'));
        }
        $out = @gzinflate(substr($bytes, 30, $csize - 2));
        if (false === $out || strlen($out) !== $total) {
            throw new \RuntimeException(_('The MSZIP data does not inflate to its stated size'));
        }
        return $out;
    }

    /**
     * Strips surrounding whitespace and one pair of quotes from a YAML
     * scalar.
     *
     * @param string $value the raw value
     *
     * @return string
     */
    private static function _scalar($value)
    {
        $value = trim((string)$value);
        if (strlen($value) >= 2
            && ('"' === $value[0] || "'" === $value[0])
            && substr($value, -1) === $value[0]
        ) {
            $value = substr($value, 1, -1);
        }
        return $value;
    }

    /**
     * Reads the decoded versionData text: a list of versions, each with the
     * path of its manifest and that manifest's SHA-256.
     *
     * @param string $yaml the decoded versionData
     *
     * @throws \RuntimeException when there is no entry, or one is incomplete
     *
     * @return array [['version' => , 'path' => , 'sha256' => ], ...] in file order
     */
    public static function parseVersionData($yaml)
    {
        $out = [];
        $cur = null;
        $keys = ['v' => 'version', 'rP' => 'path', 's256H' => 'sha256'];
        foreach (preg_split('/\r\n|\n|\r/', (string)$yaml) as $line) {
            if (!preg_match('/^\s*(- )?(v|rP|s256H):\s*(.*)$/', $line, $m)) {
                continue;
            }
            if ('' !== $m[1] && 'v' === $m[2]) {
                if (null !== $cur) {
                    $out[] = $cur;
                }
                $cur = [];
            }
            if (null === $cur) {
                continue;
            }
            $cur[$keys[$m[2]]] = self::_scalar($m[3]);
        }
        if (null !== $cur) {
            $out[] = $cur;
        }
        if (empty($out)) {
            throw new \RuntimeException(_('The version data lists no version'));
        }
        foreach ($out as &$row) {
            // The path is joined to the CDN base, so it must stay under it.
            if (!isset($row['version'], $row['path'], $row['sha256'])
                || '' === $row['version']
                || !preg_match('#^[A-Za-z0-9._/-]+$#', $row['path'])
                || false !== strpos($row['path'], '..')
                || !preg_match('/^[0-9a-fA-F]{64}$/', $row['sha256'])
            ) {
                throw new \RuntimeException(_('The version data has an incomplete entry'));
            }
            $row['sha256'] = strtolower($row['sha256']);
            $row = [
                'version' => $row['version'],
                'path' => $row['path'],
                'sha256' => $row['sha256']
            ];
        }
        unset($row);
        return $out;
    }

    /**
     * The row for the wanted version.
     *
     * @param array  $versions parseVersionData() rows
     * @param string $wanted   the entry's version; '' or 'latest' = the latest
     * @param string $latest   the index's latest_version
     *
     * @return array|null the row, or null when the version is absent
     */
    public static function pickVersion(array $versions, $wanted, $latest)
    {
        $wanted = trim((string)$wanted);
        $want = ('' === $wanted || 'latest' === strtolower($wanted))
            ? (string)$latest
            : $wanted;
        foreach ($versions as $row) {
            if ((string)$row['version'] === $want) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Where a package's versionData file is, under the CDN base.
     *
     * @param string $id      the package identifier
     * @param string $hashHex the index hash of the file, in hex
     *
     * @throws \InvalidArgumentException when either is not safe to put in a URL
     *
     * @return string
     */
    public static function versionDataPath($id, $hashHex)
    {
        $hashHex = strtolower((string)$hashHex);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', (string)$id)
            || '.' === $id[0]
            || !preg_match('/^[0-9a-f]{8,}$/', $hashHex)
        ) {
            throw new \InvalidArgumentException(_('Not a WinGet package identifier'));
        }
        return sprintf('packages/%s/%s/versionData.mszyml', $id, substr($hashHex, 0, 8));
    }

    /**
     * Pairs every InstallerUrl in a manifest with its InstallerSha256.
     *
     * The two are sibling keys of one item in the Installers list, so they
     * are paired by item, whichever comes first.
     *
     * @param string $manifest the manifest text
     *
     * @throws \RuntimeException when a URL has no valid SHA-256
     *
     * @return array [['url' => , 'sha256' => lowercase], ...] in file order
     */
    public static function parseInstallers($manifest)
    {
        $keyIndent = null;
        $out = [];
        $cur = ['url' => null, 'sha' => null];
        foreach (preg_split('/\r\n|\n|\r/', (string)$manifest) as $line) {
            if (!preg_match('/^( *)(- )?(.*)$/', $line, $m)) {
                continue;
            }
            $indent = strlen($m[1]);
            // A new list item ends the pair being read.
            if (null !== $keyIndent && '' !== $m[2] && $indent === $keyIndent - 2) {
                self::_addPair($out, $cur);
                $cur = ['url' => null, 'sha' => null];
            }
            $at = $indent + ('' !== $m[2] ? 2 : 0);
            if (!preg_match('/^(InstallerUrl|InstallerSha256):\s*(.*)$/', $m[3], $k)) {
                continue;
            }
            if (null === $keyIndent) {
                $keyIndent = $at;
            }
            if ($at !== $keyIndent) {
                continue;
            }
            $cur['InstallerUrl' === $k[1] ? 'url' : 'sha'] = self::_scalar($k[2]);
        }
        self::_addPair($out, $cur);
        return $out;
    }

    /**
     * Adds one installer item to the list, when it has a URL.
     *
     * @param array $out the list
     * @param array $cur ['url' => string|null, 'sha' => string|null]
     *
     * @throws \RuntimeException when the URL has no valid SHA-256
     *
     * @return void
     */
    private static function _addPair(array &$out, array $cur)
    {
        if (null === $cur['url']) {
            return;
        }
        if (null === $cur['sha'] || !preg_match('/^[0-9a-fA-F]{64}$/', $cur['sha'])) {
            throw new \RuntimeException(
                sprintf('%s: %s', _('The manifest has no valid SHA-256 for'), $cur['url'])
            );
        }
        $out[] = ['url' => $cur['url'], 'sha256' => strtolower($cur['sha'])];
    }

    /**
     * Does the manifest have package dependencies?
     *
     * @param string $manifest the manifest text
     *
     * @return bool true for a Dependencies key that holds PackageDependencies
     */
    public static function hasDependencies($manifest)
    {
        $depth = null;
        foreach (preg_split('/\r\n|\n|\r/', (string)$manifest) as $line) {
            if (!preg_match('/^( *)(.*)$/', $line, $m) || '' === trim($m[2])) {
                continue;
            }
            $indent = strlen($m[1]);
            if (null !== $depth && $indent <= $depth) {
                $depth = null;
            }
            if (null === $depth && preg_match('/^Dependencies:\s*$/', $m[2])) {
                $depth = $indent;
                continue;
            }
            if (null !== $depth && preg_match('/^PackageDependencies:/', $m[2])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The file name a cached installer is stored under.
     *
     * @param string $url    the installer's origin URL
     * @param string $sha256 its SHA-256
     *
     * @return string the hash, plus the URL's file extension when it is on
     *                the EXTENSIONS list
     */
    public static function cachedName($url, $sha256)
    {
        $name = strtolower((string)$sha256);
        $path = (string)parse_url((string)$url, PHP_URL_PATH);
        $ext = strtolower(pathinfo(basename($path), PATHINFO_EXTENSION));
        if (in_array($ext, self::EXTENSIONS, true)) {
            $name .= '.' . $ext;
        }
        return $name;
    }

    /**
     * The manifest with every InstallerUrl pointing at this server. Every
     * other byte is kept, line endings included, so winget reads the same
     * InstallerSha256 and the agent can verify it.
     *
     * @param string $manifest the manifest text
     * @param string $baseUrl  the URL of the store, ending in a slash
     *
     * @return string
     */
    public static function rewriteManifest($manifest, $baseUrl)
    {
        $pairs = self::parseInstallers($manifest);
        $i = 0;
        $lines = explode("\n", (string)$manifest);
        foreach ($lines as &$line) {
            if (!preg_match('/^( *(?:- )?InstallerUrl:[ \t]*)(.*?)(\r?)$/', $line, $m)) {
                continue;
            }
            // parseInstallers() saw this line too, in the same order.
            $pair = $pairs[$i++];
            $line = $m[1] . $baseUrl . self::cachedName($pair['url'], $pair['sha256']) . $m[3];
        }
        unset($line);
        return implode("\n", $lines);
    }

    /**
     * Where a host fetches cached installers: this server's own address,
     * over plain HTTP (the store is served unauthenticated; the agent checks
     * every file against the InstallerSha256 it got over its own channel).
     *
     * @param string $host the FOG_WEB_HOST setting
     * @param string $root the FOG_WEB_ROOT setting, in any slash form
     *
     * @return string the URL of the store, ending in a slash
     */
    public static function baseUrl($host, $root)
    {
        $root = trim((string)$root, '/');
        // An IPv6 literal is bracketed, as it is the host part of a URL.
        return 'http://' . self::urlHost($host) . '/'
            . ('' === $root ? '' : $root . '/') . 'softwarecache/';
    }

    /**
     * Where a host fetches cached installers from a storage node: the
     * node's own address over plain HTTP, as baseUrl() does for this server.
     * An empty node web root takes FOG_WEB_ROOT, then 'fog' (the rule the
     * node's own content URL follows).
     *
     * @param string $host    the node's address
     * @param string $webroot the node's web root, in any slash form
     *
     * @return string the URL of the node's store, ending in a slash
     */
    public static function nodeBaseUrl($host, $webroot)
    {
        return ContentToken::serviceUrl(
            'http',
            trim((string)$host),
            (string)$webroot,
            'softwarecache/'
        );
    }

    /**
     * The storage nodes this host may fetch cached installers from.
     *
     * Empty when the switch FOG_SOFTWARECACHE_NODES is off (its default) or
     * the host's address is unknown. Otherwise the site nodes of the
     * network scope that holds the address, as NetworkScopes::siteNodesFor()
     * has them (valid, enabled, with an address, not this machine).
     *
     * @param string $ip the host's address
     * @param array  $io seams: switch (a bool), siteNodeIDs, node, isLocal
     * @param Host|null $Host the host when known: its site scope pin wins
     *                        over its address (#2959)
     *
     * @return array [nodeID => the node's store URL], ascending by id
     */
    public static function nodeCandidates(
        string $ip,
        array $io = [],
        ?Host $Host = null
    ): array {
        $io += [
            'switch' => function (): bool {
                return self::_nodesOn();
            },
        ];
        if ('' === trim($ip) || !$io['switch']()) {
            return [];
        }
        $out = [];
        $nodeIo = array_intersect_key(
            $io,
            array_flip(['siteNodeIDs', 'node', 'isLocal'])
        );
        $nodes = NetworkScopes::siteNodesForHost($Host, $ip, $nodeIo);
        foreach ($nodes as $id => $node) {
            $out[(int)$id] = self::nodeBaseUrl(
                (string)$node->get('ip'),
                (string)$node->get('webroot')
            );
        }
        ksort($out);
        return $out;
    }

    /**
     * The lowest node id among the candidates that holds the current
     * manifest and proved it recently.
     *
     * A row counts when its state is 'held', it carries this manifest's
     * SHA-256, and its check is no older than three sync intervals. The
     * node re-stamps its rows every pass, so a node that stopped syncing
     * ages out and the host falls back to this server.
     *
     * Both clocks are the database server's own: the node writes
     * scnCheckedAt with UTC_TIMESTAMP() and this compares with it, so a node
     * and a main server in different zones or with different clocks agree.
     *
     * @param int    $softwareID the entry
     * @param string $sha        the SHA-256 of the manifest text this server holds
     * @param array  $nodeIDs    the candidate node ids
     *
     * @return int|null the node id, or null for none or a failed query
     */
    private static function _holder(int $softwareID, string $sha, array $nodeIDs): ?int
    {
        $nodeIDs = array_values(array_map('intval', $nodeIDs));
        if ([] === $nodeIDs) {
            return null;
        }
        $window = 3 * max(
            1,
            (int)(self::getSetting('AGENTRELEASESYNCSLEEPTIME') ?: AgentReleaseSync::SLEEP_DEFAULT)
        );
        $marks = [];
        $params = [
            ':id' => $softwareID,
            ':sha' => $sha,
            ':state' => self::NODE_HELD,
            ':win' => $window
        ];
        foreach ($nodeIDs as $i => $nodeID) {
            $marks[] = ':n' . $i;
            $params[':n' . $i] = $nodeID;
        }
        $rows = self::_read(
            'SELECT `scnNodeID` FROM `softwareCacheNodes` '
            . 'WHERE `scnSoftwareID`=:id AND `scnManifestSHA256`=:sha '
            . 'AND `scnState`=:state '
            . 'AND `scnCheckedAt` >= UTC_TIMESTAMP() - INTERVAL :win SECOND '
            . 'AND `scnNodeID` IN (' . implode(',', $marks) . ') '
            . 'ORDER BY `scnNodeID` LIMIT 1',
            $params
        );
        return isset($rows[0]['scnNodeID']) ? (int)$rows[0]['scnNodeID'] : null;
    }

    /**
     * Does the cache row let a host have the manifest of this entry?
     *
     * The row must hold a cached version (scCachedAt set) of the entry's
     * own package, and that version must satisfy the entry: the entry's
     * version is '' or 'latest', or it is that exact version. A 'failed'
     * row that still holds one stays ready, WITH a warning: one failed pass
     * (the index unreachable, say) keeps the last good manifest and its
     * files, so hosts keep installing from the cache, and the warning tells
     * each host its copy may be out of date rather than letting it sit on
     * an old version silently. A failed pass never rewrites scPackage, so
     * after the admin changes the package the held manifest no longer
     * matches and is not served. Anything else is "pending", with the
     * message the admin reads.
     *
     * @param array      $entry the entry: 'package' and 'version'
     * @param array|null $row   statusFor() of the entry
     *
     * @return array ['ready' => bool, 'message' => string]
     */
    public static function cacheDecision(array $entry, $row)
    {
        $pending = _('Waiting for the FOG server to cache this package');
        if (!is_array($row)) {
            return ['ready' => false, 'message' => $pending];
        }
        $want = trim((string)($entry['version'] ?? ''));
        $any = '' === $want || 'latest' === strtolower($want);
        $held = self::holdsVersion($row)
            && trim((string)($entry['package'] ?? '')) === (string)($row['scPackage'] ?? '');
        $message = 'failed' === ($row['scState'] ?? '')
            ? trim((string)($row['scMessage'] ?? ''))
            : '';
        if ($held && ($any || $want === (string)$row['scVersion'])) {
            return [
                'ready' => true,
                'message' => '' === $message ? '' : sprintf(
                    _('The FOG server could not check for a newer version, so this is the last version it cached: %s'),
                    $message
                )
            ];
        }
        return ['ready' => false, 'message' => '' === $message ? $pending : $message];
    }

    /**
     * Does a softwareCache row hold a cached version? A pass that never
     * succeeded leaves scVersion '' and scCachedAt NULL.
     *
     * @param array $row statusFor() of an entry
     *
     * @return bool
     */
    public static function holdsVersion(array $row)
    {
        return '' !== (string)($row['scVersion'] ?? '')
            && null !== ($row['scCachedAt'] ?? null);
    }

    /**
     * Is this Source the public WinGet source, the only one the cache reads?
     * The cache looks a package up in Microsoft's public index, so an entry
     * on a private source could match a different public package of the
     * same id. Such an entry keeps its own source path, uncached.
     *
     * @param string $source the entry's Source field
     *
     * @return bool
     */
    public static function isPublicSource($source)
    {
        $source = strtolower(trim((string)$source));
        return '' === $source || 'winget' === $source;
    }

    /**
     * Why a WinGet entry with its cache box checked is never cached, or ''.
     * The edit page shows it in place of a stale row's state.
     *
     * @param string $backend     The entry's backend.
     * @param string $source      The entry's source.
     * @param mixed  $syncEnabled AGENTRELEASESYNCGLOBALENABLED. The cache
     *                            pass runs inside that service, so the cache
     *                            stops with it.
     *
     * @return string
     */
    public static function blockedReason($backend, $source, $syncEnabled)
    {
        if ('winget' !== $backend) {
            return '';
        }
        if (!self::isPublicSource($source)) {
            return _('Not cached: the cache reads only the public winget source.');
        }
        if ((int)$syncEnabled < 1) {
            return _(
                'Not cached: the FOG Agent Release Sync service fills the cache, '
                . 'and it is turned off (AGENTRELEASESYNCGLOBALENABLED).'
            );
        }
        return '';
    }

    /**
     * The 'cache' key SoftwareSet::desired() puts on an entry, or null for
     * none: only a WinGet entry on the public source with its cache on
     * carries one.
     *
     * @param array $entry      the entry: 'backend', 'id', 'package', 'version', 'source'
     * @param mixed $cacheOn    the entry's cache flag
     * @param array $candidates nodeCandidates() of the host
     *
     * @return array|null payloadFor(), or null
     */
    public static function entryCache(array $entry, $cacheOn, array $candidates = [])
    {
        if ('winget' !== ($entry['backend'] ?? '')
            || !$cacheOn
            || !self::isPublicSource($entry['source'] ?? '')
        ) {
            return null;
        }
        return self::payloadFor($entry, $candidates);
    }

    /**
     * The 'cache' payload of one software entry for the agent.
     *
     * The installers come from the lowest-numbered candidate node that holds
     * this manifest (a fresh 'held' row with its SHA-256), else from this
     * server. A host with no candidates gets this server, as before.
     *
     * @param array $entry      the entry: 'id', 'package', 'version'
     * @param array $candidates nodeCandidates() of the host
     * @param array $io         seams: holder (softwareID, manifest SHA-256,
     *                          candidate ids to a node id or null)
     *
     * @return array ['manifest' => text], ['manifest' => text, 'message' =>
     *               the stale-cache warning], or ['manifest' => '', 'message' => why]
     */
    public static function payloadFor(array $entry, array $candidates = [], array $io = [])
    {
        $decision = self::cacheDecision($entry, self::statusFor($entry['id']));
        if ($decision['ready']) {
            $text = @file_get_contents(self::manifestFile((int)$entry['id']));
            if (is_string($text) && '' !== $text) {
                list($host, $root) = self::getSetting(['FOG_WEB_HOST', 'FOG_WEB_ROOT']);
                $base = self::baseUrl($host, $root);
                if ([] !== $candidates) {
                    $io += [
                        'holder' => function (int $id, string $sha, array $ids): ?int {
                            return self::_holder($id, $sha, $ids);
                        },
                    ];
                    try {
                        $id = $io['holder'](
                            (int)$entry['id'],
                            hash('sha256', $text),
                            array_keys($candidates)
                        );
                    } catch (\Throwable $e) {
                        $id = null;
                    }
                    if (null !== $id && isset($candidates[(int)$id])) {
                        $base = $candidates[(int)$id];
                    }
                }
                try {
                    $out = [
                        'manifest' => self::rewriteManifest($text, $base)
                    ];
                    if ('' !== $decision['message']) {
                        $out['message'] = $decision['message'];
                    }
                    return $out;
                } catch (\RuntimeException $e) {
                    return ['manifest' => '', 'message' => $e->getMessage()];
                }
            }
            $decision['message'] = _('The cached manifest is missing on the FOG server');
        }
        return ['manifest' => '', 'message' => $decision['message']];
    }

    /**
     * May the cache download another installer, given the free bytes on
     * the store's disk? A free space that cannot be read counts as none.
     *
     * @param int|float|false $free disk_free_space() of the store
     *
     * @return bool
     */
    public static function hasRoom($free)
    {
        return false !== $free && $free >= self::MIN_FREE_BYTES;
    }

    /**
     * The store: verified installers, and nothing else. The web tier serves
     * it over HTTP, so a file lands here only after its hash matched.
     *
     * @return string
     */
    public static function storeDir()
    {
        return FOG_BASE_DIR . DS . 'softwarecache';
    }

    /**
     * The work directory: downloads (.part), the extracted index and the
     * manifests under manifests/. No vhost serves it.
     *
     * @return string
     */
    public static function workDir()
    {
        return FOG_BASE_DIR . DS . 'softwarecache-work';
    }

    /**
     * Where the cached manifest of one software entry is kept.
     *
     * @param int $softwareID the entry
     *
     * @return string
     */
    public static function manifestFile($softwareID)
    {
        return self::workDir() . DS . 'manifests' . DS . (int)$softwareID . '.yaml';
    }

    /**
     * The software entries that ask for a cache: WinGet, cache on, enabled.
     *
     * @throws \RuntimeException when the read fails: an empty list from a
     *                           failed read would prune every cached file
     *
     * @return array [['id' => , 'package' => , 'version' => ], ...]
     */
    public static function qualifying()
    {
        $rows = self::_read(
            'SELECT `swID`, `swPackage`, `swVersion`, `swSource` FROM `software` '
            . 'WHERE `swBackend`=:backend AND `swCache`=1 AND `swEnabled`=1 '
            . 'ORDER BY `swID`',
            [':backend' => 'winget']
        );
        $out = [];
        foreach ($rows as $row) {
            if (!self::isPublicSource($row['swSource'] ?? '')) {
                continue;
            }
            $out[] = [
                'id' => (int)$row['swID'],
                'package' => (string)$row['swPackage'],
                'version' => (string)$row['swVersion']
            ];
        }
        return $out;
    }

    /**
     * Is there cache work: an entry that asks for a cache, a row left from
     * one that did, or a file the prune would remove? The last case is what
     * is left when a software entry is deleted: the foreign key cascade
     * deletes its row, but not its files.
     *
     * @param array $entries qualifying(), read once for the pass
     *
     * @return bool
     */
    public static function wanted(array $entries)
    {
        if (!empty($entries)) {
            return true;
        }
        $rows = self::_read('SELECT COUNT(*) AS `n` FROM `softwareCache`');
        if ((int)($rows[0]['n'] ?? 0) > 0) {
            return true;
        }
        // No entry qualifies here, so every file the plan lists is stale.
        $plan = self::_plan([]);
        return !empty($plan['files']);
    }

    /**
     * Downloads a URL into memory.
     *
     * @param string $url     the URL
     * @param int    $timeout seconds
     *
     * @throws \RuntimeException on an empty answer
     *
     * @return string
     */
    private static function _get($url, $timeout)
    {
        $body = (string)(self::$FOGURLRequests->process(
            $url,
            'GET',
            null,
            false,
            false,
            false,
            false,
            $timeout
        )[0] ?? '');
        if ('' === $body) {
            throw new \RuntimeException(sprintf('%s: %s', _('Nothing came back from'), $url));
        }
        return $body;
    }

    /**
     * Downloads a URL into a work file, and when a hash is given, verifies
     * it and renames the file into place. This is the one place that opens,
     * downloads, hashes, renames and sets the mode of a downloaded file.
     *
     * Only http:// and https:// are fetched. A $final that already exists is
     * taken as present, because only verified bytes are ever renamed to it.
     * Nothing unverified is left in the store: a bad file is deleted.
     *
     * @param string $url     the URL
     * @param string $part    the work file to write
     * @param int    $timeout seconds
     * @param string $sha256  the expected SHA-256; '' means do not verify
     * @param string $final   where a verified file goes; '' means nowhere
     *
     * @throws \RuntimeException on a bad scheme, an unwritable file, or a
     *                           download that does not match its hash
     *
     * @return bool true when a file was downloaded, false when $final was there
     */
    private static function _fetch($url, $part, $timeout, $sha256 = '', $final = '')
    {
        if ('' !== $final && is_file($final)) {
            return false;
        }
        if (!preg_match('#^https?://#i', (string)$url)) {
            throw new \RuntimeException(
                sprintf('%s: %s', _('Only http and https URLs are downloaded'), $url)
            );
        }
        $fh = @fopen($part, 'wb');
        if (false === $fh) {
            throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $part));
        }
        self::$FOGURLRequests->process(
            $url,
            'GET',
            null,
            false,
            false,
            false,
            $fh,
            $timeout
        );
        fclose($fh);
        clearstatcache(true, $part);
        if ('' === $sha256) {
            return true;
        }
        if (!hash_equals($sha256, (string)hash_file('sha256', $part))) {
            @unlink($part);
            throw new \RuntimeException(
                sprintf('%s: %s', _('The download does not match its SHA-256 in the manifest'), $url)
            );
        }
        if (!@rename($part, $final)) {
            @unlink($part);
            throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $final));
        }
        @chmod($final, 0644);
        return true;
    }

    /**
     * Makes sure a directory exists.
     *
     * @param string $dir the directory
     *
     * @throws \RuntimeException when it cannot be made
     *
     * @return void
     */
    private static function _ensureDir($dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new \RuntimeException(sprintf('%s: %s', _('Cannot create'), $dir));
        }
    }

    /**
     * Reads Public/index.db from source2.msix into a file.
     *
     * @param string $dir the work directory
     * @param string $db  the file to write the SQLite index to
     *
     * @throws \RuntimeException when it cannot be had
     *
     * @return void
     */
    private static function _fetchIndex($dir, $db)
    {
        $msix = $dir . DS . 'source2.msix.part';
        try {
            self::_fetch(self::CDN . 'source2.msix', $msix, 120);
            $zip = new \ZipArchive();
            if (true !== $zip->open($msix)) {
                throw new \RuntimeException(_('source2.msix is not a readable ZIP file'));
            }
            $in = $zip->getStream('Public/index.db');
            $out = @fopen($db, 'wb');
            if (false === $in || false === $out) {
                $zip->close();
                throw new \RuntimeException(_('source2.msix has no Public/index.db'));
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            $zip->close();
        } finally {
            @unlink($msix);
        }
    }

    /**
     * Writes a row's result. A success sets every column; a failure sets
     * only the state, message and time, so the last good version stays.
     *
     * @param array  $entry   qualifying() row
     * @param string $state   'cached' or 'failed'
     * @param string $message the failure message, '' on success
     * @param array  $good    ['version', 'sha256', 'path'] on success
     * @param string $now     the pass time
     *
     * @return void
     */
    private static function _record(array $entry, $state, $message, array $good, $now)
    {
        $params = [
            ':id' => $entry['id'],
            ':pkg' => $entry['package'],
            ':state' => $state,
            ':msg' => mb_substr($message, 0, 255),
            ':now' => $now
        ];
        if ('cached' === $state) {
            $params[':ver'] = $good['version'];
            $params[':sha'] = $good['sha256'];
            $params[':path'] = $good['path'];
            // Native prepares refuse a placeholder used twice (HY093).
            $params[':cached'] = $now;
            $sql = 'INSERT INTO `softwareCache` (`scSoftwareID`,`scPackage`,'
                . '`scVersion`,`scManifestSHA256`,`scManifestPath`,`scState`,'
                . '`scMessage`,`scCheckedAt`,`scCachedAt`) VALUES (:id,:pkg,:ver,'
                . ':sha,:path,:state,:msg,:now,:cached) ON DUPLICATE KEY UPDATE '
                . '`scPackage`=VALUES(`scPackage`),`scVersion`=VALUES(`scVersion`),'
                . '`scManifestSHA256`=VALUES(`scManifestSHA256`),'
                . '`scManifestPath`=VALUES(`scManifestPath`),'
                . '`scState`=VALUES(`scState`),`scMessage`=VALUES(`scMessage`),'
                . '`scCheckedAt`=VALUES(`scCheckedAt`),'
                . '`scCachedAt`=VALUES(`scCachedAt`)';
        } else {
            // A failed pass keeps scPackage, with scVersion and scCachedAt:
            // together they name the manifest still held, which
            // cacheDecision() serves only while the entry still names it.
            $sql = 'INSERT INTO `softwareCache` (`scSoftwareID`,`scPackage`,'
                . '`scState`,`scMessage`,`scCheckedAt`) VALUES (:id,:pkg,:state,'
                . ':msg,:now) ON DUPLICATE KEY UPDATE '
                . '`scState`=VALUES(`scState`),'
                . '`scMessage`=VALUES(`scMessage`),'
                . '`scCheckedAt`=VALUES(`scCheckedAt`)';
        }
        self::$DB->query($sql, [], $params);
    }

    /**
     * Caches one entry: the manifest chain, then each installer.
     *
     * @param array     $entry qualifying() row
     * @param \PDO      $pdo   the open index
     * @param callable  $say   the log
     * @param int       $files counts the installers downloaded
     *
     * @throws \RuntimeException with the reason the entry failed
     *
     * @return array ['version', 'sha256', 'path']
     */
    private static function _cacheOne(array $entry, \PDO $pdo, callable $say, &$files)
    {
        $stmt = $pdo->prepare(
            'SELECT latest_version, lower(hex(hash)) FROM packages WHERE id = ?'
        );
        $stmt->execute([$entry['package']]);
        $found = $stmt->fetch(\PDO::FETCH_NUM);
        if (!is_array($found)) {
            throw new \RuntimeException(_('not in the winget source'));
        }
        list($latest, $hash) = $found;
        $vdPath = self::versionDataPath($entry['package'], (string)$hash);
        $vd = self::_get(self::CDN . $vdPath, 60);
        if (!hash_equals(strtolower((string)$hash), hash('sha256', $vd))) {
            throw new \RuntimeException(_('versionData does not match the index hash'));
        }
        $row = self::pickVersion(
            self::parseVersionData(self::mszipDecode($vd)),
            $entry['version'],
            (string)$latest
        );
        if (null === $row) {
            throw new \RuntimeException(
                sprintf('%s: %s', _('The winget source has no version'), $entry['version'])
            );
        }
        $manifest = self::_get(self::CDN . $row['path'], 60);
        if (!hash_equals($row['sha256'], hash('sha256', $manifest))) {
            throw new \RuntimeException(_('The manifest does not match the versionData hash'));
        }
        if (self::hasDependencies($manifest)) {
            throw new \RuntimeException(
                _('has package dependencies; caching is not supported for it yet')
            );
        }
        $installers = self::parseInstallers($manifest);
        if (empty($installers)) {
            throw new \RuntimeException(_('The manifest lists no installer'));
        }
        foreach ($installers as $item) {
            $name = self::cachedName($item['url'], $item['sha256']);
            // Every installer the manifest lists is kept: winget picks one on
            // the host by architecture, scope and type, so dropping a variant
            // could leave a host with none. The free-space floor bounds it.
            if (!is_file(self::storeDir() . DS . $name)
                && !self::hasRoom(@disk_free_space(self::storeDir()))
            ) {
                throw new \RuntimeException(
                    sprintf(
                        _('Less than %s is free on the disk that holds %s, so caching stops here'),
                        self::formatByteSize(self::MIN_FREE_BYTES),
                        self::storeDir()
                    )
                );
            }
            if (self::_fetch(
                $item['url'],
                self::workDir() . DS . $name . '.part',
                900,
                $item['sha256'],
                self::storeDir() . DS . $name
            )) {
                $say(sprintf('%s %s', _('Cached'), $item['url']));
                $files++;
            }
        }
        $file = self::manifestFile($entry['id']);
        self::_ensureDir(dirname($file));
        $part = $file . '.part';
        if (false === @file_put_contents($part, $manifest) || !@rename($part, $file)) {
            @unlink($part);
            throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $file));
        }
        @chmod($file, 0644);
        return [
            'version' => $row['version'],
            'sha256' => $row['sha256'],
            'path' => $row['path']
        ];
    }

    /**
     * Deletes a file only when it is inside a directory.
     *
     * @param string $dir  the directory (the store or the work directory)
     * @param string $path the file
     *
     * @return bool whether it was deleted
     */
    private static function _forget($dir, $path)
    {
        $base = realpath($dir);
        $real = realpath($path);
        if (false !== $base && false !== $real && 0 === strpos($real, $base . DS)) {
            return @unlink($real);
        }
        return false;
    }

    /**
     * What a prune would remove. A row of an entry that still qualifies
     * keeps its manifest and every installer that manifest lists, whether
     * its last pass was 'cached' or 'failed': a failed pass must not take a
     * working cache with it. Only rows of entries that no longer qualify (and
     * rows already gone) release their files.
     *
     * @param array $ids the ids of the qualifying entries
     *
     * @return array ['rows' => ids, 'files' => [[directory, path], ...]]
     */
    private static function _plan(array $ids)
    {
        // A failed read throws: an empty answer would plan every file out.
        $rows = self::_read('SELECT `scSoftwareID`, `scState` FROM `softwareCache`');
        $plan = ['rows' => [], 'files' => []];
        $keep = [];
        $manifests = [];
        foreach ($rows as $row) {
            $id = (int)$row['scSoftwareID'];
            if (!in_array($id, $ids, true)) {
                $plan['rows'][] = $id;
                continue;
            }
            $text = @file_get_contents(self::manifestFile($id));
            if (false === $text) {
                continue;
            }
            $manifests[] = $id . '.yaml';
            try {
                foreach (self::parseInstallers($text) as $item) {
                    $keep[] = self::cachedName($item['url'], $item['sha256']);
                }
            } catch (\RuntimeException $e) {
                // rewriteManifest() refuses this manifest too, so no host is
                // sent to its installers, and they can go.
                continue;
            }
        }
        $mdir = self::workDir() . DS . 'manifests';
        foreach (array_diff(self::_names($mdir, '/^\d+\.yaml$/'), $manifests) as $name) {
            $plan['files'][] = [self::workDir(), $mdir . DS . $name];
        }
        $store = self::storeDir();
        // Built from EXTENSIONS, so every name cachedName() can produce is
        // one the prune can see.
        $pattern = self::_installerNamePattern();
        foreach (array_diff(self::_names($store, $pattern), $keep) as $name) {
            $plan['files'][] = [$store, $store . DS . $name];
        }
        return $plan;
    }

    /**
     * Removes what nothing needs (see _plan()), and the work directory's
     * stale download and temp files.
     *
     * @param array    $ids the ids of the qualifying entries
     * @param callable $say the log
     *
     * @return int how many files were deleted
     */
    private static function _prune(array $ids, callable $say)
    {
        $pruned = 0;
        $plan = self::_plan($ids);
        foreach ($plan['rows'] as $id) {
            self::$DB->query(
                'DELETE FROM `softwareCache` WHERE `scSoftwareID`=:id',
                [],
                [':id' => $id]
            );
        }
        $work = self::workDir();
        foreach (self::_names($work, '/\.(part|tmp)$/') as $name) {
            $plan['files'][] = [$work, $work . DS . $name];
        }
        foreach ($plan['files'] as $file) {
            if (self::_forget($file[0], $file[1])) {
                $say(sprintf('%s %s', _('Removed'), $file[1]));
                $pruned++;
            }
        }
        return $pruned;
    }

    /**
     * The regular files of a directory whose names match a pattern.
     *
     * @param string $dir     the directory
     * @param string $pattern a PCRE
     *
     * @return array names
     */
    private static function _names($dir, $pattern)
    {
        $out = [];
        foreach ((array)@scandir($dir) as $name) {
            if (is_file($dir . DS . $name) && preg_match($pattern, $name)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * One cache pass: for each qualifying entry, fetch the chain from the
     * WinGet source, verify every hash, store the installers and the
     * manifest, and record the result. One bad entry never stops the others.
     *
     * @param callable $say     takes one line for the service log
     * @param array    $entries qualifying(), read once for the pass
     *
     * @return array ['entries' => n, 'downloaded' => n, 'failed' => n, 'pruned' => n]
     */
    public static function sync(callable $say, array $entries)
    {
        $counts = ['entries' => count($entries), 'downloaded' => 0, 'failed' => 0, 'pruned' => 0];
        $now = self::niceDate()->format('Y-m-d H:i:s');
        $dir = self::workDir();
        $fail = function (array $entry, $message) use (&$counts, $say, $now) {
            $counts['failed']++;
            $say(sprintf('%s: %s', $entry['package'], $message));
            self::_record($entry, 'failed', $message, [], $now);
        };
        $db = $dir . DS . 'index.db.tmp';
        $pdo = null;
        try {
            // A missing extension is a message for the admin, never a fatal
            // for the service.
            if (!empty($entries)) {
                if (!class_exists('ZipArchive')) {
                    throw new \RuntimeException(
                        _('PHP extension zip is not installed; re-run the FOG installer')
                    );
                }
                if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
                    throw new \RuntimeException(
                        _('PHP extension pdo_sqlite is not installed; re-run the FOG installer')
                    );
                }
                self::_ensureDir($dir);
                self::_ensureDir(self::storeDir());
                self::_fetchIndex($dir, $db);
                $pdo = new \PDO('sqlite:' . $db);
                $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            }
        } catch (\Throwable $e) {
            @unlink($db);
            foreach ($entries as $entry) {
                $fail($entry, $e->getMessage());
            }
            return $counts;
        }
        if (null === $pdo) {
            // Nothing qualifies: only the rows and files of past entries go.
            $counts['pruned'] = self::_prune([], $say);
            return $counts;
        }
        try {
            foreach ($entries as $entry) {
                try {
                    $good = self::_cacheOne($entry, $pdo, $say, $counts['downloaded']);
                    self::_record($entry, 'cached', '', $good, $now);
                    $say(sprintf('%s %s', $entry['package'], $good['version']));
                } catch (\Throwable $e) {
                    $fail($entry, $e->getMessage());
                }
            }
        } finally {
            unset($pdo);
            @unlink($db);
        }
        $counts['pruned'] = self::_prune(array_column($entries, 'id'), $say);
        return $counts;
    }

    /**
     * The default seams of mirror(): the setting, the database, the CDN,
     * the disk and the node's own web server.
     *
     * @return array
     */
    private static function _mirrorIo(): array
    {
        return [
            'switch' => function (): bool {
                return self::_nodesOn();
            },
            // The enabled node records of this machine, masters included. Ids
            // and fields only: a full node item opens an ssh connection (#1806).
            'localNodes' => function (): array {
                self::getIPAddress();
                $nodes = [];
                $ids = (array)Route::getIds('storagenode', ['isEnabled' => 1]);
                if (!empty(self::$DB->error)) {
                    throw new \RuntimeException(_('A database read failed'));
                }
                foreach ($ids as $id) {
                    $ips = (array)Route::getIds('storagenode', ['id' => $id], 'ip');
                    $nodeIP = (string)array_shift($ips);
                    if (!in_array(self::resolveHostname($nodeIP), self::$ips)) {
                        continue;
                    }
                    $webroot = (array)Route::getIds('storagenode', ['id' => $id], 'webroot');
                    $nodes[] = [
                        'id' => (int)$id,
                        'ip' => $nodeIP,
                        'webroot' => (string)array_shift($webroot)
                    ];
                }
                return $nodes;
            },
            // The entries the main server holds a manifest for.
            'entries' => function (): array {
                // A failed read throws here and in qualifying(): an empty
                // list would make the pass prune every file the node holds.
                $rows = self::_read(
                    'SELECT `scSoftwareID`, `scPackage`, `scVersion`, '
                    . '`scManifestSHA256`, `scManifestPath`, `scCachedAt` '
                    . 'FROM `softwareCache`'
                );
                $held = [];
                foreach ($rows as $row) {
                    $held[(int)$row['scSoftwareID']] = $row;
                }
                $out = [];
                foreach (self::qualifying() as $entry) {
                    $row = $held[$entry['id']] ?? null;
                    if (null === $row
                        || !self::holdsVersion($row)
                        || $entry['package'] !== (string)$row['scPackage']
                    ) {
                        continue;
                    }
                    $out[] = [
                        'id' => $entry['id'],
                        'package' => $entry['package'],
                        'sha' => strtolower((string)$row['scManifestSHA256']),
                        'path' => (string)$row['scManifestPath']
                    ];
                }
                return $out;
            },
            'getCdn' => function (string $url): string {
                return self::_get($url, 60);
            },
            'fetch' => function ($url, $part, $timeout, $sha256, $final) {
                return self::_fetch($url, $part, $timeout, $sha256, $final);
            },
            // Does the node's own web server serve a held file, whole?
            'probe' => function (string $url, int $size): bool {
                $ch = curl_init($url);
                if (false === $ch) {
                    return false;
                }
                curl_setopt_array(
                    $ch,
                    [
                        CURLOPT_NOBODY => true,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_TIMEOUT => 30,
                    ]
                );
                curl_exec($ch);
                return 200 === (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE)
                    && $size === (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
            },
            // The time is the database server's UTC_TIMESTAMP(), the clock the
            // holder query compares with.
            // A storage node writes nothing (#2988, ADR 0062): it reports
            // the row, and the main server writes it (recordNode()).
            'record' => function (int $id, int $nodeID, string $sha, string $state, string $message) {
                if (NodeWrites::route(
                    [
                        'op' => 'cacheNode',
                        'kind' => 'record',
                        'id' => $id,
                        'node' => $nodeID,
                        'sha' => $sha,
                        'state' => $state,
                        'message' => mb_substr($message, 0, 255),
                    ]
                )) {
                    self::recordNode($id, $nodeID, $sha, $state, $message);
                }
            },
            // Keeps a row that is held with this manifest fresh. It writes
            // nothing else, so it never claims a file this pass did not check.
            'restamp' => function (int $id, int $nodeID, string $sha) {
                if (NodeWrites::route(
                    ['op' => 'cacheNode', 'kind' => 'restamp', 'id' => $id, 'node' => $nodeID, 'sha' => $sha]
                )) {
                    self::restampNode($id, $nodeID, $sha);
                }
            },
            'free' => function () {
                return @disk_free_space(self::storeDir());
            },
        ];
    }

    /**
     * Is a CDN path safe to append to the CDN URL? Relative, no empty or dot
     * segment, only [A-Za-z0-9._/-].
     *
     * @param string $path the scManifestPath value
     *
     * @return bool
     */
    private static function _safeCdnPath($path)
    {
        return (bool)preg_match('#^[A-Za-z0-9_-][A-Za-z0-9._/-]*$#', (string)$path)
            && !preg_match('#(^|/)\.{0,2}(/|$)#', (string)$path);
    }

    /**
     * The manifest an entry names, verified against the hash the main server
     * recorded: the copy in the work directory, else the CDN's. A manifest
     * that does not hash to that value is never kept or trusted.
     *
     * @param array  $entry the entry: 'sha', 'path'
     * @param string $dir   the manifests directory
     * @param array  $io    the seams
     *
     * @throws \RuntimeException when no copy matches the hash
     *
     * @return string the manifest text
     */
    private static function _mirrorManifest(array $entry, $dir, array $io)
    {
        $file = $dir . DS . $entry['sha'] . '.yaml';
        if (is_file($file) && hash_equals($entry['sha'], (string)hash_file('sha256', $file))) {
            return (string)file_get_contents($file);
        }
        if (!self::_safeCdnPath($entry['path'])) {
            throw new \RuntimeException(_('The manifest path is not a safe CDN path'));
        }
        $text = (string)$io['getCdn'](self::CDN . $entry['path']);
        if ('' === $text || !hash_equals($entry['sha'], hash('sha256', $text))) {
            throw new \RuntimeException(_('The manifest does not match the hash the FOG server recorded'));
        }
        $part = $file . '.part';
        if (false === @file_put_contents($part, $text) || !@rename($part, $file)) {
            @unlink($part);
            throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $file));
        }
        @chmod($file, 0644);
        return $text;
    }

    /**
     * The installer names of a manifest. Each name is checked against the
     * pattern the store holds, so no other name is written or served.
     *
     * @param string $text the manifest text
     *
     * @throws \RuntimeException for no installer, or a name outside the pattern
     *
     * @return array [name => the installer's SHA-256], in file order
     */
    private static function _mirrorNames($text)
    {
        $pairs = self::parseInstallers($text);
        if (empty($pairs)) {
            throw new \RuntimeException(_('The manifest lists no installer'));
        }
        $pattern = self::_installerNamePattern();
        $names = [];
        foreach ($pairs as $item) {
            $name = self::cachedName($item['url'], $item['sha256']);
            if (!preg_match($pattern, $name)) {
                throw new \RuntimeException(_('An installer name is not a SHA-256 name'));
            }
            $names[$name] = $item['sha256'];
        }
        return $names;
    }

    /**
     * The node pass: this machine's storage node records pull the installers
     * of every cached entry from the main server, and record that they hold
     * them (FOGProject/fogproject#2874, slice 5b).
     *
     * Off unless FOG_SOFTWARECACHE_NODES is 1. The node reads the manifest
     * hash and path from softwareCache, gets the manifest from the CDN and
     * keeps it only when it hashes to the recorded value, then downloads each
     * installer from the main server's public store and keeps it only when it
     * hashes to InstallerSha256. A row is written as 'held' only when every
     * installer is in the store and the node's own web server serves one of
     * them whole. Files nothing references go only when every entry was
     * checked without a failure this pass.
     *
     * @param callable $say takes one line for the service log
     * @param array    $io  seams: switch, localNodes, entries, getCdn, fetch,
     *                      probe, record, restamp, free
     *
     * @return array ['idle' => why nothing ran, or '', 'entries' => n,
     *               'downloaded' => n, 'failed' => n, 'pruned' => n]
     */
    public static function mirror(callable $say, array $io = []): array
    {
        $io += self::_mirrorIo();
        $counts = ['idle' => '', 'entries' => 0, 'downloaded' => 0, 'failed' => 0, 'pruned' => 0];
        if (!$io['switch']()) {
            $counts['idle'] = _('Serving the software cache from storage nodes is off (FOG_SOFTWARECACHE_NODES)');
            return $counts;
        }
        // A failed read of the node records or of the entries is a failure
        // of the whole pass: nothing is pruned, re-stamped or recorded. An
        // empty list from a failed read would delete every file the node
        // holds while its held rows still tell hosts to fetch them.
        try {
            $nodes = (array)$io['localNodes']();
            if ([] === $nodes) {
                $counts['idle'] = _('No enabled storage node record is on this machine');
                return $counts;
            }
            $entries = (array)$io['entries']();
        } catch (\Throwable $e) {
            $counts['failed']++;
            $say(sprintf('%s: %s', _('The software cache pass could not read its entries'), $e->getMessage()));
            return $counts;
        }
        $counts['entries'] = count($entries);
        $store = self::storeDir();
        $mdir = self::workDir() . DS . 'manifests';
        // One write per node record. A failed write is logged and never ends the pass.
        $write = function (array $entry, $state, $message) use ($io, $nodes, $say) {
            foreach ($nodes as $node) {
                try {
                    $io['record'](
                        (int)$entry['id'],
                        (int)$node['id'],
                        self::NODE_HELD === $state ? $entry['sha'] : '',
                        $state,
                        $message
                    );
                } catch (\Throwable $e) {
                    $say(sprintf('%s: %s', _('Cannot record the software cache state'), $e->getMessage()));
                }
            }
        };
        $fail = function (array $entry, $message) use (&$counts, $say, $write) {
            $counts['failed']++;
            $say(sprintf('%s: %s', $entry['package'], $message));
            $write($entry, self::NODE_FAILED, $message);
        };
        try {
            self::_ensureDir($store);
            self::_ensureDir($mdir);
        } catch (\Throwable $e) {
            foreach ($entries as $entry) {
                $fail($entry, $e->getMessage());
            }
            return $counts;
        }
        // A row the node already holds stays fresh, before any long pull. It
        // is kept only for a manifest and installers still on this disk.
        foreach ($entries as $entry) {
            try {
                $file = $mdir . DS . $entry['sha'] . '.yaml';
                if (!preg_match('/^[0-9a-f]{64}$/', $entry['sha'])
                    || !is_file($file)
                    || !hash_equals($entry['sha'], (string)hash_file('sha256', $file))
                ) {
                    continue;
                }
                $names = self::_mirrorNames((string)file_get_contents($file));
                foreach (array_keys($names) as $name) {
                    if (!is_file($store . DS . $name)) {
                        continue 2;
                    }
                }
                foreach ($nodes as $node) {
                    $io['restamp']((int)$entry['id'], (int)$node['id'], $entry['sha']);
                }
            } catch (\Throwable $e) {
                // The loop below does this entry again and reports what fails.
                // A row that ages out sends its hosts to the main server.
                continue;
            }
        }
        $ok = [];
        $keepNames = [];
        $keepManifests = [];
        // The main server's store, read once for the pass.
        $mainBase = self::baseUrl(
            self::getSetting('FOG_WEB_HOST'),
            self::getSetting('FOG_WEB_ROOT')
        );
        foreach ($entries as $entry) {
            $part = '';
            try {
                if (!preg_match('/^[0-9a-f]{64}$/', $entry['sha'])) {
                    throw new \RuntimeException(_('The FOG server recorded no manifest hash'));
                }
                $text = self::_mirrorManifest($entry, $mdir, $io);
                $keepManifests[] = $entry['sha'] . '.yaml';
                $names = self::_mirrorNames($text);
                $keepNames = array_merge($keepNames, array_keys($names));
                foreach ($names as $name => $sha256) {
                    if (!is_file($store . DS . $name) && !self::hasRoom($io['free']())) {
                        throw new \RuntimeException(
                            sprintf(
                                _('Less than %s is free on the disk that holds %s, so caching stops here'),
                                self::formatByteSize(self::MIN_FREE_BYTES),
                                $store
                            )
                        );
                    }
                    $part = self::workDir() . DS . $name . '.part';
                    if ($io['fetch']($mainBase . $name, $part, 900, $sha256, $store . DS . $name)) {
                        $say(sprintf('%s %s', _('Cached'), $name));
                        $counts['downloaded']++;
                    }
                    $part = '';
                }
                $ok[] = ['entry' => $entry, 'names' => array_keys($names)];
            } catch (\Throwable $e) {
                if ('' !== $part) {
                    @unlink($part);
                }
                $fail($entry, $e->getMessage());
            }
        }
        // The node's own web server must serve what it holds. One file per
        // record proves the vhost, the web root and the store's permissions.
        if ([] !== $ok) {
            $name = $ok[0]['names'][0];
            $size = (int)@filesize($store . DS . $name);
            $reach = [];
            foreach ($nodes as $node) {
                try {
                    $url = self::nodeBaseUrl($node['ip'], $node['webroot']) . $name;
                    $reach[$node['id']] = $io['probe']($url, $size)
                        ? ''
                        : sprintf('%s: %s', _('The node does not serve'), $url);
                } catch (\Throwable $e) {
                    $reach[$node['id']] = $e->getMessage();
                }
            }
            foreach ($ok as $item) {
                foreach ($nodes as $node) {
                    $problem = $reach[$node['id']];
                    if ('' !== $problem) {
                        $counts['failed']++;
                        $say(sprintf('%s: %s', $item['entry']['package'], $problem));
                    }
                    try {
                        $io['record'](
                            (int)$item['entry']['id'],
                            (int)$node['id'],
                            '' === $problem ? $item['entry']['sha'] : '',
                            '' === $problem ? self::NODE_HELD : self::NODE_FAILED,
                            $problem
                        );
                    } catch (\Throwable $e) {
                        $say(sprintf('%s: %s', _('Cannot record the software cache state'), $e->getMessage()));
                    }
                }
            }
        }
        if (0 === $counts['failed']) {
            $counts['pruned'] = self::_mirrorPrune($keepNames, $keepManifests, $say);
        }
        return $counts;
    }

    /**
     * Removes what no manifest of this pass references: store files, the
     * manifests of past hashes, and stale download and temp files.
     *
     * @param array    $keepNames     the installer names to keep
     * @param array    $keepManifests the manifest file names to keep
     * @param callable $say           the log
     *
     * @return int how many files were deleted
     */
    private static function _mirrorPrune(array $keepNames, array $keepManifests, callable $say)
    {
        $store = self::storeDir();
        $work = self::workDir();
        $mdir = $work . DS . 'manifests';
        $pattern = self::_installerNamePattern();
        $files = [];
        foreach (array_diff(self::_names($store, $pattern), $keepNames) as $name) {
            $files[] = [$store, $store . DS . $name];
        }
        foreach (array_diff(self::_names($mdir, '/^[0-9a-f]{64}\.yaml$/'), $keepManifests) as $name) {
            $files[] = [$work, $mdir . DS . $name];
        }
        foreach (self::_names($work, '/\.(part|tmp)$/') as $name) {
            $files[] = [$work, $work . DS . $name];
        }
        $pruned = 0;
        foreach ($files as $file) {
            if (self::_forget($file[0], $file[1])) {
                $say(sprintf('%s %s', _('Removed'), $file[1]));
                $pruned++;
            }
        }
        return $pruned;
    }

    /**
     * The cache row of one software entry.
     *
     * @param int|string $softwareID The software entry id.
     *
     * @return array|null The row, or null when the entry has no row yet.
     */
    public static function statusFor($softwareID)
    {
        $rows = self::$DB->query(
            'SELECT `scPackage`, `scState`, `scVersion`, `scMessage`, `scCheckedAt`, `scCachedAt` '
            . 'FROM `softwareCache` WHERE `scSoftwareID`=:id',
            [],
            [':id' => (int)$softwareID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = (array)$rows;
        if (empty($rows) || !is_array($rows[0])) {
            return null;
        }
        return $rows[0];
    }
}
