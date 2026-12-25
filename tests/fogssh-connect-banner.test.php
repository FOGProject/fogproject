<?php
/**
 * FOGSSH::connect() waits a limited time for the SSH banner (#3741).
 *
 * ssh2_connect() waits for the banner without a limit, so a node that accepts
 * the TCP connection and says nothing held a page or a daemon.
 *
 * The real connect() and the real sockets run here. ssh2_connect() and
 * function_exists() are stubbed in namespace FOG\Net, so no sshd and no ssh2
 * extension is needed. Each peer is a child PHP process on port 0.
 *
 * FOG_TEST_SERIAL: it asserts wall-clock time.
 *
 * Usage: php tests/fogssh-connect-banner.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Net;

require __DIR__ . '/lib/fog-test-harness.php';

\FogTestHarness::boot('fogssh-connect-banner');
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
    return 'ssh2_connect' === $name || \function_exists($name);
}

/**
 * Stub for the ssh2 extension: counts the calls and records the host.
 *
 * @param string $host the host
 * @param int    $port ignored
 *
 * @return string|false false when $GLOBALS['fcbRefuse'] says so
 */
function ssh2_connect($host, $port)
{
    $GLOBALS['fcbCalls']++;
    $GLOBALS['fcbHost'] = $host;
    return empty($GLOBALS['fcbRefuse']) ? 'link' : false;
}

/**
 * Starts a one-connection peer in a child process.
 *
 * @param string $mode    'silent', 'banner', 'endless' or 'partial'
 * @param string $address the address to listen on
 *
 * @return array|null [process, port], or null when the address cannot listen
 */
function fcbPeer($mode, $address = '127.0.0.1')
{
    $code = <<<'PEER'
$server = @stream_socket_server('tcp://' . $argv[2] . ':0');
if (!$server) {
    exit(1);
}
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1), "\n";
$client = stream_socket_accept($server, 20);
// One connection only: a second one is refused.
fclose($server);
if ('banner' === $argv[1]) {
    fwrite($client, "Welcome, this is a notice line\r\nSSH-");
    usleep(100000);
    fwrite($client, "2.0-x\r\n");
} elseif ('partial' === $argv[1]) {
    fwrite($client, 'SSH-2.0-x');
} elseif ('endless' === $argv[1]) {
    $end = time() + 20;
    while (time() < $end && @fwrite($client, str_repeat("noise\n", 512))) {
    }
}
// Hold the connection until the other side closes it.
stream_set_timeout($client, 20);
while (!feof($client) && false !== fread($client, 1024)) {
}
PEER;
    $process = proc_open(
        [PHP_BINARY, '-r', $code, '--', $mode, $address],
        [1 => ['pipe', 'w']],
        $pipes
    );
    $port = (int)fgets($pipes[1]);
    fclose($pipes[1]);
    if (!$port) {
        proc_close($process);
        return null;
    }
    return [$process, $port];
}

/**
 * Stops a peer.
 *
 * @param array $peer from fcbPeer()
 *
 * @return void
 */
function fcbStop(array $peer)
{
    proc_terminate($peer[0]);
    proc_close($peer[0]);
}

/**
 * Runs connect() without a sign-in against one peer.
 *
 * @param string $host    the host
 * @param int    $port    the port
 * @param int    $timeout the declared timeout
 *
 * @return array [connected, ssh2_connect() calls, seconds, client]
 */
function fcbConnect($host, $port, $timeout = 10)
{
    $GLOBALS['fcbCalls'] = 0;
    $ssh = new FOGSSH();
    $ssh->__set('timeout', $timeout);
    $start = microtime(true);
    $result = $ssh->connect($host, $port, false);
    return [
        $result instanceof FOGSSH,
        $GLOBALS['fcbCalls'],
        microtime(true) - $start,
        $ssh
    ];
}

$t = new \FogChecks();
// ssherror() reads error_get_last() after a failed connect; its warnings are
// not what this test checks.
set_error_handler(function () {
    return true;
});

$peer = fcbPeer('silent');
list($ok, $calls, $took, $ssh) = fcbConnect('127.0.0.1', $peer[1], 1);
fcbStop($peer);
$t->check('silent peer: connect() fails', !$ok);
$t->check('silent peer: ssh2_connect() is not called', 0 === $calls);
$t->check(
    sprintf('silent peer: the declared timeout ends the wait (%.2fs)', $took),
    $took >= 0.9 && $took < 5
);
$t->check(
    'silent peer: it is a connect failure',
    'connect' === $ssh->lastFailure()
);

$peer = fcbPeer('partial');
list($ok, $calls) = fcbConnect('127.0.0.1', $peer[1], 1);
fcbStop($peer);
$t->check('a banner with no line end fails', !$ok && 0 === $calls);

$peer = fcbPeer('banner');
list($ok, $calls) = fcbConnect('127.0.0.1', $peer[1]);
$t->check('a line, then SSH-2.0-x: connect() passes', $ok && 1 === $calls);
// The peer takes one connection, so a second check would be refused.
list($ok, $calls) = fcbConnect('127.0.0.1', $peer[1]);
$t->check(
    'the next connect() within seconds opens no second socket',
    $ok && 1 === $calls
);
fcbStop($peer);

// A failed ssh2_connect() drops the remembered banner: the peer takes one
// connection, so the next check fails.
$peer = fcbPeer('banner');
$GLOBALS['fcbRefuse'] = true;
list($ok, $calls) = fcbConnect('127.0.0.1', $peer[1]);
$t->check('a refused ssh2_connect() fails', !$ok && 1 === $calls);
$GLOBALS['fcbRefuse'] = false;
list($ok, $calls) = fcbConnect('127.0.0.1', $peer[1]);
$t->check('the next connect() checks again', !$ok && 0 === $calls);
fcbStop($peer);

// One failed node does not drop another node's banner.
$peer = fcbPeer('banner');
fcbConnect('127.0.0.1', $peer[1]);
$server = stream_socket_server('tcp://127.0.0.1:0');
$name = stream_socket_get_name($server, false);
fclose($server);
fcbConnect('127.0.0.1', (int)substr($name, strrpos($name, ':') + 1));
list($ok, $calls) = fcbConnect('127.0.0.1', $peer[1]);
$t->check('a failed node keeps the others remembered', $ok && 1 === $calls);
fcbStop($peer);

$peer = fcbPeer('endless');
list($ok, $calls, $took) = fcbConnect('127.0.0.1', $peer[1], 15);
fcbStop($peer);
$t->check('endless other data: connect() fails', !$ok && 0 === $calls);
$t->check(
    sprintf('endless other data: the size limit ends it (%.2fs)', $took),
    $took < 10
);

$server = stream_socket_server('tcp://127.0.0.1:0');
$name = stream_socket_get_name($server, false);
$port = (int)substr($name, strrpos($name, ':') + 1);
fclose($server);
list($ok, $calls) = fcbConnect('127.0.0.1', $port);
$t->check('closed port: connect() fails', !$ok && 0 === $calls);

// A host with no IPv6 loopback cannot run these two.
foreach (['::1', '[::1]'] as $host) {
    $peer = fcbPeer('banner', '[::1]');
    if (null === $peer) {
        echo "  skip: no IPv6 loopback\n";
        break;
    }
    list($ok, $calls) = fcbConnect($host, $peer[1]);
    fcbStop($peer);
    $t->check("IPv6 $host: connect() passes", $ok && 1 === $calls);
    $t->check(
        "IPv6 $host: ssh2_connect() gets no brackets",
        '::1' === $GLOBALS['fcbHost']
    );
}

$t->finish();
