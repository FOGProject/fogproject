<?php
/**
 * The v1 OpenAPI document describes the webhooks FOG sends (Phase 7, plan
 * D3/R2/R3/R4/R12, ADR 0051).
 *
 *  - Top-level `webhooks` has task.completed, task.failed, task.canceled and
 *    webhook.test, each with one POST: tag webhook, `security: []`, an
 *    operationId, a summary and a description, header parameters and a
 *    request body.
 *  - The header names equal the ones WebhookSender sends (read from its
 *    source), and the signing string equals the one Signer builds.
 *  - The task `data` properties equal the keys Outbox::_data() builds
 *    (called through reflection), hostID is null for a hostless task and is
 *    nullable in the schema; the webhook.test `data` equals the one
 *    Endpoints::testSend() queues (read from its source).
 *  - The unversioned document has no `webhooks`.
 *
 * Usage: php tests/openapi-v1-webhooks.test.php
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

FogTestHarness::boot('openapi-v1-webhooks');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-openapi-v1-webhooks-test');
}
$t = new FogChecks();

$v1 = \FOG\Router\OpenAPI::document(true);
$old = \FOG\Router\OpenAPI::document(false);
$root = dirname(__DIR__) . '/packages/web/src/';

// The thirteen names: three task events, the nine host, image and snapin
// events (#3216), and webhook.test.
$wires = [
    'task.completed', 'task.failed', 'task.canceled',
    'host.created', 'host.updated', 'host.deleted',
    'image.created', 'image.updated', 'image.deleted',
    'snapin.created', 'snapin.updated', 'snapin.deleted',
    'webhook.test'
];
$hooks = $v1['webhooks'] ?? [];
$t->check('the v1 document has the thirteen webhooks, in order', $wires === array_keys($hooks));
$t->check('the unversioned document has no webhooks', !isset($old['webhooks']));
// #2818: the delivery times are date-time on v1 only (ADR 0050 freezes the
// unversioned document). v1 is 3.1: nullable is a type array or an anyOf null arm.
$deliveryOf = static function ($doc) {
    $p = $doc['components']['schemas']['WebhookDelivery']['properties'];
    return [$p['nextAttempt'], $p['attempts']['items']['properties']['time']];
};
$nullable31 = static function ($n) {
    return (is_array($n['type'] ?? null) && in_array('null', $n['type'], true))
        // An anyOf null arm counts only on a node with no `type` of its own
        // (the _to31() rule (c) shape).
        || (!isset($n['type']) && [] !== array_filter((array)($n['anyOf'] ?? []), static function ($a) {
            return 'null' === ($a['type'] ?? null);
        }));
};
list($v1Next, $v1Time) = $deliveryOf($v1);
list($oldNext, $oldTime) = $deliveryOf($old);
$t->check(
    'v1 WebhookDelivery nextAttempt and attempts[].time are nullable date-time',
    'date-time' === ($v1Next['format'] ?? null) && $nullable31($v1Next)
    && 'date-time' === ($v1Time['format'] ?? null) && $nullable31($v1Time)
);
$t->check(
    'the unversioned WebhookDelivery times stay a plain string (no format)',
    !isset($oldNext['format']) && !isset($oldTime['format']) && 'string' === $oldTime['type']
);
$t->check(
    'the names are the sender\'s constants',
    $wires === array_merge(
        [
            (new \ReflectionClassConstant(\FOG\Webhook\Outbox::class, 'TASK_COMPLETED'))->getValue(),
            (new \ReflectionClassConstant(\FOG\Webhook\Outbox::class, 'TASK_FAILED'))->getValue(),
            (new \ReflectionClassConstant(\FOG\Webhook\Outbox::class, 'TASK_CANCELED'))->getValue()
        ],
        \FOG\Webhook\EntityEvents::WIRE_NAMES,
        [(new \ReflectionClassConstant(\FOG\Webhook\Endpoints::class, 'TEST_WIRE'))->getValue()]
    )
);
$t->check('v1 info.version is 1.2.0 (#3216) and the unversioned one stays 1.0.0', '1.2.0' === $v1['info']['version'] && '1.0.0' === $old['info']['version']);

// The header block of the sender.
$senderSrc = (string)file_get_contents($root . 'Service/WebhookSender.php');
preg_match_all("/'(X-FOG-[A-Za-z]+): /", $senderSrc, $m);
$sent = array_values(array_unique($m[1]));
$t->check('the sender sends four X-FOG headers (read from its source)', 4 === count($sent));
$t->check('the sender sends Content-Type: application/json', false !== strpos($senderSrc, "'Content-Type: application/json'"));

$ids = [];
foreach ($hooks as $wire => $item) {
    $op = $item['post'] ?? [];
    $t->check("$wire: one POST and nothing else", ['post'] === array_keys($item));
    $t->check("$wire: tag webhook-event", ['webhook-event'] === ($op['tags'] ?? null));
    $t->check("$wire: security is the empty list", [] === ($op['security'] ?? null) && array_key_exists('security', $op));
    $t->check("$wire: operationId, summary and description are set", '' !== (string)($op['operationId'] ?? '') && '' !== (string)($op['summary'] ?? '') && '' !== (string)($op['description'] ?? ''));
    $ids[] = $op['operationId'] ?? '';
    $names = array_column($op['parameters'] ?? [], 'name');
    $t->check("$wire: the header parameters are the headers the sender sends", $sent === $names);
    $byName = array_column($op['parameters'] ?? [], null, 'name');
    $t->check(
        "$wire: every header is in: header and required",
        [] === array_filter($op['parameters'] ?? [], static function ($p) {
            return 'header' !== $p['in'] || true !== $p['required'];
        })
    );
    $t->check("$wire: X-FOG-Event is an enum of this one name", [$wire] === ($byName['X-FOG-Event']['schema']['enum'] ?? null));
    $t->check("$wire: X-FOG-Delivery is a uuid string", 'string' === $byName['X-FOG-Delivery']['schema']['type'] && 'uuid' === $byName['X-FOG-Delivery']['schema']['format']);
    $t->check(
        "$wire: X-FOG-Delivery says it is the event id, the same across retries and endpoints, and to dedupe",
        false !== strpos($byName['X-FOG-Delivery']['description'], 'event id')
            && false !== strpos($byName['X-FOG-Delivery']['description'], 'every retry')
            && false !== strpos($byName['X-FOG-Delivery']['description'], 'every endpoint')
            && false !== strpos($byName['X-FOG-Delivery']['description'], 'dedupe')
    );
    $t->check("$wire: X-FOG-Timestamp is an integer in Unix seconds", 'integer' === $byName['X-FOG-Timestamp']['schema']['type'] && false !== strpos($byName['X-FOG-Timestamp']['description'], 'Unix seconds'));
    $t->check(
        "$wire: X-FOG-Signature has the v1= pattern",
        '^v1=[0-9a-f]{64}(,v1=[0-9a-f]{64})*$' === $byName['X-FOG-Signature']['schema']['pattern']
    );
    $ref = $op['requestBody']['content']['application/json']['schema']['$ref'] ?? '';
    $schema = $v1['components']['schemas'][substr($ref, strlen('#/components/schemas/'))] ?? [];
    $t->check("$wire: the body is a flat schema of id, type, occurredAt and data, all required, closed", ['id', 'type', 'occurredAt', 'data'] === ($schema['required'] ?? null) && array_keys($schema['properties'] ?? []) === ['id', 'type', 'occurredAt', 'data'] && !isset($schema['allOf']) && false === ($schema['unevaluatedProperties'] ?? null));
    $t->check("$wire: the body type is an enum of this name", [$wire] === ($schema['properties']['type']['enum'] ?? null));
    $t->check("$wire: id is a uuid and occurredAt a date-time", 'uuid' === ($schema['properties']['id']['format'] ?? '') && 'date-time' === ($schema['properties']['occurredAt']['format'] ?? ''));
    $t->check("$wire: the body example type is the header's name", $wire === ($op['requestBody']['content']['application/json']['example']['type'] ?? ''));
    $t->check(
        "$wire: responses are 2XX (10 seconds) and default (the retry schedule)",
        ['2XX', 'default'] === array_keys($op['responses'] ?? [])
            && false !== strpos($op['responses']['2XX']['description'], (string)\FOG\Webhook\Transport::TIMEOUT . ' seconds')
            && false !== strpos($op['responses']['default']['description'], '30 s, 2 min, 10 min, 1 h, 6 h')
            && false !== strpos($op['responses']['default']['description'], 'ADR 0051')
    );
    $d = $op['description'] ?? '';
    foreach (
        [
            'the signing string' => '`{X-FOG-Timestamp}.{X-FOG-Delivery}.{raw body}`',
            'HMAC-SHA256' => 'HMAC-SHA256',
            'the v1= prefix' => '`v1=`',
            'the rotation window' => '24 hours',
            'the replay window' => '300',
            'constant time' => 'constant time',
            'redirects' => 'does not follow redirects',
            'the content type' => 'application/json',
        ] as $what => $needle
    ) {
        $t->check("$wire: the description names $what", false !== strpos($d, $needle));
    }
}
$t->check('the thirteen operationIds are distinct', 13 === count(array_unique($ids)));
$infoText = preg_replace('/\s+/', ' ', $v1['info']['description']);
$t->check(
    'v1 info.description has the webhook section with the signing string',
    false !== strpos($infoText, 'Webhooks (v1 only)') && false !== strpos($infoText, '`{X-FOG-Timestamp}.{X-FOG-Delivery}.{raw body}`')
        && false !== strpos($infoText, '24 hours') && false !== strpos($infoText, '300 seconds') && false !== strpos($infoText, 'constant time')
);
$t->check('the unversioned info.description has no webhook section', false === strpos($old['info']['description'], 'Webhooks (v1 only)'));

// The signing string is the one Signer builds.
$signerSrc = (string)file_get_contents($root . 'Webhook/Signer.php');
$t->check(
    'Signer signs "<timestamp>.<event id>.<body>" with HMAC-SHA256 and a v1= prefix',
    false !== strpos($signerSrc, "'%d.%s.%s'") && false !== strpos($signerSrc, "'sha256'") && false !== strpos($signerSrc, "'v1=' . hash_hmac(")
);
$t->check(
    'Signer joins one signature per secret with a comma',
    false !== strpos($signerSrc, "implode(',', \$out)")
);
$sig = \FOG\Webhook\Signer::sign('s', 5, 'e', 'b');
$t->check('and the value is what the pattern allows', 1 === preg_match('/^v1=[0-9a-f]{64}(,v1=[0-9a-f]{64})*$/', $sig . ',' . $sig));
$t->check('the retry schedule is the sender\'s', [30, 120, 600, 3600, 21600] === (new \ReflectionClassConstant(\FOG\Webhook\RetrySchedule::class, 'DELAYS'))->getValue());

// task `data` is what Outbox::_data() builds.
$dataOf = new \ReflectionMethod(\FOG\Webhook\Outbox::class, '_data');
$dataOf->setAccessible(true);
$withHost = $dataOf->invoke(null, [11, 22, 33, 4]);
$hostless = $dataOf->invoke(null, [11, 0, 33, 4]);
$t->check('Outbox::_data() builds taskID, hostID, taskTypeID and stateID', ['taskID', 'hostID', 'taskTypeID', 'stateID'] === array_keys($withHost));
$t->check('a hostless task sends hostID null', null === $hostless['hostID'] && 22 === $withHost['hostID']);
foreach (['task.completed', 'task.failed', 'task.canceled'] as $wire) {
    $ref = $hooks[$wire]['post']['requestBody']['content']['application/json']['schema']['$ref'];
    $data = $v1['components']['schemas'][substr($ref, strlen('#/components/schemas/'))]['properties']['data'];
    $t->check("$wire: data properties are exactly the keys of Outbox::_data()", array_keys($withHost) === array_keys($data['properties']));
    $t->check("$wire: every data key is required", array_keys($withHost) === $data['required']);
    $types = [];
    foreach ($data['properties'] as $k => $p) {
        $types[$k] = $p['type'];
    }
    $t->check("$wire: the ids are integers and hostID is integer-or-null", ['taskID' => 'integer', 'hostID' => ['integer', 'null'], 'taskTypeID' => 'integer', 'stateID' => 'integer'] === $types);
    $t->check("$wire: data is closed", false === $data['unevaluatedProperties']);
}
// The entity events (#3216): `data` is <class>ID, and `fields` on an update.
foreach (['host', 'image', 'snapin'] as $class) {
    foreach (['created', 'updated', 'deleted'] as $what) {
        $wire = "$class.$what";
        $ref = $hooks[$wire]['post']['requestBody']['content']['application/json']['schema']['$ref'];
        $data = $v1['components']['schemas'][substr($ref, strlen('#/components/schemas/'))]['properties']['data'];
        $keys = 'updated' === $what ? [$class . 'ID', 'fields'] : [$class . 'ID'];
        // #3158, D11: a created event may say it is a restore. Optional.
        $optional = 'created' === $what ? ['restored'] : [];
        $t->check("$wire: data properties are $class" . 'ID' . ('updated' === $what ? ' and fields' : '') . ($optional ? ' and an optional restored' : ''), array_merge($keys, $optional) === array_keys($data['properties']));
        $t->check("$wire: every data key but restored is required and data is closed", $keys === $data['required'] && false === $data['unevaluatedProperties']);
        if ($optional) {
            $t->check("$wire: restored is a boolean", 'boolean' === $data['properties']['restored']['type']);
        }
        $t->check("$wire: the id is an integer", 'integer' === $data['properties'][$class . 'ID']['type']);
    }
    $fields = $v1['components']['schemas']['WebhookEvent' . ucfirst($class) . 'Updated']['properties']['data']['properties']['fields'];
    $t->check("$class.updated: fields is an array of strings", 'array' === $fields['type'] && 'string' === $fields['items']['type']);
}
$offered = $v1['paths']['/webhook']['post']['requestBody']['content']['application/json']['schema']['properties']['events']['items']['enum'] ?? [];
$offeredOld = $old['paths']['/webhook']['post']['requestBody']['content']['application/json']['schema']['properties']['events']['items']['enum'] ?? [];
$t->check('v1 offers the nine entity events in the events enum', [] === array_diff(\FOG\Webhook\EntityEvents::WIRE_NAMES, $offered));
$t->check('the unversioned events enum is unchanged (frozen)', ['task.completed', 'task.failed', 'task.canceled', 'task.*'] === $offeredOld);
// webhook.test `data` is the one Endpoints::testSend() queues.
$send = new \ReflectionMethod(\FOG\Webhook\Endpoints::class, 'testSend');
$lines = file($send->getFileName());
$body = implode('', array_slice($lines, $send->getStartLine() - 1, $send->getEndLine() - $send->getStartLine() + 1));
preg_match_all("/\[\s*'(\w+)'\s*=>\s*\\\$endpointID\s*\]/", $body, $m);
$ref = $hooks['webhook.test']['post']['requestBody']['content']['application/json']['schema']['$ref'];
$data = $v1['components']['schemas'][substr($ref, strlen('#/components/schemas/'))]['properties']['data'];
$t->check('testSend() queues data with one key', 1 === count($m[1]));
$t->check('webhook.test data properties are that key, required, an integer', $m[1] === array_keys($data['properties']) && $m[1] === $data['required'] && 'integer' === $data['properties'][$m[1][0]]['type']);

// D6: the API Documentation page links to the full v1 webhook definitions.
$pageSrc = (string)file_get_contents($root . 'Pages/ApiDocumentation.php');
$t->check(
    'the page names the v1 document, built from webrootbase and the v1 segment',
    false !== strpos($pageSrc, "\$v1Base . '/system/openapi'") && false !== strpos($pageSrc, 'Route::API_V1_SEGMENT')
);
$t->check(
    'the page names the OpenAPI version of both full documents and where the webhook definitions are',
    false !== strpos($pageSrc, "'This page shows a short form of each document. The full documents, with the webhook '")
        && false !== strpos($pageSrc, "'definitions, are here:'")
        && false !== strpos($pageSrc, "sprintf(_('Version 1, OpenAPI %s:'), OpenAPI::OAS_VERSION_V1)")
        && false !== strpos($pageSrc, "sprintf(_('Version 2, OpenAPI %s:'), OpenAPI::OAS_VERSION_V1)")
);
$t->check('the page escapes the URL with Initiator::e', false !== strpos($pageSrc, '\Initiator::e($v1Url)'));

$t->finish();
