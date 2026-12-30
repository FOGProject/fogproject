<?php
/**
 * FOGSSH can be used again after disconnect() without a warning.
 *
 * FOGSSH is one shared instance (LoadGlobals). disconnect() used to unset()
 * its declared $_link and $_sftp. PHP then routes the next read of an unset
 * property to __get(), which looks it up in $data and warns
 * 'Undefined array key "_link"'. Every daemon pass that disconnected and
 * reused the instance wrote that warning to servicemaster.log.
 *
 * disconnect() also passed a null or false link to ssh2_disconnect(). On
 * PHP 8 that is a TypeError, which @ does not suppress, so a disconnect()
 * after a failed connect() was fatal.
 *
 * Runs with or without the ssh2 extension: with it, the first disconnect()
 * on a never-connected instance is the TypeError case.
 *
 * Usage: php tests/fogssh-reuse-after-disconnect.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fogssh-reuse-after-disconnect');

$t = new FogChecks();

$warnings = [];
set_error_handler(function ($no, $str, $file, $line) use (&$warnings) {
    $warnings[] = "$str at " . basename($file) . ":$line";
    return true;
});

$ssh = new \FOG\Net\FOGSSH();
$fatal = '';
try {
    $ssh->disconnect();
    $ssh->disconnect();
} catch (\Throwable $e) {
    $fatal = get_class($e) . ': ' . $e->getMessage();
}

restore_error_handler();

$t->check(
    'disconnect() without a live session does not throw'
    . ($fatal ? " ($fatal)" : ''),
    '' === $fatal
);
$t->check(
    'a second disconnect() reads $_link and $_sftp without a warning'
    . ($warnings ? ' (' . implode('; ', $warnings) . ')' : ''),
    [] === $warnings
);

// A call without a session gives an exception that the callers catch. A
// TypeError is not an \Exception, so it ended the page or the service.
$ssh->__set('host', 'node.example');
foreach (['sftp' => [], 'sftp_stat' => ['/images'], 'exec' => ['true'], 'scp_recv' => ['/a', '/b']] as $call => $args) {
    $got = 'nothing was thrown';
    try {
        'sftp' === $call ? $ssh->sftp() : $ssh->__call($call, $args);
    } catch (\Throwable $e) {
        $got = get_class($e) . ': ' . $e->getMessage();
    }
    $t->check("$call() without a session: $got", 'Exception: No SSH session is open to node.example' === $got);
}
// The methods of a move between storage pools (#3128), each through one of these.
foreach ([
    'matchesCapturePool' => ['/images', '/images', 'aaaa'], 'currentMoveFilesystem' => ['/a', '/b'], 'isSameFolder' => ['/a', '/b'],
    'assertCurrentMoveMounts' => ['/images', '/images/a'], 'assertCurrentMoveWrites' => ['/a'], 'syncCurrentMove' => ['/a'],
    'publishCurrentMove' => ['/a', '/b'], 'hasMoveProgram' => [], 'readSmallFile' => ['/a', 9]
] as $call => $args) {
    $got = 'nothing was thrown';
    try {
        $ssh->{$call}(...$args);
    } catch (\Throwable $e) {
        $got = get_class($e) . ': ' . $e->getMessage();
    }
    $t->check("$call() without a session: $got", 'Exception: No SSH session is open to node.example' === $got);
}

$t->finish();
