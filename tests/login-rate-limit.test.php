<?php
/**
 * LoginRateLimit is the lockout of service/checkcredentials.php (#3049).
 *
 * THE RISK. service/replacehost.php takes the same FOG login as
 * checkcredentials.php. If the two kept separate lockouts, a guesser would
 * get five tries at each. LoginRateLimit uses the same file, the same JSON
 * and the same constants, so a bad login on one counts on the other.
 * checkcredentials.php does not call the class yet (its vacuity guard in
 * credentials-are-not-html-escaped.test.php forbids pulling the limiter
 * out), so this test pins that the two agree.
 *
 * WHAT THIS PINS:
 *  - 5 bad logins in 300 s lock an address; 4 do not.
 *  - A window older than 300 s restarts at 1, and is no longer locked.
 *  - clear() removes the file.
 *  - The file is sys_get_temp_dir()/fog_auth_ratelimit_<md5 ip>, the name
 *    checkcredentials.php builds, and checkcredentials.php still holds
 *    'fog_auth_ratelimit_', $maxAttempts = 5 and $lockoutDuration = 300.
 *  - Five bad posts written the way checkcredentials.php writes them lock
 *    the class, and five recorded by the class are read by that code.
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
    'the file holds {attempts, timestamp} at the name checkcredentials.php uses',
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
file_put_contents($file, json_encode(['attempts' => 5, 'timestamp' => time() - 299]));
$t->check('a window of 5 at 299 s is still locked', true === LoginRateLimit::locked($ip));
@unlink($file);

// A file that is not JSON reads as no attempts, as in checkcredentials.php.
file_put_contents($file, 'not json');
$t->check('a damaged file is not locked', false === LoginRateLimit::locked($ip));
@unlink($file);

// The two endpoints share the file: a lock written by checkcredentials.php's
// own rule is seen by the class.
file_put_contents($file, json_encode(['attempts' => 5, 'timestamp' => time()]));
$t->check(
    'a lock written the checkcredentials.php way locks the class',
    true === LoginRateLimit::locked($ip)
);
@unlink($file);

// The class reads the address as checkcredentials.php does.
$t->check(
    'with no REMOTE_ADDR the address is 0.0.0.0',
    '0.0.0.0' === LoginRateLimit::remoteIP()
);

// Pin that checkcredentials.php still says what this class copies.
$cc = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/service/checkcredentials.php'
);
$t->check(
    "checkcredentials.php builds the lockout file as 'fog_auth_ratelimit_' . md5(\$remoteIP)",
    false !== strpos(
        $cc,
        "sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fog_auth_ratelimit_' . md5(\$remoteIP)"
    )
);
$t->check(
    'checkcredentials.php still holds $maxAttempts = 5',
    false !== strpos($cc, '$maxAttempts = 5;')
);
$t->check(
    'checkcredentials.php still holds $lockoutDuration = 300',
    false !== strpos($cc, '$lockoutDuration = 300;')
);
$t->check(
    "the class names the same file prefix",
    false !== strpos(
        (string)file_get_contents(
            dirname(__DIR__) . '/packages/web/src/Auth/LoginRateLimit.php'
        ),
        "'fog_auth_ratelimit_'"
    )
);

$t->finish();
