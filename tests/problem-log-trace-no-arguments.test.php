<?php
/**
 * The error log line of an internal failure carries no argument values.
 *
 * THE RISK. Problem::logInternal() wrote $e->getTraceAsString(). With
 * zend.exception_ignore_args Off, that string prints the values passed to
 * every frame. A Bearer token or a client secret that reached a function on
 * the way down (a lookup, a compare) would be written to the error log, which
 * is read by whoever reads the log.
 *
 * The test throws from a function that receives a secret-like argument, with
 * the ini value Off, and reads the text logInternal() wrote. It also checks
 * that getTraceAsString() DOES carry the value in this setup, so a pass means
 * the logger removed it and not that the runtime never had it.
 *
 * Usage: php tests/problem-log-trace-no-arguments.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Problem;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('problem-log-trace-no-arguments');

$t = new FogChecks();

const PLTA_SECRET = 'fog_secrettoken0123456789abcdef';
const PLTA_PREFIX = 'fog_secrettoke';

class PltaHolder
{
    public function check($presented)
    {
        throw new \RuntimeException('lookup failed');
    }
}

function plta_lookup($token)
{
    return (new PltaHolder())->check($token);
}

ini_set('zend.exception_ignore_args', '0');
// PHP's default is 15. A php.ini that sets 0 prints '...' for a string, which
// would hide the exposure this test is about.
ini_set('zend.exception_string_param_max_len', '15');
$e = null;
try {
    plta_lookup(PLTA_SECRET);
} catch (\Throwable $caught) {
    $e = $caught;
}
$t->check('the exception was thrown', null !== $e);
$t->check(
    'with zend.exception_ignore_args Off, getTraceAsString() carries the argument (the exposure is real here)',
    false !== strpos($e->getTraceAsString(), PLTA_PREFIX)
);

$log = tempnam(sys_get_temp_dir(), 'plta-log-');
$previous = ini_set('error_log', $log);
ini_set('log_errors', '1');
Problem::logInternal($e, 'test');
// A second exception class through the same writer, and one with a previous.
Problem::logInternal(new \RuntimeException('outer', 0, $e));
ini_set('error_log', (string)$previous);
$text = (string)file_get_contents($log);
@unlink($log);

$t->check('the log line was written', false !== strpos($text, 'lookup failed'));
$t->check('the logged text lacks the secret-like argument', false === strpos($text, PLTA_PREFIX));
$t->check('...and lacks the whole value', false === strpos($text, PLTA_SECRET));
$t->check('...but still names the frames: file, line, class and function', 1 === preg_match('/#0 [^\n]+problem-log-trace-no-arguments\.test\.php\(\d+\): PltaHolder->check\(\)/', $text) && 1 === preg_match('/#1 [^\n]+\(\d+\): plta_lookup\(\)/', $text));
$t->check('...and ends with {main}, as getTraceAsString() does', 1 === preg_match('/#\d+ \{main\}/', $text));

$t->finish();
