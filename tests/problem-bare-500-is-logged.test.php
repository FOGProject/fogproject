<?php
/**
 * A 500 with no cause from its caller still has a log line (#4543).
 *
 * The answer asks the user to quote the request id. Problem::build() logged
 * only a cause that it received, so a bare 500 gave an id that the log did not
 * have.
 *
 * - a bare 500 writes one line, with the id of the answer's `instance`;
 * - a request that already logged its cause gets no second line;
 * - a 4xx, a 501 and a 503 write nothing.
 *
 * Usage: php tests/problem-bare-500-is-logged.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Problem;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('problem-bare-500-is-logged');

$t = new FogChecks();

$log = tempnam(sys_get_temp_dir(), 'pbl-log-');
ini_set('log_errors', '1');
ini_set('error_log', $log);

/**
 * The lines the log holds now, then empties it.
 *
 * @param string $log the log file
 *
 * @return string
 */
function pblTake($log)
{
    $text = (string)file_get_contents($log);
    file_put_contents($log, '');
    return $text;
}

foreach (['no body' => false, 'an empty body' => '', 'a body with no cause' => '{}'] as $what => $legacy) {
    Problem::reset();
    $body = Problem::build(500, $legacy);
    $text = pblTake($log);
    $t->check("$what: one line is written", 1 === substr_count($text, 'FOG API '));
    $t->check("$what: it says that no cause was given", false !== strpos($text, 'The request failed and gave no cause'));
    $t->check(
        "$what: it has the request id of the answer",
        1 === preg_match('/FOG API ([0-9a-f]{32}) /', $text, $m) && 'urn:fog:request:' . $m[1] === $body['instance']
    );
    $t->check("$what: the answer holds the generic text only", Problem::genericText() === $body['error']);
}

Problem::reset();
Problem::logInternal('the database said no', 'test');
pblTake($log);
Problem::build(500, false);
$t->check('a request with a logged cause gets no second line', '' === pblTake($log));

foreach ([404, 501, 503] as $status) {
    Problem::reset();
    Problem::build($status, false);
    $t->check("a bare $status writes nothing", '' === pblTake($log));
}

unlink($log);
$t->finish();
