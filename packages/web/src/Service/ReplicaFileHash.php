<?php
/**
 * Local work requested by a signed replica comparison.
 *
 * PHP version 7.4+
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Service;

use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Net\ContentEndpoint;

class ReplicaFileHash
{
    /** A job or a result that nobody asked for in this time is removed. */
    const KEEP_SECONDS = 2592000;
    /** The most jobs that wait for one image, so a queue nobody serves stays small. */
    const MAX_WAITING = 1000;

    /** No database writer or web request is needed to finish a queued hash. */
    public static function directory(): string
    {
        // The program folder may be a link to another disk. A link below it is
        // refused by _ready().
        $base = defined('FOG_BASE_DIR') ? realpath(FOG_BASE_DIR) : false;
        return false === $base ? '' : rtrim($base, '/') . '/replica-hash';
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
            self::_asked("$directory/queue/$key.asked");
            return ['size' => $snapshot['size'], 'sha256' => $result['sha256']];
        }
        $pending = ['state' => 'pending', 'size' => $snapshot['size']];
        $job = "$directory/queue/" . $snapshot['image'] . "-$stamp.json";
        if (!is_file($job)) {
            // With a full queue the file waits for a later request.
            if (count(glob("$directory/queue/" . $snapshot['image'] . '-*.json') ?: []) >= self::MAX_WAITING) {
                return $pending;
            }
            $request = ['node' => $snapshot['node'], 'image' => $snapshot['image'], 'path' => base64_encode($snapshot['path'])];
            if (!self::_write("$directory/queue", $job, $request)) {
                return null;
            }
        }
        self::_asked("$directory/queue/$key.asked");
        return $pending;
    }

    /**
     * Serve the queue until no job is left that this call did not try. Only
     * the worker may write results. The lock is independent of request and
     * worker lifetimes.
     *
     * @param int           $readLimit MiB per second, as in ImageVerify.
     * @param string        $directory The local spool.
     * @param callable|null $resolve   Replica snapshot lookup (a test seam).
     * @param array         $io        Test seams: now, reconnect, gone.
     *
     * @return string[] what failed, each message once
     */
    public static function process(int $readLimit, string $directory, ?callable $resolve = null, array $io = []): array
    {
        if (!self::_ready($directory)) {
            return [];
        }
        $io += [
            'now' => 'time',
            // As a daemon does after it idled: the server may have ended the
            // connection during a long read.
            'reconnect' => static function (): void {
                PDODB::disconnect();
                DatabaseManager::getLink();
            },
            'gone' => [ContentEndpoint::class, 'replicaGone']
        ];
        $resolve = $resolve ?? [ContentEndpoint::class, 'replicaSnapshot'];
        clearstatcache();
        $tidy = $io['now']() - (int)@filemtime("$directory/results/tidied") >= 86400;
        if (!$tidy && !glob("$directory/queue/*.json")) {
            return [];
        }
        $lock = @fopen("$directory/results/worker.lock", 'c');
        if (false === $lock) {
            return [];
        }
        $errors = [];
        $tried = [];
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return [];
            }
            while ($jobs = array_diff(glob("$directory/queue/*.json") ?: [], $tried)) {
                usort($jobs, static function (string $one, string $two): int {
                    return (int)@filemtime($one) <=> (int)@filemtime($two);
                });
                foreach ($jobs as $job) {
                    $tried[] = $job;
                    try {
                        if (self::_one($job, $directory, $readLimit, $resolve, $io)) {
                            @unlink($job);
                        }
                    } catch (\Throwable $error) {
                        // The job stays, and the next look tries it again.
                        $errors[$error->getMessage()] = true;
                    }
                }
            }
            if ($tidy) {
                try {
                    self::_tidy($directory, $io);
                    @touch("$directory/results/tidied");
                } catch (\Throwable $error) {
                    $errors[$error->getMessage()] = true;
                }
            }
        } finally {
            fclose($lock);
        }
        return array_map('strval', array_keys($errors));
    }

    /**
     * Hash the file of one job.
     *
     * @return bool false when the job must wait
     */
    private static function _one(string $job, string $directory, int $readLimit, callable $resolve, array $io): bool
    {
        if (1 !== preg_match('/\A[0-9]+-([0-9a-f]{64})\z/', basename($job, '.json'), $name)) {
            return true;
        }
        $row = self::_read($job, "$directory/queue/");
        $path = base64_decode((string)($row['path'] ?? ''), true);
        if (!is_string($path) || !is_int($row['node'] ?? null) || !is_int($row['image'] ?? null)) {
            return true;
        }
        $snapshot = $resolve($row['image'], $row['node'], $path);
        if (null === $snapshot || self::_stamp($snapshot) !== $name[1]) {
            return true;
        }
        $result = "$directory/results/" . self::_key($snapshot) . '.json';
        if ((self::_read($result, "$directory/results/")['stamp'] ?? null) === $name[1]) {
            return true;
        }
        if (self::_young($snapshot, $job, $io['now']())) {
            return false;
        }
        $info = ContentEndpoint::fileInfo($snapshot['file'], $snapshot['folder'] . '/', $readLimit, $snapshot);
        if (null === $info) {
            return true;
        }
        $hash = [
            'node' => $snapshot['node'], 'image' => $snapshot['image'],
            'stamp' => $name[1], 'sha256' => $info['sha256']
        ];
        try {
            $io['reconnect']();
            $now = $resolve($row['image'], $row['node'], $path);
        } catch (\Throwable $error) {
            // The read took hours, perhaps. Keep its result: request() uses it
            // only for a file that still has this stamp.
            self::_write("$directory/results", $result, $hash);
            throw $error;
        }
        if ($now === $snapshot && !self::_write("$directory/results", $result, $hash)) {
            // Without its job, the file is read again only when a node asks.
            @unlink($job);
            throw new \RuntimeException(sprintf(_('Cannot write to %s'), "$directory/results"));
        }
        return true;
    }

    /**
     * Whether a write in the same second could still change the file and leave
     * its times as they are.
     *
     * The local kernel sets the ctime, so an mtime in the future is ignored: a
     * copy can carry one. A ctime in the future means that a clock was wrong.
     * The job is named after this exact ctime, so the file is old enough when
     * its job is.
     */
    private static function _young(array $snapshot, string $job, int $now): bool
    {
        foreach (['mtime', 'ctime'] as $time) {
            if ($snapshot[$time] <= $now && $now - $snapshot[$time] < FileHashCache::YOUNG_SECONDS) {
                return true;
            }
        }
        if ($snapshot['ctime'] <= $now) {
            return false;
        }
        clearstatcache(true, $job);
        $seen = (int)@filemtime($job);
        if ($seen > $now) {
            @touch($job, $now);
            return true;
        }
        return $now - $seen < FileHashCache::YOUNG_SECONDS;
    }

    /** Remove what nobody asked for in KEEP_SECONDS, and what is of an image or a node that is gone. */
    private static function _tidy(string $directory, array $io): void
    {
        clearstatcache();
        $old = static function (string $file, int $seconds) use ($io): bool {
            return $io['now']() - (int)@filemtime($file) >= $seconds;
        };
        $gone = [];
        foreach (['queue', 'results'] as $kind) {
            foreach (glob("$directory/$kind/*.json") ?: [] as $file) {
                $row = self::_read($file, "$directory/$kind/");
                $image = (int)($row['image'] ?? 0);
                $node = (int)($row['node'] ?? 0);
                $path = (string)base64_decode((string)($row['path'] ?? ''), true);
                $key = 'results' === $kind
                    ? basename($file, '.json')
                    : self::_key(['node' => $node, 'image' => $image, 'path' => $path]);
                $gone["$image|$node"] = $gone["$image|$node"] ?? $io['gone']($image, $node);
                if ($gone["$image|$node"]
                    || ($old($file, self::KEEP_SECONDS) && $old("$directory/queue/$key.asked", self::KEEP_SECONDS))
                ) {
                    @unlink($file);
                }
            }
            // What a process that died left behind.
            foreach (glob("$directory/$kind/replica-*") ?: [] as $file) {
                if ($old($file, 86400)) {
                    @unlink($file);
                }
            }
        }
        foreach (glob("$directory/queue/*.asked") ?: [] as $file) {
            if ($old($file, self::KEEP_SECONDS)) {
                @unlink($file);
            }
        }
    }

    /** Note that a node asked. The web server cannot write to the results. Once a day is enough. */
    private static function _asked(string $marker): void
    {
        if (time() - (int)@filemtime($marker) >= 86400) {
            @touch($marker);
        }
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
