<?php
/**
 * The v1 responses match the OpenAPI document (plan D5, A16), through the
 * REAL router on a REAL database.
 *
 * The walk, the skip list, the coverage ratchet, the canary check and the
 * isolation are shared with tests/openapi-contract-unversioned.test.php and
 * live in tests/lib/openapi-contract-walk.php. Here: objects CLOSED (no key
 * the document does not name), every v1 date-time carries a zone or is null.
 *
 * Needs FOG_TEST_DSN, php-cgi and opis/json-schema in the root vendor/
 * (composer install at the repo root). CI fails, not skips, when the library
 * is missing.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/openapi-contract-v1.test.php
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

$cfg = [
    'name' => 'openapi contract v1',
    'versioned' => true,
    'prefix' => '/fog/api/v1',
    'script' => __FILE__,
];
require __DIR__ . '/lib/openapi-contract-walk.php';
