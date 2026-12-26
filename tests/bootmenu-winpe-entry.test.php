<?php
/**
 * The iPXE boot menu and a WinPE entry (#2914).
 *
 * THE RISK. A WinPE entry boots wimboot with three files a client fetches
 * without a login. A wrong line is a client that does not boot, and an entry
 * whose media is gone must not fall through to a FOS boot (an entry with no
 * Parameters did exactly that). The menu is a script, so the checks are byte
 * comparisons of the script the real IpxeBootMenu prints in the boot-menu
 * renderer (tests/lib/bootmenu-render.php, one process for each scenario):
 *
 *  - media that is complete: the entry's script is exactly the five lines,
 *    over http and over https, and its Parameters never reach the script;
 *  - media that is incomplete, or an id with no row (the shape a database
 *    without the foreign key would leave): the entry is not in the menu, and
 *    has no script;
 *  - an entry with no media is an ordinary entry, as before;
 *  - arm64 never lists a WinPE entry, whatever the media;
 *  - the countdown default: a WinPE default that is hidden falls back to
 *    fog.local, as any hidden default does; a shown one is the default.
 *
 * Usage: php tests/bootmenu-winpe-entry.test.php [path/to/IpxeBootMenu.php]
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

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = $argv[1] ?? $root . '/packages/web/src/Boot/IpxeBootMenu.php';

$fails = [];
$check = function (string $what, bool $ok) use (&$fails) {
    if (!$ok) {
        $fails[] = $what;
    }
};

/**
 * Renders one scenario in a child process and returns the script.
 *
 * @param array $request the request fields
 * @param array $more    scenario keys beyond the request and the rows
 *
 * @return string
 */
$render = function (array $request, array $more = []) use ($renderer, $classFile) {
    $scenario = [
        'request' => $request + ['arch' => 'x86_64', 'platform' => 'bios'],
        'winpeMedia' => [5 => ['pe-ready', true], 6 => ['pe-partial', false]],
    ] + $more;
    $proc = proc_open(
        [PHP_BINARY, $renderer, json_encode($scenario), $classFile],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = '';
    if (is_resource($proc)) {
        $out = (string)stream_get_contents($pipes[1])
            . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    return $out;
};
/**
 * The script of one label: from the label to the next label.
 */
$block = function (string $out, string $label) {
    $at = strpos($out, "\n:$label\n");
    if (false === $at) {
        return '';
    }
    $rest = substr($out, $at + 1);
    $next = strpos($rest, "\n:", 1);
    return false === $next ? $rest : substr($rest, 0, $next);
};
/**
 * The names of the `item` lines of the top menu.
 */
$itemsOf = function (string $out) {
    preg_match_all('/^item (?:--key \S+ )?([^-\s]\S*) /m', $out, $m);
    return $m[1];
};
$defaultOf = function (string $out) {
    return preg_match('/choose --default (\S+) --timeout/', $out, $m) ? $m[1] : '';
};

$rows = [
    ['id' => 200, 'name' => 'winpe.ready', 'winpeID' => 5,
        'params' => 'echo SHOULD_NOT_RUN'],
    ['id' => 201, 'name' => 'winpe.partial', 'winpeID' => 6,
        'params' => 'echo PARTIAL_PARAMS'],
    // The shape a database without the foreign key leaves behind.
    ['id' => 202, 'name' => 'winpe.gone', 'winpeID' => 99, 'params' => ''],
    // An entry with no media is an ordinary entry. The foreign key (RESTRICT)
    // keeps media that an entry uses from being deleted, so no WinPE entry
    // turns into one of these.
    ['id' => 203, 'name' => 'plain.entry', 'winpeID' => null,
        'params' => 'echo PLAIN_PARAMS'],
];
$withDefault = function (array $rows, int $id) {
    foreach ($rows as $i => $row) {
        $rows[$i]['default'] = $row['id'] === $id ? '1' : '0';
    }
    return $rows;
};

// 1. Complete media, over http: exactly the five lines.
$out = $render([], ['menuRows' => $rows]);
$base = null;
if (1 === preg_match('~^kernel (\S+)/ipxe/wimboot$~m', $block($out, 'winpe.ready'), $m)) {
    $base = $m[1];
}
$check('winpe.ready: the script names wimboot', null !== $base);
$want = "\n:winpe.ready\n"
    . "kernel $base/ipxe/wimboot\n"
    . "initrd $base/ipxe/winpe/5/bcd BCD\n"
    . "initrd $base/ipxe/winpe/5/boot.sdi boot.sdi\n"
    . "initrd $base/ipxe/winpe/5/boot.wim boot.wim\n"
    . "boot || goto MENU\n";
$check(
    'winpe.ready: the script is exactly the five lines',
    null !== $base && "\n" . $block($out, 'winpe.ready') . "\n" === $want
);
$check(
    'winpe.ready: the base is the boot url, with the service path',
    null !== $base && 1 === preg_match('~^http://[^/]+/fog/service$~', $base)
);
$check(
    'winpe.ready: its Parameters never reach the menu',
    false === strpos($out, 'SHOULD_NOT_RUN')
);
$check(
    'winpe.ready: it is on the menu, with the entries that have no media',
    in_array('winpe.ready', $itemsOf($out), true)
    && in_array('plain.entry', $itemsOf($out), true)
);
$check(
    'a plain entry is as before: its Parameters run, with no wimboot',
    false !== strpos($out, 'PLAIN_PARAMS')
    && false === strpos($block($out, 'plain.entry'), 'wimboot')
);

// 2. Media that cannot boot: the entry is not in the menu at all.
$check(
    'winpe.partial (media not complete): not on the menu, no script, no params',
    !in_array('winpe.partial', $itemsOf($out), true)
    && '' === $block($out, 'winpe.partial')
    && false === strpos($out, 'PARTIAL_PARAMS')
);
$check(
    'winpe.gone (no media row): not on the menu, no script, no FOS boot',
    !in_array('winpe.gone', $itemsOf($out), true)
    && '' === $block($out, 'winpe.gone')
);
$check(
    'only the one entry with usable media names wimboot',
    1 === substr_count($out, '/ipxe/wimboot')
);

// 3. Over https the same lines use the https boot url.
$https = $render([], ['menuRows' => $rows, 'httpproto' => 'https']);
$check(
    'winpe.ready over https: the same five lines on the https boot url',
    1 === preg_match(
        '~^kernel https://[^/]+/fog/service/ipxe/wimboot\n'
        . 'initrd https://[^/]+/fog/service/ipxe/winpe/5/bcd BCD\n'
        . 'initrd https://[^/]+/fog/service/ipxe/winpe/5/boot\.sdi boot\.sdi\n'
        . 'initrd https://[^/]+/fog/service/ipxe/winpe/5/boot\.wim boot\.wim\n'
        . 'boot \|\| goto MENU$~m',
        $block($https, 'winpe.ready')
    )
);

// 4. arm64 never lists a WinPE entry (wimboot is an x86 program).
$arm = $render(['arch' => 'arm64', 'platform' => 'efi'], ['menuRows' => $rows]);
$check(
    'arm64: no WinPE entry on the menu, and no wimboot line',
    !in_array('winpe.ready', $itemsOf($arm), true)
    && false === strpos($arm, 'wimboot')
    && in_array('plain.entry', $itemsOf($arm), true)
);
// 4b. 32-bit UEFI never lists a WinPE entry (#2969). The cpuid upgrade makes
// the arch x86_64 on a 64-bit CPU, so the iPXE binary's buildarch decides.
$efi32 = $render(
    ['arch' => 'x86_64', 'platform' => 'efi', 'buildarch' => 'i386'],
    ['menuRows' => $rows]
);
$check(
    '32-bit UEFI (efi + buildarch i386, arch upgraded to x86_64): no WinPE entry, no wimboot line',
    !in_array('winpe.ready', $itemsOf($efi32), true)
    && false === strpos($efi32, 'wimboot')
    && in_array('plain.entry', $itemsOf($efi32), true)
);
$efi64 = $render(
    ['arch' => 'x86_64', 'platform' => 'efi', 'buildarch' => 'x86_64'],
    ['menuRows' => $rows]
);
$check(
    '64-bit UEFI with buildarch x86_64: the WinPE entry is listed',
    in_array('winpe.ready', $itemsOf($efi64), true)
);
$bios32 = $render(
    ['arch' => 'x86_64', 'platform' => 'pcbios', 'buildarch' => 'i386'],
    ['menuRows' => $rows]
);
$check(
    'BIOS with buildarch i386 (the 32-bit BIOS binary): the WinPE entry is listed',
    in_array('winpe.ready', $itemsOf($bios32), true)
);
$check(
    'an iPXE that posts no buildarch: unknown, so the WinPE entry is listed (today)',
    in_array('winpe.ready', $itemsOf($render(
        ['arch' => 'x86_64', 'platform' => 'efi'],
        ['menuRows' => $rows]
    )), true)
);
$efi = $render(['arch' => 'x86_64', 'platform' => 'efi'], ['menuRows' => $rows]);
$check(
    'x86_64 EFI: the WinPE entry is listed',
    in_array('winpe.ready', $itemsOf($efi), true)
);

// 5. The countdown default.
$check(
    'default: a WinPE entry with usable media is the countdown default',
    'winpe.ready' === $defaultOf($render([], ['menuRows' => $withDefault($rows, 200)]))
);
$check(
    'default: a WinPE entry whose media is not complete falls back to fog.local',
    'fog.local' === $defaultOf($render([], ['menuRows' => $withDefault($rows, 201)]))
);
$check(
    'default: a WinPE entry with no media row falls back to fog.local',
    'fog.local' === $defaultOf($render([], ['menuRows' => $withDefault($rows, 202)]))
);
$check(
    'default on arm64: a WinPE default falls back to fog.local',
    'fog.local' === $defaultOf($render(
        ['arch' => 'arm64', 'platform' => 'efi'],
        ['menuRows' => $withDefault($rows, 200)]
    ))
);

// 6. The stock WinPE submenu inside the Imaging submenu (#3104). An empty
// submenu is dropped, so a WinPE submenu with no usable entry must vanish
// and Imaging must stay.
$menuItemsOf = function (string $out) {
    $at = strrpos($out, "\n:MENU\n");
    $menu = false === $at ? $out : substr($out, $at);
    preg_match_all('/^item (?:--key \S+ )?([^-\s]\S*) /m', $menu, $m);
    return $m[1];
};
$nestedRows = function (int $mediaID) {
    return [
        ['id' => 300, 'name' => 'fog.menu.imaging', 'submenu' => 1],
        ['id' => 301, 'name' => 'fog.deploy', 'parent' => 300,
            'params' => 'echo DEPLOY_PARAMS'],
        ['id' => 302, 'name' => 'fog.menu.winpe', 'parent' => 300, 'submenu' => 1],
        ['id' => 303, 'name' => 'fog.winpe.' . $mediaID, 'parent' => 302,
            'winpeID' => $mediaID],
    ];
};
$topReady = $render([], ['menuRows' => $nestedRows(5)]);
$imagingReady = $render(['menuitem' => '300'], ['menuRows' => $nestedRows(5)]);
$winpeReady = $render(['menuitem' => '302'], ['menuRows' => $nestedRows(5)]);
$check(
    'nested, complete media: Imaging is on the top menu',
    in_array('fog.menu.imaging', $itemsOf($topReady), true)
);
$check(
    'nested, complete media: the Imaging menu lists Deploy and WinPE',
    ['fog.deploy', 'fog.menu.winpe', 'fog.back'] === $menuItemsOf($imagingReady)
);
$check(
    'nested, complete media: the WinPE menu lists the entry',
    ['fog.winpe.5', 'fog.back'] === $menuItemsOf($winpeReady)
);
$imagingPartial = $render(['menuitem' => '300'], ['menuRows' => $nestedRows(6)]);
$check(
    'nested, incomplete media: Imaging still lists Deploy, with no WinPE',
    ['fog.deploy', 'fog.back'] === $menuItemsOf($imagingPartial)
);
$imagingArm = $render(
    ['menuitem' => '300', 'arch' => 'arm64', 'platform' => 'efi'],
    ['menuRows' => $nestedRows(5)]
);
$check(
    'nested, arm64: Imaging still lists Deploy, with no WinPE',
    ['fog.deploy', 'fog.back'] === $menuItemsOf($imagingArm)
);

if ($fails) {
    echo "FAIL (" . count($fails) . "):\n  - " . implode("\n  - ", $fails) . "\n";
    exit(1);
}
echo "ok  boot menu WinPE entry checks passed\n";
exit(0);
