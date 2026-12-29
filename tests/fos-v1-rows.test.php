<?php
/**
 * The v1 kernel and initrd rows, byte for byte.
 *
 * v1 is frozen. The walk over the releases and assets of FOS is shared with
 * v2 (RouteSystem), so these rows are pinned as literals for each of the four
 * release name branches, with the download URL pinned and not pinned.
 *
 * Usage: php tests/fos-v1-rows.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Router\RouteSystem;

FogTestHarness::boot('fos-v1-rows');
date_default_timezone_set('UTC');
$t = new FogChecks();

$release = static function (string $name, string $tag, int $day, array $assets, $base = null) {
    $base = $base ?? 'https://github.com/FOGProject/fos/releases/download/' . $tag . '/';

    return (object)[
        'name' => $name,
        'tag_name' => $tag,
        'body' => "Linux kernel 6.1.1\nBuildroot 2024.02\n",
        'assets' => array_map(
            static function ($asset) use ($base, $day) {
                return (object)[
                    'name' => $asset,
                    'browser_download_url' => $base . $asset,
                    'created_at' => sprintf('2026-01-%02dT12:00:00Z', $day),
                ];
            },
            $assets
        ),
    ];
};
$feed = [
    $release('FOG 1.5.10 kernels', '20260101-000001', 1, ['bzImage', 'arm_Image', 'bzImage32', 'init.xz']),
    $release('Latest FOS', '20260102-000002', 2, ['bzImage']),
    $release('EXPERIMENTAL test kernels', '20260103-000003', 3, ['bzImage']),
    $release('Test & "custom" <build>', '20260104-000004', 4, ['bzImage']),
    $release('Latest mirror', '20260105-000005', 5, ['bzImage'], 'https://example.invalid/x/'),
];

/** One v1 row. */
$row = static function ($id, $date, $created, $version, $type, $arch, $download, $tag) {
    return [
        'id' => $id,
        'date' => $date,
        'created' => $created,
        'version' => $version,
        'type' => $type,
        'arch' => $arch,
        'download' => $download,
        'tag_name' => $tag,
    ];
};
$kernel = '../management/index.php?node=kernels&sub=kernel&file=';
$initrd = '../management/index.php?node=kernels&sub=initrd&file=';
$dl = 'aHR0cHM6Ly9naXRodWIuY29tL0ZPR1Byb2plY3QvZm9zL3JlbGVhc2VzL2Rvd25sb2FkLzIwMjYwMT';
$files = [
    'bz1' => $dl . 'AxLTAwMDAwMS9iekltYWdl',
    'arm1' => $dl . 'AxLTAwMDAwMS9hcm1fSW1hZ2U',
    'bz321' => $dl . 'AxLTAwMDAwMS9iekltYWdlMzI',
    'bz2' => $dl . 'AyLTAwMDAwMi9iekltYWdl',
    'bz3' => $dl . 'AzLTAwMDAwMy9iekltYWdl',
    'bz4' => $dl . 'A0LTAwMDAwNC9iekltYWdl',
    'init1' => $dl . 'AxLTAwMDAwMS9pbml0Lnh6',
];
$badge = '<span class="badge text-bg-warning">experimental</span>';
$escaped = 'Test &amp; &quot;custom&quot; &lt;build&gt;';

// The pinned form encodes the base64 padding, and drops the release whose
// download is not under its own tag.
foreach ([false, true] as $pinned) {
    $label = $pinned ? 'pinned' : 'not pinned';
    $pad = $pinned ? '%3D' : '=';
    $want = [
        $row('Kernel_6_1_1_64', 'January 1, 2026', 1767268800, '6.1.1', 'FOG 1.5.10', 'Intel 64 Bit', $kernel . $files['bz1'] . '&arch=64', '20260101-000001'),
        $row('Kernel_6_1_1_arm64', 'January 1, 2026', 1767268800, '6.1.1', 'FOG 1.5.10', 'ARM 64 Bit', $kernel . $files['arm1'] . $pad . '&arch=arm64', '20260101-000001'),
        $row('Kernel_6_1_1_32', 'January 1, 2026', 1767268800, '6.1.1', 'FOG 1.5.10', 'Intel 32 Bit', $kernel . $files['bz321'] . $pad . '&arch=32', '20260101-000001'),
        $row('Kernel_6_1_1_64', 'January 2, 2026', 1767355200, '6.1.1', 'devel', 'Intel 64 Bit', $kernel . $files['bz2'] . '&arch=64', '20260102-000002'),
        $row('Kernel_6_1_1_64', 'January 3, 2026', 1767441600, '6.1.1', $badge, 'Intel 64 Bit', $kernel . $files['bz3'] . '&arch=64', '20260103-000003'),
        $row('Kernel_6_1_1_64', 'January 4, 2026', 1767528000, '6.1.1', $escaped, 'Intel 64 Bit', $kernel . $files['bz4'] . '&arch=64', '20260104-000004'),
    ];
    if (!$pinned) {
        $want[] = $row('Kernel_6_1_1_64', 'January 5, 2026', 1767614400, '6.1.1', 'devel', 'Intel 64 Bit', $kernel . 'aHR0cHM6Ly9leGFtcGxlLmludmFsaWQveC9iekltYWdl&arch=64', '20260105-000005');
    }
    $got = RouteSystem::kernelOrInitJson($feed, 'kernel', $pinned);
    $t->check("$label kernel rows: " . json_encode($got), json_encode($got) === json_encode($want));
    $got = RouteSystem::kernelOrInitJson($feed, 'initrd', $pinned);
    $want = [
        $row('Initrd_2024_02_64', 'January 1, 2026', 1767268800, '2024.02', 'FOG 1.5.10', 'Intel 64 Bit', $initrd . $files['init1'] . '&arch=64', '20260101-000001'),
    ];
    $t->check("$label initrd rows: " . json_encode($got), json_encode($got) === json_encode($want));
}
$t->check('an unknown type has no rows', RouteSystem::kernelOrInitJson($feed, 'x') === []);
$t->finish();
