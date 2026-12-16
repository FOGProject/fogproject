<?php
/**
 * The image size scanner sizes an image on the group that holds its newest
 * copy (#2961, ADR 0059).
 *
 * THE RISK. A capture can land on a group that is not the image's primary
 * group. The scanner used to look at the images a group is PRIMARY for. After
 * such a capture the primary group's master would size the old copy, and the
 * master of the group that holds the new copy would never size it. This runs
 * the REAL ImageSize and FOGItemScanner through tests/lib/scanner-transcript.php
 * (the stubbed router, models and service base), with the newest-copy rules
 * stubbed: which images have another group as source, and which are flagged in
 * this group. Their SQL runs in tests/image-source-db.test.php.
 *
 * The cases, for a node in group 3:
 *  - image 22 has another group as its source: it is not sized here
 *  - image 33 is flagged in group 3 (not primary): it is sized here
 *  - nothing flagged: the router calls and the list are today's
 *  - the snapin scanner is not changed by either answer
 *
 * Usage: php tests/image-size-newest-copy.test.php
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

$script = __DIR__ . '/lib/scanner-transcript.php';
$dir = dirname(__DIR__) . '/packages/web/src/Service';

/**
 * Runs one scenario of the scanner transcript.
 *
 * @param string $class    ImageSize or SnapinHash.
 * @param array  $scenario The scenario state.
 *
 * @return string The transcript.
 */
function scan($class, array $scenario)
{
    global $script, $dir;
    $proc = proc_open(
        [PHP_BINARY, $script, $class, $dir, json_encode($scenario)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return $out . $err;
}

$t = new FogChecks();
$files = ['11' => 'present.img', '22' => 'present.img', '33' => 'present.img'];

$out = scan('ImageSize', ['itemIDs' => [11, 22], 'files' => $files, 'elsewhere' => [22], 'flagged' => [33]]);
$t->check(
    '1: the image lookup asks for the images with source here: 11 (kept) and 33 (flagged), and not 22',
    false !== strpos($out, '[getIds image field=- find={"id":[11,33],"isEnabled":1}]')
);
$t->check(
    '1b: the primary lookup is the one of today',
    false !== strpos($out, '[getIds imageassociation field=imageID find={"primary":1,"storagegroupID":3}]')
);

$out = scan('ImageSize', ['itemIDs' => [11, 22], 'files' => $files]);
$t->check(
    '2: nothing flagged, nothing elsewhere: both images are looked up, as before',
    false !== strpos($out, '[getIds image field=- find={"id":[11,22],"isEnabled":1}]')
);

$out = scan('ImageSize', ['itemIDs' => [11], 'files' => $files, 'elsewhere' => [11]]);
$t->check(
    '3: the only primary image has its source elsewhere and nothing is flagged here: the lookup carries no id',
    false !== strpos($out, '[getIds image field=- find={"id":[],"isEnabled":1}]')
);

$out = scan('ImageSize', ['itemIDs' => [], 'files' => $files, 'flagged' => [33]]);
$t->check(
    '4: no primary image, one flagged here: it is sized',
    false !== strpos($out, '[getIds image field=- find={"id":[33],"isEnabled":1}]')
);

$out = scan('SnapinHash', ['itemIDs' => [11, 22], 'files' => $files, 'elsewhere' => [22], 'flagged' => [33]]);
$t->check(
    '5: the snapin scanner ignores both answers',
    false !== strpos($out, '[getIds snapin field=- find={"id":[11,22],"isEnabled":1}]')
);

$t->finish();
