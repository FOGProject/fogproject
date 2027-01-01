<?php
/**
 * Characterization test for the iPXE script IpxeBootMenu emits.
 *
 * IpxeBootMenu has no return value worth checking: every screen is an array of
 * strings that _parseMe() flattens straight to stdout, and that stdout IS the
 * iPXE program the client runs. So the only meaningful assertion is a byte
 * comparison of the emitted script.
 *
 * The golden file was generated from bootmenu.class.php as it stood BEFORE
 * the dead-code removal it now guards, which is what makes it proof rather
 * than decoration: the cleanup is correct exactly insofar as the bytes did not
 * move. It doubles as a regression net for future edits to a file where a
 * stray line is a client that will not boot.
 *
 * Three things the golden cannot cover get their own checks below:
 *   - what BOOT_ITEM_NEW_SETTINGS hands a plugin (never appears in output);
 *   - whether a plugin's value survives to the emitted script;
 *   - that no host secret reaches this unauthenticated endpoint.
 *
 * Each scenario runs in its own process: several IpxeBootMenu paths end in exit(),
 * and the architecture profile is memoised in a static that would leak between
 * scenarios sharing a process.
 *
 * Usage:
 *   php tests/bootmenu-ipxe-output.test.php            # compare to golden
 *   php tests/bootmenu-ipxe-output.test.php --update   # rewrite golden
 *   php tests/bootmenu-ipxe-output.test.php --against FILE
 *
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$golden = __DIR__ . '/fixtures/bootmenu-ipxe-output.golden';
$classFile = $root . '/packages/web/src/Boot/IpxeBootMenu.php';

$update = in_array('--update', $argv, true);
$againstAt = array_search('--against', $argv, true);
if (false !== $againstAt && isset($argv[$againstAt + 1])) {
    $classFile = $argv[$againstAt + 1];
}

if (!is_file($classFile)) {
    fwrite(STDERR, "FAIL: no such class file: $classFile\n");
    exit(1);
}

/*
 * The matrix. Each entry names a branch of IpxeBootMenu that renders differently,
 * so a change that moves any of these bytes shows up as a diff rather than as
 * a client that silently fails to boot.
 *
 * Coverage is deliberate, not exhaustive:
 *  - every exit type, each a distinct chunk of iPXE built in the constructor;
 *  - every arch, because the kernel/init keys, the refind loader, memdisk
 *    availability and the override guard all switch on it;
 *  - hidden vs shown menu, the only path through _chainBoot();
 *  - registered / pending / unregistered, which select the pxeRegOnly set;
 *  - all four Secure Boot file states, which _filterMenus() and
 *    _enrollSecureBootChoice() read separately (MOK.der gates the attended
 *    item's body, PK/KEK/db.auth gate whether the unattended item is listed);
 *  - both arch-mismatch notices, and the _echoSafe() whitelist.
 */
$scenarios = [
    'unregistered-bios-x86' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    ],
    'unregistered-efi-x86' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
    ],
    'unregistered-efi-x86-mok' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'mok' => true,
    ],
    'unregistered-efi-x86-mok-authvars' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'mok' => true,
        'authvars' => true,
    ],
    'unregistered-efi-x86-authvars-only' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'authvars' => true,
    ],
    'unregistered-efi-i386' => [
        'request' => ['arch' => 'i386', 'platform' => 'efi'],
    ],
    'unregistered-efi-arm64' => [
        'request' => ['arch' => 'arm64', 'platform' => 'efi'],
    ],
    'unregistered-no-platform' => [
        'request' => ['arch' => 'x86_64'],
    ],
    'registered-bios' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => ['id' => 1, 'name' => 'testhost'],
    ],

    /*
     * Tasking. Everything above renders the MENU -- every one of those
     * scenarios carries an invalid task so getTasking() falls straight
     * through to printDefault(), which left the ~360 lines that build a
     * task's kernel arguments with no characterization at all. These cover
     * the branches that decide what FOS is told to do, because a wrong
     * argument here is a client that boots and then images the wrong thing.
     */
    'task-deploy' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => [
                'id' => 1,
                'typeID' => 1,
                'tasktype' => [
                    'id' => 1,
                    'imaging' => true,
                    'initneeded' => true,
                    'kernelArgs' => 'type=down',
                ],
                'image' => [
                    'id' => 1,
                    'osID' => 50,
                    'path' => 'testimage',
                    'format' => 5,
                    'imagetype' => 'mps',
                    'partitiontype' => 'all',
                ],
            ],
        ],
    ],
    /*
     * A shutdown asked for by extraargs ALONE -- the task type's own
     * kernelArgs deliberately do not mention it, so the render can only
     * emit shutdown=1 by reading _extraArgs() and passing it through
     * _wantsShutdown(). Both halves are then gated: an extraargs of
     * 'shutdown=1 mode=debug' is exactly the shape that stripos()'s
     * reversed arguments used to miss, and only a bare 'shutdown=1' ever
     * worked, by accident. Nothing else in this file renders that
     * argument, so without this scenario the pair is unexercised.
     */
    'task-deploy-shutdown' => [
        'request' => [
            'arch' => 'x86_64',
            'platform' => 'bios',
            'extraargs' => 'shutdown=1 mode=debug',
        ],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => [
                'id' => 1,
                'typeID' => 1,
                'tasktype' => [
                    'id' => 1,
                    'imaging' => true,
                    'initneeded' => true,
                    'kernelArgs' => 'type=down',
                ],
                'image' => [
                    'id' => 1,
                    'osID' => 50,
                    'path' => 'testimage',
                    'format' => 5,
                    'imagetype' => 'mps',
                    'partitiontype' => 'all',
                ],
            ],
        ],
    ],
    'task-capture' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => [
                'id' => 1,
                'typeID' => 2,
                'capture' => true,
                'tasktype' => [
                    'id' => 2,
                    'imaging' => true,
                    'initneeded' => true,
                    'capture' => true,
                    'kernelArgs' => 'type=up',
                ],
                'image' => [
                    'id' => 1,
                    'osID' => 50,
                    'path' => 'testimage',
                    'format' => 5,
                    'imagetype' => 'mps',
                    'partitiontype' => 'all',
                ],
            ],
        ],
    ],
    'task-deploy-arm64' => [
        'request' => ['arch' => 'arm64', 'platform' => 'efi'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => [
                'id' => 1,
                'typeID' => 1,
                'tasktype' => [
                    'id' => 1,
                    'imaging' => true,
                    'initneeded' => true,
                    'kernelArgs' => 'type=down',
                ],
                'image' => [
                    'id' => 1,
                    'osID' => 50,
                    'path' => 'testimage',
                    'format' => 5,
                    'imagetype' => 'mps',
                    'partitiontype' => 'all',
                ],
            ],
        ],
    ],
    'task-deploy-debug' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => [
                'id' => 1,
                'typeID' => 1,
                'tasktype' => [
                    'id' => 1,
                    'imaging' => true,
                    'initneeded' => true,
                    'kernelArgs' => 'type=down mode=debug',
                ],
                'image' => [
                    'id' => 1,
                    'osID' => 50,
                    'path' => 'testimage',
                    'format' => 5,
                    'imagetype' => 'mps',
                    'partitiontype' => 'all',
                ],
            ],
        ],
    ],
    'task-non-imaging' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => [
                'id' => 1,
                'typeID' => 12,
                'tasktype' => [
                    'id' => 12,
                    'imaging' => false,
                    'initneeded' => true,
                    'kernelArgs' => 'mode=wipe',
                ],
                'image' => ['id' => 1, 'osID' => 50, 'path' => 'testimage'],
            ],
        ],
    ],
    /*
     * The false-tasking pair (GH-1767). falseTasking() is what the "Deploy
     * Image" menu item reaches when the machine in front of it has no host
     * row, and it is the only tasking render whose mac= does NOT come from
     * a host. It comes from FOGBase::$requestMacs, which getHostItem() fills
     * from the mac0/macboot/mac1..mac7 fields the menu posts -- there is no
     * 'mac' field in that request, which is exactly why reading one produced
     * an empty argument and left FOS unable to identify itself afterward.
     */
    'falsetasking-unregistered' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'falseTasking' => [
            'id' => 1,
            'osID' => 50,
            'path' => 'testimage',
            'format' => 5,
            'imagetype' => 'mps',
            'partitiontype' => 'all',
        ],
    ],
    'falsetasking-registered-pending' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'host' => ['id' => 1, 'name' => 'testhost'],
        'falseTasking' => [
            'id' => 1,
            'osID' => 50,
            'path' => 'testimage',
            'format' => 5,
            'imagetype' => 'mps',
            'partitiontype' => 'all',
        ],
    ],
    // A pending host has a row but cannot check in as a host, so it gets
    // the unregistered treatment: hostless=1 and a boot token.
    'falsetasking-pending-host' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1],
        'falseTasking' => [
            'id' => 1,
            'osID' => 50,
            'path' => 'testimage',
            'format' => 5,
            'imagetype' => 'mps',
            'partitiontype' => 'all',
        ],
    ],
    'task-snapin-falls-to-menu' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => ['id' => 1, 'typeID' => 13, 'snapin' => true],
        ],
    ],
    'task-image-ignored' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'imageignored' => true,
            'task' => [
                'id' => 1,
                'typeID' => 1,
                'tasktype' => [
                    'id' => 1,
                    'imaging' => true,
                    'initneeded' => true,
                    'kernelArgs' => 'type=down',
                ],
                'image' => [
                    'id' => 1,
                    'osID' => 50,
                    'path' => 'testimage',
                    'format' => 5,
                    'imagetype' => 'mps',
                    'partitiontype' => 'all',
                ],
            ],
        ],
    ],
    'registered-efi-mok-authvars' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'host' => ['id' => 1, 'name' => 'testhost'],
        'mok' => true,
        'authvars' => true,
    ],
    'pending-approval' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1],
    ],
    'registered-host-kernel-override' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'kernel' => 'custom-bzImage',
            'init' => 'custom-init.xz',
            'kernelArgs' => 'nomodeset',
        ],
    ],
    'arm64-host-x86-kernel-override' => [
        'request' => ['arch' => 'arm64', 'platform' => 'efi'],
        'host' => ['id' => 1, 'name' => 'testhost', 'kernel' => 'custom-bzImage'],
    ],
    'arm64-host-arm-kernel-override' => [
        'request' => ['arch' => 'arm64', 'platform' => 'efi'],
        'host' => ['id' => 1, 'name' => 'testhost', 'kernel' => 'arm_custom_Image'],
    ],
    'x86-host-arm-init-override' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'host' => ['id' => 1, 'name' => 'testhost', 'init' => 'arm_init.cpio.gz'],
    ],
    'host-kernel-override-unsafe-chars' => [
        'request' => ['arch' => 'arm64', 'platform' => 'efi'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'kernel' => 'evil; echo pwned && chain http://x/`id`',
        ],
    ],
    'debug-requested' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios', 'debug' => 1],
        'host' => ['id' => 1, 'name' => 'testhost'],
    ],
    'registration-disabled' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_REGISTRATION_ENABLED' => '0'],
    ],
    'advanced-menu' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_PXE_ADVANCED' => '1'],
    ],
    'advanced-menu-login' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => [
            'FOG_PXE_ADVANCED' => '1', 'FOG_ADVANCED_MENU_LOGIN' => '1',
        ],
    ],
    'hidden-menu' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_PXE_MENU_HIDDEN' => '1'],
    ],
    'hidden-menu-keyseq' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => [
            'FOG_PXE_MENU_HIDDEN' => '1', 'FOG_KEY_SEQUENCE' => 'F12',
        ],
    ],
    'hidden-menu-accessed' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios', 'menuAccess' => 1],
        'settings' => ['FOG_PXE_MENU_HIDDEN' => '1'],
    ],
    'exit-sanboot' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_BOOT_EXIT_TYPE' => 'sanboot'],
    ],
    // The sanboot string is NOT the same on both platforms: `--drive 0` means
    // "first disk carrying \EFI\Boot\bootx64.efi" on UEFI and "int13 drive
    // 0x00, the first floppy" on BIOS, so the EFI probe is emitted only for
    // EFI. Pin both, or a future edit collapses them back to one string and
    // legacy clients go back to failing an int13 floppy read on every exit.
    'exit-sanboot-efi' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'settings' => ['FOG_EFI_BOOT_EXIT_TYPE' => 'sanboot'],
    ],
    'exit-exit' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_BOOT_EXIT_TYPE' => 'exit'],
    ],
    'exit-grub' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_BOOT_EXIT_TYPE' => 'grub'],
    ],
    'exit-grub-first-hdd' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_BOOT_EXIT_TYPE' => 'grub_first_hdd'],
    ],
    'exit-grub-first-cdrom' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_BOOT_EXIT_TYPE' => 'grub_first_cdrom'],
    ],
    'exit-grub-first-found-windows' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_BOOT_EXIT_TYPE' => 'grub_first_found_windows'],
    ],
    'exit-refind-efi' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'settings' => ['FOG_EFI_BOOT_EXIT_TYPE' => 'refind_efi'],
    ],
    'exit-refind-efi-i386' => [
        'request' => ['arch' => 'i386', 'platform' => 'efi'],
        'settings' => ['FOG_EFI_BOOT_EXIT_TYPE' => 'refind_efi'],
    ],
    'exit-refind-efi-arm64' => [
        'request' => ['arch' => 'arm64', 'platform' => 'efi'],
        'settings' => ['FOG_EFI_BOOT_EXIT_TYPE' => 'refind_efi'],
    ],
    'exit-unknown-falls-back-to-sanboot' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_BOOT_EXIT_TYPE' => 'not-a-real-exit-type'],
    ],
    'host-exit-override' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => ['id' => 1, 'name' => 'testhost', 'biosexit' => 'exit'],
    ],
    'no-menu' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'host' => ['id' => 1, 'name' => 'testhost'],
        'settings' => ['FOG_NO_MENU' => '1'],
    ],
    'keymap-set' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_KEYMAP' => 'uk'],
    ],
    'kernel-args-and-debug' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => [
            'FOG_KERNEL_ARGS' => 'acpi=off', 'FOG_KERNEL_DEBUG' => '1',
        ],
    ],
    'nested-webroot' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_WEB_ROOT' => '/apps/fog/'],
    ],
    'bare-webroot' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'settings' => ['FOG_WEB_ROOT' => 'fog'],
    ],

    /*
     * The `sbenroll` request the Enroll Secure Boot Key choice chains back
     * with (#1869). Each answers with the MokManager script; the
     * #harness-writes line says whether the host record was written.
     * The stub MOK.der holds the bytes 'test', so the server fingerprint is
     * the SHA-256 of 'test'.
     */
    'sbenroll-registered-no-record' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi', 'sbenroll' => '1'],
        'host' => ['id' => 1, 'name' => 'testhost'],
        'mok' => true,
    ],
    // A confirmed record of today's certificate: no write.
    'sbenroll-registered-confirmed-current' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi', 'sbenroll' => '1'],
        'host' => [
            'id' => 1, 'name' => 'testhost',
            'sbenrollvia' => 'mok',
            'sbenrollcert' => '9F:86:D0:81:88:4C:7D:65:9A:2F:EA:A0:C5:5A:D0:15:A3:BF:4F:1B:2B:0B:82:2C:D1:5D:6C:15:B0:F0:0A:08',
        ],
        'mok' => true,
    ],
    // An earlier unconfirmed attempt: restamped.
    'sbenroll-registered-pending-current' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi', 'sbenroll' => '1'],
        'host' => [
            'id' => 1, 'name' => 'testhost',
            'sbenrollvia' => 'mok-pending',
            'sbenrollcert' => '9F:86:D0:81:88:4C:7D:65:9A:2F:EA:A0:C5:5A:D0:15:A3:BF:4F:1B:2B:0B:82:2C:D1:5D:6C:15:B0:F0:0A:08',
        ],
        'mok' => true,
    ],
    // A confirmed record of a superseded certificate: re-enrollment, written.
    'sbenroll-registered-confirmed-stale' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi', 'sbenroll' => '1'],
        'host' => [
            'id' => 1, 'name' => 'testhost',
            'sbenrollvia' => 'db',
            'sbenrollcert' => 'AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA:AA',
        ],
        'mok' => true,
    ],
    // No host record to write; the script is the same.
    'sbenroll-unregistered' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi', 'sbenroll' => '1'],
        'mok' => true,
    ],
    // Refused, and nothing written, when there is no key or no shim.
    'sbenroll-no-mok' => [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi', 'sbenroll' => '1'],
        'host' => ['id' => 1, 'name' => 'testhost'],
    ],
    'sbenroll-efi-i386' => [
        'request' => ['arch' => 'i386', 'platform' => 'efi', 'sbenroll' => '1'],
        'host' => ['id' => 1, 'name' => 'testhost'],
        'mok' => true,
    ],
];

/**
 * Renders one scenario in a child process.
 *
 * @param string $renderer  path to the renderer
 * @param array  $scenario  the scenario definition
 * @param string $classFile the IpxeBootMenu source under test
 *
 * @return string the emitted iPXE script, plus any stderr
 */
function renderScenario($renderer, array $scenario, $classFile)
{
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg(json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = shell_exec($cmd);
    return null === $out ? '' : $out;
}

$rendered = [];
$actual = '';
foreach ($scenarios as $name => $scenario) {
    $rendered[$name] = renderScenario($renderer, $scenario, $classFile);
    $actual .= "########## $name ##########\n";
    $actual .= rtrim($rendered[$name], "\n");
    $actual .= "\n\n";
}

if ($update) {
    if (!is_dir(dirname($golden))) {
        mkdir(dirname($golden), 0775, true);
    }
    file_put_contents($golden, $actual);
    printf(
        "bootmenu-ipxe-output: wrote golden from %s (%d scenarios, %d bytes)\n",
        str_replace($root . '/', '', $classFile),
        count($scenarios),
        strlen($actual)
    );
    exit(0);
}

if (!is_file($golden)) {
    fwrite(STDERR, "FAIL: golden file missing: $golden\n");
    fwrite(STDERR, "Generate it with --update against the pre-change source.\n");
    exit(1);
}

printf(
    "bootmenu-ipxe-output: %d scenarios, %d bytes rendered\n",
    count($scenarios),
    strlen($actual)
);

/*
 * A rendered scenario that is empty, or that carries a PHP diagnostic, means
 * the harness broke rather than that the output matched. Catch that here so a
 * silently-empty render can never be mistaken for a pass.
 */
$broken = [];
foreach ($rendered as $name => $chunk) {
    if ('' === trim($chunk)) {
        $broken[] = "$name: rendered nothing";
        continue;
    }
    if (preg_match('/(Fatal error|Parse error|Uncaught|harness:)/i', $chunk, $m)) {
        $broken[] = "$name: {$m[1]} in rendered output";
    }
    if (false === strpos($chunk, '#!ipxe')) {
        $broken[] = "$name: output does not start an iPXE script";
    }
}
if ($broken) {
    foreach ($broken as $b) {
        fwrite(STDERR, "\nFAIL: $b\n");
    }
    exit(1);
}

/*
 * Behavior checks the golden cannot express.
 *
 * Each renders a scenario and asserts on something other than the exact bytes:
 * what a plugin was handed, whether a plugin's value survived, or whether a
 * secret escaped. 'expectHook' reads the BOOT_ITEM_NEW_SETTINGS payload;
 * 'expectLine' / 'refuteLine' match against the emitted script.
 */
$wimDeploy = $scenarios['task-deploy'];
$wimDeploy['host']['task']['image']['engine'] = 'wim';
$wimDeploy['host']['task']['image']['isEnabled'] = 1;
$wimDeploy['host']['task']['hostID'] = 1;
$winpe = $wimDeploy + [
    'httpproto' => 'https',
    'storageNodePin' => base64_encode(str_repeat('p', 32)),
    // The transport guard (#3029 U2): the node serves HTTPS, accepts HTTPS
    // captures into its root path, and holds a verified copy.
    'storageNodeFields' => ['serveHttps' => 1, 'acceptUpload' => 1, 'ftppath' => '/images/', 'webroot' => 'fog'],
    'verifiedNodes' => [1],
    'winpeMedia' => [7 => ['Task WinPE', true, true]],
    'printTaskNode' => true,
    'printTaskWrites' => true,
];
$winpe['request']['platform'] = 'efi';
$capture = $winpe;
$capture['host']['task']['typeID'] = 2;
$capture['host']['task']['tasktype']['id'] = 2;
$capture['host']['task']['tasktype']['capture'] = true;
$multicast = $winpe;
$multicast['host']['task']['typeID'] = 8;
$multicast['host']['task']['tasktype']['id'] = 8;
$multicast['host']['task']['tasktype']['multicast'] = true;
$noImaging = ['img=testimage', 'type=down', 'type=up', 'contenttoken=', 'uploadtoken='];
$winpeBoot = [
    'kernel https://10.0.0.1/fog/service/ipxe/wimboot || goto winpetaskfailed',
    'initrd https://10.0.0.1/fog/service/ipxe/winpe/7/bcd BCD || goto winpetaskfailed',
    'initrd https://10.0.0.1/fog/service/ipxe/winpe/7/boot.sdi boot.sdi || goto winpetaskfailed',
    'initrd https://10.0.0.1/fog/service/ipxe/winpe/7/boot.wim boot.wim || goto winpetaskfailed',
    // #3029 U2: the three files the WinPE script needs, as `initrd -n <name> <url> <name>`.
    'initrd -n fogwinpe.ps1 https://10.0.0.1/fog/service/winpe/fogwinpe.ps1 fogwinpe.ps1 || goto winpetaskfailed',
    'initrd -n winpeshl.ini https://10.0.0.1/fog/service/winpe/winpeshl.ini winpeshl.ini || goto winpetaskfailed',
    // The host and the task that this boot is for (#4563).
    'params || goto winpetaskfailed',
    'param fogmac 00:11:22:33:44:55 || goto winpetaskfailed',
    'param fogtaskid 1 || goto winpetaskfailed',
    'initrd -n fog.ini https://10.0.0.1/fog/service/winpe/config.php##params fog.ini || goto winpetaskfailed',
    'boot || goto winpetaskfailed',
    '#harness-task-node 1',
    '#harness-task-group 1',
    '#harness-task-saves 1',
    // Armed as a FOS boot is (#2607).
    '#harness-arms 1',
];
// Each refusal names its reason (#3029 U2).
$httpsBoot = 'WIM imaging needs an https boot address with a TLS pin for the FOG server.';
$winpeRefusals = [];
foreach ([
    'HTTP even with a known pin' => [['httpproto' => 'http'], $httpsBoot],
    'HTTPS without a pin' => [['storageNodePin' => ''], $httpsBoot],
    'HTTPS with an invalid pin' => [['storageNodePin' => 'invalid'], $httpsBoot],
    'no complete eligible media' => [
        ['winpeMedia' => [7 => ['Task WinPE', false, true]]],
        'No complete WinPE media is set to "Use for WIM imaging".',
    ],
    '32-bit UEFI' => [
        ['request' => ['platform' => 'efi', 'buildarch' => 'i386']],
        'WIM imaging needs an x86_64 client',
    ],
    'wrong host' => [['host' => ['task' => ['hostID' => 2]]], 'A WIM task needs a registered host.'],
    'pending host' => [['host' => ['pending' => true]], 'A WIM task needs a registered host.'],
] as $label => [$override, $reason]) {
    $winpeRefusals["WIM boot refuses $label"] = [
        'scenario' => array_replace_recursive($winpe, $override),
        'expectLine' => [$reason, '#harness-task-saves 0', '#harness-arms 0'],
        'refuteLine' => array_merge($noImaging, ['/ipxe/wimboot']),
    ];
}
$checks = [
    'Waiting Room is hidden on an unconfigured Core' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'extraItems' => ['fog.waitingroom' => 2],
        ],
        'refuteLine' => ['param waitingRoom 1', 'Fatal error'],
    ],
    'Waiting Room chains to admission before deciding whether to ask for a login' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
            'settings' => ['FOG_WAITING_ROOM_ENABLED' => '1'],
            'extraItems' => ['fog.waitingroom' => 2],
        ],
        'expectLine' => ['param waitingRoom 1', ':waitingroom-chain'],
        'refuteLine' => ['waitingtoken=', 'Fatal error'],
    ],
    'unregistered Waiting Room clients receive the registration hint' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios', 'waitingRoom' => '1'],
            'settings' => ['FOG_WAITING_ROOM_ENABLED' => '1'],
        ],
        'expectLine' => ['Use the native FOG registration menu', 'param waitingRoomReturn 1'],
        'refuteLine' => ['waitingtoken=', 'Fatal error'],
    ],
    'the enabled Waiting Room can be the configured automatic menu choice' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'settings' => ['FOG_WAITING_ROOM_ENABLED' => '1'],
            'menuRows' => [['id' => 900, 'name' => 'fog.waitingroom', 'default' => '1']],
        ],
        'expectLine' => ['choose --default fog.waitingroom', 'param waitingRoom 1'],
        'refuteLine' => ['Fatal error'],
    ],
    'a rejected automatic Waiting Room boot returns to the native menu' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios', 'waitingRoomReturn' => '1'],
            'settings' => ['FOG_WAITING_ROOM_ENABLED' => '1'],
            'menuRows' => [['id' => 900, 'name' => 'fog.waitingroom', 'default' => '1']],
        ],
        'expectLine' => ['choose --default fog.local', 'param waitingRoom 1'],
        'refuteLine' => ['choose --default fog.waitingroom', 'Fatal error'],
    ],
    'a stored WIM task refuses the FOS chain' => [
        'scenario' => $wimDeploy,
        'expectLine' => [$httpsBoot],
        'refuteLine' => ['type=down', 'img=testimage'],
    ],
    'WIM deploy boots the native media and records the storage assignment' => [
        'scenario' => $winpe,
        'expectLine' => $winpeBoot,
        'refuteLine' => array_merge($noImaging, ['kernel bzImage']),
    ],
    'WIM capture boots the native media and records the storage master' => [
        'scenario' => $capture,
        'expectLine' => $winpeBoot,
        'refuteLine' => array_merge($noImaging, ['kernel bzImage']),
    ],
    'WIM multicast stays refused' => [
        'scenario' => $multicast,
        'expectLine' => ['WIM images do not support multicast.', '#harness-task-saves 0'],
        'refuteLine' => array_merge($noImaging, ['/ipxe/wimboot']),
    ],
    'a failed storage binding prevents WIM boot' => [
        'scenario' => $winpe + ['taskSaveFails' => true],
        'expectLine' => ['Could not bind the WinPE task to its storage node.', '#harness-task-saves 1', '#harness-arms 0'],
        'refuteLine' => array_merge($noImaging, ['/ipxe/wimboot']),
    ],
] + $winpeRefusals + [
    'webroot reaches plugins as the bare form' => [
        'scenario' => [
            'hooks' => true,
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        ],
        'expectHook' => ['webserver' => '10.0.0.1', 'webroot' => 'fog'],
    ],
    'webroot keeps every segment of a nested install' => [
        'scenario' => [
            'hooks' => true,
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'settings' => ['FOG_WEB_ROOT' => '/apps/fog/'],
        ],
        'expectHook' => ['webroot' => 'apps/fog'],
    ],
    "a plugin's initrd survives to imgfetch" => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'hookMutations' => [
                'BOOT_ITEM_NEW_SETTINGS' => ['initrd' => 'plugin-init.xz'],
            ],
        ],
        'expectLine' => ['imgfetch plugin-init.xz', 'initrd=plugin-init.xz'],
        'refuteLine' => ['imgfetch init.xz'],
    ],
    "a plugin's imagefile still wins when it sets only that" => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'hookMutations' => [
                'BOOT_ITEM_NEW_SETTINGS' => ['imagefile' => 'plugin-image.xz'],
            ],
        ],
        'expectLine' => ['imgfetch plugin-image.xz', 'initrd=plugin-image.xz'],
    ],
    'initrd wins over imagefile when a plugin sets both' => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'hookMutations' => [
                'BOOT_ITEM_NEW_SETTINGS' => [
                    'initrd' => 'plugin-init.xz',
                    'imagefile' => 'plugin-image.xz',
                ],
            ],
        ],
        'expectLine' => ['imgfetch plugin-init.xz'],
    ],
    /*
     * An IPv6 web host and storage node address are bracketed wherever they
     * become the host of a URL or of the NFS target, and stay bare in
     * storageip=. Not in the golden: the IPv4 scenarios' bytes must not move.
     */
    'an IPv6 web host and node address are bracketed in URLs and storage=' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            [
                'settings' => ['FOG_WEB_HOST' => 'fd00::1'],
                'storageNodeIp' => 'fd00::2',
            ]
        ),
        'expectLine' => [
            'set fog-ip [fd00::1]',
            'web=http://[fd00::1]/fog/',
            'storage=[fd00::2]:/images/',
            'storageip=fd00::2',
        ],
        'refuteLine' => ['[fd00::2]:/images/ storageip=[', '\\['],
    ],
    /*
     * #2906: a storage node renders the menu over http for a web host that
     * is ANOTHER machine (the main server). When the database names that
     * address as an enabled storage node with a stored tlsPin, the kernel
     * line gives FOS https and that pin. Only the kernel line moves: fog-ip
     * and boot-url keep the request's scheme.
     */
    'a remote web host that is a storage node with a pin gets https and fogpin' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            [
                'settings' => ['FOG_WEB_HOST' => '192.0.2.7'],
                'extraStorageNodes' => [
                    [
                        'id' => 7,
                        'name' => 'Main',
                        'ip' => '192.0.2.7',
                        'path' => '/images/',
                        'isEnabled' => 1,
                        'isMaster' => 0,
                        'storagegroupID' => 1,
                        'tlsPin' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                    ],
                ],
            ]
        ),
        'expectLine' => [
            'web=https://192.0.2.7/fog/ fogpin=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'set fog-ip 192.0.2.7',
        ],
        'refuteLine' => ['web=http://192.0.2.7'],
    ],
    // A disabled row at the web host, with a different valid pin, is never
    // trusted: only the enabled row's pin reaches the kernel line.
    'a disabled node row beside the enabled one gives only the enabled pin' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            [
                'settings' => ['FOG_WEB_HOST' => '192.0.2.7'],
                'extraStorageNodes' => [
                    [
                        'id' => 7, 'name' => 'Main', 'ip' => '192.0.2.7',
                        'path' => '/images/', 'isEnabled' => 1, 'isMaster' => 0,
                        'storagegroupID' => 1,
                        'tlsPin' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                    ],
                    [
                        'id' => 8, 'name' => 'Old', 'ip' => '192.0.2.7',
                        'path' => '/images/', 'isEnabled' => 0, 'isMaster' => 0,
                        'storagegroupID' => 1,
                        'tlsPin' => 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=',
                    ],
                ],
            ]
        ),
        'expectLine' => [
            'web=https://192.0.2.7/fog/ fogpin=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        ],
        'refuteLine' => ['BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB='],
    ],
    'a node row that is only disabled gives http and no fogpin' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            [
                'settings' => ['FOG_WEB_HOST' => '192.0.2.7'],
                'extraStorageNodes' => [
                    [
                        'id' => 8, 'name' => 'Old', 'ip' => '192.0.2.7',
                        'path' => '/images/', 'isEnabled' => 0, 'isMaster' => 0,
                        'storagegroupID' => 1,
                        'tlsPin' => 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=',
                    ],
                ],
            ]
        ),
        'expectLine' => ['web=http://192.0.2.7/fog/'],
        'refuteLine' => ['fogpin=', 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB='],
    ],
    // A pinned row at ANOTHER address is not the web host's pin.
    'a pinned node row at another address gives http and no fogpin' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            [
                'settings' => ['FOG_WEB_HOST' => '192.0.2.7'],
                'extraStorageNodes' => [
                    [
                        'id' => 9, 'name' => 'Elsewhere', 'ip' => '192.0.2.8',
                        'path' => '/images/', 'isEnabled' => 1, 'isMaster' => 0,
                        'storagegroupID' => 1,
                        'tlsPin' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                    ],
                ],
            ]
        ),
        'expectLine' => ['web=http://192.0.2.7/fog/'],
        'refuteLine' => ['fogpin=', 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='],
    ],
    /*
     * The three sites the tasking check above does not reach. _booturl feeds
     * every 'chain -ar .../fog/service/' line. _storage outside a tasking is
     * the sysinfo kernel line. falseTasking() builds its own storage path.
     */
    'an IPv6 web host is bracketed in the boot-url chain lines' => [
        'scenario' => array_merge(
            $scenarios['unregistered-bios-x86'],
            ['settings' => ['FOG_WEB_HOST' => 'fd00::1']]
        ),
        'expectLine' => [
            'chain -ar http://[fd00::1]/fog/service/ipxe/boot.php##params',
        ],
        'refuteLine' => ['http://fd00::1'],
    ],
    'an IPv6 node address is bracketed in storage= outside a tasking' => [
        'scenario' => array_merge(
            $scenarios['unregistered-bios-x86'],
            ['storageNodeIp' => 'fd00::2']
        ),
        'expectLine' => ['storage=[fd00::2]:/images/ fosscripts=1 storageip=fd00::2'],
        'refuteLine' => ['storage=fd00::2'],
    ],
    'an IPv6 node address is bracketed in the false-tasking storage path' => [
        'scenario' => array_merge(
            $scenarios['falsetasking-unregistered'],
            ['storageNodeIp' => 'fd00::2']
        ),
        'expectLine' => ['storage=[fd00::2]:/images/', 'storageip=fd00::2'],
        'refuteLine' => ['storage=fd00::2', '\\['],
    ],
    'hostless boot uses the assigned root on the selected node' => [
        'scenario' => $scenarios['falsetasking-unregistered'] + [
            'storageNodeIp' => 'fd00::2',
            'storagePoolRoots' => [1 => '/assigned'],
        ],
        'expectLine' => ['storage=[fd00::2]:/assigned/', 'hostless=1'],
    ],
    'a pending host receives no boot token when the assigned root is refused' => [
        'scenario' => $scenarios['falsetasking-pending-host'] + ['storagePoolRoots' => [1 => null]],
        'expectLine' => ['echo Assigned storage path is unavailable', '#boottoken []'],
        'refuteLine' => ['type=down'],
    ],
    'a hostless deployment keeps database faults out of the boot response' => [
        'scenario' => $scenarios['falsetasking-pending-host'] + ['storagePoolRoots' => [1 => false]],
        'expectLine' => ['echo The server could not resolve the image storage.', '#boottoken []'],
        'refuteLine' => ['private database fault', 'type=down'],
    ],
    /*
     * A false tasking issues one boot token for a hostless task (forum
     * 18086). Exactly one call, carrying the first request MAC, the image's
     * name and the menu user. The needle is the whole #boottoken line, so a
     * second call or a missing field fails it.
     */
    'a false tasking issues one boot token for the MAC, image and user' => [
        'scenario' => array_merge(
            $scenarios['falsetasking-unregistered'],
            [
                'falseTasking' => array_merge(
                    $scenarios['falsetasking-unregistered']['falseTasking'],
                    ['name' => 'testimage']
                ),
                'falseTaskingUser' => 'menuuser',
            ]
        ),
        'expectLine' => [
            '#boottoken [{"taskType":"Deploy","image":"testimage",'
            . '"mac":"aa:bb:cc:dd:ee:ff","createdBy":"menuuser"}]',
        ],
    ],
    /*
     * The token reaches FOS on the kernel line, and a pending host gets
     * hostless=1 as well: it has a row but cannot check in as a host.
     */
    'an unregistered false tasking sends hostless=1 and the fogtoken' => [
        'scenario' => $scenarios['falsetasking-unregistered'],
        'expectLine' => [' hostless=1 fogtoken=fixedtoken0123456789abcdef'],
    ],
    'a pending host false tasking sends hostless=1 and the fogtoken' => [
        'scenario' => $scenarios['falsetasking-pending-host'],
        'expectLine' => [' hostless=1 fogtoken=fixedtoken0123456789abcdef'],
    ],
    'a registered non-pending false tasking sends no hostless' => [
        'scenario' => $scenarios['falsetasking-registered-pending'],
        'refuteLine' => ['hostless=1'],
    ],
    /*
     * shutdownforced=1 (#2286). FOS follows the server's task flag for the
     * end-of-task power state, unless the kernel line carries this. A
     * session's own flag is the task flag (BootToken::issue() copies it), so
     * it sends shutdown=1 and no shutdownforced. The other sources are fixed
     * at boot, so they send both.
     */
    'a session shutdown sends shutdown=1 and not shutdownforced' => [
        'scenario' => array_merge(
            $scenarios['falsetasking-unregistered'],
            ['falseTaskingSession' => ['id' => 5, 'port' => 9000, 'maxwait' => 5, 'shutdown' => 1]]
        ),
        'expectLine' => [' shutdown=1 '],
        'refuteLine' => ['shutdownforced=1'],
    ],
    'a false tasking with no shutdown sends neither' => [
        'scenario' => $scenarios['falsetasking-unregistered'],
        'refuteLine' => ['shutdown=1', 'shutdownforced=1'],
    ],
    'extraargs shutdown=1 on a false tasking sends shutdownforced=1' => [
        'scenario' => array_merge(
            $scenarios['falsetasking-unregistered'],
            ['request' => ['arch' => 'x86_64', 'platform' => 'bios', 'extraargs' => 'shutdown=1']]
        ),
        'expectLine' => [' shutdown=1 shutdownforced=1 '],
    ],
    'FOG_KERNEL_ARGS shutdown=1 on a false tasking sends shutdownforced=1' => [
        'scenario' => array_merge(
            $scenarios['falsetasking-unregistered'],
            ['settings' => ['FOG_KERNEL_ARGS' => 'quiet shutdown=1']]
        ),
        'expectLine' => [' shutdownforced=1 '],
        // The raw FOG_KERNEL_ARGS string already carries its own shutdown=1.
        // FOG_KERNEL_ARGS adds no standalone shutdown=1 token before
        // shutdownforced=1, as it never did before #2286.
        'refuteLine' => ['shutdown=1 shutdownforced=1'],
    ],
    // A pending host's kernel arguments reach this line too, and they are
    // fixed at boot, so they force the shutdown as well.
    'a pending host with kernelArgs shutdown=1 on a false tasking sends shutdownforced=1' => [
        'scenario' => array_merge(
            $scenarios['falsetasking-pending-host'],
            ['host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1, 'kernelArgs' => 'shutdown=1']]
        ),
        'expectLine' => [' shutdown=1 ', ' shutdownforced=1 '],
    ],
    /*
     * ipv6boot=1 tells FOS to bring IPv6 up. It follows how the client reached
     * this server, so only an IPv6 REMOTE_ADDR earns it. An IPv4-mapped
     * address (::ffff:a.b.c.d) is an IPv4 client on a dual-stack socket. Not
     * in the golden: the IPv4 scenarios' bytes must not move.
     */
    'a client that reached the server over IPv6 gets ipv6boot=1 in a tasking' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            ['remoteaddr' => 'fd00::50']
        ),
        'expectLine' => ['setmacto=${setmacto} ipv6boot=1'],
    ],
    'a client that reached the server over IPv6 gets ipv6boot=1 outside a tasking' => [
        'scenario' => array_merge(
            $scenarios['unregistered-bios-x86'],
            ['remoteaddr' => '2001:db8::50']
        ),
        'expectLine' => ['setmacto=${setmacto} ipv6boot=1'],
    ],
    'an IPv4-mapped client address does not get ipv6boot=1' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            ['remoteaddr' => '::ffff:10.0.0.7']
        ),
        'expectLine' => ['setmacto=${setmacto}'],
        'refuteLine' => ['ipv6boot=1'],
    ],
    'an IPv4 client address does not get ipv6boot=1' => [
        'scenario' => array_merge(
            $scenarios['task-deploy'],
            ['remoteaddr' => '10.0.0.7']
        ),
        'expectLine' => ['setmacto=${setmacto}'],
        'refuteLine' => ['ipv6boot=1'],
    ],
    'no host secret reaches this unauthenticated endpoint' => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'hostRow' => [
                'token' => 'TOKENSHOULDNOTAPPEAR',
                'pub_key' => 'PUBKEYSHOULDNOTAPPEAR',
                'sec_tok' => 'SECTOKSHOULDNOTAPPEAR',
                'productKey' => 'PRODKEYSHOULDNOTAPPEAR',
                'ADPass' => 'ADPASSSHOULDNOTAPPEAR',
                'ADPassLegacy' => 'ADPASSLEGACYSHOULDNOTAPPEAR',
            ],
        ],
        'expectLine' => ['set hostname testhost'],
        'refuteLine' => [
            'TOKENSHOULDNOTAPPEAR',
            'PUBKEYSHOULDNOTAPPEAR',
            'SECTOKSHOULDNOTAPPEAR',
            'PRODKEYSHOULDNOTAPPEAR',
            'ADPASSSHOULDNOTAPPEAR',
            'ADPASSLEGACYSHOULDNOTAPPEAR',
        ],
    ],
    /*
     * generateIpxeItems() emits host and inventory columns as `set` lines,
     * and service/inventory.php authenticates by MAC alone -- so anyone who
     * knows a MAC can write those columns. iPXE separates commands on a
     * newline and on `&&`/`||`/`;`, so an unsanitized value is an
     * unauthenticated command injection into the boot script of someone
     * else's machine, emitted above the menu where it runs before the user
     * sees anything.
     *
     * Each refute is the SEPARATOR plus the command, not the command alone:
     * once the separator is stripped the payload text survives harmlessly
     * inside the value, so a marker-only refute would report a pass on
     * output that still contained it. The matching expectLine pins that the
     * field is still emitted, so dropping the value outright does not pass
     * either.
     */
    'no host field can inject an iPXE command' => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'hostRow' => [
                'imagename' => "keepme\nchain http://attacker/newline.ipxe",
                'description2' => 'keepme && chain http://attacker/andand.ipxe',
                'description3' => 'keepme || chain http://attacker/oror.ipxe',
                'description4' => 'keepme ${boot-url}',
                'description5' => 'keepme ; chain http://attacker/semi.ipxe',
                'description6' => 'keepme ;& chain http://attacker/semiand.ipxe',
                'description8' => 'keepme; and this',
                'description9' => 'keepme ;${} ; ;| chain http://attacker/many.ipxe',
                'description7' => 'keepme \\ \\',
                'description10' => 'keepme ;\\',
            ],
        ],
        'expectLine' => [
            'set imagename keepme',
            'set description2 keepme',
            'set description3 keepme',
            'set description4 keepme',
            'set description5 keepme',
            'set description6 keepme',
            "\nset description7 keepme\n",
            "\nset description10 keepme\n",
            "\nset description8 keepme; and this\n",
            'set description9 keepme',
        ],
        'refuteLine' => [
            "\nchain http://attacker/newline.ipxe",
            '&& chain http://attacker/andand.ipxe',
            '|| chain http://attacker/oror.ipxe',
            'set description4 keepme ${boot-url}',
            '; chain http://attacker/semi.ipxe',
            '; chain http://attacker/semiand.ipxe',
            '; chain http://attacker/many.ipxe',
        ],
    ],
    /*
     * A flag set to off has to reach iPXE as `set <field> 0`, not as
     * nothing. iPXE conditionals are isset/iseq, so an omitted field and a
     * field that is false read identically -- which is what stopped GH-572's
     * "show this menu item only when the flag is set" case from working at
     * all. Covered here rather than in the golden because the golden's host
     * row carries no zero-valued column.
     *
     * The empty/null pair is asserted alongside deliberately: widening the
     * falsy guard is only correct if it stops at absent, and a guard that
     * emitted `set nothingset ` for an empty column would still satisfy the
     * zero half on its own.
     */
    'a false flag is emitted as 0, an absent one not at all' => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'hostRow' => [
                'enforce' => 0,
                'pending' => '0',
                'useAD' => false,
                'nothingset' => '',
                'nevermind' => null,
            ],
        ],
        'expectLine' => [
            "\nset enforce 0\n",
            "\nset pending 0\n",
            "\nset useAD 0\n",
        ],
        'refuteLine' => [
            'set nothingset',
            'set nevermind',
        ],
    ],
    /*
     * The constructor's only _parseMe() used to sit inside
     * `if ($StorageNode->isValid())`, so an install with no enabled storage
     * node emitted no header at all -- no '#!ipxe', which iPXE rejects
     * outright, so the machine does not boot rather than booting to a menu
     * with imaging missing. Asserted on the shebang and on a host variable,
     * because those are what the guard was swallowing; storage-ip is
     * genuinely conditional and is refuted here to pin that the fix moved
     * the flush out rather than moving the condition off.
     */
    'the header is emitted even with no storage node' => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'noStorageNode' => true,
        ],
        'expectLine' => [
            '#!ipxe',
            'set hostname testhost',
            'set boot-url ',
        ],
        'refuteLine' => ['set storage-ip'],
    ],
    /*
     * The host and the inventory are separate records read by the same
     * emitter, and they share column names: Route's inventory list joins the
     * host name in as `hostname` for the Inventory grid, and the host record
     * supplies the same variable from its own `name`. Both were emitted.
     *
     * An iPXE `set` is last-wins, so this was not merely a duplicate line --
     * the value the menu ended up using came from whichever record happened
     * to be read second. The inventory's `hostname` is given a DIFFERENT
     * value here on purpose: asserting only that the line appears once would
     * pass with the wrong record winning, which is the half that actually
     * matters.
     */
    'the host wins a variable the inventory also supplies' => [
        'scenario' => [
            'host' => ['id' => 1, 'name' => 'testhost'],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'inventoryRow' => [
                'hostname' => 'staleinventoryname',
                'sysman' => 'ACME',
            ],
        ],
        'expectLine' => [
            "\nset hostname testhost\n",
            "\nset sysman ACME\n",
        ],
        'expectCount' => ['set hostname ' => 1],
        'refuteLine' => ['staleinventoryname'],
    ],
    /*
     * fogproject#2083: the kernel line carries the image OS's family next
     * to osid, so FOS no longer needs its own list of osID numbers. An
     * empty value is "not sent" to FOS, so an image with no OS, and a
     * task with no image at all, both get osfamily= rather than an error.
     */
    'getTasking sends the family of the image OS' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'host' => [
                'id' => 1,
                'name' => 'testhost',
                'task' => [
                    'id' => 1,
                    'typeID' => 1,
                    'tasktype' => [
                        'id' => 1,
                        'imaging' => true,
                        'initneeded' => true,
                        'kernelArgs' => 'type=down',
                    ],
                    'image' => [
                        'id' => 1,
                        'osID' => 10,
                        'path' => 'testimage',
                        'format' => 5,
                        'imagetype' => 'mps',
                        'partitiontype' => 'all',
                    ],
                ],
            ],
        ],
        'expectLine' => [' osid=10 osfamily=windows irqpoll '],
    ],
    'getTasking sends an empty family for an image with no OS' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'host' => [
                'id' => 1,
                'name' => 'testhost',
                'task' => [
                    'id' => 1,
                    'typeID' => 1,
                    'tasktype' => [
                        'id' => 1,
                        'imaging' => true,
                        'initneeded' => true,
                        'kernelArgs' => 'type=down',
                    ],
                    'image' => [
                        'id' => 1,
                        'path' => 'testimage',
                        'format' => 5,
                        'imagetype' => 'mps',
                        'partitiontype' => 'all',
                    ],
                ],
            ],
        ],
        'expectLine' => [' osid= osfamily= irqpoll '],
    ],
    'getTasking sends an empty osid for a Debug task with no image (fos#300)' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'host' => [
                'id' => 1,
                'name' => 'testhost',
                'task' => [
                    'id' => 1,
                    'typeID' => 3,
                    'tasktype' => [
                        'id' => 3,
                        'imaging' => false,
                        'initneeded' => true,
                        'kernelArgs' => 'mode=onlydebug',
                    ],
                ],
            ],
        ],
        'expectLine' => [' osid= osfamily= irqpoll '],
        'refuteLine' => ['osid=0', 'Fatal error', 'Uncaught'],
    ],
    'getTasking sends an empty family for a task with no image' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'host' => [
                'id' => 1,
                'name' => 'testhost',
                'task' => [
                    'id' => 1,
                    'typeID' => 12,
                    'tasktype' => [
                        'id' => 12,
                        'imaging' => false,
                        'initneeded' => false,
                        'kernelArgs' => 'mode=wipe',
                    ],
                ],
            ],
        ],
        'expectLine' => [' osid= osfamily= irqpoll '],
        'refuteLine' => ['Fatal error', 'Uncaught'],
    ],
    'falseTasking sends the family of the image OS' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'falseTasking' => [
                'id' => 1,
                'osID' => 10,
                'path' => 'testimage',
                'format' => 5,
                'imagetype' => 'mps',
                'partitiontype' => 'all',
            ],
        ],
        'expectLine' => [' osid=10 osfamily=windows irqpoll '],
    ],
    // #4360: the API can write any text in the two type columns.
    'an image type is one plain word on the kernel line' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'falseTasking' => [
                'id' => 1,
                'path' => 'testimage',
                'format' => 5,
                'imagetype' => 'x ; reboot',
                'partitiontype' => 'a && exit',
            ],
        ],
        'expectLine' => [' imgType=xreboot imgPartitionType=aexit '],
        'refuteLine' => ['; reboot', '&& exit'],
    ],
    'falseTasking sends an empty family for an image with no OS' => [
        'scenario' => [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'falseTasking' => [
                'id' => 1,
                'path' => 'testimage',
                'format' => 5,
                'imagetype' => 'mps',
                'partitiontype' => 'all',
            ],
        ],
        'expectLine' => [' osid= osfamily= irqpoll '],
    ],
    /*
     * Forum 18086: qihost and sessionJoin refuse an unregistered or
     * pending host when the menu would not show it the item, before any Task
     * or token exists. The fixture rows ship fog.deployimage and
     * fog.multijoin at regMenu 1 (registered only). 'login' signs the menu
     * account in so the constructor reaches the dispatch.
     */
    'qihost is refused for an unregistered host the menu hides it from' => [
        'scenario' => $qihost = [
            'request' => [
                'arch' => 'x86_64', 'platform' => 'bios',
                'qihost' => '1', 'imageID' => '1',
                'username' => 'menuuser', 'password' => 'x',
            ],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'login' => true,
        ],
        'expectLine' => [
            'echo This host must be registered before it can be imaged.',
        ],
        'refuteLine' => ['fogtoken=', 'hostless=1', 'Fatal error'],
    ],
    'qihost is refused for a pending host the menu hides it from' => [
        'scenario' => array_merge(
            $qihost,
            ['host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1]]
        ),
        'expectLine' => [
            'echo This host must be registered before it can be imaged.',
        ],
        'refuteLine' => ['fogtoken=', 'Fatal error'],
    ],
    'qihost is refused when registration is off and the item is for 0' => [
        'scenario' => array_merge(
            $qihost,
            [
                'regMenu' => ['fog.deployimage' => 0],
                'settings' => ['FOG_REGISTRATION_ENABLED' => '0'],
            ]
        ),
        'expectLine' => [
            'echo This host must be registered before it can be imaged.',
        ],
        'refuteLine' => ['fogtoken='],
    ],
    'qihost issues a token for an unregistered host the menu shows it to' => [
        'scenario' => array_merge(
            $qihost,
            ['regMenu' => ['fog.deployimage' => 0]]
        ),
        'expectLine' => [' hostless=1 fogtoken=fixedtoken0123456789abcdef'],
        'refuteLine' => ['must be registered', 'Fatal error'],
    ],
    'qihost issues a token for a pending host the menu shows it to' => [
        'scenario' => array_merge(
            $qihost,
            [
                'host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1],
                'regMenu' => ['fog.deployimage' => 6],
            ]
        ),
        'expectLine' => [' hostless=1 fogtoken=fixedtoken0123456789abcdef'],
        'refuteLine' => ['must be registered'],
    ],
    // The registered path is the one that must not move, even when an admin
    // sets the item to 0: the gate never applies to a registered host.
    'qihost is never refused for a registered host' => [
        'scenario' => array_merge(
            $qihost,
            [
                'host' => ['id' => 1, 'name' => 'testhost'],
                'regMenu' => ['fog.deployimage' => 0],
            ]
        ),
        // The registered path renders the host's own lines and no token.
        'expectLine' => ['set hostname testhost'],
        'refuteLine' => ['must be registered', 'fogtoken=', 'Fatal error'],
    ],
    // Fail closed: no row for the item means the menu shows it to nobody.
    'qihost is refused when the item has no row at all' => [
        'scenario' => array_merge($qihost, ['dropItems' => ['fog.deployimage']]),
        'expectLine' => [
            'echo This host must be registered before it can be imaged.',
        ],
        'refuteLine' => ['fogtoken=', 'Fatal error'],
    ],
    // printDefault shows an item if any row of that name is visible, so the
    // gate allows it too: the first row is hidden (1), the second shown (0).
    'qihost is allowed when one of two same-name rows is visible' => [
        'scenario' => array_merge($qihost, ['extraItems' => ['fog.deployimage' => 0]]),
        'expectLine' => [' hostless=1 fogtoken=fixedtoken0123456789abcdef'],
        'refuteLine' => ['must be registered', 'Fatal error'],
    ],
    /*
     * The Deploy Image list. Each item and its :label come from the image
     * ID: two images with one path had one label, and iPXE goes to the first
     * of two equal labels, so the second image deployed the first.
     */
    'the image list gives two images with one path a label each' => [
        'scenario' => [
            'request' => ['imageID' => ''] + $qihost['request'],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'login' => true,
            'regMenu' => ['fog.deployimage' => 0],
            'settings' => ['FOG_IMAGE_LIST_MENU' => '1'],
            'imageRows' => [
                ['id' => 7, 'name' => 'Home', 'path' => 'win11'],
                ['id' => 8, 'name' => 'Pro', 'path' => 'win11'],
                ['id' => 9, 'name' => 'Old', 'path' => 'return'],
                ['id' => 10, 'name' => 'Büro && chain http://attacker/a', 'path' => 'x'],
                ['id' => 11, 'name' => 'Lab ; chain http://attacker/b', 'path' => 'y'],
            ],
        ],
        'expectLine' => [
            'item image7 Home (7)',
            ":image7\nset imageID 7\n",
            'item image8 Pro (8)',
            ":image8\nset imageID 8\n",
            ":image9\nset imageID 9\n",
            'item return Return to menu',
            // #4360: a name is text, and keeps its letters.
            'item image10 Büro',
            'item image11 Lab',
        ],
        'refuteLine' => ['item win11', ':win11', 'item return Old', 'Fatal error', '&& chain http://attacker', '; chain http://attacker'],
    ],
    'sessionJoin is refused for an unregistered host the menu hides it from' => [
        'scenario' => [
            'request' => [
                'arch' => 'x86_64', 'platform' => 'bios',
                'sessionJoin' => '1',
                'username' => 'menuuser', 'password' => 'x',
            ],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'login' => true,
        ],
        'expectLine' => [
            'echo This host must be registered before it can be imaged.',
        ],
        'refuteLine' => ['fogtoken=', 'Fatal error'],
    ],
    'sessionJoin is not refused for a host the menu shows it to' => [
        'scenario' => [
            'request' => [
                'arch' => 'x86_64', 'platform' => 'bios',
                'sessionJoin' => '1',
                'username' => 'menuuser', 'password' => 'x',
            ],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'login' => true,
            'regMenu' => ['fog.multijoin' => 0],
        ],
        'refuteLine' => ['must be registered', 'Fatal error'],
    ],
];

$checkFailures = [];
foreach ($checks as $label => $check) {
    $raw = renderScenario($renderer, $check['scenario'], $classFile);
    if (isset($check['expectHook'])) {
        $fired = json_decode($raw, true);
        if (!is_array($fired)) {
            $checkFailures[] = "$label: could not decode hook payloads";
            continue;
        }
        $scalars = null;
        foreach ($fired as $event) {
            if ('BOOT_ITEM_NEW_SETTINGS' === ($event['event'] ?? '')) {
                $scalars = $event['scalars'] ?? [];
                break;
            }
        }
        if (null === $scalars) {
            $checkFailures[] = "$label: BOOT_ITEM_NEW_SETTINGS never fired";
            continue;
        }
        foreach ($check['expectHook'] as $key => $want) {
            $have = array_key_exists($key, $scalars) ? $scalars[$key] : '<absent>';
            if ($have !== $want) {
                $checkFailures[] = sprintf(
                    "%s: '%s' was %s, expected %s",
                    $label,
                    $key,
                    var_export($have, true),
                    var_export($want, true)
                );
            }
        }
    }
    foreach ((array)($check['expectLine'] ?? []) as $needle) {
        if (false === strpos($raw, $needle)) {
            $checkFailures[] = "$label: expected to find '$needle'";
        }
    }
    foreach ((array)($check['refuteLine'] ?? []) as $needle) {
        if (false !== strpos($raw, $needle)) {
            $checkFailures[] = "$label: '$needle' must NOT appear";
        }
    }
    /*
     * For a variable two records can both supply. expectLine only proves the
     * right value is present somewhere; iPXE `set` is last-wins, so the
     * count is what proves the loser was not emitted after the winner.
     */
    foreach ((array)($check['expectCount'] ?? []) as $needle => $want) {
        $have = substr_count($raw, $needle);
        if ($have !== $want) {
            $checkFailures[] = sprintf(
                "%s: '%s' appears %d time(s), expected %d",
                $label,
                $needle,
                $have,
                $want
            );
        }
    }
}
/*
 * hostless=1 tells FOS that the server has no host for this computer. A
 * registration creates one and may then deploy in the same run, so with the
 * argument FOS skips the check-in and the hostname change.
 */
$registrationLines = preg_grep('/ mode=(?:manreg|autoreg)\b/', explode("\n", $actual));
if (!$registrationLines) {
    $checkFailures[] = 'registration: no scenario emits a registration line';
}
foreach (preg_grep('/ hostless=1\b/', $registrationLines) as $n => $line) {
    $checkFailures[] = 'registration: hostless=1 must NOT appear on line ' . ($n + 1);
}
if ($checkFailures) {
    fwrite(STDERR, "\nFAIL: behavior checks\n");
    foreach ($checkFailures as $f) {
        fwrite(STDERR, "  $f\n");
    }
    exit(1);
}
printf(
    "bootmenu-ipxe-output: %d behavior checks passed\n",
    count($checks)
);

$expected = file_get_contents($golden);
if ($actual === $expected) {
    echo "PASS\n";
    exit(0);
}

fwrite(STDERR, "\nFAIL: emitted iPXE differs from the golden file.\n\n");

$aLines = explode("\n", $expected);
$bLines = explode("\n", $actual);
$max = max(count($aLines), count($bLines));
$shown = 0;
for ($i = 0; $i < $max && $shown < 40; $i++) {
    $a = $aLines[$i] ?? '<missing>';
    $b = $bLines[$i] ?? '<missing>';
    if ($a === $b) {
        continue;
    }
    fwrite(
        STDERR,
        sprintf("  line %d:\n    -golden: %s\n    +actual: %s\n", $i + 1, $a, $b)
    );
    $shown++;
}
if ($shown >= 40) {
    fwrite(STDERR, "  ... further differences suppressed\n");
}
exit(1);
