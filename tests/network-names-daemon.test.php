<?php
/**
 * FOGNetworkServices applies a server name request: NetworkServiceRunner::
 * namesApply() against a temporary install tree and a fake apply-names.sh.
 *
 * #2313, DNS change 2. The daemon is root, and the web user stored the request,
 * so the daemon checks it again. What is pinned, with the REAL validator, the
 * REAL guarded write, a REAL CA certificate (made by the openssl command) and a
 * fake script that logs each run and exits with the code the test sets:
 *
 *   A  an add: the file, the other keys kept, the header, one run on the new text
 *   B  a removal
 *   C  the refusals: a name the CA forbids, a bad name, a name that is there, an
 *      external leaf, a removal of a name that was not added here, an unknown
 *      action. None writes the file and none runs the script
 *   D  the script fails: the old file is back and the script runs once more
 *   E  the install directory is not trusted: nothing is written
 *   F  the run loop: _applyNames() sits after _applyPending() in the pass
 *
 * The tree and the certificates are in a unique directory under the system
 * temporary directory (or under FOG_TEST_WORK), removed at the end.
 *
 * Usage: php tests/network-names-daemon.test.php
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

use FOG\Net\NetworkNames;
use FOG\Service\NetworkServiceRunner as R;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();

if ('' === trim((string)shell_exec('command -v openssl 2>/dev/null'))) {
    echo "SKIP  no openssl command; the daemon's CA check is not run\n";
    exit(0);
}
$work = (getenv('FOG_TEST_WORK') ?: sys_get_temp_dir()) . '/fog-namesd-' . getmypid();
mkdir($work, 0700, true);
umask(0077);
register_shutdown_function(function () use ($work) {
    exec('rm -rf ' . escapeshellarg($work));
});

// A CA that permits example.com and lab.test, and a stand-in leaf.
shell_exec(
    'openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1'
    . ' -subj ' . escapeshellarg('/CN=test ca')
    . ' -keyout ' . escapeshellarg($work . '/k.pem') . ' -out ' . escapeshellarg($work . '/ca.pem')
    . ' -addext basicConstraints=critical,CA:TRUE'
    . ' -addext ' . escapeshellarg('nameConstraints=critical,permitted;DNS:example.com,permitted;DNS:lab.test')
    . ' >/dev/null 2>&1'
);
$ca = (string)@file_get_contents($work . '/ca.pem');
$t->check('the test CA was made', '' !== $ca);
$chain = ['LEAF', $ca];

/**
 * A fresh install tree with a fake apply-names.sh.
 *
 * @param string $dir the tree
 * @param array  $cfg the lines of .fognetwork
 *
 * @return void
 */
function makeTree($dir, array $cfg)
{
    exec('rm -rf ' . escapeshellarg($dir));
    clearstatcache();
    mkdir($dir . '/lib/common', 0755, true);
    foreach ([$dir, $dir . '/lib', $dir . '/lib/common'] as $d) {
        chmod($d, 0755);
    }
    $text = "## test\n";
    foreach ($cfg as $k => $v) {
        $text .= "$k='$v'\n";
    }
    file_put_contents($dir . '/.fognetwork', $text);
    chmod($dir . '/.fognetwork', 0644);
    foreach (['/lib/common/functions.sh', '/lib/common/config.sh', '/lib/common/apply-network.sh'] as $f) {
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
    // The fake logs each run, keeps the names it saw, and exits with the code
    // the test set for that run, printing a line like the real script's.
    $fake = "#!/bin/bash\n"
        . "d='$dir'\n"
        . "n=\$(wc -l < \"\$d/runs\" 2>/dev/null || echo 0)\n"
        . "echo run >> \"\$d/runs\"\n"
        . "grep '^NET_extra_server_names=' \"\$d/.fognetwork\" > \"\$d/seen.\$n\" || echo none > \"\$d/seen.\$n\"\n"
        . "mapfile -t codes < \"\$d/codes\"\n"
        . "code=\${codes[\$n]:-0}\n"
        . "[[ \$code != 0 ]] && echo \"Failed: the script failed (run \$n)\"\n"
        . "exit \$code\n";
    file_put_contents($dir . '/lib/common/apply-names.sh', $fake);
    chmod($dir . '/lib/common/apply-names.sh', 0755);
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
    'NET_hostname' => 'fog.example.com', 'PKI_san_dns_names' => 'fog.example.com alias.example.com',
    'PKI_san_ip_addresses' => '192.0.2.10', 'PKI_web_leaf_external' => '',
    'NET_extra_server_names' => 'added.example.com',
    'DHCP_enabled' => 'no', 'DHCP_engine' => 'dnsmasq', 'DHCP_service_name' => 'fog-dnsmasq.service',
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
$io = ['chain' => function () use ($chain) {
    return $chain;
}];
$line = function ($tree) use ($read) {
    preg_match("/^NET_extra_server_names='([^']*)'\$/m", (string)$read($tree . '/.fognetwork'), $m);
    return $m[1] ?? '(none)';
};
$req = function ($action, $name, $id = 7) {
    return ['id' => $id, 'action' => $action, 'name' => $name];
};

// ---- A: an add -------------------------------------------------------------------------
makeTree($tree, $base);
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
$t->check('A: the add is applied', 'applied' === $res['state']);
$t->check('A: the list now holds the old name and the new one', 'added.example.com new.example.com' === $line($tree));
$t->check('A: the script ran once, on the NEW file', 1 === $runs($tree) && "NET_extra_server_names='added.example.com new.example.com'\n" === $read($tree . '/seen.0'));
$t->check('A: the keys of the other settings are kept', false !== strpos((string)$read($tree . '/.fognetwork'), "NET_hostname='fog.example.com'") && false !== strpos((string)$read($tree . '/.fognetwork'), "PKI_san_dns_names='fog.example.com alias.example.com'"));
$t->check('A: the header says which request wrote it', false !== strpos((string)$read($tree . '/.fognetwork'), 'by DNS Names request 7'));
$t->check('A: .fognetwork.bak holds the file as it was, and no .tmp is left', false !== strpos((string)$read($tree . '/.fognetwork.bak'), "NET_extra_server_names='added.example.com'") && !file_exists($tree . '/.fognetwork.tmp'));
$t->check('A: the mode is 0644 under a umask of 0077', 0644 === (fileperms($tree . '/.fognetwork') & 0777));

// ---- B: a removal ---------------------------------------------------------------------------
makeTree($tree, $base);
$res = R::namesApply($req('remove', 'added.example.com'), $io, $log);
$t->check('B: the removal is applied and the list is empty', 'applied' === $res['state'] && '' === $line($tree));
$t->check('B: the script ran once', 1 === $runs($tree));

// ---- C: the refusals ---------------------------------------------------------------------------
$refuse = function ($label, array $request, array $cfg = null, $needle = null) use ($tree, $base, $io, $log, $runs, $read, $t) {
    makeTree($tree, $cfg ?? $base);
    $before = $read($tree . '/.fognetwork');
    $res = R::namesApply($request, $io, $log);
    $t->check(
        'C: ' . $label . ': failed, the file is as it was, and the script did not run',
        'failed' === $res['state'] && $before === $read($tree . '/.fognetwork') && 0 === $runs($tree)
        && !file_exists($tree . '/.fognetwork.bak')
    );
    if (null !== $needle) {
        $t->check('C: ' . $label . ': the message says "' . $needle . '"', false !== strpos($res['message'], $needle));
    }
    return $res;
};
$res = $refuse('a name the CA forbids', $req('add', 'host.example.org'), null, 'does not permit host.example.org');
$t->check(
    'C: the CA refusal gives the bases, the installer and no flag',
    false !== strpos($res['message'], 'example.com, lab.test') && false !== strpos($res['message'], 'only the installer can create')
    && false === strpos($res['message'], '--')
);
$refuse('a wildcard', $req('add', '*.example.com'), null, 'wildcard');
$refuse('an IP literal', $req('add', '192.0.2.50'), null, 'ip_literal');
$refuse('a name that is there already', $req('add', 'added.example.com'), null, 'exists');
$refuse('an installer alias', $req('add', 'alias.example.com'), null, 'exists');
$refuse('a removal of a name not added here', $req('remove', 'alias.example.com'), null, 'not_removable');
$refuse('a removal of the server name', $req('remove', 'fog.example.com'), null, 'not_removable');
$refuse('an unknown action', $req('toggle', 'new.example.com'), null, 'unknown_action');
$refuse('a leaf FOG does not issue', $req('add', 'new.example.com'), ['PKI_web_leaf_external' => 'yes'] + $base, 'external');
$refuse('an uppercase name', $req('add', 'New.example.com'), null, 'bad_name');
makeTree($tree, $base);
file_put_contents($tree . '/.fognetwork', "## empty\n");
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
$t->check('C: a file with no network settings is failed with a message', 'failed' === $res['state'] && 0 === $runs($tree));
// With no CA known, the daemon cannot refuse the name: the script does.
makeTree($tree, $base);
$res = R::namesApply($req('add', 'host.example.org'), ['chain' => function () {
    return ['LEAF'];
}], $log);
$t->check('C: with only the leaf served the daemon passes it on, and the script (the real gate) decides', 'applied' === $res['state'] && 1 === $runs($tree));

// ---- D: the script fails -----------------------------------------------------------------------------
makeTree($tree, $base);
// Exit 1, a plain failure. (Exits 4 and 5 are refusals that skip the rerun;
// tests/network-names-loop.test.php covers them.)
file_put_contents($tree . '/codes', "1\n0\n");
$orig = $read($tree . '/.fognetwork');
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
$t->check('D: a script that exits 1 fails the request, and the message holds its line', 'failed' === $res['state'] && false !== strpos($res['message'], 'the script failed'));
$t->check('D: the old file is back, byte for byte', $orig === $read($tree . '/.fognetwork'));
$t->check('D: the script ran once more, on the OLD file', 2 === $runs($tree) && "NET_extra_server_names='added.example.com'\n" === $read($tree . '/seen.1'));

// ---- D: exit 4, a leaf that is not FOG's: a refusal, not a failed rollback ----------------------------
makeTree($tree, $base);
file_put_contents($tree . '/codes', "4\n4\n");
$orig = $read($tree . '/.fognetwork');
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
$t->check(
    'D: exit 4 fails the request with the reason, and says nothing of a rollback',
    'failed' === $res['state']
    && "FOG does not issue this server's web certificate. Add the name to that certificate instead." === $res['message']
);
$t->check('D: the old file is back and the script ran ONCE, not again', $orig === $read($tree . '/.fognetwork') && 1 === $runs($tree) && !file_exists($tree . '/.fognetwork.bak'));
// Any other code still reruns the script on the old file.
makeTree($tree, $base);
file_put_contents($tree . '/codes', "2\n0\n");
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
$t->check('D: another exit code still reruns the script on the old file', 2 === $runs($tree) && false !== strpos($res['message'], 'rollback succeeded'));

// ---- E: an untrusted directory ---------------------------------------------------------------------------
makeTree($tree, $base);
$orig = $read($tree . '/.fognetwork');
R::$expectedOwner = fileowner($work) + 1;
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
R::$expectedOwner = fileowner($work);
$t->check('E: an install directory with the wrong owner is refused, and nothing is written or run', 'failed' === $res['state'] && $orig === $read($tree . '/.fognetwork') && 0 === $runs($tree));
makeTree($tree, $base);
chmod($tree . '/lib/common/apply-names.sh', 0777);
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
$t->check('E: a world-writable apply-names.sh is refused, and nothing is written or run', 'failed' === $res['state'] && 0 === $runs($tree) && "NET_extra_server_names='added.example.com'" === 'NET_extra_server_names=\'' . $line($tree) . "'");
makeTree($tree, $base);
unlink($tree . '/lib/common/apply-names.sh');
$res = R::namesApply($req('add', 'new.example.com'), $io, $log);
$t->check('E: a missing apply-names.sh is refused', 'failed' === $res['state'] && 'added.example.com' === $line($tree));
$t->check(
    'E: and it is refused by the trust check BEFORE the write: no .bak, and the message names the script',
    !file_exists($tree . '/.fognetwork.bak') && false !== strpos($res['message'], 'apply-names.sh')
);

// ---- F: the run loop ---------------------------------------------------------------------------------------
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/NetworkServiceRunner.php');
$t->check('F: the pass runs _applyNames() after _applyPending()', 1 === preg_match('/\$this->_applyPending\(\);.*?\$this->_applyNames\(\);/s', $src));
$body = '';
if (preg_match('/private function _applyNames\(\)\s*\{(.*?)\n    \}\n/s', $src, $m)) {
    $body = $m[1];
}
$t->check(
    'F: _applyNames() fails the interrupted rows once, takes the oldest, claims it, applies it, then finishes it',
    '' !== $body
    && strpos($body, 'failInterrupted') < strpos($body, 'pending()')
    && strpos($body, 'pending()') < strpos($body, 'claim(')
    && strpos($body, 'claim(') < strpos($body, 'namesApply(')
    && strpos($body, 'namesApply(') < strpos($body, '->finish(')
);
$t->check('F: a request that was taken by another run is skipped, not applied', 1 === preg_match('/if \(!\$manager->claim\(\$id\)\) \{.*?return;/s', $body));
$t->check('F: the audit row is DNS_APPLIED or DNS_FAILED with the machine actor', false !== strpos($body, 'Audit::DNS_APPLIED') && false !== strpos($body, 'Audit::DNS_FAILED') && false !== strpos($body, 'Audit::MACHINE_ACTOR'));

$t->finish();
