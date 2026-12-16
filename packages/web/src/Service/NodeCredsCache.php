<?php
/**
 * The credentials a storage node cached from the main server (#2998).
 *
 * PHP version 7.4+
 *
 * @category NodeCredsCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

/**
 * A storage node reads the database through views with no secret (ADR 0062),
 * so it asks the main server for its own secrets with the signed operation
 * nodeCreds (FOG\Net\NodeCreds) and keeps the answer in one file:
 * <FOG_PKI_DIR>/node-creds/creds.json, mode 0600, owned by the web user (the
 * owner of the web tree) so the web endpoints can read it. The daemons, which
 * can sign, write it. The file holds:
 *
 *   nodes:   the node records of this machine, each with its own signing key
 *            and its own snapin content key;
 *   targets: the FTP user and password of the push targets of those records;
 *   at:      the unix time of the answer.
 *
 * An old main server answers 404 to the operation. Then no file is written,
 * and every reader finds nothing: the callers fall back to reading the row,
 * which works for as long as the old grant exists.
 *
 * @category NodeCredsCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeCredsCache
{
    /**
     * The seconds after which a daemon asks again.
     *
     * @var int
     */
    const MAX_AGE = 300;

    /**
     * The cache file.
     *
     * @return string
     */
    public static function file(): string
    {
        $root = defined('FOG_PKI_DIR') ? (string)FOG_PKI_DIR : '/etc/fog/pki';
        return rtrim($root, '/') . '/node-creds/creds.json';
    }

    /**
     * The cached answer.
     *
     * @param string|null $file The file; null is file().
     *
     * @return array nodes, targets and at; empty when there is no readable file
     */
    public static function read(?string $file = null): array
    {
        $file = $file ?? self::file();
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $doc = json_decode((string)file_get_contents($file), true);
        return is_array($doc) && is_array($doc['nodes'] ?? null) && is_array($doc['targets'] ?? null)
            ? $doc
            : [];
    }

    /**
     * The signing keys of the records of this machine.
     *
     * @param string|null $file The file; null is file().
     *
     * @return string[]
     */
    public static function ownKeys(?string $file = null): array
    {
        $keys = [];
        foreach ((array)(self::read($file)['nodes'] ?? []) as $node) {
            $key = trim((string)($node['key'] ?? ''));
            if ('' !== $key) {
                $keys[] = $key;
            }
        }
        return array_values(array_unique($keys));
    }

    /**
     * The snapin content key of one record of this machine.
     *
     * @param int         $nodeID The record.
     * @param string|null $file   The file; null is file().
     *
     * @return string '' when it is not cached
     */
    public static function contentKey(int $nodeID, ?string $file = null): string
    {
        $node = (array)(self::read($file)['nodes'][(string)$nodeID] ?? []);
        return trim((string)($node['contentKey'] ?? ''));
    }

    /**
     * The FTP login of one push target.
     *
     * @param int         $nodeID The target record.
     * @param string|null $file   The file; null is file().
     *
     * @return array|null user and pass; null when it is not cached
     */
    public static function target(int $nodeID, ?string $file = null): ?array
    {
        $row = self::read($file)['targets'][(string)$nodeID] ?? null;
        if (!is_array($row) || '' === (string)($row['pass'] ?? '')) {
            return null;
        }
        return ['user' => (string)($row['user'] ?? ''), 'pass' => (string)$row['pass']];
    }

    /**
     * Writes the file: mode 0600, owned by the owner of the web tree when
     * this process is root. The write is atomic.
     *
     * @param array       $creds The nodes and targets of the answer.
     * @param int         $now   The unix time.
     * @param string|null $file  The file; null is file().
     *
     * @return bool
     */
    public static function write(array $creds, int $now, ?string $file = null): bool
    {
        $file = $file ?? self::file();
        $doc = [
            'nodes' => (array)($creds['nodes'] ?? []),
            'targets' => (array)($creds['targets'] ?? []),
            'at' => $now
        ];
        $uid = -1;
        $gid = -1;
        if (defined('BASEPATH') && is_dir((string)BASEPATH)) {
            $stat = @stat((string)BASEPATH);
            if (is_array($stat)) {
                $uid = (int)$stat['uid'];
                $gid = (int)$stat['gid'];
            }
        }
        $root = function_exists('posix_geteuid') && 0 === posix_geteuid();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return false;
        }
        if ($root && $uid >= 0) {
            @chown($dir, $uid);
            @chgrp($dir, $gid);
        }
        $old = umask(0177);
        $tmp = $file . '.tmp' . getmypid();
        $ok = false !== file_put_contents($tmp, (string)json_encode($doc, JSON_UNESCAPED_SLASHES));
        umask($old);
        if (!$ok) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, 0600);
        if ($root && $uid >= 0) {
            @chown($tmp, $uid);
            @chgrp($tmp, $gid);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * Asks the main server for the credentials and writes the answer.
     *
     * @param NodeReportClient $client The signed transport.
     * @param int              $now    The unix time.
     * @param string|null      $file   The file; null is file().
     *
     * @return string 'ok', 'old' (a main server with no nodereport.php, 404)
     *                or 'failed'
     */
    public static function refresh(NodeReportClient $client, int $now, ?string $file = null): string
    {
        $answer = $client->send([['op' => 'nodeCreds']]);
        if (null === $answer) {
            return 404 === $client->lastCode() ? 'old' : 'failed';
        }
        $result = $answer[0] ?? [];
        if (empty($result['ok']) || !is_array($result['creds'] ?? null)) {
            return 'failed';
        }
        return self::write($result['creds'], $now, $file) ? 'ok' : 'failed';
    }

    /**
     * refresh() on a storage node install when the file is missing or older
     * than MAX_AGE. Does nothing on the main server.
     *
     * @param int $now The unix time.
     *
     * @return void
     */
    public static function refreshIfStale(int $now): void
    {
        if (!NodeWrites::active()) {
            return;
        }
        $have = self::read();
        if (isset($have['at']) && $now - (int)$have['at'] < self::MAX_AGE) {
            return;
        }
        try {
            self::refresh(new NodeReportClient([]), $now);
        } catch (\Throwable $e) {
            FOGService::outall(' * ' . $e->getMessage());
        }
    }
}
