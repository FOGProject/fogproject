<?php
/**
 * The autoloader's file-list caches are trusted only when they are ours (#2595).
 *
 * srcmap.*.json and pluginsrc.*.json live in FOG_CACHE_DIR, which is
 * world-writable and sticky. Another local user can create either file first,
 * or a symlink with its name. The path check in each reader keeps a planted
 * list inside the tree, but it could still drop or reorder classes. The
 * readers now go through OwnedFile::read(). This drives the real
 * _readSrcMapCache() and _readPluginFileCache() with an owned file, a file of
 * another user, and a symlink to an owned file.
 *
 * The other-user case needs root, or `unshare --map-root-user --map-auto`.
 * Without either it prints SKIP for that case.
 *
 * Usage: php tests/filelist-cache-owner.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/foreign-owner.php';
fogForeignOwnerReexec($argv);

$init = dirname(__DIR__) . '/packages/web/commons/init.php';
if (!is_readable($init)) {
    fwrite(STDERR, "FAIL: cannot read $init\n");
    exit(1);
}

$tmp = tempnam(sys_get_temp_dir(), 'fog-filelist-owner-');
unlink($tmp);
mkdir($tmp . '/cache', 0700, true);
mkdir($tmp . '/log', 0700, true);
register_shutdown_function(
    function () use ($tmp) {
        foreach (['cache', 'log'] as $dir) {
            foreach (scandir($tmp . '/' . $dir) ?: [] as $f) {
                if ('.' !== $f && '..' !== $f) {
                    @unlink($tmp . '/' . $dir . '/' . $f);
                }
            }
            @rmdir($tmp . '/' . $dir);
        }
        @unlink($tmp . '/real.json');
        @rmdir($tmp);
    }
);
define('FOG_CACHE_DIR', $tmp . '/cache');
define('FOG_LOG_DIR', $tmp . '/log');
// The boot defines these; this test calls the readers without booting.
define('DS', DIRECTORY_SEPARATOR);
define('BASEPATH', dirname(__DIR__) . '/packages/web');

require_once $init;

$srcRead = new \ReflectionMethod('Initiator', '_readSrcMapCache');
$srcRead->setAccessible(true);
$pluginRead = new \ReflectionMethod('Initiator', '_readPluginFileCache');
$pluginRead->setAccessible(true);

$root = rtrim(BASEPATH, DS) . DS . 'src';
$srcPayload = json_encode(['probealpha' => $root . DS . 'Items' . DS . 'ProbeAlpha.php']);
// An empty plugin list is a valid cached answer, so an owned file reads back
// as [] and a refused one as null.
$pluginPayload = json_encode([]);

$failures = [];
$checks = 0;
$check = function ($label, $cond) use (&$failures, &$checks) {
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
};

/**
 * Put a file at $path: one we own, one another user owns, or a symlink to a
 * file we own. Returns false when that kind cannot be made here.
 */
$plant = function ($kind, $data, $path) use ($tmp) {
    @unlink($path);
    if ('symlink' === $kind) {
        file_put_contents($tmp . '/real.json', $data);
        return symlink($tmp . '/real.json', $path);
    }
    file_put_contents($path, $data);
    return 'foreign' === $kind ? fogChownForeign($path) : true;
};

$cases = [
    ['srcmap', $srcRead, [$root], $srcPayload],
    ['pluginsrc', $pluginRead, [], $pluginPayload],
];
foreach ($cases as [$name, $reader, $extra, $payload]) {
    $file = FOG_CACHE_DIR . '/' . $name . '.test.json';
    foreach (['owned', 'foreign', 'symlink'] as $kind) {
        if (!$plant($kind, $payload, $file)) {
            echo "SKIP: $name cache, $kind file (cannot set one up here)\n";
            continue;
        }
        $got = $reader->invoke(null, $file, ...$extra);
        if ('owned' === $kind) {
            $check("$name cache, an owned file is used", is_array($got));
        } else {
            $check("$name cache, a $kind file is ignored", null === $got);
        }
    }
}

if ($failures) {
    foreach ($failures as $f) {
        echo "FAIL: $f\n";
    }
    exit(1);
}
echo "ok  $checks checks passed\n";
exit(0);
