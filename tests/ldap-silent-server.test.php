<?php
/**
 * A directory that accepts the connection and never answers must not hang FOG.
 *
 * FOGLdap::connect() limited the connect and the search time of the server.
 * Nothing limited the wait for an answer, so the OU browser and the agent's
 * directory work waited without an end.
 *
 * The listener here never accepts and never writes. The kernel completes the
 * connection, so the client waits for an answer. A child process makes the
 * call, so the old code fails this test and does not hang it.
 *
 * Usage: php tests/ldap-silent-server.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('ldap-silent-server');

use FOG\Net\FOGLdap;

if (isset($argv[1])) {
    $ldap = new FOGLdap();
    $ok = $ldap->connect($argv[1], 'user@example.com', 'not-a-password');
    echo $ok ? 'connected' : 'refused';
    FogTestHarness::markVerdict();
    exit(0);
}

$checks = new FogChecks();
if (!extension_loaded('ldap')) {
    $checks->skip('no ldap extension');
}
$limit = FOGLdap::ANSWER_TIMEOUT + 8;
$server = stream_socket_server('tcp://127.0.0.1:0');
$name = stream_socket_get_name($server, false);
$run = [];
foreach (['ldap', 'ldaps'] as $scheme) {
    $run[$scheme] = proc_open(
        [PHP_BINARY, __FILE__, "$scheme://$name"],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes[$scheme]
    );
}
$start = microtime(true);
do {
    usleep(100000);
    $alive = array_filter($run, function ($p) {
        return proc_get_status($p)['running'];
    });
} while ($alive && microtime(true) - $start < $limit);
foreach ($run as $scheme => $process) {
    $ended = !isset($alive[$scheme]);
    $checks->check("$scheme: connect() gives up within $limit seconds", $ended);
    if (!$ended) {
        proc_terminate($process, 9);
    }
    $out = (string)stream_get_contents($pipes[$scheme][1]);
    $checks->check("$scheme: the connection is refused: $out", !$ended || false !== strpos($out, 'refused'));
}
$checks->finish();
