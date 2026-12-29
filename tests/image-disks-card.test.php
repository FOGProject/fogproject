<?php
/**
 * The card "Disks and Partitions" of the image Information tab (#4031).
 *
 * It renders ImageManagement::imageInformation() for an image with facts, one
 * with none, one whose facts are of an older generation, a WIM image and a WIM
 * edition. The facts are read by the real CaptureFacts::forImages() from the
 * row that a stub database answers.
 *
 * THE RISK. A computer on the network sends the facts, so each value must be
 * text on the page. A size that is not known must not read as 0.
 *
 * Usage: php tests/image-disks-card.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Architecture;
use FOG\Items\Image;
use FOG\Pages\ImageManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-disks-card');
$fake = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGPage', 'FOGCollapseBox', '[collapse]');
FogTestHarness::setStatic('FOGPage', 'FOGCloseBox', '[close]');
$t = new FogChecks();

const CARD_IMAGE = 7;

// The rows of images with facts. The image is at generation 4.
$stored = new \ArrayObject();
$fake->responder = static function ($sql) use ($stored) {
    return false === strpos($sql, '`imageCaptureFacts` IS NOT NULL') ? null : $stored->getArrayCopy();
};
$render = static function (?array $disks, array $fields = [], int $generation = 4) use ($stored): string {
    $stored->exchangeArray(null === $disks ? [] : [[
        'imageID' => CARD_IMAGE,
        'imagePath' => 'win11',
        'imageGeneration' => 4,
        'imageCaptureFacts' => json_encode(['generation' => $generation, 'path' => 'win11', 'disks' => $disks])
    ]]);
    $image = new Image();
    $fields += [
        'id' => CARD_IMAGE, 'engine' => 'partclone', 'arch' => new Architecture(), 'srvsize' => 1024, 'size' => '2048:'
    ];
    foreach ($fields as $name => $value) {
        $image->set($name, $value);
    }
    $page = (new \ReflectionClass(ImageManagement::class))->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty($page, 'obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, $image);
    ob_start();
    $page->imageInformation();
    return (string)ob_get_clean();
};
// The rows of the table body. Each one is the list of its cells, as HTML.
$rows = static function (string $html): array {
    $body = explode('</tbody>', explode('<tbody>', $html)[1] ?? '')[0];
    preg_match_all('#<tr>(.*?)</tr>#s', $body, $found);
    return array_map(static function (string $row): array {
        preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#s', $row, $cells);
        return $cells[1];
    }, $found[1]);
};
$part = static function (array $more = []): array {
    return $more + [
        'number' => 1, 'size' => 104857600, 'fs' => 'vfat', 'encryption' => 'none',
        'method' => 'used', 'reason' => '', 'resize' => false, 'encrypted' => false
    ];
};
$disk = static function (array $parts, array $more = []): array {
    return $more + ['number' => 1, 'size' => 512110190592, 'partitions' => $parts];
};
$title = '<h4 class="card-title">Disks and Partitions</h4>';

// ------------------------------------------------------- the example facts

$luks = $part([
    'number' => 3, 'size' => 510000000000, 'fs' => null, 'encryption' => 'luks',
    'method' => 'raw', 'reason' => 'it is LUKS version 1', 'encrypted' => true
]);
$html = $render([$disk([$part(), $luks])]);
$t->check(
    'the tab starts with the card',
    0 === strpos($html, '<div class="card card-primary card-outline"><div class="card-header">' . $title)
);
$card = explode('<h4 class="card-title">Architecture</h4>', $html)[0];
$t->check('the header has the collapse and close tools', false !== strpos($card, '<div class="card-tools float-end">[collapse][close]</div>'));
$t->check(
    'the table has the classes of the Integrity tab',
    false !== strpos($card, '<div class="card-body table-responsive"><table class="table table-sm table-striped mb-0">')
);
preg_match_all('#<th>(.*?)</th>#', explode('</thead>', $card)[0], $headings);
$t->check(
    'the headings are those of the issue',
    ['Partition', 'Size', 'File System', 'Encryption', 'Capture', 'Can Be Resized', 'Stored Data Encrypted'] === $headings[1]
);
$t->check(
    'the example facts give the rows of the issue',
    [
        ['Disk 1 (476.94 GiB)'],
        ['1', '100.00 MiB', 'vfat', 'None', 'Used blocks', 'No', 'No'],
        ['3', '474.97 GiB', 'Not known', 'LUKS', 'Raw copy<div class="text-muted">it is LUKS version 1</div>', 'No', 'Yes']
    ] === $rows($html)
);
$t->check('a line under the table says who reported it', false !== strpos($card, '</table><p class="form-text mb-0">The computer reported this at the capture.</p>'));
$t->check('the card has no control, script or style', 0 === preg_match('#<(button|form|input|select|a|script|style|link)\b|\sstyle=#', $card));

// -------------------------------------------------------- order, and labels

$t->check(
    'two disks give two heading rows, and disks and partitions are in number order',
    [
        ['Disk 1 (476.94 GiB)'],
        ['2', '100.00 MiB', 'vfat', 'None', 'Used blocks', 'No', 'No'],
        ['10', '100.00 MiB', 'vfat', 'None', 'Used blocks', 'No', 'No'],
        ['Disk 2 (Not known)'],
        ['No partitions']
    ] === $rows($render([
        $disk([], ['number' => 2, 'size' => null]),
        $disk([$part(['number' => 10]), $part(['number' => 2])])
    ]))
);
// The cell of a column when a field of the partition has this value.
$cell = static function (int $column, array $more) use ($render, $disk, $part, $rows): ?string {
    return $rows($render([$disk([$part($more)])]))[1][$column] ?? null;
};
foreach (
    ['used' => 'Used blocks', 'raw' => 'Raw copy', 'mixed' => 'Used blocks and raw copy', 'uuid' => 'UUID only'] as $word => $label
) {
    $t->check("method $word is \"$label\"", $label === $cell(4, ['method' => $word]));
}
foreach (
    ['bitlocker' => 'BitLocker', 'luks' => 'LUKS', 'none' => 'None', 'unknown' => 'Unknown'] as $word => $label
) {
    $t->check("encryption $word is \"$label\"", $label === $cell(3, ['encryption' => $word]));
}
$t->check('resize true is Yes', 'Yes' === $cell(5, ['resize' => true]));
$t->check(
    'each null is "Not known"',
    ['1', 'Not known', 'Not known', 'Not known', 'Not known', 'Not known', 'Not known'] === $rows($render([$disk([$part([
        'size' => null, 'fs' => null, 'encryption' => null, 'method' => null, 'resize' => null, 'encrypted' => null
    ])])]))[1]
);

// ------------------------------------------------------ text from a computer

$t->check(
    'a reason with a script shows as text',
    'Raw copy<div class="text-muted">&lt;script&gt;alert(1)&lt;/script&gt;</div>'
        === $cell(4, ['method' => 'raw', 'reason' => '<script>alert(1)</script>'])
);
$t->check('a file system with a tag shows as text', '&lt;b&gt;' === $cell(2, ['fs' => '<b>']));

// ------------------------------------------- no facts, WIM, the other cards

$unknown = '<div class="card-body table-responsive"><span class="text-muted">Not known &mdash; '
    . 'FOG records this at the next capture, with a FOS version that sends it.</span></div></div>';
$none = $render(null);
$t->check('no facts show "Not known", and no table', false !== strpos($none, $title) && false !== strpos($none, $unknown) && false === strpos($none, '<table'));
$t->check('facts of an older generation show "Not known"', $none === $render([$disk([$part()])], [], 3));

$wim = $render([$disk([$part()])], ['engine' => 'wim']);
$t->check('a WIM image has no card', false === strpos($wim, 'Disks and Partitions') && false === strpos($wim, '<table'));
$t->check('a WIM edition has no card', $wim === $render([$disk([$part()])], ['engine' => 'wim', 'wimSourceID' => 3]));
preg_match_all('#<h4 class="card-title">(.*?)</h4>#', $wim, $titles);
$t->check('the other cards are there, in order', ['Architecture', 'Sector Size', 'On Server Size', 'Host HDD Size'] === $titles[1]);
$t->check('the other cards follow the new one, unchanged', '' !== $wim && $wim === substr($html, -strlen($wim)));

$t->finish();
