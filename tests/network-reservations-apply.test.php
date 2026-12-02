<?php
/**
 * FOGNetworkServices writes /opt/fog/.fogreservations from the reservations.
 *
 * #2267 phase 4b. The root daemon checks each enabled row again, renders the
 * file, and runs the installer's own DHCP code through
 * lib/common/apply-network.sh only when the text changed. Run in a temporary
 * tree with a FAKE installer script, as tests/network-settings-apply.test.php
 * does for a settings request:
 *
 *   A  unchanged text: no script run, rows applied
 *   B  changed text: .bak, an atomic 0644 write, one run on the new file
 *   C  a failed run: the old file back (or no file), a second run on it, and
 *      the new rows failed with the script's output
 *   D  a row that fails the second check, and a failed row that waits
 *   E  disabled and deleted rows drop out of the file
 *   F  the trust guard: it names .fogreservations, and a missing file passes
 *
 * Usage: php tests/network-reservations-apply.test.php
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

use FOG\Net\NetworkReservations;
use FOG\Service\NetworkServiceRunner as R;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();

$work = sys_get_temp_dir() . '/fog-netres-' . getmypid();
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
    // The fake logs each run, keeps the reservations file it was started
    // against (or "none"), then exits with the code the test set for that run.
    $fake = "#!/bin/bash\n"
        . "d='$dir'\n"
        . "n=\$(wc -l < \"\$d/runs\" 2>/dev/null || echo 0)\n"
        . "echo run >> \"\$d/runs\"\n"
        . "date +%s > \"\$d/second.\$n\"\n"
        . "if [[ -f \"\$d/.fogreservations\" ]]; then cp \"\$d/.fogreservations\" \"\$d/seen.\$n\"; else echo none > \"\$d/seen.\$n\"; fi\n"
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

$r1 = ['id' => 1, 'family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50', 'hostname' => 'pc-1', 'state' => 'pending', 'message' => ''];
$r2 = ['id' => 2, 'family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:02', 'address' => '192.0.2.51', 'hostname' => '', 'state' => 'pending', 'message' => ''];
$r3 = ['id' => 3, 'family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:03', 'address' => '192.0.2.52', 'hostname' => 'pc-3', 'state' => 'pending', 'message' => ''];
$head = "# FOG DHCP reservations. Written by FOGNetworkServices. Do not edit.\n";
$text12 = $head . "v4 aa:bb:cc:dd:ee:01 192.0.2.50 pc-1\nv4 aa:bb:cc:dd:ee:02 192.0.2.51 -\n";
$text123 = $text12 . "v4 aa:bb:cc:dd:ee:03 192.0.2.52 pc-3\n";
$applied = function (array $r) {
    return ['state' => 'applied', 'message' => ''] + $r;
};
$mkApplied = function (array $r) {
    $r['state'] = 'applied';
    return $r;
};
$state = function (array $res, $id) {
    return $res[$id]['state'] ?? '(none)';
};

// ---- B: the first write: no file before, so no .bak ------------------------------
makeTree($tree, $base);
$res = R::reconcileReservations([$r1, $r2], $log);
$file = $tree . '/.fogreservations';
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
$t->check('first write: a missing .fogreservations was not refused by the trust guard', !$stepLogged('refused: ' . realpath($tree) . '/.fogreservations is missing'));
$t->check('first write: each step is logged', $stepLogged('reservations file written') && $stepLogged('running the installer script'));

// ---- A: unchanged text ------------------------------------------------------------
$res = R::reconcileReservations([$mkApplied($r1), $mkApplied($r2)], $log);
$t->check('unchanged: the script did not run again, and there is nothing to record', 1 === $runs($tree) && [] === $res);
$res = R::reconcileReservations([$r1, $mkApplied($r2)], $log);
$t->check(
    'unchanged: a row that is still pending becomes applied, and the script does not run',
    1 === $runs($tree) && 'applied' === $state($res, 1) && !isset($res[2])
);
$old = $read($file);
$res = R::reconcileReservations([['state' => 'failed', 'message' => 'The reservation was refused when it was checked again, and it is not written: x'] + $r1, $r2], $log);
$t->check('unchanged: a row that was refused before and is valid now is applied again', 'applied' === $state($res, 1) && 1 === $runs($tree) && $old === $read($file));

// ---- B: a changed text --------------------------------------------------------------
$res = R::reconcileReservations([$mkApplied($r1), $mkApplied($r2), $r3], $log);
$t->check('changed: the file holds the new text', $text123 === $read($file));
$t->check('changed: .fogreservations.bak holds the old file, mode 0644, and no .tmp is left', $text12 === $read($file . '.bak') && 0644 === (fileperms($file . '.bak') & 0777) && !file_exists($file . '.tmp'));
$t->check('changed: the script ran once more, on the new file', 2 === $runs($tree) && $text123 === $read($tree . '/seen.1'));
$t->check('changed: only the new row is recorded, as applied', ['applied'] === array_column($res, 'state') && [3] === array_keys($res));

// ---- E: disabled and deleted rows drop out -------------------------------------
$res = R::reconcileReservations([$mkApplied($r1), $mkApplied($r3)], $log);
$t->check(
    'a row that is no longer in the list (disabled or deleted) is no longer in the file, and the script ran',
    $head . "v4 aa:bb:cc:dd:ee:01 192.0.2.50 pc-1\nv4 aa:bb:cc:dd:ee:03 192.0.2.52 pc-3\n" === $read($file) && 3 === $runs($tree) && [] === $res
);
$res = R::reconcileReservations([], $log);
$t->check('no rows at all leave the header alone in the file', $head === $read($file) && 4 === $runs($tree) && [] === $res);
$res = R::reconcileReservations([], $log);
$t->check('and a second pass with no rows runs nothing', 4 === $runs($tree));

// ---- C: a failed run, with a file before ----------------------------------------------
makeTree($tree, $base);
R::reconcileReservations([$r1, $r2], $log);
file_put_contents($tree . '/runs', '');
file_put_contents($tree . '/codes', "1\n0\n");
$res = R::reconcileReservations([$mkApplied($r1), $mkApplied($r2), $r3], $log);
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
    && false !== strpos($res[3]['message'], 'reservations were put back') && strlen($res[3]['message']) <= 1024
);
// A row that failed in the script waits: the next pass does not write it again.
$before = $runs($tree);
$res = R::reconcileReservations([$mkApplied($r1), $mkApplied($r2), ['state' => 'failed', 'message' => 'The installer script failed (exit 1).'] + $r3], $log);
$t->check('a row that failed in the script waits for an edit: no write, no run, no state change', $before === $runs($tree) && [] === $res && $text12 === $read($file));
$file12 = $read($file);
// A rollback that fails is said so.
file_put_contents($tree . '/runs', '');
file_put_contents($tree . '/codes', "1\n1\n");
$res = R::reconcileReservations([$mkApplied($r1), $mkApplied($r2), $r3], $log);
$t->check('failure: a rollback that fails is said so, and the file is still the old one', false !== strpos($res[3]['message'] ?? '', 'rollback failed') && $file12 === $read($file));

// ---- C: a failed run, with no file before ----------------------------------------------
makeTree($tree, $base);
file_put_contents($tree . '/codes', "1\n0\n");
$res = R::reconcileReservations([$r1, $r2], $log);
$t->check('failure with no file before: the new file is deleted, and there is no .bak', !file_exists($file) && !file_exists($file . '.bak'));
$t->check('failure with no file before: the script ran again, with no reservations file', 2 === $runs($tree) && 'none' === trim((string)$read($tree . '/seen.1')));
$t->check('failure with no file before: both rows are failed', 'failed' === $state($res, 1) && 'failed' === $state($res, 2));

// ---- D: a row that fails the second check ------------------------------------------------
makeTree($tree, $base);
$out = ['id' => 4, 'family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:04', 'address' => '198.51.100.9', 'hostname' => '', 'state' => 'pending', 'message' => ''];
$res = R::reconcileReservations([$r1, $out], $log);
$t->check(
    'second check: a row outside the subnet is failed with the field and the code, and is not in the file',
    'failed' === $state($res, 4) && false !== strpos($res[4]['message'], 'address (outside_subnet)')
    && 0 === strpos($res[4]['message'], R::REFUSED) && false === strpos((string)$read($file), '198.51.100.9')
);
$t->check('second check: the good row is still written and applied', 'applied' === $state($res, 1) && 1 === $runs($tree));
$dup = ['id' => 5, 'client' => 'aa:bb:cc:dd:ee:01'] + $r2;
$res = R::reconcileReservations([$r1, $dup], $log);
$t->check('second check: a row that repeats an earlier client is refused as dup_client', false !== strpos($res[5]['message'] ?? '', 'client (dup_client)'));
$res = R::reconcileReservations([$r1, ['id' => 6, 'hostname' => 'a b'] + $r2], $log);
$t->check('second check: an invalid hostname is refused', false !== strpos($res[6]['message'] ?? '', 'hostname (invalid)'));

// ---- the settings of the server -------------------------------------------------------------
makeTree($tree, ['DHCP_enabled' => ''] + $base);
$res = R::reconcileReservations([$r1], $log);
$t->check(
    'DHCP not managed: every enabled row is failed with the reason, nothing is written, the script does not run',
    'failed' === $state($res, 1) && false !== strpos($res[1]['message'], 'DHCP_enabled (dhcp_not_managed)')
    && 0 === strpos($res[1]['message'], R::REFUSED) && !file_exists($file) && 0 === $runs($tree)
);
// Not managed, and a file that still holds lines: the script still does not run.
file_put_contents($file, $text12);
chmod($file, 0644);
R::reconcileReservations([$r1], $log);
$t->check('DHCP not managed: a file with lines is left alone and the script does not run', $text12 === $read($file) && 0 === $runs($tree));
makeTree($tree, ['DHCP_proxy' => 'yes'] + $base);
$res = R::reconcileReservations([$r1, $r2], $log);
$t->check(
    'proxy mode: every enabled row is failed with the reason, and with no file nothing is written or run',
    'failed' === $state($res, 1) && 'failed' === $state($res, 2)
    && false !== strpos($res[1]['message'], 'DHCP_proxy (proxy_mode)') && !file_exists($file) && 0 === $runs($tree)
);
file_put_contents($file, $text12);
chmod($file, 0644);
$res = R::reconcileReservations([$r1, $r2], $log);
$t->check(
    'proxy mode: a file that holds lines is replaced by the empty file, through the script, with a .bak',
    $head === $read($file) && 1 === $runs($tree) && $head === $read($tree . '/seen.0') && $text12 === $read($file . '.bak')
    && 'failed' === $state($res, 1) && 'failed' === $state($res, 2)
);
R::reconcileReservations([$r1, $r2], $log);
$t->check('proxy mode: the next pass finds no lines and does not run the script again', 1 === $runs($tree) && $head === $read($file));
makeTree($tree, ['DHCP_proxy' => 'yes'] + $base);
file_put_contents($file, "# only a comment\n\n");
chmod($file, 0644);
R::reconcileReservations([$r1], $log);
$t->check('proxy mode: a file with only comments and blank lines is left alone', 0 === $runs($tree));

// ---- F: the trust guard --------------------------------------------------------------------------
$real = (string)realpath($tree);
makeTree($tree, $base);
file_put_contents($tree . '/.fogreservations', $head);
chmod($tree . '/.fogreservations', 0644);
$t->check(
    'trust: an existing .fogreservations is one of the entries that are checked',
    in_array($real . '/.fogreservations', array_column(R::trustEntries($tree), 'path'), true)
);
$t->check(
    'trust: a missing .fogreservations is not an entry, since the first write creates it',
    (function () use ($tree, $real) {
        unlink($tree . '/.fogreservations');
        $paths = array_column(R::trustEntries($tree), 'path');
        file_put_contents($tree . '/.fogreservations', "# \n");
        chmod($tree . '/.fogreservations', 0644);
        return !in_array($real . '/.fogreservations', $paths, true);
    })()
);
file_put_contents($stepFile, '');
file_put_contents($tree . '/.fogreservations', $head);
chmod($tree . '/.fogreservations', 0664);
$res = R::reconcileReservations([$r1], $log);
$t->check(
    'trust: a group-writable .fogreservations refuses the write, naming it, and the rows stay pending with the message',
    'pending' === $state($res, 1)
    && 'The reservations were not applied: ' . $real . '/.fogreservations is group-writable. Run the FOG installer again to reset the file owners.' === $res[1]['message']
    && $stepLogged('refused: ' . $real . '/.fogreservations is group-writable')
);
$t->check('trust: the file is untouched, no .bak, no .tmp, and the script did not run', $head === $read($tree . '/.fogreservations') && !file_exists($tree . '/.fogreservations.bak') && !file_exists($tree . '/.fogreservations.tmp') && 0 === $runs($tree));
chmod($tree . '/.fogreservations', 0644);
R::$expectedOwner = fileowner($work) + 1;
$res = R::reconcileReservations([$r1], $log);
R::$expectedOwner = fileowner($work);
$t->check('trust: files of another owner refuse the write, and the row stays pending', 'pending' === $state($res, 1) && 0 === $runs($tree) && false !== strpos($res[1]['message'], 'is not owned by root'));
// The rows come back as the daemon stores them: pending, with the message.
$res = R::reconcileReservations([['message' => 'The reservations were not applied: x'] + $r1], $log);
$t->check('trust: with the files fixed the same rows are written', 'applied' === $state($res, 1) && 1 === $runs($tree));
// A backup that cannot be copied, and a write that fails, are not the rows' fault.
makeTree($tree, $base);
file_put_contents($tree . '/.fogreservations', $head);
chmod($tree . '/.fogreservations', 0644);
mkdir($tree . '/.fogreservations.bak', 0755);
$res = R::reconcileReservations([$r1], $log);
$t->check(
    'backup: a .bak that cannot be written leaves the row pending with the message, the file untouched, no run',
    'pending' === $state($res, 1) && false !== strpos($res[1]['message'], 'could not be copied') && $head === $read($tree . '/.fogreservations') && 0 === $runs($tree)
);
rmdir($tree . '/.fogreservations.bak');
$res = R::reconcileReservations([['message' => $res[1]['message']] + $r1], $log);
$t->check('backup: the next pass, with the cause gone, applies the row', 'applied' === $state($res, 1) && 1 === $runs($tree));
makeTree($tree, $base);
mkdir($tree . '/.fogreservations.tmp', 0755);
$res = R::reconcileReservations([$r1], $log);
$t->check(
    'write: a temporary file that cannot be written leaves the row pending with the message, and no run',
    'pending' === $state($res, 1) && false !== strpos($res[1]['message'], 'could not be written') && !file_exists($tree . '/.fogreservations') && 0 === $runs($tree)
);
rmdir($tree . '/.fogreservations.tmp');
$res = R::reconcileReservations([$r1], $log);
$t->check('write: the next pass, with the cause gone, applies the row', 'applied' === $state($res, 1) && 1 === $runs($tree));
// Only the script makes a row sticky: that case is "failure" above, state failed.
// No file, and the guard fails: the file is not created.
makeTree($tree, $base);
R::$expectedOwner = fileowner($work) + 1;
R::reconcileReservations([$r1], $log);
R::$expectedOwner = fileowner($work);
$t->check('trust: a refused first write does not create the file', !file_exists($tree . '/.fogreservations') && !file_exists($tree . '/.fogreservations.tmp'));

// ---- a row in the subnet of an enabled scope (#2313) ------------------------------------------
$s1 = ['id' => 7, 'family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:07', 'address' => '172.18.0.50', 'hostname' => 'sc-1', 'state' => 'pending', 'message' => ''];
$scope = ['id' => 2, 'name' => 'lab-a-net', 'network' => '172.18.0.0', 'prefix' => 24,
    'rangeStart' => '172.18.0.100', 'rangeEnd' => '172.18.0.200', 'router' => '172.18.0.1', 'state' => 'applied'];
makeTree($tree, $base);
$res = R::reconcileReservations([$s1], $log);
$t->check('scope row, no scope passed: the row is refused and not written', 'failed' === $state($res, 7) && 0 === $runs($tree));
$res = R::reconcileReservations([$s1], $log, [$scope]);
$t->check(
    'scope row, the scope passed: the row is written and applied',
    'applied' === $state($res, 7) && $head . "v4 aa:bb:cc:dd:ee:07 172.18.0.50 sc-1\n" === $read($tree . '/.fogreservations')
);

// A DHCPv6 row in the /64 of an enabled IPv6 scope (#2313).
$s6 = ['id' => 8, 'family' => 'v6', 'client' => '00:01:02:03:04', 'address' => '2001:db8:50::77', 'hostname' => '', 'state' => 'pending', 'message' => ''];
$scope6 = ['id' => 3, 'name' => 'six', 'family' => 'v6', 'network' => '2001:db8:50::', 'prefix' => 64,
    'rangeStart' => '2001:db8:50::100', 'rangeEnd' => '2001:db8:50::200', 'router' => '', 'state' => 'applied'];
// The primary DHCPv6 range must exist, as for any IPv6 reservation.
$base6 = ['DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00::1ff'] + $base;
makeTree($tree, $base6);
$res = R::reconcileReservations([$s6], $log, [$scope]);
$t->check('IPv6 scope row, only an IPv4 scope passed: the row is refused and not written', 'failed' === $state($res, 8) && 0 === $runs($tree));
$res = R::reconcileReservations([$s6], $log, [$scope6]);
$t->check(
    'IPv6 scope row, the IPv6 scope passed: the row is written and applied',
    'applied' === $state($res, 8) && $head . "v6 00:01:02:03:04 2001:db8:50::77 -\n" === $read($tree . '/.fogreservations')
);

// ---- the class's own text -------------------------------------------------------------------------
$t->check('the file text the daemon writes is the validator\'s render()', $text12 === NetworkReservations::render([$r1, $r2]));

$t->finish();
