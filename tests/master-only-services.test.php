<?php
/**
 * The services that write or read what only the main server owns do nothing on
 * a storage node install (#2998, #2999, ADR 0063).
 *
 * Source pins: each master-only class sets FOGService::$masterOnly. Behavior,
 * in a child process for each install type (the account the config names is
 * a constant, so one process holds one type):
 *   - isMainServer() is false on a node install and true on the main server;
 *   - the real run() of a master-only class holds a node install idle before
 *     serviceStart() and serviceRun(), and runs a main server install through;
 *   - the boot file probe and the remote image pass do nothing on a node.
 *
 * Usage: php tests/master-only-services.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$mode = $argv[1] ?? '';
if ('main' === $mode || 'node' === $mode) {
    define('DATABASE_USERNAME', 'node' === $mode ? 'fogstorage' : 'fog');
    require __DIR__ . '/lib/fog-test-harness.php';
    FogTestHarness::boot('master-only-' . $mode);
    FogTestHarness::fakeDb();
    $logFile = (string)tempnam(sys_get_temp_dir(), 'fog-mo-log-');
    register_shutdown_function(static function () use ($logFile) {
        @unlink($logFile);
    });

    /**
     * A master-only daemon with the start-up steps replaced by markers.
     */
    class MasterOnlyProbeService extends \FOG\Service\FOGService
    {
        protected static $masterOnly = true;
        public function __construct()
        {
            static::$log = $GLOBALS['logFile'];
        }
        public function getBanner()
        {
        }
        public function waitInterfaceReady()
        {
        }
        public function waitDbReady()
        {
        }
        public function serviceStart()
        {
            echo "STARTED\n";
        }
        public function serviceRun()
        {
            echo "RAN\n";
            exit(0);
        }
    }
    echo 'HERE=' . (\FOG\Service\FOGService::isMainServer() ? '1' : '0') . "\n";
    $probe = \FOG\Service\BootFileProbe::probe(static function ($m) {
    });
    // The fake database has no scope that serves boot files, so the main
    // server is idle too; only the text names the install type.
    echo 'PROBE_IDLE=' . (false !== strpos($probe['idle'], 'main server only') ? '1' : '0') . "\n";
    $pull = new class extends \FOG\Service\ImagePull {
        public $stub;
        public function __construct()
        {
        }
        protected function remote(): \FOG\Service\RemotePull
        {
            return $this->stub;
        }
        public function keep()
        {
            return $this->remoteKeep('/images');
        }
    };
    $pull->stub = new class extends \FOG\Service\RemotePull {
        public function __construct()
        {
        }
        public function keepIds(string $root): array
        {
            return [7];
        }
    };
    echo 'KEEP=' . implode(',', $pull->keep()) . "\n";
    // The probe service ends this child with its own exit(0), as in
    // production; the parent reads that code. It is not a test verdict.
    FogTestHarness::markVerdict();
    (new MasterOnlyProbeService())->run();
    exit(0);
}

$root = dirname(__DIR__);
$fails = [];
$run = static function (string $mode) {
    $out = [];
    // The node child holds idle by design; the clock ends it.
    exec('timeout 10 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $mode . ' 2>&1', $out, $code);
    return implode("\n", $out) . "\nEXIT=" . $code . "\n";
};

// Source pins.
foreach ([
    'WebhookSender' => 'Service/WebhookSender.php',
    'PluginRunner' => 'Service/PluginRunner.php',
    'RetentionRunner' => 'Service/RetentionRunner.php',
    'NetworkServiceRunner' => 'Service/NetworkServiceRunner.php',
    'FileDeleter' => 'Service/FileDeleter.php',
    'PingHosts' => 'Service/PingHosts.php',
    'FOGItemScanner (ImageSize, SnapinHash)' => 'Service/FOGItemScanner.php',
] as $name => $file) {
    $src = (string)file_get_contents($root . '/packages/web/src/' . $file);
    if (!preg_match('#protected static \$masterOnly = true;#', $src)) {
        $fails[] = "$name does not set \$masterOnly";
    }
}
foreach (['ImageSize', 'SnapinHash'] as $name) {
    $src = (string)file_get_contents($root . '/packages/web/src/Service/' . $name . '.php');
    if (!preg_match('#class ' . $name . ' extends FOGItemScanner#', $src)) {
        $fails[] = "$name no longer extends FOGItemScanner, so it needs its own \$masterOnly";
    }
}

$main = $run('main');
$node = $run('node');
foreach ([
    'HERE=1' => 'isMainServer() is true on the main server',
    'PROBE_IDLE=0' => 'the boot file probe is not idle on the main server',
    'KEEP=7' => 'the remote image pass keeps its staged files on the main server',
    'STARTED' => 'a master-only daemon starts on the main server',
    'RAN' => 'a master-only daemon runs on the main server',
] as $needle => $why) {
    if (false === strpos($main, $needle)) {
        $fails[] = "main: $why\n" . $main;
    }
}
foreach ([
    'HERE=0' => 'isMainServer() is false on a node install',
    'PROBE_IDLE=1' => 'the boot file probe writes on a node install',
    'KEEP=' . "\n" => 'the remote image pass reads remote servers on a node install',
] as $needle => $why) {
    if (false === strpos($node, $needle)) {
        $fails[] = "node: $why\n" . $node;
    }
}
foreach (['STARTED', 'RAN'] as $bad) {
    if (false !== strpos($node, $bad)) {
        $fails[] = "node: a master-only daemon reached $bad";
    }
}
if (false === strpos($node, 'EXIT=124')) {
    $fails[] = 'node: the daemon did not hold idle until the clock ended it';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: master-only services run on the main server and hold idle on a storage node install\n";
exit(0);
