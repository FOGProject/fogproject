<?php
/**
 * The native content dispatcher serves an authorized snapin file, and sends
 * the same open handle that it checked against the SHA-512 (#3089).
 */
// The child of the change-during-hash check: keeps the file's times moving.
if ('touch' === ($argv[1] ?? '')) {
    touch($argv[2] . '.ready');
    for ($i = 1; is_file($argv[2] . '.ready') && $i < 1000000; $i++) {
        touch($argv[2], 1000000000 + $i);
    }
    exit(0);
}
require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('peer-snapin-content');

use FOG\Net\ContentEndpoint;
use FOG\Net\SnapinTransfer;

/**
 * Swaps a checked file for a symlink before it is opened: the rival moves in
 * the stat of is_link(), and every call after it is PHP's own.
 */
class PeerSnapinSwap
{
    /** @var array the path, and the file outside that the link names */
    public static $swap = ['', ''];
    /** @var resource|null set by PHP */
    public $context;

    public function url_stat(string $path, int $flags)
    {
        stream_wrapper_restore('file');
        clearstatcache();
        $stat = lstat($path);
        unlink(self::$swap[0]);
        symlink(self::$swap[1], self::$swap[0]);
        return $stat;
    }
}

$t = new FogChecks();
$root = (string)tempnam(sys_get_temp_dir(), 'snapin-peer-');
unlink($root);
mkdir($root . '/snapins', 0700, true);
$path = $root . '/snapins/sample.bin';
register_shutdown_function(static function () use ($root): void {
    foreach (array_merge(glob($root . '/snapins/*') ?: [], glob($root . '/*.bin') ?: []) as $file) {
        unlink($file);
    }
    @rmdir($root . '/snapins');
    @rmdir($root);
});
$bytes = 'peer snapin fixture';
file_put_contents($path, $bytes);
$grant = ['node' => 7, 'file' => basename($path), 'size' => strlen($bytes), 'sha512' => hash('sha512', $bytes)];
$received = '';
$sent = [];
$held = 0;
$io = [
    'method' => static fn (): string => 'GET',
    'peerSnapinHttps' => static fn (): bool => true,
    'peerSnapinGrant' => static function (string $token) use (&$grant): array {
        return $grant;
    },
    'peerSnapinSlot' => static function (string $token, array $grant) use (&$held): callable {
        $held++;
        return static function () use (&$held): void {
            $held--;
        };
    },
    'rows' => static fn (string $sql, array $binds): array => [['ngmHostname' => 'local', 'ngmSnapinPath' => dirname($path)]],
    'isLocal' => static fn (string $address): bool => true,
    'sendSnapin' => static function ($file, string $name) use (&$received, &$sent, &$held): bool {
        $sent = ['ino' => fstat($file)['ino'], 'name' => $name, 'held' => $held];
        $received = (string)stream_get_contents($file);
        fclose($file);
        return true;
    },
];
$bearer = SnapinTransfer::PREFIX . str_repeat('a', 64);
$answer = static function (array $override = []) use ($bearer, $io): array {
    return ContentEndpoint::handle($bearer, ['kind' => 'peer-snapin'], $override + $io);
};
$pull = static function (array $override = []) use ($answer): int {
    return $answer($override)['status'];
};

$t->check('stored hash and byte count returned intact', 200 === $pull() && $received === $bytes);
$t->check(
    'the checked file itself is sent, not a copy of it',
    fileinode($path) === $sent['ino'] && realpath($path) === realpath($sent['name'])
);
$t->check('the lock is held during the send, and free after it', 1 === $sent['held'] && 0 === $held);
file_put_contents($path, str_repeat('x', strlen($bytes)));
$t->check('same size with a different SHA-512 is refused, and the lock is free', 409 === $pull() && 0 === $held);
file_put_contents($path, substr($bytes, 1));
$t->check('truncated file refused before streaming', 409 === $pull());
file_put_contents($path, $bytes . 'more');
$t->check('a longer file is refused', 409 === $pull());
file_put_contents($path, $bytes);

// A download over the limit waits. It is refused before the hash.
$busy = $answer([
    'peerSnapinSlot' => static fn (): ?callable => null,
    'sendSnapin' => static function (): bool {
        throw new \LogicException('a refused download was sent');
    },
]);
$t->check(
    'no free lock answers 429 with the seconds to wait, and sends nothing',
    429 === $busy['status'] && SnapinTransfer::RETRY_AFTER === ($busy['retryAfter'] ?? null)
);
$content = (string)file_get_contents(__DIR__ . '/../packages/web/service/content.php');
$t->check('content.php sends those seconds as Retry-After', 1 === preg_match(
    '/if \(isset\(\$answer\[\'retryAfter\'\]\)\) \{\s*header\(\'Retry-After: \' \. \(int\)\$answer\[\'retryAfter\'\]\);/',
    $content
));

// The path: one plain name inside the node's snapin folder.
file_put_contents($root . '/outside.bin', $bytes);
$good = $grant;
$grant = ['file' => '../outside.bin'] + $good;
$t->check('a name with .. is refused', 409 === $pull());
$grant = ['file' => '..'] + $good;
$t->check('the parent folder is refused', 409 === $pull());
symlink($root . '/outside.bin', $root . '/snapins/link.bin');
$grant = ['file' => 'link.bin'] + $good;
$t->check('a symlink is refused', 409 === $pull());
symlink($path, $root . '/snapins/inner.bin');
$grant = ['file' => 'inner.bin'] + $good;
$t->check('a symlink to a file inside the folder is refused too', 409 === $pull());
file_put_contents($root . '/snapins/swap.bin', $bytes);
$swapped = ['file' => 'swap.bin'] + $good;
PeerSnapinSwap::$swap = [$root . '/snapins/swap.bin', $root . '/outside.bin'];
stream_wrapper_unregister('file');
stream_wrapper_register('file', PeerSnapinSwap::class);
$file = SnapinTransfer::verifiedFile($root . '/snapins', $swapped);
$t->check(
    'a file swapped for a symlink between the check and the open is refused',
    is_link($root . '/snapins/swap.bin') && false === $file
);
$grant = $good;

// A write during the hash. Another process moves the times of a file whose
// bytes stay right, so only the second look at the open file can tell.
$large = $root . '/snapins/large.bin';
$fh = fopen($large, 'wb');
ftruncate($fh, 64 * 1024 * 1024);
fclose($fh);
$steady = ['node' => 7, 'file' => 'large.bin', 'size' => 64 * 1024 * 1024, 'sha512' => hash_file('sha512', $large)];
set_time_limit(600);
$file = SnapinTransfer::verifiedFile($root . '/snapins', $steady);
$t->check('a large file that nobody writes is served', is_resource($file) && 0 === ftell($file));
$t->check('the time limit of the request does not stop the hash', '0' === (string)ini_get('max_execution_time'));
$child = proc_open([PHP_BINARY, __FILE__, 'touch', $large], [], $pipes);
for ($i = 0; $i < 2000 && !is_file($large . '.ready'); $i++) {
    usleep(5000);
    clearstatcache();
}
$t->check('setup: the other process writes', is_file($large . '.ready'));
$t->check('a file changed during the hash is refused', false === SnapinTransfer::verifiedFile($root . '/snapins', $steady));
unlink($large . '.ready');
proc_close($child);

$t->check('peer token never becomes an agent snapin token',
    401 === ContentEndpoint::handle($bearer, ['kind' => 'snapin', 'task' => '1'], $io)['status']);
$t->check('peer token never becomes an upload token',
    401 === ContentEndpoint::handle($bearer, ['op' => 'put'], $io)['status']);
$t->check('agent-shaped token never consults peer grants',
    401 === ContentEndpoint::handle(str_repeat('b', 64), ['kind' => 'peer-snapin'], $io)['status']);
$t->check('non-TLS and non-GET paths are refused',
    401 === $pull(['peerSnapinHttps' => static fn (): bool => false])
    && 401 === $pull(['method' => static fn (): string => 'HEAD']));
$t->check('a withdrawn grant does not serve the file', 401 === $pull(['peerSnapinGrant' => static fn (): ?array => null]));
$t->check('a nonlocal node is refused', 401 === $pull(['isLocal' => static fn (): bool => false]));
$t->check('a failed sender cannot report success', 500 === $pull(['sendSnapin' => static function ($file): bool {
    fclose($file);
    return false;
}]) && 0 === $held);

// The real TLS test of the content request. A header is not TLS.
$server = $_SERVER;
foreach ([
    'plain HTTP' => [[], false],
    'a forwarded header alone' => [['HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '192.0.2.1'], false],
    'TLS' => [['HTTPS' => 'on'], true],
] as $what => [$vars, $want]) {
    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    $_SERVER = $vars + $_SERVER;
    $t->check("$what: the HTTPS test answers " . var_export($want, true), $want === SnapinTransfer::isHttps());
}
$_SERVER = $server;
$t->finish();
