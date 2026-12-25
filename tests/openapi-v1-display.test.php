<?php
/**
 * The Swagger UI display format describes the v1 contract.
 *
 * PHP version 7.4+
 */

use FOG\Router\OpenAPI;
use FOG\Base\FOGBase;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('openapi-v1-display');
FogTestHarness::fakeDb();
FOGBase::$httpproto = 'https';
FOGBase::$httphost = 'fog.example.com:8443';
$t = new FogChecks();

$unversioned = OpenAPI::document(false);
$canonical = OpenAPI::document(true);
$display = OpenAPI::document(true, true);

$t->check('the display format is OpenAPI 3.0.3', '3.0.3' === $display['openapi']);
$t->check('the canonical format is OpenAPI 3.1.0', '3.1.0' === $canonical['openapi']);
$t->check('both v1 formats report the same contract version', $canonical['info']['version'] === $display['info']['version']);
$t->check('the display format has the v1 base only', $canonical['servers'] === $display['servers']
    && $unversioned['servers'] !== $display['servers']);
$t->check('both versions use the current origin and their own base', ['https://fog.example.com:8443/fog/api/v1']
    === array_column($display['servers'], 'url')
    && ['https://fog.example.com:8443/fog'] === array_column($unversioned['servers'], 'url'));
$t->check('both formats describe the same v1 paths and operations', array_map('array_keys', $canonical['paths'])
    === array_map('array_keys', $display['paths']));
$t->check('the display format keeps the v1 security schemes and requirements', $canonical['security'] === $display['security']
    && $canonical['components']['securitySchemes'] === $display['components']['securitySchemes']);
$t->check('v1 request examples are available in the display document', isset($display['paths']['/host']['post']['requestBody']
    ['content']['application/json']['example']));
$t->check('only the canonical v1 document defines webhook deliveries', isset($canonical['webhooks'])
    && isset($canonical['components']['schemas']['WebhookEventTaskCompleted'])
    && !isset($display['webhooks'])
    && !isset($display['components']['schemas']['WebhookEventTaskCompleted']));
foreach (['put', 'patch'] as $method) {
    $update = $display['paths']['/webhook/{id}'][$method]['requestBody']['content']['application/json']['schema'];
    $t->check("the $method webhook update has optional fields in OpenAPI 3.0", isset($update['properties']['paused'])
        && !isset($update['required']));
}
$t->check('later builds retain the canonical v1 and frozen unversioned documents', $canonical === OpenAPI::document(true)
    && $unversioned === OpenAPI::document(false));

$t->finish();
