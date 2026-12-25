<?php
/**
 * Route::bandwidth() reads only an interface /sys/class/net lists (#2685).
 *
 * The route is unauthenticated and takes the device name from the URL. The
 * old check was a character pattern, /^[a-zA-Z0-9._-]+$/, which let '.' and
 * '..' through: '..' read /sys/class/net/../statistics/tx_bytes. Any other
 * unknown name read files that do not exist and logged a warning. Now the
 * name must be an entry of the directory, as status/bandwidth.php requires.
 *
 * bandwidth() echoes and exits, so each case runs in a child process against
 * a fixture directory that stands in for /sys/class/net.
 *
 * Usage: php tests/bandwidth-device-allowlist.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';

if ('1' === (string)getenv('BWA_CHILD')) {
    FogTestHarness::boot('bandwidth-device-allowlist');
    $net = new \ReflectionProperty('FOG\Router\RouteSystem', '_sysClassNet');
    $net->setAccessible(true);
    $net->setValue(null, (string)getenv('BWA_NET'));
    // Route::bandwidth() ends this child with its own exit; that is the
    // child's expected end, not a test verdict.
    FogTestHarness::markVerdict();
    Route::bandwidth((string)getenv('BWA_DEV'));
    exit(0);
}

// Fixture: one interface with counters, and a statistics directory one
// level up that '..' would reach.
$root = tempnam(sys_get_temp_dir(), 'fog-bwa-');
unlink($root);
$net = $root . '/net';
foreach (['/net/eth0/statistics', '/statistics'] as $dir) {
    mkdir($root . $dir, 0700, true);
}
foreach (['tx_bytes', 'rx_bytes'] as $file) {
    file_put_contents("$net/eth0/statistics/$file", "1000\n");
    file_put_contents("$root/statistics/$file", "1000\n");
}

/**
 * Run bandwidth() for one device name in a child process.
 *
 * @param string $net The stand-in for /sys/class/net.
 * @param string $dev The device name from the URL.
 *
 * @return array [decoded JSON or null, stderr text]
 */
function bwaRun($net, $dev)
{
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'bwa-err-');
    $proc = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        array_merge(
            getenv(),
            ['BWA_CHILD' => '1', 'BWA_NET' => $net, 'BWA_DEV' => $dev]
        )
    );
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $start = strpos($out, '{');
    $json = false === $start ? null : json_decode(substr($out, $start), true);
    return [$json, $err];
}

$fails = [];
$check = function ($label, $ok) use (&$fails) {
    if (!$ok) {
        $fails[] = $label;
    }
};

[$known, $knownErr] = bwaRun($net, 'eth0');
$check('a listed interface is read', 'eth0' === ($known['dev'] ?? null));
$check('a listed interface logs no warning', false === stripos($knownErr, 'warning'));

foreach (['..', '.', 'nosuch0', '../net/eth0', ''] as $dev) {
    [$got, $err] = bwaRun($net, $dev);
    $check(
        "'$dev' is answered as an unknown device",
        is_array($got) && 'eth0' !== ($got['dev'] ?? null)
            && 0 === ($got['rx'] ?? null) && 0 === ($got['tx'] ?? null)
            && $dev !== ($got['dev'] ?? null)
    );
    $check("'$dev' logs no warning", false === stripos($err, 'warning'));
}

foreach (['/net/eth0/statistics/tx_bytes', '/net/eth0/statistics/rx_bytes',
    '/statistics/tx_bytes', '/statistics/rx_bytes'] as $file) {
    @unlink($root . $file);
}
foreach (['/net/eth0/statistics', '/net/eth0', '/net', '/statistics', ''] as $dir) {
    @rmdir($root . $dir);
}

if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    FogTestHarness::verdict(1);
}
echo "OK: bandwidth() reads only an interface /sys/class/net lists\n";
FogTestHarness::verdict(0);
