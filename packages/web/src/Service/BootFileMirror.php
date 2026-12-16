<?php
/**
 * A storage node's copy of the FOS kernel and init files its master verifies.
 *
 * PHP version 7.4+
 *
 * @category BootFileMirror
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Net\ContentToken;
use FOG\Net\SiteBootFiles;
use FOG\Router\Route;

/**
 * Pulls the FOS kernel and init files that the main server wants this node to
 * serve (#2892, phase 2, decisions D11 and D12).
 *
 * The node only reads bootFileNodes: the main server writes a row per node
 * and file it wants served, and bootFile holds the SHA-256 of its own copy.
 * For each such file whose local SHA-256 differs, the node downloads it over
 * HTTP from the main server into a temporary file in the same directory,
 * checks the SHA-256 against bootFile.bfChecksum, sets mode 0644 and renames
 * it into place. A mismatch deletes the temporary file and keeps the old
 * file. So a client never reads a partial file, and only the main server's
 * own (already signed) bytes ever reach a client.
 *
 * It never deletes a boot file and never signs one. It touches only a plain
 * name whose bootFile role is kernel or init. A symlink at the destination
 * is replaced by rename(), never written through.
 *
 * @category BootFileMirror
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BootFileMirror extends FOGBase
{
    /**
     * The roles a node may mirror.
     *
     * @var string[]
     */
    const ROLES = ['kernel', 'init'];
    /**
     * A request slower than this many bytes per second for LOW_SPEED_TIME
     * seconds is aborted.
     *
     * @var int
     */
    const LOW_SPEED_LIMIT = 1024;
    /**
     * See LOW_SPEED_LIMIT.
     *
     * @var int
     */
    const LOW_SPEED_TIME = 60;

    /**
     * The seams a pass uses, each with its production default.
     *
     * @return array
     */
    private static function _io(): array
    {
        return [
            // The enabled node records of this machine. Ids and fields only:
            // a full node item opens an ssh connection (#1806).
            'localNodes' => function (): array {
                self::getIPAddress();
                $ids = (array)Route::getIds('storagenode', ['isEnabled' => 1]);
                if (!empty(self::$DB->error)) {
                    throw new \RuntimeException(_('A database read failed'));
                }
                $nodes = [];
                foreach ($ids as $id) {
                    $ips = (array)Route::getIds('storagenode', ['id' => $id], 'ip');
                    $nodeIP = (string)array_shift($ips);
                    if (!in_array(self::resolveHostname($nodeIP), self::$ips)) {
                        continue;
                    }
                    $nodes[] = ['id' => (int)$id];
                }
                return $nodes;
            },
            // The files the main server wants these nodes to serve, each with
            // the SHA-256 and role of the main server's own copy.
            'wanted' => function (array $nodeIDs): array {
                $marks = [];
                $params = [];
                foreach (array_values($nodeIDs) as $i => $id) {
                    $marks[] = ':n' . $i;
                    $params[':n' . $i] = (int)$id;
                }
                $rows = self::$DB->query(
                    'SELECT DISTINCT `bfnName` AS name, `bfChecksum` AS sha, '
                    . '`bfRole` AS role FROM `bootFileNodes` '
                    . 'INNER JOIN `bootFile` ON `bfName` = `bfnName` '
                    . 'WHERE `bfnNodeID` IN (' . implode(',', $marks) . ')',
                    [],
                    $params
                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                if (!is_array($rows) || !empty(self::$DB->error)) {
                    throw new \RuntimeException(_('A database read failed'));
                }
                return $rows;
            },
            'dir' => function (): string {
                return BASEPATH . '/service/ipxe';
            },
            'baseUrl' => function (): string {
                return ContentToken::serviceUrl(
                    'http',
                    trim((string)self::getSetting('FOG_WEB_HOST')),
                    (string)self::getSetting('FOG_WEB_ROOT'),
                    'service/ipxe/'
                );
            },
            // Downloads a URL into a file. Throws on any failure.
            'fetch' => function (string $url, string $to): void {
                self::_fetch($url, $to);
            },
        ];
    }

    /**
     * Downloads a URL to a file: 200 only, no redirect, stall limits.
     *
     * @param string $url the URL
     * @param string $to  the file to write
     *
     * @throws \RuntimeException on any failure
     *
     * @return void
     */
    private static function _fetch(string $url, string $to): void
    {
        $fh = @fopen($to, 'wb');
        if (false === $fh) {
            throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $to));
        }
        $ch = curl_init($url);
        if (false === $ch) {
            fclose($fh);
            throw new \RuntimeException(_('curl_init failed'));
        }
        curl_setopt_array(
            $ch,
            [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FILE => $fh,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_LIMIT,
                CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_TIME,
            ]
        );
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = 0 !== curl_errno($ch) ? curl_error($ch) : '';
        curl_close($ch);
        fclose($fh);
        if ('' !== $err || 200 !== $code) {
            throw new \RuntimeException(
                sprintf('%s: %s', $url, '' !== $err ? $err : 'HTTP ' . $code)
            );
        }
    }

    /**
     * One mirror pass.
     *
     * A failed read of the node records or of the wanted list does nothing.
     * A failed file is logged and the pass goes on with the next file.
     *
     * @param callable $say the log writer
     * @param array    $io  seams that replace the defaults: localNodes,
     *                      wanted, dir, baseUrl, fetch
     *
     * @return array idle (reason or ''), files, downloaded, failed
     */
    public static function mirror(callable $say, array $io = []): array
    {
        $io += self::_io();
        $counts = ['idle' => '', 'files' => 0, 'downloaded' => 0, 'failed' => 0];
        try {
            $nodes = (array)$io['localNodes']();
            if ([] === $nodes) {
                return $counts;
            }
            $rows = (array)$io['wanted'](array_column($nodes, 'id'));
        } catch (\Throwable $e) {
            $counts['failed']++;
            $say(sprintf('%s: %s', _('The boot file pass could not read its data'), $e->getMessage()));
            return $counts;
        }
        if ([] === $rows) {
            return $counts;
        }
        $dir = rtrim((string)$io['dir'](), '/');
        if (!is_dir($dir) || !is_writable($dir)) {
            $counts['idle'] = sprintf('%s: %s', _('The boot file directory is not writable'), $dir);
            return $counts;
        }
        $base = (string)$io['baseUrl']();
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            $sha = strtolower((string)($row['sha'] ?? ''));
            // A name that is not one plain segment, a role other than kernel
            // or init (a signed loader, rEFInd, anything else), or a hash that
            // is not a SHA-256 is never touched.
            if (!SiteBootFiles::validName($name)
                || !in_array((string)($row['role'] ?? ''), self::ROLES, true)
                || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha)
            ) {
                continue;
            }
            $counts['files']++;
            $dest = $dir . '/' . $name;
            // hash_file() reads through a symlink. A link whose target
            // already holds the right bytes is left alone.
            if (is_file($dest)
                && hash_equals($sha, (string)hash_file('sha256', $dest))
            ) {
                continue;
            }
            $tmp = '';
            try {
                $tmp = (string)tempnam($dir, '.bf');
                if ('' === $tmp || !is_file($tmp)) {
                    throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $dir));
                }
                $io['fetch']($base . rawurlencode($name), $tmp);
                if (!hash_equals($sha, (string)hash_file('sha256', $tmp))) {
                    throw new \RuntimeException(
                        sprintf('%s: %s', _('The download does not match the main server\'s SHA-256'), $name)
                    );
                }
                if (!@chmod($tmp, 0644) || !@rename($tmp, $dest)) {
                    throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $dest));
                }
                $tmp = '';
                $counts['downloaded']++;
                $say(sprintf('%s %s', _('Boot file mirrored'), $name));
            } catch (\Throwable $e) {
                if ('' !== $tmp) {
                    @unlink($tmp);
                }
                $counts['failed']++;
                $say(sprintf('%s: %s', $name, $e->getMessage()));
            }
        }
        return $counts;
    }
}
