<?php
/**
 * FOGSSH::sftp() opens the SFTP subsystem again after a failed open.
 *
 * sftp() caches the handle in $_sftp and skips the open when it isset().
 * A failed ssh2_sftp() returns false, and isset(false) is true, so the
 * failure used to stay cached: every later sftp() on that instance skipped
 * the open and every put() failed until the daemon restarted.
 *
 * The real sftp() runs here. ssh2_sftp() is called unqualified inside
 * namespace FOG\Net, so PHP resolves it to the stub below first: no sshd
 * and no ssh2 extension needed.
 *
 * Usage: php tests/fogssh-sftp-retry-after-failure.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Net;

require __DIR__ . '/lib/fog-test-harness.php';

\FogTestHarness::boot('fogssh-sftp-retry-after-failure');

$GLOBALS['bfmSftpCalls'] = 0;
$GLOBALS['bfmSftpResults'] = [];

/**
 * Stub for the ssh2 extension's ssh2_sftp(): returns the next queued result.
 *
 * @param mixed $link ignored
 *
 * @return mixed
 */
function ssh2_sftp($link)
{
    $GLOBALS['bfmSftpCalls']++;
    return array_shift($GLOBALS['bfmSftpResults']);
}

$t = new \FogChecks();
// ssherror() reads error_get_last(), which is null with no real ssh2 call
// behind it; its offset warnings are not what this test checks.
set_error_handler(function () {
    return true;
});

$ssh = new FOGSSH();
// sftp() asks for an open session first (#4393). Any resource is one here.
$link = new \ReflectionProperty(FOGSSH::class, '_link');
$link->setAccessible(true);
$link->setValue($ssh, fopen('php://memory', 'r'));
$GLOBALS['bfmSftpResults'] = [false, 'handle'];

$threw = false;
try {
    $ssh->sftp();
} catch (\Throwable $e) {
    $threw = true;
}
$t->check('a failed open reports an error', $threw);

$second = '';
try {
    $ssh->sftp();
} catch (\Throwable $e) {
    $second = $e->getMessage();
}
$t->check(
    'the next sftp() opens again (2 opens, got ' . $GLOBALS['bfmSftpCalls'] . ')',
    2 === $GLOBALS['bfmSftpCalls'] && '' === $second
);

$ssh->sftp();
$t->check(
    'a good handle is cached: no third open (got ' . $GLOBALS['bfmSftpCalls'] . ')',
    2 === $GLOBALS['bfmSftpCalls']
);

$t->finish();
