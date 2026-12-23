<?php
/**
 * A REST route that answers 201 must send it through printer().
 *
 * Route::printer() ends every response with sendResponse(), and with no code
 * argument that is 200. So a handler that calls http_response_code(201) and
 * then leaves self::$data for the dispatcher to print (indiv() does exactly
 * that) answers 200: the dispatcher's printer() overwrites the status. The
 * OpenAPI document says 201, so a generated client that checks the status
 * treats a successful create as unexpected.
 *
 * Found on the boot PIN issue route in its first live test (#2226), which
 * fixed it there. POST /snapin/createwithfile had the same shape.
 *
 *  1. Route.php calls http_response_code() nowhere: in this file it can
 *     never stick.
 *  2. createSnapinWithFile() prints its entity with HTTP_CREATED.
 *
 * What this does NOT catch: a future 201 route that forgets the code some
 * other way, without calling http_response_code(). That route would pass
 * here. The OpenAPI tests compare the documented responses, not the status
 * the code really sends.
 *
 * Usage: php tests/route-created-status.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('route-created-status');

$t = new FogChecks();

$src = fogRouteSource();
// Comments here name the very calls being searched for, so every check reads
// a comment-stripped copy.
$code = preg_replace('#/\*.*?\*/#s', '', $src);
$code = preg_replace('#(^|\s)//[^\n]*#', '$1', $code);

$t->check(
    'Route.php sets no status with http_response_code()',
    false === strpos($code, 'http_response_code(')
);

$body = '';
if (preg_match(
    '/function createSnapinWithFile\(\)\s*\{(\s*\$id = self::_handle.*?)\n    \}\n/s',
    $code,
    $m
)) {
    $body = $m[1];
}
$t->check('createSnapinWithFile() is found', '' !== $body);
$t->check(
    'createSnapinWithFile() prints the new snapin with HTTP_CREATED',
    (bool)preg_match(
        // The v1 Location header (ADR 0050 section 9) may sit between them.
        "/(?:self|Route)::indiv\('Snapin',[^;]*\);\s*"
        . "(?:if \(Problem::\\\$strict\) \{[^}]*\}\s*)?"
        . "(?:self|Route\w*)::printer\((?:self|Route)::\\\$data,\s*HTTPResponseCodes::HTTP_CREATED\)/",
        $body
    )
);

$t->finish();
