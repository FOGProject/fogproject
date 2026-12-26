<?php
/**
 * Root does not follow a link that another account put in a log folder (#3924).
 *
 * The web user owns log/web and log/faults. The daemons that run as root
 * appended to files there, so a symbolic link with the right name sent root's
 * lines to any file on the server. Each link here points to a victim file,
 * and the victim must stay as it was:
 *
 *  1. FOGBase::logFault(), the daily error log and the hook log: the lines
 *     land in root-faults/ and root-web/, which belong to root.
 *  2. ServiceLog::append(): a link, a folder of another account, a link to a
 *     file that does not exist, a pipe, and a path through a missing folder.
 *  3. A service log that is a link: no line, one report, and a child process
 *     does not write its stderr there. A transfer that runs as the FTP
 *     account does not start with a log that is a link.
 *  4. The service master log of service_lib.php.
 *  5. What stays: a normal log is appended to and rotated, a log of another
 *     account in a folder of root is appended to, and the Log Viewer lists
 *     the folder of root's faults, but not the web logs.
 *
 * The cases run as root, or in `unshare --map-root-user --map-auto`. Without
 * either, the cases that need two accounts print SKIP, and the rest run.
 *
 * Usage: php tests/service-log-links.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Base\Hook;
use FOG\Service\FOGService;
use FOG\Util\FOGLogPaths;
use FOG\Util\ServiceLog;

require_once __DIR__ . '/lib/foreign-owner.php';
fogForeignOwnerReexec($argv);
require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/service-log-fixture.php';

FogTestHarness::boot('service-log-links');
$t = new FogChecks();
$log = rtrim(FOG_LOG_DIR, '/');
$tmp = dirname($log);
$phpLog = $tmp . '/php-errors';
ini_set('log_errors', '1');
ini_set('error_log', $phpLog);

$settings = ['FOG_LOG_ERROR' => '1', 'SERVICE_LOG_SIZE' => '200'];
slfSettings(FogTestHarness::fakeDb(), $settings);

/** A service whose protected parts the cases call. */
class SllService extends FOGService
{
    public function __construct()
    {
    }
    public static function write($string, $path)
    {
        self::wlog($string, $path);
    }
}
/** A hook with a short name for its log file. */
class SllHook extends Hook
{
}

$victims = 0;
/**
 * Makes a file that no log line may reach, and a link to it.
 *
 * @param string $link the path of the link
 *
 * @return string the victim's path
 */
$plant = static function ($link) use ($tmp, &$victims) {
    $victim = $tmp . '/victim-' . ++$victims;
    file_put_contents($victim, "keep\n");
    symlink($victim, $link);
    return $victim;
};
$kept = static function ($victim) {
    return "keep\n" === file_get_contents($victim);
};
$text = static function ($path) {
    return is_file($path) ? (string)file_get_contents($path) : '';
};

$t->check('there is one way to append to a log', class_exists(ServiceLog::class));

// ---- 1. The folders that the web user owns ----------------------------------
$foreign = 0 === posix_geteuid();
foreach (['web', 'faults'] as $dir) {
    mkdir("$log/$dir", 0750);
    mkdir("$log/root-$dir", 0750);
}
$day = FOGBase::niceDate()->format('d-m-Y');
$planted = [
    'logFault()' => [$plant("$log/faults/faults-service.log"), "$log/root-faults/faults-service.log", 'a lost write'],
    'the daily error log' => [$plant("$log/web/error_log_$day.log"), "$log/root-web/error_log_$day.log", 'a bad thing'],
    'a hook log' => [$plant("$log/web/hooks-SllHook.log"), "$log/root-web/hooks-SllHook.log", 'a hook line'],
];
foreach (['web', 'faults'] as $dir) {
    $foreign = $foreign && fogChownForeign("$log/$dir");
}
if ($foreign) {
    FogTestHarness::setStatic('FOGBase', 'mySchema', FOG_SCHEMA);
    FogTestHarness::setStatic('FOGBase', '_schemaCurrent', true);
    FogTestHarness::setStatic('FOGBase', 'service', true);
    FOGBase::logFault('a lost write');
    FogTestHarness::callStatic('FOGBase', 'error', ['a bad thing', []]);
    ob_start();
    SllHook::log('a hook line', 1, 1, 0, new SllHook());
    ob_end_clean();
    foreach ($planted as $what => list($victim, $own, $line)) {
        $t->check("$what: root does not follow a link of the web user", $kept($victim));
        $t->check("$what: the line is in root's own folder", false !== strpos($text($own), $line));
    }
} else {
    echo "SKIP the folders of another account: needs root or unshare --map-auto\n";
}
if ($t->failures && !class_exists(ServiceLog::class)) {
    $t->finish();
}

// ---- 2. append() -------------------------------------------------------------
$victim = $plant("$log/link.log");
$t->check('append() refuses a link', !ServiceLog::append("$log/link.log", 'x') && $kept($victim));
symlink("$tmp/not-there", "$log/dangling.log");
$t->check(
    'append() makes no file through a link to nothing',
    !ServiceLog::append("$log/dangling.log", 'x') && !file_exists("$tmp/not-there")
);
posix_mkfifo("$log/pipe.log", 0600);
$t->check('append() refuses a pipe, and does not wait on it', !ServiceLog::append("$log/pipe.log", 'x'));
$t->check(
    'append() refuses a path through a folder that is not there',
    !ServiceLog::append("$log/none/../../outside.log", 'x') && !file_exists("$tmp/outside.log")
);
if ($foreign) {
    $t->check(
        'append() as root makes no file in a folder of another account',
        !ServiceLog::append("$log/web/new.log", 'x') && !file_exists("$log/web/new.log")
    );
}

// ---- 3. A service log that is a link ------------------------------------------
$victim = $plant("$log/service.log");
SllService::write("one\n", "$log/service.log");
SllService::write("two\n", "$log/service.log");
$t->check('a service does not write through a link', $kept($victim));
$t->check(
    'it reports the log once',
    1 === substr_count($text($phpLog), "$log/service.log is not written")
);
$service = new SllService();
FOGService::$log = "$log/service.log";
$ran = $service->startTasking(['/bin/sh', '-c', 'echo spill >&2; touch ' . escapeshellarg("$tmp/ran")], "$log/transfer.log");
proc_close($service->procRef[0]);
$t->check('the stderr of a child does not go through a link', $kept($victim));
$t->check('and the child still runs', true === $ran && file_exists("$tmp/ran"));
$victim = $plant("$log/account.log");
$ran = $service->startTasking(
    ['/bin/true'],
    "$log/account.log",
    1,
    false,
    false,
    ['uid' => posix_geteuid(), 'gid' => posix_getegid()]
);
$t->check('a transfer as the account does not start with a link for its log', false === $ran && $kept($victim));
if ($foreign) {
    // A log folder that root does not own, such as one on NFS with root
    // squash: the transfer goes on, and root changes no owner there.
    file_put_contents("$log/web/transfer.log", '');
    $ran = $service->startTasking(
        ['/bin/sh', '-c', 'touch ' . escapeshellarg("$tmp/ran-foreign")],
        "$log/web/transfer.log",
        2,
        false,
        false,
        ['uid' => fileowner("$log/web"), 'gid' => filegroup("$log/web")]
    );
    if ($ran) {
        proc_close($service->procRef[2]);
    }
    $t->check(
        'a transfer starts when the log folder belongs to another account',
        true === $ran && file_exists("$tmp/ran-foreign")
    );
    clearstatcache();
    $t->check('and root gives no file away there', 0 === fileowner("$log/web/transfer.log"));
}
mkdir("$log/afolder");
file_put_contents("$log/afolder/big", str_repeat('x', 500));
SllService::write("one\n", "$log/afolder");
$t->check(
    'a log name that is a folder does not rotate the folder',
    is_file("$log/afolder/big") && !file_exists("$log/afolder.1")
);

// ---- 4. The service master log ------------------------------------------------
$master = $tmp . '/master';
mkdir($master . '/log', 0700, true);
$early = $plant($master . '/log/servicemaster.log');
$late = $tmp . '/victim-late';
file_put_contents($late, "keep\n");
touch($master . '/log/late.log');
foreach ([
    'that was there at the start' => [$early, slfMaster($master, 'servicemaster.log')],
    'that came after the start' => [$late, slfMaster($master, 'late.log', $late)],
] as $when => list($victim, list($status, $out))) {
    $t->check("the service master log is not written through a link $when ($status)", 0 === $status && $kept($victim));
    $t->check(
        "$when: its lines go to stderr, which is the journal",
        false !== strpos($out, 'the message') && false !== strpos($out, 'the error')
    );
    $t->check(
        "$when: no line says that the log is the file it refused",
        false === strpos($out, 'The log is ' . $master)
    );
}

// ---- 5. What stays --------------------------------------------------------------
$normal = "$log/normal.log";
SllService::write("first\n", $normal);
SllService::write("second\n", $normal);
$t->check(
    'a normal log is appended to',
    1 === preg_match('/^\[[^]]+\] first\n\[[^]]+\] second\n$/', $text($normal))
);
SllService::write(str_repeat('x', 200) . "\n", $normal);
SllService::write("after\n", $normal);
$t->check(
    'and rotated at its size limit',
    false !== strpos($text("$normal.1"), 'first')
        && 1 === preg_match('/^\[[^]]+\] after\n$/', $text($normal))
);
if ($foreign) {
    file_put_contents("$log/theirs.log", "old\n");
    fogChownForeign("$log/theirs.log");
    $t->check(
        "a log that belongs to another account, in a folder of root, is written and keeps its owner",
        ServiceLog::append("$log/theirs.log", "new\n")
            && "old\nnew\n" === $text("$log/theirs.log")
            && 0 !== fileowner("$log/theirs.log")
    );
}
foreach ([FOGLogPaths::directories(), FOGLogPaths::readable()] as $dirs) {
    $dirs = array_map('basename', $dirs);
    $t->check(
        "the Log Viewer lists and opens root's faults beside the others, and no web log",
        in_array('root-faults', $dirs, true) && in_array('faults', $dirs, true)
            && !in_array('root-web', $dirs, true) && !in_array('web', $dirs, true)
    );
}

$t->finish();
