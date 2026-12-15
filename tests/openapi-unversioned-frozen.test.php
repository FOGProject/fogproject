<?php
/**
 * The unversioned OpenAPI document does not move (ADR 0050).
 *
 * The unversioned routes are frozen, so the document that describes them is
 * frozen too. This test hashes OpenAPI::document(false) and compares the
 * hash with tests/fixtures/openapi-unversioned.sha256. The fixture came from
 * the tree before the row 13 change, so any v1-only edit that leaks into the
 * unversioned document turns this test red.
 *
 * A legitimate edit of the unversioned document needs a new capture, and a
 * new ADR 0050 amendment: run `php tests/openapi-unversioned-frozen.test.php --capture`.
 *
 * Usage: php tests/openapi-unversioned-frozen.test.php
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

FogTestHarness::boot('openapi-unversioned-frozen');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-unversioned-frozen-test');
}

$fixture = __DIR__ . '/fixtures/openapi-unversioned.sha256';
$hash = hash('sha256', (string)json_encode(\FOG\Router\OpenAPI::document(false)));

if ('--capture' === ($argv[1] ?? '')) {
    file_put_contents($fixture, $hash . "\n");
    echo "$hash\n";
    exit(0);
}

$t = new FogChecks();
$want = is_readable($fixture) ? trim((string)file_get_contents($fixture)) : '';
$t->check('the captured hash exists', '' !== $want);
$t->check(
    "the unversioned document hash is unchanged (got $hash, want $want)",
    $want === $hash
);
$t->finish();
