<?php
/**
 * A node's file listing must name each file once.
 *
 * GH-1312 was about `images` and `snapinfiles` coming back empty for a caller
 * with no browser session. That is fixed -- status/getfiles.php now accepts a
 * node signature -- and fixing it exposed what those fields answer when they
 * DO answer, which had never been looked at because nothing without a session
 * could get a non-empty one.
 *
 * Two defects, both of them a 200 carrying wrong data, which is the same
 * failure GH-1312 itself was. The other one, an object where a list belongs,
 * is in tests/storagenode-listing-names.test.php. This one is EVERY FILE, ONCE
 * PER NODE. getfiles.php builds its allow-list from
 * Route::getIds('storagenode', [], 'path') and the same for 'snapinpath'.
 * Those return one row per storage node, and every node in a group is
 * normally configured with the same paths -- so a request for
 * /opt/fog/snapins matched four identical entries on a four-node install,
 * globbed the same directory four times, and answered with every file
 * repeated four times. Measured on a live four-node server: 16 entries for
 * 4 files. It scales with node count and is invisible on the single-node
 * installs most testing happens on.
 *
 * It is executed here rather than read. A source check passes on code that
 * calls array_unique on the wrong variable.
 *
 * Usage: php tests/storagenode-listings-shape.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$web = $root . '/packages/web';
$fails = [];

// ---------------------------------------------------------------------------
// getfiles.php: one entry per directory, not per node that names it.
//
// The block only needs $decodePath, $validPaths, FOGCore::fastmerge() and the
// filesystem, so it lifts out of a file that otherwise requires a full FOG
// boot and a database.
// ---------------------------------------------------------------------------
$getfiles = (string)file_get_contents($web . '/status/getfiles.php');
$from = strpos($getfiles, "\$paths = explode(':', \$decodePath);");
$to = strpos($getfiles, '$files = [];');
if (false === $from || false === $to || $to <= $from) {
    fwrite(
        STDERR,
        "FAIL: could not locate the path-resolution block in status/getfiles.php.\n"
        . "  If it moved or was rewritten, point this test at it -- do not\n"
        . "  delete the assertion.\n"
    );
    exit(1);
}
$block = substr($getfiles, $from, $to - $from);

if (!class_exists(\FOG\Base\FOGCore::class)) {
    eval(
        'class FOGCore { public static function fastmerge(...$a) { $o = [];'
        . ' foreach ($a as $x) { $o = array_merge($o, (array)$x); } return $o; } }'
    );
}

$tmp = sys_get_temp_dir() . '/fog-getfiles-' . getmypid();
@mkdir($tmp . '/snapins', 0777, true);
foreach (['a.txt', 'b.txt'] as $f) {
    file_put_contents($tmp . '/snapins/' . $f, 'x');
}

// What Route::getIds('storagenode', [], 'snapinpath') hands back on a
// four-node install: the same directory, four times.
$decodePath = $tmp . '/snapins';
$validPaths = [$decodePath, $decodePath, $decodePath, $decodePath];
$realpaths = [];
eval($block);

$fails = array_merge(
    $fails,
    count($realpaths) === 1
        ? []
        : [
            'getfiles.php resolved ' . count($realpaths) . ' paths for one'
            . ' directory named by four nodes; every file it holds would be'
            . ' listed ' . count($realpaths) . ' times',
        ]
);

// Two genuinely different directories must both survive -- a dedupe that
// collapses those is worse than the bug.
@mkdir($tmp . '/images', 0777, true);
file_put_contents($tmp . '/images/c.txt', 'x');
$decodePath = $tmp . '/snapins';
$validPaths = [$tmp . '/snapins', $tmp . '/snapins', $tmp . '/images'];
$realpaths = [];
eval($block);
$fails = array_merge(
    $fails,
    count($realpaths) === 1
        ? []
        : ['a request for one directory resolved ' . count($realpaths)
            . ' paths; it must not pick up the other allowed directory'],
);

// Two allowed directories that SHARE A BASENAME, which is what a multi-mount
// or multi-node layout looks like: /storage1/images and /storage2/images. A
// dedupe keyed on anything but the full path collapses these into one and the
// second node's files vanish -- a quieter version of the bug being fixed, and
// the reason the check below counts distinct paths rather than distinct names.
@mkdir($tmp . '/n1/images', 0777, true);
@mkdir($tmp . '/n2/images', 0777, true);
file_put_contents($tmp . '/n1/images/d.txt', 'x');
file_put_contents($tmp . '/n2/images/e.txt', 'x');
$decodePath = $tmp . '/n[12]/images';
$validPaths = [$tmp . '/n1/images', $tmp . '/n2/images'];
$realpaths = [];
eval($block);
$fails = array_merge(
    $fails,
    count($realpaths) === 2
        ? []
        : ['two allowed directories sharing the basename "images" collapsed to '
            . count($realpaths) . '; the dedupe is matching on the name rather'
            . ' than the path, so one node\'s files disappear'],
);

// A name that is not UTF-8 does not empty the answer, and does not come back
// as another name: the reader looks images up by it and offers it as a snapin
// file (#3475). The block from the listing to the echo runs as it is.
$to = strpos($getfiles, '$files = [];');
$end = strpos($getfiles, 'exit;', $to);
$answer = substr($getfiles, $to, $end - $to);
// The extracted listing uses the same reserved directory name as production.
require_once dirname(__DIR__) . '/packages/web/src/Util/SyncPathRules.php';
class_alias(\FOG\Util\SyncPathRules::class, 'SyncPathRules');
if (!class_exists('Initiator', false)) {
    eval('class Initiator { public static function sanitizeItems(&$v) { return $v; } }');
}
defined('DS') || define('DS', '/');
file_put_contents($tmp . "/images/b\xff.txt", 'x');
file_put_contents($tmp . "/images/\u{e9}.txt", 'x');
$realpaths = [$tmp . '/images'];
ob_start();
eval($answer);
$listed = json_decode($json = (string)ob_get_clean(), true);
if ([$tmp . '/images/c.txt', $tmp . "/images/\u{e9}.txt"] !== $listed) {
    $fails[] = 'a name that is not UTF-8 beside two others: the node answers ' . var_export($json, true);
}

$stage = $tmp . '/snapins/' . \FOG\Util\SyncPathRules::SNAPIN_PICK_STAGE;
mkdir($stage, 0700);
file_put_contents($stage . '/private.part', 'fixture');
$realpaths = [$stage];
ob_start();
eval($answer);
$listed = json_decode((string)ob_get_clean(), true);
if ([] !== $listed) {
    $fails[] = 'an explicitly selected private Snapin staging directory listed its contents';
}
unlink($stage . '/private.part');
rmdir($stage);

foreach (['/snapins', '/images', '/n1/images', '/n2/images'] as $dir) {
    array_map('unlink', (array)glob($tmp . $dir . '/*'));
    @rmdir($tmp . $dir);
}
@rmdir($tmp . '/n1');
@rmdir($tmp . '/n2');
@rmdir($tmp);

if ($fails) {
    fwrite(
        STDERR,
        "FAIL: a storage node's file listing is not what it claims.\n\n"
        . '  - ' . implode("\n  - ", $fails) . "\n\n"
        . "  It answers 200 with wrong content, which is what makes it\n"
        . "  expensive: a caller has no way to tell. See GH-1312.\n"
    );
    exit(1);
}

echo "ok  a node's file listing names each file once\n";
exit(0);
