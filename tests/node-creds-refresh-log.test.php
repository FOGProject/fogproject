<?php
/**
 * NodeCredsCache::refreshIfStale() says once when the main server does not
 * give the credentials (#2998, ADR 0063).
 *
 * A node with no report key (the key file is missing) gets the state
 * 'failed'. The daemon logs one line for it, and no second line on the next
 * pass. Needs no database.
 *
 * Usage: php tests/node-creds-refresh-log.test.php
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

$tmp = (string)tempnam(sys_get_temp_dir(), 'fog-credslog-');
unlink($tmp);
mkdir($tmp, 0700);
define('FOG_PKI_DIR', $tmp);
register_shutdown_function(static function () use ($tmp) {
    @rmdir($tmp);
});
require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('node-creds-refresh-log');

use FOG\Service\NodeCredsCache;
use FOG\Service\NodeWrites;

$logFile = (string)tempnam(sys_get_temp_dir(), 'fog-credslog-file-');
register_shutdown_function(static function () use ($logFile) {
    @unlink($logFile);
});
FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGService', 'log', $logFile);
NodeWrites::useForTest(null, true);
ob_start();
NodeCredsCache::refreshIfStale(1000);
NodeCredsCache::refreshIfStale(2000);
$out = (string)ob_get_clean() . (string)file_get_contents($logFile);
$fails = [];
$n = substr_count($out, 'The node credentials were not fetched from the main server (failed)');
if (1 !== $n) {
    $fails[] = "the refusal was logged $n times, not once:\n$out";
}
if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    FogTestHarness::verdict(1);
}
echo "ok: a failed credential fetch is logged once\n";
FogTestHarness::verdict(0);
