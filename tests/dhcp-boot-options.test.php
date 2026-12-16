<?php
/**
 * The DHCP boot options for another DHCP server (#2900).
 *
 * DhcpBootOptions is pure, so this test drives it with plain arrays.
 *
 *   A  rows(): the order, the vendor class match, null for a missing name
 *   B  iscExample(): the installer template's match lines, a file per class
 *   C  dnsmasqExample(): proxy range, a pxe-service line per recorded type
 *
 * Usage: php tests/dhcp-boot-options.test.php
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

use FOG\Net\DhcpBootOptions as D;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/PxeHealth.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/DhcpBootOptions.php';

FogTestHarness::boot('dhcp-boot-options');
FogTestHarness::fakeDb();

$t = new FogChecks();
$all = [
    'bios' => 'undionly.kkpxe',
    'uefi32' => 'i386-efi/snponly.efi',
    'uefi64' => 'secureboot/snponly-shimx64.efi',
    'arm64' => 'arm64-efi/snponly.efi',
];

// ---- A: rows() -----------------------------------------------------------
$rows = D::rows($all);
$t->check(
    'rows: five types in order',
    ['BIOS', 'UEFI x86 (32-bit)', 'UEFI x64', 'ARM64 UEFI', 'iPXE (second stage)']
        === array_column($rows, 'type')
);
$t->check(
    'rows: the vendor class match of each type',
    ['PXEClient:Arch:00000', 'PXEClient:Arch:00006', 'PXEClient:Arch:00007',
        'PXEClient:Arch:00011', 'user-class "iPXE"'] === array_column($rows, 'match')
);
$t->check(
    'rows: the file of each type, default.ipxe for iPXE',
    ['undionly.kkpxe', 'i386-efi/snponly.efi', 'secureboot/snponly-shimx64.efi',
        'arm64-efi/snponly.efi', 'default.ipxe'] === array_column($rows, 'file')
);
$t->check(
    'rows: a missing or empty name is null',
    [null, null, 'secureboot/snponly-shimx64.efi', null, 'default.ipxe']
        === array_column(D::rows(['uefi64' => $all['uefi64'], 'bios' => '', 'uefi32' => null]), 'file')
);

// ---- B: iscExample() -----------------------------------------------------
$isc = D::iscExample('10.0.0.5', $all);
$t->check('isc: next-server', false !== strpos($isc, "next-server 10.0.0.5;\n"));
// Every class block, exactly as configureDHCP() in lib/common/functions.sh
// writes it: the match line and the filename line.
$vc = '    match if substring(option vendor-class-identifier, 0, 20) = "PXEClient:Arch:';
$notIpxe = ' and (not exists user-class or option user-class != "iPXE");' . "\n";
$classes = [
    'iPXE' => '    match if exists user-class and option user-class = "iPXE"'
        . ' and (not exists vendor-class-identifier or substring(option'
        . ' vendor-class-identifier, 0, 20) != "PXEClient:Arch:00000");' . "\n"
        . '    filename "default.ipxe";',
    'Legacy' => $vc . '00000";' . "\n" . '    filename "undionly.kkpxe";',
    'UEFI-32-2' => $vc . '00002"' . $notIpxe . '    filename "i386-efi/snponly.efi";',
    'UEFI-32-1' => $vc . '00006"' . $notIpxe . '    filename "i386-efi/snponly.efi";',
    'UEFI-64-1' => $vc . '00007"' . $notIpxe . '    filename "secureboot/snponly-shimx64.efi";',
    'UEFI-64-2' => $vc . '00008"' . $notIpxe . '    filename "secureboot/snponly-shimx64.efi";',
    'UEFI-64-3' => $vc . '00009"' . $notIpxe . '    filename "secureboot/snponly-shimx64.efi";',
    'UEFI-ARM64' => $vc . '00011"' . $notIpxe . '    filename "arm64-efi/snponly.efi";',
];
foreach ($classes as $name => $body) {
    $t->check(
        'isc: class ' . $name . ' has the installer match line and its file',
        false !== strpos($isc, 'class "' . $name . '" {' . "\n" . $body . "\n}\n")
    );
}
$t->check(
    'isc: the classes come in the installer order',
    array_keys($classes) === array_map(
        function ($m) {
            return $m[1];
        },
        (function ($text) {
            preg_match_all('/^class "([^"]+)" \{/m', $text, $m, PREG_SET_ORDER);
            return $m;
        })($isc)
    )
);
$part = D::iscExample('10.0.0.5', ['bios' => 'undionly.kkpxe']);
$t->check(
    'isc: a class with no recorded file is omitted',
    false !== strpos($part, 'class "Legacy"') && false === strpos($part, 'UEFI')
);
$t->check('isc: no BIOS file, no Legacy class', false === strpos(D::iscExample('10.0.0.5', []), 'Legacy'));

// ---- C: dnsmasqExample() -------------------------------------------------
$dns = D::dnsmasqExample('10.0.0.5', $all);
$t->check(
    'dnsmasq: port 0 and the proxy range',
    false !== strpos($dns, "port=0\n") && false !== strpos($dns, "dhcp-range=10.0.0.5,proxy\n")
);
foreach ([
    'X86PC' => 'undionly.kkpxe',
    'IA32_EFI' => 'i386-efi/snponly.efi',
    'x86-64_EFI' => 'secureboot/snponly-shimx64.efi',
    'BC_EFI' => 'secureboot/snponly-shimx64.efi',
    'ARM64_EFI' => 'arm64-efi/snponly.efi',
] as $type => $file) {
    $t->check(
        'dnsmasq: pxe-service ' . $type . ' ends with the file and ", <ip>"',
        1 === preg_match('/^pxe-service=' . preg_quote($type, '/') . ', "[^"]+", '
            . preg_quote($file, '/') . ', 10\.0\.0\.5$/m', $dns)
    );
}
$t->check(
    'dnsmasq: the plain BIOS dhcp-boot, dhcp-no-override and the prompt',
    false !== strpos($dns, "dhcp-boot=undionly.kkpxe,,10.0.0.5\n")
    && false !== strpos($dns, "dhcp-no-override\n")
    && false !== strpos($dns, "pxe-prompt=\"Booting FOG Client\", 1\n")
);
$t->check(
    'dnsmasq: a vendorclass line per tag',
    false !== strpos($dns, "dhcp-vendorclass=BIOS,PXEClient:Arch:00000\n")
    && false !== strpos($dns, "dhcp-vendorclass=UEFI32,PXEClient:Arch:00006\n")
    && false !== strpos($dns, "dhcp-vendorclass=UEFI,PXEClient:Arch:00007\n")
    && false !== strpos($dns, "dhcp-vendorclass=UEFI64,PXEClient:Arch:00009\n")
    && false !== strpos($dns, "dhcp-vendorclass=ARM64,PXEClient:Arch:00011\n")
);
$t->check(
    'dnsmasq: a per-tag dhcp-boot line, UEFI and UEFI64 both with the uefi64 file',
    false !== strpos($dns, "dhcp-boot=net:UEFI32,i386-efi/snponly.efi,,10.0.0.5\n")
    && false !== strpos($dns, "dhcp-boot=net:UEFI,secureboot/snponly-shimx64.efi,,10.0.0.5\n")
    && false !== strpos($dns, "dhcp-boot=net:UEFI64,secureboot/snponly-shimx64.efi,,10.0.0.5\n")
    && false !== strpos($dns, "dhcp-boot=net:ARM64,arm64-efi/snponly.efi,,10.0.0.5\n")
);
$t->check(
    'dnsmasq: the order of the page, dhcp-range last',
    strpos($dns, 'port=0') < strpos($dns, 'dhcp-no-override')
    && strpos($dns, 'dhcp-no-override') < strpos($dns, 'dhcp-vendorclass=')
    && strpos($dns, 'dhcp-vendorclass=') < strpos($dns, 'dhcp-boot=net:')
    && strpos($dns, 'dhcp-boot=net:') < strpos($dns, 'pxe-prompt')
    && strpos($dns, 'pxe-prompt') < strpos($dns, 'pxe-service=')
    && "dhcp-range=10.0.0.5,proxy\n" === substr($dns, -strlen("dhcp-range=10.0.0.5,proxy\n"))
);
$noArm = D::dnsmasqExample('10.0.0.5', ['bios' => 'undionly.kkpxe']);
$t->check(
    'dnsmasq: an unrecorded type has no pxe-service, vendorclass or dhcp-boot line',
    false !== strpos($noArm, 'pxe-service=X86PC') && false === strpos($noArm, 'ARM64')
        && false === strpos($noArm, 'IA32_EFI') && false === strpos($noArm, 'UEFI')
        && false === strpos($noArm, 'dhcp-boot=net:')
        && false !== strpos($noArm, "dhcp-vendorclass=BIOS,PXEClient:Arch:00000\n")
);

$t->finish();
