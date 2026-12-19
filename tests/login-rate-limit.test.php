<?php
/**
 * LoginRateLimit is the lockout of service/checkcredentials.php (#3049).
 *
 * THE RISK. service/replacehost.php takes the same FOG login as
 * checkcredentials.php. If the two kept separate lockouts, a guesser would
 * get five tries at each. LoginRateLimit uses the same file, the same JSON
 * and the same constants, so a bad login on one counts on the other.
 *
 * WHAT THIS PINS:
 *  - 5 bad logins in 300 s lock an address; 4 do not.
 *  - A window older than 300 s restarts at 1, and is no longer locked.
 *  - clear() removes the file.
 *  - The original on-disk window remains readable.
 *  - checkcredentials.php and full registration delegate to the same limiter
 *    as replacehost.php.
 *
 * DB-free. The address is unique per run, so parallel tests never share a
 * lockout file.
 *
 * Usage: php tests/login-rate-limit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\LoginRateLimit;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('login-rate-limit');
$t = new FogChecks();

// An address with the pid in it: one per run, so no two runs share a file.
$ip = 'ratelimit-test-' . getmypid() . '-' . mt_rand();
$file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fog_auth_ratelimit_' . md5($ip);
register_shutdown_function(static function () use ($file) {
    @unlink($file);
});
@unlink($file);

$t->check('a new address is not locked', false === LoginRateLimit::locked($ip));
for ($i = 1; $i <= 4; $i++) {
    LoginRateLimit::recordBad($ip);
}
$t->check('4 bad logins do not lock', false === LoginRateLimit::locked($ip));
LoginRateLimit::recordBad($ip);
$t->check('the 5th bad login locks', true === LoginRateLimit::locked($ip));
$data = json_decode((string)file_get_contents($file), true);
$t->check(
    'the file keeps the original {attempts, timestamp} format',
    is_array($data) && 5 === $data['attempts'] && isset($data['timestamp'])
);
LoginRateLimit::clear($ip);
$t->check('clear() removes the file', !file_exists($file));
$t->check('a cleared address is not locked', false === LoginRateLimit::locked($ip));

// A window older than 300 s: not locked, and the next bad login restarts at 1.
file_put_contents($file, json_encode(['attempts' => 5, 'timestamp' => time() - 301]));
$t->check('an old window of 5 is not locked', false === LoginRateLimit::locked($ip));
LoginRateLimit::recordBad($ip);
$data = json_decode((string)file_get_contents($file), true);
$t->check('a bad login after an old window restarts at 1', 1 === $data['attempts']);
file_put_contents($file, json_encode(['attempts' => 5, 'timestamp' => time() - 290]));
$t->check('a window of 5 before expiry is still locked', true === LoginRateLimit::locked($ip));
@unlink($file);

// A file that is not JSON reads as no attempts, as in checkcredentials.php.
file_put_contents($file, 'not json');
$t->check('a damaged file is not locked', false === LoginRateLimit::locked($ip));
@unlink($file);

$t->check(
    'with no REMOTE_ADDR the address is 0.0.0.0',
    '0.0.0.0' === LoginRateLimit::remoteIP()
);

// The HTTP test exercises the shared state. Pin delegation here too, since an
// equivalent second implementation could still pass those behavioral checks.
$cc = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/service/checkcredentials.php'
);
// Full registration checks the same login (Registration::_registrantLoginValid),
// so it shares the lockout too: otherwise it is an unthrottled password oracle.
$reg = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Boot/Registration.php'
);
foreach (['remoteIP', 'locked', 'recordBad', 'clear'] as $method) {
    $t->check(
        "checkcredentials.php uses LoginRateLimit::$method()",
        false !== strpos($cc, "LoginRateLimit::$method(")
    );
    $t->check(
        "Registration uses LoginRateLimit::$method()",
        false !== strpos($reg, "LoginRateLimit::$method(")
    );
}
// Quick registration sends no login through the same check. An empty
// username must short-circuit before recordBad(), or every quick-registered
// host counts as a bad login for its address.
$guard = strpos($reg, "if ('' === \$username || LoginRateLimit::locked(\$remoteIP)) {");
$record = strpos($reg, 'LoginRateLimit::recordBad($remoteIP)');
$t->check(
    'Registration skips the lockout for an empty username before recordBad()',
    false !== $guard && false !== $record && $guard < $record
);

$t->finish();
