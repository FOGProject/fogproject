<?php
/**
 * FOGNetworkServices applies Network Settings requests.
 *
 * #2267 phase 3c. The root daemon takes a stored request, validates it again,
 * writes /opt/fog/.fognetwork, and runs the installer's own DHCP code through
 * lib/common/apply-network.sh. A web-originated value reaches a root shell
 * function, so what is pinned here is the walls around that:
 *
 *   A  the pure decisions: the merge and the slaac rule, the placeholder on
 *      re-validate, the value guard, the trust decision
 *   B  the writer: its output parses back through NetworkServices::config()
 *      to the same values, its keys are the installer's, its mode is 0644
 *   C  an end-to-end apply in a temporary tree with a FAKE installer script:
 *      success, failure with rollback, a validation failure, a guard failure
 *   D  the script is started from an argv ARRAY, with no argument and a clean
 *      environment
 *
 * The root-ownership guard cannot be run as root here, so
 * NetworkServiceRunner::$expectedOwner is set to the test's own uid. The
 * guard's decision is also tested directly.
 *
 * Usage: php tests/network-settings-apply.test.php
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

use FOG\Net\NetworkServices;
use FOG\Service\NetworkServiceRunner as R;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
$t = new FogChecks();

$work = sys_get_temp_dir() . '/fog-netapply-' . getmypid();
mkdir($work, 0700, true);
// A strict umask, so a file mode the code does not set itself shows up as 0600.
umask(0077);
register_shutdown_function(function () use ($work) {
    exec('rm -rf ' . escapeshellarg($work));
});

// ---- A: the pure decisions ----------------------------------------------
$cfg = [
    'DHCP_enabled' => 'yes',
    'DHCP_engine' => 'dnsmasq',
    'DHCP_service_name' => 'fog-dnsmasq.service',
    'DHCP_range_start' => '192.0.2.100',
    'DHCP_range_end' => '192.0.2.200',
    'DHCP_router' => '192.0.2.1',
    'DHCP6_range_start' => 'fd00::100',
    'DHCP6_range_end' => 'fd00::1ff',
    'DHCP6_ra' => 'prefix',
    'DHCP6_slaac' => 'yes',
    'NET_interface' => 'eth0',
];
$merged = R::mergeSettings($cfg, ['DHCP_range_start' => '192.0.2.50']);
$t->check(
    'merge: the validated value wins, the rest comes from the file',
    '192.0.2.50' === $merged['DHCP_range_start'] && '192.0.2.200' === $merged['DHCP_range_end']
    && 'fog-dnsmasq.service' === $merged['DHCP_service_name']
);
$t->check(
    'merge: exactly the 20 DHCP_ and DHCP6_ keys, no NET_ copy, a missing key as empty',
    20 === count($merged) && array_keys($merged) === R::SETTING_KEYS
    && !isset($merged['NET_interface']) && '' === $merged['DHCP6_dns']
    && '' === $merged['DHCP_lease_time'] && '' === $merged['DHCP_ntp_servers'] && '' === $merged['DHCP_domain_search']
);
$t->check('merge: a slaac setting that can work is kept', 'yes' === $merged['DHCP6_slaac']);
$t->check(
    'merge: the validated slaac value is carried, on and off',
    'yes' === R::mergeSettings(['DHCP6_slaac' => ''] + $cfg, ['DHCP6_slaac' => 'yes'])['DHCP6_slaac']
    && '' === R::mergeSettings($cfg, ['DHCP6_slaac' => ''])['DHCP6_slaac']
);
$t->check(
    'merge: the new keys are carried from the validated values',
    '7200' === R::mergeSettings($cfg, ['DHCP_lease_time' => '7200'])['DHCP_lease_time']
    && '192.0.2.3' === R::mergeSettings($cfg, ['DHCP_ntp_servers' => '192.0.2.3'])['DHCP_ntp_servers']
    && 'a.test,b.test' === R::mergeSettings($cfg, ['DHCP_domain_search' => 'a.test,b.test'])['DHCP_domain_search']
);
$slaac = function (array $over) use ($cfg) {
    return R::mergeSettings($over + $cfg, [])['DHCP6_slaac'];
};
$t->check('slaac rule: stateless on clears it', '' === $slaac(['DHCP6_stateless' => 'yes']));
$t->check('slaac rule: no router advertisement clears it', '' === $slaac(['DHCP6_ra' => '']));
$t->check('slaac rule: no v6 pool clears it', '' === $slaac(['DHCP6_range_start' => '', 'DHCP6_range_end' => '']));
$t->check('slaac rule: an engine other than dnsmasq clears it', '' === $slaac(['DHCP_engine' => 'kea']));
$bootOnly = function (array $over) use ($cfg) {
    return R::mergeSettings($over + ['DHCP6_boot_only' => 'yes'] + $cfg, [])['DHCP6_boot_only'];
};
$t->check('boot-only rule: a value that can work is kept, on dnsmasq and on kea', 'yes' === $bootOnly([]) && 'yes' === $bootOnly(['DHCP_engine' => 'kea']));
$t->check('boot-only rule: an engine other than dnsmasq or kea clears it', '' === $bootOnly(['DHCP_engine' => 'isc']));
$t->check('boot-only rule: stateless on clears it', '' === $bootOnly(['DHCP6_stateless' => 'yes']));
$t->check('boot-only rule: no v6 pool clears it', '' === $bootOnly(['DHCP6_range_start' => '', 'DHCP6_range_end' => '']));
$t->check(
    'boot-only rule: a value in the payload that ends the pool clears it as well',
    '' === R::mergeSettings(['DHCP6_boot_only' => 'yes'] + $cfg, ['DHCP6_range_start' => '', 'DHCP6_range_end' => ''])['DHCP6_boot_only']
);
$t->check(
    'slaac rule: a value in the payload that ends the pool clears it as well',
    '' === R::mergeSettings($cfg, ['DHCP6_range_start' => '', 'DHCP6_range_end' => ''])['DHCP6_slaac']
);

$ph = '#   No router address added';
$in = R::revalidationInput(
    ['DHCP_router' => $ph, 'DHCP_dns_server_ip' => '192.0.2.2', 'DHCP_range_start' => '#x'],
    ['DHCP_router' => $ph, 'DHCP_dns_server_ip' => '#   No dns']
);
$t->check(
    're-validate: a kept placeholder equal to the file goes in as the empty text',
    '' === $in['DHCP_router']
);
$t->check(
    'and a real address, and a key that is not a placeholder key, are left alone',
    '192.0.2.2' === $in['DHCP_dns_server_ip'] && '#x' === $in['DHCP_range_start']
);
$in = R::revalidationInput(['DHCP_router' => '#   Some other comment'], ['DHCP_router' => $ph]);
$t->check('a "#" value that differs from the file is not mapped, so validate() refuses it', '#   Some other comment' === $in['DHCP_router']);

$t->check('value guard: a plain set passes', null === R::valueGuard(['A' => '192.0.2.1', 'B' => '', 'C' => '#   No router']));
$t->check('value guard: a single quote is refused, by key', 'B' === R::valueGuard(['A' => 'x', 'B' => "a'b"]));
$t->check('value guard: a newline is refused', 'A' === R::valueGuard(['A' => "a\nb=c"]));
$t->check('value guard: a carriage return is refused', 'A' === R::valueGuard(['A' => "a\rb"]));
$t->check('value guard: a trailing newline is refused (the pattern ends in /D)', 'A' === R::valueGuard(['A' => "a\n"]));

$ok = ['path' => '/p', 'uid' => 0, 'mode' => 0100755];
$t->check('trust: root-owned, not group or world writable, passes', null === R::trustDecision([$ok, $ok], 0));
$t->check(
    'trust: a non-root owner is refused, named, with the reason',
    ['path' => '/q', 'reason' => 'not owned by root'] === R::trustDecision([$ok, ['path' => '/q', 'uid' => 1000, 'mode' => 0100755]], 0)
);
$t->check(
    'trust: a group-writable file is refused, with the reason',
    ['path' => '/g', 'reason' => 'group-writable'] === R::trustDecision([['path' => '/g', 'uid' => 0, 'mode' => 0100775]], 0)
);
$t->check(
    'trust: a world-writable directory is refused, with the reason',
    ['path' => '/w', 'reason' => 'world-writable'] === R::trustDecision([['path' => '/w', 'uid' => 0, 'mode' => 040757]], 0)
);
$t->check(
    'trust: a missing path (uid -1) is refused, as missing',
    ['path' => '/m', 'reason' => 'missing'] === R::trustDecision([['path' => '/m', 'uid' => -1, 'mode' => 0]], 0)
);
$t->check(
    'trust: a symlink is refused as a symlink, even when root owns it',
    ['path' => '/l', 'reason' => 'a symlink'] === R::trustDecision([['path' => '/l', 'uid' => 0, 'mode' => 0120755]], 0)
);
$t->check('trust: the expected uid is the parameter, not a constant', null === R::trustDecision([['path' => '/p', 'uid' => 1000, 'mode' => 0100755]], 1000));
// The ancestors of the install directory: the default stop is /, so every one
// up to and including / is an entry. A test moves the stop to its own tree.
$mk = $work . '/ancestors/a/b';
mkdir($mk, 0755, true);
$defaultStop = R::$trustStopAt;
$walked = array_column(R::trustEntries($mk), 'path');
$t->check('ancestors: the default stop is /', '/' === $defaultStop);
$t->check(
    'ancestors: with the default stop, every ancestor of the install directory is an entry, up to and including /',
    in_array('/', $walked, true) && in_array(realpath($work), $walked, true)
    && in_array(realpath($work . '/ancestors/a'), $walked, true)
);
$defaultConf = R::$fogConfDir;
mkdir($work . '/ancestors/conf', 0755, true);
R::$trustStopAt = $work;
R::$fogConfDir = $work . '/ancestors/conf';
$walked = array_column(R::trustEntries($mk), 'path');
R::$trustStopAt = $defaultStop;
R::$fogConfDir = $defaultConf;
$t->check(
    'ancestors: a stop directory is checked, and is the last one: nothing above it is an entry',
    in_array(realpath($work), $walked, true) && !in_array(dirname(realpath($work)), $walked, true)
    && !in_array('/', $walked, true)
);
$t->check('ancestors: the fog.conf directory is /etc/fog by default', '/etc/fog' === $defaultConf);

// ---- B: the writer ---------------------------------------------------------
$funcs = (string)file_get_contents($root . '/lib/common/functions.sh');
$t->check(
    'the writer: SETTING_KEYS is the installer\'s _networkSettingKeys, in its order',
    1 === preg_match('/\n_networkSettingKeys\(\) \{\n    echo ([^}]+?)\n\}/', $funcs, $m)
    && preg_split('/[\s\\\\]+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) === R::SETTING_KEYS
);
// The four NET_boot_ names are what the installer resolves with no BOOT_ key
// set (_biosBootFile and _uefiBootFile). The daemon writer must carry them
// through a save (#2267), so they sit in the config it is given.
$netCfg = [
    'NET_interface' => 'eth0', 'NET_fog_server_ip' => '192.0.2.10', 'NET_subnet_mask' => '255.255.255.0',
    'NET_boot_bios' => 'undionly.kkpxe', 'NET_boot_uefi32' => 'i386-efi/snponly.efi',
    'NET_boot_uefi64' => 'snponly.efi', 'NET_boot_arm64' => 'arm64-efi/snponly.efi',
    // Written by the installer from PKI_extra_ip_addresses, which this run does
    // not set: both writers must emit it empty, in the same place.
    'NET_extra_server_ips' => '',
];
$full = [
    'DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_service_name' => 'fog-dnsmasq.service',
    'DHCP_router' => $ph, 'DHCP_dns_server_ip' => '192.0.2.2', 'DHCP_range_start' => '192.0.2.50',
    'DHCP_range_end' => '192.0.2.99', 'DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00::1ff',
    'DHCP6_dns' => 'fd00::53,fd00::54', 'DHCP_proxy' => '', 'DHCP_dnsmasq_dns' => 'yes',
    'DHCP_dnsmasq_domain' => 'fog.test', 'DHCP6_stateless' => '', 'DHCP6_ra' => 'prefix', 'DHCP6_slaac' => 'yes',
    'DHCP6_boot_only' => 'yes',
    'DHCP_lease_time' => '7200', 'DHCP_ntp_servers' => '192.0.2.3,192.0.2.4', 'DHCP_domain_search' => 'fog.test,example.org',
];
$text = R::networkFileText($netCfg, $full, '2026-11-30 12:00:00 UTC', 7);
file_put_contents($work . '/roundtrip', $text);
$back = (new NetworkServices('/nonexistent', '/nonexistent', $work . '/roundtrip'))->config();
$expect = array_filter($netCfg + $full, function ($v) {
    return '' !== $v;
});
// config() keeps an empty value as ''. Compare on the non-empty ones, and
// check that the empty keys are written.
$t->check(
    'the writer: the file parses back through NetworkServices::config() to the same values',
    array_filter($back, function ($v) {
        return '' !== $v;
    }) === $expect
);
$t->check(
    'and every one of the 20 keys, and the thirteen NET_/PKI_ copies, is a line of the file',
    20 + 13 === preg_match_all("/^[A-Za-z0-9_]+='[^']*'\$/m", $text)
);

// The installer's writer, run for real in a bash subprocess against a
// temporary fogprogramdir, with the same 20 values and the same NET_ copies.
// Only the comment lines may differ: the setting lines must be identical,
// in the same order, with the same quoting. The writer is inline in
// writeUpdateFile(), which can be called alone on a temporary tree (as
// tests/fognetwork-file.test.sh does), so the real function is used and no
// copy of its format is made here.
$par = $work . '/parity';
mkdir($par . '/opt/fog', 0700, true);
copy($root . '/lib/common/functions.sh', $par . '/functions.sh');
$assign = '';
foreach ($netCfg + $full as $k => $v) {
    $assign .= $k . "='" . $v . "'\n";
}
file_put_contents($par . '/values.sh', $assign);
file_put_contents(
    $par . '/run.sh',
    "error_log='$par/error.log'\n: > \"\$error_log\"\nversion='1.6.0-test'\n"
    . "fogprogramdir='$par/opt/fog'\n"
    . ". '$par/functions.sh' >/dev/null 2>&1\n"
    . ". '$par/values.sh'\n"
    . "writeUpdateFile >/dev/null 2>&1\n"
);
shell_exec('/bin/bash ' . escapeshellarg($par . '/run.sh') . ' >/dev/null 2>&1');
$settingLines = function ($text) {
    return array_values(array_filter(
        explode("\n", $text),
        function ($line) {
            return '' !== trim($line) && '#' !== ltrim($line)[0];
        }
    ));
};
$theirs = (string)@file_get_contents($par . '/opt/fog/.fognetwork');
$mine = $settingLines($text);
$t->check(
    'parity: the installer writer ran, and wrote the 13 copies and the 20 settings',
    33 === count($settingLines($theirs))
);
$t->check(
    'parity: the daemon writer\'s setting lines are the installer writer\'s, in the same order and quoting',
    $mine === $settingLines($theirs)
);
// The daemon's rewrite keeps NET_extra_server_ips (the webhook URL guard reads
// it): it comes back through config() and out through the writer unchanged.
$ipsFile = $work . '/ips-roundtrip';
file_put_contents($ipsFile, "NET_extra_server_ips='198.51.100.7 203.0.113.9'\n");
$ipsCfg = (new NetworkServices('/nonexistent', '/nonexistent', $ipsFile))->config();
$t->check(
    'the daemon writer preserves NET_extra_server_ips through a save',
    '198.51.100.7 203.0.113.9' === ($ipsCfg['NET_extra_server_ips'] ?? null)
    && false !== strpos(R::networkFileText($ipsCfg, $full, '2026-11-30 12:00:00 UTC', 7), "NET_extra_server_ips='198.51.100.7 203.0.113.9'\n")
);
$t->check(
    'the daemon writer says who wrote the file, and keeps the rest of the header',
    0 === strpos($text, '## Written by FOGNetworkServices from the Network Settings page, not by the installer.' . "\n## The DHCP, DNS and router advertisement settings.\n")
    && 0 === strpos($theirs, "## Written by the FOG installer.\n## The DHCP, DNS and router advertisement settings.\n")
);

// ---- C: end to end, in a temporary tree, with a fake installer script ------
/**
 * Makes a fresh install tree with a fake installer script.
 *
 * @param string $dir the tree
 * @param array  $cfg the lines of .fognetwork
 *
 * @return string the original text of .fognetwork
 */
function makeTree($dir, array $cfg)
{
    exec('rm -rf ' . escapeshellarg($dir));
    mkdir($dir . '/lib/common', 0755, true);
    chmod($dir, 0755);
    chmod($dir . '/lib', 0755);
    chmod($dir . '/lib/common', 0755);
    $text = "## test\n";
    foreach ($cfg as $k => $v) {
        $text .= "$k='$v'\n";
    }
    file_put_contents($dir . '/.fognetwork', $text);
    chmod($dir . '/.fognetwork', 0644);
    file_put_contents($dir . '/lib/common/functions.sh', "# the installer functions\n");
    chmod($dir . '/lib/common/functions.sh', 0644);
    // What else root sources: config.sh of lib/common and of a distro,
    // .fogsettings (mode 0600, as the installer writes it), and fog.conf in
    // its own directory beside the tree.
    mkdir($dir . '/lib/ubuntu', 0755, true);
    chmod($dir . '/lib/ubuntu', 0755);
    foreach (['/lib/common/config.sh', '/lib/ubuntu/config.sh'] as $cfgFile) {
        file_put_contents($dir . $cfgFile, "# config\n");
        chmod($dir . $cfgFile, 0644);
    }
    file_put_contents($dir . '/.fogsettings', "# settings\n");
    chmod($dir . '/.fogsettings', 0600);
    $conf = dirname($dir) . '/etc-fog';
    exec('rm -rf ' . escapeshellarg($conf));
    mkdir($conf, 0755, true);
    chmod($conf, 0755);
    file_put_contents($conf . '/fog.conf', "fogprogramdir='$dir'\n");
    chmod($conf . '/fog.conf', 0644);
    // The fake: it logs each run (argument count, environment, the settings
    // file it was started against), then exits with the code the test set for
    // that run, after a line the way the installer prints a failure.
    $fake = "#!/bin/bash\n"
        . "d='$dir'\n"
        . "n=\$(wc -l < \"\$d/runs\" 2>/dev/null || echo 0)\n"
        . "echo run >> \"\$d/runs\"\n"
        . "echo \"\$#:\$*\" > \"\$d/args.\$n\"\n"
        . "env | sort > \"\$d/env.\$n\"\n"
        . "pwd > \"\$d/cwd.\$n\"\n"
        . "date +%s > \"\$d/second.\$n\"\n"
        . "cp \"\$d/.fognetwork\" \"\$d/seen.\$n\"\n"
        . "mapfile -t codes < \"\$d/codes\"\n"
        . "code=\${codes[\$n]:-0}\n"
        . "[[ \$code == slow ]] && { sleep 5; exit 0; }\n"
        // A hung child, as systemctl or kea-dhcp4 -t would be: its pid is
        // recorded, and the script then outlives any timeout.
        . "[[ \$code == orphan ]] && { sleep 60 & echo \$! > \"\$d/bgpid\"; sleep 30; exit 0; }\n"
        . "[[ \$code != 0 ]] && echo \"Failed! dhcp did not start (run \$n)\"\n"
        . "exit \$code\n";
    file_put_contents($dir . '/lib/common/apply-network.sh', $fake);
    chmod($dir . '/lib/common/apply-network.sh', 0755);
    file_put_contents($dir . '/codes', "0\n0\n");
    return $text;
}
/**
 * Whether a process is alive. A zombie is dead: it has no code to run.
 *
 * @param int $pid the process id
 *
 * @return bool
 */
function pidIsRunning($pid)
{
    $stat = @file_get_contents('/proc/' . (int)$pid . '/stat');
    if (false !== $stat) {
        $after = substr($stat, (int)strrpos($stat, ')') + 2, 1);
        return 'Z' !== $after && 'X' !== $after;
    }
    return function_exists('posix_kill') && @posix_kill((int)$pid, 0);
}
$runs = function ($dir) {
    return is_file($dir . '/runs') ? count(file($dir . '/runs')) : 0;
};
$tree = $work . '/fog';
$base = $netCfg + [
    'DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_service_name' => 'fog-dnsmasq.service',
    'DHCP_router' => $ph, 'DHCP_dns_server_ip' => '192.0.2.2', 'DHCP_range_start' => '192.0.2.100',
    'DHCP_range_end' => '192.0.2.200', 'DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_dns' => '',
    'DHCP_proxy' => '', 'DHCP_dnsmasq_dns' => '', 'DHCP_dnsmasq_domain' => '',
    'DHCP6_stateless' => '', 'DHCP6_ra' => '', 'DHCP6_slaac' => '', 'DHCP6_boot_only' => '',
];
// The payload the page stores: every editable key, the placeholder kept.
$payload = [
    'DHCP_range_start' => '192.0.2.50', 'DHCP_range_end' => '192.0.2.99', 'DHCP_router' => $ph,
    'DHCP_dns_server_ip' => '192.0.2.2', 'DHCP_lease_time' => '', 'DHCP_ntp_servers' => '',
    'DHCP_domain_search' => '', 'DHCP6_range_start' => '', 'DHCP6_range_end' => '',
    'DHCP6_dns' => '', 'DHCP6_stateless' => '', 'DHCP6_ra' => '', 'DHCP6_slaac' => '',
    'DHCP6_boot_only' => '', 'DHCP_dnsmasq_dns' => '', 'DHCP_dnsmasq_domain' => '',
];
R::$fogProgramDir = $tree;
// fog.conf's directory is in the temporary tree, and the ancestor walk stops
// at it: /tmp above is world-writable by design and is not the test's.
R::$fogConfDir = $work . '/etc-fog';
R::$trustStopAt = $work;
R::$expectedOwner = fileowner($work);
R::$scriptTimeout = 20;
// The steps go to a file, so a test can empty the record and read it again
// without the analyzer taking the empty array it was set to as its value.
$stepFile = $work . '/steps';
file_put_contents($stepFile, '');
$log = function ($line) use ($stepFile) {
    file_put_contents($stepFile, $line . "\n", FILE_APPEND);
};
$stepLogged = function ($line) use ($stepFile) {
    return in_array($line, explode("\n", (string)file_get_contents($stepFile)), true);
};

// success
$old = makeTree($tree, $base);
putenv('FOG_NETAPPLY_LEAK=1');
$res = R::apply(['id' => 11, 'payload' => $payload], $log);
$new = (string)file_get_contents($tree . '/.fognetwork');
$cfgNow = (new NetworkServices('/nonexistent', '/nonexistent', $tree . '/.fognetwork'))->config();
$t->check('success: the request is applied', 'applied' === $res['state']);
$t->check(
    'success: the new file is in place, with the new pool, the kept placeholder and the NET_ copies',
    '192.0.2.50' === ($cfgNow['DHCP_range_start'] ?? '') && '192.0.2.99' === ($cfgNow['DHCP_range_end'] ?? '')
    && $ph === ($cfgNow['DHCP_router'] ?? '') && 'eth0' === ($cfgNow['NET_interface'] ?? '')
);
$t->check(
    'success: .fognetwork.bak holds the old file, and both files are mode 0644 (under a umask of 0077)',
    $old === (string)file_get_contents($tree . '/.fognetwork.bak')
    && 0644 === (fileperms($tree . '/.fognetwork') & 0777) && 0644 === (fileperms($tree . '/.fognetwork.bak') & 0777)
    && !file_exists($tree . '/.fognetwork.tmp')
);
$t->check('success: the script ran once, on the NEW file', 1 === $runs($tree) && $new === (string)file_get_contents($tree . '/seen.0'));
$t->check('success: each step is logged', $stepLogged('settings file written') && $stepLogged('running the installer script'));
// D: the argv and the environment, behaviorally.
$t->check('argv: the script got no argument', "0:\n" === (string)file_get_contents($tree . '/args.0'));
$envText = (string)file_get_contents($tree . '/env.0');
$t->check(
    'env: PATH and LANG are set, and a variable of the daemon is not passed on',
    false !== strpos($envText, "PATH=/usr/sbin:/usr/bin:/sbin:/bin\n") && false !== strpos($envText, "LANG=C\n")
    && false === strpos($envText, 'FOG_NETAPPLY_LEAK')
);
$t->check('env: the script starts in /', "/\n" === (string)file_get_contents($tree . '/cwd.0'));
putenv('FOG_NETAPPLY_LEAK');

// failure: rollback runs
$old = makeTree($tree, $base);
file_put_contents($tree . '/codes', "1\n0\n");
$res = R::apply(['id' => 12, 'payload' => $payload], $log);
$t->check('failure: the request is failed', 'failed' === $res['state']);
$t->check('failure: the old file is restored', $old === (string)file_get_contents($tree . '/.fognetwork'));
$t->check(
    'failure: the script ran twice, the second time on the old file (the rollback)',
    2 === $runs($tree) && $old === (string)file_get_contents($tree . '/seen.1')
    && $old !== (string)file_get_contents($tree . '/seen.0')
);
$t->check(
    'failure: the message holds the output tail, the exit status and says the rollback succeeded',
    false !== strpos($res['message'], 'Failed! dhcp did not start (run 0)')
    && false !== strpos($res['message'], 'exit 1') && false !== strpos($res['message'], 'rollback succeeded')
);
$t->check('failure: the message fits the column', strlen($res['message']) <= 1024);
// The installer names a config backup <config>.<one-second timestamp>, and
// the generators mv over it: a second run in the same second as the first
// would replace the backup of the original config with the new one.
$sec0 = (int)trim((string)@file_get_contents($tree . '/second.0'));
$sec1 = (int)trim((string)@file_get_contents($tree . '/second.1'));
$t->check(
    'failure: the rollback run starts in a later second than the first run (' . $sec0 . ' then ' . $sec1 . ')',
    $sec0 > 0 && $sec1 > $sec0
);
$old = makeTree($tree, $base);
file_put_contents($tree . '/codes', "1\n1\n");
$res = R::apply(['id' => 13, 'payload' => $payload], $log);
$t->check(
    'failure: a rollback that fails is said so',
    'failed' === $res['state'] && false !== strpos($res['message'], 'rollback failed')
    && $old === (string)file_get_contents($tree . '/.fognetwork')
);
// a long output keeps its end, and the message stays inside the column
$old = makeTree($tree, $base);
file_put_contents(
    $tree . '/lib/common/apply-network.sh',
    "#!/bin/bash\nfor i in \$(seq 1 4000); do echo \"line \$i of noise\"; done\necho THE-LAST-LINE\nexit 1\n"
);
$res = R::apply(['id' => 14, 'payload' => $payload], $log);
$t->check(
    'failure: a long output is cut to its end, inside the 1024 characters',
    false !== strpos($res['message'], 'THE-LAST-LINE') && strlen($res['message']) <= 1024
);
// a script that never ends is killed
$old = makeTree($tree, $base);
file_put_contents($tree . '/codes', "slow\n0\n");
R::$scriptTimeout = 1;
$began = microtime(true);
$res = R::apply(['id' => 15, 'payload' => $payload], $log);
R::$scriptTimeout = 20;
$t->check(
    'timeout: a script that runs past the limit is killed, the request fails, the file is restored',
    'failed' === $res['state'] && false !== strpos($res['message'], 'timed out')
    && $old === (string)file_get_contents($tree . '/.fognetwork') && (microtime(true) - $began) < 4.5
);
// A script that hangs on a child (systemctl, kea-dhcp4 -t): proc_terminate()
// ends bash only, so the child would run on into the rollback. The script is
// started under setsid and the whole group is killed.
$haveSetsid = is_executable('/usr/bin/setsid') || is_executable('/bin/setsid');
if ($haveSetsid && function_exists('posix_kill')) {
    $old = makeTree($tree, $base);
    file_put_contents($tree . '/codes', "orphan\n0\n");
    R::$scriptTimeout = 1;
    $res = R::apply(['id' => 23, 'payload' => $payload], $log);
    R::$scriptTimeout = 20;
    $bg = (int)trim((string)@file_get_contents($tree . '/bgpid'));
    usleep(200000);
    $t->check(
        'timeout: a child the script started is killed with it, so it cannot overlap the rollback (pid ' . $bg . ')',
        'failed' === $res['state'] && $bg > 1 && !pidIsRunning($bg)
        && $old === (string)file_get_contents($tree . '/.fognetwork')
    );
    if ($bg > 1) {
        @posix_kill($bg, 9);
    }
} else {
    echo "SKIP  timeout: child-process kill (no setsid in /usr/bin or /bin, or no posix_kill)\n";
}

// validation failure
$old = makeTree($tree, $base);
$bad = ['DHCP_range_start' => "192.0.2.50\ndhcp-script=/tmp/x"] + $payload;
$res = R::apply(['id' => 16, 'payload' => $bad], $log);
$t->check(
    'validation: a bad payload fails, naming the key and the code and never the value',
    'failed' === $res['state'] && false !== strpos($res['message'], 'DHCP_range_start (bad_chars)')
    && false === strpos($res['message'], 'dhcp-script')
);
$t->check(
    'validation: the file is untouched, no backup was made, the script did not run',
    $old === (string)file_get_contents($tree . '/.fognetwork') && !file_exists($tree . '/.fognetwork.bak')
    && 0 === $runs($tree)
);
$res = R::apply(['id' => 17, 'payload' => ['DHCP_router' => '#   Something else'] + $payload], $log);
$t->check(
    'validation: a "#" value that is not the placeholder in the file fails',
    'failed' === $res['state'] && false !== strpos($res['message'], 'DHCP_router (bad_chars)')
);
$res = R::apply(['id' => 18, 'payload' => ['DHCP_router' => $ph, 'EXTRA' => 'x'] + $payload], $log);
$t->check('validation: a key nobody defined fails', 'failed' === $res['state'] && false !== strpos($res['message'], 'EXTRA (unknown_key)'));
$res = R::apply(['id' => 19, 'payload' => []], $log);
$t->check('validation: an empty payload fails', 'failed' === $res['state'] && 0 === $runs($tree));

// guard failure
file_put_contents($stepFile, '');
$old = makeTree($tree, $base);
R::$expectedOwner = fileowner($work) + 1;
$res = R::apply(['id' => 20, 'payload' => $payload], $log);
R::$expectedOwner = fileowner($work);
$realTree = realpath($tree);
$t->check(
    'guard: files of another owner fail with the path, the reason and the next step',
    'failed' === $res['state']
    && 'The settings were not applied: ' . $realTree . ' is not owned by root. Run the FOG installer again to reset the file owners.' === $res['message']
);
$t->check('guard: the reason is logged as well', $stepLogged('refused: ' . $realTree . ' is not owned by root'));
$t->check(
    'guard: the file is untouched, no backup, no temporary file, the script did not run',
    $old === (string)file_get_contents($tree . '/.fognetwork') && !file_exists($tree . '/.fognetwork.bak')
    && !file_exists($tree . '/.fognetwork.tmp') && 0 === $runs($tree)
);
// Each case: a change to the tree, the path the guard must name (from the
// real tree), the reason it must give, and an undo for a change outside it.
$realWork = (string)realpath($work);
$cases = [
    'the script is group-writable' => [
        function ($d) {
            chmod($d . '/lib/common/apply-network.sh', 0775);
        },
        $realTree . '/lib/common/apply-network.sh', 'group-writable',
    ],
    'functions.sh is world-writable' => [
        function ($d) {
            chmod($d . '/lib/common/functions.sh', 0646);
        },
        $realTree . '/lib/common/functions.sh', 'world-writable',
    ],
    'lib/common is world-writable' => [
        function ($d) {
            chmod($d . '/lib/common', 0757);
        },
        $realTree . '/lib/common', 'world-writable',
    ],
    'the install directory is group-writable' => [
        function ($d) {
            chmod($d, 0775);
        },
        $realTree, 'group-writable',
    ],
    'a group-writable lib/common/config.sh' => [
        function ($d) {
            chmod($d . '/lib/common/config.sh', 0664);
        },
        $realTree . '/lib/common/config.sh', 'group-writable',
    ],
    'a world-writable lib/<distro>/config.sh' => [
        function ($d) {
            chmod($d . '/lib/ubuntu/config.sh', 0646);
        },
        $realTree . '/lib/ubuntu/config.sh', 'world-writable',
    ],
    'a symlink in place of lib/<distro>/config.sh' => [
        function ($d) {
            unlink($d . '/lib/ubuntu/config.sh');
            symlink($d . '/lib/common/config.sh', $d . '/lib/ubuntu/config.sh');
        },
        $realTree . '/lib/ubuntu/config.sh', 'a symlink',
    ],
    'a symlink to a directory inside lib (not followed)' => [
        function ($d) {
            symlink($d . '/lib/ubuntu', $d . '/lib/linked');
        },
        $realTree . '/lib/linked', 'a symlink',
    ],
    'a directory deep in lib is world-writable' => [
        function ($d) {
            mkdir($d . '/lib/ubuntu/deep/er', 0755, true);
            chmod($d . '/lib/ubuntu/deep', 0755);
            chmod($d . '/lib/ubuntu/deep/er', 0757);
        },
        $realTree . '/lib/ubuntu/deep/er', 'world-writable',
    ],
    '.fogsettings is group-writable' => [
        function ($d) {
            chmod($d . '/.fogsettings', 0660);
        },
        $realTree . '/.fogsettings', 'group-writable',
    ],
    '.fogsettings is missing' => [
        function ($d) {
            unlink($d . '/.fogsettings');
        },
        $realTree . '/.fogsettings', 'missing',
    ],
    '.fogsettings is a symlink' => [
        function ($d) {
            unlink($d . '/.fogsettings');
            symlink($d . '/.fognetwork', $d . '/.fogsettings');
        },
        $realTree . '/.fogsettings', 'a symlink',
    ],
    '.fognetwork is world-writable' => [
        function ($d) {
            chmod($d . '/.fognetwork', 0646);
        },
        $realTree . '/.fognetwork', 'world-writable',
    ],
    'fog.conf is group-writable' => [
        function ($d) {
            chmod(dirname($d) . '/etc-fog/fog.conf', 0664);
        },
        $realWork . '/etc-fog/fog.conf', 'group-writable',
    ],
    'the fog.conf directory is world-writable' => [
        function ($d) {
            chmod(dirname($d) . '/etc-fog', 0757);
        },
        $realWork . '/etc-fog', 'world-writable',
    ],
    'fog.conf is missing' => [
        function ($d) {
            unlink(dirname($d) . '/etc-fog/fog.conf');
        },
        $realWork . '/etc-fog/fog.conf', 'missing',
    ],
    'an ancestor of the install directory (the stop directory) is group-writable' => [
        function ($d) use ($work) {
            chmod($work, 0770);
        },
        $realWork, 'group-writable',
    ],
];
foreach ($cases as $what => $case) {
    $old = makeTree($tree, $base);
    $case[0]($tree);
    file_put_contents($stepFile, '');
    $res = R::apply(['id' => 21, 'payload' => $payload], $log);
    chmod($work, 0700);
    $t->check(
        "guard: $what is refused with its path and reason, and nothing runs",
        'failed' === $res['state']
        && 'The settings were not applied: ' . $case[1] . ' is ' . $case[2]
            . '. Run the FOG installer again to reset the file owners.' === $res['message']
        && $stepLogged('refused: ' . $case[1] . ' is ' . $case[2])
        && 0 === $runs($tree)
    );
    $t->check(
        "guard: $what: .fognetwork is untouched, with no backup and no temporary file",
        $old === (string)file_get_contents($tree . '/.fognetwork') && !file_exists($tree . '/.fognetwork.bak')
        && !file_exists($tree . '/.fognetwork.tmp')
    );
}
// An ancestor between the install directory and the stop directory. The tree
// is two levels down, so /mid is an ancestor that is neither.
$deep = $work . '/mid/deep/fog';
R::$fogProgramDir = $deep;
$old = makeTree($deep, $base);
chmod($work . '/mid', 0775);
$res = R::apply(['id' => 21, 'payload' => $payload], $log);
$t->check(
    'guard: an ancestor between the install directory and the stop is group-writable: refused by name',
    'failed' === $res['state'] && false !== strpos($res['message'], $realWork . '/mid is group-writable')
    && 0 === $runs($deep) && $old === (string)file_get_contents($deep . '/.fognetwork')
);
chmod($work . '/mid', 0700);
$old = makeTree($deep, $base);
$res = R::apply(['id' => 21, 'payload' => $payload], $log);
$t->check('guard: the same deep tree, with its ancestors in order, is applied', 'applied' === $res['state']);
R::$fogProgramDir = $tree;
// The same for the ancestors of the fog.conf directory.
$old = makeTree($tree, $base);
mkdir($work . '/cmid/etc-fog', 0700, true);
file_put_contents($work . '/cmid/etc-fog/fog.conf', "fogprogramdir='$tree'\n");
chmod($work . '/cmid/etc-fog/fog.conf', 0644);
chmod($work . '/cmid', 0775);
R::$fogConfDir = $work . '/cmid/etc-fog';
$res = R::apply(['id' => 21, 'payload' => $payload], $log);
R::$fogConfDir = $work . '/etc-fog';
chmod($work . '/cmid', 0700);
$t->check(
    'guard: an ancestor of the fog.conf directory is group-writable: refused by name, nothing runs',
    'failed' === $res['state'] && false !== strpos($res['message'], $realWork . '/cmid is group-writable')
    && 0 === $runs($tree) && $old === (string)file_get_contents($tree . '/.fognetwork')
);
// The owner check, on the real entries of a tree: an entry owned by another
// user is refused by name. (The test cannot chown, so the uid is changed on
// the entry that trustEntries() returned.)
makeTree($tree, $base);
foreach ([
    '.fogsettings' => $realTree . '/.fogsettings',
    '.fognetwork' => $realTree . '/.fognetwork',
    'lib/common/config.sh' => $realTree . '/lib/common/config.sh',
    'lib/ubuntu' => $realTree . '/lib/ubuntu',
    'fog.conf' => $realWork . '/etc-fog/fog.conf',
    'the fog.conf directory' => $realWork . '/etc-fog',
    'the stop directory, an ancestor' => $realWork,
] as $what => $path) {
    $entries = R::trustEntries($tree);
    $found = false;
    foreach ($entries as $i => $e) {
        if ($e['path'] === $path) {
            $entries[$i]['uid'] = (int)$e['uid'] + 1;
            $found = true;
        }
    }
    $t->check(
        "guard: $what is an entry, and one owned by another user is refused by name",
        $found && ['path' => $path, 'reason' => 'not owned by root'] === R::trustDecision($entries, (int)fileowner($work))
    );
}
$t->check(
    'guard: on the clean tree, every entry passes',
    null === R::trustDecision(R::trustEntries($tree), (int)fileowner($work))
);
makeTree($tree, $base);
unlink($tree . '/lib/common/functions.sh');
$res = R::apply(['id' => 22, 'payload' => $payload], $log);
$t->check('guard: a missing functions.sh fails', 'failed' === $res['state'] && 0 === $runs($tree));
// Read from the source, not by reflection: on PHP 7.4
// getDefaultProperties() gives a static property's CURRENT value, and this
// test has already set it to its own uid.
$t->check(
    'guard: with the default expected owner the owner is root (0)',
    1 === preg_match(
        '/^\s*public static \$expectedOwner = 0;$/m',
        (string)file_get_contents($root . '/packages/web/src/Service/NetworkServiceRunner.php')
    )
);

// A directory that cannot be read part way through the walk: the paths
// listed before it stay in the list, and the unreadable marker is added, so
// the refusal can name what it found. Root reads a mode-000 directory, so
// the check only means something for a normal user. id -u, as in
// filelist-cache-not-root-owned.test.php: it needs no extension.
if ('0' !== trim((string)shell_exec('id -u'))) {
    $wdir = $work . '/walk';
    mkdir($wdir . '/locked', 0700, true);
    chmod($wdir . '/locked', 0000);
    $walk = new \ReflectionMethod(R::class, '_walk');
    $walk->setAccessible(true);
    try {
        $listed = (array)$walk->invoke(null, $wdir);
    } finally {
        // Readable again, so the cleanup can remove it.
        chmod($wdir . '/locked', 0700);
    }
    $t->check(
        'walk: an unreadable directory keeps the paths listed before it, and adds the marker',
        in_array($wdir . '/locked', $listed, true)
        && in_array($wdir . '/(unreadable)', $listed, true)
    );
} else {
    echo "skip  walk: an unreadable directory (running as root)\n";
}

// ---- D: the call is an argv array, and the daemon calls the step -----------
$src = (string)file_get_contents($root . '/packages/web/src/Service/NetworkServiceRunner.php');
$code = preg_replace('#/\*.*?\*/#s', '', $src);
$t->check(
    'argv: proc_open is called once, with an argv ARRAY variable, not a string',
    1 === substr_count($code, 'proc_open(')
    && 1 === preg_match('/proc_open\(\s*\$argv,/', $code)
);
$t->check(
    'argv: the array is [\'/bin/bash\', $script], or [setsid, \'/bin/bash\', $script] with setsid from a fixed list, and nothing else',
    1 === preg_match('/\$argv = \[\'\/bin\/bash\', \$script\];/', $code)
    && 1 === preg_match('/\$argv = \[\$setsid, \'\/bin\/bash\', \$script\];/', $code)
    && 2 === preg_match_all('/\$argv = \[/', $code)
    && false !== strpos($code, "const SETSID_PATHS = ['/usr/bin/setsid', '/bin/setsid'];")
    && false === strpos($code, 'getenv(') && false === strpos($code, "'which")
);
$t->check(
    'argv: a timeout kills the group when setsid was used, then the process',
    1 === preg_match('/if \(\$leader && function_exists\(\'posix_kill\'\)\) \{\s*(\/\/[^\n]*\n\s*)*@posix_kill\(-\(int\)\$st\[\'pid\'\], 9\);\s*\}\s*proc_terminate\(\$proc, 9\);/', $code)
);
$t->check(
    'argv: the environment is passed as PATH and LANG only',
    false !== strpos($code, "['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C']")
);
$t->check(
    'the daemon applies a pending request each pass, after the master check',
    1 === preg_match('/checkIfNodeMaster\(\);.*?\$this->_applyPending\(\);/s', $code)
);
$t->check(
    'and claims it with the manager before it applies it, and finishes it after',
    1 === preg_match('/->pending\(\).*->claim\(\$id\).*self::apply\(.*->finish\(\$id/s', $code)
);
foreach (['exec(', 'shell_exec', 'passthru', 'popen(', 'system(', '`'] as $bad) {
    $t->check("the class still does not use $bad", false === strpos($code, $bad));
}

// ---- apply-network.sh: the shape ---------------------------------------------
$sh = (string)file_get_contents($root . '/lib/common/apply-network.sh');
$shCode = preg_replace('/^\s*#.*$/m', '', $sh);
$t->check('the script drops its arguments before it sources anything', 1 === preg_match('/^set --$/m', $shCode)
    && strpos($shCode, 'set --') < strpos($shCode, 'functions.sh'));
$t->check('and sets exitFail=1 before it calls the generators', strpos($shCode, 'exitFail=1') < strpos($shCode, 'configureDHCP '));
$t->check('and calls configureDHCP and configureDHCP6', 1 === preg_match('/^configureDHCP \|\|/m', $shCode) && 1 === preg_match('/^configureDHCP6 \|\|/m', $shCode));
$t->check(
    'and reads no argument of its own: the one $@ is the errorStat wrapper passing its own through',
    1 === substr_count($shCode, '$@') && 1 === preg_match('/_installerErrorStat "\$@"/', $shCode)
    && 0 === preg_match('/\$[1-9]|\$\{[1-9]/', $shCode)
);

$t->finish();
