<?php
/**
 * PDODB falls back from `<db>_node` to `<db>` only when `<db>_node` does not
 * exist (error 1049), and says so once (#2998, ADR 0063).
 *
 * Each case runs the real PDODB connect in a child process, because the
 * connection settings are constants. The cases:
 *  - missing: `<db>_node` does not exist. The link ends on `<db>`, and a
 *    second connect in the same process adds no second log line.
 *  - denied: `<db>_node` exists and the account has no right on it (error
 *    1044). The link does not end on `<db>`: a refused account is not a
 *    missing database, and reading the main database would hide it.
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
if ('missing' === $case || 'denied' === $case) {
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
    exit(0);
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
        @unlink($logFile);
    }
});
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("DROP DATABASE IF EXISTS `{$db}_node`");
$admin->exec("CREATE DATABASE `$db`");
$admin->exec("DROP USER IF EXISTS '$limited'@'%'");
$admin->exec("CREATE USER '$limited'@'%' IDENTIFIED BY '$limitedPass'");
$admin->exec("GRANT SELECT ON `$db`.* TO '$limited'@'%'");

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

// denied: the node database exists and the account has no right on it.
$admin->exec("CREATE DATABASE `{$db}_node`");
list($out, $log) = $run('denied', $limited, $limitedPass);
if (false !== strpos($out, 'DB=' . $db . "\n")) {
    $fails[] = "denied: a refused account fell back to the main database:\n$out\n$log";
}
if (false === strpos($out, "LOGGED=0\n")) {
    $fails[] = "denied: a refused account logged the missing database line:\n$out";
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: PDODB falls back to the main database only for an unknown node database, and logs it once\n";
exit(0);
