<?php
/**
 * The names of the v2 OpenAPI document, which SDK generators build types and
 * methods from (ADR 0050, "Operation and schema names").
 *
 *  - A noun comes from the path segment. A plugin class starts with Ext.
 *  - An operationId is <Noun>_<Action>, and no two operations share one. The
 *    core ones are pinned, so a rename is a visible change.
 *  - No two classes share a schema name, and every $ref resolves.
 *  - Every body and every enum is a named component.
 *  - A null belongs to the property, not to the named schema.
 *  - ProblemCode holds the codes of the registry.
 *  - No vendor extension but x-fog-*.
 *  - info.x-fog-version and each tag description are there.
 *  - The document is valid OAS 3.1.
 *
 * Usage: php tests/openapi-v2-names.test.php [--write]
 * --write rewrites tests/fixtures/api-v2-operations.txt.
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Router\ProblemCode;
use FOG\Router\Route;
use FOG\Router\V2Entity;
use FOG\Router\V2Name;
use FOG\Router\V2Routes;
use FOG\Router\V2Service;

FogTestHarness::boot('openapi-v2-names');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-v2-names-test');
}
$t = new FogChecks();
\FOG\Base\FOGBase::$httpproto = 'https';
\FOG\Base\FOGBase::$httphost = 'fog.example.invalid';

// ---- the nouns.
$samples = [
    'hosts' => 'Host',
    'mac-address-associations' => 'MacAddressAssociation',
    'inventories' => 'Inventory',
    'software-statuses' => 'SoftwareStatus',
    'hardware-manufacturer-aliases' => 'HardwareManufacturerAlias',
    'software' => 'Software',
    'history-entries' => 'HistoryEntry',
    'host-directories' => 'HostDirectory',
    'ouis' => 'Oui',
    'pxe-menu-options' => 'PxeMenuOption',
    'operating-systems' => 'OperatingSystem',
    'webhooks' => 'Webhook',
    'image-generations' => 'ImageGeneration',
    'host-fact-states' => 'HostFactState',
    // A plugin class can have these.
    'mac-addresses' => 'MacAddress',
    'box-links' => 'BoxLink',
    'boxes' => 'Box',
    'location-status' => 'LocationStatus',
];
foreach ($samples as $segment => $noun) {
    $got = V2Name::noun($segment);
    $t->check("$segment is $noun, got $got", $noun === $got);
}

// ---- plugin classes, registered before the document is built.
eval(
    'class LocationAssociation extends \FOG\Base\FOGController {'
    . ' protected $databaseTable = "locationAssoc";'
    . ' protected $databaseFields = ["id" => "laID", "name" => "laName"]; }'
    . ' class Widget extends LocationAssociation {} class WidgetList extends LocationAssociation {}'
    . ' class Gadget extends LocationAssociation {} class Gizmo extends LocationAssociation {}'
);
array_push(Route::$validClasses, 'locationassociation', 'widgetlist', 'widget', 'gizmo', 'gadget');
// /ext/gadgets and /ext/gadget are two paths with one noun.
$policy = new class extends \FOG\Base\Hook {
    public $name = 'gadgets';
    public $active = true;
    public function __construct()
    {
    }
    public function policy($arguments)
    {
        $arguments['policies']['gizmo'] = ['v2Path' => 'gadget'];
    }
};
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_CLASS_POLICY', [$policy, 'policy']);
$t->check(
    'a plugin class gives an Ext noun',
    'ExtLocationAssociation' === V2Routes::noun('locationassociation') && 'ExtWidget' === V2Routes::noun('widget')
);

$doc = \FOG\Router\V2OpenAPI::document();
$schemas = $doc['components']['schemas'];
$t->check('the plugin schemas are there', isset($schemas['ExtLocationAssociation'], $schemas['ExtWidgetList']));
// The first class in sorted order keeps a name. The later one gets a number.
foreach (['gadget' => 'ExtGadget', 'gizmo' => 'ExtGadget2', 'widget' => 'ExtWidget', 'widgetlist' => 'ExtWidgetList2'] as $class => $noun) {
    $got = V2Routes::noun($class);
    $t->check("$class is $noun, got $got", $noun === $got);
}
$t->check('ExtWidgetList is still the page of Widget', isset($schemas['ExtWidgetList']['properties']['data']));
$t->check(
    'and WidgetList has its own object and page',
    isset($schemas['ExtWidgetList2']['properties']['id'], $schemas['ExtWidgetList2List']['properties']['data'])
);
$t->check(
    'each gadget path names its own page',
    '#/components/schemas/ExtGadgetList' === ($doc['paths']['/ext/gadgets']['get']['responses']['200']['content']['application/json']['schema']['$ref'] ?? '')
    && '#/components/schemas/ExtGadget2List' === ($doc['paths']['/ext/gadget']['get']['responses']['200']['content']['application/json']['schema']['$ref'] ?? '')
);
// ---- the scopes: every one a client can hold, and what each operation needs.
$scopes = (array)$doc['components']['securitySchemes']['clientCredentials']['flows']['clientCredentials']['scopes'];
$t->check('the scheme lists the scopes a client can hold', \FOG\Util\TokenIssueForm::clientScopeChoices() === array_keys($scopes) && count($scopes) > 100 && isset($scopes['host.view'], $scopes['host.*'], $scopes['agent.enroll']));
$t->check('and says what each one is', [] === array_filter($scopes, static function ($text) {
    return !is_string($text) || '' === $text;
}));
$wrong = $personal = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $verb => $operation) {
        if (!isset($operation['operationId'])) {
            continue;
        }
        $needed = array_values(array_unique(array_filter([$operation['x-fog-permission'] ?? null, $operation['x-fog-token-scope'] ?? null])));
        if ('PeerExportGroupMembershipPage' === substr((string)($operation['responses']['200']['content']['application/json']['schema']['$ref'] ?? ''), 21)) {
            $needed[] = 'host.view';
        }
        // Its handler asks for a second permission (#3571, #3643).
        if (in_array($path, ['/images/{id}/actions/create-wim-edition', '/images/{id}/actions/retry-engine-change'], true)) {
            $needed[] = 'image.edit';
        }
        $open = [] === array_diff($needed, array_keys($scopes));
        if (!$open) {
            $personal[] = strtoupper($verb) . ' ' . $path;
        }
        if (($operation['security'] ?? null) !== ($open ? [['bearerAuth' => []], ['clientCredentials' => $needed]] : [['bearerAuth' => []]])) {
            $wrong[] = strtoupper($verb) . ' ' . $path;
        }
    }
}
$t->check('each operation names its scopes: ' . implode(', ', array_slice($wrong, 0, 5)), [] === $wrong);
$t->check('no client can call the users: ' . count($personal), in_array('GET /users', $personal, true) && !in_array('GET /hosts', $personal, true));
$t->check('an agent token needs two', ['host.create', 'agent.enroll'] === ($doc['paths']['/agent-tokens']['post']['security'][1]['clientCredentials'] ?? null));
$t->check('an image from a WIM file needs two', ['image.create', 'image.edit'] === ($doc['paths']['/images/{id}/actions/create-wim-edition']['post']['security'][1]['clientCredentials'] ?? null));

$t->check(
    'the tag is read-only in an answer and not in a request',
    true === ($doc['components']['schemas']['Host']['properties']['etag']['readOnly'] ?? null)
    && isset($doc['components']['schemas']['HostPatch']['properties']['etag'], $doc['components']['schemas']['HostReplace']['properties']['etag'])
    && !isset($doc['components']['schemas']['HostPatch']['properties']['etag']['readOnly'])
    && !isset($doc['components']['schemas']['HostReplace']['properties']['etag']['readOnly'])
);
$silent = [];
foreach (['/hosts/{id}/tasks' => 'post', '/groups/{id}/tasks' => 'post', '/tasks/{id}' => 'patch', '/scheduled-tasks' => 'post', '/scheduled-tasks/{id}' => 'put', '/boot-pins' => 'post'] as $path => $verb) {
    if (false === strpos((string)($doc['paths'][$path][$verb]['description'] ?? ''), '`tasktype.1`')) {
        $silent[] = $path;
    }
}
$text = static function ($path) use ($doc) {
    return (string)($doc['paths'][$path]['post']['description'] ?? '');
};
$t->check(
    'a start names the scope of firmwareFirst, and only a group one that of conflicts',
    false !== strpos($text('/hosts/{id}/tasks'), '`tasktype.30`') && false !== strpos($text('/groups/{id}/tasks'), '`tasktype.30`')
    && false !== strpos($text('/groups/{id}/tasks'), '`task.task`') && false === strpos($text('/hosts/{id}/tasks'), '`task.task`')
);
$t->check('a write of a task type names its scope: ' . implode(', ', $silent), [] === $silent);

// ---- the token URL is the absolute one v1 publishes.
$t->check(
    'tokenUrl is the v1 one',
    'https://fog.example.invalid' === substr((string)$doc['components']['securitySchemes']['clientCredentials']['flows']['clientCredentials']['tokenUrl'], 0, 27)
    && \FOG\Router\OpenAPI::tokenUrl() === $doc['components']['securitySchemes']['clientCredentials']['flows']['clientCredentials']['tokenUrl']
);
// ---- every POST takes an Idempotency-Key, and can answer 409 while it is in
// use.
$bare = $keys = [];
$secret = [];
foreach (V2Routes::all() as $route) {
    if ($route['secret']) {
        $secret[] = $route['path'];
    }
}
foreach ($doc['paths'] as $path => $item) {
    if (!isset($item['post'])) {
        continue;
    }
    $keyed = in_array(['$ref' => '#/components/parameters/IdempotencyKey'], $item['post']['parameters'] ?? [], true);
    if (!$keyed) {
        $keys[] = $path;
    }
    if ($keyed && !isset($item['post']['responses']['409']['headers']['Retry-After'])) {
        $bare[] = $path;
    }
}
$t->check('every POST names Retry-After on its 409: ' . implode(', ', $bare), [] === $bare);
$t->check('every POST takes a key: ' . implode(', ', $keys), [] === $keys && 4 === count($secret));
// ---- a DELETE reads If-Match when a GET gives the tag, and a rotation waits
// for a lock.
$bare = $untagged = [];
foreach ($doc['paths'] as $path => $item) {
    if (!isset($item['delete'])) {
        continue;
    }
    $match = in_array(['$ref' => '#/components/parameters/IfMatch'], $item['delete']['parameters'], true);
    if (!isset($item['get'])) {
        $untagged[] = $path;
    }
    if ($match !== isset($item['get']) || $match !== isset($item['delete']['responses']['412'])) {
        $bare[] = $path;
    }
}
$t->check('every DELETE with a GET names If-Match and its 412, and no other: ' . implode(', ', $bare), [] === $bare);
sort($untagged);
$t->check('deletions without a paired GET: ' . implode(', ', $untagged), [
    '/agent-tokens/{id}', '/boot-pins/{id}', '/hardware-models/{id}/bios-profiles/{profileId}',
] === $untagged);
foreach ($untagged as $path) {
    $t->check("$path says an If-Match is refused", false !== strpos((string)$doc['paths'][$path]['delete']['responses']['422']['description'], 'request.if_match_refused'));
}
$rotate = $doc['paths']['/webhooks/{id}/actions/rotate-secret']['post']['responses'];
$t->check('a rotation names Retry-After on its 503', isset($rotate['503']['headers']['Retry-After']));
$t->check('and the 400 of a body that is no object', isset($rotate['400']));
foreach ($secret as $path) {
    $post =$doc['paths'][$path]['post'];
    $code = isset($post['responses']['201']) ? '201' : '200';
    $answer = $post['responses'][$code];
    $noun = substr((string)strrchr((string)$answer['content']['application/json']['schema']['$ref'], '/'), 1);
    $member = V2Service::SECRETS[V2Routes::match('POST', str_replace('{id}', '1', $path))[0]['class']];
    $t->check("$path says it is not stored by a cache", isset($answer['headers']['Cache-Control']));
    $t->check("$path takes an Idempotency-Key", in_array(['$ref' => '#/components/parameters/IdempotencyKey'], $post['parameters'], true));
    $t->check("$path names the replay", isset($answer['headers']['Idempotent-Replayed']));
    $t->check("$path answers $noun with its $member", 'Issued' === substr($noun, -6) && in_array($member, $schemas[$noun]['required'], true));
    $t->check("$noun.$member is shown once", false !== strpos((string)$schemas[$noun]['properties'][$member]['description'], 'shown once'));
    $t->check("$path says what to do when the answer is lost", 1 === preg_match('/answer is lost|Never send this request again/', (string)$post['description']));
    $holders = array_keys(array_filter($schemas, static function ($schema) use ($member) {
        return isset($schema['properties'][$member]);
    }));
    if ('token' === $member) {
        // The token of an engine preview is no secret: it names a state (#3691).
        $holders = array_values(array_diff($holders, ['ImageEnginePreview', 'ImageEngineChange']));
    }
    $t->check("no other schema has $member: " . implode(',', $holders), [$noun] === $holders);
}
$nullable = array_keys(array_filter($schemas, static function ($schema) {
    return in_array('null', (array)($schema['type'] ?? []), true);
}));
$t->check('no named schema can itself be null, the property says it: ' . implode(', ', $nullable), [] === $nullable);
$t->check('x-fog-version is the release', FOG_VERSION === ($doc['info']['x-fog-version'] ?? null));
foreach ($doc['tags'] as $tag) {
    $t->check("the tag $tag[name] has a description", '' !== (string)($tag['description'] ?? ''));
}

// ---- one schema name for each thing. A second class with a name would be
// lost without a word, so count the names each class may take.
$names = ['OpenApiDocument', 'Page', 'PageLinks', 'PeerExportVersion', 'Problem', 'ProblemCode', 'ProblemField', 'ServerInformation', 'SnapinFilesUpload', 'StartedTask', 'StartedTasks'];
$names = array_merge($names, ['PeerExportGroupMembershipGroup', 'PeerExportGroupMembershipGroupType',
    'PeerExportGroupMembershipHost', 'PeerExportGroupMembershipHostType']);
$names = array_merge($names, ['PeerExportHostImageAssignment', 'PeerExportInventoryResponse', 'PeerInventoryObservation',
    'PeerInventoryObservationHardware', 'PeerInventoryObservationHost', 'PeerInventoryObservationHostType',
    'PeerInventoryObservationPage', 'PeerInventoryObservationVersion', 'PeerImageAssignmentVersion',
    'PeerSnapinAssignmentVersion', 'PeerExportHostSnapinHost', 'PeerExportHostSnapinHostType',
    'PeerPrinterAssignmentVersion', 'PeerExportHostPrinterHost',
    'PeerHostSettingsVersion', 'PeerExportHostSettings']);
foreach (V2Routes::all() as $route) {
    if ('peerExport' === $route['op']) {
        $name = 'PeerExport' . ('groupassociation' === $route['class'] ? 'GroupMembership' : V2Routes::noun($route['class']));
        array_push($names, $name, $name . 'Page');
    }
    if ('list' !== $route['op']) {
        continue;
    }
    foreach (['', 'List', 'Create', 'Replace', 'Patch', 'TaskStart', 'Field', 'SortField'] as $suffix) {
        $names[] = V2Routes::noun($route['class']) . $suffix;
    }
    foreach (array_keys(\FOG\Router\V2Entity::fields($route['class'])) as $field) {
        $enum = V2Routes::noun($route['class']) . ucfirst($field);
        // A field enum, where the field has one.
        if (isset($schemas[$enum]['enum'])) {
            $names[] = $enum;
        }
    }
}
$names = array_merge($names, ['GroupConflicts', 'ImageVerificationFailures', 'ImageVerificationFailuresItem', 'ImageVerificationFailuresItemProblem',
    'AgentEnrollmentApproval', 'AgentEnrollmentConflictHost', 'AgentEnrollmentDecision', 'AgentEnrollmentReopening', 'AgentSeatRemoval', 'AgentTokenIssued', 'BootPinCreate', 'BootPinIssued', 'WebhookIssued',
    'HardwareModelRuleCondition', 'HardwareModelRuleConditionInput',
    'ImageCaptureFacts', 'ImageCaptureFactsDisk', 'ImageCaptureFactsDiskPartition',
    'ImageCaptureFactsInput', 'ImageCaptureFactsDiskInput', 'ImageCaptureFactsDiskPartitionInput',
    'ImageWimFile', 'ImageWimEdition', 'ImageWimImport', 'ImageWimImported', 'ImageWimEditionCreate', 'ImageWimEditionCreated',
    'FirmwareMinimum', 'FirmwareMinimumChange', 'FirmwareMinimumList',
    'TaskScreen',
    'ImageEnginePreview', 'ImageEngineRefusal', 'ImageEngineChange', 'ImageEngineChanged',
    'ImageEngineDelete', 'ImageEngineJob', 'ImageEngineJobAnswer', 'ImageEngineCanceled',
    'ImagePools', 'ImagePoolNode', 'ImagePoolCurrent', 'ImagePool', 'ImagePoolMove', 'ImagePoolJob', 'ImagePoolFolder', 'ImagePoolJobAnswer', 'ImagePoolCanceled']);
$names = array_merge($names, \FOG\Router\V2OpenAPI::BIOS_PROFILE_SCHEMAS);
$wires = array_merge(\FOG\Webhook\Endpoints::WIRE_NAMES, [\FOG\Webhook\Endpoints::TEST_WIRE]);
foreach ($wires as $wire) {
    $event = 'Event' . V2Name::pascal(str_replace('.', '-', $wire));
    array_push($names, $event, $event . 'Data');
}
foreach (['Event', 'WebhookEventType', 'WebhookSubscription'] as $name) {
    $names[] = $name;
    $t->check("no class may take $name", V2Routes::isSchemaName($name));
}
foreach (array_keys(V2Routes::FILTER_KINDS) as $kind) {
    $names[] = $kind . 'Filter';
    $names[] = $kind . 'FilterOperators';
    $t->check("no class may take {$kind}Filter", V2Routes::isSchemaName($kind . 'Filter'));
}
// A class schema written over a field enum would leave the field naming a
// class. So a field that names a component names an enum or its own object.
$wrong = [];
foreach ($schemas as $name => $schema) {
    foreach ($schema['properties'] ?? [] as $field => $property) {
        // PHP 7.4: substr() of an empty string is false.
        $ref = (string)substr((string)($property['$ref'] ?? $property['anyOf'][0]['$ref'] ?? ''), strlen('#/components/schemas/'));
        if ('' !== $ref && !isset($schemas[$ref]['enum']) && $ref !== $name . 'Data'
            && $ref !== $name . V2Name::pascal($field)
            && !($name === 'BiosProfileCatalogProfile' && $field === 'profile' && $ref === 'BiosProfileRevisionProfile')
            && !in_array($ref, ['ImageCaptureFactsInput', 'ImageEngineJob', 'ImagePool', 'ImagePoolCurrent', 'ImagePoolJob', 'ImageVerificationFailures', 'Page', 'PageLinks'], true)
        ) {
            $wrong[] = "$name.$field is $ref";
        }
    }
}
$t->check('a field names its own component: ' . implode(', ', $wrong), [] === $wrong);
// The live lists have no class. Their three schemas are pinned here: the
// fields, what is required and the values of the enums.
$boot = ['architecture', 'createdTime', 'downloadUrl', 'id', 'name', 'releaseName', 'size', 'tagName', 'type', 'version'];
$enums = ['Architecture' => ['i386', 'x86_64', 'arm64'], 'Type' => ['release', 'development', 'experimental', 'other']];
foreach (['AvailableKernel' => [$boot, ['id']], 'AvailableInitrd' => [$boot, ['id']], 'LogFile' => [['name', 'path'], ['path']]] as $noun => list($fields, $required)) {
    $have = array_keys($schemas[$noun]['properties'] ?? []);
    sort($have);
    $t->check("$noun has its fields: " . implode(',', $have), $fields === $have);
    $t->check("$noun requires " . implode(',', $required), $required === ($schemas[$noun]['required'] ?? null));
    foreach ($schemas[$noun]['properties'] as $field => $property) {
        // An enum lists its values, so it has no example.
        $t->check("$noun.$field says what it is", '' !== (string)($property['description'] ?? '') && isset($property['example']) !== isset($property['$ref']));
    }
    foreach (['', 'List', 'Field', 'SortField'] as $suffix) {
        $names[] = $noun . $suffix;
        $t->check("no class may take $noun$suffix", V2Routes::isSchemaName($noun . $suffix));
    }
    if ('LogFile' !== $noun) {
        foreach ($enums as $suffix => $values) {
            $names[] = $noun . $suffix;
            $t->check("$noun$suffix has its values", $values === ($schemas[$noun . $suffix]['enum'] ?? null));
        }
    }
}
$twice = array_keys(array_filter(array_count_values($names), static function ($count) {
    return $count > 1;
}));
$t->check('no schema name has two meanings: ' . implode(', ', $twice), [] === $twice);
$other = array_diff(array_keys($schemas), $names);
$t->check('every schema has one of those names: ' . implode(', ', $other), [] === $other);

// ---- the operation ids.
$ids = [];
$lines = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        $id = (string)($operation['operationId'] ?? '');
        $t->check("$method $path: $id is <Noun>_<Action>", 1 === preg_match('/^[A-Z][A-Za-z0-9]+_[A-Z][A-Za-z0-9]+$/', $id));
        $t->check("$method $path: $id is there once", !isset($ids[$id]));
        $ids[$id] = "$method $path";
        if (0 !== strpos($path, V2Routes::PLUGIN_PREFIX)) {
            $lines[] = strtoupper($method) . " $path $id";
        }
    }
}
sort($lines);
$file = __DIR__ . '/fixtures/api-v2-operations.txt';
if (in_array('--write', $argv, true)) {
    file_put_contents($file, implode("\n", $lines) . "\n");
}
$pinned = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
$t->check(
    'the operations are the pinned ones: ' . implode('; ', array_slice(array_merge(array_diff($lines, $pinned), array_diff($pinned, $lines)), 0, 6)),
    $lines === $pinned
);
$t->check('a plugin list is named by its Ext noun', isset($ids['ExtLocationAssociation_List']));

// ---- every $ref resolves, every x- is FOG's, every enum is a component.
$lost = $vendor = $inline = [];
$walk = static function ($node, $at) use (&$walk, &$lost, &$vendor, &$inline, $doc) {
    foreach ((array)$node as $key => $value) {
        if ('$ref' === $key) {
            $found = $doc;
            foreach (explode('/', substr((string)$value, 2)) as $step) {
                $found = $found[$step] ?? null;
            }
            if (null === $found) {
                $lost[$value] = true;
            }
            continue;
        }
        if (0 === strpos((string)$key, 'x-') && 0 !== strpos((string)$key, 'x-fog-')) {
            $vendor[$key] = true;
        }
        // components/schemas/<name>/enum is the one place for an enum.
        if ('enum' === $key && 1 !== preg_match('#^/components/schemas/[^/]+$#', $at)) {
            $inline[] = $at;
        }
        if (is_array($value)) {
            $walk($value, "$at/$key");
        }
    }
};
$walk($doc, '');
$t->check('every $ref resolves: ' . implode(', ', array_keys($lost)), [] === $lost);
$t->check('no vendor extension but x-fog-*: ' . implode(', ', array_keys($vendor)), [] === $vendor);
$t->check('every enum is a component: ' . implode(', ', array_slice($inline, 0, 5)), [] === $inline);

// ---- every body is a named component, with no object written inside it.
$bodies = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        $contents = [$operation['requestBody']['content'] ?? []];
        foreach ($operation['responses'] as $response) {
            $contents[] = $response['content'] ?? [];
        }
        foreach ($contents as $content) {
            foreach ($content as $media) {
                if (['$ref'] !== array_keys($media['schema'])) {
                    $bodies["$method $path"] = true;
                }
            }
        }
    }
}
$t->check('every body is a $ref: ' . implode(', ', array_keys($bodies)), [] === $bodies);
$objects = [];
$nested = static function ($node, $at) use (&$nested, &$objects) {
    foreach ($node as $key => $value) {
        if (is_array($value)) {
            if (isset($value['properties']) && 'properties' !== $key) {
                $objects[] = "$at/$key";
            }
            $nested($value, "$at/$key");
        }
    }
};
foreach ($schemas as $name => $schema) {
    $nested($schema, $name);
}
$t->check('no object inside a schema: ' . implode(', ', $objects), [] === $objects);

// ---- no union of an object is written in a path: each is a component.
$unions = [];
$union = static function ($node, $at) use (&$union, &$unions) {
    foreach ($node as $key => $value) {
        if (!is_array($value)) {
            continue;
        }
        if ('oneOf' === $key || 'anyOf' === $key) {
            foreach ($value as $arm) {
                if (isset($arm['properties']) || in_array('object', (array)($arm['type'] ?? []), true)) {
                    $unions[] = "$at/$key";
                }
            }
        }
        $union($value, "$at/$key");
    }
};
$union($doc['paths'], '');
$t->check(
    count($unions) . ' unions of an object are inline, first: ' . implode(', ', array_slice($unions, 0, 2)),
    [] === $unions
);

// ---- the rate limit headers: every answer after the caller is counted. A
// 401 always comes before.
$bare = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        foreach ($operation['responses'] as $status => $response) {
            if ((401 !== (int)$status) !== isset($response['headers']['RateLimit'], $response['headers']['RateLimit-Policy'])) {
                $bare[] = "$method $path $status";
            }
        }
    }
}
$t->check(
    count($bare) . ' answers name the wrong rate limit headers: ' . implode(', ', array_slice($bare, 0, 3)),
    [] === $bare
);

// ---- the problem codes.
$codes = $schemas['ProblemCode']['enum'] ?? [];
$t->check('ProblemCode is the registry', ProblemCode::all(true) === $codes);
$t->check('it holds every core code', [] === array_diff(array_keys(ProblemCode::core()), $codes));
// A not-found code is the noun of its class in snake_case. v1 keeps its own.
$wanted = array_map(static function ($path) {
    $noun = V2Name::noun(str_replace('ext/', '', trim($path, '/')));

    return (0 === strpos($path, V2Routes::PLUGIN_PREFIX) ? 'ext_' : '')
        . strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $noun)) . '.not_found';
}, array_diff(array_keys(array_filter($doc['paths'], static function ($path) {
    return false === strpos($path, '{');
}, ARRAY_FILTER_USE_KEY)), array_merge(
    // A live list has no class, so no object of one is ever missing.
    ['/openapi', '/server-information', '/ext/gadget', '/ext/widget-lists', '/available-kernels', '/available-initrds'],
    array_map([\FOG\Router\V2PeerExport::class, 'pathOf'], array_keys(\FOG\Router\V2PeerExport::KEYS))
)));
$wanted = array_merge($wanted, [
    'ext_gadget2.not_found', 'ext_widget_list2.not_found', 'route.not_found', 'group_association.not_found', 'user_group_member.not_found',
    'role_user_group_association.not_found', 'role_user_association.not_found', 'multicast_session_association.not_found',
    // The core codes of the storage pool routes and the image store routes,
    // which are not on v2 (#4095, #4248).
    'storage_pool.not_found', 'image_store.not_found',
]);
$found = array_filter($codes, static function ($code) {
    return '.not_found' === substr($code, -10);
});
$t->check(
    'the not-found codes have the v2 nouns: ' . implode(', ', array_merge(array_diff($found, $wanted), array_diff($wanted, $found))),
    [] === array_diff($found, $wanted) && [] === array_diff($wanted, $found) && in_array('image_generation.not_found', $found, true)
);
\FOG\Router\ApiVersion::setV2(true);
$t->check('every code in it is registered on v2', [] === array_filter($codes, static function ($code) {
    return !ProblemCode::isRegistered($code);
}));
$t->check('and the v1 name of a class is not', !ProblemCode::isRegistered('imagearchive.not_found'));
$t->check(
    'the answer has the code of the document',
    'image_generation.not_found' === json_decode(\FOG\Router\Problem::notFound('imagearchive'), true)['code']
);
\FOG\Router\ApiVersion::setV2(false);
$t->check(
    'v1 keeps its codes',
    in_array('imagearchive.not_found', ProblemCode::all(), true) && !in_array('image_generation.not_found', ProblemCode::all(), true)
    && ProblemCode::isRegistered('imagearchive.not_found') && !ProblemCode::isRegistered('image_generation.not_found')
    && 'imagearchive.not_found' === json_decode(\FOG\Router\Problem::notFound('imagearchive'), true)['code']
);

// ---- the flags, the named values and the columns nothing reads.
$bad = [];
foreach (['Host.useAd', 'Plugin.state', 'Plugin.installed', 'Snapin.reboot', 'StorageNode.isMaster', 'StorageNode.isEnabled', 'Task.isForced', 'Task.shutdown', 'ScheduledTask.isGroupTask', 'ScheduledTask.isActive', 'ScheduledTask.shutdown'] as $where) {
    list($noun, $field) = explode('.', $where);
    foreach (['', 'Create', 'Replace', 'Patch'] as $body) {
        $property = $schemas[$noun . $body]['properties'][$field] ?? null;
        if (null !== $property && ('boolean' !== $property['type'] || isset($property['maxLength']) || !is_bool($property['default'] ?? true))) {
            $bad[] = "$noun$body.$field";
        }
    }
    $list = array_column($doc['paths'][V2Routes::pathOf(strtolower($noun))]['get']['parameters'], null, 'name');
    if ('#/components/schemas/BooleanFilter' !== ($list['filter']['schema']['properties'][$field]['$ref'] ?? '')) {
        $bad[] = "$noun filter $field";
    }
}
$t->check('a flag is a boolean: ' . implode(', ', $bad), [] === $bad);
$t->check('a new schedule is on by default', true === ($schemas['ScheduledTaskCreate']['properties']['isActive']['default'] ?? null));
$t->check(
    'an image format is one of its names, and never null',
    ['partclone-gzip', 'partimage', 'partclone-gzip-split', 'partclone-uncompressed', 'partclone-uncompressed-split', 'partclone-zstd', 'partclone-zstd-split'] === ($schemas['ImageFormat']['enum'] ?? null)
    && '#/components/schemas/ImageFormat' === ($schemas['Image']['properties']['format']['$ref'] ?? '')
    && !isset($schemas['ImagePatch']['properties']['format']['maxLength'])
);
$t->check(
    'the boot entry cleanup of an image is 0, 1 or 2',
    ['type' => 'integer', 'enum' => [0, 1, 2], 'format' => 'int32'] === ($schemas['ImageCleanBootEntries'] ?? null)
    && '#/components/schemas/ImageCleanBootEntries' === ($schemas['ImagePatch']['properties']['cleanBootEntries']['$ref'] ?? '')
);
// A tinyint(1) reads as a boolean, so one that holds a third value lies (#4049).
$t->check(
    'the disk choice of a task is 0, 1 or 2',
    ['type' => 'integer', 'enum' => [0, 1, 2], 'format' => 'int32'] === ($schemas['TaskDiskSelect'] ?? null)
    && '#/components/schemas/TaskDiskSelect' === ($schemas['TaskPatch']['properties']['diskSelect']['$ref'] ?? '')
);
$t->check('the data state of an image is a number', 'integer' === ($schemas['Image']['properties']['dataState']['type'] ?? ''));
// Each of these is on or off only, whatever its name says.
$twoValues = ['Group.autoSpeedSplit', 'ModuleAssociation.state', 'Plugin.state', 'Snapin.packType'];
$states = [];
foreach (V2Routes::groups() as $classes) {
    foreach (array_keys($classes) as $class) {
        foreach (V2Entity::fields($class) as $name => $field) {
            $where = V2Routes::noun($class) . '.' . $name;
            if (null === $field['schema'] && 'Boolean' === V2Entity::filterKind($field)
                && preg_match('/(state|stage|mode|type|kind|level|select|split|status|phase|policy)$/i', $name)
                && !in_array($where, $twoValues, true)
            ) {
                $states[] = $where;
            }
        }
    }
}
$t->check(
    'a boolean named as a state or a choice has two values. Check what the code stores: add it to $twoValues, or make the column a tinyint(4): '
    . implode(', ', $states),
    [] === $states
);
$text = (string)($schemas['HardwareModelPatch']['properties']['firmwarePolicy']['description'] ?? '');
$t->check(
    'a firmware policy has a name for the setting: ' . $text,
    ['inherit', 'off', 'required', 'none'] === ($schemas['HardwareModelFirmwarePolicy']['enum'] ?? null)
    && false !== strpos($text, 'inherit') && false === strpos($text, '400') && false === strpos($text, 'empty')
);
$t->check('no field that nothing reads', !isset($schemas['Plugin']['properties']['pAnon5']) && !isset($schemas['Task']['properties']['nfsFailures']));
// ---- the operators each kind of filter takes.
$takes = [];
foreach (['Boolean', 'Name', 'Day', 'Date', 'Integer', 'Text'] as $kind) {
    $takes[$kind] = implode(' ', array_keys($schemas[$kind . 'FilterOperators']['properties'] ?? []));
}
$t->check(
    'each filter names its operators: ' . json_encode($takes),
    ['Boolean' => 'ne', 'Name' => 'ne', 'Day' => 'gt gte lt lte ne', 'Date' => 'gt gte lt lte ne', 'Integer' => 'gt gte lt lte ne', 'Text' => 'gt gte lt lte ne like'] === $takes
);
$days = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item['get']['parameters'] ?? [] as $parameter) {
        foreach ('filter' === ($parameter['name'] ?? '') ? $parameter['schema']['properties'] : [] as $field => $property) {
            $answer = $schemas[V2Name::noun(substr($path, 1))]['properties'][$field] ?? [];
            if ('#/components/schemas/DayFilter' === $property['$ref'] || 'date' === ($answer['format'] ?? '')) {
                $days["$path $field"] = [substr($property['$ref'], 21), $answer['format'] ?? ''];
            }
        }
    }
}
$t->check(
    'a day has its own filter: ' . json_encode($days),
    isset($days['/host-software installDate'], $days['/user-tracking-entries date']) && [['DayFilter', 'date']] === array_values(array_unique($days, SORT_REGULAR))
    && 'date' === ($schemas['DayFilter']['oneOf'][0]['format'] ?? '')
);
// ---- the upload: a list, or one file.
$upload = $schemas['SnapinFilesUpload'];
$t->check(
    'an upload takes snapinFiles[] or one snapinFiles',
    'array' === ($upload['properties']['snapinFiles[]']['type'] ?? '')
    && ['string', 'binary'] === [$upload['properties']['snapinFiles']['type'] ?? '', $upload['properties']['snapinFiles']['format'] ?? '']
    && 1 === ($upload['minProperties'] ?? 0) && 1 === ($upload['maxProperties'] ?? 0)
);
$t->check(
    'and says that a repeated snapinFiles loses files',
    false !== strpos((string)($doc['paths']['/storage-groups/{id}/snapin-files']['post']['description'] ?? ''), 'only the last')
);
$t->check(
    'Problem.code is a ProblemCode',
    '#/components/schemas/ProblemCode' === ($schemas['Problem']['properties']['code']['$ref'] ?? '')
);

$t->check(
    'errors[].code is a ProblemCode',
    '#/components/schemas/ProblemCode' === ($schemas['ProblemField']['properties']['code']['$ref'] ?? '')
);

// ---- the events a strict consumer reads, and a create-only field.
$closed = array_filter(array_keys($schemas), static function ($name) use ($schemas) {
    return 0 === strpos($name, 'Event') && isset($schemas[$name]['unevaluatedProperties']);
});
$t->check('an event and its data may gain a member: ' . implode(', ', $closed), [] === $closed);
$t->check(
    'a create-only field does not carry the v1 text',
    false === strpos((string)json_encode($schemas['RegistrationProfileReplace']['properties']['nextNumber']), 'ignored')
);

// ---- a field the server sets is readOnly in a write body too, so that a
// generator leaves it out of the type it writes.
$unmarked = $listed = [];
$once = 'It is set on create. A later write may leave it out, or send the stored value.';
foreach (V2Routes::all() as $route) {
    if ('list' !== $route['op']) {
        continue;
    }
    $noun = V2Routes::noun($route['class']);
    $modes = [];
    foreach (\FOG\Router\V2Entity::fields($route['class']) as $field => $def) {
        $modes[$field] = $def['mode'];
    }
    foreach (\FOG\Router\V2Entity::relations($route['class']) as $field => $relation) {
        $modes[$field] = $relation['mode'] ?? \FOG\Router\V2Entity::WRITABLE;
    }
    foreach (['Replace', 'Patch'] as $body) {
        if (!isset($schemas[$noun . $body])) {
            continue;
        }
        foreach ($schemas[$noun . $body]['properties'] as $field => $property) {
            $set = in_array($modes[$field], [\FOG\Router\V2Entity::READ_ONLY, \FOG\Router\V2Entity::CREATE_ONLY], true);
            // The tag is a precondition in a request, so it is not readOnly there.
            if (($set && \FOG\Router\V2Entity::TAG_FIELD !== $field) !== !empty($property['readOnly'])
                || (\FOG\Router\V2Entity::CREATE_ONLY === $modes[$field])
                !== (false !== strpos((string)($property['description'] ?? ''), $once))
            ) {
                $unmarked[] = "$noun$body.$field";
            }
            if ($set && in_array($field, $schemas[$noun . $body]['required'] ?? [], true)) {
                $listed[] = "$noun$body.$field";
            }
        }
    }
    foreach ($schemas[$noun . 'Create']['properties'] ?? [] as $field => $property) {
        if (!empty($property['readOnly'])) {
            $unmarked[] = $noun . "Create.$field";
        }
    }
}
$t->check(count($unmarked) . ' write fields are marked wrong: ' . implode(', ', array_slice($unmarked, 0, 4)), [] === $unmarked);
$t->check('no required list names a readOnly field: ' . implode(', ', $listed), [] === $listed);

// ---- closed value sets. Each is an open enum built from the source constant.
$enumOf = static function ($schema, $field) use ($schemas) {
    $property = $schemas[$schema]['properties'][$field] ?? [];
    $property = $property['items'] ?? $property;
    $ref = (string)($property['$ref'] ?? $property['anyOf'][0]['$ref'] ?? '');

    return $schemas[substr($ref, strrpos("/$ref", '/'))] ?? [];
};
$sets = [
    'WebhookDelivery.state' => \FOG\Items\WebhookDelivery::STATES,
    'WebhookEvent.wireName' => $wires,
    'Webhook.events' => array_merge(\FOG\Webhook\Endpoints::WIRE_NAMES, ['task.*']),
    'AgentWake.status' => ['pending', 'sent', 'failed', 'expired'],
    'BundleItem.type' => \FOG\Items\BundleItem::TYPES,
    'BundleItem.state' => array_merge([''], \FOG\Items\Software::STATES),
    'SoftwareAssociation.state' => array_merge([''], \FOG\Items\Software::STATES),
    'GroupSoftwareAssociation.state' => array_merge([''], \FOG\Items\Software::STATES),
    'Software.state' => \FOG\Items\Software::STATES,
    'Software.backend' => array_keys(\FOG\Items\Software::BACKENDS),
    'Software.detectType' => array_merge([''], \FOG\Items\Software::DETECT_TYPES),
    'SoftwareStatus.status' => array_merge([''], \FOG\Agent\SoftwareSet::STATUSES, \FOG\Agent\Snapins::OUTCOMES),
    'SnapinTask.status' => array_merge([''], \FOG\Agent\Snapins::SNAPIN_OUTCOMES, array_diff(\FOG\Agent\Snapins::STATUSES, ['ran'])),
    'FileDeletion.pathType' => ['Image', 'Snapin'],
    'HistoryEntry.type' => ['', 'update', 'update_failed', 'delete', 'delete_failed', 'log'],
    'Host.printerLevel' => array_merge([''], \FOG\Assign\Resolver::PRINTER_LEVELS),
    'Host.pingMethod' => ['', 'icmp', 'tcp'],
    // Null until the first report, never empty.
    'Host.sbState' => \FOG\Boot\SecureBootState::all(),
    'Host.sbEnrollVia' => ['', 'db', 'trusted', 'mok', 'mok-pending', 'registration', 'manual'],
    'Host.agentUpdateState' => ['', 'ok', 'pending', 'refused', 'cannot'],
    'Host.authFailCode' => array_merge([''], \FOG\Items\Host::AUTH_FAIL_CODES),
    'Host.softwareLevel' => \FOG\Agent\SoftwareSet::LEVELS,
    'Host.biosExit' => array_merge([''], \FOG\Items\Setting::EXIT_TYPES),
    'Host.efiExit' => array_merge([''], \FOG\Items\Setting::EXIT_TYPES),
    'HostDirectory.kind' => array_merge([''], \FOG\Agent\DirectoryFacts::KINDS),
    'HostSpooler.subsystem' => array_merge([''], \FOG\Agent\PrinterFacts::SUBSYSTEMS),
    'HostUserSession.endReason' => array_merge([''], \FOG\Agent\UserSessions::AGENT_END_REASONS, ['inferred']),
    'ImageGeneration.state' => \FOG\Items\ImageArchive::STATES,
    'ImageRestore.state' => \FOG\Items\ImageRestore::STATES,
    'ImageRestore.checked' => array_merge([''], \FOG\Items\ImageRestore::CHECKED),
    'ImageVerificationFailuresItem.problem' => \FOG\Util\ImageIntegrity::PROBLEMS,
    'TaskLog.type' => ['state', 'error', 'warning'],
    'UserTrackingEntry.action' => ['', '0', '1', '99'],
    'Snapin.os' => \FOG\Items\Snapin::OSES,
    'Printer.config' => array_merge([''], \FOG\Items\Printer::TYPES),
    'ScheduledTask.type' => \FOG\Items\ScheduledTask::TYPES,
];
$bad = [];
foreach ($sets as $where => $values) {
    list($schema, $field) = explode('.', $where);
    $component = $enumOf($schema, $field);
    $got = $component['enum'] ?? [];
    $want = array_values(array_unique($values));
    sort($got);
    sort($want);
    if ($got !== $want || false === strpos((string)($component['description'] ?? ''), 'The list is open')) {
        $bad[] = $where;
    }
}
$t->check(count($bad) . ' value sets are not their open enum: ' . implode(', ', $bad), [] === $bad);

// A new format or policy needs a name in v2, or v2 answers its stored text and
// refuses it on a write.
$stored = static function ($class, $key) {
    $texts = array_map('strval', array_merge(...array_values(\FOG\Router\V2Entity::NAMED[$class][$key])));
    sort($texts);

    return $texts;
};
$formats = array_map('strval', array_merge([''], range(\FOG\Items\Image::FORMAT_MIN, \FOG\Items\Image::FORMAT_MAX)));
sort($formats);
$policies = \FOG\Util\FirmwareApproval::POLICIES;
sort($policies);
$t->check('every image format has a v2 name', $formats === $stored('image', 'format'));
$t->check('every firmware policy has a v2 name', $policies === $stored('hardwaremodel', 'firmwarePolicy'));

// A constant that the writers do not use can drift from them, so read them.
$src = dirname(__DIR__) . '/packages/web/src/';
$written = static function ($pattern, array $files) use ($src) {
    $out = [];
    foreach ($files as $file) {
        preg_match_all($pattern, (string)file_get_contents($src . $file), $m);
        $out = array_merge($out, $m[1]);
    }

    return array_values(array_unique($out));
};
foreach (
    [
        'webhook delivery states' => [
            \FOG\Items\WebhookDelivery::STATES,
            $written("/(?:wdlState` = \\\\?'|_setDelivery\\([^,]+, ')([a-z]+)/", ['Service/WebhookSender.php', 'Webhook/Endpoints.php']),
        ],
        'image generation states' => [
            \FOG\Items\ImageArchive::STATES,
            $written("/iaState` = '([a-z]+)'/", ['Managers/ImageArchiveManager.php']),
        ],
        'image restore states' => [
            \FOG\Items\ImageRestore::STATES,
            $written("/(?:irState` = '|set\\('state', ')([a-z]+)/", ['Managers/ImageRestoreManager.php', 'Util/ImageGenerations.php']),
        ],
        'verification problems' => [
            \FOG\Util\ImageIntegrity::PROBLEMS,
            $written("/'problem' => '([a-z]+)'/", ['Service/ImageVerify.php']),
        ],
        'authentication failure codes' => [
            \FOG\Items\Host::AUTH_FAIL_CODES,
            $written("/\\\$code = '([a-z]+)';/", ['Base/FOGPage.php']),
        ],
        'printer types' => [
            \FOG\Items\Printer::TYPES,
            $written("/'(\\w+)' => _\\('[^']*Printer'\\)/", ['Items/Printer.php']),
        ],
        'schedule types' => [
            \FOG\Items\ScheduledTask::TYPES,
            array_merge(
                $written("/\\? '([SC])' :/", ['Pages/HostManagement.php', 'Pages/GroupManagement.php']),
                $written("/\\? '[SC]' : '([SC])'/", ['Pages/HostManagement.php', 'Pages/GroupManagement.php'])
            ),
        ],
    ] as $what => $pair
) {
    list($constant, $found) = $pair;
    $t->check(
        "the writers of the $what use the constant's values: " . implode(',', $found),
        [] !== $found && [] === array_diff($found, $constant)
    );
}

// ---- an example for each pattern, and it matches.
$without = [];
$patterned = 0;
$examples = static function ($node, $at) use (&$examples, &$without, &$patterned) {
    if (isset($node['pattern']) && is_string($node['pattern'])) {
        $patterned++;
        if (!isset($node['example']) || 1 !== preg_match("\x01" . $node['pattern'] . "\x01u", (string)$node['example'])) {
            $without[] = $at;
        }
    }
    foreach ($node as $key => $value) {
        if (is_array($value)) {
            $examples($value, "$at/$key");
        }
    }
};
$examples($doc, '');
$t->check(
    count($without) . " of $patterned patterns have no example that matches: " . implode(', ', array_slice($without, 0, 3)),
    $patterned > 0 && [] === $without
);

// ---- the webhooks, the same events as v1.
$v1 = \FOG\Router\OpenAPI::document(true);
// A rule's manufacturer may be null (any), and a create still names it (#3584).
foreach ([
    'v2' => [$schemas['HardwareModelRuleCreate'], 'manufacturerId', $schemas['HardwareModelRuleSource']],
    'v1' => [$v1['components']['schemas']['Hardwaremodelrule'], 'manufacturerID', $v1['components']['schemas']['Hardwaremodelrule']['properties']['source']],
] as $version => list($create, $field, $source)) {
    $t->check(
        "$version: the manufacturer of a rule is required and nullable",
        in_array($field, $create['required'], true) && ['integer', 'null'] === $create['properties'][$field]['type']
    );
    $t->check("$version: the document names every source", \FOG\Util\HardwareModelMatcher::SOURCES === $source['enum']);
}
$old = \FOG\Router\OpenAPI::document(false)['components']['schemas']['Hardwaremodelrule'];
$t->check(
    'unversioned: the document names every source, and the manufacturer of a rule is required and nullable',
    \FOG\Util\HardwareModelMatcher::SOURCES === $old['properties']['source']['enum']
        && in_array('manufacturerID', $old['required'], true)
        && true === ($old['properties']['manufacturerID']['nullable'] ?? null)
);
// A cursor sort needs a column that is never null.
$t->check(
    'v2: no sort by the manufacturer of a rule, and the others stay',
    !preg_grep('/manufacturerId/', $schemas['HardwareModelRuleSortField']['enum'])
        && in_array('modelId', $schemas['HardwareModelRuleSortField']['enum'], true)
);
$hooks = $doc['webhooks'] ?? [];
$t->check('the v2 webhooks are the v1 ones', $wires === array_keys($v1['webhooks']) && $wires === array_keys($hooks));
$bad = [];
foreach ($hooks as $wire => $item) {
    $event = 'Event' . V2Name::pascal(str_replace('.', '-', $wire));
    $text = (string)($item['post']['description'] ?? '') . ($item['post']['responses']['default']['description'] ?? '');
    $ref = (string)$v1['webhooks'][$wire]['post']['requestBody']['content']['application/json']['schema']['$ref'];
    $v1Data = $v1['components']['schemas'][substr($ref, strrpos($ref, '/') + 1)]['properties']['data'];
    if ('#/components/schemas/' . $event !== ($item['post']['requestBody']['content']['application/json']['schema']['$ref'] ?? '')
        || $wire !== ($schemas[$event]['properties']['type']['const'] ?? null)
        || '#/components/schemas/' . $event . 'Data' !== ($schemas[$event]['properties']['data']['$ref'] ?? '')
        || array_map([\FOG\Webhook\EventBody::class, 'name'], array_keys($v1Data['properties'])) !== array_keys($schemas[$event . 'Data']['properties'] ?? [])
        || array_map([\FOG\Webhook\EventBody::class, 'name'], $v1Data['required']) !== ($schemas[$event . 'Data']['required'] ?? null)
        || 'v2' !== ($schemas[$event]['properties']['apiVersion']['const'] ?? null)
        || ['id', 'type', 'apiVersion', 'occurredAt', 'data'] !== ($schemas[$event]['required'] ?? null)
        || ['id', 'type', 'apiVersion', 'occurredAt', 'data'] !== array_keys($schemas[$event]['properties'])
        || false !== strpos($text, '/webhook/')
        // The names of the v1 body are in no text of the v2 one.
        || 1 === preg_match('/\w+ID\b|data\.endpoint|version 1 uses/', $text . json_encode($schemas[$event]) . json_encode($schemas[$event . 'Data'] ?? null))
        || false === strpos((string)($item['post']['description'] ?? ''), '`apiVersion: v1`')
    ) {
        $bad[] = $wire;
    }
}
$t->check('each webhook has its body, its data and the v2 paths: ' . implode(', ', $bad), [] === $bad && [] !== $hooks);
$t->check('the envelope has the version', 'v2' === ($schemas['Event']['properties']['apiVersion']['const'] ?? null) && in_array('apiVersion', $schemas['Event']['required'] ?? [], true));
$t->check('a webhook names its versions', ['v1', 'v2'] === ($schemas['WebhookApiVersion']['enum'] ?? null) && 'v1' === ($schemas['WebhookPatch']['properties']['apiVersion']['default'] ?? null));
$t->check('one made here gets v2 bodies', 'v2' === ($schemas['WebhookCreate']['properties']['apiVersion']['default'] ?? null));
$t->check('and says what they are',false !== strpos((string)($schemas['Webhook']['properties']['apiVersion']['description'] ?? ''), 'version 1 document'));
$t->check('`fields` says that it can be empty', false !== strpos((string)($schemas['EventHostUpdatedData']['properties']['fields']['description'] ?? ''), 'can be empty'));
$t->check('the envelope type is WebhookEventType', '#/components/schemas/WebhookEventType' === ($schemas['Event']['properties']['type']['$ref'] ?? ''));
$t->check('and WebhookEventType is the event names', $wires === ($schemas['WebhookEventType']['enum'] ?? null));

// ---- a date filter says what the server reads.
$date = $schemas['DateFilter']['oneOf'][0] ?? [];
$t->check(
    'a date filter is a date-time, with an example the server takes',
    'date-time' === ($date['format'] ?? '')
    && null !== \FOG\Router\V2Entity::instant($date['example'] ?? null, 'datetime')
    && false === strpos((string)($schemas['DateFilter']['description'] ?? ''), 'YYYY-MM-DD')
    && $date === ($schemas['DateFilterOperators']['properties']['gt'] ?? null)
);

// ---- an object schema requires only id, and says when the rest is there.
$said = $missing = [];
foreach (V2Routes::all() as $route) {
    if ('list' !== $route['op']) {
        continue;
    }
    $noun = V2Routes::noun($route['class']);
    if (false === strpos((string)($schemas[$noun]['description'] ?? ''), 'Without the `fields` parameter the answer holds every property.')) {
        $said[] = $noun;
    }
    // The answer of a row that holds nothing but its id has every property.
    // Null columns, and the one hidden column a computed field reads.
    $stored = ['id' => 1, 'prevSecretEnc' => null];
    foreach (\FOG\Router\V2Entity::fields($route['class']) as $def) {
        $stored += [$def['key'] => null];
    }
    $row = \FOG\Router\V2Entity::rows($route['class'], [$stored], null, [1 => '"tag"'])[0];
    $diff = array_diff(array_keys($schemas[$noun]['properties']), array_keys($row));
    if ($diff) {
        $missing[] = $noun . ':' . implode('/', $diff);
    }
}
$t->check(count($said) . ' object schemas do not say it: ' . implode(', ', array_slice($said, 0, 3)), [] === $said);
$t->check('and it is true: ' . implode(', ', $missing), [] === $missing);

// ---- OAS 3.1, as tests/openapi-31-validates.test.php checks v1.
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_readable($autoload)) {
    require_once $autoload;
}
$t->check(
    'opis/json-schema is installed (composer install at the repo root)',
    class_exists('\Opis\JsonSchema\Validator')
);
if (class_exists('\Opis\JsonSchema\Validator')) {
    $schema = json_decode(
        (string)preg_replace(
            '/"\$dynamicRef":\s*"#meta"/',
            '"$ref": "#/$defs/schema"',
            (string)file_get_contents(__DIR__ . '/fixtures/oas-3.1-schema.json')
        )
    );
    $validator = new \Opis\JsonSchema\Validator();
    $validator->setMaxErrors(20);
    $validator->parser()->setOption('allowDefaults', false);
    $validator->resolver()->registerRaw($schema);
    $result = $validator->validate(json_decode((string)json_encode($doc)), $schema->{'$id'});
    if (!$result->isValid()) {
        $formatter = new \Opis\JsonSchema\Errors\ErrorFormatter();
        echo 'validation errors: ' . substr((string)json_encode($formatter->format($result->error(), false)), 0, 3000) . "\n";
    }
    $t->check('the v2 document validates against the OAS 3.1 schema', $result->isValid());

    // ---- the bodies the sender sends a v2 webhook, against their schemas.
    // They come from what Outbox and testSend() store
    // (tests/webhook-outbox.test.php).
    $when = new \DateTime('2026-12-12 10:20:30', new \DateTimeZone('America/Chicago'));
    $uuid = \FOG\Webhook\Outbox::uuid();
    $data = new \ReflectionMethod(\FOG\Webhook\Outbox::class, '_data');
    $data->setAccessible(true);
    $bodies = [
        'EventTaskCompleted' => \FOG\Webhook\Outbox::envelope($uuid, 'task.completed', $when, $data->invoke(null, [55, 7, 1, 4])),
        'EventTaskFailed' => \FOG\Webhook\Outbox::envelope($uuid, 'task.failed', $when, $data->invoke(null, [55, 0, 1, 4])),
        'EventHostUpdated' => \FOG\Webhook\Outbox::envelope($uuid, 'host.updated', $when, ['hostID' => 7, 'fields' => ['imageID']]),
        'EventWebhookTest' => \FOG\Webhook\Outbox::envelope($uuid, 'webhook.test', $when, ['endpoint' => 3]),
    ];
    $root = json_decode((string)json_encode(['$id' => 'https://fog.example.invalid/v2', 'components' => $doc['components']]));
    $validator->resolver()->registerRaw($root);
    foreach ($bodies as $name => $body) {
        $body = json_decode(\FOG\Webhook\EventBody::of((string)json_encode($body), 'v2'), true);
        foreach ([$name, 'Event'] as $against) {
            $valid = isset($schemas[$against]) && $validator->validate(
                json_decode((string)json_encode($body)),
                (object)['$ref' => 'https://fog.example.invalid/v2#/components/schemas/' . $against]
            )->isValid();
            $t->check("the $body[type] body is a valid $against", $valid);
        }
    }
}
$t->finish();
