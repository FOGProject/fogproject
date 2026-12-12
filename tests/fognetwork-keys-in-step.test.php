<?php
/**
 * The .fognetwork key list, its type table, and NetworkServices must agree.
 *
 * #2267. The installer keeps the DHCP, DNS and RA settings in .fognetwork
 * (not .fogsettings), and the Network Services page reads them through
 * NetworkServices::config(). The two live in different languages (shell
 * functions in lib/common/functions.sh, a PHP class) and nothing else binds
 * them. If the class reads a key the file never holds, the page reports "Not
 * managed by FOG" for a service FOG does manage, and nothing errors: config()
 * answers '' for a missing key.
 *
 * Three more things are pinned here, because each drifts quietly:
 *  - _networkSettingKeys (what is written) and _networkSettingType (what the
 *    loader accepts) name the same keys;
 *  - none of those keys is also in managedKeys, which would write it into
 *    .fogsettings, a file bash sources, a second time;
 *  - the phase 1 .fognetwork.pub is no longer written.
 *
 * Static source check, modeled on whoami-keys-in-step.test.php: the shell
 * side is bash and cannot be executed here.
 *
 * Usage: php tests/fognetwork-keys-in-step.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$repo = dirname(__DIR__);
$classFile = $repo . '/packages/web/src/Net/NetworkServices.php';
$funcsFile = $repo . '/lib/common/functions.sh';

foreach ([$classFile, $funcsFile] as $f) {
    if (!is_readable($f)) {
        fwrite(STDERR, "FAIL: cannot read $f\n");
        exit(1);
    }
}
$class = file_get_contents($classFile);
$funcs = file_get_contents($funcsFile);

$expected = [
    'DHCP_enabled', 'DHCP_engine', 'DHCP_service_name', 'DHCP_router',
    'DHCP_dns_server_ip', 'DHCP_range_start', 'DHCP_range_end',
    'DHCP6_range_start', 'DHCP6_range_end', 'DHCP6_dns', 'DHCP_proxy',
    'DHCP_dnsmasq_dns', 'DHCP_dnsmasq_domain', 'DHCP6_stateless', 'DHCP6_ra',
    'DHCP6_slaac', 'DHCP6_boot_only', 'DHCP_lease_time', 'DHCP_ntp_servers', 'DHCP_domain_search',
];
$fails = [];

if (!preg_match('/\n_networkSettingKeys\(\) \{\n    echo ([^}]+?)\n\}/', $funcs, $m)) {
    fwrite(STDERR, "FAIL: could not find _networkSettingKeys in functions.sh\n");
    exit(1);
}
$shellKeys = preg_split(
    '/[\s\\\\]+/',
    trim($m[1]),
    -1,
    PREG_SPLIT_NO_EMPTY
);

if ($shellKeys !== $expected) {
    $fails[] = '_networkSettingKeys is not the agreed key list.'
        . ' shell: [' . implode(', ', $shellKeys) . ']'
        . ' expected: [' . implode(', ', $expected) . ']';
}

// The loader's allow-list is the type table: every written key needs a type,
// and a type for a key that is never written is dead.
if (!preg_match('/\n_networkSettingType\(\) \{\n(.*?)\n\}\n/s', $funcs, $mt)) {
    fwrite(STDERR, "FAIL: could not find _networkSettingType in functions.sh\n");
    exit(1);
}
preg_match_all('/^\s+([A-Za-z0-9_|]+)\)\s+echo\s+(\w+)/m', $mt[1], $tm, PREG_SET_ORDER);
$typed = [];
$shellTypes = [];
foreach ($tm as $row) {
    foreach (explode('|', $row[1]) as $k) {
        $typed[] = $k;
        $shellTypes[$k] = $row[2];
    }
}
// The PHP side: NetworkServices::TYPES must be the same key => type map, plus
// the NET_ copies. A change to one side without the other fails here.
$netCopies = [
    'NET_interface' => 'iface',
    'NET_fog_server_ip' => 'ip4',
    'NET_subnet_mask' => 'ip4',
    // The DNS Names page's copies. Read only, like the NET_ ones above.
    'NET_hostname' => 'host',
    'PKI_san_dns_names' => 'hostlist',
    'PKI_san_ip_addresses' => 'iplist',
    // The installer's answer to _externallyManagedLeaf (#2313), also a copy.
    'PKI_web_leaf_external' => 'yesno',
    // The resolved boot file names (#2267), for the PXE Health page. Copies,
    // typed only on the PHP side: the loader ignores them, so they are not in
    // _networkSettingType. _bootPathValid is the shell rule, checked below.
    'NET_boot_bios' => 'bootpath',
    'NET_boot_uefi32' => 'bootpath',
    'NET_boot_uefi64' => 'bootpath',
    'NET_boot_arm64' => 'bootpath',
    // The one name key .fognetwork OWNS (#2313): FOGNetworkServices writes it
    // and the loader reads it. It is listed here because it is not one of the
    // DHCP keys. The loader check below pins that it is read, not ignored.
    // Its own PHP type, 'extranames': the installer refuses the whole list on
    // an uppercase or wildcard entry, so the page uses NetworkNames::validList().
    'NET_extra_server_names' => 'extranames',
    // The --extra-server-ip copy, for the webhook URL guard. Read only, and
    // typed only on the PHP side: the loader ignores it.
    'NET_extra_server_ips' => 'iplist',
];
if (!preg_match('/const TYPES = \[(.*?)\n    \];/s', $class, $mp)) {
    $fails[] = 'could not find NetworkServices::TYPES';
    $phpTypes = [];
} else {
    preg_match_all("/'([A-Za-z0-9_]+)' => '(\w+)'/", $mp[1], $pm, PREG_SET_ORDER);
    $phpTypes = [];
    foreach ($pm as $row) {
        $phpTypes[$row[1]] = $row[2];
    }
}
$phpNoNet = $phpTypes;
foreach ($netCopies as $k => $type) {
    if (($phpNoNet[$k] ?? null) !== $type) {
        $fails[] = "NetworkServices::TYPES must type $k as '$type'";
    }
    unset($phpNoNet[$k]);
}
ksort($phpNoNet);
ksort($shellTypes);
if ($phpNoNet !== $shellTypes) {
    $fails[] = 'NetworkServices::TYPES and _networkSettingType disagree.'
        . ' php: ' . json_encode($phpNoNet)
        . ' shell: ' . json_encode($shellTypes);
}
foreach (array_diff($shellKeys, $typed) as $k) {
    $fails[] = "'$k' is written to .fognetwork but has no type, so the loader"
        . ' would reject it';
}
foreach (array_diff($typed, $shellKeys) as $k) {
    $fails[] = "'$k' has a type but is never written to .fognetwork";
}

// Every key the class reads: a quoted NET_/PKI_/DHCP_/DHCP6_ literal.
preg_match_all("/'((?:NET|PKI|DHCP6?)_[A-Za-z0-9_]+)'/", $class, $cm);
$read = array_values(array_unique($cm[1]));
if (count($read) < 1) {
    $fails[] = 'NetworkServices names no config keys; this test has stopped'
        . ' testing anything and needs its pattern checked';
}
// The NET_ copies are the extras: .fogsettings owns them, and .fognetwork
// carries a copy for the web.
foreach ($read as $k) {
    if (!in_array($k, $shellKeys, true) && !isset($netCopies[$k])) {
        $fails[] = "NetworkServices reads '$k', which .fognetwork does not hold";
    }
}

// The file is world-readable on purpose, so it must not widen to a secret.
foreach ($shellKeys as $k) {
    if (preg_match('/pass|secret|token|key$/i', $k)) {
        $fails[] = "'$k' looks like a secret and must not be in a 0644 file";
    }
}

// The moved keys must NOT also be managed keys, and NET_interface must stay.
if (preg_match('/local -a managedKeys=\((.*?)\n    \)/s', $funcs, $m3)) {
    $managed = preg_split(
        '/\s+/',
        trim(preg_replace('/#[^\n]*/', '', $m3[1])),
        -1,
        PREG_SPLIT_NO_EMPTY
    );
    foreach ($shellKeys as $k) {
        if (in_array($k, $managed, true)) {
            $fails[] = "'$k' is in managedKeys, so it would be written into"
                . ' .fogsettings as well as .fognetwork';
        }
    }
    if (!in_array('NET_interface', $managed, true)) {
        $fails[] = 'NET_interface must stay in managedKeys: .fogsettings owns it';
    }
} else {
    $fails[] = 'could not parse managedKeys out of functions.sh';
}

// The .fognetwork copy of NET_interface is published for the web.
if (!preg_match('/settingLine NET_interface\n.*?_networkSettingKeys\)/s', $funcs)) {
    $fails[] = 'writeUpdateFile no longer writes the NET_interface copy into'
        . ' .fognetwork';
}
// The DNS Names copies (names and addresses) are written for the web, never
// copied from the web, and the loader ignores them.
if (!preg_match('/\n\s+NET_hostname\|PKI_san_dns_names\|PKI_san_ip_addresses\|PKI_web_leaf_external\) continue ;;/', $funcs)) {
    $fails[] = 'loadNetworkSettings no longer ignores the DNS Names copies';
}
// The boot file names (#2267): written for the web, ignored by the loader,
// kept by the daemon's writer, and judged by one rule on both sides.
if (!preg_match('/\n\s+NET_boot_bios\|NET_boot_uefi32\|NET_boot_uefi64\|NET_boot_arm64\) continue ;;/', $funcs)) {
    $fails[] = 'loadNetworkSettings no longer ignores the NET_boot_ copies';
}
$runner = (string)file_get_contents($repo . '/packages/web/src/Service/NetworkServiceRunner.php');
$settingsSrc = (string)file_get_contents($repo . '/packages/web/src/Net/NetworkSettings.php');
foreach (['NET_boot_bios', 'NET_boot_uefi32', 'NET_boot_uefi64', 'NET_boot_arm64'] as $k) {
    if (!preg_match('/settingLine ' . $k . '\n.*?_networkSettingKeys\)/s', $funcs)) {
        $fails[] = "writeUpdateFile no longer writes the $k copy into .fognetwork";
    }
    if (!preg_match("/const NET_COPIES = \[.*?'$k'.*?\];/s", $runner)) {
        $fails[] = "NetworkServiceRunner::NET_COPIES drops $k, so a Network Settings save would erase it";
    }
    if (false !== strpos($settingsSrc, "'$k'")) {
        $fails[] = "'$k' is named in NetworkSettings, which is the web's write path";
    }
}
// One list of names, judged by the shell rule and the PHP rule.
require_once $classFile;
$bootNames = [
    'undionly.kkpxe' => true, '10secdelay/undionly.kkpxe' => true,
    'i386-efi/snponly.efi' => true, 'secureboot/snponly-shimx64.efi' => true,
    'secureboot/arm64-efi/ipxe-shimaa64.efi' => true, str_repeat('a', 128) => true,
    str_repeat('a', 129) => false, '' => false, '/etc/passwd' => false,
    '../x' => false, 'a/../x' => false, 'a/..' => false, '..' => false,
    'a b' => false, 'a;b' => false, 'a$b' => false, "a\nb" => false,
    'a/./b' => true, 'a..b' => true, '.hidden' => true,
];
$shellProbe = ['. ' . escapeshellarg($funcsFile) . ' >/dev/null 2>&1'];
foreach (array_keys($bootNames) as $i => $n) {
    $shellProbe[] = '_bootPathValid ' . escapeshellarg((string)$n) . ' && echo ' . $i . ':1 || echo ' . $i . ':0';
}
$shellOut = (string)shell_exec('bash -c ' . escapeshellarg(implode("\n", $shellProbe)) . ' 2>/dev/null');
preg_match_all('/^(\d+):([01])$/m', $shellOut, $sm, PREG_SET_ORDER);
$shellVerdict = [];
foreach ($sm as $row) {
    $shellVerdict[(int)$row[1]] = '1' === $row[2];
}
foreach (array_keys($bootNames) as $i => $n) {
    $want = $bootNames[$n];
    $php = \FOG\Net\NetworkServices::bootPathValid((string)$n);
    $sh = $shellVerdict[$i] ?? null;
    if ($php !== $want || $sh !== $want) {
        $fails[] = 'the bootpath rule disagrees on ' . json_encode((string)$n)
            . ': want ' . json_encode($want) . ', php ' . json_encode($php)
            . ', shell ' . json_encode($sh);
    }
}
// NET_extra_server_names is the exception: the loader READS it, behind the
// name-list check, and the installer writes it back so a rewrite keeps it.
if (!preg_match('/\n\s+NET_extra_server_names\)\n\s+if ! _extraServerNamesValid "\$val"; then/', $funcs)
    || !preg_match('/printf -v "\$key" \'%s\' "\$val"\n\s+continue\n\s+;;/', $funcs)
) {
    $fails[] = 'loadNetworkSettings no longer reads NET_extra_server_names behind _extraServerNamesValid';
}
if (!preg_match('/settingLine NET_extra_server_names\n.*?_networkSettingKeys\)/s', $funcs)) {
    $fails[] = 'writeUpdateFile no longer writes NET_extra_server_names back into .fognetwork';
}
// NET_extra_server_ips (the webhook URL guard's copy of --extra-server-ip):
// the installer writes it from PKI_extra_ip_addresses and the loader ignores
// it; the daemon's writer keeps it through a save; the web never writes it.
if (!preg_match('/\n\s+NET_extra_server_ips\) continue ;;/', $funcs)) {
    $fails[] = 'loadNetworkSettings no longer ignores the NET_extra_server_ips copy';
}
if (!preg_match('/settingLine NET_extra_server_ips\n.*?_networkSettingKeys\)/s', $funcs)
    || !preg_match('/for xip in \$\{PKI_extra_ip_addresses\}/', $funcs)
) {
    $fails[] = 'writeUpdateFile no longer writes NET_extra_server_ips from PKI_extra_ip_addresses into .fognetwork';
}
if (!preg_match("/const NET_COPIES = \[.*?'NET_extra_server_ips'.*?\];/s", $runner)) {
    $fails[] = 'NetworkServiceRunner::NET_COPIES drops NET_extra_server_ips, so a save would erase it';
}
if (false !== strpos($settingsSrc, "'NET_extra_server_ips'")) {
    $fails[] = "'NET_extra_server_ips' is named in NetworkSettings, which is the web's write path";
}
$settingsText = (string)file_get_contents($repo . '/packages/web/src/Net/NetworkSettings.php');
foreach (['NET_hostname', 'PKI_san_dns_names', 'PKI_san_ip_addresses'] as $k) {
    if (!preg_match('/settingLine ' . $k . '\n.*?_networkSettingKeys\)/s', $funcs)) {
        $fails[] = "writeUpdateFile no longer writes the $k copy into .fognetwork";
    }
    if (false !== strpos($settingsText, "'$k'")) {
        $fails[] = "'$k' is named in NetworkSettings, which is the web's write path";
    }
}
// No certificate or key path is copied into the world-readable file: the page
// reads the served certificate itself.
if (preg_match('/settingLine PKI_web_vhost_(key|cert)\n.*?_networkSettingKeys\)/s', $funcs)) {
    $fails[] = 'writeUpdateFile copies a PKI_web_vhost_ path into .fognetwork';
}
// Phase 1's file is replaced, not kept beside it.
if (preg_match('/>\s*"\$fogprogramdir\/\.fognetwork\.pub"/', $funcs)) {
    $fails[] = 'the installer still writes .fognetwork.pub';
}
if (false !== strpos($class, '.fognetwork.pub')) {
    $fails[] = 'NetworkServices still names .fognetwork.pub';
}

if ($fails) {
    echo 'FAIL fognetwork-keys-in-step (' . count($fails) . " problem(s))\n";
    foreach ($fails as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
echo 'ok fognetwork-keys-in-step: ' . count($shellKeys)
    . ' keys agree; the class reads ' . count($read) . " of them\n";
exit(0);
