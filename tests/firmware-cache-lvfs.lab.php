<?php
/**
 * Proves the LVFS firmware cache against the real LVFS (#2465).
 *
 * tests/firmware-cache.test.php proves the fetcher against a local web
 * server. Only the real LVFS proves the two things a test cannot fake:
 *
 *   1. The production fetcher writes the metadata whole. jcat-tool checks
 *      the LVFS PKCS#7 signature of firmware.xml.zst against the fwupd
 *      public keys, and a cut or changed file fails it.
 *   2. The LVFS answers a CAB URL with a 302 to r2.fwupd.org, and the
 *      fetcher follows it. The stored CAB must have the SHA-256 that the
 *      metadata gives for it.
 *
 * It calls FirmwareCache::resolve() for the pair and for the smallest CAB in
 * the metadata, through the production fetcher. The host gate is answered
 * by the test harness's fake database, as a host with a Firmware Update task
 * in progress, so no FOG server, database or host is touched.
 *
 * Needs: outbound HTTPS to cdn.fwupd.org and r2.fwupd.org, jcat-tool, zstd,
 * and the fwupd metadata keys in /etc/pki/fwupd-metadata (the fwupd
 * package). It downloads the metadata (a few MB) and one CAB.
 *
 * A lab script, not a suite test: tests/run-all.sh runs only *.test.php and
 * *.test.sh, so CI never depends on the LVFS.
 *
 * Usage: php tests/firmware-cache-lvfs.lab.php [<empty directory>]
 * Exit status 0 = both proofs pass, 1 = either fails.
 *
 * PHP version 7.4+
 *
 * @category FirmwareCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\FirmwareCache;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/firmware-task-fixture.php';

// System's constructor defines this at boot; the harness does not boot it.
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '0.0.0-lab');
}

const LAB_MAC = '52:54:00:24:57:01';
const LAB_KEYS = '/etc/pki/fwupd-metadata';

FogTestHarness::boot('firmware-cache-lab');
$db = FogTestHarness::fakeDb();
$db->responder = firmwareTaskResponder(LAB_MAC, function () {
    return [
        'hasTask' => true,
        'type' => TaskType::FIRMWARE_UPDATE,
        'state' => TaskState::getProgressState(),
    ];
});

$dir = $argv[1] ?? sys_get_temp_dir() . '/fog-firmware-lab-' . getmypid();
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    fwrite(STDERR, "cannot create $dir\n");
    exit(1);
}
$dir = (string)realpath($dir);
echo "cache directory: $dir\n";
$cache = new FirmwareCache($dir);

// 1. The metadata pair, and its signature.
$xml = $cache->resolve(LAB_MAC, 'firmware.xml.zst', '');
$jcat = $cache->resolve(LAB_MAC, 'firmware.xml.zst.jcat', '');
if (null === $xml || null === $jcat) {
    fwrite(STDERR, "FAIL: the metadata pair was not fetched\n");
    exit(1);
}
printf("metadata: %d bytes, signature: %d bytes\n", filesize($xml), filesize($jcat));
$out = (string)shell_exec(
    'jcat-tool --public-keys ' . escapeshellarg(LAB_KEYS)
    . ' --prefix ' . escapeshellarg($dir)
    . ' --kind pkcs7 verify ' . escapeshellarg($jcat) . ' 2>&1'
);
echo $out;
$signed = 1 === preg_match('/PASSED\s+pkcs7/', $out);
echo ($signed ? 'ok' : 'FAIL') . "    jcat-tool: the metadata signature verifies\n";

// 2. The smallest CAB in the metadata, with its container SHA-256: the
// sha256 checksum with no target attribute. A target="content" checksum is
// the hash of the payload inside the CAB.
$plain = $dir . '/firmware.xml';
exec('zstd -dcf ' . escapeshellarg($xml) . ' > ' . escapeshellarg($plain), $ignored, $rc);
if (0 !== $rc) {
    fwrite(STDERR, "FAIL: zstd could not decompress the metadata\n");
    exit(1);
}
$best = null;
$reader = new \XMLReader();
$reader->open($plain);
while ($reader->read()) {
    if (\XMLReader::ELEMENT !== $reader->nodeType
        || 'artifact' !== $reader->name
        || 'binary' !== $reader->getAttribute('type')
    ) {
        continue;
    }
    $node = simplexml_import_dom($reader->expand(new \DOMDocument()));
    $name = basename((string)$node->location);
    $sha = '';
    foreach ($node->checksum as $checksum) {
        if ('sha256' === (string)$checksum['type'] && !isset($checksum['target'])) {
            $sha = (string)$checksum;
        }
    }
    $size = 0;
    foreach ($node->size as $sized) {
        if ('download' === (string)$sized['type']) {
            $size = (int)$sized;
        }
    }
    if ($size > 0
        && 1 === preg_match(FirmwareCache::CAB_NAME, $name)
        && 1 === preg_match(FirmwareCache::SHA256, $sha)
        && (null === $best || $size < $best['size'])
    ) {
        $best = ['name' => $name, 'sha' => $sha, 'size' => $size];
    }
}
$reader->close();
@unlink($plain);
if (null === $best) {
    fwrite(STDERR, "FAIL: no CAB with a container SHA-256 in the metadata\n");
    exit(1);
}
printf("CAB: %s, %d bytes, sha256 %s\n", $best['name'], $best['size'], $best['sha']);
$cab = $cache->resolve(LAB_MAC, $best['name'], $best['sha']);
$stored = null === $cab ? '' : (string)hash_file('sha256', $cab);
echo "stored sha256: $stored\n";
$matched = $best['sha'] === $stored;
echo ($matched ? 'ok' : 'FAIL') . "    the stored CAB has the SHA-256 the metadata gives\n";

FogTestHarness::verdict($signed && $matched ? 0 : 1);
