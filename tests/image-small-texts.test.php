<?php
/**
 * Two small texts of the image pages (#4079).
 *
 *  - "Disks and Partitions" names the file system LVM2_member "LVM", and
 *    prints every other name as the capture reported it;
 *  - the third choice of "Remove dead UEFI boot entries" is short enough for a
 *    phone, and still posts 2.
 *
 * Requires no database.
 *
 * Usage: php tests/image-small-texts.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\ImageManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-small-texts');
$t = new FogChecks();

// The File System cell of a disk with one partition.
$cell = static function (?string $fs): ?string {
    ob_start();
    FogTestHarness::callStatic(ImageManagement::class, '_diskRows', [['number' => 1, 'size' => 512110190592, 'partitions' => [[
        'number' => 1, 'size' => 104857600, 'fs' => $fs, 'encryption' => 'none',
        'method' => 'used', 'reason' => '', 'resize' => false, 'encrypted' => false
    ]]]]);
    preg_match_all('#<td>(.*?)</td>#s', (string)ob_get_clean(), $cells);
    return $cells[1][2] ?? null;
};
$t->check('LVM2_member shows as LVM', 'LVM' === $cell('LVM2_member'));
$t->check('ntfs shows as ntfs', 'ntfs' === $cell('ntfs'));
$t->check('no file system shows as "Not known"', 'Not known' === $cell(null));

$t->check(
    'the third choice has the short label and the value 2',
    false !== strpos(
        (string)FogTestHarness::callStatic(ImageManagement::class, '_cleanBootEntriesSelect', [0]),
        '<option value="2">Also remove disconnected disk entries</option>'
    )
);

$t->finish();
