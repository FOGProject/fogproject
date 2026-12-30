<?php
/**
 * An external plugin and its link in lib/plugins are one plugin (#4430).
 *
 * FOG links lib/plugins/<name> to the folder of an external plugin, and
 * Initiator reads both plugin roots. The line "two plugins declare a class
 * named" is for two classes with one short name, not for one class found twice.
 *
 * It uses no database. The copy of init.php gets a web root of its own.
 *
 * Usage: php tests/plugin-link-is-one-class.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$tmp = (string)tempnam(sys_get_temp_dir(), 'fog-plugin-link');
unlink($tmp);
foreach (['cache', 'log', 'web/commons', 'web/lib/plugins'] as $dir) {
    mkdir("$tmp/$dir", 0700, true);
}
register_shutdown_function(static function () use ($tmp): void {
    exec('rm -rf -- ' . escapeshellarg($tmp));
});
$add = static function (string $plugin, string $class) use ($tmp): void {
    foreach (['config', 'src/Items'] as $dir) {
        @mkdir("$tmp/ext/$plugin/$dir", 0700, true);
    }
    file_put_contents("$tmp/ext/$plugin/config/plugin.config.php", "<?php\n\$fog_plugin = ['name' => '$plugin'];\n");
    file_put_contents(
        "$tmp/ext/$plugin/src/Items/$class.php",
        "<?php\nnamespace FOG\\Plugins\\" . ucfirst($plugin) . "\\Items;\nclass $class\n{\n}\n"
    );
};
symlink("$tmp/ext/alpha", "$tmp/web/lib/plugins/alpha");
symlink("$tmp/ext/beta", "$tmp/web/lib/plugins/beta");
$add('alpha', 'OnlyHere');
$add('alpha', 'Widget');
$add('beta', 'Widget');
copy(dirname(__DIR__) . '/packages/web/commons/init.php', "$tmp/web/commons/init.php");
file_put_contents("$tmp/run.php", <<<'RUN'
<?php
define('FOG_CACHE_DIR', __DIR__ . '/cache');
define('FOG_LOG_DIR', __DIR__ . '/log');
// The root of a process that runs as root, and of every other one.
define('FOG_PLUGIN_DIR', __DIR__ . '/ext');
define('FOG_PLUGIN_APPROVED_DIR', __DIR__ . '/ext');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/php.log');
require __DIR__ . '/web/commons/init.php';
new Initiator();
echo json_encode([count(Initiator::pluginFileList()), Initiator::pluginShortMap()]);
RUN
);
$answer = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tmp/run.php") . ' 2>/dev/null'), true);
[$files, $map] = is_array($answer) ? $answer : [0, []];
$log = is_file("$tmp/php.log") ? (string)file_get_contents("$tmp/php.log") : '';
$checks = [
    "each class is found in both roots (got $files files)" => 6 === $files,
    'the short name of a linked class resolves' => 'FOG\Plugins\Alpha\Items\OnlyHere' === ($map['onlyhere'] ?? null),
    'a class and its link give no line' => false === strpos($log, 'named "onlyhere"'),
    'two plugins with one short name still give the line' => false !== strpos($log, 'two plugins declare a class named "widget"'),
    'no line names one class twice' => 0 === preg_match('/\((\S+) and \1\)/', $log)
];
$failed = array_keys(array_filter($checks, static function (bool $isRight): bool {
    return !$isRight;
}));
foreach ($failed as $what) {
    fwrite(STDERR, "FAIL: $what\n");
}
echo $failed ? '' : 'ok ' . count($checks) . " checks passed\n";
exit($failed ? 1 : 0);
