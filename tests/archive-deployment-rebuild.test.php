<?php
/**
 * The deployment rebuild publishes only a verified generation (#3129).
 */

use FOG\Util\ImageArchiveStore;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('archive-deployment-rebuild');
$test = new FogChecks();
$root = sys_get_temp_dir() . '/fog-archive-deploy-' . bin2hex(random_bytes(6));
$server = ImageArchiveStore::serverDir('deploy-test');
$pending = ImageArchiveStore::pendingPrefix($server) . 'sample.gen0';
mkdir($root . '/' . $pending, 0700, true);
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $remove($path . '/' . $entry);
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
};
register_shutdown_function(static function () use ($root, $remove): void {
    $remove($root);
});

$bytes = 'archived image content';
file_put_contents($root . '/' . $pending . '/d1p1.img', $bytes);
mkdir($root . '/current');
file_put_contents($root . '/current/d1p1.img', 'current content');
$store = new ImageArchiveStore($root, $server);
$test->check('native ingest creates the archive recipe', $store->ingest($pending, 7, 0));
$hasPrepare = (new \ReflectionClass($store))->hasMethod('prepareDeployment');
$test->check('the deployment preparation entry point exists', $hasPrepare);
if (!$hasPrepare) {
    $test->finish();
    exit(1);
}

$expected = ['d1p1.img' => ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]];
$deploy = $root . '/.chunks/' . $server . '/deploy';
$restore = $root . '/.chunks/' . $server . '/restore';
$test->check('a verified generation is published as the source directory', $store->prepareDeployment(7, 0, 1, $expected)
    && $bytes === file_get_contents($deploy . '/1/d1p1.img') && !file_exists($deploy . '/.prepare-1'));
$test->check('deployment reads the archive independently of Current and Restore', !file_exists($restore)
    && 'current content' === file_get_contents($root . '/current/d1p1.img'));
$test->check('a retry cannot replace a live published source', !$store->prepareDeployment(7, 0, 1, $expected)
    && $bytes === file_get_contents($deploy . '/1/d1p1.img'));
$bad = ['d1p1.img' => ['size' => strlen($bytes), 'sha256' => str_repeat('0', 64)]];
$test->check('a manifest mismatch leaves neither a stage nor a published tree', !$store->prepareDeployment(7, 0, 2, $bad)
    && !file_exists($deploy . '/.prepare-2') && !file_exists($deploy . '/2'));
$test->check('deployment refuses a manifest without sizes', !$store->prepareDeployment(
    7,
    0,
    3,
    ['d1p1.img' => ['size' => null, 'sha256' => hash('sha256', $bytes)]]
) && !file_exists($deploy . '/3'));
FogTestHarness::setStatic(ImageArchiveStore::class, 'freeSpace', static function ($path) use ($test, $deploy): int {
    $test->check('capacity is measured on the deployment directory', $deploy === $path);
    return 0;
});
$test->check('low space refuses a second deployment and retains the first', !$store->prepareDeployment(7, 0, 4, $expected)
    && !file_exists($deploy . '/4') && !file_exists($deploy . '/.prepare-4') && is_dir($deploy . '/1'));
FogTestHarness::setStatic(ImageArchiveStore::class, 'freeSpace', 'disk_free_space');
$test->check('Restore still uses its existing namespace', $store->restore(7, 0, 1, $expected)
    && $bytes === file_get_contents($restore . '/1/d1p1.img'));
$stopped = new ImageArchiveStore($root, $server);
$stopped->stopDeployment();
$test->check('cancellation at a rebuild safe point leaves no deployment tree', !$stopped->prepareDeployment(7, 0, 5, $expected)
    && !file_exists($deploy . '/.prepare-5') && !file_exists($deploy . '/5') && is_dir($restore . '/1'));
$test->check('teardown and retry touch only the terminal source', $store->dropDeployment(1)
    && $store->dropDeployment(1) && !file_exists($deploy . '/1')
    && $bytes === file_get_contents($restore . '/1/d1p1.img')
    && 'current content' === file_get_contents($root . '/current/d1p1.img'));
mkdir($deploy . '/.prepare-10');
mkdir($deploy . '/10');
mkdir($deploy . '/unrelated');
$test->check('orphan scan merges staging and published paths and ignores other directories',
    [10] === ImageArchiveStore::deploymentDirectories($root, $server));
$alias = $root . '/.fog-pools-42';
symlink($root, $alias);
$test->check('orphan scan rejects a reserved pool alias root',
    [] === ImageArchiveStore::deploymentDirectories($alias, $server));
$test->check('archive placement rejects a reserved alias in the target path',
    !ImageArchiveStore::validNewPath('nested/.fog-pools-42/image'));
// No archived deploy yet: the deploy folder does not exist (#3493).
$bare = $root . '/bare';
mkdir($bare . '/.chunks/' . $server, 0755, true);
$bareResult = null;
try {
    $bareResult = ImageArchiveStore::deploymentDirectories($bare, $server);
} catch (\Throwable $error) {
    $bareResult = get_class($error) . ': ' . $error->getMessage();
}
$test->check('orphan scan finds nothing when the deploy folder does not exist', [] === $bareResult);

if (function_exists('posix_geteuid') && 0 !== posix_geteuid() && function_exists('pcntl_signal')) {
    $repo = dirname(__DIR__);
    $run = static function (string $command, array $args, string $input = '') use ($repo, $root, $server): int {
        $process = proc_open(
            array_merge([
                PHP_BINARY, $repo . '/packages/service/lib/chunk-index.php',
                $repo . '/packages/web/src/Util/ImageChunker.php', $root, $command, $server, 'deploy-test',
            ], $args),
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return -1;
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        return proc_close($process);
    };
    $json = json_encode([['path' => 'd1p1.img'] + $expected['d1p1.img']], JSON_THROW_ON_ERROR);
    $test->check('storage child publishes the verified deployment tree', 0 === $run('archive-deploy-prepare', ['7', '0', '6'], $json)
        && $bytes === file_get_contents($deploy . '/6/d1p1.img'));
    $test->check('storage child can clean up the task tree', 0 === $run('archive-deploy-drop', ['6'])
        && !file_exists($deploy . '/6') && is_dir($restore . '/1'));
}
$test->finish();
