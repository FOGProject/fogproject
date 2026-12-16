<?php
/**
 * The DHCP boot options of this server, for another DHCP server.
 *
 * PHP version 7.4+
 *
 * @category DhcpBootOptions
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * What an admin's own DHCP server, relay or ProxyDHCP needs to boot a client
 * into FOG (#2900).
 *
 * Option 67 depends on the client type, so the Routing and Relay page shows
 * one row per type and two ready-to-paste examples. Every method is pure: no
 * database and no I/O. The page reads the boot file names the installer
 * recorded (NET_boot_*) and hands them here. A name that is missing or empty
 * is null, which means "not recorded", and its row, class or line is left out.
 *
 * The values are returned raw. The page escapes them when it prints them.
 *
 * The ISC match expressions mirror the template of configureDHCP() in
 * lib/common/functions.sh. The dnsmasq lines follow the fog-docs page
 * installation/network-setup/proxy-dhcp.
 *
 * @category DhcpBootOptions
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class DhcpBootOptions
{
    /**
     * The client types, in page order. 'key' is the boot file key (null for
     * iPXE, which always gets default.ipxe), 'match' the text that selects it.
     *
     * @var array
     */
    const TYPES = [
        ['type' => 'BIOS', 'match' => 'PXEClient:Arch:00000', 'key' => 'bios'],
        ['type' => 'UEFI x86 (32-bit)', 'match' => 'PXEClient:Arch:00006', 'key' => 'uefi32'],
        ['type' => 'UEFI x64', 'match' => 'PXEClient:Arch:00007', 'key' => 'uefi64'],
        ['type' => 'ARM64 UEFI', 'match' => 'PXEClient:Arch:00011', 'key' => 'arm64'],
        ['type' => 'iPXE (second stage)', 'match' => 'user-class "iPXE"', 'key' => null],
    ];
    /**
     * The ISC classes after iPXE and Legacy: name, architecture, boot file key.
     * The same list and order as the installer template.
     *
     * @var array
     */
    const ISC_UEFI = [
        ['UEFI-32-2', '00002', 'uefi32'],
        ['UEFI-32-1', '00006', 'uefi32'],
        ['UEFI-64-1', '00007', 'uefi64'],
        ['UEFI-64-2', '00008', 'uefi64'],
        ['UEFI-64-3', '00009', 'uefi64'],
        ['UEFI-ARM64', '00011', 'arm64'],
    ];
    /**
     * The dnsmasq vendor class tags: tag, architecture, boot file key. The
     * names follow the fog-docs page (UEFI is 7, UEFI64 is 9).
     *
     * @var array
     */
    const DNSMASQ_TAGS = [
        ['BIOS', '00000', 'bios'],
        ['UEFI32', '00006', 'uefi32'],
        ['UEFI', '00007', 'uefi64'],
        ['UEFI64', '00009', 'uefi64'],
        ['ARM64', '00011', 'arm64'],
    ];
    /**
     * The dnsmasq pxe-service types: type, menu text, boot file key. dnsmasq
     * names 7 x86-64_EFI and 9 BC_EFI, the reverse of RFC 4578.
     *
     * @var array
     */
    const DNSMASQ_SERVICES = [
        ['X86PC', 'Boot to FOG', 'bios'],
        ['IA32_EFI', 'Boot to FOG UEFI 32', 'uefi32'],
        ['x86-64_EFI', 'Boot to FOG UEFI', 'uefi64'],
        ['BC_EFI', 'Boot to FOG UEFI PXE-BC', 'uefi64'],
        ['ARM64_EFI', 'Boot to FOG ARM64', 'arm64'],
    ];

    /**
     * One boot file name, or null when it is not recorded.
     *
     * @param array  $bootFiles the names, keyed by PxeHealth::ARCHS
     * @param string $key       the key
     *
     * @return string|null the name
     */
    private static function _name(array $bootFiles, $key)
    {
        $name = $bootFiles[$key] ?? null;
        return (is_string($name) && '' !== $name) ? $name : null;
    }

    /**
     * One row per client type.
     *
     * @param array $bootFiles the names, keyed by PxeHealth::ARCHS
     *
     * @return array rows of type, match and file (string or null)
     */
    public static function rows(array $bootFiles)
    {
        $rows = [];
        foreach (self::TYPES as $t) {
            $rows[] = [
                'type' => $t['type'],
                'match' => $t['match'],
                'file' => null === $t['key']
                    ? PxeHealth::DEFAULT_IPXE
                    : self::_name($bootFiles, $t['key']),
            ];
        }
        return $rows;
    }

    /**
     * An ISC dhcpd example.
     *
     * @param string $serverIp  the address of this server
     * @param array  $bootFiles the names, keyed by PxeHealth::ARCHS
     *
     * @return string the text
     */
    public static function iscExample($serverIp, array $bootFiles)
    {
        $notIpxe = ' and (not exists user-class or option user-class != "iPXE")';
        $vendor = function ($arch) use ($notIpxe) {
            return '    match if substring(option vendor-class-identifier, 0, 20)'
                . ' = "PXEClient:Arch:' . $arch . '"' . $notIpxe . ";\n";
        };
        $out = 'next-server ' . $serverIp . ";\n"
            . "class \"iPXE\" {\n"
            . '    match if exists user-class and option user-class = "iPXE"'
            . ' and (not exists vendor-class-identifier or'
            . ' substring(option vendor-class-identifier, 0, 20)'
            . ' != "PXEClient:Arch:00000");' . "\n"
            . '    filename "' . PxeHealth::DEFAULT_IPXE . "\";\n}\n";
        $bios = self::_name($bootFiles, 'bios');
        if (null !== $bios) {
            // Legacy BIOS does not exclude user class iPXE (#2565).
            $out .= "class \"Legacy\" {\n"
                . '    match if substring(option vendor-class-identifier, 0, 20)'
                . ' = "PXEClient:Arch:00000";' . "\n"
                . '    filename "' . $bios . "\";\n}\n";
        }
        foreach (self::ISC_UEFI as $c) {
            $file = self::_name($bootFiles, $c[2]);
            if (null === $file) {
                continue;
            }
            $out .= 'class "' . $c[0] . "\" {\n"
                . $vendor($c[1])
                . '    filename "' . $file . "\";\n}\n";
        }
        return $out;
    }

    /**
     * A dnsmasq ProxyDHCP example.
     *
     * @param string $serverIp  the address of this server
     * @param array  $bootFiles the names, keyed by PxeHealth::ARCHS
     *
     * @return string the text
     */
    public static function dnsmasqExample($serverIp, array $bootFiles)
    {
        // The structure of the fog-docs page, minus its logging, TFTP root
        // and comments. It has no iPXE line: iPXE chains default.ipxe from
        // autoexec.ipxe in the TFTP root.
        $out = "port=0\n";
        $bios = self::_name($bootFiles, 'bios');
        if (null !== $bios) {
            $out .= 'dhcp-boot=' . $bios . ',,' . $serverIp . "\n";
        }
        $out .= "dhcp-no-override\n";
        foreach (self::DNSMASQ_TAGS as $s) {
            if (null !== self::_name($bootFiles, $s[2])) {
                $out .= 'dhcp-vendorclass=' . $s[0] . ',PXEClient:Arch:'
                    . $s[1] . "\n";
            }
        }
        foreach (self::DNSMASQ_TAGS as $s) {
            $file = self::_name($bootFiles, $s[2]);
            // BIOS has its plain dhcp-boot above.
            if (null === $file || 'BIOS' === $s[0]) {
                continue;
            }
            $out .= 'dhcp-boot=net:' . $s[0] . ',' . $file . ',,'
                . $serverIp . "\n";
        }
        $out .= "pxe-prompt=\"Booting FOG Client\", 1\n";
        foreach (self::DNSMASQ_SERVICES as $s) {
            $file = self::_name($bootFiles, $s[2]);
            if (null === $file) {
                continue;
            }
            $out .= 'pxe-service=' . $s[0] . ', "' . $s[1] . '", '
                . $file . ', ' . $serverIp . "\n";
        }
        return $out . 'dhcp-range=' . $serverIp . ",proxy\n";
    }
}
