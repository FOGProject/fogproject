<?php
/**
 * The checking logic behind bin/openapi-conformance.php.
 *
 * Plain functions, no classes, and nothing from FOG: the script talks to a
 * server over HTTP and this file never touches one. The transport is a
 * callable that the caller injects, so tests/openapi-conformance-checker.test.php
 * drives every function here with a hand-built document and a fake server.
 *
 * Functions, not a class, because tests/all-classes-load.test.php requires
 * every class in a tracked .php outside vendor/ and tests/ to autoload, and
 * a class in bin/ never can.
 *
 * The send callable has this shape:
 *
 *     function (string $method, string $path, ?string $jsonBody): array
 *         => ['status' => int, 'body' => string, 'error' => ?string]
 *
 * $path is relative to the server base, for example "/host/12". A status of 0
 * means no response arrived and `error` says why.
 *
 * The checker reads the unversioned document, which is OpenAPI 3.0 (`nullable`,
 * `oneOf` of bare types). The v1 document is 3.1 (`type` arrays), which this
 * file does not read: oac_type_problem() fails on a type array on purpose.
 *
 * PHP version 7.4+
 *
 * @category Tools
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * An id no lab row has. Used to ask for a missing object.
 */
const OAC_MISSING_ID = 2147483646;

/**
 * The most problems one detail column lists before it says "+N more".
 */
const OAC_MAX_PROBLEMS = 6;

/**
 * Classes whose create is never sent, even with --writes, and why.
 *
 * The brief's list (storage, access control, tasking, plugin) plus the rows
 * that something else ACTS on: a task row the scheduler may pick up, a
 * filedeletequeue row a daemon turns into a file delete, a wake or power row
 * aimed at a host. Creating one for a few milliseconds is still a window.
 */
const OAC_SKIP_CREATE_CLASSES = [
    'storagenode' => 'storage infrastructure',
    'storagegroup' => 'storage infrastructure',
    'user' => 'access control',
    'role' => 'access control',
    'usergroup' => 'access control',
    'apitoken' => 'access control',
    'bootpin' => 'access control',
    'rolepermission' => 'access control',
    'roleuserassociation' => 'access control',
    'roleusergroupassociation' => 'access control',
    'usergroupmember' => 'access control',
    'ipxe' => 'boot menu content a booting host can read',
    'pxemenuoptions' => 'boot menu content a booting host can read',
    'task' => 'a tasking row the scheduler can act on',
    'scheduledtask' => 'a tasking row the scheduler can act on',
    'snapintask' => 'a tasking row the scheduler can act on',
    'snapinjob' => 'a tasking row the scheduler can act on',
    'multicastsession' => 'a tasking row the multicast manager can act on',
    'multicastsessionassociation' => 'a tasking row the multicast manager can act on',
    'plugin' => 'plugin install and remove',
    'filedeletequeue' => 'the file deleter daemon acts on these rows',
    'agentwake' => 'acts on a host',
    'powermanagement' => 'acts on a host',
];

/**
 * Follow one local "#/a/b" pointer.
 *
 * @param array  $doc The OpenAPI document.
 * @param string $ref The pointer.
 *
 * @return mixed|null The target, or null when it does not resolve.
 */
function oac_pointer(array $doc, $ref)
{
    if (0 !== strpos((string)$ref, '#/')) {
        return null;
    }
    $node = $doc;
    foreach (explode('/', substr((string)$ref, 2)) as $part) {
        $part = str_replace(['~1', '~0'], ['/', '~'], $part);
        if (!is_array($node) || !array_key_exists($part, $node)) {
            return null;
        }
        $node = $node[$part];
    }
    return $node;
}

/**
 * Follow a chain of $ref until a node that is not one.
 *
 * @param array $doc  The OpenAPI document.
 * @param mixed $node A schema, response or parameter, or a $ref to one.
 *
 * @return mixed The resolved node, or null for a dangling ref or a cycle.
 */
function oac_resolve(array $doc, $node)
{
    for ($depth = 0; $depth < 20; $depth++) {
        if (!is_array($node) || !isset($node['$ref'])) {
            return $node;
        }
        $node = oac_pointer($doc, $node['$ref']);
    }
    return null;
}

/**
 * Every operation in the document, in document order.
 *
 * @param array $doc The OpenAPI document.
 *
 * @return array A list of [method (lowercase), path, operation].
 */
function oac_operations(array $doc)
{
    $out = [];
    $methods = ['get', 'put', 'post', 'delete', 'patch'];
    foreach ((array)($doc['paths'] ?? []) as $path => $item) {
        foreach ($methods as $method) {
            if (isset($item[$method]) && is_array($item[$method])) {
                $out[] = [$method, (string)$path, $item[$method]];
            }
        }
    }
    return $out;
}

/**
 * The names of the {placeholders} in a path.
 *
 * @param string $path A documented path.
 *
 * @return array
 */
function oac_placeholders($path)
{
    preg_match_all('/\{([^}]+)\}/', (string)$path, $m);
    return $m[1];
}

/**
 * A path split into its segments.
 *
 * @param string $path A documented path.
 *
 * @return array
 */
function oac_segments($path)
{
    return array_values(array_filter(
        explode('/', (string)$path),
        static function ($s) {
            return '' !== $s;
        }
    ));
}

/**
 * Why an operation is never sent, whatever the flags say.
 *
 * Tasking, join, plugin install and remove, system writes, uploads, schema
 * routes, the pin issue, anything the summary calls bulk, the SQL export
 * stream, agent protocol writes, and create on the classes in
 * OAC_SKIP_CREATE_CLASSES.
 *
 * @param string $method lowercase HTTP method.
 * @param string $path   Documented path.
 * @param array  $op     The operation.
 *
 * @return string|null The reason, or null when the operation may be planned.
 */
function oac_skip_reason($method, $path, array $op)
{
    $seg = oac_segments($path);
    $first = $seg[0] ?? '';
    $last = $seg ? $seg[count($seg) - 1] : '';
    foreach ($seg as $i => $s) {
        if ($i >= 1 && in_array($s, ['task', 'cancel', 'current', 'active'], true)) {
            return 'tasking operation';
        }
        if (in_array($s, ['createwithfile', 'uploadsnapinfiles'], true)) {
            return 'file upload';
        }
        if ('schema' === $s) {
            return 'schema route';
        }
    }
    if ('join' === $last) {
        return 'join operation';
    }
    if ('multicastsession' === $first && 'pin' === $last) {
        return 'boot pin issue';
    }
    if ('plugin' === $first && 'get' !== $method) {
        return 'plugin install or remove';
    }
    if ('system' === $first && 'get' !== $method) {
        return 'system write';
    }
    if ('agent' === $first && 'get' !== $method) {
        return 'agent protocol write; needs an enrolled agent';
    }
    if ('system' === $first && 'export' === $last) {
        return 'streams the full SQL export; not JSON';
    }
    $summary = (string)($op['summary'] ?? '');
    if (1 === preg_match('/delete[- ]all|bulk|purge|wipe|truncate|flush/i', $summary)
        || in_array($last, ['purge', 'flush', 'truncate', 'deleteall'], true)
    ) {
        return 'bulk or delete-all operation';
    }
    if ('post' === $method && 1 === count($seg)
        && isset(OAC_SKIP_CREATE_CLASSES[$first])
    ) {
        return 'create skipped: ' . OAC_SKIP_CREATE_CLASSES[$first];
    }
    return null;
}

/**
 * The response codes an operation documents, as strings.
 *
 * @param array $op The operation.
 *
 * @return array
 */
function oac_codes(array $op)
{
    return array_map('strval', array_keys((array)($op['responses'] ?? [])));
}

/**
 * The documented response for a status: the exact code, else a "2XX" range,
 * else `default`.
 *
 * @param array $doc    The document.
 * @param array $op     The operation.
 * @param int   $status The status the server sent.
 *
 * @return array|null The resolved response object, or null when undocumented.
 */
function oac_response_for(array $doc, array $op, $status)
{
    $responses = (array)($op['responses'] ?? []);
    foreach ([(string)$status, substr((string)$status, 0, 1) . 'XX', 'default'] as $key) {
        foreach ($responses as $code => $resp) {
            if (0 === strcasecmp((string)$code, $key)) {
                $r = oac_resolve($doc, $resp);
                return is_array($r) ? $r : [];
            }
        }
    }
    return null;
}

/**
 * The JSON type name of a decoded value (objects decoded as stdClass).
 *
 * @param mixed $v A decoded JSON value.
 *
 * @return string
 */
function oac_json_type($v)
{
    if (null === $v) {
        return 'null';
    }
    if (is_bool($v)) {
        return 'boolean';
    }
    if (is_int($v)) {
        return 'integer';
    }
    if (is_float($v)) {
        return 'number';
    }
    if (is_string($v)) {
        return 'string';
    }
    if (is_array($v)) {
        return 'array';
    }
    return 'object';
}

/**
 * Does a decoded value fit a schema's type? Shallow: the type, nullable,
 * oneOf, anyOf and allOf, and nothing underneath.
 *
 * @param array $doc    The document.
 * @param mixed $schema The schema, or a $ref to one.
 * @param mixed $value  The decoded JSON value.
 *
 * @return string|null "expected X, got Y", or null when it fits.
 */
function oac_type_problem(array $doc, $schema, $value)
{
    $schema = oac_resolve($doc, $schema);
    if (!is_array($schema) || !$schema) {
        return null;
    }
    $got = oac_json_type($value);
    if (null === $value && !empty($schema['nullable'])) {
        return null;
    }
    foreach (['oneOf', 'anyOf'] as $union) {
        if (isset($schema[$union]) && is_array($schema[$union])) {
            foreach ($schema[$union] as $branch) {
                if (null === oac_type_problem($doc, $branch, $value)) {
                    return null;
                }
            }
            return "expected one of the $union types, got $got";
        }
    }
    if (isset($schema['allOf']) && is_array($schema['allOf'])) {
        foreach ($schema['allOf'] as $part) {
            $p = oac_type_problem($doc, $part, $value);
            if (null !== $p) {
                return $p;
            }
        }
    }
    if (!isset($schema['type'])) {
        return null;
    }
    if (is_array($schema['type'])) {
        // A 3.1 type array. This checker reads the 3.0 document, so it has no
        // rule for one: say so, rather than let (string) turn it into "Array"
        // and let the default arm below accept every value.
        return 'unsupported type array in the document: this checker reads OpenAPI 3.0';
    }
    $want = (string)$schema['type'];
    $ok = false;
    switch ($want) {
        case 'integer':
            $ok = is_int($value) || (is_float($value) && floor($value) === $value);
            break;
        case 'number':
            $ok = is_int($value) || is_float($value);
            break;
        case 'string':
            $ok = is_string($value);
            break;
        case 'boolean':
            $ok = is_bool($value);
            break;
        case 'array':
            $ok = is_array($value);
            break;
        case 'object':
            $ok = is_object($value);
            break;
        default:
            $ok = true;
    }
    return $ok ? null : "expected $want, got $got";
}

/**
 * Check one decoded object against an object schema, top level only.
 *
 * Required keys present; every key sent is a property unless
 * additionalProperties allows it (an absent additionalProperties does NOT
 * allow it, which is the point); each value's type matches.
 *
 * @param array    $doc    The document.
 * @param mixed    $schema The object schema.
 * @param \stdClass $obj   The decoded object.
 * @param string   $label  Prefix for each problem, "" or "row: ".
 *
 * @return array Problem strings.
 */
function oac_object_problems(array $doc, $schema, $obj, $label = '')
{
    $schema = oac_resolve($doc, $schema);
    $schema = is_array($schema) ? $schema : [];
    $props = (array)($schema['properties'] ?? []);
    // A free-form object ({type: object}, no properties) allows any key, as
    // OAS says when additionalProperties is absent. Where the document does
    // name properties, an unnamed key is still reported: that is the drift
    // this tool exists to find.
    $extra = $schema['additionalProperties'] ?? ([] === $props);
    $out = [];
    foreach ((array)($schema['required'] ?? []) as $req) {
        // OAS 3.0.3: a writeOnly property in `required` is required in a
        // request only. A response may leave it out (a password is sent, and
        // never returned).
        $reqSchema = oac_resolve($doc, $props[$req] ?? []);
        if (is_array($reqSchema) && !empty($reqSchema['writeOnly'])) {
            continue;
        }
        if (!property_exists($obj, (string)$req)) {
            $out[] = $label . "missing required key $req";
        }
    }
    foreach (get_object_vars($obj) as $key => $value) {
        $key = (string)$key;
        if (array_key_exists($key, $props)) {
            $p = oac_type_problem($doc, $props[$key], $value);
            if (null !== $p) {
                $out[] = $label . "key $key: $p";
            }
        } elseif (true === $extra) {
            continue;
        } elseif (is_array($extra)) {
            $p = oac_type_problem($doc, $extra, $value);
            if (null !== $p) {
                $out[] = $label . "key $key: $p";
            }
        } else {
            $out[] = $label . "undocumented key $key";
        }
    }
    return $out;
}

/**
 * Is this schema the paged list envelope (or a page of one row type)?
 *
 * Recognized by shape: an object whose properties name both `data` (an
 * array) and `recordsTotal`. ValueList has `data` and no recordsTotal, so
 * the unpaged routes are checked at the top level only.
 *
 * @param array $doc    The document.
 * @param mixed $schema The schema.
 *
 * @return bool
 */
function oac_is_envelope(array $doc, $schema)
{
    $schema = oac_resolve($doc, $schema);
    $props = is_array($schema) ? (array)($schema['properties'] ?? []) : [];
    return isset($props['data'], $props['recordsTotal'])
        && 'array' === (string)(oac_resolve($doc, $props['data'])['type'] ?? '');
}

/**
 * Check a decoded success body against its schema: shallow, plus the first
 * row of a list envelope.
 *
 * @param array $doc    The document.
 * @param mixed $schema The response schema.
 * @param mixed $value  The decoded body.
 *
 * @return array Problem strings.
 */
function oac_body_problems(array $doc, $schema, $value)
{
    $resolved = oac_resolve($doc, $schema);
    if (!is_array($resolved) || !$resolved) {
        return [];
    }
    $isObject = (isset($resolved['type']) && 'object' === $resolved['type'])
        || isset($resolved['properties']);
    if (!$isObject) {
        $p = oac_type_problem($doc, $resolved, $value);
        return null === $p ? [] : ["body: $p"];
    }
    if (!is_object($value)) {
        return ['body: expected object, got ' . oac_json_type($value)];
    }
    $out = oac_object_problems($doc, $resolved, $value);
    if (oac_is_envelope($doc, $resolved)) {
        $rows = $value->data ?? null;
        $items = oac_resolve($doc, $resolved['properties']['data'])['items'] ?? [];
        if (is_array($rows) && $rows) {
            $first = $rows[0];
            $itemsResolved = oac_resolve($doc, $items);
            if (is_object($first) && is_array($itemsResolved)
                && (isset($itemsResolved['properties']) || isset($itemsResolved['required']))
            ) {
                $out = array_merge(
                    $out,
                    oac_object_problems($doc, $itemsResolved, $first, 'row: ')
                );
            } else {
                $p = oac_type_problem($doc, $items, $first);
                if (null !== $p) {
                    $out[] = "row: $p";
                }
            }
        }
    }
    return $out;
}

/**
 * The JSON schema a response documents, or null when it documents none.
 *
 * @param array $response A resolved response object.
 *
 * @return mixed|null
 */
function oac_response_schema(array $response)
{
    return $response['content']['application/json']['schema'] ?? null;
}

/**
 * Judge one answer against one operation.
 *
 * Status first; then, for the documented response: a 202 or 204 has an empty
 * body; a 2xx with a JSON schema has a valid body that fits; an error with a
 * JSON schema has a JSON body carrying the key the schema names (its
 * required keys, else its first property).
 *
 * @param array  $doc    The document.
 * @param array  $op     The operation.
 * @param int    $status The status the server sent.
 * @param string $body   The raw body.
 *
 * @return array Problem strings. Empty means the answer conforms.
 */
function oac_judge(array $doc, array $op, $status, $body)
{
    $resp = oac_response_for($doc, $op, $status);
    if (null === $resp) {
        return [
            'sent ' . $status . ', documented ' . implode('/', oac_codes($op))
        ];
    }
    $trimmed = trim((string)$body);
    if (in_array((int)$status, [202, 204], true) && !isset($resp['content'])) {
        return '' === $trimmed
            ? []
            : ['documented as no body, but sent ' . strlen($trimmed) . ' bytes'];
    }
    $schema = oac_response_schema($resp);
    if (null === $schema) {
        return [];
    }
    $value = json_decode((string)$body);
    if ('' === $trimmed || (null === $value && 'null' !== $trimmed)) {
        return ['body is not valid JSON'];
    }
    if ((int)$status >= 200 && (int)$status < 300) {
        return oac_body_problems($doc, $schema, $value);
    }
    $s = oac_resolve($doc, $schema);
    $keys = is_array($s) ? (array)($s['required'] ?? []) : [];
    if (!$keys && is_array($s) && !empty($s['properties'])) {
        $keys = [(string)array_key_first($s['properties'])];
    }
    if (!$keys) {
        return [];
    }
    if (!is_object($value)) {
        return ['error body: expected object, got ' . oac_json_type($value)];
    }
    $out = [];
    foreach ($keys as $k) {
        if (!property_exists($value, (string)$k)) {
            $out[] = "error body lacks the key $k";
        }
    }
    return $out;
}

/**
 * The two auth headers. Each value is sent exactly as given.
 *
 * RouteAuth::_testToken() and RouteAuth::_testAuth() base64_decode() the
 * header, so the value is the base64 form the FOG UI displays. The caller
 * supplies that form; nothing here encodes or decodes it.
 *
 * @param string $apiToken  The fog-api-token header value.
 * @param string $userToken The fog-user-token header value.
 *
 * @return array Header lines.
 */
function oac_auth_headers($apiToken, $userToken)
{
    return [
        'fog-api-token: ' . $apiToken,
        'fog-user-token: ' . $userToken,
    ];
}

/**
 * Replace every secret in a text with ***.
 *
 * @param string $text    Text that may carry a secret.
 * @param array  $secrets The secrets.
 *
 * @return string
 */
function oac_redact($text, array $secrets)
{
    foreach ($secrets as $s) {
        if ('' !== (string)$s) {
            $text = str_replace((string)$s, '***', (string)$text);
        }
    }
    return (string)$text;
}

/**
 * Bind a transport to a base URL and a header set, giving the send callable.
 *
 * The transport is function (string $method, string $url, array $headers,
 * ?string $body): array with the status, body and error keys. Any text that
 * comes back as an error is redacted, so a transport that echoes its
 * request headers cannot put a token into a report.
 *
 * @param callable $transport The HTTP transport.
 * @param string   $base      The server base URL, no trailing slash.
 * @param array    $headers   Header lines.
 * @param array    $secrets   Values never to let out.
 * @param array    $writeHeaders Header lines added to a non-GET request only.
 *
 * @return callable The send callable; a fourth argument adds header lines
 *                  to one request.
 */
function oac_make_send(callable $transport, $base, array $headers, array $secrets, array $writeHeaders = [])
{
    return static function ($method, $path, $body = null, array $extra = []) use ($transport, $base, $headers, $secrets, $writeHeaders) {
        $method = strtoupper((string)$method);
        // $writeHeaders (the CSRF header) ride on a non-GET request only.
        $all = array_merge($headers, $extra, 'GET' === $method ? [] : $writeHeaders);
        try {
            $r = $transport($method, $base . $path, $all, $body);
        } catch (\Throwable $e) {
            $r = ['status' => 0, 'body' => '', 'error' => $e->getMessage()];
        }
        $err = $r['error'] ?? null;
        return [
            'status' => (int)($r['status'] ?? 0),
            'body' => (string)($r['body'] ?? ''),
            'error' => null === $err ? null : oac_redact((string)$err, $secrets),
        ];
    };
}

/**
 * Why a --url is unusable, without echoing it.
 *
 * A URL with user:pass@ would put a credential into argv and into any error
 * line that quotes the URL.
 *
 * @param string $url The --url value.
 *
 * @return string|null The reason, or null when the URL is fine.
 */
function oac_url_problem($url)
{
    $parts = parse_url((string)$url);
    if (false === $parts || !isset($parts['scheme'], $parts['host'])
        || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
    ) {
        return 'the --url is not an absolute http(s) URL';
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return 'the --url carries credentials (user:pass@); remove them';
    }
    return null;
}

/**
 * Is this text usable as a PHP session id (the cookie value)?
 *
 * @param string $id The id read from the session file, already trimmed.
 *
 * @return bool
 */
function oac_session_id_ok($id)
{
    return 1 === preg_match('/^[A-Za-z0-9,-]{16,256}$/', (string)$id);
}

/**
 * Sign the run in with a FOG session instead of tokens.
 *
 * How a session reaches the API: the browser sends the PHP session cookie
 * (PHPSESSID, the PHP default name; init.php sets no session_name()), and
 * Route's constructor snapshots `$sessionAuthed = self::$FOGUser->isValid()`,
 * which is already true from the cookie. A state-changing request on that
 * path must then carry the session's CSRF token in the X-CSRF-Token header
 * (CSRF::requireForStateChanging()). The token is in the page's
 * `<meta name="csrf-token">` (management/other/index.php), and the
 * login page uses the same shell, so the meta alone proves nothing. The
 * proof is a GET /whoami with the cookie answering something other than 401
 * or 403.
 *
 * @param callable $transport The HTTP transport.
 * @param string   $base      The server base URL, no trailing slash.
 * @param string   $sid       The session id.
 *
 * @return array ['send' => callable|null, 'error' => string|null]
 */
function oac_session_setup(callable $transport, $base, $sid)
{
    $cookie = ['Cookie: PHPSESSID=' . $sid];
    $page = oac_make_send($transport, $base, $cookie, [$sid]);
    // ?node=home, not the bare index.php: a signed-in session gets a 308 from
    // the bare path to ?node=home. Signed out, this page answers 200 with the
    // sign-in form, which carries a csrf-token too, so the whoami step below
    // is the check that the session is signed in.
    $r = $page('GET', '/management/index.php?node=home', null, ['Accept: text/html']);
    if (0 === $r['status']) {
        return ['send' => null, 'error' => 'no response from the server: ' . (string)$r['error']];
    }
    if ($r['status'] >= 300 && $r['status'] < 400) {
        return ['send' => null, 'error' => 'the server redirected the home page (HTTP ' . $r['status'] . ')'];
    }
    if (200 !== $r['status']
        || 1 !== preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $r['body'], $m)
    ) {
        return ['send' => null, 'error' => 'the page has no csrf-token (HTTP ' . $r['status'] . '); the session is not signed in'];
    }
    $csrf = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    $send = oac_make_send($transport, $base, $cookie, [$sid, $csrf], ['X-CSRF-Token: ' . $csrf]);
    $w = $send('GET', '/whoami', null);
    if (0 === $w['status']) {
        return ['send' => null, 'error' => 'no response from the server: ' . (string)$w['error']];
    }
    if (200 !== $w['status']) {
        return ['send' => null, 'error' => 'the API did not accept the session (HTTP ' . $w['status'] . ')'];
    }
    return ['send' => $send, 'error' => null];
}

/**
 * The list path that feeds ids to a "/{class}/{id}" path.
 *
 * @param array  $doc  The document.
 * @param string $path A documented path.
 *
 * @return string|null "/class" when the path is exactly /class/{id} and
 *                     /class has a GET, else null.
 */
function oac_list_path_for(array $doc, $path)
{
    $seg = oac_segments($path);
    if (2 !== count($seg) || '{id}' !== $seg[1]) {
        return null;
    }
    $list = '/' . $seg[0];
    return isset($doc['paths'][$list]['get']) ? $list : null;
}

/**
 * A cached GET of a path that has no placeholders.
 *
 * @param array    $st   Run state.
 * @param callable $send The send callable.
 * @param string   $path The path.
 *
 * @return array The send result.
 */
function oac_get(array &$st, callable $send, $path)
{
    if (!isset($st['cache'][$path])) {
        $st['cache'][$path] = $send('GET', $path, null);
    }
    return $st['cache'][$path];
}

/**
 * The id of the first row of a list, or the reason there is none.
 *
 * @param array    $st       Run state.
 * @param callable $send     The send callable.
 * @param string   $listPath The list path.
 * @param string   $field    The key to read.
 *
 * @return array [value|null, reason]
 */
function oac_first_value(array &$st, callable $send, $listPath, $field = 'id')
{
    $r = oac_get($st, $send, $listPath);
    if (200 !== $r['status']) {
        return [null, "GET $listPath answered " . $r['status']];
    }
    $v = json_decode($r['body']);
    $rows = is_object($v) ? ($v->data ?? null) : null;
    if (!is_array($rows) || !$rows) {
        return [null, 'no rows'];
    }
    $row = $rows[0];
    if (!is_object($row) || !isset($row->$field)) {
        return [null, "first row has no $field"];
    }
    return [$row->$field, ''];
}

/**
 * Does --only select this operation? An empty filter selects everything.
 *
 * @param string $only   The --only text.
 * @param string $method The method.
 * @param string $path   The documented path.
 *
 * @return bool
 */
function oac_selected($only, $method, $path)
{
    return '' === (string)$only
        || false !== stripos(strtoupper($method) . ' ' . $path, (string)$only);
}

/**
 * Append a record, unless --only filters it out.
 *
 * @param array  $st     Run state.
 * @param string $result OK, MISMATCH or SKIPPED.
 * @param string $method lowercase method.
 * @param string $path   Documented path.
 * @param string $detail One line.
 * @param array  $extra  Extra keys for the JSON report.
 *
 * @return void
 */
function oac_record(array &$st, $result, $method, $path, $detail, array $extra = [])
{
    if (!oac_selected($st['only'], $method, $path)) {
        return;
    }
    $st['records'][] = [
        'result' => $result,
        'method' => strtoupper($method),
        'path' => $path,
        'detail' => $detail,
    ] + $extra;
}

/**
 * Turn an answer into a record.
 *
 * @param array  $st     Run state.
 * @param array  $doc    The document.
 * @param array  $op     The operation.
 * @param string $method lowercase method.
 * @param string $path   Documented path.
 * @param array  $r      The send result.
 * @param string $note   Text put before the status, "" for none.
 * @param array  $extra  Extra keys for the JSON report.
 *
 * @return string The result word, so a flow can branch on it.
 */
function oac_record_answer(array &$st, array $doc, array $op, $method, $path, array $r, $note = '', array $extra = [])
{
    $prefix = '' === $note ? '' : $note . ': ';
    if (0 === $r['status']) {
        oac_record($st, 'MISMATCH', $method, $path, $prefix . 'no response: ' . (string)$r['error'], $extra);
        return 'MISMATCH';
    }
    $problems = oac_judge($doc, $op, $r['status'], $r['body']);
    if (!$problems) {
        oac_record($st, 'OK', $method, $path, $prefix . 'sent ' . $r['status'], $extra + ['status' => $r['status']]);
        return 'OK';
    }
    $shown = array_slice($problems, 0, OAC_MAX_PROBLEMS);
    if (count($problems) > OAC_MAX_PROBLEMS) {
        $shown[] = '+' . (count($problems) - OAC_MAX_PROBLEMS) . ' more';
    }
    oac_record(
        $st,
        'MISMATCH',
        $method,
        $path,
        $prefix . implode('; ', $shown),
        $extra + ['status' => $r['status'], 'problems' => $problems]
    );
    return 'MISMATCH';
}

/**
 * A sample value for one required property, or the reason there is none.
 *
 * @param array    $st       Run state.
 * @param array    $doc      The document.
 * @param callable $send     The send callable.
 * @param string   $name     The property name.
 * @param mixed    $schema   The property schema.
 * @param string   $marker   The unique text for strings.
 *
 * @return array [value, reason]; reason is "" on success.
 */
function oac_sample(array &$st, array $doc, callable $send, $name, $schema, $marker)
{
    $schema = oac_resolve($doc, $schema);
    $schema = is_array($schema) ? $schema : [];
    if (isset($schema['x-fog-references']['class'])) {
        $class = (string)$schema['x-fog-references']['class'];
        $field = (string)($schema['x-fog-references']['field'] ?? 'id');
        if (!isset($doc['paths']['/' . $class]['get'])) {
            return [null, "required $name references $class, which has no list route"];
        }
        list($v, $why) = oac_first_value($st, $send, '/' . $class, $field);
        return null === $v
            ? [null, "required $name references $class: $why"]
            : [$v, ''];
    }
    if (isset($schema['enum'][0])) {
        return [$schema['enum'][0], ''];
    }
    switch ($schema['type'] ?? '') {
        case 'string':
            $v = $marker;
            if (isset($schema['maxLength'])) {
                $v = substr($v, 0, max(1, (int)$schema['maxLength']));
            }
            return [$v, ''];
        case 'integer':
        case 'number':
            return [isset($schema['minimum']) ? (int)ceil($schema['minimum']) : 0, ''];
        case 'boolean':
            return [false, ''];
        case 'array':
            return [[], ''];
        case 'object':
            return [new \stdClass(), ''];
    }
    return [null, "cannot build a value for required $name"];
}

/**
 * The create body for a class, from its request schema.
 *
 * @param array    $st     Run state.
 * @param array    $doc    The document.
 * @param callable $send   The send callable.
 * @param array    $op     The POST operation.
 * @param string   $marker Unique text.
 *
 * @return array [json string|null, reason]
 */
function oac_build_body(array &$st, array $doc, callable $send, array $op, $marker)
{
    $body = oac_resolve($doc, $op['requestBody'] ?? []);
    $schema = oac_resolve($doc, $body['content']['application/json']['schema'] ?? []);
    if (!is_array($schema)) {
        return [null, 'no JSON request schema'];
    }
    $props = (array)($schema['properties'] ?? []);
    $required = (array)($schema['required'] ?? []);
    if (!$required && isset($props['name'])) {
        $required = ['name'];
    }
    $out = [];
    foreach ($required as $name) {
        if (!isset($props[$name])) {
            return [null, "required $name is not a documented property"];
        }
        list($v, $why) = oac_sample($st, $doc, $send, (string)$name, $props[$name], $marker);
        if ('' !== $why) {
            return [null, $why];
        }
        $out[$name] = $v;
    }
    return [json_encode($out ? $out : new \stdClass()), ''];
}

/**
 * The first string property the update may set: name, else description.
 *
 * @param array $doc The document.
 * @param array $op  The POST (create) operation.
 *
 * @return array|null [field, maxLength|null], or null for none.
 */
function oac_update_field(array $doc, array $op)
{
    $body = oac_resolve($doc, $op['requestBody'] ?? []);
    $schema = oac_resolve($doc, $body['content']['application/json']['schema'] ?? []);
    $props = is_array($schema) ? (array)($schema['properties'] ?? []) : [];
    foreach (['name', 'description'] as $f) {
        $p = isset($props[$f]) ? oac_resolve($doc, $props[$f]) : null;
        if (is_array($p) && 'string' === ($p['type'] ?? '') && empty($p['readOnly'])) {
            return [$f, isset($p['maxLength']) ? (int)$p['maxLength'] : null];
        }
    }
    return null;
}

/**
 * Run the create, read, update, delete flow for one class, once.
 *
 * Always deletes what it created. Anything it cannot delete goes in
 * $st['left'].
 *
 * @param array    $st    Run state.
 * @param array    $doc   The document.
 * @param callable $send  The send callable.
 * @param string   $class The class (first path segment).
 *
 * @return array Per method (post, get, put, delete): ['skip' => reason]
 *               or ['r' => send result, 'note' => text].
 */
function oac_flow(array &$st, array $doc, callable $send, $class)
{
    if (!isset($st['flow'][$class])) {
        $st['flow'][$class] = oac_flow_run($st, $doc, $send, $class);
    }
    return $st['flow'][$class];
}

/**
 * The body of oac_flow(), which caches it.
 *
 * @param array    $st    Run state.
 * @param array    $doc   The document.
 * @param callable $send  The send callable.
 * @param string   $class The class (first path segment).
 *
 * @return array As oac_flow().
 */
function oac_flow_run(array &$st, array $doc, callable $send, $class)
{
    $flow = [];
    $paths = $doc['paths'];
    $post = $paths['/' . $class]['post'];
    $marker = 'oacheck-' . bin2hex(random_bytes(3));
    list($body, $why) = oac_build_body($st, $doc, $send, $post, $marker);
    $nothing = 'create did not produce an object';
    if (null === $body) {
        $flow['post'] = ['skip' => 'could not build a create body: ' . $why];
        $flow['get'] = $flow['put'] = $flow['delete'] = ['skip' => $nothing];
        return $flow;
    }
    $created = oac_safe($send, 'POST', '/' . $class, $body);
    $flow['post'] = ['r' => $created];
    if ($created['status'] < 200 || $created['status'] >= 300) {
        $flow['get'] = $flow['put'] = $flow['delete'] = ['skip' => $nothing];
        return $flow;
    }
    // Everything after a 2xx create is inside the try, so the DELETE runs
    // whatever happens to the id or to a later step. A 2xx means an object
    // may exist, even when the id cannot be read.
    $one = null;
    $id = null;
    try {
        $value = json_decode($created['body']);
        $id = is_object($value) ? ($value->id ?? null) : null;
        if (!is_int($id) && !(is_string($id) && '' !== $id)) {
            $st['left'][] = [
                'class' => $class,
                'id' => null,
                'detail' => "create answered {$created['status']} with no usable id; look for $marker",
            ];
            $flow['get'] = $flow['put'] = $flow['delete'] = ['skip' => $nothing];
            return $flow;
        }
        $one = '/' . $class . '/' . rawurlencode((string)$id);
        $flow['get'] = ['r' => oac_safe($send, 'GET', $one, null), 'note' => 'created row'];
        $field = isset($paths['/' . $class . '/{id}']['put'])
            ? oac_update_field($doc, $post)
            : null;
        if (null === $field) {
            $flow['put'] = ['skip' => 'no string name or description to update'];
        } else {
            $v = 'oacheck-' . bin2hex(random_bytes(3));
            if (null !== $field[1]) {
                $v = substr($v, 0, max(1, $field[1]));
            }
            $flow['put'] = [
                'r' => oac_safe($send, 'PUT', $one, json_encode([$field[0] => $v])),
                'note' => "set {$field[0]}",
            ];
        }
    } finally {
        if (null !== $one) {
            $del = oac_safe($send, 'DELETE', $one, null);
            $flow['delete'] = ['r' => $del];
            if ($del['status'] < 200 || $del['status'] >= 300) {
                $st['left'][] = [
                    'class' => $class,
                    'id' => $id,
                    'detail' => "DELETE answered {$del['status']}",
                ];
            }
        }
    }
    return $flow;
}

/**
 * Call the send callable and turn a throw into a status-0 answer, so a
 * failing step cannot skip the cleanup after it.
 *
 * @param callable    $send   The send callable.
 * @param string      $method The method.
 * @param string      $path   The path.
 * @param string|null $body   The JSON body.
 *
 * @return array The send result.
 */
function oac_safe(callable $send, $method, $path, $body)
{
    try {
        return $send($method, $path, $body);
    } catch (\Throwable $e) {
        // The message only: tests/class-name-derivation.test.php refuses a
        // raw class name as data, and this lib loads nothing from FOG.
        return ['status' => 0, 'body' => '', 'error' => $e->getMessage()];
    }
}

/**
 * Does an operation document a 400 for a body that is not a JSON object?
 *
 * @param array $doc The document.
 * @param array $op  The operation.
 *
 * @return bool
 */
function oac_documents_body_not_object(array $doc, array $op)
{
    $r = oac_response_for($doc, $op, 400);
    return is_array($r)
        && isset($op['responses']['400'])
        && 1 === preg_match('/not a JSON object/i', (string)($r['description'] ?? ''));
}

/**
 * Plan and run every operation in the document.
 *
 * GET with no placeholder is called. GET /{class}/{id} takes the id of the
 * first row of /{class}, and is also asked for OAC_MISSING_ID, which must
 * answer 404 when the document lists one. POST create and PUT update with a
 * documented "not a JSON object" 400 are sent `[]`: Route::create() and
 * Route::edit() call _requestObject() before they apply a field, so nothing
 * can be written. With $opts['writes'] the create/read/update/delete flow
 * runs per class. Everything else is SKIPPED with a reason.
 *
 * @param array    $doc  The document.
 * @param callable $send The send callable.
 * @param array    $opts 'writes' (bool) and 'only' (substring).
 *
 * @return array ['records' => list, 'left' => list]
 */
function oac_run(array $doc, callable $send, array $opts)
{
    $writes = !empty($opts['writes']);
    $st = [
        'only' => (string)($opts['only'] ?? ''),
        'cache' => [],
        'flow' => [],
        'records' => [],
        'left' => [],
    ];
    foreach (oac_operations($doc) as list($method, $path, $op)) {
        // Planning-time filter: an operation --only does not select is never
        // sent, nor is its probe or its class's write flow.
        if (!oac_selected($st['only'], $method, $path)) {
            continue;
        }
        $why = oac_skip_reason($method, $path, $op);
        if (null !== $why) {
            oac_record($st, 'SKIPPED', $method, $path, $why);
            continue;
        }
        $holders = oac_placeholders($path);
        if ('get' === $method) {
            oac_plan_get($st, $doc, $send, $op, $path, $holders);
            continue;
        }
        $seg = oac_segments($path);
        $class = $seg[0] ?? '';
        $isCreate = 'post' === $method && 1 === count($seg);
        $isItem = in_array($method, ['put', 'delete'], true)
            && 2 === count($seg) && '{id}' === $seg[1];
        // A class has the flow only when it has the whole generic shape:
        // POST /class and GET and DELETE /class/{id}. POST /unisearch has
        // none of it and is a search, not a create.
        $flowable = ($isCreate || $isItem)
            && isset($doc['paths']['/' . $class]['post'])
            && isset($doc['paths']['/' . $class . '/{id}']['get'], $doc['paths']['/' . $class . '/{id}']['delete'])
            && null === oac_skip_reason('post', '/' . $class, $doc['paths']['/' . $class]['post']);
        // Probes obey the same class skip list as the create, though they
        // cannot write: the list is "never touch these classes".
        if ($isCreate || ($isItem && 'put' === $method && !isset(OAC_SKIP_CREATE_CLASSES[$class]))) {
            oac_plan_probe($st, $doc, $send, $op, $method, $path);
        }
        if (!$writes) {
            oac_record($st, 'SKIPPED', $method, $path, 'write operation; needs --writes');
            continue;
        }
        // The flow sends create, GET, update and delete as one unit, so under
        // --only it runs only when the filter selects all of its writes
        // (e.g. --only /widget). Otherwise a filtered run would create or
        // update a row for an operation it was told to leave alone.
        if ($flowable && '' !== $st['only']
            && !(oac_selected($st['only'], 'post', '/' . $class)
            && oac_selected($st['only'], 'put', '/' . $class . '/{id}')
            && oac_selected($st['only'], 'delete', '/' . $class . '/{id}'))
        ) {
            oac_record($st, 'SKIPPED', $method, $path, 'the write flow runs only when --only selects its create, update and delete');
            continue;
        }
        if (!$flowable) {
            $createWhy = isset($doc['paths']['/' . $class]['post'])
                ? oac_skip_reason('post', '/' . $class, $doc['paths']['/' . $class]['post'])
                : null;
            $skipped = ($isCreate || $isItem) && null !== $createWhy
                ? 'no object of ours to change: ' . $createWhy
                : 'write operation outside the create/update/delete flow';
            oac_record($st, 'SKIPPED', $method, $path, $skipped);
            continue;
        }
        $flow = oac_flow($st, $doc, $send, $class);
        $step = $flow[$isCreate ? 'post' : $method];
        if (isset($step['skip'])) {
            oac_record($st, 'SKIPPED', $method, $path, $step['skip']);
        } elseif ($isCreate && ($step['r']['status'] < 200 || $step['r']['status'] >= 300)
            && null !== oac_response_for($doc, $op, $step['r']['status'])
        ) {
            // A documented refusal of a body built from the schema is not a
            // conformance finding: the checker could not make a valid object.
            oac_record(
                $st,
                'SKIPPED',
                $method,
                $path,
                'the server refused the generated body with ' . $step['r']['status']
                . '; rest of the flow not run'
            );
        } else {
            oac_record_answer($st, $doc, $op, $method, $path, $step['r'], (string)($step['note'] ?? ''));
        }
        if ($isCreate && isset($flow['get']['r'])) {
            $get = $doc['paths']['/' . $class . '/{id}']['get'] ?? null;
            if (is_array($get)) {
                oac_record_answer($st, $doc, $get, 'get', '/' . $class . '/{id}', $flow['get']['r'], 'created row');
            }
        }
    }
    return ['records' => $st['records'], 'left' => $st['left']];
}

/**
 * Plan and run one GET.
 *
 * @param array    $st      Run state.
 * @param array    $doc     The document.
 * @param callable $send    The send callable.
 * @param array    $op      The operation.
 * @param string   $path    Documented path.
 * @param array    $holders Placeholder names.
 *
 * @return void
 */
function oac_plan_get(array &$st, array $doc, callable $send, array $op, $path, array $holders)
{
    if (!$holders) {
        oac_record_answer($st, $doc, $op, 'get', $path, oac_get($st, $send, $path));
        return;
    }
    $list = oac_list_path_for($doc, $path);
    if (null === $list) {
        oac_record(
            $st,
            'SKIPPED',
            'get',
            $path,
            'path parameter {' . implode('}, {', $holders) . '} has no source of values'
        );
        return;
    }
    list($id, $why) = oac_first_value($st, $send, $list);
    if (null === $id) {
        oac_record($st, 'SKIPPED', 'get', $path, $why);
    } else {
        $r = $send('GET', $list . '/' . rawurlencode((string)$id), null);
        oac_record_answer($st, $doc, $op, 'get', $path, $r);
    }
    $r = $send('GET', $list . '/' . OAC_MISSING_ID, null);
    $note = 'probe id ' . OAC_MISSING_ID;
    if (0 !== $r['status'] && null !== oac_response_for($doc, $op, 404) && 404 !== $r['status']) {
        oac_record(
            $st,
            'MISMATCH',
            'get',
            $path,
            $note . ': sent ' . $r['status'] . ', the document lists 404 for a missing object',
            ['probe' => true, 'status' => $r['status']]
        );
        return;
    }
    oac_record_answer($st, $doc, $op, 'get', $path, $r, $note, ['probe' => true]);
}

/**
 * Send `[]` to a create or update that documents a "not a JSON object" 400.
 *
 * @param array    $st     Run state.
 * @param array    $doc    The document.
 * @param callable $send   The send callable.
 * @param array    $op     The operation.
 * @param string   $method lowercase method, post or put.
 * @param string   $path   Documented path.
 *
 * @return void
 */
function oac_plan_probe(array &$st, array $doc, callable $send, array $op, $method, $path)
{
    if (!oac_documents_body_not_object($doc, $op)) {
        return;
    }
    $target = $path;
    if ('put' === $method) {
        $list = oac_list_path_for($doc, $path);
        if (null === $list) {
            return;
        }
        list($id, $why) = oac_first_value($st, $send, $list);
        if (null === $id) {
            oac_record($st, 'SKIPPED', $method, $path, 'probe, non-object body: ' . $why, ['probe' => true]);
            return;
        }
        $target = $list . '/' . rawurlencode((string)$id);
    }
    $r = $send(strtoupper($method), $target, '[]');
    if (400 !== $r['status'] && 0 !== $r['status']) {
        oac_record(
            $st,
            'MISMATCH',
            $method,
            $path,
            'probe, non-object body: sent ' . $r['status'] . ', the document lists 400',
            ['probe' => true, 'status' => $r['status']]
        );
        return;
    }
    oac_record_answer($st, $doc, $op, $method, $path, $r, 'probe, non-object body', ['probe' => true]);
}

/**
 * Check the credentials before trusting a single 401 or 403 in the report.
 *
 * A 401 and a 403 are documented on every operation, so with bad tokens
 * every call would be judged OK.
 *
 * @param array    $doc  The document.
 * @param callable $send The send callable.
 *
 * @return string|null The reason the credentials are unusable, or null.
 */
function oac_preflight(array $doc, callable $send)
{
    if (!isset($doc['paths']['/whoami']['get'])) {
        return 'the document has no /whoami to prove the credentials with';
    }
    $r = $send('GET', '/whoami', null);
    if (0 === $r['status']) {
        return 'no response from the server: ' . (string)$r['error'];
    }
    if (in_array($r['status'], [401, 403], true)) {
        return 'the server rejected the tokens (HTTP ' . $r['status'] . ')';
    }
    return null;
}

/**
 * One report line.
 *
 * @param array $rec A record.
 *
 * @return string
 */
function oac_format_line(array $rec)
{
    return rtrim(
        str_pad($rec['result'], 8) . '  ' . $rec['method'] . ' ' . $rec['path'] . '  ' . $rec['detail']
    );
}

/**
 * The count line.
 *
 * @param array $records The records.
 *
 * @return string
 */
function oac_summary(array $records)
{
    $n = ['OK' => 0, 'MISMATCH' => 0, 'SKIPPED' => 0];
    foreach ($records as $r) {
        $n[$r['result']]++;
    }
    return sprintf(
        'summary: %d OK, %d MISMATCH, %d SKIPPED (%d total)',
        $n['OK'],
        $n['MISMATCH'],
        $n['SKIPPED'],
        count($records)
    );
}

/**
 * The whole report as text: one line per record, the summary, and any
 * leftover.
 *
 * @param array $result oac_run()'s return value.
 *
 * @return string
 */
function oac_report(array $result)
{
    $lines = [];
    foreach ($result['records'] as $rec) {
        $lines[] = oac_format_line($rec);
    }
    $lines[] = oac_summary($result['records']);
    foreach ($result['left'] as $l) {
        $lines[] = 'LEFTOVER  ' . $l['class'] . ' ' . (null === $l['id'] ? '(unknown id)' : $l['id'])
            . '  ' . $l['detail'];
    }
    return implode("\n", $lines) . "\n";
}

/**
 * The exit status: 0 only with no MISMATCH and nothing left behind.
 *
 * @param array $result oac_run()'s return value.
 *
 * @return int
 */
function oac_exit_code(array $result)
{
    foreach ($result['records'] as $rec) {
        if ('MISMATCH' === $rec['result']) {
            return 1;
        }
    }
    return $result['left'] ? 1 : 0;
}
