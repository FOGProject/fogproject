<?php
/**
 * Local work requested by a signed replica comparison.
 *
 * PHP version 7.4+
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Service;

use FOG\Net\ContentEndpoint;

class ReplicaFileHash
{
    /** No database writer or web request is needed to finish a queued hash. */
    public static function directory(): string
    {
        return defined('FOG_BASE_DIR') ? rtrim(FOG_BASE_DIR, '/') . '/replica-hash' : '';
    }

    /** Return a current result, or atomically queue the snapshot once. */
    public static function request(array $snapshot, string $directory): ?array
    {
        if (!self::_ready($directory)) {
            return null;
        }
        $key = self::_key($snapshot);
        $stamp = self::_stamp($snapshot);
        $result = self::_read("$directory/results/$key.json", "$directory/results/");
        if (($result['stamp'] ?? null) === $stamp
            && is_string($result['sha256'] ?? null)
            && 1 === preg_match('/\A[0-9a-f]{64}\z/', $result['sha256'])
        ) {
            return ['size' => $snapshot['size'], 'sha256' => $result['sha256']];
        }
        $job = "$directory/queue/$stamp.json";
        $request = ['node' => $snapshot['node'], 'image' => $snapshot['image'], 'path' => base64_encode($snapshot['path'])];
        if (!is_file($job) && !self::_write("$directory/queue", $job, $request)) {
            return null;
        }
        return ['state' => 'pending'];
    }

    /**
     * Process at most one batch on the verifier's tick. Only the worker may
     * write results. The lock is independent of request and worker lifetimes.
     *
     * @param int           $readLimit MiB per second, as in ImageVerify.
     * @param string        $directory The local spool.
     * @param callable|null $resolve   Replica snapshot lookup (a test seam).
     */
    public static function process(int $readLimit, string $directory, ?callable $resolve = null): void
    {
        if (!self::_ready($directory)) {
            return;
        }
        $jobs = glob("$directory/queue/*.json") ?: [];
        if (!$jobs) {
            return;
        }
        $lock = @fopen("$directory/results/worker.lock", 'c');
        if (false === $lock) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }
            $resolve = $resolve ?? [ContentEndpoint::class, 'replicaSnapshot'];
            usort($jobs, static function (string $one, string $two): int {
                return (int)@filemtime($one) <=> (int)@filemtime($two);
            });
            foreach (array_slice($jobs, 0, 16) as $job) {
                try {
                    self::_one($job, $directory, $readLimit, $resolve);
                    @unlink($job);
                } catch (\RuntimeException $error) {
                    // A missing pool or another transient read failure leaves
                    // the image unconfirmed. The next request can queue it again.
                    @unlink($job);
                }
            }
        } finally {
            fclose($lock);
        }
    }

    private static function _one(string $job, string $directory, int $readLimit, callable $resolve): void
    {
        $stem = basename($job, '.json');
        if (1 !== preg_match('/\A[0-9a-f]{64}\z/', $stem)) {
            return;
        }
        $row = self::_read($job, "$directory/queue/");
        $path = base64_decode((string)($row['path'] ?? ''), true);
        if (!is_string($path) || !is_int($row['node'] ?? null) || !is_int($row['image'] ?? null)) {
            return;
        }
        $snapshot = $resolve($row['image'], $row['node'], $path);
        if (null === $snapshot || self::_stamp($snapshot) !== $stem) {
            return;
        }
        $key = self::_key($snapshot);
        $result = "$directory/results/$key.json";
        if ((self::_read($result, "$directory/results/")['stamp'] ?? null) === $stem) {
            return;
        }
        $folder = $snapshot['folder'];
        $info = ContentEndpoint::fileInfo($folder . '/' . $path, $folder . '/', $readLimit);
        if (null === $info || $snapshot !== $resolve($row['image'], $row['node'], $path)) {
            return;
        }
        self::_write("$directory/results", $result, ['stamp' => $stem, 'sha256' => $info['sha256']]);
    }

    /** One cache entry per node, image and file; the stamp tracks changes. */
    private static function _key(array $snapshot): string
    {
        return hash('sha256', serialize([$snapshot['node'], $snapshot['image'], $snapshot['path']]));
    }

    private static function _stamp(array $snapshot): string
    {
        return hash('sha256', serialize($snapshot));
    }

    private static function _ready(string $directory): bool
    {
        return '' !== $directory && realpath("$directory/queue") === "$directory/queue"
            && realpath("$directory/results") === "$directory/results";
    }

    private static function _read(string $path, string $prefix): array
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return [];
        }
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            return [];
        }
        try {
            if (!ContentEndpoint::confined($handle, $prefix, $path)) {
                return [];
            }
            return (array)json_decode((string)stream_get_contents($handle, 8192), true);
        } finally {
            fclose($handle);
        }
    }

    private static function _write(string $directory, string $path, array $row): bool
    {
        $temporary = @tempnam($directory, 'replica-');
        if (false === $temporary || dirname($temporary) !== $directory) {
            if (false !== $temporary) {
                @unlink($temporary);
            }
            return false;
        }
        try {
            $data = json_encode($row);
            return is_string($data) && file_put_contents($temporary, $data) === strlen($data)
                && chmod($temporary, 0644) && rename($temporary, $path);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
