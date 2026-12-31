<?php
/**
 * A failed agent enrollment names the real reason, not sudo's host name
 * warning (#4085).
 *
 * THE RISK. On a server whose own name is not in DNS or /etc/hosts, sudo
 * prints "unable to resolve host" first and then runs the signing helper.
 * Enrollment::_sign() put the whole output in its error, so the agent's log
 * led with a warning that has nothing to do with the refusal.
 *
 * Drives the real _sign() by reflection, with a fake `sudo` first on PATH that
 * prints what each case says and signs nothing.
 *
 * Usage: php tests/agent-enrollment-sign-error.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Agent\Enrollment;

require __DIR__ . '/lib/fog-test-harness.php';

$base = sys_get_temp_dir() . '/fog-sign-error-' . bin2hex(random_bytes(8));
mkdir($base . '/nodecert-staging', 0700, true);
mkdir($base . '/bin', 0700);
register_shutdown_function(static function () use ($base): void {
    array_map('unlink', (array)glob($base . '/nodecert-staging/*'));
    @unlink($base . '/bin/sudo');
    @unlink($base . '/output');
    @unlink($base . '/status');
    @rmdir($base . '/nodecert-staging');
    @rmdir($base . '/bin');
    @rmdir($base);
});
define('FOG_BASE_DIR', $base);
file_put_contents($base . '/bin/sudo', "#!/bin/sh\ncat " . escapeshellarg($base . '/output') . " >&2\nexit \"\$(cat " . escapeshellarg($base . '/status') . " 2>/dev/null || echo 1)\"\n");
chmod($base . '/bin/sudo', 0700);
putenv('PATH=' . $base . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin'));

FogTestHarness::boot('sign-error');
$t = new FogChecks();

$warning = 'sudo: unable to resolve host x';
$cases = [
    'the warning and a reason: the reason only' => ["$warning\nno CA key\n", 'no CA key'],
    'a reason with no warning: the reason' => ["no CA key\n", 'no CA key'],
    'only the warning: the warning stays' => ["$warning\n", $warning],
    'no output: signing failed' => ['', 'signing failed'],
];
foreach ($cases as $what => list($output, $want)) {
    file_put_contents($base . '/output', $output);
    $got = null;
    try {
        FogTestHarness::callStatic(Enrollment::class, '_sign', ['a request', 7]);
    } catch (\RuntimeException $e) {
        $got = [$e->getMessage(), $e->getCode()];
    }
    $t->check("$what (got " . json_encode($got) . ')', [$want, 503] === $got);
}

// The helper ran out of time (#4545): the error names the limit.
file_put_contents($base . '/output', '');
foreach ([124, 137] as $status) {
    file_put_contents($base . '/status', (string)$status);
    $got = null;
    try {
        FogTestHarness::callStatic(Enrollment::class, '_sign', ['a request', 7]);
    } catch (\RuntimeException $e) {
        $got = [$e->getMessage(), $e->getCode()];
    }
    $t->check(
        "exit $status: the time limit (got " . json_encode($got) . ')',
        ['signing passed the time limit of 20 seconds', 503] === $got
    );
}

$t->finish();
