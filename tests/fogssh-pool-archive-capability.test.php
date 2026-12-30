<?php
/**
 * Whether an installed node stores and sweeps older generations in a storage
 * pool (#4000).
 *
 * The main server reads the headers of the node's own content.php over the SSH
 * session. An older FOG on the node must never pass, because it would leave
 * every copy in the pool. So only the exact header counts.
 *
 *  1. The real command of supportsPoolArchive() runs in a shell; a curl double
 *     gives the headers of the node.
 *  2. The real content.php, in the web server of PHP, sends both headers.
 *
 * Usage: php tests/fogssh-pool-archive-capability.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Net\FOGSSH;

require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
if (!is_executable('/bin/sh')) {
    $t->skip('the test needs /bin/sh');
}
FogTestHarness::boot('pool-capability');

/** The session to a node: a command runs in a local shell. */
class CapabilitySsh extends FOGSSH
{
    /** @var string[] */
    public static $commands = [];

    public function __construct()
    {
    }

    public function exec(string $command)
    {
        self::$commands[] = $command;
        return popen($command, 'r');
    }
}

$work = (string)tempnam(sys_get_temp_dir(), 'fogcapability');
unlink($work);
mkdir($work . '/bin', 0755, true);
register_shutdown_function(static function () use ($work): void {
    exec('rm -rf ' . escapeshellarg($work));
});
// The answer of http is in one file and that of https in another.
file_put_contents($work . '/bin/curl', "#!/bin/sh\nfor url; do :; done\ncat '$work/'\"\${url%%:*}\" 2>/dev/null\n");
chmod($work . '/bin/curl', 0755);
putenv('PATH=' . $work . '/bin:' . getenv('PATH'));

/** What each method says about a node that sends these headers. */
$ask = static function (array $http, array $https = []) use ($work): array {
    foreach (['http' => $http, 'https' => $https] as $scheme => $lines) {
        file_put_contents("$work/$scheme", implode("\r\n", array_merge(['HTTP/1.1 401 Unauthorized'], $lines, ['', ''])));
    }
    $node = new CapabilitySsh();
    return [$node->supportsPinnedCapture('fog'), $node->supportsPoolArchive('fog')];
};

// ---- 1. Only the exact header counts. --------------------------------------
$capture = 'X-FOG-Capture-Pool: 1';
$archive = 'X-FOG-Archive-Pool: 1';
foreach ([
    'both headers' => [[$capture, $archive], [], [true, true]],
    'both headers, in lower case, as HTTP/2 sends them' => [[strtolower($capture), strtolower($archive)], [], [true, true]],
    'the headers over https only, and a redirect over http' => [['Location: https://node/'], [$capture, $archive], [true, true]],
    'the capture header only' => [[$capture], [$capture], [true, false]],
    'the archive header only' => [[$archive], [], [false, true]],
    'no header' => [['Content-Type: text/plain'], [], [false, false]],
    'the value 0' => [[$capture, 'X-FOG-Archive-Pool: 0'], [], [true, false]],
    'the value 11' => [[$capture, 'X-FOG-Archive-Pool: 11'], [], [true, false]],
    'no value' => [[$capture, 'X-FOG-Archive-Pool:'], [], [true, false]],
    'a longer name' => [[$capture, 'Not-X-FOG-Archive-Pool: 1'], [], [true, false]],
    'the header in the value of another one' => [[$capture, 'X-Note: X-FOG-Archive-Pool: 1'], [], [true, false]]
] as $label => [$http, $https, $want]) {
    $got = $ask($http, $https);
    $t->check("$label; got " . json_encode($got), $want === $got);
}
unlink($work . '/http');
unlink($work . '/https');
$t->check('a node that does not answer', false === (new CapabilitySsh())->supportsPoolArchive('fog'));
$t->check('the node asks itself, with no proxy, and no redirect is followed', [] === array_filter(
    CapabilitySsh::$commands,
    static function (string $command): bool {
        return 1 !== preg_match("#^printf '\\\\n'; curl -ksS --noproxy '\*' --max-time 4 -o /dev/null -D - 'https?://127\.0\.0\.1/fog/service/content\.php' #", $command);
    }
));

// ---- 2. The real content.php sends both headers. ---------------------------
mkdir($work . '/www/service', 0755, true);
mkdir($work . '/www/commons');
copy(dirname(__DIR__) . '/packages/web/service/content.php', $work . '/www/service/content.php');
// No FOG here: the request fails after the headers, as with no credential.
file_put_contents($work . '/www/commons/base.inc.php', "<?php\n");
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $work . '/www'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes
);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
    proc_close($server);
});
$sent = false;
for ($until = microtime(true) + 10; !is_array($sent) && microtime(true) < $until; usleep(50000)) {
    $sent = @get_headers("http://127.0.0.1:$port/service/content.php");
}
$t->check('content.php sends both headers; got ' . json_encode($sent), [] === array_diff([$capture, $archive], (array)$sent));
$t->check('and the main server accepts them', [true, true] === $ask((array)$sent));
$t->finish();
