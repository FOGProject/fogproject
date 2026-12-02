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
        return 'http://' . trim((string)$host) . '/'
            . ('' === $root ? '' : $root . '/') . 'softwarecache/';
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
     * @param array $entry   the entry: 'backend', 'id', 'package', 'version', 'source'
     * @param mixed $cacheOn the entry's cache flag
     *
     * @return array|null payloadFor(), or null
     */
    public static function entryCache(array $entry, $cacheOn)
    {
        if ('winget' !== ($entry['backend'] ?? '')
            || !$cacheOn
            || !self::isPublicSource($entry['source'] ?? '')
        ) {
            return null;
        }
        return self::payloadFor($entry);
    }

    /**
     * The 'cache' payload of one software entry for the agent.
     *
     * @param array $entry the entry: 'id', 'package', 'version'
     *
     * @return array ['manifest' => text], ['manifest' => text, 'message' =>
     *               the stale-cache warning], or ['manifest' => '', 'message' => why]
     */
    public static function payloadFor(array $entry)
    {
        $decision = self::cacheDecision($entry, self::statusFor($entry['id']));
        if ($decision['ready']) {
            $text = @file_get_contents(self::manifestFile((int)$entry['id']));
            if (is_string($text) && '' !== $text) {
                list($host, $root) = self::getSetting(['FOG_WEB_HOST', 'FOG_WEB_ROOT']);
                try {
                    $out = [
                        'manifest' => self::rewriteManifest($text, self::baseUrl($host, $root))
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
     * @return array [['id' => , 'package' => , 'version' => ], ...]
     */
    public static function qualifying()
    {
        $rows = self::$DB->query(
            'SELECT `swID`, `swPackage`, `swVersion`, `swSource` FROM `software` '
            . 'WHERE `swBackend`=:backend AND `swCache`=1 AND `swEnabled`=1 '
            . 'ORDER BY `swID`',
            [],
            [':backend' => 'winget']
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $out = [];
        foreach ((array)$rows as $row) {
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
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `softwareCache`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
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
            ':msg' => substr($message, 0, 255),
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
        $rows = self::$DB->query(
            'SELECT `scSoftwareID`, `scState` FROM `softwareCache`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $plan = ['rows' => [], 'files' => []];
        $keep = [];
        $manifests = [];
        foreach ((array)$rows as $row) {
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
        $pattern = '/^[0-9a-f]{64}(\.(' . implode('|', self::EXTENSIONS) . '))?$/';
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
