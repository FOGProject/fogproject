<?php
/**
 * A forked child of a test leaves the harness's temporary directory alone, and
 * the test itself removes it (#3509).
 *
 * Usage: php tests/harness-fork-cleanup.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

if (!function_exists('pcntl_fork')) {
    echo "SKIP harness fork cleanup: pcntl is not available\n";
    exit(0);
}
if ('1' === (string)getenv('HARNESS_FORK_CHILD')) {
    FogTestHarness::boot('fork-cleanup');
    $pid = pcntl_fork();
    if (0 === $pid) {
        exit(20);
    }
    pcntl_waitpid($pid, $status);
    echo FOG_CACHE_DIR, ' ', pcntl_wexitstatus($status), ' ', is_dir(FOG_CACHE_DIR) ? 'there' : 'gone', "\n";
    FogTestHarness::verdict();
    exit(0);
}

$t = new FogChecks();
$out = (string)shell_exec('HARNESS_FORK_CHILD=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__));
$line = preg_match('/^(\S+) (\d+) (there|gone)$/m', $out, $m) ? $m : ['', '', '', ''];
$t->check('the child ends with its own status, got ' . $out, '20' === $line[2]);
$t->check('the directory is still there after the child ended, got ' . $out, 'there' === $line[3]);
$t->check('the test removes it at its end', '' !== $line[1] && !is_dir(dirname($line[1])));
$t->finish();
