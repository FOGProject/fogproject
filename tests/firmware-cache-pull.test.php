<?php
/**
 * A paired cache transfer publishes a generation only after it verifies.
 *
 * The sample catalog exercises the LVFS alias and digest shape. FOS verifies
 * the vendor signature independently.
 */

use FOG\Agent\SoftwareCache;
use FOG\Net\FirmwareCache;
use FOG\Service\ImagePull;
use FOG\Service\RemotePull;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/refused-link.php';

FogTestHarness::boot('firmware-cache-pull');
$t = new FogChecks();
$root = sys_get_temp_dir() . '/fw-pull-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
register_shutdown_function(static function () use ($root): void {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($root);
});
$src = $root . '/source';
$dst = $root . '/destination';
mkdir($src, 0700);
mkdir($dst, 0700);
$free = static function (): int {
    return 2 * SoftwareCache::MIN_FREE_BYTES;
};
$source = new FirmwareCache($src, null, $free);
$target = new FirmwareCache($dst, null, $free);
list($xml, $jcat) = FirmwareCache::METADATA;
$metadata = "\x28\xb5\x2f\xfd" . 'sample metadata';
$signature = (string)gzencode((string)json_encode(['Items' => [[
    'Id' => 'firmware-example-stable.xml.zst',
    'AliasIds' => [$xml],
    'Blobs' => [
        ['Kind' => 1, 'Data' => hash('sha256', $metadata)],
        ['Kind' => 3, 'Data' => '-----BEGIN PKCS7-----' . "\n" . 'synthetic signature'],
    ],
]]]));
$cab = 'CAB data';
$stamp = time() - 172800;
foreach ([$xml => $metadata, $jcat => $signature, 'remote.cab' => $cab] as $name => $body) {
    file_put_contents($src . '/' . $name, $body);
    touch($src . '/' . $name, $stamp);
}
file_put_contents($src . '/.uncommitted.cab', 'unpublished CAB');
file_put_contents($src . '/empty.cab', '');
symlink($src . '/remote.cab', $src . '/linked.cab');
$oversized = fopen($src . '/oversized.cab', 'wb');
if ($oversized === false || !ftruncate($oversized, FirmwareCache::MAX_BYTES + 1)) {
    throw new \RuntimeException('Cannot create a sparse oversized CAB fixture.');
}
fclose($oversized);
file_put_contents($dst . '/local.cab', 'local CAB');
$manifest = $source->manifest() ?? [];
$t->check('the read-only manifest lists the pair and the published CAB only', array_keys($manifest['files'] ?? []) === [$xml, $jcat, 'remote.cab']);
$t->check('the source refuses paths and private cache files', $source->openExport('../local.cab') === null && $source->openExport('.uncommitted.cab') === null);
$t->check('the source does not serve empty, linked or oversized CABs', $source->openExport('empty.cab') === null
    && $source->openExport('linked.cab') === null
    && $source->openExport('oversized.cab') === null);
file_put_contents($src . '/' . $jcat, 'invalid catalog');
$t->check('an invalid source catalog still blocks the export', $source->manifest() === null);
file_put_contents($src . '/' . $jcat, $signature);
touch($src . '/' . $jcat, $stamp);
$read = static function (FirmwareCache $cache, string $name): string {
    $file = $cache->openExport($name);
    if ($file === null) {
        return '';
    }
    try {
        return (string)stream_get_contents($file);
    } finally {
        fclose($file);
    }
};
$transfer = static function (string $name, $out, int $size) use ($source, $read): bool {
    return fwrite($out, $read($source, $name)) === $size;
};
$peer = 'https://192.0.2.10/fog';
$pin = base64_encode(str_repeat('P', 32));
$token = 'test-pairing-credential';
$requests = [];
$transport = new class {
    /** @var int */
    public $status = 200;
};
$transportFailure = ['status' => 0, 'error' => 'connection refused', 'errno' => 7, 'headers' => []];
ImagePull::$fetcher = static function ($url, $options, $onBody) use (&$requests, $transport, $transportFailure, $source, $read): array {
    $requests[] = [$url, $options];
    if ($transport->status === 0) {
        return $transportFailure;
    }
    if ($transport->status !== 200) {
        return ['status' => $transport->status, 'error' => '', 'errno' => 0, 'headers' => []];
    }
    $query = (string)parse_url($url, PHP_URL_QUERY);
    parse_str($query, $params);
    $body = isset($params['file'])
        ? $read($source, $params['file'])
        : (string)json_encode($source->manifest());
    $complete = $onBody(substr($body, 0, 3), 200) && $onBody(substr($body, 3), 200);
    return ['status' => 200, 'error' => $complete ? '' : 'write stopped', 'errno' => $complete ? 0 : 23, 'headers' => []];
};
$remote = static function () use ($peer, $pin, $token, $target): int {
    return RemotePull::pullFirmware($peer, $pin, $token, $target);
};
$t->check('first pull succeeds through the existing pinned fetcher', $remote() === 1);
$t->check('the pull requested the manifest plus every file', count($requests) === 4);
foreach ($requests as list($url, $options)) {
    $t->check('every request used the confirmed HTTPS pairing', strpos($url, $peer . RemotePull::FIRMWARE_PATH) === 0
        && $options[CURLOPT_HTTPHEADER] === ['Authorization: Bearer ' . $token]
        && $options[CURLOPT_PINNEDPUBLICKEY] === 'sha256//' . $pin
        && $options[CURLOPT_FOLLOWLOCATION] === false);
}
$t->check('metadata age was preserved', (int)$target->readiness()['age'] >= 172800);
$t->check('source and destination hashes match', $target->manifest()['files']['remote.cab']['sha256'] === hash('sha256', $cab));
$t->check('a local CAB absent on the source is preserved', $read($target, 'local.cab') === 'local CAB');
$t->check('a second pull succeeds with the same cache contents', $remote() === 1);
$good = $target->manifest();
$active = readlink($dst . '/.current');

$fails = static function (array $doc, callable $fetch) use ($target): bool {
    try {
        $target->publishPull($doc, $fetch);
    } catch (\RuntimeException $error) {
        return true;
    }
    return false;
};
$t->check('an interrupted body fails closed', $fails($manifest, static function (string $name, $out, int $size) use ($transfer): bool {
    if ($name === 'remote.cab') {
        fwrite($out, 'partial');
        return false;
    }
    return $transfer($name, $out, $size);
}));
$t->check('a corrupted CAB with the right length fails SHA-256', $fails($manifest, static function (string $name, $out, int $size) use ($transfer): bool {
    return $name === 'remote.cab'
        ? fwrite($out, str_repeat('x', $size)) === $size
        : $transfer($name, $out, $size);
}));
$t->check('a vanished source fails the transfer', $fails($manifest, static function (): bool {
    return false;
}));
$remoteFails = static function (int $code) use ($remote): bool {
    try {
        $remote();
    } catch (\RuntimeException $error) {
        return $error->getCode() === $code;
    }
    return false;
};
$transport->status = 0;
$t->check('an unreachable HTTPS source is reported', $remoteFails(502));
$transport->status = 403;
$t->check('a source permission refusal is reported', $remoteFails(502));
ImagePull::$fetcher = null;
$incomplete = $manifest;
unset($incomplete['files'][$jcat]);
$t->check('the signature file is mandatory', $fails($incomplete, $transfer));
$malformed = $manifest;
$malformed['files']['../remote.cab'] = $manifest['files']['remote.cab'];
$t->check('a manifest cannot name an external file', $fails($malformed, $transfer));
$badPair = $manifest;
$badCatalog = 'broken signature catalog';
$badPair['files'][$jcat]['sha256'] = hash('sha256', $badCatalog);
$badPair['files'][$jcat]['size'] = strlen($badCatalog);
$t->check('matching transfer digests do not admit a malformed metadata pair', $fails($badPair, static function (string $name, $out, int $size) use ($transfer, $jcat, $badCatalog): bool {
    return $name === $jcat ? fwrite($out, $badCatalog) === $size : $transfer($name, $out, $size);
}));
$t->check('failed pulls never replace the last valid generation', $target->manifest() === $good && readlink($dst . '/.current') === $active);
$t->check('failed pulls remove their staging directories', count((array)glob($dst . '/.cache-*', GLOB_ONLYDIR)) === 2
    && (array)glob($dst . '/.pull-*') === []);

unlink($src . '/remote.cab');
$t->check('a source can publish just the metadata pair', $target->publishPull($source->manifest() ?? [], $transfer) === 0);
$t->check('the existing verified CAB stays available after a metadata-only pull', $target->cabState('remote.cab', hash('sha256', $cab)) === 'available');

// The kernel refuses a hard link to a file that another user owns.
$GLOBALS['fogLinkRefused'] = true;
touch($dst . '/' . readlink($dst . '/.current') . '/local.cab', $stamp);
$t->check('a pull succeeds when a local CAB cannot be linked', $target->publishPull($source->manifest() ?? [], $transfer) === 0);
$t->check('and that CAB is copied with its time', $read($target, 'local.cab') === 'local CAB'
    && filemtime($dst . '/' . readlink($dst . '/.current') . '/local.cab') === $stamp);
$unreadable = $dst . '/' . readlink($dst . '/.current') . '/unreadable.cab';
file_put_contents($unreadable, 'CAB');
chmod($unreadable, 0000);
$t->check('a local CAB that cannot be read does not stop a pull', $target->publishPull($source->manifest() ?? [], $transfer) === 0);
$GLOBALS['fogLinkRefused'] = false;

$before = $target->manifest();
foreach ([$xml, $jcat] as $name) {
    touch($src . '/' . $name, $stamp - 86400);
}
$t->check('a pull from a source with older metadata succeeds', $target->publishPull($source->manifest() ?? [], $transfer) === 0);
$t->check('and the newer local metadata stays', ($target->manifest()['files'][$xml]['mtime'] ?? 0) === $stamp
    && $target->manifest() === $before);

unlink($src . '/' . $jcat);
$t->check('a missing catalog prevents the source from offering the pair', $source->manifest() === null && $source->readiness()['metadata'] === 'missing');

$t->finish();
