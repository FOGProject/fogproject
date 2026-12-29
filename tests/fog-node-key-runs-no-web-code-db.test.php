<?php
/**
 * bin/fog-node-key.php runs no file of the web folder (#3819).
 *
 * An admin runs it as root, and the web server user can change the web folder.
 * The real command runs here against a web folder in which every PHP file that
 * it could load is planted. It must still seal, store and show the key.
 *
 * The database is made for this run, named with getmypid(), and dropped.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' php tests/fog-node-key-runs-no-web-code-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$dsn = (string)getenv('FOG_TEST_DSN');
if ('' === $dsn) {
    echo "SKIP fog-node-key runs no web code: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = (string)getenv('FOG_TEST_PASS');
$db = 'fog_nodekey_' . getmypid();
$pdo = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE `$db`");
$pdo->exec("USE `$db`");
$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingKey` VARCHAR(191) PRIMARY KEY, `settingDesc` TEXT,'
    . ' `settingValue` LONGTEXT, `settingCategory` VARCHAR(191))'
);

$tmp = (string)tempnam(sys_get_temp_dir(), 'fog-node-key-');
unlink($tmp);
register_shutdown_function(function () use ($pdo, $db, $tmp) {
    $pdo->exec("DROP DATABASE IF EXISTS `$db`");
    foreach (new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    ) as $file) {
        $file->isDir() ? rmdir((string)$file) : unlink((string)$file);
    }
    rmdir($tmp);
});
$web = "$tmp/web";
mkdir("$tmp/pki/secrets", 0700, true);
file_put_contents("$tmp/pki/secrets/stored.key", bin2hex(random_bytes(32)) . "\n");
mkdir("$web/commons", 0700, true);

// Every class file of the release, planted. The command loads them by name.
$mark = "$tmp/ran";
$plant = "file_put_contents('$mark', __FILE__ . PHP_EOL, FILE_APPEND);\n";
$src = dirname(__DIR__) . '/packages/web/src';
$planted = 0;
foreach (['Util/StoredSecret', 'Util/PkiSecret', 'Base/FOGBase', 'Db/DatabaseManager', 'Items/Schema'] as $class) {
    if (!is_file("$src/$class.php")) {
        continue;
    }
    if (!is_dir(dirname("$web/src/$class"))) {
        mkdir(dirname("$web/src/$class"), 0700, true);
    }
    file_put_contents("$web/src/$class.php", "<?php\n$plant");
    $planted++;
}
$t->check('the class files exist in this release', $planted >= 4);
file_put_contents(
    "$web/commons/fogpaths.php",
    "<?php\n{$plant}define('FOG_BASE_DIR', '$tmp');\ndefine('FOG_PKI_DIR', '$tmp/pki');\n"
);
$host = preg_match('/host=([^;]+)/', $dsn, $m) ? $m[1] : 'localhost';
$port = preg_match('/port=(\d+)/', $dsn, $m) ? ";port=$m[1]" : '';
$values = ['HOST' => $host . $port, 'NAME' => $db, 'USERNAME' => $user, 'PASSWORD' => $pass];
$config = "<?php\n$plant";
foreach ($values as $name => $value) {
    $config .= "define('DATABASE_$name', '$value');\n";
}
file_put_contents("$web/commons/config.class.php", $config);

$log = "$tmp/errors";
/** Runs the real command: [exit status, output]. */
$run = function (array $args) use ($web, $log): array {
    $cmd = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/fog-node-key.php', '--web', $web], $args);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    return [proc_close($proc), $out];
};
$stored = function () use ($pdo): string {
    return (string)$pdo->query(
        "SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_NODE_API_KEY'"
    )->fetchColumn();
};

$key = bin2hex(random_bytes(32));
list($status, $out) = $run(['--set', $key]);
$t->check('--set works', 0 === $status);
$t->check('--set stores the key sealed', '' !== $stored() && false === strpos($stored(), $key));
list($status, $out) = $run(['--show']);
$t->check('--show prints the key', 0 === $status && false !== strpos($out, "FOG_NODE_API_KEY: $key\n"));
$t->check('no file of the web folder ran', !is_file($mark));

$t->finish();
