<?php
/**
 * An image verification reads a file at the IMAGEVERIFYREADLIMIT rate (#2429,
 * phase 3).
 *
 * Above 0, hashFor() reads the file in 4 MiB pieces, feeds hash_update() and
 * sleeps after each piece so bytes / elapsed stays at or below the limit (in
 * MiB per second). At 0 it calls hash_file() as it always did. The limit is
 * an argument of hashFor(): only ImageVerify passes it (from the setting), and
 * the replicator's whole-file compare passes nothing, so it is not throttled.
 * The clock and the sleep are injected, so this runs with no real sleeping:
 * the fake sleep moves the fake clock. It runs the REAL FileHashCache on a
 * real file of 8 MiB, and pins:
 *
 *  1. The hash equals hash_file() of the same file.
 *  2. The total sleep is about bytes / limit.
 *  3. The rate never exceeds the limit at any piece.
 *  4. A limit of 0 takes the hash_file() path: the clock and the sleep are
 *     never called.
 *  5. The replicator's call (hashFor() with no limit) is not throttled while
 *     the setting is on, and ImageVerify's own hashing is.
 *
 * Usage: php tests/file-hash-throttle.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/file-hash-fakes.php';

FileHashFakes::install();
FogTestHarness::boot('file-hash-throttle');

use FOG\Service\FileHashCache;
use FOG\Service\ImageVerify;

// 8 MiB of file data, deleted at the end.
$work = sys_get_temp_dir() . '/fog-fht-' . getmypid();
if (!mkdir($work, 0777, true)) {
    fwrite(STDERR, "cannot create $work\n");
    exit(1);
}
register_shutdown_function(function () use ($work) {
    foreach (glob($work . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($work);
});

// 8 MiB and 123 bytes: two whole pieces and a short last one.
$file = $work . '/big.img';
$body = '';
for ($i = 0; $i < 8 * 16; $i++) {
    $body .= random_bytes(65536);
}
$body .= random_bytes(123);
file_put_contents($file, $body);
touch($file, time() - 3600);
$bytes = strlen($body);
$want = hash('sha256', $body);

// The fake clock, and a sleep that moves it. Nothing really sleeps.
$GLOBALS['fakeNow'] = 1000.0;
$GLOBALS['sleeps'] = [];
$GLOBALS['clockCalls'] = 0;
FileHashCache::$clock = static function () {
    $GLOBALS['clockCalls']++;
    return $GLOBALS['fakeNow'];
};
FileHashCache::$sleeper = static function ($micro) {
    $GLOBALS['sleeps'][] = $micro;
    $GLOBALS['fakeNow'] += $micro / 1000000;
};

$t = new FogChecks();

// 1 to 3. A limit of 2 MiB per second.
$got = FileHashCache::hashFor(5, $file, true, null, 2);
$t->check(
    'the throttled hash equals hash_file() of the same file',
    is_array($got) && $want === $got['sha256'] && hash_file('sha256', $file) === $got['sha256']
);
$total = array_sum($GLOBALS['sleeps']) / 1000000;
$expect = $bytes / (2 * 1048576);
$t->check(
    sprintf('the total sleep is about bytes / limit (%.3f s, expected %.3f s)', $total, $expect),
    abs($total - $expect) < 0.01
);
// The fake clock started at 1000.0 and read takes no time, so the elapsed
// time at the end is exactly the sleep, and bytes / elapsed is the limit.
$rate = $bytes / max(0.000001, $GLOBALS['fakeNow'] - 1000.0) / 1048576;
$t->check(
    sprintf('the rate (%.4f MiB/s) is at or below the limit of 2', $rate),
    $rate <= 2.0 + 0.001
);
$t->check(
    'the sleep ran after each of the three pieces',
    3 === count($GLOBALS['sleeps'])
);

// A higher limit sleeps less.
$GLOBALS['sleeps'] = [];
$GLOBALS['fakeNow'] = 1000.0;
FileHashCache::hashFor(5, $file, true, null, 10);
$t->check(
    'a limit of 10 sleeps about a fifth as long as a limit of 2',
    abs(array_sum($GLOBALS['sleeps']) / 1000000 - $bytes / (10 * 1048576)) < 0.01
);

// 4. A limit of 0 is hash_file().
$GLOBALS['sleeps'] = [];
$GLOBALS['clockCalls'] = 0;
$zero = FileHashCache::hashFor(5, $file, true, null, 0);
$t->check(
    'a limit of 0 gives the same hash',
    is_array($zero) && $want === $zero['sha256']
);
$t->check(
    'a limit of 0 takes the hash_file() path: no clock read, no sleep',
    0 === $GLOBALS['clockCalls'] && [] === $GLOBALS['sleeps']
);

// 5. The setting is on (4 MiB/s). The replicator's call has no limit
// argument, as FOGService::replicateItems() calls it.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYREADLIMIT' => ['value' => '4', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$GLOBALS['sleeps'] = [];
$GLOBALS['clockCalls'] = 0;
$GLOBALS['fakeNow'] = 1000.0;
FileHashCache::hashFor(5, $file, true, null);
$t->check(
    'the replicator call (no limit argument) is not throttled while the setting is on',
    0 === $GLOBALS['clockCalls'] && [] === $GLOBALS['sleeps']
);
// ImageVerify's own hashing (hashSnapin() here) reads the setting and passes it.
$GLOBALS['fakeNow'] = 1000.0;
$base = $work . '/snapins';
mkdir($base);
copy($file, $base . '/big.img');
touch($base . '/big.img', time() - 3600);
$count = ImageVerify::hashSnapin(5, $base, 'big.img');
$t->check(
    'ImageVerify hashing is throttled by the setting: about bytes / 4 MiB per second of sleep',
    1 === $count
        && abs(array_sum($GLOBALS['sleeps']) / 1000000 - $bytes / (4 * 1048576)) < 0.01
);
// The wiring: the replicator's call site passes no limit.
$svc = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Service/FOGService.php'
);
$at = (int)strpos($svc, '$localfull = FileHashCache::hashFor(');
$t->check(
    'the replicator call site passes four arguments and no read limit',
    $at > 0 && 1 === preg_match(
        '/hashFor\(\s*\$myStorageNodeID,\s*\$realLocal,\s*false,\s*\$localkey\s*\)/',
        substr($svc, $at, 400)
    )
);

$t->finish();
