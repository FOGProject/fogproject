<?php
/**
 * The body of a webhook delivery, in the version the webhook asks for
 * (ADR 0051, amended 2026-12-22).
 *
 *  - v1 is the stored text, byte for byte, for every event.
 *  - v2 has the names /api/v2 has, for each of the thirteen events.
 *  - `fields` of an update holds v2 property names, sorted. A property that
 *    v2 does not have is left out, and the list can be empty.
 *  - Every data key an event can hold has a v2 name. The keys come from the
 *    v1 document, which tests/openapi-v1-webhooks.test.php holds to the
 *    writers. A new key with no name fails here.
 *
 * Usage: php tests/webhook-event-body.test.php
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

use FOG\Router\V2Entity;
use FOG\Webhook\Endpoints;
use FOG\Webhook\EntityEvents;
use FOG\Webhook\EventBody;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('webhook-event-body');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-webhook-event-body-test');
}
$t = new FogChecks();

$uuid = '123e4567-e89b-42d3-a456-426614174000';
$at = '2026-12-12T16:20:30Z';
$task = ['taskID' => 55, 'hostID' => 7, 'taskTypeID' => 1, 'stateID' => 4];
$cases = [
    'task.completed' => [$task, ['taskId' => 55, 'hostId' => 7, 'typeId' => 1, 'stateId' => 4]],
    'task.failed' => [['hostID' => null] + $task, ['hostId' => null, 'taskId' => 55, 'typeId' => 1, 'stateId' => 4]],
    'task.canceled' => [$task, ['taskId' => 55, 'hostId' => 7, 'typeId' => 1, 'stateId' => 4]],
    'webhook.test' => [['endpoint' => 3], ['webhookId' => 3]],
];
foreach (['host', 'image', 'snapin'] as $class) {
    $cases["$class.created"] = [[$class . 'ID' => 9, 'restored' => true], [$class . 'Id' => 9, 'restored' => true]];
    $cases["$class.updated"] = [[$class . 'ID' => 9, 'fields' => ['description']], [$class . 'Id' => 9, 'fields' => ['description']]];
    $cases["$class.deleted"] = [[$class . 'ID' => 9], [$class . 'Id' => 9]];
}
$wires = array_merge(Endpoints::WIRE_NAMES, [Endpoints::TEST_WIRE]);
$t->check('there is a case for each event', [] === array_diff($wires, array_keys($cases)));
foreach ($cases as $wire => list($stored, $wanted)) {
    // Not the spelling json_encode() makes: a v1 body must not be rebuilt.
    $text = json_encode(['id' => $uuid, 'type' => $wire, 'occurredAt' => $at, 'data' => $stored], JSON_PRETTY_PRINT);
    $t->check("$wire: v1 is the stored text", $text === EventBody::of($text, 'v1'));
    $body = json_encode(
        ['id' => $uuid, 'type' => $wire, 'apiVersion' => 'v2', 'occurredAt' => $at, 'data' => $wanted],
        JSON_UNESCAPED_SLASHES
    );
    $made = EventBody::of($text, 'v2');
    $t->check("$wire: v2 is $body, got $made", $body === $made);
}

// The names in `fields`.
$fields = static function ($wire, array $names) use ($uuid, $at) {
    $class = substr($wire, 0, (int)strpos($wire, '.'));
    $made = json_decode(
        EventBody::of(
            (string)json_encode(['id' => $uuid, 'type' => $wire, 'occurredAt' => $at, 'data' => [$class . 'ID' => 1, 'fields' => $names]]),
            'v2'
        ),
        true
    );

    return $made['data']['fields'];
};
$got = $fields('host.updated', ['ADPass', 'efiexit', 'imageID', 'noSuchField', 'useAD']);
$t->check(
    'host fields have the v2 names, sorted, and one v2 does not have is left out: ' . json_encode($got),
    ['adPass', 'efiExit', 'imageId', 'useAd'] === $got
);
$t->check('image fields too', ['imageTypeId', 'isEnabled'] === $fields('image.updated', ['imageTypeID', 'isEnabled']));
$t->check('snapin fields too', ['reboot', 'runWith'] === $fields('snapin.updated', ['reboot', 'runWith']));
$t->check('a list v2 has no name in is empty', [] === $fields('host.updated', ['noSuchField']));
$raw = EventBody::of('{"id":"x","type":"host.updated","occurredAt":"y","data":{"hostID":1,"fields":["noSuchField"]}}', 'v2');
$t->check('and is a JSON list: ' . $raw, false !== strpos($raw, '"fields":[]'));

// A stored payload no core writer makes. It must not throw: the sender would
// try the delivery again in every pass.
$odd = [
    '"type":"host.updated","occurredAt":"y","data":{"hostID":1,"fields":null}' => '{"hostId":1,"fields":[]}',
    '"type":"host.updated","occurredAt":"y","data":{"hostID":1,"fields":"name"}' => '{"hostId":1,"fields":[]}',
    '"type":"plug.thing","occurredAt":"y","data":{"fields":["name"]}' => '{"fields":[]}',
    '"type":"plug.thing","occurredAt":"y","data":{"foo":1}' => '{}',
    '"type":"plug.thing","occurredAt":"y","data":{}' => '{}',
];
foreach ($odd as $rest => $wanted) {
    try {
        $made = EventBody::of('{"id":"x",' . $rest . '}', 'v2');
    } catch (\Throwable $e) {
        $made = get_class($e) . ': ' . $e->getMessage();
    }
    $t->check("$rest gives data $wanted, got $made", false !== strpos($made, '"data":' . $wanted . '}'));
}
$text = '{"id":"x","type":"plug.thing","occurredAt":"y","data":"text"}';
$t->check('data that is not an object is sent as stored', $text === EventBody::of($text, 'v2'));

// Every property an update can name, against v2.
foreach (EntityEvents::CLASSES as $class => $model) {
    $keys = array_keys((array)(new \ReflectionClass($model))->getDefaultProperties()['databaseFields']);
    $sent = EntityEvents::fieldsOf($class, $keys);
    $known = array_column(V2Entity::fields($class), 'key');
    $wanted = array_keys(array_filter(V2Entity::fields($class), static function (array $field) use ($sent) {
        return in_array($field['key'], $sent, true);
    }));
    sort($wanted);
    $got = $fields($class . '.updated', $sent);
    $t->check("$class: every property v2 has is named", $wanted === $got && [] !== $got);
    echo "note: $class properties an update can name that v2 does not have: "
        . (implode(', ', array_diff($sent, $known)) ?: 'none') . "\n";
}

// Every data key has a name.
$v1 = \FOG\Router\OpenAPI::document(true);
foreach ($wires as $wire) {
    $ref = $v1['webhooks'][$wire]['post']['requestBody']['content']['application/json']['schema']['$ref'];
    $properties = $v1['components']['schemas'][substr($ref, (int)strrpos($ref, '/') + 1)]['properties']['data']['properties'];
    $unnamed = array_filter(array_keys($properties), static function ($key) {
        return null === EventBody::name($key);
    });
    $t->check("$wire: each data key has a v2 name, not: " . implode(', ', $unnamed), [] === $unnamed && [] !== $properties);
}
$t->check('a key with no name says so', null === EventBody::name('noSuchKey'));
// The names of a task event are the ones a v2 task has.
$t->check(
    'a v2 task has hostId, typeId and stateId',
    [] === array_diff(['hostId', 'typeId', 'stateId'], array_keys(V2Entity::fields('task')))
);

$t->finish();
