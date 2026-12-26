<?php
/**
 * A service log name is a file name and never a path (#3924).
 *
 * Each service joins the name in its *LOGFILENAME setting to the log folder,
 * and most services run as root. A name such as ../../etc/cron.d/x moved the
 * log of a root process to any place on the server.
 *
 *  1. ServiceLog::fileName() takes a plain name and uses the default for any
 *     other value.
 *  2. Each service class is built with a bad and a good name in its setting.
 *     The log stays in the log folder, and a bad name is reported once, in
 *     the log the service does use.
 *  3. MulticastTask builds the udpcast log name from the same setting.
 *  4. service_lib.php runs in a child process with a bad name for the service
 *     master log, and with a file at the place the name points to.
 *  5. The Log Viewer looks for the file that the service writes.
 *  6. A source check: no class sets a log path without the helper, and every
 *     log name setting of the schema has a default.
 *
 * Needs no database and no root.
 *
 * Usage: php tests/service-log-names.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Service\FOGService;
use FOG\Service\MulticastTask;
use FOG\Util\ServiceLog;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/service-log-fixture.php';

FogTestHarness::boot('service-log-names');
$t = new FogChecks();
$root = dirname(__DIR__);
$web = $root . '/packages/web/src/';
$logDir = rtrim(FOG_LOG_DIR, '/') . '/';
$settings = [];
slfSettings(FogTestHarness::fakeDb(), $settings);

// ---- 1. The helper ---------------------------------------------------------
$t->check('there is one helper for the log name', class_exists(ServiceLog::class));
if ($t->failures) {
    $t->finish();
}
foreach (['fogscheduler.log', 'my log.log', 'a(b.log', 'a..b.log', '...', '.hidden', "\u{e9}t\u{e9}.log"] as $good) {
    $t->check(
        'a plain name is kept: ' . $good,
        $good === ServiceLog::fileName('SCHEDULERLOGFILENAME', $good)
    );
}
$bad = [
    '../x' => '../x',
    '/etc/x' => '/etc/x',
    'a folder' => 'sub/x.log',
    'a slash at the end' => 'x/',
    'a backslash' => 'sub\\x.log',
    'empty' => '',
    'no row' => null,
    'a dot' => '.',
    'two dots' => '..',
    'a line feed' => "x\n.log",
    'a null byte' => "x.log\0.txt",
    'an escape' => "\x1b[2Jx.log",
    'a delete' => "x\x7f.log",
];
foreach ($bad as $what => $value) {
    $t->check(
        'any other value gives the default name: ' . $what,
        'fogscheduler.log' === ServiceLog::fileName('SCHEDULERLOGFILENAME', $value)
    );
}
foreach (ServiceLog::DEFAULTS as $setting => $default) {
    $t->check(
        "$setting has a plain default, and the settings page checks a name with this end",
        ServiceLog::isFileName($default) && 1 === preg_match('/LOGFILENAME$/D', $setting)
    );
}

// ---- 2. The service classes ------------------------------------------------
// class => [its setting, its folder under the log folder]
$services = [
    'AgentReleaseSync' => ['AGENTRELEASESYNCLOGFILENAME', 'agentreleasesync/'],
    'FileDeleter' => ['FILEDELETEQUEUELOGFILENAME', ''],
    'ImageSize' => ['IMAGESIZELOGFILENAME', ''],
    'ImageVerify' => ['IMAGEVERIFYLOGFILENAME', ''],
    'MulticastManager' => ['MULTICASTLOGFILENAME', ''],
    'NetworkServiceRunner' => ['FOGNETSERVICESLOGFILENAME', ''],
    'PingHosts' => ['PINGHOSTLOGFILENAME', ''],
    'PluginRunner' => ['PLUGINRUNNERLOGFILENAME', 'plugins/'],
    'RetentionRunner' => ['RETENTIONRUNNERLOGFILENAME', 'retention/'],
    'SnapinHash' => ['SNAPINHASHLOGFILENAME', ''],
    'SyncReplicator' => ['SYNCREPLICATORLOGFILENAME', ''],
    'TaskScheduler' => ['SCHEDULERLOGFILENAME', ''],
    'WebhookSender' => ['WEBHOOKSENDERLOGFILENAME', 'webhooksender/'],
];
// service_lib.php reads the last one.
$covered = array_merge(array_column($services, 0), ['SERVICEMASTERLOGFILENAME']);
$t->check(
    'every default belongs to a class of this test, or to service_lib.php',
    [] === array_diff(array_keys(ServiceLog::DEFAULTS), $covered)
        && [] === array_diff($covered, array_keys(ServiceLog::DEFAULTS))
);
/**
 * Builds a service with a log name in its setting.
 *
 * @param string      $class   the class, without its namespace
 * @param string      $setting its log name setting
 * @param string|null $value   the stored value; null for no row
 *
 * @return string the log path that the service uses
 */
$build = static function ($class, $setting, $value) use (&$settings) {
    $settings = null === $value ? [] : [$setting => $value];
    $fqcn = 'FOG\\Service\\' . $class;
    FOGService::$log = '';
    new $fqcn();
    return (string)FogTestHarness::getStatic('FOGService', 'log');
};
foreach ($services as $class => list($setting, $sub)) {
    $default = $logDir . $sub . ServiceLog::DEFAULTS[$setting];
    foreach (['../../escape.log', '/etc/escape.log', "esc\nape.log", ''] as $value) {
        $got = $build($class, $setting, $value);
        $t->check(
            "$class logs to its default file for " . json_encode($value) . ": $got",
            $default === $got
        );
    }
    $t->check(
        "$class says once, in that log, that the name is not used",
        1 === substr_count((string)@file_get_contents($default), $setting)
    );
    $got = $build($class, $setting, 'mine.log');
    $t->check(
        "$class uses a plain name and says nothing: $got",
        $logDir . $sub . 'mine.log' === $got && !file_exists($got)
    );
}

// ---- 3. The udpcast log ----------------------------------------------------
$udpcast = static function ($value) use (&$settings) {
    $settings = ['MULTICASTLOGFILENAME' => $value];
    $task = (new \ReflectionClass(MulticastTask::class))->newInstanceWithoutConstructor();
    $id = new \ReflectionProperty(MulticastTask::class, '_intID');
    if (PHP_VERSION_ID < 80100) {
        $id->setAccessible(true);
    }
    $id->setValue($task, 7);
    return $task->getUDPCastLogFile();
};
$t->check(
    'the udpcast log of a bad name is beside the default multicast log',
    $logDir . 'multicast.log.udpcast.7' === $udpcast('../../escape.log')
);
$t->check(
    'and a plain name is used for it',
    $logDir . 'mc.log.udpcast.7' === $udpcast('mc.log')
);

// ---- 4. The service master log ----------------------------------------------
$tmp = dirname(FOG_CACHE_DIR) . '/master';
mkdir($tmp . '/log', 0700, true);
touch($tmp . '/outside.log');
touch($tmp . '/log/servicemaster.log');
list($status, $out) = slfMaster($tmp, '../outside.log');
$text = (string)file_get_contents($tmp . '/log/servicemaster.log');
$t->check(
    "service_lib.php does not write outside the log folder ($status $out)",
    0 === $status && '' === file_get_contents($tmp . '/outside.log')
);
$t->check(
    'it writes to servicemaster.log, and says that the name is not used',
    false !== strpos($text, 'the message')
        && false !== strpos($text, 'the error')
        && 1 === substr_count($text, 'SERVICEMASTERLOGFILENAME')
);
touch($tmp . '/log/mine.log');
list($status, $out) = slfMaster($tmp, 'mine.log');
$text = (string)file_get_contents($tmp . '/log/mine.log');
$t->check(
    "a plain name of a file that exists is used, with no complaint ($status $out)",
    0 === $status && false !== strpos($text, 'the message')
        && false !== strpos($text, 'the error')
        && false === strpos($text, 'SERVICEMASTERLOGFILENAME')
);

// ---- 5. The Log Viewer -----------------------------------------------------
$viewer = 'FOG\\Pages\\LogViewerManagement';
$found = (new \ReflectionClass($viewer))->hasMethod('_serviceLog');
if ($t->check('the Log Viewer finds a log by its setting', $found)) {
    $files = ['/var/log/fog/fogscheduler.log', '/var/log/fog/a(b.log', '/var/log/fog/pinghost.log'];
    $finds = static function ($value) use (&$settings, $viewer, $files) {
        $settings = ['SCHEDULERLOGFILENAME' => $value];
        return FogTestHarness::callStatic($viewer, '_serviceLog', [$files, 'SCHEDULERLOGFILENAME']);
    };
    $t->check('it lists the default log for a bad name', $files[0] === $finds('../x'));
    $t->check('and for an empty name', $files[0] === $finds(''));
    $t->check('a plain name is not a pattern', $files[1] === $finds('a(b.log'));
    $t->check('a log that is not there is not listed', null === $finds('other.log'));
}

// ---- 6. The source ---------------------------------------------------------
$direct = [];
foreach (glob($web . 'Service/*.php') as $file) {
    $src = (string)file_get_contents($file);
    // Not a service: its own private $log is not FOGService::$log.
    if (1 === preg_match('/^\s*private static \$log;/m', $src)) {
        $src = preg_replace('/self::\$log\s*=/', '', $src);
    }
    preg_match_all('/(?:static|self)::\$log\s*=\s*([^;]*);/', $src, $m);
    foreach ($m[1] as $value) {
        if (0 !== strpos($value, 'self::serviceLogFile(')) {
            $direct[] = basename($file) . ': ' . $value;
        }
    }
    // A class that reads a log name hands it to the helper.
    if (false !== strpos($src, 'LOGFILENAME\'') && false === strpos($src, 'self::serviceLogFile(')) {
        $direct[] = basename($file) . ' reads a log name and does not use the helper';
    }
}
$t->check('no service joins a log name to a folder: ' . implode('; ', $direct), [] === $direct);
$lib = (string)file_get_contents($root . '/packages/service/lib/service_lib.php');
$t->check(
    'service_lib.php reads the master log name once, for the helper',
    1 === substr_count($lib, "getSetting('SERVICEMASTERLOGFILENAME')")
        && 1 === substr_count($lib, "ServiceLog::fileName('SERVICEMASTERLOGFILENAME'")
);
preg_match_all(
    "/\\('([A-Z]+LOGFILENAME)'/",
    (string)file_get_contents($root . '/packages/web/commons/schema.php'),
    $m
);
// Two services are gone, and later steps delete their settings (#2336).
$known = array_merge(
    array_keys(ServiceLog::DEFAULTS),
    ['IMAGEREPLICATORLOGFILENAME', 'SNAPINREPLICATORLOGFILENAME']
);
$t->check(
    'every log name setting of the schema has a default: '
        . implode(', ', array_diff($m[1], $known)),
    count($m[1]) > 10 && [] === array_diff($m[1], $known)
);

$t->finish();
