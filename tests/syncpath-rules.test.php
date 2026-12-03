<?php
/**
 * The path rules of a sync item (#2336): SyncPathRules::normalize() (rule A),
 * SyncPathRules::overlapReason() (rule B) with relativeInside(), and
 * SyncPathRules::fullPathRefusal() (rule C).
 *
 * A table of accepted and refused paths. Each refused path names the reason
 * it must give, so a refusal by the wrong rule is a failure too.
 *
 * Usage: php tests/syncpath-rules.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('syncpath-rules');

use FOG\Util\SyncPathRules;

$t = new FogChecks();

/**
 * The reason normalize() gives, or null when it accepts.
 *
 * @param string $raw  The path.
 * @param string $norm Set to the canonical path when accepted.
 *
 * @return ?string
 */
function syncPathRefusal($raw, &$norm = null)
{
    try {
        $norm = SyncPathRules::normalize($raw);
        return null;
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }
}

// ---------------------------------------------------------------------------
// Rule A, accepted: raw => canonical.
// ---------------------------------------------------------------------------
$seg64 = str_repeat('a', 64);
$len250 = implode('/', [$seg64, $seg64, $seg64, str_repeat('b', 55)]);
$accept = [
    'postdownloadscripts' => 'postdownloadscripts',
    'dev/postinitscripts' => 'dev/postinitscripts',
    'drivers' => 'drivers',
    'drivers/win10' => 'drivers/win10',
    '  drivers/win10/  ' => 'drivers/win10',
    'drivers/' => 'drivers',
    'a_b-c.d' => 'a_b-c.d',
    '_x' => '_x',
    '9lives' => '9lives',
    'devices/x' => 'devices/x',
    'x/dev' => 'x/dev',
    'a..b' => 'a..b',
    'x.keys' => 'x.keys',
    $seg64 => $seg64,
    'a/b/c/d/e/f/g/h' => 'a/b/c/d/e/f/g/h',
    $len250 => $len250,
];
foreach ($accept as $raw => $want) {
    $norm = null;
    $why = syncPathRefusal((string)$raw, $norm);
    $t->check(
        sprintf('A accepts %s as %s', json_encode((string)$raw), $want),
        null === $why && $want === $norm
    );
}

// ---------------------------------------------------------------------------
// Rule A, refused: raw => a fragment of the reason.
// ---------------------------------------------------------------------------
$notAllowed = 'Use letters, digits, _, . and -';
$refuse = [
    '' => 'The path is empty.',
    '   ' => 'The path is empty.',
    '/' => 'The path is empty.',
    '/etc' => 'The path /etc starts with /.',
    '/images/drivers' => 'The path /images/drivers starts with /.',
    'a/.ssh' => 'The path a/.ssh has a folder named .ssh.',
    '..' => $notAllowed,
    '.' => $notAllowed,
    '../../outside' => $notAllowed,
    'a/../../etc' => $notAllowed,
    'a/..' => $notAllowed,
    '.hidden' => $notAllowed,
    '-x' => $notAllowed,
    'a/-x' => $notAllowed,
    'a b' => $notAllowed,
    'a"b' => $notAllowed,
    "a'b" => $notAllowed,
    'a*' => $notAllowed,
    'a?' => $notAllowed,
    'a[b]' => $notAllowed,
    'a{b}' => $notAllowed,
    'a\\b' => $notAllowed,
    'a$b' => $notAllowed,
    "caf\u{e9}" => $notAllowed,
    "a\tb" => $notAllowed,
    $seg64 . 'a' => $notAllowed,
    'a//b' => 'empty folder name',
    'a//' => 'empty folder name',
    'x.key' => 'ends in .key or contains .srvprivate',
    'a/b.key' => 'ends in .key or contains .srvprivate',
    'a.srvprivate' => 'ends in .key or contains .srvprivate',
    'a/x.srvprivate.d' => 'ends in .key or contains .srvprivate',
    'a/b/c/d/e/f/g/h/i' => 'more than 8 folders',
    $len250 . 'b' => 'longer than 250 characters',
    // The capture upload area. Only the exact built-in path is exempt.
    'dev' => 'the capture upload folder',
    'dev/' => 'the capture upload folder',
    'dev/x' => 'The path dev/x starts with dev, the capture upload folder.',
    'Dev/x' => 'the capture upload folder',
    'DEV/x' => 'the capture upload folder',
    'Dev/postinitscripts' => 'the capture upload folder',
    'dev/postinitscripts/sub' => 'the capture upload folder',
    'dev/postdownloadscripts' => 'the capture upload folder',
];
foreach ($refuse as $raw => $fragment) {
    $why = syncPathRefusal((string)$raw);
    // A whole sentence that names the path as data, unless it is empty.
    // The name is the path as normalize() reads it: trimmed, one
    // trailing / removed.
    $name = trim((string)$raw);
    if ('/' === substr($name, -1)) {
        $name = substr($name, 0, -1);
    }
    $named = '' === $name
        || false !== strpos((string)$why, 'The path ' . $name . ' ');
    $t->check(
        sprintf('A refuses %s: %s', json_encode((string)$raw), $fragment),
        is_string($why) && false !== strpos($why, $fragment)
        && 0 === strpos($why, 'The path ') && '.' === substr($why, -1)
        && $named
    );
}

// ---------------------------------------------------------------------------
// Rule C: [ftppath, rel] => a fragment of the reason, or null.
// ---------------------------------------------------------------------------
$root = 'The FTP path of the storage node is /, so the path';
$ssh = 'has a folder named .ssh.';
$deny = function ($full, $denied) {
    return sprintf('The full path %s is %s, or a folder above or below it.', $full, $denied);
};
$dotdot = function ($ftppath) {
    return sprintf('The storage path %s has a .. folder.', $ftppath);
};
$cases = [
    ['/images', 'postdownloadscripts', null],
    ['/images/', 'dev/postinitscripts', null],
    ['/images//', 'drivers//win10', null],
    ['/home/fogproject/images', 'drivers', null],
    ['/images', 'usr', null],
    ['/etcetera', 'x', null],
    ['/var/www2', 'x', null],
    ['/srv', 'other', null],
    ['/opt', 'fogx', null],
    ['/', 'x', $root],
    ['', 'x', $root],
    ['//', 'x', $root],
    ['/', 'etc', $root],
    ['/images', '.ssh', $ssh],
    ['/home/fogproject', '.ssh', $ssh],
    ['/home/fogproject/.ssh', 'x', $ssh],
    ['/etc', 'x', $deny('/etc/x', '/etc')],
    ['/var', 'www', $deny('/var/www', '/var/www')],
    ['/var', 'lib', $deny('/var/lib', '/var/lib/tftpboot')],
    ['/var/lib', 'tftpboot/x', $deny('/var/lib/tftpboot/x', '/var/lib/tftpboot')],
    ['/opt', 'fog', $deny('/opt/fog', '/opt/fog')],
    ['/opt/fog/snapins', 'x', $deny('/opt/fog/snapins/x', '/opt/fog')],
    ['/srv', 'tftp', $deny('/srv/tftp', '/srv/tftp')],
    ['/srv/tftp/', 'x', $deny('/srv/tftp/x', '/srv/tftp')],
    ['/tftpboot', 'x', $deny('/tftpboot/x', '/tftpboot')],
    ['/var/www/fog', 'service/ipxe', $deny('/var/www/fog/service/ipxe', '/var/www')],
    // A `..` in ftppath is refused, whatever it would resolve to.
    ['/images/../etc', 'x', $dotdot('/images/../etc')],
    ['/images/../../../etc', 'x', $dotdot('/images/../../../etc')],
    ['/srv/x/../tftp', 'y', $dotdot('/srv/x/../tftp')],
    ['/images/./../var/./www/', 'x', $dotdot('/images/./../var/./www/')],
    ['/home/fog/x/..', '.ssh', $dotdot('/home/fog/x/..')],
    ['/images/..', 'x', $dotdot('/images/..')],
    ['/images/../..', 'x', $dotdot('/images/../..')],
    ['/..', 'x', $dotdot('/..')],
    ['/images/drivers/..', 'x', $dotdot('/images/drivers/..')],
    ['/images/.ssh/..', 'x', $dotdot('/images/.ssh/..')],
    // A folder whose name only starts with two dots is not `..`.
    ['/images/..x', 'y', null],
    // `.` and `//` in ftppath are resolved by their text.
    ['/./', 'x', $root],
    ['/./etc/.', 'x', $deny('/etc/x', '/etc')],
    ['/images/./x//', 'drivers', null],
    ['//images//x//', 'drivers', null],
    // A `..` in rel is resolved, and never goes above /.
    ['/images', 'a/../../etc', $deny('/etc', '/etc')],
    ['/images', '../../../../var/www', $deny('/var/www', '/var/www')],
];
// Each denied folder: equal to it, and under it. A top-level folder can only
// be reached as equal with an ftppath of /, which is refused first.
foreach (SyncPathRules::DENIED as $d) {
    $cases[] = [
        dirname($d),
        basename($d),
        '/' === dirname($d) ? $root : $deny($d, $d)
    ];
    $cases[] = [$d, 'x', $deny($d . '/x', $d)];
}
foreach ($cases as list($ftppath, $rel, $fragment)) {
    $why = SyncPathRules::fullPathRefusal($ftppath, $rel);
    $label = sprintf('C %s + %s: %s', json_encode($ftppath), json_encode($rel), $fragment ?? 'allowed');
    $t->check(
        $label,
        null === $fragment
            ? null === $why
            : is_string($why) && false !== strpos($why, $fragment)
    );
}

// ---------------------------------------------------------------------------
// Rule B: [path, taken] => the end of the sentence that names what it
// overlaps, or null. The built-in items are always in the set, without the
// caller passing them.
// ---------------------------------------------------------------------------
$item = [SyncPathRules::KIND_ITEM, 'Drivers', 'drivers'];
$image = [SyncPathRules::KIND_IMAGE, 'win10', 'win10'];
$deep = [SyncPathRules::KIND_IMAGE, 'deep', 'images/deep/one'];
$snapins = [SyncPathRules::KIND_SNAPIN, 'N', 'snapins'];
$store = [SyncPathRules::KIND_SNAPIN, 'M', ''];
$ssl = [SyncPathRules::KIND_SSL, 'S', 'ssl'];
$builtInPost = 'the built-in sync item postdownloadscripts.';
$builtInInit = 'the built-in sync item dev/postinitscripts.';
$overlap = [
    // Equal, below, above.
    ['drivers', [$item], 'the sync item Drivers'],
    ['drivers/win10', [$item], 'the sync item Drivers'],
    ['win10', [$item, $image], 'the image path win10'],
    ['images', [$deep], 'the image path deep'],
    ['images/deep', [$deep], 'the image path deep'],
    ['images/deep/one/two', [$deep], 'the image path deep'],
    // Letter case is ignored, and a trailing / or // is only a separator.
    ['DRIVERS', [$item], 'the sync item Drivers'],
    ['Win10/x', [[SyncPathRules::KIND_IMAGE, 'WIN10/', 'WIN10/']], 'the image path WIN10/'],
    ['drivers', [[SyncPathRules::KIND_ITEM, 'X', 'drivers//']], 'the sync item X'],
    // `.` and `..` are resolved on both sides before the compare.
    ['./drivers', [$item], 'the sync item Drivers'],
    ['x/../drivers', [$item], 'the sync item Drivers'],
    ['drivers', [[SyncPathRules::KIND_IMAGE, 'x/../drivers', 'x/../drivers']], 'the image path x/../drivers'],
    ['drivers', [[SyncPathRules::KIND_IMAGE, './drivers/.', './drivers/.']], 'the image path ./drivers/.'],
    ['a/b/../../drivers/x', [$item], 'the sync item Drivers'],
    // A `..` above ftppath overlaps everything: it fails closed.
    ['../x', [$item], $builtInPost],
    ['a/../../x', [], $builtInPost],
    ['tools', [[SyncPathRules::KIND_IMAGE, '../x', '../x']], 'the image path ../x'],
    // Resolved away from the item: no overlap.
    ['drivers/../tools', [$item], null],
    ['tools', [[SyncPathRules::KIND_ITEM, 'Up', 'a/../..']], 'the sync item Up'],
    // The SSL store has its own sentence.
    ['ssl/x', [$ssl], 'the SSL path of storage node S'],
    // The built-in items, with no caller entry.
    ['postdownloadscripts', [], $builtInPost],
    ['postdownloadscripts/x', [], $builtInPost],
    ['PostDownloadScripts', [], $builtInPost],
    ['dev/postinitscripts', [], $builtInInit],
    // Each kind is one whole sentence.
    ['drivers', [$item], 'overlaps the sync item Drivers.'],
    ['win10', [$image], 'overlaps the image path win10.'],
    ['snapins', [$snapins], 'overlaps the snapin path of storage node N.'],
    ['postdownloadscripts', [], 'overlaps the built-in sync item postdownloadscripts.'],
    // A store inside ftppath, and a store that IS ftppath.
    ['snapins/x', [$snapins], 'the snapin path of storage node N'],
    ['anything', [$store], 'the snapin path of storage node M'],
    // No overlap: a name that only starts the same, or a sibling.
    ['driversx', [$item], null],
    ['driver', [$item], null],
    ['images/deeper', [$deep], null],
    ['images/deep/two', [$deep], null],
    ['win', [$image], null],
    ['postdownloadscripts2', [], null],
    ['tools', [$item, $image, $deep, $snapins], null],
];
foreach ($overlap as list($path, $taken, $fragment)) {
    $why = SyncPathRules::overlapReason($path, $taken);
    $t->check(
        sprintf('B %s: %s', json_encode($path), $fragment ?? 'allowed'),
        null === $fragment
            ? null === $why
            : is_string($why)
                && false !== strpos($why, $fragment)
                && 0 === strpos($why, 'The path ' . $path . ' overlaps ')
    );
}

// relativeInside(): a node's store, relative to its ftppath.
$inside = [
    ['/images', '/images/snapins', 'snapins'],
    ['/images/', '/images//snapins/ssl/', 'snapins/ssl'],
    ['/Images', '/images/snapins', 'snapins'],
    ['/images', '/images', ''],
    ['/images', '/opt/fog/snapins', null],
    ['/images', '/imagesx/snapins', null],
    ['/images/a', '/images', null],
    // `.` and `..` are resolved on both sides first.
    ['/images', '/x/../images/drivers', 'drivers'],
    ['/images/.', '/images/drivers', 'drivers'],
    ['/images', '/images/../opt/snapins', null],
];
foreach ($inside as list($ftppath, $full, $want)) {
    $t->check(
        sprintf('relativeInside(%s, %s) is %s', $ftppath, $full, json_encode($want)),
        $want === SyncPathRules::relativeInside($ftppath, $full)
    );
}

$t->finish();
