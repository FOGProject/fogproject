<?php
/**
 * Marking a boot file to be kept places the copy that IS the record.
 *
 * The pruner and the restore are shell functions running while the web root
 * is being rebuilt, with no database in reach. So the alternative to a copy
 * was a manifest for them to read -- and a copy needs no parsing and cannot
 * drift from what it describes, which is the same reasoning
 * bin/restorekernel.sh gives for using xattrs rather than a manifest.
 *
 * The record says "kept" only while the copy is there, and both are pinned
 * here for a step that fails:
 *
 *   - Keep places the copy, then writes the record. A refused record takes
 *     the new copy away again.
 *   - Stop keeping writes the record, then removes the copy. A copy that
 *     stays puts the record back to kept.
 *
 * A record that the database refuses is a failure for the page too (#4502).
 * The last part drives KernelManagement::bootfilekeepPost() in a php-cgi
 * child, because it reads the POST body and ends in exit.
 *
 * Usage: php tests/boot-file-keep.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Pages\KernelManagement;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * BEFORE boot(), not after. commons/init.php defines FOG_BASE_DIR only when
 * nothing else has -- the same relocatability the shell side has for
 * _resolveCustomizationsDir(), and for the same reason ADR 0040 gives: a
 * hardcoded path means every test that reaches this code writes into the real
 * /opt/fog on whatever machine the suite runs on.
 *
 * Defining it afterward silently does nothing, which is how this test first
 * reported a bug that was entirely its own.
 */
$isChild = isset($_GET['case']);
$isSmall = '' !== (string)getenv('FOG_KEEP_SMALL');
$base = $isChild || $isSmall
    ? (string)getenv('FOG_KEEP_BASE')
    : sys_get_temp_dir() . '/fog-keep-' . getmypid();
define('FOG_BASE_DIR', $base);

FogTestHarness::boot('boot-file-keep');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$ipxe = $base . '/service/ipxe';
$keep = $base . '/customizations/kernel-backups/keep';

if ($isChild) {
    // The page, with one file on record that is not kept. In the "refuse"
    // case the database refuses each write of a boot file record.
    $db->responder = function ($sql, $params) use ($ipxe, $db) {
        $db->error = false;
        if (false !== stripos($sql, 'FROM `globalSettings`')) {
            return [[
                'settingKey' => 'FOG_TFTP_PXE_KERNEL_DIR',
                'settingValue' => $ipxe . '/'
            ]];
        }
        if (1 === preg_match('/^\s*(INSERT INTO|UPDATE) `bootFile`/', $sql)) {
            if ('refuse' === $_GET['case']) {
                $db->error = 'the test refuses this write';
                return false;
            }
            return [];
        }
        return null;
    };
    $admin = (new User())->set('id', 1)->set('name', 'fog');
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $_SESSION['_csrf_token'] = 'tok';
    (new \ReflectionClass(KernelManagement::class))
        ->newInstanceWithoutConstructor()
        ->bootfilekeepPost();
    exit;
}

if ($isSmall) {
    // A Keep in a process that may write 1 KiB to a file: a full disk.
    $db->responder = function ($sql) use ($ipxe) {
        return false !== stripos($sql, 'FROM `globalSettings`')
            ? [[
                'settingKey' => 'FOG_TFTP_PXE_KERNEL_DIR',
                'settingValue' => $ipxe . '/'
            ]]
            : null;
    };
    FogTestHarness::setStatic('FOGPage', '_bootFileRows', []);
    echo FOG\Base\FOGPage::bootFileSetPinned('big', true) ? 'KEPT' : 'REFUSED';
    exit;
}

mkdir($ipxe, 0755, true);
register_shutdown_function(
    function () use ($base) {
        foreach ([
            $base . '/customizations/kernel-backups/keep',
            $base . '/customizations/kernel-backups',
            $base . '/customizations',
            $base . '/service/ipxe',
            $base . '/service'
        ] as $dir) {
            foreach ((array)glob($dir . '/*') as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($dir);
        }
    }
);

file_put_contents($ipxe . '/bzImage.20260701-093344', 'known-good-kernel');
file_put_contents($ipxe . '/bzImage', 'current-kernel');

$db->responder = function ($sql, $params) use ($ipxe) {
    if (false !== stripos($sql, 'FROM `globalSettings`')) {
        return [
            [
                'settingKey' => 'FOG_TFTP_PXE_KERNEL_DIR',
                'settingValue' => $ipxe . '/'
            ]
        ];
    }

    return null;
};

$copy = new \ReflectionMethod('FOG\Base\FOGPage', '_bootFileKeepCopy');
$copy->setAccessible(true);

// --- no directory: the installer makes it, not the web tier -------------

/**
 * Refused rather than created here. The directory is created once by the
 * installer, owned by the service user and group-writable to the web user;
 * one the web tier made for itself would be owned by the web user instead.
 */
$t->check(
    'keeping a file refuses when the installer has not made the directory',
    false === $copy->invoke(null, 'bzImage.20260701-093344', true)
);
$t->check(
    'and no copy is left behind by the attempt',
    !is_file($keep . '/bzImage.20260701-093344')
);

mkdir($keep, 0755, true);

// --- the copy ------------------------------------------------------------

$t->check(
    'keeping a file places the copy',
    true === $copy->invoke(null, 'bzImage.20260701-093344', true)
    && is_file($keep . '/bzImage.20260701-093344')
);
$t->check(
    'and the copy holds the same bytes',
    'known-good-kernel'
    === file_get_contents($keep . '/bzImage.20260701-093344')
);
$t->check(
    'keeping it again is not an error and does not disturb the copy',
    true === $copy->invoke(null, 'bzImage.20260701-093344', true)
    && 'known-good-kernel'
    === file_get_contents($keep . '/bzImage.20260701-093344')
);

// --- and the removal ----------------------------------------------------

$t->check(
    'no longer keeping it removes the copy',
    true === $copy->invoke(null, 'bzImage.20260701-093344', false)
    && !is_file($keep . '/bzImage.20260701-093344')
);
$t->check(
    'removing a copy that is not there is not an error',
    true === $copy->invoke(null, 'bzImage.20260701-093344', false)
);
$t->check(
    'the file itself is untouched by any of this',
    'known-good-kernel'
    === file_get_contents($ipxe . '/bzImage.20260701-093344')
);

// --- a name that is not there -------------------------------------------

$t->check(
    'keeping a file that does not exist is refused',
    false === $copy->invoke(null, 'no-such-kernel', true)
);
/**
 * basename() first, then the source has to be a real file in the boot
 * directory -- these endpoints turn a request parameter into a path.
 */
$t->check(
    'a traversal attempt cannot reach outside the boot directory',
    false === $copy->invoke(null, '../../../../etc/passwd', true)
);

// --- the record and the copy agree, also when one step fails (#4502) ----

$name = 'bzImage.20260701-093344';
$state = new \ArrayObject(['refuse' => false, 'writes' => 0]);
$db->responder = function ($sql, $params) use ($ipxe, $db, $state) {
    $db->error = false;
    if (false !== stripos($sql, 'FROM `globalSettings`')) {
        return [[
            'settingKey' => 'FOG_TFTP_PXE_KERNEL_DIR',
            'settingValue' => $ipxe . '/'
        ]];
    }
    if (1 === preg_match('/^\s*(INSERT INTO|UPDATE) `bootFile`/', $sql)) {
        if ($state['refuse']) {
            $db->error = 'the test refuses this write';
            return false;
        }
        $state['writes']++;
        return [];
    }
    return null;
};
$set = function ($keepIt, $refuse) use (&$name, $state) {
    $state['refuse'] = $refuse;
    $state['writes'] = 0;
    FogTestHarness::setStatic('FOGPage', '_bootFileRows', []);
    return FOG\Base\FOGPage::bootFileSetPinned($name, $keepIt);
};
$t->check(
    'a Keep whose record is refused leaves no copy',
    false === $set(true, true) && !is_file($keep . '/' . $name)
);
$t->check(
    'a Keep that works leaves the copy',
    true === $set(true, false) && is_file($keep . '/' . $name)
);
$t->check(
    'a Stop keeping whose record is refused leaves the copy',
    false === $set(false, true) && is_file($keep . '/' . $name)
);
$t->check(
    'a Stop keeping that works removes the copy',
    true === $set(false, false) && !is_file($keep . '/' . $name)
);
// A disk that is full stops the copy half way.
$small = function () use ($base) {
    return (string)shell_exec(
        'trap "" XFSZ; ulimit -f 1; FOG_KEEP_SMALL=1 FOG_KEEP_BASE='
        . escapeshellarg($base) . ' ' . escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg(__FILE__) . ' 2>/dev/null'
    );
};
file_put_contents($ipxe . '/big', str_repeat('new kernel ', 100000));
$out = $small();
$t->check(
    "a copy that stops half way is refused (got: $out)",
    false !== strpos($out, 'REFUSED')
);
$t->check(
    'and leaves nothing behind',
    ['.', '..'] === scandir($keep)
);
file_put_contents($keep . '/big', 'the good copy');
$small();
$t->check(
    'and a good copy that is there stays as it was',
    'the good copy' === file_get_contents($keep . '/big')
    && ['.', '..', 'big'] === scandir($keep)
);
$name = 'big';
$t->check(
    'a refused record does not remove a copy that was there before',
    false === $set(true, true) && is_file($keep . '/big')
);
touch($keep . '/.keep-old', time() - 7200);
touch($keep . '/.keep-new');
@unlink($keep . '/big');
$set(true, false);
$t->check(
    'a Keep removes the leftover of a killed Keep, not one that may be in use',
    !is_file($keep . '/.keep-old') && is_file($keep . '/.keep-new')
);
@unlink($keep . '/.keep-new');
@unlink($keep . '/big');
$name = 'bzImage.20260701-093344';
// A read-only folder makes unlink() fail.
file_put_contents($keep . '/' . $name, 'known-good-kernel');
chmod($keep, 0555);
if (is_writable($keep)) {
    echo "skip  root may write to a read-only folder\n";
} else {
    $t->check(
        'a copy that cannot be removed puts the record back to kept',
        false === $set(false, false) && 2 === $state['writes']
        && is_file($keep . '/' . $name)
    );
}
chmod($keep, 0755);
@unlink($keep . '/' . $name);

// --- what the page answers (#4502) --------------------------------------

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the Keep action cannot be driven');
} else {
    $post = function ($case, $keepIt) use ($base) {
        return problemCgi(
            __FILE__,
            $case,
            [
                'REQUEST_METHOD' => 'POST',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'HTTP_X_CSRF_TOKEN' => 'tok',
                'FOG_KEEP_BASE' => $base
            ],
            'name=bzImage.20260701-093344&keep=' . $keepIt
        );
    };
    foreach (['1' => 'will be kept', '0' => 'is no longer kept'] as $keepIt => $done) {
        $r = $post('works', $keepIt);
        $t->check(
            "keep=$keepIt: a record that is written answers 200 and says so (got: {$r['status']} {$r['body']})",
            200 === $r['status'] && false !== strpos($r['body'], $done)
        );
        $r = $post('refuse', $keepIt);
        $t->check(
            "keep=$keepIt: a record that the database refuses answers 500 (got: {$r['status']})",
            500 === $r['status']
        );
        $t->check(
            "keep=$keepIt: and the page does not say that it is done (got: {$r['body']})",
            false === strpos($r['body'], $done)
            && false !== strpos($r['body'], 'The record could not be written.')
        );
    }
}

$t->finish();
