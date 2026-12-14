<?php
/**
 * The v1 OpenAPI document is valid OAS 3.1 (Phase 7, plan R7).
 *
 * The whole document is validated against the official OAS 3.1 schema
 * (tests/fixtures/oas-3.1-schema.json, vendored from
 * https://spec.openapis.org/oas/3.1/schema/2022-10-07) by opis/json-schema,
 * on the document as a client receives it: encoded as JSON and decoded again.
 * The unversioned document is 3.0.3 and is not validated here.
 *
 * opis/json-schema is a require-dev dependency. A missing library FAILS this
 * test; it never skips, because a skipped validity check reads as a pass.
 *
 * Usage: php tests/openapi-31-validates.test.php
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

FogTestHarness::boot('openapi-31-validates');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-openapi-31-validates-test');
}
$t = new FogChecks();

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_readable($autoload)) {
    require_once $autoload;
}
$t->check(
    'opis/json-schema is installed (composer install at the repo root)',
    class_exists('\Opis\JsonSchema\Validator')
);
if (!class_exists('\Opis\JsonSchema\Validator')) {
    $t->finish();
}

$schemaFile = __DIR__ . '/fixtures/oas-3.1-schema.json';
$schemaJson = (string)file_get_contents($schemaFile);
// opis resolves `$dynamicRef: "#meta"` to the document root, so every Schema
// Object would be checked as a whole OpenAPI document. The OAS schema's own
// `$defs/schema` is the "without schema validation" stand-in (an object or a
// boolean), so point each dynamic reference at it. Everything else in the
// vendored file is validated as published. Whether a Schema Object's keywords
// are right is pinned by the structural walk in openapi-v1-document.test.php.
$schemaJson = (string)preg_replace(
    '/"\$dynamicRef":\s*"#meta"/',
    '"$ref": "#/$defs/schema"',
    $schemaJson
);
$schema = json_decode($schemaJson);
$t->check('the vendored OAS 3.1 schema parses', is_object($schema) && isset($schema->{'$id'}));

$v1 = \FOG\Router\OpenAPI::document(true);
$t->check('the v1 document says openapi 3.1.0', '3.1.0' === $v1['openapi']);
$data = json_decode(json_encode($v1));

$validator = new \Opis\JsonSchema\Validator();
$validator->setMaxErrors(20);
// opis applies a schema's `default` to the data, and the schema's header and
// path style defaults then count as unevaluated properties of the parameter.
$validator->parser()->setOption('allowDefaults', false);
$validator->resolver()->registerRaw($schema);
$result = $validator->validate($data, $schema->{'$id'});
$detail = '';
if (!$result->isValid()) {
    $formatter = new \Opis\JsonSchema\Errors\ErrorFormatter();
    $detail = json_encode($formatter->format($result->error(), false));
    echo 'validation errors: ' . substr($detail, 0, 3000) . "\n";
}
$t->check('the v1 document validates against the OAS 3.1 schema', $result->isValid());

// The validator must be able to say no.
$bad = json_decode(json_encode($v1));
$bad->paths->{'/host'}->get->responses = 'not an object';
$t->check(
    'the same validator refuses a document with a bad shape',
    !$validator->validate($bad, $schema->{'$id'})->isValid()
);

$t->finish();
