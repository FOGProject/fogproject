<?php
/**
 * A daemon child must never use the supervisor's database connection.
 *
 * Service_persist() forks a child, and forks a replacement each time the
 * child exits (#917). The supervisor connects to MySQL while it boots, before
 * the first fork. Each child used to inherit that one socket. A child that
 * died in the middle of a result left unread packets on it, and the next
 * child read them as replies to its own queries: "Packets out of order",
 * prepare() returned false, and every setting read came back empty (#1930).
 * A child that exited cleanly sent COM_QUIT on it instead.
 *
 * So the supervisor closes its connection before every fork, and each child
 * opens its own. This runs the REAL Service_persist() against stub DB
 * classes that record who called them, and checks both halves for two
 * consecutive children. No root and no database.
 *
 * It also checks that the supervisor does not keep a connection while it
 * waits on a child. Its "forked child" log line reopens one (GH-1994); held
 * for the child's whole life, that was one idle connection per daemon on
 * every FOG server, storage nodes included (forum topic 18345).
 *
 * Usage: php tests/service-fork-fresh-db-link.test.php [repo-root]
 * Exit status 0 = pass, 1 = fail.
 */

if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
    fwrite(STDERR, "SKIP: pcntl/posix unavailable\n");
    exit(0);
}

$root = $argv[1] ?? dirname(__DIR__);
require_once __DIR__ . '/lib/service-log-fixture.php';
$tmp = sys_get_temp_dir() . '/fog-service-fork-' . getmypid();
@mkdir($tmp . '/commons', 0700, true);
$events = $tmp . '/events';
touch($tmp . '/servicemaster.log');

// The stub boot: just enough of FOGCore for service_lib.php, plus DB
// classes that record each call with the caller's pid. record() also keeps
// each process's last call in memory. A child inherits that memory, so it
// reads the supervisor's state at the fork itself, with no timing involved.
file_put_contents($tmp . '/commons/base.inc.php', '<?php
namespace FOG\Base {
    class FOGCore {
        public static $pluginsUnread = false;
        public static function getSetting($key) {
            return [
                "SERVICE_LOG_PATH" => ' . var_export($tmp, true) . ',
                "SERVICEMASTERLOGFILENAME" => "servicemaster.log",
                "SERVICESLEEPTIME" => 1,
            ][$key] ?? "";
        }
        public static function formatTime($t, $f = false) { return $t; }
    }
}
namespace FOG\Db {
    function record($what) {
        $GLOBALS["fogTestLastCall"][getmypid()] = $what;
        file_put_contents(' . var_export($events, true) . ',
            $what . " " . getmypid() . "\n", FILE_APPEND);
    }
    class PDODB {
        public static function disconnect() { record("disconnect"); }
    }
    class DatabaseManager {
        public static function getLink() { record("connect"); }
    }
}
namespace FOG\Items {
    // A service asks at its start which plugins root did not approve (#3928).
    class Plugin {
        public static function approvalNotices() { return []; }
    }
}
namespace {
    // The real boot autoloads these two; service_lib.php names its log and
    // writes to it with them.
    require ' . var_export($root . '/packages/web/src/Util/SyncPathRules.php', true) . ';
    require ' . var_export($root . '/packages/web/src/Util/ServiceLog.php', true) . ';
}
');

// The daemon: two children. The first exits, so the supervisor forks a
// replacement; the second stops the supervisor.
$daemon = $tmp . '/daemon.php';
file_put_contents($daemon, '<?php
define("WEBROOT", ' . var_export($tmp, true) . ');
define("DS", "/");
define("FOG_LOG_DIR", ' . var_export($tmp, true) . ');
require ' . var_export(slfLibrary($tmp), true) . ';
Service_persist("ForkTest");
$sup = (string)posix_getppid();
// The last database call the supervisor made before it forked this child,
// from the inherited memory. The post-fork disconnect cannot stand in for it.
\FOG\Db\record("atfork:" . ($GLOBALS["fogTestLastCall"][(int)$sup] ?? "none"));
// Let the supervisor log the fork and settle into its wait: poll, for at
// most 5 s, until it has logged this fork and its last database call is a
// disconnect. The unfixed supervisor never gets there, so the bound is what
// turns that red. Wait for the log line first (#2567): the disconnect just
// before the fork is also a last call, until the "forked child" line
// reconnects, and under load the child could record itself in that window.
$forked = "forked child process (" . getmypid() . ")";
for ($i = 0; $i < 50; $i++) {
    $logged = false !== strpos((string)file_get_contents(' . var_export($tmp . '/servicemaster.log', true) . '), $forked);
    $calls = preg_grep("/^(connect|disconnect) $sup\$/", file(' . var_export($events, true) . ', FILE_IGNORE_NEW_LINES) ?: []);
    if ($logged && "disconnect $sup" === end($calls)) {
        break;
    }
    usleep(100000);
}
\FOG\Db\record("child");
if (substr_count(file_get_contents(' . var_export($events, true) . '), "child") > 1) {
    posix_kill(posix_getppid(), SIGTERM);
}
exit(0);
');

$out = [];
exec(
    'timeout 30 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($daemon)
    . ' 2>&1',
    $out
);

$failures = [];
$lines = is_file($events)
    ? file($events, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
    : [];
$log = array_map(function ($l) {
    return explode(' ', $l);
}, $lines);
$children = array_values(array_filter($log, function ($e) {
    return 'child' === $e[0];
}));
if (count($children) < 2) {
    $failures[] = 'expected two children, saw ' . count($children)
        . '; daemon output: ' . implode(' | ', $out);
}
foreach ($children as $n => $child) {
    $pid = $child[1];
    $at = array_search($child, $log, true);
    $before = array_slice($log, 0, $at);
    // The supervisor's own disconnect must come before this child exists:
    // its last call at the fork is a disconnect. Counting disconnects in the
    // file let the post-fork one stand in for it (#2567).
    if (!in_array(['atfork:disconnect', $pid], $log, true)) {
        $failures[] = 'child ' . ($n + 1) . " ($pid) was forked while the"
            . ' supervisor still held its database connection';
    }
    // While this child runs, the supervisor's last database call must be a
    // disconnect: it waits for the child's whole life.
    // The supervisor's calls: any pid that never recorded "child".
    $supervisorCalls = array_values(array_filter($before, function ($e) use ($log) {
        return in_array($e[0], ['connect', 'disconnect'], true)
            && !in_array(['child', $e[1]], $log, true);
    }));
    $lastCall = end($supervisorCalls);
    if (!$lastCall || 'disconnect' !== $lastCall[0]) {
        $failures[] = 'the supervisor held a database connection while child '
            . ($n + 1) . " ($pid) ran";
    }
    if (!in_array(['connect', $pid], $before, true)) {
        $failures[] = 'child ' . ($n + 1) . " ($pid) did not open its own"
            . ' database connection';
    }
}

array_map('unlink', glob($tmp . '/commons/*') ?: []);
array_map('unlink', glob($tmp . '/*.*') ?: []);
@unlink($events);
@rmdir($tmp . '/commons');
@rmdir($tmp);

if ($failures) {
    foreach ($failures as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "OK: each daemon child opens its own database connection\n";
exit(0);
