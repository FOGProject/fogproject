<?php
/**
 * The logic behind bin/openapi-conformance.php, driven offline.
 *
 * The tool runs every documented operation against a live server and reports
 * each one whose answer differs from the document. The live run is the
 * point, but the judging is plain functions in
 * bin/lib/openapi-conformance-lib.php, so this test hands them a hand-built
 * document and a fake server and proves each kind of mismatch is found and
 * each correct answer passes. No network, no FOG bootstrap.
 *
 * Usage: php tests/openapi-conformance-checker.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/../bin/lib/openapi-conformance-lib.php';

$t = new FogChecks();

$err = ['$ref' => '#/components/schemas/Error'];
$json = static function ($schema) {
    return ['content' => ['application/json' => ['schema' => $schema]]];
};

$doc = [
    'openapi' => '3.0.3',
    'paths' => [
        '/whoami' => ['get' => ['responses' => ['200' => $json(['type' => 'object'])]]],
        '/info' => ['get' => ['responses' => ['200' => $json(['$ref' => '#/components/schemas/Info'])]]],
        '/open' => ['get' => ['responses' => ['200' => $json([
            'type' => 'object',
            'properties' => ['a' => ['type' => 'string']],
            'additionalProperties' => true,
        ])]]],
        '/nothing' => ['get' => ['responses' => ['204' => ['description' => 'none']]]],
        '/accepted' => ['get' => ['responses' => ['202' => ['description' => 'none']]]],
        '/widget' => [
            'get' => ['responses' => ['200' => $json(['$ref' => '#/components/schemas/WidgetPage'])]],
            'post' => [
                'requestBody' => ['required' => true, 'content' => ['application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/Widget'],
                ]]],
                'responses' => [
                    '201' => $json(['$ref' => '#/components/schemas/Widget']),
                    '400' => ['description' => 'The request body is not a JSON object.'] + $json($err),
                ],
            ],
        ],
        '/widget/{id}' => [
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            'get' => ['responses' => [
                '200' => $json(['$ref' => '#/components/schemas/Widget']),
                '404' => ['description' => 'No such object.'] + $json($err),
            ]],
            'put' => ['responses' => [
                '200' => $json(['$ref' => '#/components/schemas/Widget']),
                '400' => ['description' => 'The request body is not a JSON object, or more.'] + $json($err),
            ]],
            'delete' => ['responses' => ['200' => ['description' => 'ok']]],
        ],
        '/widget/{id}/task' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]],
        '/widget/{id}/cancel' => ['delete' => ['responses' => ['200' => ['description' => 'ok']]]],
        '/widget/current' => ['get' => ['responses' => ['200' => $json(['$ref' => '#/components/schemas/WidgetPage'])]]],
        '/widget/join' => ['put' => ['summary' => 'Bulk edit', 'responses' => ['202' => ['description' => 'ok']]]],
        '/snapin/createwithfile' => ['post' => ['responses' => ['201' => ['description' => 'ok']]]],
        '/plugin/{id}/install' => ['post' => ['responses' => ['204' => ['description' => 'ok']]]],
        '/system/thing' => ['put' => ['responses' => ['200' => ['description' => 'ok']]]],
        '/user' => ['post' => ['responses' => ['201' => $json(['$ref' => '#/components/schemas/Widget'])]]],
        '/user/{id}' => [
            'get' => ['responses' => [
                '200' => $json(['$ref' => '#/components/schemas/Widget']),
                '404' => ['description' => 'No such object.'],
            ]],
            'put' => ['responses' => ['200' => ['description' => 'ok']]],
            'delete' => ['responses' => ['200' => ['description' => 'ok']]],
        ],
        '/empty' => ['get' => ['responses' => ['200' => $json(['$ref' => '#/components/schemas/WidgetPage'])]]],
        '/empty/{id}' => ['get' => ['responses' => [
            '200' => $json(['$ref' => '#/components/schemas/Widget']),
            '404' => ['description' => 'No such object.'],
        ]]],
        '/bandwidth/{dev}' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]],
    ],
    'components' => ['schemas' => [
        'Error' => ['type' => 'object', 'properties' => ['error' => ['type' => 'string']]],
        'Info' => [
            'type' => 'object',
            'required' => ['version'],
            'properties' => [
                'version' => ['type' => 'string'],
                'count' => ['type' => 'integer', 'nullable' => true],
                'tag' => ['oneOf' => [['type' => 'string'], ['type' => 'boolean']]],
                'items' => ['type' => 'array'],
            ],
        ],
        'Widget' => [
            'type' => 'object',
            'required' => ['name'],
            'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
                'name' => ['type' => 'string', 'maxLength' => 12],
            ],
            'additionalProperties' => true,
        ],
        'WidgetPage' => [
            'type' => 'object',
            'properties' => [
                'recordsTotal' => ['type' => 'integer'],
                'nextUrl' => ['type' => 'string', 'nullable' => true],
                'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Widget']],
            ],
        ],
    ]],
];
// "user" has a list route so the item routes have ids to read.
$doc['paths']['/user']['get'] = ['responses' => ['200' => $json(['$ref' => '#/components/schemas/WidgetPage'])]];

/**
 * A fake server. $world maps "METHOD /path" to [status, body]; a closure
 * value is called with the request body. Every request is logged.
 */
$serve = static function (array &$world, array &$log) {
    return static function ($method, $url, array $headers, $body) use (&$world, &$log) {
        $path = substr($url, strlen('http://lab'));
        $log[] = ['method' => $method, 'path' => $path, 'body' => $body, 'headers' => $headers];
        $hit = $world["$method $path"] ?? $world["$method *"] ?? [404, '{"error":"no such route"}'];
        if ($hit instanceof \Closure) {
            $hit = $hit($body);
        }
        return ['status' => $hit[0], 'body' => $hit[1], 'error' => $hit[2] ?? null];
    };
};

$page = static function (array $rows) {
    return json_encode(['recordsTotal' => count($rows), 'nextUrl' => null, 'data' => $rows]);
};
$good = [
    'GET /whoami' => [200, '{}'],
    'GET /info' => [200, '{"version":"1.6","count":null,"tag":true,"items":[]}'],
    'GET /open' => [200, '{"a":"x","anything":1}'],
    'GET /nothing' => [204, ''],
    'GET /accepted' => [202, ''],
    'GET /widget' => [200, $page([['id' => 7, 'name' => 'w'], ['id' => 8, 'name' => 'x']])],
    'GET /widget/7' => [200, '{"id":7,"name":"w"}'],
    'GET /widget/' . OAC_MISSING_ID => [404, '{"error":"not found"}'],
    'GET /user' => [200, $page([['id' => 3, 'name' => 'u']])],
    'GET /user/3' => [200, '{"id":3,"name":"u"}'],
    'GET /user/' . OAC_MISSING_ID => [404, '{"error":"not found"}'],
    'GET /empty' => [200, $page([])],
    'GET /empty/' . OAC_MISSING_ID => [404, ''],
    'POST /widget' => static function ($b) {
        return '[]' === $b ? [400, '{"error":"body"}'] : [201, '{"id":99,"name":"made"}'];
    },
    'GET /widget/99' => [200, '{"id":99,"name":"made"}'],
    'PUT /widget/99' => [200, '{"id":99,"name":"renamed"}'],
    'PUT /widget/7' => static function ($b) {
        return '[]' === $b ? [400, '{"error":"body"}'] : [200, '{"id":7,"name":"w"}'];
    },
    'DELETE /widget/99' => [200, '""'],
];

/**
 * Run the checker against a world, return [result, log].
 */
$runWith = static function (array $world, array $opts = []) use ($doc, $serve) {
    $log = [];
    $send = oac_make_send($serve($world, $log), 'http://lab', oac_auth_headers('SECRETAPI', 'SECRETUSER'), ['SECRETAPI', 'SECRETUSER']);
    $result = oac_run($doc, $send, $opts);
    return [$result, $log];
};
$find = static function (array $result, $method, $path, $probe = null) {
    foreach ($result['records'] as $r) {
        if ($r['method'] === $method && $r['path'] === $path
            && (null === $probe || $probe === !empty($r['probe']))
        ) {
            return $r;
        }
    }
    return ['result' => 'ABSENT', 'detail' => ''];
};
$is = static function ($rec, $word, $needle = '') {
    return $word === $rec['result'] && ('' === $needle || false !== strpos($rec['detail'], $needle));
};

// Baseline: the correct world conforms.
list($res, $log) = $runWith($good);
$t->check('a correct server has no MISMATCH', 0 === oac_exit_code($res));
$t->check('GET /info OK', $is($find($res, 'GET', '/info'), 'OK'));
$t->check('report line format', 'OK        GET /info  sent 200' === oac_format_line($find($res, 'GET', '/info')));
$t->check('summary counts the records', 1 === preg_match('/^summary: \d+ OK, 0 MISMATCH, \d+ SKIPPED \(\d+ total\)$/', oac_summary($res['records'])));

// 1. Wrong status: the 200-vs-201 case.
$w = $good;
$w['GET /info'] = [201, '{"version":"1"}'];
list($res) = $runWith($w);
$t->check('undocumented status is a MISMATCH naming both', $is($find($res, 'GET', '/info'), 'MISMATCH', 'sent 201, documented 200'));
$t->check('a mismatch fails the exit status', 1 === oac_exit_code($res));

// 2. Missing required key.
$w = $good;
$w['GET /info'] = [200, '{"count":1}'];
list($res) = $runWith($w);
$t->check('missing required key', $is($find($res, 'GET', '/info'), 'MISMATCH', 'missing required key version'));

// 3. Extra undocumented key; additionalProperties true allows one.
$w = $good;
$w['GET /info'] = [200, '{"version":"1","zzz":1}'];
list($res) = $runWith($w);
$t->check('undocumented key', $is($find($res, 'GET', '/info'), 'MISMATCH', 'undocumented key zzz'));
$t->check('additionalProperties true allows an extra key', $is($find($res, 'GET', '/open'), 'OK'));

// 4. Wrong type.
$w = $good;
$w['GET /info'] = [200, '{"version":"1","count":"x"}'];
list($res) = $runWith($w);
$t->check('wrong type', $is($find($res, 'GET', '/info'), 'MISMATCH', 'key count: expected integer, got string'));

// 5. Nullable: null accepted where nullable, refused where not.
$w = $good;
$w['GET /info'] = [200, '{"version":null}'];
list($res) = $runWith($w);
$t->check('null refused on a non-nullable property', $is($find($res, 'GET', '/info'), 'MISMATCH', 'key version: expected string, got null'));
list($res) = $runWith($good);
$t->check('null accepted on a nullable property', $is($find($res, 'GET', '/info'), 'OK'));

// 6. oneOf.
$w = $good;
$w['GET /info'] = [200, '{"version":"1","tag":5}'];
list($res) = $runWith($w);
$t->check('oneOf with no matching branch', $is($find($res, 'GET', '/info'), 'MISMATCH', 'key tag: expected one of the oneOf types'));
$w['GET /info'] = [200, '{"version":"1","tag":"s"}'];
list($res) = $runWith($w);
$t->check('oneOf with the first branch', $is($find($res, 'GET', '/info'), 'OK'));

// 7. List envelope: envelope and first row only.
$w = $good;
$w['GET /widget'] = [200, $page([['id' => 7], ['id' => 'second row is not read']])];
list($res) = $runWith($w);
$t->check('first row missing a required key', $is($find($res, 'GET', '/widget'), 'MISMATCH', 'row: missing required key name'));
$w['GET /widget'] = [200, $page([['id' => 'x', 'name' => 'w']])];
list($res) = $runWith($w);
$t->check('first row wrong type', $is($find($res, 'GET', '/widget'), 'MISMATCH', 'row: key id: expected integer, got string'));
$w['GET /widget'] = [200, $page([['id' => 7, 'name' => 'w'], ['id' => 'second row is not read']])];
list($res) = $runWith($w);
$t->check('only the first row is read', $is($find($res, 'GET', '/widget'), 'OK'));
$w['GET /widget'] = [200, json_encode(['recordsTotal' => 'many', 'nextUrl' => null, 'data' => []])];
list($res) = $runWith($w);
$t->check('envelope key wrong type', $is($find($res, 'GET', '/widget'), 'MISMATCH', 'key recordsTotal: expected integer'));
$w['GET /widget'] = [200, '[]'];
list($res) = $runWith($w);
$t->check('envelope sent as a list', $is($find($res, 'GET', '/widget'), 'MISMATCH', 'expected object, got array'));
$t->check('an envelope is recognized by data plus recordsTotal', oac_is_envelope($doc, ['$ref' => '#/components/schemas/WidgetPage'])
    && !oac_is_envelope($doc, ['$ref' => '#/components/schemas/Info']));

// 8. 202 and 204 carry no body.
$w = $good;
$w['GET /nothing'] = [204, '{"x":1}'];
$w['GET /accepted'] = [202, 'ok'];
list($res) = $runWith($w);
$t->check('204 with a body', $is($find($res, 'GET', '/nothing'), 'MISMATCH', 'documented as no body'));
$t->check('202 with a body', $is($find($res, 'GET', '/accepted'), 'MISMATCH', 'documented as no body'));
list($res) = $runWith($good);
$t->check('204 and 202 with no body pass', $is($find($res, 'GET', '/nothing'), 'OK') && $is($find($res, 'GET', '/accepted'), 'OK'));

// 9. An error body without the error key; and an invalid body.
$w = $good;
$w['GET /widget/' . OAC_MISSING_ID] = [404, '{"msg":"gone"}'];
list($res) = $runWith($w);
$t->check('error body without the error key', $is($find($res, 'GET', '/widget/{id}', true), 'MISMATCH', 'error body lacks the key error'));
$w['GET /widget/' . OAC_MISSING_ID] = [404, 'not json'];
list($res) = $runWith($w);
$t->check('error body that is not JSON', $is($find($res, 'GET', '/widget/{id}', true), 'MISMATCH', 'body is not valid JSON'));
$w = $good;
$w['GET /info'] = [200, '<html>'];
list($res) = $runWith($w);
$t->check('success body that is not JSON', $is($find($res, 'GET', '/info'), 'MISMATCH', 'body is not valid JSON'));

// 10. $ref resolution.
$t->check('pointer resolves', ['type' => 'string'] === oac_pointer(['a' => ['b/c' =>['type' => 'string']]], '#/a/b~1c'));
$t->check('ref chain resolves', ['type' => 'string'] === oac_resolve(['x' => ['$ref' => '#/y'], 'y' => ['type' => 'string']], ['$ref' => '#/x']));
$t->check('a ref cycle resolves to null', null === oac_resolve(['x' => ['$ref' => '#/x']], ['$ref' => '#/x']));
$t->check('a dangling ref resolves to null', null === oac_resolve([], ['$ref' => '#/nope']));
$w = $good;
$w['GET /widget/7'] = [200, '{"id":"7","name":"w"}'];
list($res) = $runWith($w);
$t->check('a $ref response schema is followed to its properties', $is($find($res, 'GET', '/widget/{id}', false), 'MISMATCH', 'key id: expected integer'));

// 11. Ids come from the list; the missing id must answer 404.
list($res, $log) = $runWith($good);
$t->check('GET /{class}/{id} uses the first row id', $is($find($res, 'GET', '/widget/{id}', false), 'OK'));
$t->check('the missing-id probe is its own OK line', $is($find($res, 'GET', '/widget/{id}', true), 'OK', 'probe id ' . OAC_MISSING_ID));
$t->check('an empty list skips the item GET with "no rows"', $is($find($res, 'GET', '/empty/{id}', false), 'SKIPPED', 'no rows'));
$w = $good;
$w['GET /widget/' . OAC_MISSING_ID] = [200, '{"id":1,"name":"ghost"}'];
list($res) = $runWith($w);
$t->check('200 for a missing id is a MISMATCH though 200 is documented', $is($find($res, 'GET', '/widget/{id}', true), 'MISMATCH', 'the document lists 404'));
$t->check('a path parameter with no source is SKIPPED', $is($find($res, 'GET', '/bandwidth/{dev}'), 'SKIPPED', '{dev}'));

// 12. Probes: [] to create and update, never a real body, without --writes.
list($res, $log) = $runWith($good);
$t->check('create probe passes on a 400', $is($find($res, 'POST', '/widget', true), 'OK', 'probe, non-object body: sent 400'));
$t->check('update probe passes on a 400', $is($find($res, 'PUT', '/widget/{id}', true), 'OK'));
$bodies = [];
foreach ($log as $c) {
    if (in_array($c['method'], ['POST', 'PUT', 'DELETE'], true)) {
        $bodies[] = $c['method'] . ' ' . $c['path'] . ' ' . var_export($c['body'], true);
    }
}
$t->check('without --writes the only writes sent are [] probes', 2 === count($bodies)
    && false !== strpos($bodies[0], "'[]'") && false !== strpos($bodies[1], "'[]'"));
$t->check('without --writes a create is SKIPPED, not run', $is($find($res, 'POST', '/widget', false), 'SKIPPED', 'needs --writes'));
$w = $good;
$w['POST /widget'] = [201, '{"id":5,"name":"x"}'];
list($res) = $runWith($w);
$t->check('a create that accepts [] is a MISMATCH', $is($find($res, 'POST', '/widget', true), 'MISMATCH', 'the document lists 400'));

// 13. The write flow: create, read, update, delete, in that order.
list($res, $log) = $runWith($good, ['writes' => true]);
$order = [];
foreach ($log as $c) {
    if (preg_match('#/widget/?\d*$#', $c['path']) && ('[]' !== $c['body'])
        && in_array($c['method'], ['POST', 'PUT', 'DELETE'], true) || '/widget/99' === $c['path']) {
        $order[] = $c['method'] . ' ' . $c['path'];
    }
}
$t->check('flow order is POST, GET, PUT, DELETE', ['POST /widget', 'GET /widget/99', 'PUT /widget/99', 'DELETE /widget/99'] === $order);
$created = null;
foreach ($log as $c) {
    if ('POST' === $c['method'] && '/widget' === $c['path'] && '[]' !== $c['body']) {
        $created = json_decode($c['body'], true);
    }
}
$t->check('create body is built from the required properties', is_array($created) && array_keys($created) === ['name']
    && 0 === strpos($created['name'], 'oacheck-') && strlen($created['name']) <= 12);
$t->check('the flow passes on a correct server', $is($find($res, 'DELETE', '/widget/{id}'), 'OK')
    && $is($find($res, 'PUT', '/widget/{id}', false), 'OK'));
$t->check('a correct flow leaves nothing behind', [] === $res['left'] && 0 === oac_exit_code($res));

// 13b. 200 where the document says 201, found by the create.
$w = $good;
$w['POST /widget'] = static function ($b) {
    return '[]' === $b ? [400, '{"error":"body"}'] : [200, '{"id":99,"name":"made"}'];
};
list($res) = $runWith($w, ['writes' => true]);
$t->check('create answering 200 for a documented 201', $is($find($res, 'POST', '/widget', false), 'MISMATCH', 'sent 200, documented 201/400'));

// 13c. A failure mid-flow still deletes; a failed delete is reported.
$w = $good;
$w['PUT /widget/99'] = [500, '{"error":"boom"}'];
list($res, $log) = $runWith($w, ['writes' => true]);
$deleted = false;
foreach ($log as $c) {
    $deleted = $deleted || ('DELETE' === $c['method'] && '/widget/99' === $c['path']);
}
$t->check('the delete runs although the update failed', $deleted);
$t->check('the failed update is a MISMATCH', $is($find($res, 'PUT', '/widget/{id}', false), 'MISMATCH'));
$w = $good;
$w['DELETE /widget/99'] = [500, ''];
list($res) = $runWith($w, ['writes' => true]);
$t->check('a delete that fails is reported as LEFTOVER', 1 === count($res['left']) && 99 === $res['left'][0]['id']
    && false !== strpos(oac_report($res), 'LEFTOVER  widget 99'));
$t->check('a leftover fails the exit status', 1 === oac_exit_code($res));
$w = $good;
$w['POST /widget'] = static function ($b) {
    return '[]' === $b ? [400, '{"error":"body"}'] : [400, '{"error":"hostname"}'];
};
list($res, $log) = $runWith($w, ['writes' => true]);
$t->check('a refused generated body is SKIPPED, not a finding', $is($find($res, 'POST', '/widget', false), 'SKIPPED', 'refused the generated body'));
$t->check('and the rest of that flow is skipped', $is($find($res, 'DELETE', '/widget/{id}'), 'SKIPPED'));

// 14. The skip list: never sent, with or without --writes.
$never = ['/widget/7/task', '/widget/7/cancel', '/widget/current', '/widget/join',
    '/snapin/createwithfile', '/plugin/7/install', '/system/thing'];
list($res, $log) = $runWith($good, ['writes' => true]);
$sent = [];
foreach ($log as $c) {
    $sent[] = $c['method'] . ' ' . $c['path'];
}
$leak = [];
foreach ($log as $c) {
    foreach ($never as $n) {
        if (0 === strpos($c['path'], $n)) {
            $leak[] = $c['path'];
        }
    }
    if ('/user' === $c['path'] && 'POST' === $c['method']) {
        $leak[] = 'POST /user';
    }
    if (0 === strpos($c['path'], '/user/') && 'GET' !== $c['method']) {
        $leak[] = $c['method'] . ' ' . $c['path'];
    }
}
$t->check('tasking, join, upload, plugin, system and user-create are never sent with --writes', [] === $leak);
$t->check('POST /widget/{id}/task is SKIPPED as tasking', $is($find($res, 'POST', '/widget/{id}/task'), 'SKIPPED', 'tasking'));
$t->check('DELETE cancel is SKIPPED as tasking', $is($find($res, 'DELETE', '/widget/{id}/cancel'), 'SKIPPED', 'tasking'));
$t->check('GET current is SKIPPED as tasking', $is($find($res, 'GET', '/widget/current'), 'SKIPPED', 'tasking'));
$t->check('join is SKIPPED', $is($find($res, 'PUT', '/widget/join'), 'SKIPPED', 'join'));
$t->check('the upload is SKIPPED', $is($find($res, 'POST', '/snapin/createwithfile'), 'SKIPPED', 'upload'));
$t->check('plugin install is SKIPPED', $is($find($res, 'POST', '/plugin/{id}/install'), 'SKIPPED', 'plugin'));
$t->check('a system write is SKIPPED', $is($find($res, 'PUT', '/system/thing'), 'SKIPPED', 'system write'));
$t->check('user create is SKIPPED with a reason', $is($find($res, 'POST', '/user'), 'SKIPPED', 'access control'));
$t->check('and so are its update and delete', $is($find($res, 'DELETE', '/user/{id}'), 'SKIPPED', 'access control'));
$t->check('the widget class itself is not skipped', null === oac_skip_reason('post', '/widget', []));
$t->check('class "task" GET is not mistaken for a tasking segment', null === oac_skip_reason('get', '/task', []) && null === oac_skip_reason('get', '/task/{id}', []));
$t->check('a bulk summary is skipped', null !== oac_skip_reason('delete', '/x/{id}', ['summary' => 'Delete all x']));
$t->check('no operation is dropped from the report', count($res['records']) >= count(oac_operations($doc)));
$t->check('--only keeps only matching operations', 1 === count($runWith($good, ['only' => 'GET /info'])[0]['records']));

// 15. The tokens reach the transport and never the output.
list($res, $log) = $runWith($good);
$headerSeen = false;
foreach ($log as $c) {
    $headerSeen = $headerSeen || in_array('fog-api-token: SECRETAPI', $c['headers'], true);
}
$t->check('the tokens are sent as fog-api-token and fog-user-token', $headerSeen
    && in_array('fog-user-token: SECRETUSER', $log[0]['headers'], true));
$w = $good;
$w['GET /info'] = [0, '', 'connection failed; sent fog-api-token: SECRETAPI and SECRETUSER'];
list($res) = $runWith($w);
$out = oac_report($res) . json_encode($res);
$t->check('a transport error that echoes a token is redacted', false === strpos($out, 'SECRETAPI') && false === strpos($out, 'SECRETUSER'));
$t->check('and is a MISMATCH naming no response', $is($find($res, 'GET', '/info'), 'MISMATCH', 'no response'));
$send = oac_make_send(static function () {
    throw new \RuntimeException('curl said SECRETAPI');
}, 'http://lab', [], ['SECRETAPI']);
$r = $send('GET', '/x', null);
$t->check('a transport exception is caught and redacted', 0 === $r['status'] && false === strpos((string)$r['error'], 'SECRETAPI'));
list($res) = $runWith($good, ['writes' => true]);
$t->check('no report line carries a token', false === strpos(oac_report($res) . json_encode($res), 'SECRET'));

// 16. Preflight: 401 and 403 are documented everywhere, so bad tokens must stop the run.
$noLog = [];
$w = $good;
$w['GET /whoami'] = [401, ''];
$send = oac_make_send($serve($w, $noLog), 'http://lab', [], []);
$t->check('a rejected token stops the run', false !== strpos((string)oac_preflight($doc, $send), 'rejected the tokens (HTTP 401)'));
$send = oac_make_send($serve($good, $noLog), 'http://lab', [], []);
$t->check('good tokens pass the preflight', null === oac_preflight($doc, $send));

// 17. --only is applied at planning time: nothing else is sent.
$w = $good + ['GET /system/openapi' => [200, '{}']];
$log = [];
$send = oac_make_send($serve($w, $log), 'http://lab', [], []);
$send('GET', '/system/openapi', null);
oac_preflight($doc, $send);
oac_run($doc, $send, ['writes' => true, 'only' => 'GET /info']);
$t->check('--only sends the fetch, the preflight and the one operation, nothing else', ['/system/openapi', '/whoami', '/info'] === array_column($log, 'path')
    && ['GET', 'GET', 'GET'] === array_column($log, 'method'));
$log = [];
$send = oac_make_send($serve($w, $log), 'http://lab', [], []);
oac_run($doc, $send, ['writes' => false, 'only' => 'PUT /widget/{id}']);
$t->check('--only on one update sends the id lookup and the probe, not the create probe', ['GET /widget', 'PUT /widget/7'] === array_map(static function ($c) {
    return $c['method'] . ' ' . $c['path'];
}, $log));
// With --writes, a filter that selects only part of the flow sends no real
// write: only the '[]' probes, which the server refuses before writing.
$realWrites = static function (array $log) {
    return array_values(array_filter($log, static function ($c) {
        return 'GET' !== $c['method'] && '[]' !== $c['body'];
    }));
};
foreach (['POST /widget', 'PUT /widget/{id}', 'DELETE /widget/{id}'] as $part) {
    $log = [];
    $send = oac_make_send($serve($w, $log), 'http://lab', [], []);
    oac_run($doc, $send, ['writes' => true, 'only' => $part]);
    $t->check("--writes --only '$part' creates, updates and deletes nothing", [] === $realWrites($log));
}
$log = [];
$send = oac_make_send($serve($w, $log), 'http://lab', [], []);
oac_run($doc, $send, ['writes' => true, 'only' => '/widget']);
$t->check("--writes --only '/widget' runs the whole flow", in_array('DELETE', array_column($realWrites($log), 'method'), true));

// A free-form object allows any key; a schema that names properties does not.
$ff = ['openapi' => '3.0.3', 'paths' => [], 'components' => ['schemas' => []]];
$t->check('a free-form object allows any key', [] === oac_object_problems($ff, ['type' => 'object'], (object)['x' => 1]));
$wo = ['type' => 'object', 'required' => ['name', 'password'], 'properties' => ['name' => ['type' => 'string'], 'password' => ['type' => 'string', 'writeOnly' => true]]];
$t->check('a response may leave out a required writeOnly key', [] === oac_object_problems($ff, $wo, (object)['name' => 'a']));
$t->check('a response must still carry a required plain key', [] !== oac_object_problems($ff, $wo, (object)['password' => 'x']));
$t->check('a schema with properties reports an unnamed key', [] !== oac_object_problems($ff, ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]], (object)['x' => 1]));

// 18. A create that answers 2xx with an unusable id still leaves a LEFTOVER, and nothing throws.
$w = $good;
$w['POST /widget'] = static function ($b) {
    return '[]' === $b ? [400, '{"error":"body"}'] : [201, '{"id":{},"name":"made"}'];
};
$log = [];
$send = oac_make_send($serve($w, $log), 'http://lab', [], []);
$threw = false;
try {
    $res = oac_run($doc, $send, ['writes' => true]);
} catch (\Throwable $e) {
    $threw = true;
    $res = ['records' => [], 'left' => []];
}
$t->check('an unusable id does not throw', !$threw);
$t->check('an unusable id is a LEFTOVER naming the create status', 1 === count($res['left']) && null === $res['left'][0]['id']
    && false !== strpos($res['left'][0]['detail'], 'create answered 201'));
$t->check('and the rest of that flow is skipped', $is($find($res, 'DELETE', '/widget/{id}'), 'SKIPPED'));
// A follow-up GET that THROWS (the send callable itself, not a 500) still gets its DELETE.
$log = [];
$inner = oac_make_send($serve($good, $log), 'http://lab', [], []);
$raw = static function ($m, $p, $b = null) use ($inner) {
    if ('GET' === $m && '/widget/99' === $p) {
        throw new \RuntimeException('boom');
    }
    return $inner($m, $p, $b);
};
$threw = false;
try {
    $res = oac_run($doc, $raw, ['writes' => true]);
} catch (\Throwable $e) {
    $threw = true;
    $res = ['records' => [], 'left' => []];
}
$deleted = false;
foreach ($log as $c) {
    $deleted = $deleted || ('DELETE' === $c['method'] && '/widget/99' === $c['path']);
}
$t->check('a throwing GET does not abort the run', !$threw);
$t->check('a throwing GET still gets its DELETE', $deleted);
$t->check('and the throw is a MISMATCH naming no response', $is($find($res, 'GET', '/widget/{id}', false), 'MISMATCH', 'no response'));

// 19. A --url with credentials is refused, and the message never echoes it.
$msg = (string)oac_url_problem('https://alice:hunter2@lab.example/fog');
$t->check('user:pass@ is refused without echoing it', '' !== $msg && false === strpos($msg, 'hunter2')
    && false === strpos($msg, 'alice') && false === strpos($msg, 'lab.example'));
$t->check('a bare user@ is refused too', null !== oac_url_problem('https://alice@lab.example/fog'));
$t->check('a plain URL passes', null === oac_url_problem('https://lab.example/fog'));
$t->check('a non-http scheme is refused', null !== oac_url_problem('file://lab.example/etc'));
$cli = static function (array $args, array $env) {
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'oac-err-');
    $p = proc_open(
        array_merge([PHP_BINARY, __DIR__ . '/../bin/openapi-conformance.php'], $args),
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($p);
    $out .= (string)file_get_contents($errFile);
    @unlink($errFile);
    return [$status, $out];
};
// Tokens are set so that, without the refusal, the run would go on and fail
// at the document fetch, which quotes the URL.
list($rc, $out) = $cli(['--url', 'https://alice:hunter2@127.0.0.1:9/fog', '--timeout', '1'], ['FOG_API_TOKEN' => 'a', 'FOG_USER_TOKEN' => 'b']);
$t->check('the CLI exits 2 on a URL with credentials and prints none of it', 2 === $rc
    && false === strpos($out, 'hunter2') && false === strpos($out, 'alice'));

// 20. Session auth.
$sid = 'SESSIONID0123456789abcdef';
$csrf = 'CSRFTOKEN0123456789';
$page = '<html><meta name="csrf-token" content="' . $csrf . '"/></html>';
$sw = $good + [
    'GET /management/index.php?node=home' => [200, $page],
    'GET /system/openapi' => [200, '{}'],
];
$log = [];
$setup = oac_session_setup($serve($sw, $log), 'http://lab', $sid);
$t->check('a signed-in session sets up', null === $setup['error'] && is_callable($setup['send']));
$send = $setup['send'];
$send('GET', '/info', null);
$send('POST', '/widget', '[]');
$send('DELETE', '/widget/99', null);
$onGet = $onWrite = $noCookie = $tokenHdr = 0;
foreach ($log as $c) {
    $hasCookie = in_array('Cookie: PHPSESSID=' . $sid, $c['headers'], true);
    $noCookie += $hasCookie ? 0 : 1;
    $csrfHdr = in_array('X-CSRF-Token: ' . $csrf, $c['headers'], true);
    if ('GET' === $c['method']) {
        $onGet += $csrfHdr ? 1 : 0;
    } else {
        $onWrite += $csrfHdr ? 1 : 0;
    }
    foreach ($c['headers'] as $h) {
        $tokenHdr += (0 === stripos($h, 'fog-api-token') || 0 === stripos($h, 'fog-user-token')) ? 1 : 0;
    }
}
$t->check('the session cookie is on every request', 0 === $noCookie && count($log) >= 5);
$t->check('the CSRF header rides on non-GET requests only', 0 === $onGet && 2 === $onWrite);
$t->check('no token header is sent in session mode', 0 === $tokenHdr);
$t->check('the page is asked for as HTML', in_array('Accept: text/html', $log[0]['headers'], true));
$sw['GET /info'] = [0, '', "failed; Cookie: PHPSESSID=$sid X-CSRF-Token: $csrf"];
$log = [];
$setup = oac_session_setup($serve($sw, $log), 'http://lab', $sid);
$r = $setup['send']('GET', '/info', null);
$t->check('the session id and CSRF token are redacted from transport errors', false === strpos((string)$r['error'], $sid)
    && false === strpos((string)$r['error'], $csrf) && false !== strpos((string)$r['error'], '***'));
$bad = $sw;
$bad['GET /management/index.php?node=home'] = [302, ''];
$setup = oac_session_setup($serve($bad, $log), 'http://lab', $sid);
$t->check('a page that redirects to sign in fails the setup', null === $setup['send'] && false !== strpos((string)$setup['error'], 'redirected'));
$bad['GET /management/index.php?node=home'] = [200, '<html>login form</html>'];
$setup = oac_session_setup($serve($bad, $log), 'http://lab', $sid);
$t->check('a page with no csrf-token fails the setup', null === $setup['send'] && false !== strpos((string)$setup['error'], 'csrf-token'));
$bad = $sw;
$bad['GET /whoami'] = [401, ''];
$setup = oac_session_setup($serve($bad, $log), 'http://lab', $sid);
$t->check('an API that rejects the session fails the setup', null === $setup['send'] && false !== strpos((string)$setup['error'], 'did not accept'));
$t->check('a session id must look like one', oac_session_id_ok($sid) && !oac_session_id_ok('short') && !oac_session_id_ok("bad id with spaces 1234567890"));
$file = tempnam(sys_get_temp_dir(), 'oac');
file_put_contents($file, $sid);
list($rc, $out) = $cli(['--url', 'https://127.0.0.1:9/fog', '--session-file', $file], ['FOG_API_TOKEN' => 'TOKENVALUE1', 'PATH' => (string)getenv('PATH')]);
$t->check('--session-file with env tokens set exits 2 and prints neither', 2 === $rc && false !== strpos($out, 'mutually exclusive')
    && false === strpos($out, 'TOKENVALUE1') && false === strpos($out, $sid));
file_put_contents($file, 'not a session id!');
list($rc, $out) = $cli(['--url', 'https://127.0.0.1:9/fog', '--session-file', $file], ['PATH' => (string)getenv('PATH')]);
$t->check('a bad session file exits 2 and does not echo it', 2 === $rc && false === strpos($out, 'not a session id'));
unlink($file);

// A 3.1 type array must fail loudly. Cast to string it is "Array", which no
// case matches, so before the guard every value passed.
$t->check(
    'a type array is a problem, not a pass',
    false !== strpos((string)oac_type_problem($doc, ['type' => ['string', 'null']], 5), 'unsupported type array')
);
$t->check('a plain type still passes and still fails', null === oac_type_problem($doc, ['type' => 'string'], 'x')
    && null !== oac_type_problem($doc, ['type' => 'string'], 5));

$t->finish();
