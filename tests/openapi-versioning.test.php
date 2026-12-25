<?php
/**
 * The OpenAPI document describes the versioned contract (ADR 0050 section 7).
 *
 *  - info.version is the contract version, 1.0.0; info.x-fog-version is the
 *    FOG release.
 *  - The v1 document has one server, <base>/api/v1. The unversioned
 *    document has one server, the bare base.
 *  - The false sentence about column names is gone, and the description says
 *    what is true: property names only, a column key draws a Deprecation
 *    header, x-fog-column is informational.
 *  - The description names the prefix, the frozen unversioned routes and the
 *    v1 differences.
 *  - components.headers documents Deprecation, Sunset, Link and
 *    FOG-Request-Id once, and the create and update operations reference
 *    Deprecation and Link.
 *  - The document stays OAS 3.0.3.
 *
 * Usage: php tests/openapi-versioning.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('openapi-versioning');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-versioning-test');
}
$t = new FogChecks();

$doc = \FOG\Router\OpenAPI::document();
$info = $doc['info'];

$t->check('info.version is the contract version 1.0.0', '1.0.0' === ($info['version'] ?? null));
$t->check('info.x-fog-version is the FOG release', '1.6.0-versioning-test' === ($info['x-fog-version'] ?? null));
// ADR 0050 section 9: each document names the one base it describes.
$servers = $doc['servers'];
$t->check('the unversioned document has one server', 1 === count($servers));
$t->check('its server is not the v1 base', 1 !== preg_match('#/api/v1$#', (string)$servers[0]['url']));
$t->check('its server is the frozen, deprecated unversioned contract (#3216)', 'Unversioned (frozen, deprecated) contract' === $servers[0]['description']);
$v1Servers = \FOG\Router\OpenAPI::document(true)['servers'];
$t->check('the v1 document has one server', 1 === count($v1Servers));
$t->check('its server ends in /api/v1', 1 === preg_match('#/api/v1$#', (string)$v1Servers[0]['url']));
$t->check('its server is described as API v1', 'API v1' === $v1Servers[0]['description']);
$t->check(
    'the v1 server is the bare base plus /api/v1',
    $v1Servers[0]['url'] === $servers[0]['url'] . '/api/v1'
);

$d = preg_replace('/\s+/', ' ', $info['description']);
$t->check('the false column-name sentence is gone', false === strpos($d, 'accepts either spelling'));
$t->check('the false sentence about $databaseFieldsFlipped is gone', false === strpos($d, 'databaseFieldsFlipped'));
$t->check('the description says property names only', false !== strpos($d, 'reads and writes property names only'));
$t->check('it names the Deprecation header for a column key', false !== strpos($d, 'a `Deprecation` header'));
$t->check('it says x-fog-column is informational', false !== strpos($d, '`x-fog-column`') && false !== strpos($d, 'informational'));
$t->check('it names the /api/v1 prefix', false !== strpos($d, '/api/v1'));
$t->check('it says the unversioned routes are frozen', false !== strpos($d, 'frozen'));
$t->check('it names the v1 differences', false !== strpos($d, '422') && false !== strpos($d, '404') && false !== strpos($d, '406'));
$t->check('it names Deprecation, Sunset and Link', false !== strpos($d, 'Sunset') && false !== strpos($d, 'rel="deprecation"'));

$headers = $doc['components']['headers'] ?? [];
foreach (['Deprecation', 'Sunset', 'Link', 'FOG-Request-Id'] as $name) {
    $t->check("components.headers documents $name", isset($headers[$name]['description'], $headers[$name]['schema']));
}
$post = $doc['paths']['/os']['post']['responses']['200']['headers'] ?? [];
$put = $doc['paths']['/os/{id}']['put']['responses']['200']['headers'] ?? [];
foreach (['create' => $post, 'update' => $put] as $op => $h) {
    $t->check(
        "the $op operation references Deprecation",
        '#/components/headers/Deprecation' === ($h['Deprecation']['$ref'] ?? '')
    );
    $t->check("the $op operation references Link", '#/components/headers/Link' === ($h['Link']['$ref'] ?? ''));
}
$t->check('the document is still OAS 3.0.3', '3.0.3' === $doc['openapi']);

$t->finish();
