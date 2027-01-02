<?php
/**
 * The OpenAPI document under /api/v1 describes the v1 data layer
 * (ADR 0050 section 9, decision P3-9).
 *
 *  - The v1 document has the v1 server only. The unversioned one has the
 *    bare base only.
 *  - On v1 a tinyint(1) column is boolean and a datetime column is a
 *    nullable date-time. Unversioned keeps integer and the old date-time.
 *  - On v1 a list page has page and links, and no recordsTotal. Unversioned
 *    keeps the DataTables envelope.
 *  - On v1 a create answers 201 with a Location header. Unversioned
 *    answers 200.
 *  - The request body and the filter parameter say a datetime needs a zone.
 *  - Both documents list the same shared paths and preserve their version-only paths.
 *  - The request decides: Problem::$strict selects the v1 document.
 *
 * The unversioned document is also proved unchanged against the tree before
 * the change (only `servers` moved). That is a one-off diff, not a test:
 * a golden of a 6 MB document would fail on every legitimate spec edit.
 *
 * Usage: php tests/openapi-v1-document.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/openapi-schema-nodes.php';

FogTestHarness::boot('openapi-v1-document');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-v1-document-test');
}
$t = new FogChecks();

$v1 = \FOG\Router\OpenAPI::document(true);
$old = \FOG\Router\OpenAPI::document(false);

// servers
$t->check('v1 document has one server', 1 === count($v1['servers']));
$t->check(
    'the v1 server ends in /api/v1',
    1 === preg_match('#/api/v1$#', (string)$v1['servers'][0]['url'])
);
$t->check('unversioned document has one server', 1 === count($old['servers']));
$t->check(
    'the unversioned server is the bare base',
    1 !== preg_match('#/api/v1$#', (string)$old['servers'][0]['url'])
        && $v1['servers'][0]['url'] === $old['servers'][0]['url'] . '/api/v1'
);

// A boolean column. host.pending is tinyint(1).
$vp = $v1['components']['schemas']['Host']['properties']['pending'];
$op = $old['components']['schemas']['Host']['properties']['pending'];
$t->check('v1: a tinyint(1) column is boolean', 'boolean' === ($vp['type'] ?? ''));
$t->check('v1: a boolean default is false, not "0"', false === ($vp['default'] ?? null));
$t->check('unversioned: a tinyint(1) column stays integer', 'integer' === ($op['type'] ?? ''));

// The boot entry cleanup has three values, so it is no boolean (#3989).
foreach (['v1' => $v1, 'unversioned' => $old] as $version => $doc) {
    $cleanup = $doc['components']['schemas']['Image']['properties']['cleanBootEntries'];
    $t->check(
        "$version: cleanBootEntries is the integer 0, 1 or 2 (got " . json_encode($cleanup) . ')',
        'integer' === ($cleanup['type'] ?? '') && [0, 1, 2] === ($cleanup['enum'] ?? null)
    );
}

// So has the data state of an image (#4049).
foreach (['v1' => $v1, 'unversioned' => $old] as $version => $doc) {
    $t->check("$version: dataState is an integer", 'integer' === ($doc['components']['schemas']['Image']['properties']['dataState']['type'] ?? ''));
}

// A schema accepts null in either spelling: 3.0 `nullable: true`, or the
// 3.1 type array that holds 'null'. The v1 document is 3.1, the unversioned
// one 3.0, and a check that reads either asks through this.
$isNullable = function ($def) {
    return true === ($def['nullable'] ?? false)
        || (is_array($def['type'] ?? null) && in_array('null', $def['type'], true));
};
// The non-null type of a schema, in either spelling.
$typeOf = function ($def) {
    $type = $def['type'] ?? '';
    return is_array($type) ? implode('|', array_diff($type, ['null'])) : $type;
};

// A datetime column. host.deployed is a nullable datetime.
$vd = $v1['components']['schemas']['Host']['properties']['deployed'];
$t->check(
    'v1: a datetime column is a nullable date-time',
    'string' === $typeOf($vd) && 'date-time' === $vd['format'] && $isNullable($vd)
);
$t->check(
    'v1: the datetime description names the Z and the zone rule',
    false !== strpos((string)($vd['description'] ?? ''), 'UTC')
        && false !== strpos((string)($vd['description'] ?? ''), 'Z')
        && false !== strpos((string)($vd['description'] ?? ''), '422')
);
// A NOT NULL datetime is still nullable on v1: the unknowable window and a
// zero date answer null. host.createdTime is NOT NULL.
$vc = $v1['components']['schemas']['Host']['properties']['createdTime'];
$oc = $old['components']['schemas']['Host']['properties']['createdTime'];
$t->check('v1: a NOT NULL datetime is nullable too', $isNullable($vc));
$t->check('unversioned: a NOT NULL datetime is not nullable', !$isNullable($oc));
// A v1 date-time is exactly string-or-null, never a wider union.
$wideDatetime = [];
openapi_each_schema($v1, function ($s, $ptr) use (&$wideDatetime) {
    if ('date-time' === ($s['format'] ?? '') && isset($s['type']) && ['string', 'null'] !== $s['type'] && 'string' !== $s['type']) {
        $wideDatetime[] = $ptr;
    }
});
$t->check('no v1 date-time is a wider union than string or null', [] === $wideDatetime);

// The list page.
$vpage = $v1['components']['schemas']['HostPage']['properties'];
$opage = $old['components']['schemas']['HostPage']['properties'];
$t->check('v1 page has data, page and links', isset($vpage['data'], $vpage['page'], $vpage['links']));
$t->check(
    'v1 page.start is nullable',
    $isNullable($vpage['page']['properties']['start'] ?? [])
);
$t->check(
    'v1 links.next and links.prev are nullable',
    $isNullable($vpage['links']['properties']['next'] ?? [])
        && $isNullable($vpage['links']['properties']['prev'] ?? [])
);
$t->check(
    'v1 page has no recordsTotal, _lang, draw or nextUrl',
    !isset($vpage['recordsTotal']) && !isset($vpage['_lang'])
        && !isset($vpage['draw']) && !isset($vpage['nextUrl'])
);
$t->check('v1 page rows are the entity', '#/components/schemas/Host' === ($vpage['data']['items']['$ref'] ?? ''));
$t->check('v1 ListEnvelope has no recordsTotal', !isset($v1['components']['schemas']['ListEnvelope']['properties']['recordsTotal']));
$t->check('unversioned page keeps recordsTotal and _lang', isset($opage['recordsTotal'], $opage['_lang']));

// Create.
$vpost = $v1['paths']['/host']['post']['responses'];
$opost = $old['paths']['/host']['post']['responses'];
$t->check('v1 create documents 201 and no 200', isset($vpost['201']) && !isset($vpost['200']));
$t->check(
    'v1 create 201 has a Location header',
    '#/components/headers/Location' === ($vpost['201']['headers']['Location']['$ref'] ?? '')
);
$t->check(
    'v1 create 201 keeps Idempotent-Replayed and Deprecation',
    isset($vpost['201']['headers']['Idempotent-Replayed'], $vpost['201']['headers']['Deprecation'])
);
$t->check('v1 documents the Location header once', isset($v1['components']['headers']['Location']['description']));
$t->check('unversioned create stays 200', isset($opost['200']) && !isset($opost['201']));
$t->check('unversioned has no Location header', !isset($old['components']['headers']['Location']));

foreach (['TaskRequest' => $old, 'HostTaskRequest' => $v1] as $hostSchema => $document) {
    $schemas = $document['components']['schemas'];
    $generation = $schemas[$hostSchema]['properties']['generation'] ?? [];
    $taskPaths = $document['paths'];
    $t->check('the host task request documents the optional generation in ' . $hostSchema,
        '#/components/schemas/' . $hostSchema === ($taskPaths['/host/{id}/task']['post']['requestBody']['content']['application/json']['schema']['$ref'] ?? '')
        && 'integer' === ($generation['type'] ?? null) && 0 === ($generation['minimum'] ?? null)
        && 2147483647 === ($generation['maximum'] ?? null)
        && !in_array('generation', $schemas[$hostSchema]['required'] ?? [], true));
}
$t->check('the v1 group task request documents the generation of a multicast, in the schema it always named',
    '#/components/schemas/TaskRequest' === ($v1['paths']['/group/{id}/task']['post']['requestBody']['content']['application/json']['schema']['$ref'] ?? '')
    && ($v1['components']['schemas']['HostTaskRequest']['properties']['generation'] ?? null)
        === ($v1['components']['schemas']['TaskRequest']['properties']['generation'] ?? false)
    && false !== strpos($v1['components']['schemas']['TaskRequest']['properties']['generation']['description'] ?? '', 'Multi-Cast task of a host or a group')
    && false !== strpos($v1['components']['schemas']['TaskRequest']['properties']['generation']['description'], 'A group must name that image in `imageID`'));

// Request body and filter.
$vbody = $v1['paths']['/host']['post']['requestBody']['description'] ?? '';
$t->check('v1 create body says a datetime needs a zone', false !== strpos($vbody, 'zone') && false !== strpos($vbody, '422'));
$t->check('unversioned create body has no such note', !isset($old['paths']['/host']['post']['requestBody']['description']));
$vf = $v1['components']['parameters']['filter']['description'];
$of = $old['components']['parameters']['filter']['description'];
$t->check(
    'v1 filter says a datetime operand needs a zone, = and IN included',
    false !== strpos($vf, 'must carry a zone') && false !== strpos($vf, 'IN')
);
$t->check('unversioned filter does not', false === strpos($of, 'must carry a zone'));

// The document follows the shaping rule on every documented column: what
// V1Shape sends for a column kind is what the schema says (decision P3-9).
$columnType = new \ReflectionMethod(\FOG\Router\OpenAPI::class, 'columnType');
$columnType->setAccessible(true);
$seen = ['bool' => 0, 'time' => 0, 'bad' => []];
foreach ($v1['components']['schemas'] as $name => $schema) {
    $table = (string)($schema['x-fog-table'] ?? '');
    foreach ((array)($schema['properties'] ?? []) as $prop => $def) {
        if (!isset($def['x-fog-column']) || '' === $table) {
            continue;
        }
        $kind = \FOG\Router\V1Shape::kind(
            (string)$columnType->invoke(null, $table, $def['x-fog-column'])
        );
        if (\FOG\Router\V1Shape::BOOL === $kind) {
            $seen['bool']++;
            if ('boolean' !== $typeOf($def)) {
                $seen['bad'][] = "$name.$prop is not boolean";
            }
        } elseif (\FOG\Router\V1Shape::DATETIME === $kind || \FOG\Router\V1Shape::TIMESTAMP === $kind) {
            $seen['time']++;
            if ('date-time' !== ($def['format'] ?? '') || !$isNullable($def)) {
                $seen['bad'][] = "$name.$prop is not a nullable date-time";
            }
        } elseif (isset($def['type']) && 'boolean' === $def['type']) {
            $seen['bad'][] = "$name.$prop is boolean but V1Shape sends it as it is";
        }
    }
}
$t->check('some boolean and some datetime columns were checked', $seen['bool'] > 10 && $seen['time'] > 10);
$t->check('every documented column matches the V1Shape rule: ' . implode('; ', array_slice($seen['bad'], 0, 5)), [] === $seen['bad']);

// No v1 entity schema has DT_RowId (decision P3-1, widened). The grid
// columns that remain (mainlink and the *Link anchors) are still sent.
$rowId = [];
foreach ($v1['components']['schemas'] as $name => $schema) {
    if (isset($schema['properties']['DT_RowId'])) {
        $rowId[] = $name;
    }
}
$t->check('no v1 schema has DT_RowId (found: ' . implode(',', array_slice($rowId, 0, 5)) . ')', [] === $rowId);
$t->check('the unversioned Host schema keeps DT_RowId', isset($old['components']['schemas']['Host']['properties']['DT_RowId']));

// v1 prose describes the v1 envelope: links.next, never nextUrl, nextCursor
// or truncated. Unversioned text is unchanged.
$vcur = $v1['components']['parameters']['cursor']['description'];
$vlen = $v1['components']['parameters']['length']['description'];
$vpag = $v1['x-fog-paging']['description'];
$t->check('v1 cursor text names links.next', false !== strpos($vcur, 'links.next'));
$t->check(
    'v1 cursor text has no nextCursor, prevCursor or nextUrl',
    false === strpos($vcur, 'nextCursor') && false === strpos($vcur, 'prevCursor') && false === strpos($vcur, 'nextUrl')
);
$t->check('v1 length text names links.next and not truncated', false !== strpos($vlen, 'links.next') && false === strpos($vlen, 'truncated'));
$t->check('v1 x-fog-paging says links.next, not nextUrl', false !== strpos($vpag, 'links.next') && false === strpos($vpag, 'nextUrl'));
$t->check('unversioned cursor text still names nextCursor', false !== strpos($old['components']['parameters']['cursor']['description'], 'nextCursor'));
$t->check('unversioned length text still names truncated', false !== strpos($old['components']['parameters']['length']['description'], 'truncated'));
$t->check('unversioned x-fog-paging still says nextUrl', false !== strpos($old['x-fog-paging']['description'], 'nextUrl'));
$t->check('v1 info starts the data-layer paragraph after a blank line', false !== strpos($v1['info']['description'], "\n\nData layer (v1 only):"));
$t->check('v1 info says search, current and pendingmacs are shaped', false !== strpos(preg_replace('/\s+/', ' ', $v1['info']['description']), 'a search, a current list and pendingmacs'));
$t->check('unversioned info has no data-layer paragraph', false === strpos($old['info']['description'], 'Data layer (v1 only)'));

// Same paths, same operations.
// Except the three agent token paths: /api/v1 answers 404 for them. Both
// documents list the two enrollment paths.
$agentOnly = ['/agent/tokens', '/agent/token', '/agent/token/{id}'];
$enrollmentPaths = ['/agent/enrollments', '/agent/enrollment/{id}/{action}'];
// And /oauth/token, which only /api/v1 has: /fog/oauth/token answers 404
// (ADR 0054 D1).
// The image and snapin transfer, the printer catalog and the paired server
// paths are v1-only, as are peer approval and the metrics (ADR 0067 D1).
$v1Only = [
    '/printercatalog',
    '/snapintransfer',
    '/snapintransfer/{id}',
    '/imagetransfer',
    '/imagetransfer/{id}',
    '/imagetransfer/versions',
    '/imagetransfer/firmware',
    '/imagetransfer/settings',
    '/agent-peer-approval',
    '/system/metrics',
];
$t->check(
    'both documents list the same shared paths',
    array_values(array_diff(array_keys($v1['paths']), array_merge(['/oauth/token'], $v1Only)))
        === array_values(array_diff(array_keys($old['paths']), $agentOnly))
);
$t->check('the v1 document lists /oauth/token and the unversioned one does not', isset($v1['paths']['/oauth/token']) && !isset($old['paths']['/oauth/token']));
$t->check(
    'the peer approval operation is documented only in v1',
    isset($v1['paths']['/agent-peer-approval']['post']) && !isset($old['paths']['/agent-peer-approval'])
);
$t->check(
    'peer versions are documented as a read-only v1 operation with the pairing permission',
    array_keys($v1['paths']['/imagetransfer/versions'] ?? []) === ['get']
    && ($v1['paths']['/imagetransfer/versions']['get']['x-fog-permission'] ?? null) === 'imagetransfer.pull'
    && !isset($old['paths']['/imagetransfer/versions'])
);
foreach (['/snapintransfer' => 'get', '/snapintransfer/{id}' => 'post', '/printercatalog' => 'get'] as $path => $method) {
    $answers = $v1['paths'][$path][$method]['responses'] ?? [];
    $t->check(
        "$path names the codes of its 401 and 403",
        false !== strpos(json_encode($answers['401'] ?? ''), 'auth.bearer_required')
        && false !== strpos(json_encode($answers['403'] ?? ''), 'auth.tls_required')
    );
}
$t->check(
    'the snapin grant names the code of its 409',
    false !== strpos(json_encode($v1['paths']['/snapintransfer/{id}']['post']['responses']['409'] ?? ''), 'snapintransfer.no_serving_node')
);
foreach (['/imagetransfer' => 'get', '/imagetransfer/{id}' => 'post'] as $path => $method) {
    $engines = array_values(array_filter(
        $v1['paths'][$path][$method]['parameters'] ?? [],
        static function ($p) { return 'engines' === ($p['name'] ?? ''); }
    ));
    $t->check(
        "v1: $method $path documents the optional engines query parameter (#3577)",
        1 === count($engines) && 'query' === $engines[0]['in'] && false === $engines[0]['required']
        && 'partclone,wim' === ($engines[0]['example'] ?? null)
    );
}
$t->check(
    'v1: the 409 of a grant names imagetransfer.engine_unsupported (#3577)',
    false !== strpos((string)($v1['paths']['/imagetransfer/{id}']['post']['responses']['409']['description'] ?? ''), '`imagetransfer.engine_unsupported`')
);
$metricsOp = $v1['paths']['/system/metrics']['get'] ?? [];
$t->check(
    'the metrics are documented only in v1, for a Bearer or OAuth token that holds system.metrics.view',
    !isset($old['paths']['/system/metrics'])
    && 'system.metrics.view' === ($metricsOp['x-fog-permission'] ?? null)
    && [['bearerAuth' => []], ['oauth2' => ['system.metrics.view']]] === ($metricsOp['security'] ?? null)
    && isset($v1['components']['securitySchemes']['oauth2']['flows']['clientCredentials']['scopes']['system.metrics.view'])
);
$t->check(
    'the metrics operation describes both text formats and the 401, 403 and 429 answers',
    ['text/plain', 'application/openmetrics-text'] === array_keys($metricsOp['responses']['200']['content'] ?? [])
    && isset($metricsOp['responses']['401'], $metricsOp['responses']['403'], $metricsOp['responses']['429'])
);
$t->check(
    'the firmware cache is a read-only v1 operation with the pairing permission',
    array_keys($v1['paths']['/imagetransfer/firmware'] ?? []) === ['get']
    && ($v1['paths']['/imagetransfer/firmware']['get']['x-fog-permission'] ?? null) === 'imagetransfer.pull'
    && isset($v1['paths']['/imagetransfer/firmware']['get']['responses']['200']['content']['application/octet-stream'])
    && !isset($old['paths']['/imagetransfer/firmware'])
);
$t->check(
    'the v1 document has the oauth2 clientCredentials scheme with the v1 tokenUrl, and the unversioned has none',
    $v1['servers'][0]['url'] . '/oauth/token' === ($v1['components']['securitySchemes']['oauth2']['flows']['clientCredentials']['tokenUrl'] ?? '')
    && !isset($old['components']['securitySchemes']['oauth2'])
);
// D2: the URL is the document's own server base plus the path the document
// lists, not a literal /fog/api/v1/..., and the page that names it to a
// person builds it from the same place.
$t->check(
    'tokenUrl is the v1 server base plus the documented path, and OpenAPI::tokenUrl() says the same',
    \FOG\Router\OpenAPI::tokenUrl() === $v1['servers'][0]['url'] . array_keys(array_filter($v1['paths'], static function ($p) { return isset($p['post']['operationId']) && 'Oauth_Token' === $p['post']['operationId']; }))[0]
);
$openapiSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/OpenAPI.php');
$userPageSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/UserManagement.php');
// D3: one whole msgid per sentence, never an implode of translated fragments.
$t->check(
    'the oauth2 scheme description is one msgid, not an implode of fragments',
    false === strpos($openapiSrc, "implode(' ', [\n                    _('The client credentials grant")
    && "The client credentials grant (RFC 6749 section 4.4). A client is created on the API tab of an API-only user. Its token acts with that user's roles, limited to the scopes asked for. The token is an ordinary Bearer token: send it as `Authorization: Bearer`." === $v1['components']['securitySchemes']['oauth2']['description']
);
$t->check("no source names the token URL as a literal '/fog/api/v1/oauth/token'", false === strpos($openapiSrc, "'/fog/api/v1/oauth/token'") && false === strpos($userPageSrc, '/fog/api/v1/oauth/token'));
$t->check('bearerAuth stays the first requirement in v1', ['bearerAuth' => []] === $v1['security'][0] && ['oauth2' => []] === $v1['security'][1] && ['bearerAuth' => []] === $old['security'][0]);
$oauthScopes = array_keys($v1['components']['securitySchemes']['oauth2']['flows']['clientCredentials']['scopes']);
$t->check(
    'the oauth2 scopes are the registry minus the D3 exclusions',
    in_array('host.view', $oauthScopes, true)
    && [] === array_values(array_filter($oauthScopes, static function ($s) {
        return '*' === $s || 1 === preg_match('/^(apitoken|oauthclient|user|usergroup|role)\./', $s);
    }))
);
$tokenOp = $v1['paths']['/oauth/token']['post'] ?? [];
$t->check('the token operation takes a form body naming grant_type', isset($tokenOp['requestBody']['content']['application/x-www-form-urlencoded']['schema']['properties']['grant_type']));
$t->check(
    'the token operation 400 and 401 are the RFC error object, not a Problem',
    '#/components/schemas/OAuthError' === ($tokenOp['responses']['400']['content']['application/json']['schema']['$ref'] ?? '')
    && '#/components/schemas/OAuthError' === ($tokenOp['responses']['401']['content']['application/json']['schema']['$ref'] ?? '')
    && !isset($tokenOp['responses']['400']['content']['application/problem+json'])
);
$t->check('...while its 429 and 500 stay Problem documents', isset($tokenOp['responses']['429']['content']['application/problem+json']) && isset($tokenOp['responses']['500']['content']['application/problem+json']));
$t->check('the token operation needs no security', [] === ($tokenOp['security'] ?? null));
$t->check(
    'the image transfer paths are in the v1 document and not in the unversioned one',
    [] === array_diff($v1Only, array_keys($v1['paths']))
    && [] === array_intersect($v1Only, array_keys($old['paths']))
);
$t->check('only the unversioned document lists the agent token paths', !array_intersect($agentOnly, array_keys($v1['paths'])) && count(array_intersect($agentOnly, array_keys($old['paths']))) === 3);
$t->check(
    'both documents list the enrollment paths',
    $enrollmentPaths === array_values(array_intersect($enrollmentPaths, array_keys($v1['paths'])))
    && $enrollmentPaths === array_values(array_intersect($enrollmentPaths, array_keys($old['paths'])))
);
// The refused-create note sits on the response whose status it names: the 400
// unversioned, the 422 on v1 (which also says Idempotency-Key reuse, so the
// note is its own sentence after it). Never on the other status.
foreach (['hostdirectory' => 'always refused', 'task' => 'POST /host/{id}/task'] as $refusedClass => $noteText) {
    // Row 29: v1 answers 405 for the generic create of a host directory row,
    // so the document has no POST there either. The GET says the 405 and who
    // reports the rows.
    if ('hostdirectory' === $refusedClass) {
        $t->check("unversioned POST /$refusedClass: the refused note is on the 400", false !== strpos($old['paths']['/hostdirectory']['post']['responses']['400']['description'], $noteText));
        $t->check("unversioned POST /$refusedClass: the 422 (Idempotency-Key reuse) has no refused note", false === strpos($old['paths']['/hostdirectory']['post']['responses']['422']['description'], $noteText));
        $t->check("unversioned POST /$refusedClass: the operation text has no refused note", false === strpos($old['paths']['/hostdirectory']['post']['description'], $noteText));
        $t->check('v1 /hostdirectory has no POST (the generic create answers 405)', !isset($v1['paths']['/hostdirectory']['post']));
        $t->check('v1 /hostdirectory keeps GET', isset($v1['paths']['/hostdirectory']['get']));
        $t->check('v1 /hostdirectory GET says the create answers 405 and names the FOG Client', false !== strpos($v1['paths']['/hostdirectory']['get']['description'], '405') && false !== strpos($v1['paths']['/hostdirectory']['get']['description'], 'FOG Client'));
        continue;
    }
    $oldPost = $old['paths']['/' . $refusedClass]['post'];
    $t->check("unversioned POST /$refusedClass: the refused note is on the 400", false !== strpos($oldPost['responses']['400']['description'], $noteText));
    $t->check("unversioned POST /$refusedClass: the 422 (Idempotency-Key reuse) has no refused note", false === strpos($oldPost['responses']['422']['description'], $noteText));
    $t->check("unversioned POST /$refusedClass: the operation text has no refused note", false === strpos($oldPost['description'], $noteText));
    // Batch C1: v1 answers 405 for the generic create of a task, so the
    // document has no POST there. The 405 is said on the collection GET.
    $t->check('v1 /task has no POST (the generic create answers 405)', !isset($v1['paths']['/task']['post']));
    $t->check('v1 /task keeps GET', isset($v1['paths']['/task']['get']));
    $t->check('v1 /task GET says the create answers 405 and names the host and group routes', false !== strpos($v1['paths']['/task']['get']['description'], '405') && false !== strpos($v1['paths']['/task']['get']['description'], 'POST /api/v1/host/{id}/task'));
    $t->check('v1 /task/{id} keeps PUT and PATCH', isset($v1['paths']['/task/{id}']['put'], $v1['paths']['/task/{id}']['patch']));
}
$t->check('the unversioned document equals document() with no request',$old === \FOG\Router\OpenAPI::document());
$t->check('the unversioned document is still OAS 3.0.3 and v1 is OAS 3.1.0', '3.0.3' === $old['openapi'] && '3.1.0' === $v1['openapi']);

// The v1 document is 3.1 (Phase 7): walk every Schema Object position, with
// the roots _to31() converts, and never a text scan.
$nullables = [];
$refSiblings = [];
$exclusives = [];
$nodes = openapi_each_schema($v1, function ($s, $ptr) use (&$nullables, &$refSiblings, &$exclusives) {
    if (array_key_exists('nullable', $s)) {
        $nullables[] = $ptr;
    }
    if (isset($s['$ref']) && array_diff(array_keys($s), ['$ref', 'description', 'summary'])) {
        $refSiblings[] = $ptr . ' (' . implode(',', array_diff(array_keys($s), ['$ref', 'description', 'summary'])) . ')';
    }
    foreach (['exclusiveMinimum', 'exclusiveMaximum'] as $key) {
        if (isset($s[$key]) && is_bool($s[$key])) {
            $exclusives[] = "$ptr/$key";
        }
    }
});
$t->check('the structural walk reaches the v1 schemas (more than 10000 Schema Objects)', $nodes > 10000);
$t->check('v1: no Schema Object has a nullable key' . ($nullables ? ' (first: ' . $nullables[0] . ')' : ''), [] === $nullables);
$t->check('v1: a $ref node has only description and summary beside it' . ($refSiblings ? ' (first: ' . $refSiblings[0] . ')' : ''), [] === $refSiblings);
$t->check('v1: no boolean exclusiveMinimum or exclusiveMaximum (3.0 spelling)' . ($exclusives ? ' (first: ' . $exclusives[0] . ')' : ''), [] === $exclusives);
$oldNullables = 0;
openapi_each_schema($old, function ($s) use (&$oldNullables) {
    $oldNullables += array_key_exists('nullable', $s) ? 1 : 0;
});
$t->check('unversioned: still spells nullable the 3.0 way', $oldNullables > 20);

// Phase 7 A15 (b): every operation, and every webhook operation, has at least
// one tag, and every tag used is declared in the top-level `tags`. (c) Bearer
// is the first security scheme and the first requirement. Both documents.
$checkTagsAndBearer = function (array $doc) {
    $declared = array_column($doc['tags'], 'name');
    $untagged = [];
    $undeclared = [];
    foreach (['paths', 'webhooks'] as $group) {
        foreach (($doc[$group] ?? []) as $path => $item) {
            foreach ($item as $method => $op) {
                if (!is_array($op) || 'parameters' === $method) {
                    continue;
                }
                if ([] === ($op['tags'] ?? [])) {
                    $untagged[] = strtoupper($method) . " $path";
                }
                foreach (($op['tags'] ?? []) as $tag) {
                    if (!in_array($tag, $declared, true)) {
                        $undeclared[] = "$tag ($method $path)";
                    }
                }
            }
        }
    }
    return [
        'untagged' => $untagged,
        'undeclared' => $undeclared,
        'bearerFirst' => 'bearerAuth' === array_key_first($doc['components']['securitySchemes'])
            && ['bearerAuth' => []] === $doc['security'][0]
    ];
};
foreach (['v1' => $v1, 'unversioned' => $old] as $which => $doc) {
    $r = $checkTagsAndBearer($doc);
    $t->check("$which: every operation has a tag" . ($r['untagged'] ? ' (first: ' . $r['untagged'][0] . ')' : ''), [] === $r['untagged']);
    if ('v1' === $which) {
        $t->check("$which: every tag used is declared in tags" . ($r['undeclared'] ? ' (first: ' . $r['undeclared'][0] . ')' : ''), [] === $r['undeclared']);
    } else {
        // The unversioned document is frozen (ADR 0050): six fixed-route tags
        // were never declared in it. The v1 document declares them. This pins
        // the six, so a seventh fails and a declared one is a deliberate edit.
        $used = array_unique(array_map(static function ($u) {
            return explode(' ', $u)[0];
        }, $r['undeclared']));
        sort($used);
        $t->check(
            "$which: the undeclared tags are the six known ones (found: " . implode(',', $used) . ')',
            ['bootpin', 'initrd', 'kernel', 'logfile', 'network', 'settingscache'] === $used
        );
    }
    $t->check("$which: bearerAuth is the first security scheme and the first requirement", $r['bearerFirst']);
}
// The checker must be able to say no.
$broken = $v1;
unset($broken['paths']['/host']['get']['tags']);
$broken['paths']['/host']['post']['tags'] = ['no-such-tag'];
$r = $checkTagsAndBearer($broken);
$t->check('the tag check refuses an untagged operation and an undeclared tag', ['GET /host'] === $r['untagged'] && 1 === count($r['undeclared']));
$broken = $v1;
$broken['components']['securitySchemes'] = array_reverse($broken['components']['securitySchemes'], true);
$t->check('the Bearer check refuses a reordered securitySchemes', !$checkTagsAndBearer($broken)['bearerFirst']);
$broken = $v1;
$broken['security'] = array_reverse($broken['security']);
$t->check('the Bearer check refuses a reordered security list', !$checkTagsAndBearer($broken)['bearerFirst']);

// Scorecard row 13: names, unisearch and saved filters are typed on v1 only.
$schemaRef = function ($doc, $path, $method, $code = '200') {
    return $doc['paths'][$path][$method]['responses'][$code]['content']['application/json']['schema']['$ref'] ?? '';
};
$t->check('v1: names answers NamedIdList', '#/components/schemas/NamedIdList' === $schemaRef($v1, '/host/names', 'get'));
$t->check('unversioned: names answers ValueList', '#/components/schemas/ValueList' === $schemaRef($old, '/host/names', 'get'));
$t->check('v1: ids still answers ValueList', '#/components/schemas/ValueList' === $schemaRef($v1, '/host/ids', 'get'));
$t->check('v1: NamedId.id is an integer', 'integer' === ($v1['components']['schemas']['NamedId']['properties']['id']['type'] ?? ''));
$t->check('v1: NamedId.name may be null', $isNullable($v1['components']['schemas']['NamedId']['properties']['name'] ?? []));
$t->check('v1: NamedIdList holds NamedId rows', '#/components/schemas/NamedId' === ($v1['components']['schemas']['NamedIdList']['properties']['data']['items']['$ref'] ?? ''));
$t->check('unversioned: no NamedId, NamedIdList or UnisearchResult', [] === array_intersect(['NamedId', 'NamedIdList', 'UnisearchResult'], array_keys($old['components']['schemas'])));
foreach (['/unisearch' => ['get', 'post'], '/unisearch/{item}' => ['get', 'post']] as $path => $methods) {
    foreach ($methods as $m) {
        $t->check("v1: $m $path answers UnisearchResult", '#/components/schemas/UnisearchResult' === $schemaRef($v1, $path, $m));
        $t->check("unversioned: $m $path answers a bare object", ['type' => 'object'] === ($old['paths'][$path][$m]['responses']['200']['content']['application/json']['schema'] ?? null));
    }
}
$uni = $v1['components']['schemas']['UnisearchResult'];
$t->check('v1: UnisearchResult buckets are arrays of NamedId', '#/components/schemas/NamedId' === ($uni['additionalProperties']['items']['$ref'] ?? ''));
$t->check('v1: UnisearchResult says a hook key is not described', false !== strpos((string)$uni['description'], 'API_UNISEARCH_RESULTS'));
$modOld = $old['paths']['/system/savedfilters']['get']['responses']['200']['content']['application/json']['schema']['properties']['filters']['items']['properties']['modified'] ?? [];
$modV1 = $v1['paths']['/system/savedfilters']['get']['responses']['200']['content']['application/json']['schema']['properties']['filters']['items']['properties']['modified'] ?? [];
$t->check('v1: savedFilter.modified is a nullable date-time', 'string' === $typeOf($modV1) && 'date-time' === ($modV1['format'] ?? '') && $isNullable($modV1));
$t->check('unversioned: savedFilter.modified is a plain string', ['type' => 'string'] === $modOld);
$infoV1 = (string)$v1['info']['description'];
$t->check('v1: the info note no longer says names, ids and unisearch keep the unversioned bodies', false === strpos(str_replace("\n", ' ', $infoV1), 'Count, names, ids, unisearch and system routes keep'));
$t->check('v1: the info note names count, status and the rest of system as unchanged', false !== strpos(str_replace("\n", ' ', $infoV1), 'Count, status and the other system routes keep the unversioned bodies'));

// The request decides.
\FOG\Router\Problem::setStrict(true);
$byRequest = \FOG\Router\OpenAPI::document();
\FOG\Router\Problem::setStrict(false);
$t->check('a v1 request gets the v1 document', $byRequest === $v1);
$t->check('the flag is reset after a v1 build', \FOG\Router\OpenAPI::document() === $old);

$t->finish();
