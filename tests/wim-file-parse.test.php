<?php
/**
 * WimFile::parse() reads the editions of a WIM file, and refuses each file
 * that FOG cannot deploy with its own text (#3574).
 *
 * THE RISK. The file comes from an admin, so any byte of it can be wrong. A
 * file that parses with the wrong size or index erases a disk for nothing.
 *
 * Each case builds a header and an XML part of its own; no real WIM is needed.
 *
 * Usage: php tests/wim-file-parse.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Util\WimFile;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/wim-file.php';

FogTestHarness::boot('wim-file-parse');
$t = new FogChecks();

/**
 * Parses bytes.
 *
 * @param string $bytes The file.
 *
 * @return array [the editions or null, "code text" of the refusal or '']
 */
$parse = static function (string $bytes): array {
    $read = static function (int $offset, int $length) use ($bytes): string {
        $got = substr($bytes, $offset, $length);
        if ($length !== strlen($got)) {
            throw new \RuntimeException("read past the end at $offset");
        }
        return $got;
    };
    try {
        return [WimFile::parse($read, strlen($bytes)), ''];
    } catch (\Exception $e) {
        return [null, $e->getCode() . ' ' . $e->getMessage()];
    }
};

const NOT_WIM = '409 image.wim is not a WIM file.';
const SOLID = '409 This is an ESD file (solid compression), also when its name ends in .wim. Convert the edition you need on a Windows computer: dism /Export-Image /SourceImageFile:install.esd /SourceIndex:N /DestinationImageFile:image.wim /Compress:max /CheckIntegrity';
const SPLIT = '409 This is one part of a split WIM file (.swm). Export it to one file on a Windows computer: dism /Export-Image /SourceImageFile:install.swm /SWMFile:install*.swm /SourceIndex:N /DestinationImageFile:image.wim /Compress:max /CheckIntegrity';
const PARTIAL = '409 image.wim is not complete. Wait until the copy is done, or copy it again.';
const NO_LIST = '409 FOG cannot read the list of editions in image.wim.';

$home = wimImage(1, 'Windows 11 Home', 'Core');
$pro = wimImage(2, 'Windows 11 Pro');

// ---------------------------------------------------------- a good file

list($got, $why) = $parse(wimFile([$home, $pro]));
$t->check(
    'two editions, with the TOTALBYTES and NAME outside WINDOWS: ' . json_encode($got) . $why,
    [
        ['index' => 1, 'name' => 'Windows 11 Home', 'edition' => 'Core', 'arch' => 'x86_64', 'appliedBytes' => 1000, 'refusal' => ''],
        ['index' => 2, 'name' => 'Windows 11 Pro', 'edition' => 'Professional', 'arch' => 'x86_64', 'appliedBytes' => 2000, 'refusal' => '']
    ] === $got
);
list($got) = $parse(wimFile([$pro, $home]));
$t->check('the list is in the order of the index', [1, 2] === array_column((array)$got, 'index'));
list($got) = $parse(wimFile([wimImage(1, 'NAME', 'Core', ['display' => 'Caf&#233; &amp; &lt;b&gt; &quot;x&quot; &#x4E2D;'])]));
$t->check('DISPLAYNAME wins, with its entities decoded once: ' . json_encode($got), 'Café & <b> "x" 中' === ($got[0]['name'] ?? null));
list($got) = $parse(wimFile([wimImage(1, 'a &amp;lt; b')]));
$t->check('an escaped entity is decoded once', 'a &lt; b' === ($got[0]['name'] ?? null));
foreach ([0 => 'i386', 9 => 'x86_64', 12 => 'arm64', 5 => '', 6 => ''] as $arch => $want) {
    list($got) = $parse(wimFile([wimImage(1, 'x', 'Core', ['arch' => $arch])]));
    $t->check("ARCH $arch is '$want'", $want === ($got[0]['arch'] ?? null));
}
$many = [];
for ($i = 1; $i <= 12; $i++) {
    $many[] = wimImage($i, "E$i");
}
list($got) = $parse(wimFile($many));
$t->check('twelve editions keep their numbers', range(1, 12) === array_column((array)$got, 'index'));
for (; $i <= 1001; $i++) {
    $many[] = wimImage($i, "E$i");
}
list($got, $why) = $parse(wimFile(array_slice($many, 0, 1000)));
$t->check("a thousand editions are read$why", 1000 === count((array)$got));
$tooMany = '409 image.wim has more than 1000 images, and FOG reads no more than that. Export the edition you need to a file of its own.';
foreach ([1001 => 'the right count', 1 => 'a count of 1'] as $count => $what) {
    list($got, $why) = $parse(wimFile($many, ['count' => $count]));
    $t->check("1001 editions with $what in the header are refused: $why", null === $got && $tooMany === $why);
}
$t->check('no XML extension in the parser', 0 === preg_match('/simplexml|\bDOM|XMLReader|xml_parser/', (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Util/WimFile.php'
)));

// ------------------------------------------------ an index that is refused

$refused = 'Index %d has no Windows installation that FOG can deploy.';
$one = [
    'no WINDOWS element' => wimImage(1, 'data', '', ['windows' => false]),
    'EDITIONID WindowsPE' => wimImage(1, 'pe', 'WindowsPE'),
    'EDITIONID windowspe' => wimImage(1, 'pe', 'windowspe'),
    'INSTALLATIONTYPE WINDOWSPE' => wimImage(1, 'pe', 'Core', ['type' => 'WINDOWSPE']),
    'TOTALBYTES 0' => wimImage(1, 'x', 'Core', ['bytes' => '0']),
    'TOTALBYTES -1' => wimImage(1, 'x', 'Core', ['bytes' => '-1']),
    'TOTALBYTES 1.5' => wimImage(1, 'x', 'Core', ['bytes' => '1.5']),
    'TOTALBYTES empty' => wimImage(1, 'x', 'Core', ['bytes' => '']),
    'TOTALBYTES of 19 digits' => wimImage(1, 'x', 'Core', ['bytes' => '9999999999999999999']),
];
foreach ($one as $what => $image) {
    list($got, $why) = $parse(wimFile([$image, $pro]));
    $t->check(
        "$what: only that index is refused" . $why,
        sprintf($refused, 1) === ($got[0]['refusal'] ?? null) && '' === ($got[1]['refusal'] ?? null)
    );
}
list($got) = $parse(wimFile([wimImage(1, 'Microsoft Windows PE (amd64)', 'WindowsPE', ['type' => 'WindowsPE']),
    wimImage(2, 'Microsoft Windows Setup (amd64)', 'WindowsPE', ['type' => 'WindowsPE'])]));
$t->check('boot.wim: both indexes are refused', [sprintf($refused, 1), sprintf($refused, 2)] === array_column((array)$got, 'refusal'));

// ------------------------------------------------- a file that is refused

$good = [$home, $pro];
$limit = 8388608;
$cases = [
    'an empty file' => ['', NOT_WIM],
    'a header of 207 bytes' => [substr(wimFile($good), 0, 207), NOT_WIM],
    'another magic' => [wimFile($good, ['magic' => "WLPWM\0\0\0"]), NOT_WIM],
    'another version' => [wimFile($good, ['version' => 0x10d01]), NOT_WIM],
    'the version of an ESD' => [wimFile($good, ['version' => 0xe00]), SOLID],
    'the solid flag alone' => [wimFile($good, ['flags' => 0x80000]), SOLID],
    'solid wins over split and incomplete' => [wimFile($good, ['flags' => 0x80048, 'parts' => 3]), SOLID],
    'the split flag' => [wimFile($good, ['flags' => 0x8]), SPLIT],
    'part 1 of 2 with no flag' => [wimFile($good, ['parts' => 2]), SPLIT],
    'part 2' => [wimFile($good, ['part' => 2, 'parts' => 2]), SPLIT],
    'split wins over incomplete' => [wimFile($good, ['flags' => 0x48]), SPLIT],
    'write in progress' => [wimFile($good, ['flags' => 0x40]), PARTIAL],
    'an offset past the end' => [wimFile($good, ['offset' => 1 << 40]), PARTIAL],
    'an offset of 2^63' => [wimFile($good, ['offset' => PHP_INT_MIN]), PARTIAL],
    'an offset of 2^64 - 1' => [wimFile($good, ['offset' => -1]), PARTIAL],
    'an offset of 2^63 - 1, so the sum overflows' => [wimFile($good, ['offset' => PHP_INT_MAX]), PARTIAL],
    'a file that ends inside the XML' => [substr(wimFile($good), 0, -2), PARTIAL],
    'a size of 2^56 - 1' => [wimFile($good, ['xmlbytes' => 0x00ffffffffffffff]), PARTIAL],
    'compressed XML' => [wimFile($good, ['xmlflags' => 6]), NO_LIST],
    'no XML' => [wimFile($good, ['xmlbytes' => 0]), NO_LIST],
    'XML of 8 MiB and 2 bytes' => [wimFile($good, ['raw' => "\xff\xfe" . str_repeat("a\0", $limit / 2)]), NO_LIST],
    'XML with no BOM' => [wimFile($good, ['raw' => mb_convert_encoding('<WIM>' . $home . $pro . '</WIM>', 'UTF-16LE')]), NO_LIST],
    'XML in UTF-8' => [wimFile($good, ['raw' => '<WIM>' . $home . $pro . '</WIM>']), NO_LIST],
    'XML of an odd length' => [wimFile($good, ['raw' => "\xff\xfe<\0W"]), NO_LIST],
    'half a surrogate pair' => [wimFile([$home], ['raw' => "\xff\xfe" . mb_convert_encoding($home, 'UTF-16LE') . "\x00\xd8"]), NO_LIST],
    'zeros where the XML goes' => [wimFile($good, ['raw' => str_repeat("\0", 400)]), NO_LIST],
    'a DOCTYPE' => [wimFile($good, ['xml' => '<!DOCTYPE WIM>' . $home . $pro]), NO_LIST],
    'an ENTITY' => [wimFile($good, ['xml' => '<!ENTITY a "b">' . $home . $pro]), NO_LIST],
    'a CDATA' => [wimFile([$home], ['xml' => str_replace('Windows 11 Home', '<![CDATA[x]]>', $home)]), NO_LIST],
    'a comment' => [wimFile($good, ['xml' => $home . '<!-- ' . $pro . ' -->']), NO_LIST],
    'no image' => [wimFile([]), NO_LIST],
    'a doubled index' => [wimFile([$home, $home]), NO_LIST],
    'an index that is missing' => [wimFile([$home, wimImage(3, 'x')]), NO_LIST],
    'an index of 0' => [wimFile([wimImage(0, 'x')]), NO_LIST],
    'an index with a zero in front' => [wimFile([str_replace('INDEX="1"', 'INDEX="01"', $home)]), NO_LIST],
    'an index that is no number' => [wimFile([str_replace('INDEX="1"', 'INDEX="x"', $home)]), NO_LIST],
    'an image count of 3 for 2 images' => [wimFile($good, ['count' => 3]), NO_LIST],
    'an image count of 4 billion' => [wimFile($good, ['count' => 0xffffffff]), NO_LIST],
    'an IMAGE that does not end' => [wimFile($good, ['xml' => $home . substr($pro, 0, -8)]), NO_LIST],
];
foreach ($cases as $what => list($bytes, $want)) {
    list($got, $why) = $parse($bytes);
    $t->check("$what: $why", null === $got && $want === $why);
}
$bytes = "\xff\xfe" . mb_convert_encoding($home, 'UTF-16LE');
$bytes .= str_repeat("a\0", ($limit - strlen($bytes)) / 2);
list($got) = $parse(wimFile([$home], ['raw' => $bytes]));
$t->check('XML of exactly 8 MiB is read', $limit === strlen($bytes) && 1 === count((array)$got));

$thrown = null;
try {
    WimFile::parse(static function () {
        throw new \RuntimeException('the session dropped');
    }, 5000);
} catch (\Exception $e) {
    $thrown = $e;
}
$t->check('a read that throws is not taken for an answer about the file', $thrown instanceof \RuntimeException);

$t->finish();
