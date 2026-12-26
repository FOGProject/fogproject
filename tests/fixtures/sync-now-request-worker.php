<?php
/**
 * One process that asks for a Sync now, for the race in
 * tests/sync-now-db.test.php (#3848). It prints the nodes that got a new
 * request, as JSON.
 *
 * Usage: php sync-now-request-worker.php <item> <node> <source> <path> <start>
 *        start  the time to begin, as microtime(true), so that all workers
 *               ask at the same moment
 *
 * FOG_DIRECTORY_TEST_DB names the scratch database of the test.
 */

require __DIR__ . '/../lib/fog-test-harness.php';
FogTestHarness::boot('sync-now-request-worker');
require __DIR__ . '/../lib/directory-db-connect.php';
directoryTestBindPdodb(directoryTestPdo());

list(, $item, $node, $source, $path, $start) = $argv;
while (microtime(true) < (float)$start) {
    usleep(500);
}
echo json_encode(
    FOG\Util\SyncNow::request((int)$item, [(int)$node], $path, [(int)$node => (int)$source], 'worker')
);
FogTestHarness::markVerdict();
