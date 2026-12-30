<?php
/**
 * Copies the files of one image into another storage pool of this machine
 * (#3128, ADR 0072). The FOG server starts it over SSH as the storage account.
 *
 *   fog-image-move version
 *   fog-image-move run <token>       copies, and writes result.json
 *   fog-image-move status <token>    running, stopped or none
 *   fog-image-move stop <token>
 *
 * The token names the job folder ~/.fog-image-move/<token>. The FOG server puts
 * plan.json and lock there. No path and no name is an argument.
 *
 * The program writes only in <pool>/.chunks/fog-<ID>/move/<token>-new, and it
 * deletes only that folder. It makes `move` when that is not there. It never
 * changes the source. With a result, `run` changes nothing.
 *
 * The installer writes the path of PHP before this file, so it works as a
 * program (lib/common/functions.sh, _installImageMove()).
 *
 * PHP version 7.4+
 *
 * @category ImageMove
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

const BLOCK = 1048576;
const JOBS = '/.fog-image-move/';
// The age at which a job folder that nobody uses goes away.
const OLD_JOB = 86400;
// A copy that ends throws a DomainException. Its message is the reason code for
// result.json.

/** Runs a program from an argument list, with no shell. */
function runChild(array $argv, callable $wanted): int
{
    $null = ['file', '/dev/null', 'r+'];
    $child = proc_open($argv, [$null, $null, $null], $pipes);
    if (!is_resource($child)) {
        return -1;
    }
    try {
        while (($now = proc_get_status($child))['running']) {
            $wanted();
            usleep(20000);
        }
    } catch (\DomainException $end) {
        proc_terminate($child, 9);
        throw $end;
    } finally {
        proc_close($child);
    }
    return $now['exitcode'];
}

/** The type of a path itself, not of what a link leads to. '' for no path. */
function typeOf(string $path): string
{
    clearstatcache();
    return (string)@filetype($path);
}

/** Deletes a folder. It follows no link. */
function removeTree(string $path): bool
{
    $type = typeOf($path);
    if ('' === $type) {
        return true;
    }
    if ('dir' !== $type) {
        return @unlink($path);
    }
    // The copy of a folder that nobody can write must be emptied too.
    @chmod($path, 0700);
    foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $name) {
        removeTree($path . '/' . $name);
    }
    return @rmdir($path);
}

/** result.json is there in full or not at all, also after a power cut. */
function writeResult(string $dir, array $result): void
{
    $goOn = static function (): void {
    };
    $text = json_encode($result);
    if (@file_put_contents("$dir/result.tmp", $text) !== strlen($text)
        || 0 !== runChild(['sync', '--', "$dir/result.tmp"], $goOn)
        || !@rename("$dir/result.tmp", "$dir/result.json")
    ) {
        exit(1);
    }
    runChild(['sync', '--', $dir], $goOn);
}

/** The two folders and the rows of plan.json, or null for a plan that is not right. */
function readPlan(string $dir, string $token): ?array
{
    $plan = json_decode((string)@file_get_contents("$dir/plan.json"), true);
    if (!is_array($plan) || ($plan['token'] ?? null) !== $token || !is_array($plan['manifest'] ?? null)) {
        return null;
    }
    $paths = [];
    foreach (['from', 'to'] as $key) {
        $path = is_string($plan[$key] ?? null) ? base64_decode($plan[$key], true) : false;
        if (!is_string($path) || '/' !== substr($path, 0, 1) || false !== strpos($path, "\0")
            || preg_match('~/\.\.?(/|\z)~', $path)
        ) {
            return null;
        }
        $paths[$key] = $path;
    }
    // Only the private folder of this token. Never dev: clients write there.
    if (!preg_match('~\A(/.+/\.chunks)/(fog-[A-Za-z0-9._-]+)/move/' . $token . '-new\z~sD', $paths['to'], $part)) {
        return null;
    }
    foreach ([$part[1], "$part[1]/$part[2]"] as $folder) {
        if ('dir' !== typeOf($folder)) {
            return null;
        }
    }
    // The end of another move removes this one while it is empty (makeCopy()).
    if (!in_array(typeOf(dirname($paths['to'])), ['dir', ''], true)) {
        return null;
    }
    $manifest = [];
    foreach ($plan['manifest'] as $row) {
        $name = is_array($row) && 3 === count($row) ? base64_decode((string)$row[0], true) : false;
        if (!is_string($name)) {
            return null;
        }
        $manifest[$name] = [(int)$row[1], strtolower((string)$row[2])];
    }
    return $paths + ['manifest' => $manifest];
}

/**
 * Reads a file and writes it to another one when there is one.
 *
 * @return array [int its size, string its SHA-256]
 */
function readThrough(string $path, ?string $copy, callable $wanted): array
{
    $in = @fopen($path, 'rbe');
    if (!$in) {
        throw new \DomainException('read');
    }
    $out = null === $copy ? null : @fopen($copy, 'xbe');
    if (false === $out) {
        throw new \DomainException('write');
    }
    $size = 0;
    $hash = hash_init('sha256');
    while (!feof($in)) {
        $wanted();
        $bytes = fread($in, BLOCK);
        if (false === $bytes || ('' === $bytes && !feof($in))) {
            throw new \DomainException('read');
        }
        if ($out && '' !== $bytes && @fwrite($out, $bytes) !== strlen($bytes)) {
            throw new \DomainException('write');
        }
        hash_update($hash, $bytes);
        $size += strlen($bytes);
    }
    fclose($in);
    if ($out && !fclose($out)) {
        throw new \DomainException('write');
    }
    return [$size, hash_final($hash)];
}

/**
 * Makes the folder of the copy. The end of another move can remove the folder
 * above it at any time while that one is empty, so it tries again.
 */
function makeCopy(string $to): bool
{
    for ($try = 0; $try < 10; ++$try) {
        @mkdir(dirname($to), 0755);
        if ('dir' === typeOf(dirname($to)) && @mkdir($to, 0700)) {
            return true;
        }
    }
    return false;
}

/**
 * Walks a folder. With a target, which is there and empty, it copies each file
 * there.
 *
 * @return array the name of each file => [size, SHA-256], and of each folder => null
 */
function walk(string $from, ?string $to, callable $wanted, string $below = ''): array
{
    $wanted();
    $names = @scandir($from . $below);
    $stat = @stat($from . $below);
    if (false === $names || false === $stat) {
        throw new \DomainException('read');
    }
    if (null !== $to && '' !== $below && !@mkdir($to . $below, 0700)) {
        throw new \DomainException('write');
    }
    $found = [];
    foreach (array_diff($names, ['.', '..']) as $name) {
        $path = $below . '/' . $name;
        $type = typeOf($from . $path);
        if ('dir' === $type) {
            $found[substr($path, 1)] = null;
            $found += walk($from, $to, $wanted, $path);
        } elseif ('file' === $type) {
            $before = @stat($from . $path);
            $found[substr($path, 1)] = $read = readThrough($from . $path, null === $to ? null : $to . $path, $wanted);
            if (!$before || $read[0] !== $before['size']) {
                throw new \DomainException('read');
            }
            if (null !== $to) {
                keepFacts($to . $path, $before);
            }
        } else {
            // A link, a device, a pipe or a socket.
            throw new \DomainException('' === $type ? 'read' : 'type');
        }
    }
    if (null !== $to) {
        // At the end: a file in it changes its time.
        keepFacts($to . $below, $stat);
    }
    return $found;
}

/** Gives a copy the mode and the time of its source. */
function keepFacts(string $path, array $stat): void
{
    if (!@chmod($path, $stat['mode'] & 0777) || !@touch($path, $stat['mtime'], $stat['mtime'])) {
        throw new \DomainException('write');
    }
}

/** How the files compare with the rows that Image Verify recorded. */
function compareManifest(array $files, array $manifest): string
{
    if ([] === $manifest) {
        return 'none';
    }
    foreach ($manifest as $name => $row) {
        if (!isset($files[$name]) || $files[$name] !== $row) {
            return 'mismatch';
        }
    }
    return [] === array_diff_key($files, $manifest) ? 'full' : 'extra';
}

function copyImage(array $plan, callable $wanted): string
{
    if (!removeTree($plan['to']) || !makeCopy($plan['to'])) {
        throw new \DomainException('write');
    }
    $source = walk($plan['from'], $plan['to'], $wanted);
    if (0 !== runChild(['sync', '-f', '--', $plan['to']], $wanted)) {
        throw new \DomainException('sync');
    }
    foreach (array_keys(array_filter($source)) as $name) {
        // The next read must come from the disk. A dd that cannot do this leaves
        // the read from the cache.
        runChild(['dd', 'if=' . $plan['to'] . '/' . $name, 'iflag=nocache', 'count=0'], $wanted);
    }
    try {
        $copy = walk($plan['to'], null, $wanted);
    } catch (\DomainException $end) {
        // `read` is for the disk of the source.
        throw 'read' === $end->getMessage() ? new \DomainException('reread') : $end;
    }
    ksort($source, SORT_STRING);
    ksort($copy, SORT_STRING);
    if ($copy !== $source) {
        throw new \DomainException('compare');
    }
    $word = compareManifest(array_filter($source), $plan['manifest']);
    $wanted();
    return $word;
}

/** Removes the folders of old jobs that no copy uses. They hold no image file. */
function removeOldJobs(string $jobs, string $token): void
{
    foreach (@scandir($jobs) ?: [] as $name) {
        $dir = $jobs . $name;
        if ($name === $token || !preg_match('/\A[0-9a-f]{32}\z/', $name)
            || 'dir' !== typeOf($dir) || (int)@filemtime($dir) > time() - OLD_JOB
        ) {
            continue;
        }
        $lock = @fopen("$dir/lock", 'r+e');
        if (!$lock || flock($lock, LOCK_EX | LOCK_NB)) {
            removeTree($dir);
        }
    }
}

umask(022);
$verb = (string)($argv[1] ?? '');
$token = (string)($argv[2] ?? '');
if ('version' === $verb) {
    // The shell of the account can print a text with no line end before this.
    echo "\nfog-image-move 1\n";
    exit(0);
}
$home = rtrim((string)getenv('HOME'), '/');
if (1 !== preg_match('/\A[0-9a-f]{32}\z/', $token) || '' === $home || !in_array($verb, ['run', 'status', 'stop'], true)) {
    exit(64);
}
$dir = $home . JOBS . $token;
if ('stop' === $verb) {
    exit('dir' === typeOf($dir) && touch("$dir/stop") ? 0 : 1);
}
// e: a child that lives longer than this program must not keep the lock.
$lock = @fopen("$dir/lock", 'status' === $verb ? 'rbe' : 'r+be');
if ('status' === $verb) {
    // A shared lock, so that a look never stops a copy that starts now.
    $word = !$lock ? 'none' : (flock($lock, LOCK_SH | LOCK_NB) ? 'stopped' : 'running');
    echo "\nfog-image-move 1 $word\n";
    exit(0);
}
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(75);
}
if ('' !== typeOf("$dir/result.json")) {
    // The copy ended, and the FOG server can use its files now. A new try of the
    // job has another token.
    exit(0);
}
@unlink("$dir/result.tmp");
removeOldJobs($home . JOBS, $token);
$wanted = static function () use ($dir): void {
    clearstatcache(true, "$dir/stop");
    if (file_exists("$dir/stop")) {
        throw new \DomainException('stopped');
    }
};
$result = ['token' => $token, 'state' => 'failed', 'manifest' => 'none', 'reason' => 'plan'];
$plan = readPlan($dir, $token);
if (null !== $plan) {
    try {
        $result['manifest'] = copyImage($plan, $wanted);
        $result['state'] = 'copied';
        $result['reason'] = '';
    } catch (\DomainException $end) {
        $result['reason'] = $end->getMessage();
        removeTree($plan['to']);
    }
}
writeResult($dir, $result);
