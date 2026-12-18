<?php
/**
 * PDODB falls back from `<db>_node` to `<db>` when `<db>_node` is not usable
 * yet (error 1049 or 1044), and says so once (#2998, ADR 0063).
 *
 * Each case runs the real PDODB connect in a child process, because the
 * connection settings are constants. The cases:
 *  - missing, as root: `<db>_node` does not exist (error 1049). The link
 *    ends on `<db>`, and a second connect in the same process adds no second
 *    log line.
 *  - missing, as the storage account of an older main server (SELECT on
 *    `<db>` only): MySQL answers 1044, not 1049, for a database the account
 *    has no right on. The link ends on `<db>`.
 *  - denied: `<db>_node` exists and the account has no right on it yet. The
 *    link ends on `<db>`, while that grant lasts.
 *  - empty: granted, but `<db>_node` holds no view. The link ends on `<db>`.
 *  - views: `<db>_node` holds a view. The link stays on `<db>_node`.
 *  - revoked: the account holds no right on either database. The link does
 *    not end on `<db>`: the fall back hides nothing once `<db>` is revoked.
 *
 * Needs FOG_TEST_DSN and an account that may create databases and users. A
 * run without it prints SKIP. FOG_TEST_SERIAL: it creates a user on the
 * server, named with the process id.
 *
 * Usage: php tests/pdodb-node-fallback-db.test.php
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

$case = $argv[1] ?? '';
if (in_array($case, ['missing', 'denied', 'empty', 'views', 'revoked'], true)) {
    // The child. Its constants name the database, the account and the log.
    $log = (string)getenv('FALLBACK_LOG');
    ini_set('error_log', $log);
    ini_set('log_errors', '1');
    define('DATABASE_TYPE', 'mysql');
    $server = (string)getenv('FALLBACK_HOST');
    define('DATABASE_HOST', $server);
    define('DATABASE_USERNAME', (string)getenv('FALLBACK_USER'));
    define('DATABASE_PASSWORD', (string)getenv('FALLBACK_PASS'));
    define('DATABASE_NAME', (string)getenv('FALLBACK_DB') . '_node');
    require __DIR__ . '/lib/fog-test-harness.php';
    FogTestHarness::boot('pdodb-node-fallback-' . $case);
    $name = new \ReflectionProperty(FOG\Db\PDODB::class, '_dbName');
    $link = new \ReflectionProperty(FOG\Db\PDODB::class, '_link');
    if (PHP_VERSION_ID < 80100) {
        $name->setAccessible(true);
        $link->setAccessible(true);
    }
    // Held: a discarded PDODB disconnects in its destructor.
    $keep = new FOG\Db\PDODB();
    $first = $name->getValue();
    $linked = $link->getValue();
    $current = $linked ? (string)$linked->query('SELECT DATABASE()')->fetchColumn() : '';
    echo 'DB=' . $current . "\n";
    echo 'NAME=' . (string)$first . "\n";
    echo 'LOGGED=' . (FOG\Db\PDODB::nodeFallbackLogged() ? '1' : '0') . "\n";
    // A second connect in this process.
    $link->setValue(null, false);
    $name->setValue(null, DATABASE_NAME);
    $again = new FOG\Db\PDODB();
    // This child reports to the parent below, which decides pass or fail.
    FogTestHarness::verdict(0);
}

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP PDODB node fallback: FOG_TEST_DSN not set\n";
    exit(0);
}
$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$dsn = (string)getenv('FOG_TEST_DSN');
$host = (string)preg_replace('/^mysql:/', '', rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', $dsn), ';'));
$host = (string)preg_replace('/;?port=[0-9]+/', '', $host);
$host = (string)preg_replace('/^host=/', '', $host);
$port = preg_match('/port=([0-9]+)/', $dsn, $pm) ? $pm[1] : '3306';
$admin = new \PDO(
    rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', $dsn), ';'),
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$db = 'fog_pdodb_fb_' . getmypid();
$limited = 'fogfb_' . getmypid();
$limitedPass = 'fb' . getmypid();
$creator = getmypid();
$logFile = (string)tempnam(sys_get_temp_dir(), 'fog-pdodb-fb-');
register_shutdown_function(static function () use ($admin, $db, $limited, $creator, $logFile) {
    if (getmypid() === $creator) {
        $admin->exec("DROP DATABASE IF EXISTS `$db`");
        $admin->exec("DROP DATABASE IF EXISTS `{$db}_node`");
        $admin->exec("DROP USER IF EXISTS '$limited'@'%'");
        $admin->exec("DROP USER IF EXISTS '{$limited}r'@'%'");
        @unlink($logFile);
    }
});
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("DROP DATABASE IF EXISTS `{$db}_node`");
$admin->exec("CREATE DATABASE `$db`");
$admin->exec("DROP USER IF EXISTS '$limited'@'%'");
$admin->exec("CREATE USER '$limited'@'%' IDENTIFIED BY '$limitedPass'");
$admin->exec("GRANT SELECT ON `$db`.* TO '$limited'@'%'");
// An account with no right anywhere: the storage account after the revoke.
$admin->exec("DROP USER IF EXISTS '{$limited}r'@'%'");
$admin->exec("CREATE USER '{$limited}r'@'%' IDENTIFIED BY '$limitedPass'");

$fails = [];
$run = static function (string $case, string $account, string $accountPass) use ($host, $port, $db, $logFile): array {
    $log = $logFile;
    file_put_contents($log, '');
    $env = [
        'FALLBACK_LOG' => $log,
        'FALLBACK_HOST' => $host . ';port=' . $port,
        'FALLBACK_USER' => $account,
        'FALLBACK_PASS' => $accountPass,
        'FALLBACK_DB' => $db,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $proc = proc_open(
        [PHP_BINARY, __FILE__, $case],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    return [$out, (string)file_get_contents($log)];
};

// missing: the node database does not exist.
list($out, $log) = $run('missing', $user, $pass);
if (false === strpos($out, 'DB=' . $db . "\n")) {
    $fails[] = "missing: the link did not fall back to the main database:\n$out\n$log";
}
if (false === strpos($out, "LOGGED=1\n")) {
    $fails[] = "missing: the fall back was not logged:\n$out";
}
// The line itself goes to FOG's own log, not to error_log; the guard that
// logs it once is a flag, and the call sits inside it.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Db/PDODB.php');
if (1 !== preg_match('#if \(false === self::\$_nodeFallbackLogged\) \{\s*self::\$_nodeFallbackLogged = true;\s*self::error\(\s*sprintf\(\s*\'The node database was not found#', $src)) {
    $fails[] = 'the fall back log line is not behind the once-only flag';
}

// missing, as the storage account of an older main server: error 1044.
list($out, $log) = $run('missing', $limited, $limitedPass);
if (false === strpos($out, 'DB=' . $db . "\n") || false === strpos($out, "LOGGED=1\n")) {
    $fails[] = "missing, storage account (1044): the link did not fall back to the main database:\n$out\n$log";
}

// denied: the node database exists and the account has no right on it yet.
$admin->exec("CREATE DATABASE `{$db}_node`");
list($out, $log) = $run('denied', $limited, $limitedPass);
if (false === strpos($out, 'DB=' . $db . "\n")) {
    $fails[] = "denied: an account not yet granted the node database did not fall back:\n$out\n$log";
}

// empty: granted, but the node database holds no view (the main server's
// view build did not run). Every read would fail there, so fall back.
$admin->exec("GRANT SELECT ON `{$db}_node`.* TO '$limited'@'%'");
list($out, $log) = $run('empty', $limited, $limitedPass);
if (false === strpos($out, 'DB=' . $db . "\n")) {
    $fails[] = "empty: a node database with no view did not fall back:\n$out\n$log";
}
// views: once a view is there, the node reads the node database.
$admin->exec("CREATE TABLE `$db`.`t1` (`id` INT)");
$admin->exec("CREATE VIEW `{$db}_node`.`t1` AS SELECT `id` FROM `$db`.`t1`");
list($out, $log) = $run('views', $limited, $limitedPass);
if (false === strpos($out, 'DB=' . $db . "_node\n")) {
    $fails[] = "views: a node database with views did not stay on it:\n$out\n$log";
}

// revoked: no right on either database. The fall back must not reach `<db>`.
list($out, $log) = $run('revoked', $limited . 'r', $limitedPass);
if (false !== strpos($out, 'DB=' . $db . "\n")) {
    $fails[] = "revoked: an account with no right on the main database reached it:\n$out\n$log";
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: PDODB falls back to the main database while the node database is not usable, and logs it once\n";
exit(0);
