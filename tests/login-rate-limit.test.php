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
 *  - clear() forgets one name, not the others, does not move the window, and
 *    removes the file when no failure is left (#3633).
 *  - Guesses at the same moment each count (#3633).
 *  - The original on-disk window remains readable.
 *  - checkcredentials.php and full registration delegate to the same limiter
 *    as replacehost.php.
 *
 * DB-free. The address is unique per run, so parallel tests never share a
 * lockout file.
 *
 * FOG_TEST_SERIAL: holds a lock against 10 processes and times the wait; CPU load from tests beside it makes the timing flaky.
 *
 * Usage: php tests/login-rate-limit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\LoginRateLimit;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('login-rate-limit');
// A child of the case "guesses at the same moment": one bad login.
if ('child' === ($argv[1] ?? '')) {
    touch($argv[3] . '.' . getmypid());
    $until = microtime(true) + 60;
    while (!file_exists($argv[4]) && microtime(true) < $until) {
        usleep(5000);
    }
    $start = hrtime(true);
    LoginRateLimit::recordBad($argv[2], 'alice');
    FogTestHarness::markVerdict();
    // 50 tries with 20 ms between them: this guess gave up and says nothing.
    exit((hrtime(true) - $start) / 1e9 < 1 ? 0 : 3);
}
// Another process that holds the exclusive lock, until told or for 8 s.
if ('hold' === ($argv[1] ?? '')) {
    $held = fopen($argv[2], 'c+');
    flock($held, LOCK_EX);
    touch($argv[3]);
    $until = microtime(true) + 8;
    while (!file_exists($argv[4]) && microtime(true) < $until) {
        usleep(10000);
    }
    FogTestHarness::markVerdict();
    exit(0);
}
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
    LoginRateLimit::recordBad($ip, 'alice');
}
$t->check('4 bad logins do not lock', false === LoginRateLimit::locked($ip));
LoginRateLimit::recordBad($ip, 'alice');
$t->check('the 5th bad login locks', true === LoginRateLimit::locked($ip));
$data = json_decode((string)file_get_contents($file), true);
$t->check(
    'the file is {attempts, timestamp, names}',
    is_array($data) && 5 === $data['attempts'] && isset($data['timestamp'])
);
$names = $data['names'] ?? [];
$t->check(
    'names counts the failures by a hash of the name',
    [5] === array_values($names) && 1 === preg_match('/^[0-9a-f]{32}$/', (string)key($names))
);
$t->check('the file holds no name', false === strpos((string)file_get_contents($file), 'alice'));
LoginRateLimit::clear($ip, 'alice');
$t->check('clear() removes the file when no failure is left', !file_exists($file));
$t->check('a cleared address is not locked', false === LoginRateLimit::locked($ip));

$bad = static function ($name, $times) use ($ip) {
    for ($i = 0; $i < $times; $i++) {
        LoginRateLimit::recordBad($ip, $name);
    }
};
$stored = static function () use ($file) {
    return json_decode((string)@file_get_contents($file), true);
};

// A good sign-in forgets its own name only.
$bad('alice', 4);
LoginRateLimit::clear($ip, 'bob');
$bad('alice', 1);
$t->check('4 wrong for A, a right one for B, 1 more for A: locked', true === LoginRateLimit::locked($ip));
@unlink($file);
$bad('alice', 4);
LoginRateLimit::clear($ip, 'alice');
$bad('alice', 4);
$t->check('4 wrong for A, a right one for A, 4 wrong: not locked', false === LoginRateLimit::locked($ip));
@unlink($file);
$bad('Alice', 2);
$bad('alice  ', 2);
$bad('bob', 1);
LoginRateLimit::clear($ip, 'ALICE ');
$t->check('variants of a name share one count', 1 === ($stored()['attempts'] ?? null));
@unlink($file);
// The part after `@` is part of the name here: another account at another
// domain must not clear the failures of `alice`.
$bad('alice', 4);
LoginRateLimit::clear($ip, 'alice@other.example');
$bad('alice', 1);
$t->check('a right one for alice@other.example keeps the failures of alice', true === LoginRateLimit::locked($ip));
@unlink($file);
$bad('', 2);
LoginRateLimit::clear($ip, '');
$t->check('a failure with no name counts, and no name clears nothing', 2 === ($stored()['attempts'] ?? null));
@unlink($file);

// The old shape: failures with no known name. A clear does not move the window.
$then = time() - 100;
file_put_contents($file, json_encode(['attempts' => 4, 'timestamp' => $then]));
$bad('alice', 1);
$t->check('a file of the old shape counts', true === LoginRateLimit::locked($ip));
LoginRateLimit::clear($ip, 'alice');
$data = $stored();
$t->check(
    'a right password keeps the failures of the old shape, in the same window',
    4 === ($data['attempts'] ?? null) && $then === ($data['timestamp'] ?? null)
);
@unlink($file);

// Guesses at the same moment. The lock is held here while 10 processes each
// count one: a count that reads outside the lock reads the same file as the
// others, and they write over each other.
// A guess gives up after one second. When this machine stalls, the lock can be
// held for longer than that, here or in one of the processes (#4427). A guess
// that gave up says nothing about the count, so the round starts again.
$ready = $file . '.ready';
for ($round = 0; $round < 10; $round++) {
    @unlink($file);
    $held = fopen($file, 'c+');
    flock($held, LOCK_EX);
    $children = [];
    for ($i = 0; $i < 10; $i++) {
        $children[] = proc_open(
            [PHP_BINARY, __FILE__, 'child', $ip, $ready, $file . '.go'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
    }
    $until = microtime(true) + 60;
    while (count(glob($ready . '.*')) < 10 && microtime(true) < $until) {
        usleep(10000);
    }
    // All are booted. They start together, and the lock goes before their one
    // second of tries ends.
    touch($file . '.go');
    usleep(300000);
    flock($held, LOCK_UN);
    fclose($held);
    $gaveUp = 0;
    foreach ($children as $child) {
        $gaveUp += (int)(3 === proc_close($child));
    }
    array_map('unlink', (array)glob($ready . '.*'));
    @unlink($file . '.go');
    if (0 === $gaveUp) {
        break;
    }
}
$t->check(
    '10 guesses at the same moment count 10 (got: ' . json_encode($stored()['attempts'] ?? null) . ', gave up: ' . $gaveUp . ')',
    10 === ($stored()['attempts'] ?? null)
);
@unlink($file);

// A window older than 300 s: not locked, and the next bad login restarts at 1.
file_put_contents($file, json_encode(['attempts' => 5, 'timestamp' => time() - 301]));
$t->check('an old window of 5 is not locked', false === LoginRateLimit::locked($ip));
LoginRateLimit::recordBad($ip, 'alice');
$data = json_decode((string)file_get_contents($file), true);
$t->check('a bad login after an old window restarts at 1', 1 === $data['attempts']);
FOG\Base\FOGBase::$pluginsUnread = true;
LoginRateLimit::recordBad($ip, 'alice');
FOG\Base\FOGBase::$pluginsUnread = false;
$t->check('a login refused for a database fault does not count (#3909)', $data === $stored());
file_put_contents($file, json_encode(['attempts' => 5, 'timestamp' => time() - 290]));
$t->check('a window of 5 before expiry is still locked', true === LoginRateLimit::locked($ip));
@unlink($file);

// A file that is not JSON reads as no attempts, as in checkcredentials.php.
file_put_contents($file, 'not json');
$t->check('a damaged file is not locked', false === LoginRateLimit::locked($ip));
@unlink($file);

// Any other content that is not a window reads as fresh too, with no warning
// and no Error. A time in the future would otherwise lock without end.
/** @var \ArrayObject<int, string> $warnings */
$warnings = new \ArrayObject();
set_error_handler(static function ($level, $message) use ($warnings) {
    if (error_reporting() & $level) {
        $warnings[] = $message;
    }
    return true;
});
$now = time();
$window = static function (array $fields) use ($now) {
    return json_encode($fields + ['attempts' => 5, 'timestamp' => $now]);
};
$damaged = [
    'empty' => '',
    'a text' => '"five"',
    'a number' => '5',
    'an empty list' => '[]',
    'attempts as a text' => $window(['attempts' => '5']),
    'attempts as a list' => $window(['attempts' => [5]]),
    'attempts below 0' => $window(['attempts' => -1]),
    'attempts with a fraction' => $window(['attempts' => 5.5]),
    'no attempts' => json_encode(['timestamp' => $now]),
    'no timestamp' => json_encode(['attempts' => 5]),
    'a timestamp as a text' => $window(['timestamp' => 'now']),
    'a timestamp as a list' => $window(['timestamp' => [$now]]),
    'a future timestamp' => $window(['timestamp' => $now + 100000]),
    'names as a text' => $window(['names' => 'x']),
    'a name count as a text' => $window(['names' => ['x' => '1']]),
    'a name count as a list' => $window(['names' => ['x' => []]]),
    'a name count below 0' => $window(['names' => ['x' => -1]]),
];
foreach ($damaged as $label => $content) {
    $warnings->exchangeArray([]);
    $thrown = '';
    $got = [];
    try {
        file_put_contents($file, $content);
        $got[] = LoginRateLimit::locked($ip);
        LoginRateLimit::clear($ip, 'alice');
        file_put_contents($file, $content);
        LoginRateLimit::recordBad($ip, 'alice');
        $got[] = $stored()['attempts'] ?? null;
    } catch (\Throwable $e) {
        $thrown = get_class($e) . ': ' . $e->getMessage();
    }
    $t->check(
        "damaged, $label: a fresh window (got: " . json_encode([$got, $thrown, $warnings->getArrayCopy()]) . ')',
        [false, 1] === $got && '' === $thrown && 0 === count($warnings)
    );
    @unlink($file);
}
restore_error_handler();

// The file is for the PHP user only.
$mask = umask(0022);
LoginRateLimit::recordBad($ip, 'alice');
umask($mask);
clearstatcache();
$t->check('a new file has mode 0600', 0600 === (fileperms($file) & 0777));
chmod($file, 0644);
LoginRateLimit::recordBad($ip, 'alice');
clearstatcache();
$t->check('an existing file of mode 0644 gets 0600', 0600 === (fileperms($file) & 0777));
@unlink($file);

// Another process holds the lock: no sign-in waits for it. locked() reads
// without it, and recordBad() and clear() write nothing.
$content = $window(['names' => [substr(hash('sha256', 'alice'), 0, 32) => 5]]);
file_put_contents($file, $content);
$holder = proc_open(
    [PHP_BINARY, __FILE__, 'hold', $file, $file . '.held', $file . '.go'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes
);
$until = microtime(true) + 60;
while (!file_exists($file . '.held') && microtime(true) < $until) {
    usleep(10000);
}
$start = microtime(true);
$locked = LoginRateLimit::locked($ip);
LoginRateLimit::recordBad($ip, 'alice');
LoginRateLimit::clear($ip, 'alice');
$took = microtime(true) - $start;
$t->check('a held lock: locked() reads without it', true === $locked);
$t->check('a held lock: nothing is written', $content === file_get_contents($file));
$t->check('a held lock: no wait without end (took ' . round($took, 1) . ' s)', $took < 6);
touch($file . '.go');
proc_close($holder);
@unlink($file . '.held');
@unlink($file . '.go');
@unlink($file);

// The identity of a name: one for everything that can be the same account.
$same = \FOG\Router\RateLimit::nameIdentity('alice');
$t->check('an ordinary name keeps its identity', 'basic:alice' === $same);
$variants = [
    'a leading space' => ' alice',
    'a tab' => "al\tice",
    'a newline' => "alice\n",
    'a soft hyphen' => "al\u{AD}ice",
    'a zero-width space' => "al\u{200B}ice",
    'two spaces' => 'al  ice',
    'a no-break space' => "alice\u{A0}",
    'capitals' => 'ALICE',
    'a domain' => 'alice@corp.example',
    'another domain' => 'alice@other.example'
];
if (class_exists('Normalizer')) {
    $variants['full-width letters'] = "\u{FF41}\u{FF4C}\u{FF49}\u{FF43}\u{FF45}";
    $variants['an accent'] = "al\u{ED}ce";
} else {
    echo "SKIP full-width letters and a precomposed accent: intl is not installed\n";
}
foreach ($variants as $label => $variant) {
    $got = \FOG\Router\RateLimit::nameIdentity($variant);
    $t->check("$label is the same name (got: " . json_encode($got) . ')', $same === $got);
}
$t->check(
    'a name that is not UTF-8 is folded as bytes',
    "basic:al\xFFice" === \FOG\Router\RateLimit::nameIdentity(" AL\xFFICE\t\n@corp")
);
$t->check(
    'every name that folds to nothing is the empty identity',
    'basic:' === \FOG\Router\RateLimit::nameIdentity(" \t")
        && 'basic:' === \FOG\Router\RateLimit::nameIdentity('@corp.example')
        && 'basic:' === \FOG\Router\RateLimit::nameIdentity("\u{200B}")
);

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
$record = strpos($reg, 'LoginRateLimit::recordBad($remoteIP, ');
$t->check(
    'Registration skips the lockout for an empty username before recordBad()',
    false !== $guard && false !== $record && $guard < $record
);

$t->finish();
