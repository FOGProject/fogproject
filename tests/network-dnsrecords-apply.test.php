<?php
/**
 * FOGNetworkServices writes /opt/fog/.fogdnsrecords from the DNS records.
 *
 * #2267, DNS Records. The root daemon checks each enabled row again, renders
 * the file, and runs the installer's own DHCP code through
 * lib/common/apply-network.sh only when the text changed. Run in a temporary
 * tree with a FAKE installer script, as tests/network-reservations-apply.test.php
 * does:
 *
 *   A  unchanged text: no script run, rows applied
 *   B  changed text: .bak, an atomic 0644 write, one run on the new file
 *   C  a failed run: the old file back (or no file), a second run on it, and
 *      the new rows failed with the script's output
 *   D  a row that fails the second check, a cname checked against the hosts
 *      accepted before it, and a failed row that waits
 *   E  disabled and deleted rows drop out of the file
 *   F  where FOG serves no DNS: every row failed, nothing written, no run
 *   G  the trust guard: it names .fogdnsrecords, and a missing file passes
 *
 * Usage: php tests/network-dnsrecords-apply.test.php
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

use FOG\Net\NetworkDnsRecords;
use FOG\Service\NetworkServiceRunner as R;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();

$work = sys_get_temp_dir() . '/fog-netdns-' . getmypid();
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
    // The fake logs each run, keeps the DNS records file it was started
    // against (or "none"), then exits with the code the test set for that run.
    $fake = "#!/bin/bash\n"
        . "d='$dir'\n"
        . "n=\$(wc -l < \"\$d/runs\" 2>/dev/null || echo 0)\n"
        . "echo run >> \"\$d/runs\"\n"
        . "date +%s > \"\$d/second.\$n\"\n"
        . "if [[ -f \"\$d/.fogdnsrecords\" ]]; then cp \"\$d/.fogdnsrecords\" \"\$d/seen.\$n\"; else echo none > \"\$d/seen.\$n\"; fi\n"
        . "mapfile -t codes < \"\$d/codes\"\n"
        . "code=\${codes[\$n]:-0}\n"
        . "[[ \$code != 0 ]] && echo \"Failed! dnsmasq did not start (run \$n)\"\n"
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
    'NET_hostname' => 'fogserver',
    'DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_service_name' => 'fog-dnsmasq.service',
    'DHCP_router' => '192.0.2.1', 'DHCP_range_start' => '192.0.2.100', 'DHCP_range_end' => '192.0.2.200',
    'DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP_proxy' => '',
    'DHCP_dnsmasq_dns' => 'yes', 'DHCP_dnsmasq_domain' => '',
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

$h1 = ['id' => 1, 'type' => 'host', 'name' => 'pc1.lab.test', 'value' => '192.0.2.50', 'value6' => '', 'state' => 'pending', 'message' => ''];
$c2 = ['id' => 2, 'type' => 'cname', 'name' => 'files.lab.test', 'value' => 'pc1.lab.test', 'value6' => '', 'state' => 'pending', 'message' => ''];
$f3 = ['id' => 3, 'type' => 'forward', 'name' => 'corp.example', 'value' => '198.51.100.53', 'value6' => '', 'state' => 'pending', 'message' => ''];
$head = "# FOG DNS records. Written by FOGNetworkServices. Do not edit.\n";
$text12 = $head . "host pc1.lab.test 192.0.2.50 -\ncname files.lab.test pc1.lab.test\n";
$text123 = $text12 . "forward corp.example 198.51.100.53\n";
$mkApplied = function (array $r) {
    $r['state'] = 'applied';
    return $r;
};
$state = function (array $res, $id) {
    return $res[$id]['state'] ?? '(none)';
};

// ---- B: the first write: no file before, so no .bak ------------------------------
makeTree($tree, $base);
$res = R::reconcileDnsRecords([$h1, $c2], $log);
$file = $tree . '/.fogdnsrecords';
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
$t->check('first write: a missing .fogdnsrecords was not refused by the trust guard', !$stepLogged('refused: ' . realpath($tree) . '/.fogdnsrecords is missing'));
$t->check('first write: each step is logged', $stepLogged('DNS records file written') && $stepLogged('running the installer script'));

// ---- A: unchanged text ------------------------------------------------------------
$res = R::reconcileDnsRecords([$mkApplied($h1), $mkApplied($c2)], $log);
$t->check('unchanged: the script did not run again, and there is nothing to record', 1 === $runs($tree) && [] === $res);
$res = R::reconcileDnsRecords([$h1, $mkApplied($c2)], $log);
$t->check(
    'unchanged: a row that is still pending becomes applied, and the script does not run',
    1 === $runs($tree) && 'applied' === $state($res, 1) && !isset($res[2])
);
$old = $read($file);
$res = R::reconcileDnsRecords([['state' => 'failed', 'message' => R::REFUSED_DNS . ', and it is not written: x'] + $h1, $c2], $log);
$t->check('unchanged: a row that was refused before and is valid now is applied again', 'applied' === $state($res, 1) && 1 === $runs($tree) && $old === $read($file));

// ---- B: a changed text --------------------------------------------------------------
$res = R::reconcileDnsRecords([$mkApplied($h1), $mkApplied($c2), $f3], $log);
$t->check('changed: the file holds the new text', $text123 === $read($file));
$t->check('changed: .fogdnsrecords.bak holds the old file, mode 0644, and no .tmp is left', $text12 === $read($file . '.bak') && 0644 === (fileperms($file . '.bak') & 0777) && !file_exists($file . '.tmp'));
$t->check('changed: the script ran once more, on the new file', 2 === $runs($tree) && $text123 === $read($tree . '/seen.1'));
$t->check('changed: only the new row is recorded, as applied', ['applied'] === array_column($res, 'state') && [3] === array_keys($res));

// ---- E: disabled and deleted rows drop out -------------------------------------
$res = R::reconcileDnsRecords([$mkApplied($h1), $mkApplied($f3)], $log);
$t->check(
    'a row that is no longer in the list (disabled or deleted) is no longer in the file, and the script ran',
    $head . "host pc1.lab.test 192.0.2.50 -\nforward corp.example 198.51.100.53\n" === $read($file) && 3 === $runs($tree) && [] === $res
);
$res = R::reconcileDnsRecords([], $log);
$t->check('no rows at all leave the header alone in the file', $head === $read($file) && 4 === $runs($tree) && [] === $res);
$res = R::reconcileDnsRecords([], $log);
$t->check('and a second pass with no rows runs nothing', 4 === $runs($tree));

// ---- C: a failed run, with a file before ----------------------------------------------
makeTree($tree, $base);
R::reconcileDnsRecords([$h1, $c2], $log);
file_put_contents($tree . '/runs', '');
file_put_contents($tree . '/codes', "1\n0\n");
$res = R::reconcileDnsRecords([$mkApplied($h1), $mkApplied($c2), $f3], $log);
$t->check('failure: the old file is back', $text12 === $read($file) && !file_exists($file . '.bak'));
$t->check(
    'failure: the script ran twice, the second time on the old file',
    2 === $runs($tree) && $text123 === $read($tree . '/seen.0') && $text12 === $read($tree . '/seen.1')
);
$t->check(
    'failure: the new row is failed with the output, the exit status and the rollback; the applied rows are not touched',
    [3] === array_keys($res) && 'failed' === $res[3]['state']
    && false !== strpos($res[3]['message'], 'Failed! dnsmasq did not start (run 0)')
    && false !== strpos($res[3]['message'], 'exit 1') && false !== strpos($res[3]['message'], 'rollback succeeded')
    && false !== strpos($res[3]['message'], 'DNS records were put back') && strlen($res[3]['message']) <= 1024
);
$before = $runs($tree);
$res = R::reconcileDnsRecords([$mkApplied($h1), $mkApplied($c2), ['state' => 'failed', 'message' => 'The installer script failed (exit 1).'] + $f3], $log);
$t->check('a row that failed in the script waits for an edit: no write, no run, no state change', $before === $runs($tree) && [] === $res && $text12 === $read($file));
makeTree($tree, $base);
file_put_contents($tree . '/codes', "1\n0\n");
$res = R::reconcileDnsRecords([$h1, $c2], $log);
$t->check('failure with no file before: the new file is deleted, and there is no .bak', !file_exists($file) && !file_exists($file . '.bak'));
$t->check('failure with no file before: the script ran again, with no records file', 2 === $runs($tree) && 'none' === trim((string)$read($tree . '/seen.1')));
$t->check('failure with no file before: both rows are failed', 'failed' === $state($res, 1) && 'failed' === $state($res, 2));

// ---- D: a row that fails the second check ------------------------------------------------
makeTree($tree, $base);
$bad = ['id' => 4, 'type' => 'host', 'name' => 'pc4.lab.test', 'value' => '192.0.2.5,10.0.0.1', 'value6' => '', 'state' => 'pending', 'message' => ''];
$res = R::reconcileDnsRecords([$h1, $bad], $log);
$t->check(
    'second check: a row with a bad address is failed with the field and the code, and is not in the file',
    'failed' === $state($res, 4) && false !== strpos($res[4]['message'], 'value (invalid)')
    && 0 === strpos($res[4]['message'], R::REFUSED_DNS) && false === strpos((string)$read($file), '10.0.0.1')
);
$t->check('second check: the message never repeats the refused value', false === strpos($res[4]['message'], '192.0.2.5,10.0.0.1'));
$t->check('second check: the good row is still written and applied', 'applied' === $state($res, 1) && 1 === $runs($tree));
$inject = ['id' => 5, 'type' => 'host', 'name' => "pc5\nhost-record=evil.lab.test,10.9.9.9", 'value' => '192.0.2.5', 'value6' => '', 'state' => 'pending', 'message' => ''];
$res = R::reconcileDnsRecords([$h1, $inject], $log);
$t->check(
    'second check: a stored name with a line break is refused, and no byte of it reaches the file',
    'failed' === $state($res, 5) && false === strpos((string)$read($file), 'evil') && false === strpos($res[5]['message'], 'evil')
);
$orphan = ['id' => 6] + $c2;
$res = R::reconcileDnsRecords([$orphan], $log);
$t->check(
    'second check: a cname whose host row is not in the pass is target_unknown',
    'failed' === $state($res, 6) && false !== strpos($res[6]['message'], 'value (target_unknown)')
);
$res = R::reconcileDnsRecords([$h1, $orphan], $log);
$t->check('second check: the same cname after its host row is applied', 'applied' === $state($res, 6) && false !== strpos((string)$read($file), 'cname files.lab.test pc1.lab.test'));
$res = R::reconcileDnsRecords([$h1, ['id' => 7] + $h1], $log);
$t->check('second check: a row that repeats an earlier name is refused as dup_name', false !== strpos($res[7]['message'] ?? '', 'name (dup_name)'));
$res = R::reconcileDnsRecords([['id' => 8, 'name' => 'fogserver'] + $h1], $log);
$t->check('second check: a row named like the server is refused as server_name', false !== strpos($res[8]['message'] ?? '', 'name (server_name)'));
$res = R::reconcileDnsRecords([['id' => 9, 'value' => '192.0.2.10'] + $f3], $log);
$t->check('second check: a forwarder on the FOG address is refused as own_address', false !== strpos($res[9]['message'] ?? '', 'value (own_address)'));

// ---- F: where FOG serves no DNS ---------------------------------------------------------------
foreach (
    [
        'DHCP not managed' => [['DHCP_enabled' => ''], 'DHCP_enabled (dhcp_not_managed)'],
        'another engine' => [['DHCP_engine' => 'kea'], 'DHCP_engine (dns_engine)'],
        'DNS off' => [['DHCP_dnsmasq_dns' => ''], 'DHCP_dnsmasq_dns (dns_off)'],
    ] as $label => $case
) {
    makeTree($tree, $case[0] + $base);
    $res = R::reconcileDnsRecords([$h1, $c2], $log);
    $t->check(
        "$label: every enabled row is failed with the reason, nothing is written, the script does not run",
        'failed' === $state($res, 1) && 'failed' === $state($res, 2)
        && false !== strpos($res[1]['message'], $case[1]) && 0 === strpos($res[1]['message'], R::REFUSED_DNS)
        && !file_exists($file) && 0 === $runs($tree)
    );
}

// ---- G: the trust guard --------------------------------------------------------------------------
$real = (string)realpath($tree);
makeTree($tree, $base);
file_put_contents($tree . '/.fogdnsrecords', $head);
chmod($tree . '/.fogdnsrecords', 0644);
$t->check(
    'trust: an existing .fogdnsrecords is one of the entries that are checked',
    in_array($real . '/.fogdnsrecords', array_column(R::trustEntries($tree), 'path'), true)
);
$t->check(
    'trust: a missing .fogdnsrecords is not an entry, since the first write creates it',
    (function () use ($tree, $real) {
        unlink($tree . '/.fogdnsrecords');
        $paths = array_column(R::trustEntries($tree), 'path');
        file_put_contents($tree . '/.fogdnsrecords', "# \n");
        chmod($tree . '/.fogdnsrecords', 0644);
        return !in_array($real . '/.fogdnsrecords', $paths, true);
    })()
);
file_put_contents($stepFile, '');
file_put_contents($tree . '/.fogdnsrecords', $head);
chmod($tree . '/.fogdnsrecords', 0664);
$res = R::reconcileDnsRecords([$h1], $log);
$t->check(
    'trust: a group-writable .fogdnsrecords refuses the write, naming it, and the rows stay pending with the message',
    'pending' === $state($res, 1)
    && 'The DNS records were not applied: ' . $real . '/.fogdnsrecords is group-writable. Run the FOG installer again to reset the file owners.' === $res[1]['message']
    && $stepLogged('refused: ' . $real . '/.fogdnsrecords is group-writable')
);
$t->check('trust: the file is untouched, no .bak, no .tmp, and the script did not run', $head === $read($tree . '/.fogdnsrecords') && !file_exists($tree . '/.fogdnsrecords.bak') && !file_exists($tree . '/.fogdnsrecords.tmp') && 0 === $runs($tree));
chmod($tree . '/.fogdnsrecords', 0644);
$res = R::reconcileDnsRecords([['message' => 'The DNS records were not applied: x'] + $h1], $log);
$t->check('trust: with the file fixed the same rows are written', 'applied' === $state($res, 1) && 1 === $runs($tree));

// ---- the class's own text -------------------------------------------------------------------------
$t->check('the file text the daemon writes is the validator\'s render()', $text12 === NetworkDnsRecords::render([$h1, $c2]));

$t->finish();
