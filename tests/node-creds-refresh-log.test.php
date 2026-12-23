<?php
/**
 * NodeCredsCache::refreshIfStale() says once when the main server does not
 * give the credentials (#2998, ADR 0063).
 *
 * A node with no report key (the key file is missing) gets the state
 * 'failed'. The daemon logs one line for it, and no second line on the next
 * pass. Needs no database.
 *
 * renew() reads the login of a target that refused the one it was given, at
 * most once for each target in a pass (#3481).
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
    @unlink($tmp . '/identity.key');
    @unlink($tmp . '/node-creds/creds.json');
    @rmdir($tmp . '/node-creds');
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
// renew(): the real client, with a stub for the request.
openssl_pkey_export(
    openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']),
    $pem
);
file_put_contents($tmp . '/identity.key', $pem);
$main = new \ArrayObject(['posts' => 0, 'pass' => 'new']);
$client = new \FOG\Service\NodeReportClient(
    [],
    [
        'keyFile' => function () use ($tmp) {
            return $tmp . '/identity.key';
        },
        'url' => function () {
            return 'https://main.example/fog/service/nodereport.php';
        },
        'pin' => function () {
            return 'sha256//x';
        },
        'log' => function () {
        },
        'post' => function () use ($main) {
            $main['posts']++;
            if ('' === $main['pass']) {
                return [503, ''];
            }
            $creds = ['nodes' => [], 'targets' => ['5' => ['user' => 'u', 'pass' => $main['pass']], '6' => ['user' => 'u', 'pass' => $main['pass']]]];
            return [200, json_encode(['results' => [['ok' => true, 'creds' => $creds]]])];
        }
    ]
);
$now = time();
NodeCredsCache::write(['nodes' => [], 'targets' => ['5' => ['user' => 'u', 'pass' => 'old']]], $now);
ob_start();
NodeCredsCache::refreshIfStale($now);
if (['user' => 'u', 'pass' => 'new'] !== NodeCredsCache::renew(5, $now, $client)
    || 1 !== $main['posts'] || 'new' !== (NodeCredsCache::target(5)['pass'] ?? '')
) {
    $fails[] = 'renew() does not replace a cached login that is still young';
}
if (null !== NodeCredsCache::renew(5, $now, $client) || 1 !== $main['posts']) {
    $fails[] = "the same target was read again in one pass ({$main['posts']} requests)";
}
if (null === NodeCredsCache::renew(6, $now, $client) || 2 !== $main['posts']) {
    $fails[] = "another target does not get its own read ({$main['posts']} requests)";
}
NodeCredsCache::refreshIfStale($now);
if (null === NodeCredsCache::renew(5, $now, $client) || 3 !== $main['posts']) {
    $fails[] = "the next pass does not read again ({$main['posts']} requests)";
}
NodeCredsCache::refreshIfStale($now);
$main['pass'] = '';
if (null !== NodeCredsCache::renew(5, $now, $client)) {
    $fails[] = 'a read that failed gives a login';
}
NodeWrites::useForTest(null, false);
NodeCredsCache::refreshIfStale($now);
if (null !== NodeCredsCache::renew(5, $now, $client) || 4 !== $main['posts']) {
    $fails[] = 'the main server asked itself for credentials';
}
$out = (string)ob_get_clean() . (string)file_get_contents($logFile);
if (false !== strpos($out, '"pass"') || 1 === preg_match('/\b(new|old)\b/', $out)) {
    $fails[] = "a credential is in the log:\n$out";
}
if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    FogTestHarness::verdict(1);
}
echo "ok: a failed credential fetch is logged once, and a refused login is read again once for each target and pass\n";
FogTestHarness::verdict(0);
