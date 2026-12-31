<?php
/**
 * The Local files tab: what it shows, and what its actions refuse.
 *
 * The Kernel Update and Initrd Update pages could only say what was
 * available to download. "What do I already have, and what is it for" had
 * nowhere to be asked -- which is also why nothing could offer to point a
 * default back at the kernel that worked, or to keep one against a future
 * prune.
 *
 * The rows that getBootFileList() serves and the tab itself are read from a
 * temporary boot directory. What the buttons and the dialogs do is in
 * tests/boot-file-tab-js.test.sh. The rest asserts on the page class's source:
 * the wiring that is easy to get wrong and invisible when wrong:
 *
 *   - the release table has to stay tab ONE, because its DataTable computes
 *     column widths at page load and cannot do that inside a hidden pane;
 *   - tabFields() must be passed false, not its default -1, or it asks
 *     getClass() to resolve an entity for node 'kernels' where there is none;
 *   - every action endpoint has to check CSRF, check a permission, and
 *     resolve the posted filename against the directory rather than trusting
 *     it;
 *   - and the permissions have to be node-scoped, NOT global.
 *
 * The role-to-setting map IS exercised directly, because it is the thing
 * that stops a boot payload being installed as a boot kernel through a
 * hand-made request.
 *
 * Usage: php tests/boot-file-tab.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('boot-file-tab');
defined('FOG_VERSION') || define('FOG_VERSION', '1.9.0');
FogTestHarness::fakeDb();

/** An answer of the page, in place of the exit. */
class BootFileTabReply extends \Error
{
}

class BootFileTabPage extends \FOG\Pages\KernelManagement
{
    protected static function jsonSend($code, $body)
    {
        throw new BootFileTabReply((string)$body, $code);
    }
}

$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$page = file_get_contents($web . '/src/Pages/KernelManagement.php');
$auth = file_get_contents($web . '/src/Auth/Authorization.php');
$js = file_get_contents($web . '/management/js/fog/fog.common.js');

// --- the tabs -------------------------------------------------------------

$t->check(
    'the download view renders tabs',
    false !== strpos($page, "'name' => _('Available downloads')")
    && false !== strpos($page, "'name' => _('Local files')")
);
$t->check(
    'the release table is the first tab, so its DataTable is not built hidden',
    strpos($page, "_('Available downloads')")
    < strpos($page, "_('Local files')")
);
$t->check(
    'tabFields is passed false, not the default -1',
    false !== strpos($page, 'self::tabFields($tabData, false)')
);

// --- the three action endpoints ------------------------------------------

$subs = ['bootfilekeep', 'bootfiledefault', 'bootfiledelete'];
foreach ($subs as $sub) {
    $t->check(
        $sub . ' has a dispatch anchor that refuses a GET',
        1 === preg_match(
            '/function ' . $sub . '\(\)\s*\{\s*\$this->_postOnlyRefusal\(\);/',
            $page
        )
    );
    $t->check(
        $sub . ' has a POST handler',
        false !== strpos($page, 'function ' . $sub . 'Post()')
    );
    /**
     * Node-scoped, not global. The download subs are in
     * GLOBAL_SUB_OVERRIDES only because their JS posts with no node at all,
     * so they dispatch under the exempt 'home' node -- a shape worth not
     * repeating.
     */
    $t->check(
        $sub . ' declares its permission node-scoped, not globally',
        false !== strpos($auth, "'" . $sub . "' => 'settings.edit'")
    );
}
$globalStart = strpos($auth, 'const GLOBAL_SUB_OVERRIDES');
$globalBlock = false === $globalStart
    ? ''
    : substr($auth, $globalStart, 2000);
foreach ($subs as $sub) {
    $t->check(
        $sub . ' is not in GLOBAL_SUB_OVERRIDES',
        false === strpos($globalBlock, $sub)
    );
}

// Each handler, in its own slice of the file, has to do all three things.
foreach ($subs as $sub) {
    $at = strpos($page, 'function ' . $sub . 'Post()');
    $end = false === $at ? false : strpos($page, "\n    }\n", $at);
    $body = false === $end ? '' : substr($page, $at, $end - $at);
    $t->check(
        $sub . 'Post checks auth and CSRF',
        false !== strpos($body, 'self::checkAuthAndCSRF();')
    );
    $t->check(
        $sub . 'Post checks a permission explicitly',
        false !== strpos($body, "Authorization::refuses('settings.edit')")
    );
    $t->check(
        $sub . 'Post resolves the posted name against the directory',
        false !== strpos($body, '_bootFileNamed(')
    );
    $t->check(
        $sub . 'Post writes an audit row',
        false !== strpos($body, 'Audit::record(')
    );
}

// --- delete refuses what it must ----------------------------------------

$at = strpos($page, 'function bootfiledeletePost()');
$deleteBody = false === $at ? '' : substr($page, $at, 3600);
$t->check(
    'delete refuses a file that is marked kept',
    false !== strpos($deleteBody, "\$info['pinned']")
);
$t->check(
    'delete refuses a file a default setting points at',
    false !== strpos($deleteBody, '_defaultPointers()')
);
/**
 * Delete is off for those files already. The handler refuses anyway, because
 * a button that is off is a courtesy and a request is not obliged to come
 * from one.
 */
$t->check(
    'the refusals are server side, not only in the script',
    false !== strpos($deleteBody, 'HTTP_BAD_REQUEST')
);

// --- path traversal ------------------------------------------------------

$at = strpos($page, 'function _bootFileNamed(');
$namedBody = false === $at ? '' : substr($page, $at, 900);
$t->check(
    'a posted filename is reduced to a basename',
    false !== strpos($namedBody, 'basename(')
);
$t->check(
    'and then required to be a real file in the boot directory',
    false !== strpos($namedBody, 'is_file(')
    && false !== strpos($namedBody, 'FOG_TFTP_PXE_KERNEL_DIR')
);

// --- FOG's own scripts (#3545) ---------------------------------------------

$isCode = new \ReflectionMethod('FOG\Pages\KernelManagement', 'isFogCode');
$isCode->setAccessible(true);
$got = [];
foreach (['boot.php', 'BOOT.PHP', ' index.php ', 'bzImage', 'init.xz', 'php', 'bzImage.php.1.8'] as $name) {
    $got[$name] = $isCode->invoke(null, $name);
}
$t->check(
    'boot.php and index.php are FOG scripts, a kernel and an init are not: ' . json_encode($got),
    ['boot.php' => true, 'BOOT.PHP' => true, ' index.php ' => true, 'bzImage' => false,
        'init.xz' => false, 'php' => false, 'bzImage.php.1.8' => false] === $got
);
$named = new \ReflectionMethod('FOG\Pages\KernelManagement', '_bootFileNamed');
$named->setAccessible(true);
$t->check('no action finds boot.php', null === $named->invoke(null, 'boot.php'));
foreach ([
    '_bootFileNamed' => 'no action takes a FOG script',
    '_downloadPost' => 'a download cannot replace a FOG script'
] as $method => $what) {
    $at = strpos($page, "function $method(");
    $end = false === $at ? false : strpos($page, "\n    }\n", $at);
    $t->check($what, false !== $end && false !== strpos(substr($page, $at, $end - $at), 'self::isFogCode('));
}
// A file that FOG ships for the boot menu has no Delete (#3548).
$isAsset = new \ReflectionMethod('FOG\Pages\KernelManagement', 'isFogBootAsset');
$isAsset->setAccessible(true);
$menu = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php');
preg_match_all("/'((?:refind|grub)[a-z0-9_]*\\.(?:efi|exe))'/", $menu, $named);
foreach (array_unique(array_merge($named[1], ['refind.conf', 'bg.png', 'bgdark.png', 'wimboot', 'memdisk', 'mt86plus_i586'])) as $name) {
    $t->check("$name is a file of the boot menu", $isAsset->invoke(null, $name));
}
foreach (['bzImage', 'init.xz', 'refind.conf.new', 'mybg.png', 'memtest.bin'] as $name) {
    $t->check("$name can be deleted", !$isAsset->invoke(null, $name));
}
$t->check('the menu names at least five such files', count(array_unique($named[1])) >= 5);
$t->check('delete refuses a file of the boot menu', false !== strpos($deleteBody, 'self::isFogBootAsset('));
// The first request stores the name before it refuses it, so the request that
// writes the file must refuse it as well.
$base = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/FOGPage.php');
foreach (['kernel', 'initrd'] as $type) {
    $at = strpos($base, "function {$type}fetch()");
    $guard = strpos($base, "self::isFogCode(\$_SESSION['dest-{$type}-file'])", (int)$at);
    $first = strpos($base, "if (\$msg == 'dl')", (int)$at);
    $t->check(
        "{$type}fetch refuses a FOG script before both of its steps",
        false !== $at && false !== $guard && $guard < $first
    );
}

// --- the role to setting map, exercised ---------------------------------

$keysFor = new \ReflectionMethod(
    'FOG\Pages\KernelManagement',
    '_defaultKeysFor'
);
$keysFor->setAccessible(true);
$kernelKeys = array_keys($keysFor->invoke(null, 'kernel'));
$initKeys = array_keys($keysFor->invoke(null, 'init'));
$payloadKeys = array_keys($keysFor->invoke(null, 'payload'));

$t->check(
    'a kernel may be set as any of the three default kernels',
    [
        'FOG_TFTP_PXE_KERNEL',
        'FOG_TFTP_PXE_KERNEL_32',
        'FOG_TFTP_PXE_KERNEL_ARM'
    ] === $kernelKeys
);
$t->check(
    'an init may be set as any of the three default inits',
    [
        'FOG_PXE_BOOT_IMAGE',
        'FOG_PXE_BOOT_IMAGE_32',
        'FOG_PXE_BOOT_IMAGE_ARM'
    ] === $initKeys
);
/**
 * The collision this whole change set is about: FOG_MEMTEST_KERNEL is named
 * for a kernel and points at a payload. A payload must be offerable as that
 * and as nothing else.
 */
$t->check(
    'a payload may be set as the memtest pointer and nothing else',
    ['FOG_MEMTEST_KERNEL'] === $payloadKeys
);
$t->check(
    'no kernel setting is offered to a payload',
    !in_array('FOG_TFTP_PXE_KERNEL', $payloadKeys, true)
);
$t->check(
    'no payload setting is offered to a kernel',
    !in_array('FOG_MEMTEST_KERNEL', $kernelKeys, true)
);
$t->check(
    'an unclassified file may be set as nothing at all',
    [] === $keysFor->invoke(null, 'unclassified')
);

// --- the rows of the list -------------------------------------------------

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-boot-');
unlink($dir);
mkdir($dir);
register_shutdown_function(static function () use ($dir) {
    foreach (scandir($dir) ?: [] as $name) {
        is_dir("$dir/$name") || unlink("$dir/$name");
    }
    @rmdir("$dir/backup");
    @rmdir($dir);
});
mkdir("$dir/backup");
/** A file that bootFileRole() reads as a kernel, with a version. */
$kernel = static function ($version) {
    $buf = str_repeat("\x00", 4096);
    foreach ([
        0 => 'MZ', 0x3c => pack('V', 0x40), 0x40 => "PE\x00\x00", 0x202 => 'HdrS',
        0x206 => pack('v', 0x020f), 0x20e => pack('v', 0x100), 0x300 => $version . "\x00"
    ] as $at => $bytes) {
        $buf = substr_replace($buf, $bytes, $at, strlen($bytes));
    }
    return $buf;
};
$badName = "latin\xe9.txt";
foreach ([
    'bzImage' => $kernel('6.18.65 (runner@fog)'),
    'bzImage.20261227' => $kernel('6.18.65 (runner@fog)'),
    'bzImage.20260101' => $kernel('6.12.1 (runner@fog)'),
    'init.xz' => "\xfd" . '7zXZ' . "\x00" . str_repeat('z', 512),
    'payload.bin' => str_repeat("tool\x00\xfe\x7f", 1024),
    'refind.conf' => 'timeout 5',
    'kept.txt' => 'kept',
    $badName => 'x',
    'boot.php' => '<?php',
    'index.php' => '<?php'
] as $name => $bytes) {
    file_put_contents("$dir/$name", $bytes);
}
touch("$dir/bzImage", 1700000000);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
/** The settings of one request. */
$settings = static function (string $folder) {
    $cache = [];
    foreach ([
        'FOG_TFTP_PXE_KERNEL_DIR' => $folder,
        'FOG_TFTP_PXE_KERNEL' => 'bzImage',
        'FOG_TFTP_PXE_KERNEL_32' => 'bzImage',
        'FOG_TFTP_PXE_KERNEL_ARM' => '',
        'FOG_PXE_BOOT_IMAGE' => 'init.xz',
        'FOG_PXE_BOOT_IMAGE_32' => '',
        'FOG_PXE_BOOT_IMAGE_ARM' => '',
        'FOG_MEMTEST_KERNEL' => 'payload.bin'
    ] as $key => $value) {
        $cache[$key] = ['value' => $value, 'ts' => time()];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
};
FogTestHarness::setStatic('FOGPage', '_bootFileRows', [
    'kept.txt' => (new \FOG\Items\BootFile())->set('name', 'kept.txt')->set('pinned', 1)
]);
$tab = (new \ReflectionClass(BootFileTabPage::class))->newInstanceWithoutConstructor();
/** The status and the decoded body of getBootFileList(). */
$list = static function () use ($tab) {
    try {
        $tab->getBootFileList();
    } catch (BootFileTabReply $reply) {
        return [$reply->getCode(), json_decode($reply->getMessage(), true)];
    }
    return [0, null];
};
$settings($dir . '/');
list($status, $answer) = $list();
$rows = array_column($answer['data'] ?? [], null, 'name');
$t->check('getBootFileList answers {"data": [...]}', 200 === $status && ['data'] === array_keys((array)$answer));
$t->check(
    'the order is the role, then the number of dots, then the newest name: ' . implode(', ', array_keys($rows)),
    ['bzImage', 'bzImage.20261227', 'bzImage.20260101', 'init.xz', 'payload.bin', 'refind.conf',
        "latin\u{FFFD}.txt", 'kept.txt'] === array_keys($rows)
);
$t->check(
    'boot.php, index.php and a folder are not in the list',
    8 === count($rows) && !array_intersect(['boot.php', 'index.php', 'backup'], array_keys($rows))
);
$t->check(
    'each file names the ones with the same contents',
    [['bzImage.20261227'], ['bzImage'], []]
    === [$rows['bzImage']['same'], $rows['bzImage.20261227']['same'], $rows['bzImage.20260101']['same']]
);
$t->check(
    'a file that two settings use has both',
    ['FOG_TFTP_PXE_KERNEL', 'FOG_TFTP_PXE_KERNEL_32'] === $rows['bzImage']['inUse']
    && [] === $rows['bzImage.20261227']['inUse']
);
$t->check(
    'the role has its label and its order',
    [['kernel', 'FOS Kernel', 0], ['init', 'FOS Init', 1], ['payload', 'Boot Payload', 2], ['unclassified', 'Unclassified', 3]]
    === array_map(static function ($name) use ($rows) {
        return [$rows[$name]['role'], $rows[$name]['roleLabel'], $rows[$name]['roleOrder']];
    }, ['bzImage', 'init.xz', 'payload.bin', 'refind.conf'])
);
$t->check(
    'the size and the time are numbers, and texts too',
    [4096, 1700000000, true, true] === [
        $rows['bzImage']['size'], $rows['bzImage']['mtime'],
        '' !== $rows['bzImage']['sizeText'], '' !== $rows['bzImage']['modified']
    ]
);
$t->check(
    'the version, or nothing, and the reason when there is no FOS release',
    '6.18.65 (runner@fog)' === $rows['bzImage']['version'] && '' === $rows['refind.conf']['version']
    && '' === $rows['bzImage']['release'] && '' !== $rows['bzImage']['releaseReason']
);
$t->check(
    'the settings to choose are those of the role, with their labels',
    ['key' => 'FOG_TFTP_PXE_KERNEL', 'label' => 'Default kernel, x86_64'] === $rows['bzImage']['settings'][0]
    && $kernelKeys === array_column($rows['bzImage']['settings'], 'key')
    && $initKeys === array_column($rows['init.xz']['settings'], 'key')
    && $payloadKeys === array_column($rows['payload.bin']['settings'], 'key')
    && [] === $rows['refind.conf']['settings']
);
$t->check(
    'only kept.txt is kept',
    ['kept.txt'] === array_keys(array_filter(array_column($rows, 'pinned', 'name')))
);
$t->check(
    'a file that is kept, in use or part of the boot menu cannot be deleted, the others can',
    ['bzImage.20261227', 'bzImage.20260101', "latin\u{FFFD}.txt"]
    === array_keys(array_filter(array_column($rows, 'canDelete', 'name')))
);

// --- the tab ---------------------------------------------------------------

$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
/** A download page for a user who holds $perms. */
$view = static function (string $type, array $perms) use ($tab) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = 'kernels';
    $GLOBALS['sub'] = $type;
    ob_start();
    $tab->{$type}();
    return (string)ob_get_clean();
};
/** The headings of a table of the page. */
$headings = static function (string $html, string $id) {
    if (!preg_match('/<table id="' . $id . '".*?<\/thead>/s', $html, $found)) {
        return [];
    }
    preg_match_all('/<th[^>]*>([^<]*)<\/th>/', $found[0], $cells);
    return $cells[1];
};
foreach (['kernel', 'initrd'] as $type) {
    $html = $view($type, ['settings.view', 'settings.edit']);
    $t->check(
        "$type: the local files have their own columns, and no Actions",
        ['File', 'Role', 'Version', 'FOS Release', 'Size', 'Modified', 'In use as', 'Keep']
        === $headings($html, 'bootfile-table')
    );
    $t->check(
        "$type: the table of releases keeps its columns",
        ['Tag Name', 'Version', 'Architecture', 'Type', 'Date'] === $headings($html, 'dataTable')
    );
    $t->check(
        "$type: the page draws no row, and has both dialogs",
        false === strpos($html, 'bzImage.20261227')
        && false !== strpos($html, 'id="bootfile-delete-modal"')
        && false !== strpos($html, 'id="bootfile-default-modal"')
    );
    $html = $view($type, ['settings.view']);
    $t->check(
        "$type: settings.view alone has the table, and no button and no dialog of it",
        false !== strpos($html, 'id="bootfile-table"')
        && 0 === preg_match('/id="bootfile-(?!table)/', $html)
    );
}

// --- a directory that cannot be read ----------------------------------------

$gone = $dir . '/<b>gone</b>';
$settings($gone);
$why = 'The boot directory cannot be read. ' . $gone . ' Check FOG_TFTP_PXE_KERNEL_DIR.';
list($status, $answer) = $list();
$t->check(
    'the list answers an error with the path',
    500 === $status && $why === ($answer['error'] ?? null)
);
$html = $view('kernel', ['*']);
$t->check(
    'and the page shows the same text, escaped, and no table',
    false !== strpos($html, '<div class="alert alert-warning">' . htmlspecialchars($why, ENT_QUOTES) . '</div>')
    && false === strpos($html, 'bootfile-table')
);

// --- who may read the list ---------------------------------------------------

$needs = \FOG\Auth\Authorization::resolvePagePermission('kernels', 'getBootFileList', false);
$t->check('the list needs settings.view', 'settings.view' === $needs);
$may = [];
foreach (['settings.view', 'host.view'] as $perm) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => [$perm]]);
    $may[] = \FOG\Auth\Authorization::can((string)$needs);
}
$t->check('a user without it is refused', [true, false] === $may);

// --- the client side -----------------------------------------------------

$at = strpos($js, 'function setupBootFiles()');
$end = false === $at ? false : strpos($js, "\n}\n", $at);
$script = false === $end ? '' : substr($js, $at, $end - $at);
$t->check(
    'the actions post with an explicit node, so they resolve node-scoped',
    false !== strpos($script, "'?node=kernels&sub=' + sub")
    && false !== strpos($script, "'?node=kernels&sub=getBootFileList'")
);
$t->check(
    'delete asks first, in its own dialog',
    false !== strpos($script, '$.confirmDelete(')
    && false !== strpos($script, "confirmSel: '#bootfile-delete-confirm'")
    && false === strpos($script, 'window.confirm(')
);
$t->check(
    'no handler is on the document, which an AJAX page swap keeps',
    '' !== $script && false === strpos($script, '$(document)')
);
$t->check(
    'an action loads the table again, and not the page',
    false !== strpos($script, 'table.ajax.reload(')
    && false === strpos($script, 'reloadKeepingToasts')
);

$t->finish();
