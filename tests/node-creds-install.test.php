<?php
/**
 * A storage node fetches its credentials as part of the install, right after
 * its report key is enrolled (#2998, ADR 0063).
 *
 * A fresh node holds no key of its own until it fetches nodeCreds. Without the
 * fetch at install time, the main server's signed calls to it (getfiles,
 * freespace, hw) fail until a daemon makes its first pass. The checks:
 *  - the installer calls _fetchNodeCreds only when _enrollNodeIdentity
 *    succeeded, and before the CA trust anchor step that follows it;
 *  - _fetchNodeCreds runs maintenance/node_creds.php of the copy that only root
 *    can change (#3929) with php (a fake php records the call);
 *  - it fails with a message (#3930), without running php, when the script is
 *    missing there, or when this run of the installer did not install the copy;
 *  - node_creds.php is a CLI script that does nothing on the main server and
 *    calls NodeCredsCache::refresh() on a node.
 *
 * Needs no database.
 *
 * Usage: php tests/node-creds-install.test.php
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
$fails = [];

// 1. The call order in the installer.
$installer = (string)file_get_contents($root . '/bin/installfog.sh');
$enroll = strpos($installer, 'if _enrollNodeIdentity; then');
$fetch = strpos($installer, '_fetchNodeCreds ||');
$anchor = strpos($installer, '_installCATrustAnchor', (int)$enroll);
if (false === $enroll || false === $fetch || false === $anchor || !($enroll < $fetch && $fetch < $anchor)) {
    $fails[] = 'the installer does not fetch the node credentials right after the key is enrolled, before the CA anchor step';
}

// 2. The function, run in bash with a fake php.
$lib = (string)file_get_contents($root . '/packages/pki/node-cert-request.sh');
if (!preg_match('#^_fetchNodeCreds\(\) \{.*?\n\}#ms', $lib, $m)) {
    $fails[] = 'cannot find _fetchNodeCreds in node-cert-request.sh';
    $m = [''];
}
if (!preg_match('#^_nodeCertPhp\(\) \{.*?\n\}#ms', $lib, $php)) {
    $fails[] = 'cannot find _nodeCertPhp in node-cert-request.sh';
    $php = [''];
}
$m[0] = $php[0] . "\n" . $m[0];
$installerLib = (string)file_get_contents($root . '/lib/common/functions.sh');
foreach (['_rootCodeDir', '_rootCodeScript'] as $helper) {
    if (!preg_match('#^' . $helper . '\(\) \{.*?\n\}#ms', $installerLib, $found)) {
        $fails[] = "cannot find $helper in functions.sh";
        continue;
    }
    $m[0] = $found[0] . "\n" . $m[0];
}
$dir = tempnam(sys_get_temp_dir(), 'fog-ncinst-');
unlink($dir);
mkdir($dir . '/bin', 0700, true);
mkdir($dir . '/web/maintenance', 0700, true);
mkdir($dir . '/fog/lib/web/maintenance', 0700, true);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/{bin,web/maintenance,fog/lib/web/maintenance,web,.}/*', GLOB_BRACE) as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    $made = ['/bin', '/web/maintenance', '/web', '/fog/lib/web/maintenance', '/fog/lib/web', '/fog/lib', '/fog', ''];
    foreach (substr_replace($made, $dir, 0, 0) as $d) {
        @rmdir($d);
    }
});
file_put_contents($dir . '/bin/php', "#!/bin/sh\necho \"php \$*\" >>" . escapeshellarg($dir . '/calls') . "\nexit 0\n");
chmod($dir . '/bin/php', 0700);
// $installed: what installRootCode leaves in rootCodeInstalled.
$run = static function (string $installed = '1') use ($dir, $m): array {
    @unlink($dir . '/calls');
    $script = "rootCodeInstalled=$installed\nwebdirdest=" . escapeshellarg($dir . '/web/') . "\nfogprogramdir=" . escapeshellarg($dir . '/fog')
        . "\nerror_log=/dev/null\n" . $m[0] . "\n_fetchNodeCreds\necho rc=\$?\n";
    $out = (string)shell_exec('PATH=' . escapeshellarg($dir . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin')) . ' bash -c ' . escapeshellarg($script) . ' 2>&1');
    return [$out, (string)@file_get_contents($dir . '/calls')];
};
// The one in the web folder belongs to the web server user. Root never runs it,
// also when it is the only one (#3929).
file_put_contents($dir . '/web/maintenance/node_creds.php', "<?php\n");
list($out, $calls) = $run();
if (false === strpos($out, 'rc=1') || '' !== $calls) {
    $fails[] = "with no script in the copy of root the function must fail and run nothing: $out / $calls";
}
$reason = $dir . '/fog/lib/web/maintenance/node_creds.php was not installed in this run';
if (false === strpos($out, $reason)) {
    $fails[] = "with no script in the copy of root the function must say so: $out";
}
file_put_contents($dir . '/fog/lib/web/maintenance/node_creds.php', "<?php\n");
// With -X after a failed build, the copy can be an old one.
list($out, $calls) = $run('');
if (false === strpos($out, 'rc=1') || '' !== $calls || false === strpos($out, $reason)) {
    $fails[] = "with a copy that this run did not install the function must fail, say so and run nothing: $out / $calls";
}
list($out, $calls) = $run();
if (false === strpos($out, 'rc=0') || 1 !== substr_count($calls, 'node_creds.php')
    || false === strpos($calls, $dir . '/fog/lib/web/maintenance/node_creds.php')
) {
    $fails[] = "with the script the function must run it once with php: $out / $calls";
}

// 3. The script.
$script = (string)file_get_contents($root . '/packages/web/maintenance/node_creds.php');
if (false === strpos($script, "PHP_SAPI !== 'cli'")) {
    $fails[] = 'node_creds.php answers a web request';
}
if (1 !== preg_match('#!FOGService::onStorageNodeInstall\(\)\)\s*\{[^}]*exit\(0\);#s', $script)) {
    $fails[] = 'node_creds.php does not stop on the main server';
}
if (false === strpos($script, 'NodeCredsCache::refresh(new NodeReportClient([]), time())')) {
    $fails[] = 'node_creds.php does not refresh the cache';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: the installer fetches the node credentials right after it enrolls the report key\n";
exit(0);
