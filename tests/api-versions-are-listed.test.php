<?php
/**
 * The public status answer lists every API version the server has (#4020).
 *
 * A client reads `apiVersions` on system/status to check for the version it was
 * written for. A version with a path segment that is not in the list would look
 * as if the server did not have it, so the list is compared with the segment
 * constants.
 *
 * DB-free: status() reads constants only.
 *
 * Usage: php tests/api-versions-are-listed.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-test');
}
FogTestHarness::boot('api-versions');
FogTestHarness::fakeDb();

$t = new FogChecks();

$segments = [];
foreach ([FOG\Router\Route::class, FOG\Router\ApiVersion::class] as $class) {
    foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
        if (1 === preg_match('/^(API_)?V\d+_SEGMENT$/', $name)) {
            $segments[] = $value;
        }
    }
}
sort($segments);
$status = FOG\Router\RouteSystem::status();
$listed = array_map(
    static function ($row) {
        return 'api/' . $row['version'];
    },
    $status['apiVersions']
);

$t->check('the segment constants are found', in_array('api/v1', $segments, true) && in_array('api/v2', $segments, true));
$t->check('every version with a path is listed, oldest first', $segments === $listed);
$t->check(
    'v2 has the stability that its document states',
    FOG\Router\ApiVersion::V2_STABILITY === $status['apiVersions'][1]['stability']
);
$t->check(
    'each stability is one the document knows',
    [] === array_diff(array_column($status['apiVersions'], 'stability'), ['stable', 'preview'])
);
$t->check('the version and the paging bounds are still there', isset($status['version'], $status['paging'], $status['msg']));

$t->finish();
