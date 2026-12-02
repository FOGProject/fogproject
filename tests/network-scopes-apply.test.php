<?php
/**
 * FOGNetworkServices writes /opt/fog/.fogscopes from the DHCP scopes.
 *
 * #2313. The root daemon checks each enabled row again, renders the file, and
 * runs the installer's own DHCP code through lib/common/apply-network.sh only
 * when the text changed. Run in a temporary tree with a FAKE installer
 * script, as tests/network-reservations-apply.test.php does:
 *
 *   A  first write, unchanged text, a changed text, a pass with no rows
 *   B  a row that fails the second check, and an overlapping second row
 *   C  a failed run: the old file back, a second run, and a failed row waits
 *   D  proxy mode and DHCP not managed
 *   E  the trust guard: it names .fogscopes when the file exists
 *
 * Usage: php tests/network-scopes-apply.test.php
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

use FOG\Net\NetworkScopes;
use FOG\Service\NetworkServiceRunner as R;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();

$work = sys_get_temp_dir() . '/fog-netscopes-' . getmypid();
mkdir($work, 0700, true);
// A strict umask, so a file mode the code does not set itself shows up as 0600.
umask(0077);
register_shutdown_function(function () use ($work) {
    exec('rm -rf ' . escapeshellarg($work));
});

/**
 * Makes a fresh install tree with a fake installer script.
 *
 * @param string $dir the tree
 * @param array  $cfg the lines of .fognetwork
 *
 * @return void
 */
function makeTree($dir, array $cfg)
{
    exec('rm -rf ' . escapeshellarg($dir));
    // rm runs outside PHP, so PHP's stat cache still reports the old files.
    // PHP 7.4 then sees is_file() true for a deleted `runs` file.
    clearstatcache();
    mkdir($dir . '/lib/common', 0755, true);
    mkdir($dir . '/lib/ubuntu', 0755, true);
    foreach ([$dir, $dir . '/lib', $dir . '/lib/common', $dir . '/lib/ubuntu'] as $d) {
        chmod($d, 0755);
    }
    $text = "## test\n";
    foreach ($cfg as $k => $v) {
        $text .= "$k='$v'\n";
    }
    file_put_contents($dir . '/.fognetwork', $text);
    chmod($dir . '/.fognetwork', 0644);
    foreach (['/lib/common/functions.sh', '/lib/common/config.sh', '/lib/ubuntu/config.sh'] as $f) {
        file_put_contents($dir . $f, "# installer\n");
        chmod($dir . $f, 0644);
    }
    file_put_contents($dir . '/.fogsettings', "# settings\n");
    chmod($dir . '/.fogsettings', 0600);
    $conf = dirname($dir) . '/etc-fog';
    exec('rm -rf ' . escapeshellarg($conf));
    mkdir($conf, 0755, true);
    chmod($conf, 0755);
    file_put_contents($conf . '/fog.conf', "fogprogramdir='$dir'\n");
    chmod($conf . '/fog.conf', 0644);
    // The fake logs each run, keeps the scopes file it was started against
    // (or "none"), then exits with the code the test set for that run.
    $fake = "#!/bin/bash\n"
        . "d='$dir'\n"
        . "n=\$(wc -l < \"\$d/runs\" 2>/dev/null || echo 0)\n"
        . "echo run >> \"\$d/runs\"\n"
        . "date +%s > \"\$d/second.\$n\"\n"
        . "if [[ -f \"\$d/.fogscopes\" ]]; then cp \"\$d/.fogscopes\" \"\$d/seen.\$n\"; else echo none > \"\$d/seen.\$n\"; fi\n"
        . "mapfile -t codes < \"\$d/codes\"\n"
        . "code=\${codes[\$n]:-0}\n"
        . "[[ \$code != 0 ]] && echo \"Failed! dhcp did not start (run \$n)\"\n"
        . "exit \$code\n";
    file_put_contents($dir . '/lib/common/apply-network.sh', $fake);
    chmod($dir . '/lib/common/apply-network.sh', 0755);
    file_put_contents($dir . '/codes', "0\n0\n");
}
$runs = function ($dir) {
    return is_file($dir . '/runs') ? count(file($dir . '/runs')) : 0;
};
$read = function ($path) {
    return is_file($path) ? (string)file_get_contents($path) : null;
};

$tree = $work . '/fog';
$base = [
    'NET_interface' => 'eth0', 'NET_fog_server_ip' => '192.0.2.10', 'NET_subnet_mask' => '255.255.255.0',
    'DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_service_name' => 'fog-dnsmasq.service',
    'DHCP_router' => '192.0.2.1', 'DHCP_range_start' => '192.0.2.100', 'DHCP_range_end' => '192.0.2.200',
    'DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP_proxy' => '',
];
R::$fogProgramDir = $tree;
R::$fogConfDir = $work . '/etc-fog';
R::$trustStopAt = $work;
R::$expectedOwner = fileowner($work);
R::$scriptTimeout = 20;
$stepFile = $work . '/steps';
file_put_contents($stepFile, '');
$log = function ($line) use ($stepFile) {
    file_put_contents($stepFile, $line . "\n", FILE_APPEND);
};
$stepLogged = function ($line) use ($stepFile) {
    return in_array($line, explode("\n", (string)file_get_contents($stepFile)), true);
};

/**
 * A relay scope row, as NetworkScopeManager::enabled() returns it.
 *
 * @param int    $id   the id
 * @param string $name the name
 * @param int    $net  the second octet of 10.<n>.0.0/24
 * @param array  $over fields to replace
 *
 * @return array
 */
function scopeRow($id, $name, $net, array $over = [])
{
    return $over + [
        'id' => $id, 'name' => $name, 'description' => '', 'vlan' => null,
        'kind' => 'relay', 'interface' => '', 'network' => '10.' . $net . '.0.0',
        'prefix' => 24, 'rangeStart' => '10.' . $net . '.0.100',
        'rangeEnd' => '10.' . $net . '.0.200', 'router' => '10.' . $net . '.0.1',
        'dns' => '', 'leaseTime' => null, 'enabled' => 1,
        'state' => 'pending', 'message' => '', 'updatedAt' => null,
    ];
}
$r1 = scopeRow(1, 'Branch A', 20);
$r2 = scopeRow(2, 'Branch B', 30, ['dns' => '10.30.0.2,10.30.0.3', 'leaseTime' => 3600]);
$r3 = scopeRow(3, 'Branch C', 40);
$head = "# FOG DHCP scopes. Written by FOGNetworkServices. Do not edit.\n";
$line1 = "v4 1 10.20.0.0 24 10.20.0.100 10.20.0.200 10.20.0.1 - - -\n";
$line2 = "v4 2 10.30.0.0 24 10.30.0.100 10.30.0.200 10.30.0.1 10.30.0.2,10.30.0.3 3600 -\n";
$line3 = "v4 3 10.40.0.0 24 10.40.0.100 10.40.0.200 10.40.0.1 - - -\n";
$text12 = $head . $line1 . $line2;
$text123 = $text12 . $line3;
$mkApplied = function (array $r) {
    $r['state'] = 'applied';
    return $r;
};
$state = function (array $res, $id) {
    return $res[$id]['state'] ?? '(none)';
};

// ---- A: the first write: no file before, so no .bak -------------------------------
makeTree($tree, $base);
$res = R::reconcileScopes([$r1, $r2], $log);
$file = $tree . '/.fogscopes';
$t->check('first write: the file holds the rendered text', $text12 === $read($file));
$t->check(
    'first write: mode 0644 under a umask of 0077, no .tmp, and no .bak (there was no file)',
    0644 === (fileperms($file) & 0777) && !file_exists($file . '.tmp') && !file_exists($file . '.bak')
);
$t->check('first write: the script ran once, on the NEW file', 1 === $runs($tree) && $text12 === $read($tree . '/seen.0'));
$t->check(
    'first write: both rows are applied with an empty message',
    ['state' => 'applied', 'message' => ''] === ($res[1] ?? null) && ['state' => 'applied', 'message' => ''] === ($res[2] ?? null)
);
$t->check('first write: a missing .fogscopes was not refused by the trust guard', !$stepLogged('refused: ' . realpath($tree) . '/.fogscopes is missing'));
$t->check('first write: each step is logged', $stepLogged('scopes file written') && $stepLogged('running the installer script'));

// ---- A: unchanged text -------------------------------------------------------------
$res = R::reconcileScopes([$mkApplied($r1), $mkApplied($r2)], $log);
$t->check('unchanged: the script did not run again, and there is nothing to record', 1 === $runs($tree) && [] === $res);
$res = R::reconcileScopes([$r1, $mkApplied($r2)], $log);
$t->check(
    'unchanged: a row that is still pending becomes applied, and the script does not run',
    1 === $runs($tree) && 'applied' === $state($res, 1) && !isset($res[2])
);
$old = $read($file);
$res = R::reconcileScopes([['state' => 'failed', 'message' => R::REFUSED_SCOPE . ', and it is not written: x'] + $r1, $r2], $log);
$t->check('unchanged: a row that was refused before and is valid now is applied again', 'applied' === $state($res, 1) && 1 === $runs($tree) && $old === $read($file));

// ---- A: a changed text ---------------------------------------------------------------
$res = R::reconcileScopes([$mkApplied($r1), $mkApplied($r2), $r3], $log);
$t->check('changed: the file holds the new text', $text123 === $read($file));
$t->check('changed: .fogscopes.bak holds the old file, mode 0644, and no .tmp is left', $text12 === $read($file . '.bak') && 0644 === (fileperms($file . '.bak') & 0777) && !file_exists($file . '.tmp'));
$t->check('changed: the script ran once more, on the new file', 2 === $runs($tree) && $text123 === $read($tree . '/seen.1'));
$t->check('changed: only the new row is recorded, as applied', ['applied'] === array_column($res, 'state') && [3] === array_keys($res));

// A disabled or deleted row is simply not in the list.
$res = R::reconcileScopes([$mkApplied($r1), $mkApplied($r3)], $log);
$t->check(
    'a row that is no longer in the list is no longer in the file, and the script ran',
    $head . $line1 . $line3 === $read($file) && 3 === $runs($tree) && [] === $res
);
$res = R::reconcileScopes([], $log);
$t->check('no rows at all leave the header alone in the file', $head === $read($file) && 4 === $runs($tree) && [] === $res);
R::reconcileScopes([], $log);
$t->check('and a second pass with no rows runs nothing', 4 === $runs($tree));
makeTree($tree, $base);
$res = R::reconcileScopes([], $log);
$t->check('no rows and no file: nothing is written and the script does not run', !file_exists($file) && 0 === $runs($tree) && [] === $res);

// ---- B: a row that fails the second check ------------------------------------------------
makeTree($tree, $base);
$bad = scopeRow(4, 'Outside', 50, ['rangeEnd' => '10.60.0.200']);
$res = R::reconcileScopes([$r1, $bad], $log);
$t->check(
    'second check: a row with a range outside its subnet is failed with the field and the code, and is not in the file',
    'failed' === $state($res, 4) && false !== strpos($res[4]['message'], 'rangeEnd (outside_subnet)')
    && 0 === strpos($res[4]['message'], R::REFUSED_SCOPE) && false === strpos((string)$read($file), '10.50.0.0')
);
$t->check('second check: the good row is still written and applied', 'applied' === $state($res, 1) && 1 === $runs($tree) && $head . $line1 === $read($file));
$res = R::reconcileScopes([$r1, scopeRow(5, 'Primary clash', 0, ['network' => '192.0.2.0', 'rangeStart' => '192.0.2.20', 'rangeEnd' => '192.0.2.30', 'router' => ''])], $log);
$t->check('second check: a scope that overlaps the primary subnet is refused', false !== strpos($res[5]['message'] ?? '', 'overlapsprimary'));

// Two rows that overlap: the later one is refused, the earlier one is written.
makeTree($tree, $base);
$clash = scopeRow(2, 'Branch A again', 20, ['prefix' => 25, 'rangeStart' => '10.20.0.10', 'rangeEnd' => '10.20.0.20', 'router' => '']);
$res = R::reconcileScopes([$r1, $clash], $log);
$t->check(
    'overlap: the later row is refused as overlaps, the earlier one is written and applied, the file holds only the earlier',
    'failed' === $state($res, 2) && false !== strpos($res[2]['message'], 'overlaps')
    && 'applied' === $state($res, 1) && $head . $line1 === $read($file)
);
$res = R::reconcileScopes([$mkApplied($r1), $clash], $log);
$t->check('overlap: a later pass refuses it again and writes nothing new', 'failed' === $state($res, 2) && 1 === $runs($tree));
$res = R::reconcileScopes([$clash, $r1], $log);
$t->check('overlap: the order decides which row is refused', 'failed' === $state($res, 1) && 'failed' !== $state($res, 2));
$dupName = scopeRow(2, 'branch a', 30);
makeTree($tree, $base);
$res = R::reconcileScopes([$r1, $dupName], $log);
$t->check('second check: a name that repeats an earlier scope is refused as duplicate', false !== strpos($res[2]['message'] ?? '', 'name (duplicate)'));

// ---- C: a failed run, with a file before -------------------------------------------------
makeTree($tree, $base);
R::reconcileScopes([$r1, $r2], $log);
file_put_contents($tree . '/runs', '');
file_put_contents($tree . '/codes', "1\n0\n");
$res = R::reconcileScopes([$mkApplied($r1), $mkApplied($r2), $r3], $log);
$t->check('failure: the old file is back', $text12 === $read($file) && !file_exists($file . '.bak'));
$t->check(
    'failure: the script ran twice, the second time on the old file',
    2 === $runs($tree) && $text123 === $read($tree . '/seen.0') && $text12 === $read($tree . '/seen.1')
);
$sec0 = (int)trim((string)$read($tree . '/second.0'));
$sec1 = (int)trim((string)$read($tree . '/second.1'));
$t->check('failure: the rollback run starts in a later second (' . $sec0 . ' then ' . $sec1 . ')', $sec0 > 0 && $sec1 > $sec0);
$t->check(
    'failure: the new row is failed with the output, the exit status and the rollback; the applied rows are not touched',
    [3] === array_keys($res) && 'failed' === $res[3]['state']
    && false !== strpos($res[3]['message'], 'Failed! dhcp did not start (run 0)')
    && false !== strpos($res[3]['message'], 'exit 1') && false !== strpos($res[3]['message'], 'rollback succeeded')
    && false !== strpos($res[3]['message'], 'scopes were put back') && strlen($res[3]['message']) <= 1024
);
// A row that failed in the script waits: the next pass does not write it again.
$before = $runs($tree);
$res = R::reconcileScopes([$mkApplied($r1), $mkApplied($r2), ['state' => 'failed', 'message' => 'The installer script failed (exit 1).'] + $r3], $log);
$t->check('a row that failed in the script waits for an edit: no write, no run, no state change', $before === $runs($tree) && [] === $res && $text12 === $read($file));
$file12 = $read($file);
// A rollback that fails is said so.
file_put_contents($tree . '/runs', '');
file_put_contents($tree . '/codes', "1\n1\n");
$res = R::reconcileScopes([$mkApplied($r1), $mkApplied($r2), $r3], $log);
$t->check('failure: a rollback that fails is said so, and the file is still the old one', false !== strpos($res[3]['message'] ?? '', 'rollback failed') && $file12 === $read($file));

// ---- C: a failed run, with no file before ------------------------------------------------
makeTree($tree, $base);
file_put_contents($tree . '/codes', "1\n0\n");
$res = R::reconcileScopes([$r1, $r2], $log);
$t->check('failure with no file before: the new file is deleted, and there is no .bak', !file_exists($file) && !file_exists($file . '.bak'));
$t->check('failure with no file before: the script ran again, with no scopes file', 2 === $runs($tree) && 'none' === trim((string)$read($tree . '/seen.1')));
$t->check('failure with no file before: both rows are failed', 'failed' === $state($res, 1) && 'failed' === $state($res, 2));

// ---- D: the settings of the server ---------------------------------------------------------
makeTree($tree, ['DHCP_enabled' => ''] + $base);
$res = R::reconcileScopes([$r1], $log);
$t->check(
    'DHCP not managed: every enabled row is failed with the reason, nothing is written, the script does not run',
    'failed' === $state($res, 1) && false !== strpos($res[1]['message'], 'DHCP_enabled (dhcp_not_managed)')
    && 0 === strpos($res[1]['message'], R::REFUSED_SCOPE) && !file_exists($file) && 0 === $runs($tree)
);
file_put_contents($file, $text12);
chmod($file, 0644);
R::reconcileScopes([$r1], $log);
$t->check('DHCP not managed: a file with lines is left alone and the script does not run', $text12 === $read($file) && 0 === $runs($tree));
makeTree($tree, ['DHCP_proxy' => 'yes'] + $base);
$res = R::reconcileScopes([$r1, $r2], $log);
$t->check(
    'proxy mode: every enabled row is failed with the reason, and with no file nothing is written or run',
    'failed' === $state($res, 1) && 'failed' === $state($res, 2)
    && false !== strpos($res[1]['message'], 'DHCP_proxy (proxy_mode)') && !file_exists($file) && 0 === $runs($tree)
);
file_put_contents($file, $text12);
chmod($file, 0644);
$res = R::reconcileScopes([$r1, $r2], $log);
$t->check(
    'proxy mode: a file that holds lines is replaced by the empty file, through the script, with a .bak',
    $head === $read($file) && 1 === $runs($tree) && $head === $read($tree . '/seen.0') && $text12 === $read($file . '.bak')
    && 'failed' === $state($res, 1) && 'failed' === $state($res, 2)
);
R::reconcileScopes([$r1, $r2], $log);
$t->check('proxy mode: the next pass finds no lines and does not run the script again', 1 === $runs($tree) && $head === $read($file));
makeTree($tree, ['DHCP_proxy' => 'yes'] + $base);
file_put_contents($file, "# only a comment\n\n");
chmod($file, 0644);
R::reconcileScopes([$r1], $log);
$t->check('proxy mode: a file with only comments and blank lines is left alone', 0 === $runs($tree));

// ---- E: the trust guard ----------------------------------------------------------------------
$real = (string)realpath($tree);
makeTree($tree, $base);
file_put_contents($file, $head);
chmod($file, 0644);
$t->check(
    'trust: an existing .fogscopes is one of the entries that are checked',
    in_array($real . '/.fogscopes', array_column(R::trustEntries($tree), 'path'), true)
);
unlink($file);
$t->check(
    'trust: a missing .fogscopes is not an entry, since the first write creates it',
    !in_array($real . '/.fogscopes', array_column(R::trustEntries($tree), 'path'), true)
);
file_put_contents($file, $head);
chmod($file, 0664);
file_put_contents($stepFile, '');
$res = R::reconcileScopes([$r1], $log);
$t->check(
    'trust: a group-writable .fogscopes refuses the write, naming it, and the rows stay pending with the message',
    'pending' === $state($res, 1)
    && 'The scopes were not applied: ' . $real . '/.fogscopes is group-writable. Run the FOG installer again to reset the file owners.' === $res[1]['message']
    && $stepLogged('refused: ' . $real . '/.fogscopes is group-writable')
);
$t->check('trust: the file is untouched, no .bak, no .tmp, and the script did not run', $head === $read($file) && !file_exists($file . '.bak') && !file_exists($file . '.tmp') && 0 === $runs($tree));
chmod($file, 0644);
$res = R::reconcileScopes([['message' => 'The scopes were not applied: x'] + $r1], $log);
$t->check('trust: with the file fixed the same rows are written', 'applied' === $state($res, 1) && 1 === $runs($tree));

// ---- the VLAN rows reach the second check (#2313) --------------------------------------------
// A direct scope on an unconfirmed FOG VLAN is refused by NetworkScopes::validate(), which
// tests/network-scopes-validator.test.php runs. The daemon has to hand it the rows.
$runnerSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/NetworkServiceRunner.php');
$t->check(
    'the daemon hands the VLAN rows to the second check of a scope',
    false !== strpos($runnerSrc, 'NetworkScopes::validate($row, $config, $valid, $interfaces, $vlans)')
    && false !== strpos($runnerSrc, 'self::reconcileScopes($rows, $log, (new NetworkVlanManager())->listing())')
);
$res = R::reconcileScopes([$r1], $log, [['id' => 9, 'parent' => 'eth0', 'vid' => 30, 'address' => '172.30.0.2/24', 'state' => 'awaiting', 'action' => 'add']]);
$t->check('and a relay scope is not judged by them', 'applied' === $state($res, 1));

// ---- F: an IPv6 scope in the file (#2313) ----------------------------------------------------
$base6 = ['DHCP_engine' => 'kea', 'DHCP6_range_start' => 'fd00:f06:0:1::100', 'DHCP6_range_end' => 'fd00:f06:0:1::200'] + $base;
$s6 = [
    'id' => 7, 'name' => 'Branch 6', 'description' => '', 'vlan' => null, 'family' => 'v6',
    'kind' => 'relay', 'interface' => '', 'network' => '2001:db8:50::', 'prefix' => 64,
    'rangeStart' => '2001:db8:50::100', 'rangeEnd' => '2001:db8:50::200', 'router' => '',
    'dns' => '2001:db8:ffff::53', 'leaseTime' => 3600, 'enabled' => 1,
    'state' => 'pending', 'message' => '', 'updatedAt' => null,
];
$line6 = "v6 7 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8:ffff::53 3600 -\n";
makeTree($tree, $base6);
$res = R::reconcileScopes([$s6, $r1], $log);
$t->check('an IPv6 scope: the file holds the v4 line, then the v6 line', $head . $line1 . $line6 === $read($file));
$t->check('an IPv6 scope: both rows are applied, and the script ran once', 'applied' === $state($res, 1) && 'applied' === $state($res, 7) && 1 === $runs($tree));
$bad6 = ['prefix' => 48] + $s6;
$res = R::reconcileScopes([$bad6, $mkApplied($r1)], $log);
$t->check(
    'an IPv6 scope that fails the second check is failed, and out of the file',
    'failed' === $state($res, 7) && 0 === strpos($res[7]['message'], R::REFUSED_SCOPE) && false !== strpos($res[7]['message'], 'prefix (prefix64)')
    && $head . $line1 === $read($file)
);
makeTree($tree, ['DHCP_engine' => 'isc'] + $base6);
$res = R::reconcileScopes([$s6, $r1], $log);
$t->check(
    'ISC DHCP: the IPv6 scope is failed with v6_engine and the IPv4 scope is written',
    'failed' === $state($res, 7) && false !== strpos($res[7]['message'], 'family (v6_engine)')
    && 'applied' === $state($res, 1) && $head . $line1 === $read($file)
);
makeTree($tree, $base);
$res = R::reconcileScopes([$s6, $r1], $log);
$t->check(
    'no DHCPv6 range: the IPv6 scope is failed with v6_no_pool',
    'failed' === $state($res, 7) && false !== strpos($res[7]['message'], 'family (v6_no_pool)') && $head . $line1 === $read($file)
);

// ---- the class's own text ---------------------------------------------------------------------
$t->check('the file text the daemon writes is the validator\'s render()', $text12 === NetworkScopes::render([$r1, $r2]));

$t->finish();
