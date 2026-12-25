<?php
/** The native content dispatcher serves an authorized, SHA-512 verified snapshot. */
require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('peer-snapin-content');

use FOG\Net\ContentEndpoint;
use FOG\Net\SnapinTransfer;

$t = new FogChecks();
$path = (string)tempnam(sys_get_temp_dir(), 'snapin-peer-');
register_shutdown_function(static function () use ($path): void {
    @unlink($path);
});
$bytes = 'peer snapin fixture';
file_put_contents($path, $bytes);
$grant = ['node' => 7, 'file' => basename($path), 'size' => strlen($bytes), 'sha512' => hash('sha512', $bytes)];
$received = '';
$io = [
    'method' => static fn (): string => 'GET',
    'peerSnapinHttps' => static fn (): bool => true,
    'peerSnapinGrant' => static fn (string $token): array => $grant,
    'rows' => static fn (string $sql, array $binds): array => [['ngmHostname' => 'local', 'ngmSnapinPath' => dirname($path)]],
    'isLocal' => static fn (string $address): bool => true,
    'sendSnapin' => static function ($file, string $snapshot) use (&$received): bool {
        $received = (string)stream_get_contents($file);
        fclose($file);
        return true;
    },
];
$bearer = SnapinTransfer::PREFIX . str_repeat('a', 64);
$pull = static function (array $override = []) use ($bearer, $io): int {
    return ContentEndpoint::handle($bearer, ['kind' => 'peer-snapin'], $override + $io)['status'];
};

$t->check('stored hash and byte count returned intact', 200 === $pull() && $received === $bytes);
file_put_contents($path, str_repeat('x', strlen($bytes)));
$t->check('same size with a different SHA-512 is refused', 409 === $pull());
file_put_contents($path, substr($bytes, 1));
$t->check('truncated file refused before streaming', 409 === $pull());
file_put_contents($path, $bytes);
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
}]));
$t->finish();
