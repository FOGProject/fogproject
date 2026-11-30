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
 * Holds the WinGet installer cache (FOGProject/fogproject#2236).
 *
 * The softwareCache table has one row for each software entry that asks
 * the server to cache its installer (software.swCache). For now this class
 * only reads that row, so the edit page can show the last result.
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
        $url = null;
        $sha = null;
        $flush = function () use (&$out, &$url, &$sha) {
            if (null !== $url) {
                if (null === $sha || !preg_match('/^[0-9a-fA-F]{64}$/', $sha)) {
                    throw new \RuntimeException(
                        sprintf('%s: %s', _('The manifest has no valid SHA-256 for'), $url)
                    );
                }
                $out[] = ['url' => $url, 'sha256' => strtolower($sha)];
            }
            $url = null;
            $sha = null;
        };
        foreach (preg_split('/\r\n|\n|\r/', (string)$manifest) as $line) {
            if (!preg_match('/^( *)(- )?(.*)$/', $line, $m)) {
                continue;
            }
            $indent = strlen($m[1]);
            if (null !== $keyIndent && '' !== $m[2] && $indent === $keyIndent - 2) {
                $flush();
            }
            $at = $indent + ('' !== $m[2] ? 2 : 0);
            if (!preg_match('/^(InstallerUrl|InstallerSha256):\s*(.*)$/', $m[3], $k)) {
                continue;
            }
            if (null === $keyIndent) {
                $keyIndent = $at;
                if ('' !== $m[2]) {
                    $flush();
                }
            }
            if ($at !== $keyIndent) {
                continue;
            }
            if ('InstallerUrl' === $k[1]) {
                $url = self::_scalar($k[2]);
            } else {
                $sha = self::_scalar($k[2]);
            }
        }
        $flush();
        return $out;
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
     * @return string the hash, plus the URL's file extension when it is plain
     */
    public static function cachedName($url, $sha256)
    {
        $name = strtolower((string)$sha256);
        $path = (string)parse_url((string)$url, PHP_URL_PATH);
        $ext = pathinfo(basename($path), PATHINFO_EXTENSION);
        if (preg_match('/^[a-z0-9]{1,8}$/i', $ext)) {
            $name .= '.' . strtolower($ext);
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
     * The file names to delete: the ones in $files that $keep does not list.
     *
     * @param array $files the names in the store
     * @param array $keep  the names a cached manifest references
     *
     * @return array
     */
    public static function prunable(array $files, array $keep)
    {
        return array_values(array_diff($files, $keep));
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
            'SELECT `scState`, `scVersion`, `scMessage`, `scCheckedAt` '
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
