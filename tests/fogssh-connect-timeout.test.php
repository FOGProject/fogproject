<?php
/**
 * FOGSSH::connect() limits the connection with its own timeout (#3684).
 *
 * ssh2_connect() takes no limit of its own: it waits default_socket_timeout
 * for the TCP connection. FOGSSH declared a 'timeout' that nothing read, so a
 * node that drops packets held a page for PHP's 60 seconds.
 *
 * The real connect() runs here. ssh2_connect() and function_exists() are
 * called unqualified inside namespace FOG\Net, so PHP resolves them to the
 * stubs below first: no sshd and no ssh2 extension needed.
 *
 * Usage: php tests/fogssh-connect-timeout.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Net;

require __DIR__ . '/lib/fog-test-harness.php';

\FogTestHarness::boot('fogssh-connect-timeout');
\FogTestHarness::fakeDb();

/**
 * Stub: connect() asks whether the ssh2 extension is loaded.
 *
 * @param string $name the function name
 *
 * @return bool
 */
function function_exists($name)
{
    return in_array($name, ['ssh2_connect', 'ssh2_set_timeout'], true) || \function_exists($name);
}

/**
 * Stub for the ssh2 extension: records the limit of the calls after connect.
 *
 * @param mixed $link    ignored
 * @param int   $seconds the limit
 *
 * @return void
 */
function ssh2_set_timeout($link, $seconds)
{
    $GLOBALS['fctCalls'] = $seconds;
}

/**
 * Stub for the ssh2 extension: records the limit that is active during the
 * call, then answers as $GLOBALS['fctOutcome'] says.
 *
 * @param string $host the host, which is recorded
 * @param int    $port ignored
 *
 * @return mixed
 */
function ssh2_connect($host, $port, array $methods = [])
{
    $GLOBALS['fctDuring'] = \ini_get('default_socket_timeout');
    $GLOBALS['fctHost'] = $host;
    switch ($GLOBALS['fctOutcome']) {
    case 'failure':
        return false;
    case 'exception':
        throw new \Exception('boom');
    case 'error':
        throw new \Error('boom');
    }
    return 'link';
}

/**
 * Records the limit that is active at sign-in, which is after the call.
 */
class FctSsh extends FOGSSH
{
    /**
     * Stub sign-in.
     *
     * @param string $username ignored
     * @param string $password ignored
     *
     * @return object
     */
    public function login($username = null, $password = null)
    {
        $GLOBALS['fctAtLogin'] = \ini_get('default_socket_timeout');
        $GLOBALS['fctCallsAtLogin'] = $GLOBALS['fctCalls'] ?? null;
        return $this;
    }
}

$t = new \FogChecks();
// ssherror() reads error_get_last() after a failed connect; its warnings are
// not what this test checks.
set_error_handler(function () {
    return true;
});
ini_set('default_socket_timeout', '55');

$cases = [
    // outcome => whether connect() returns the client.
    'success' => true,
    'failure' => false,
    'exception' => false,
    'error' => false,
];
foreach ($cases as $outcome => $connects) {
    $GLOBALS['fctOutcome'] = $outcome;
    $GLOBALS['fctDuring'] = null;
    $GLOBALS['fctAtLogin'] = null;
    $ssh = new FctSsh();
    $result = null;
    $thrown = '';
    try {
        $result = $ssh->connect('node.invalid', 22);
    } catch (\Error $e) {
        $thrown = $e->getMessage();
    }
    $t->check(
        "$outcome: the call runs with 30 (got "
        . var_export($GLOBALS['fctDuring'], true) . ')',
        '30' === $GLOBALS['fctDuring']
    );
    $after = ini_get('default_socket_timeout');
    $t->check(
        "$outcome: the old value is back afterward (got $after)",
        '55' === $after
    );
    if ('error' === $outcome) {
        $t->check('error: it still reaches the caller', 'boom' === $thrown);
        continue;
    }
    $t->check(
        "$outcome: connect() answers as before",
        $connects === ($result instanceof FOGSSH)
    );
    if ($connects) {
        $t->check(
            'the sign-in runs with the old value (got '
            . var_export($GLOBALS['fctAtLogin'], true) . ')',
            '55' === $GLOBALS['fctAtLogin']
        );
    }
}

$GLOBALS['fctOutcome'] = 'success';
$t->check('no limit for the calls after it, unless the caller sets one', !isset($GLOBALS['fctCalls']));
$ssh = new FctSsh();
$ssh->__set('calltimeout', 10);
$ssh->connect('node.invalid', 22);
$t->check('a limit for the calls is set before the sign-in', 10 === $GLOBALS['fctCallsAtLogin']);
$ssh = new FctSsh();
$ssh->__set('timeout', 7);
$ssh->connect('node.invalid', 22);
$t->check(
    'the declared timeout is what is used (got '
    . var_export($GLOBALS['fctDuring'], true) . ')',
    '7' === $GLOBALS['fctDuring']
);

// The ssh2 extension does not connect to an IPv6 address in brackets (#3741).
foreach (['[fd00::1]' => 'fd00::1', 'fd00::1' => 'fd00::1', 'node.invalid' => 'node.invalid'] as $host => $given) {
    (new FctSsh())->connect($host, 22);
    $t->check(
        "$host goes to the extension as $given (got {$GLOBALS['fctHost']})",
        $given === $GLOBALS['fctHost']
    );
}

$t->finish();
