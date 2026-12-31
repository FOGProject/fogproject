<?php
/**
 * The OpenAPI document and the router agree, request side, on both prefixes.
 *
 * Source-level tests (openapi-route-coverage.test.php) compare route NAMES.
 * This one calls the real OpenAPI::document() on the fake database, builds
 * the real FastRoute dispatcher through Route::newDispatcher() and
 * Route::defineRoutes(), and compares what a client would actually send:
 *
 *  - Document -> router. Every documented (method, path), with each path
 *    parameter filled by a sample of its declared type, dispatches to a
 *    FOUND route. Not NOT_FOUND, not METHOD_NOT_ALLOWED. Dispatch only: no
 *    handler runs.
 *  - Router -> document. Every registered (method, route) is documented, bar
 *    the explicit ALLOWED list below. A registered route is expanded into
 *    its concrete paths (each class of the class alternation, each optional
 *    segment). The document collapses aliases ("/list" and "/all", "/create"
 *    and "/new", "/update" and "/edit", "/delete" and "/remove") and the
 *    optional trailing segments to one spelling, so a registered route
 *    counts as documented when ANY of its literal-alternation spellings
 *    and ANY of its optional-segment variants matches a documented path, for
 *    that method and that class. The other direction proves every documented
 *    spelling is served.
 *  - Every {placeholder} in a documented path is declared as an in:path
 *    parameter on the operation or the path item, and every declared in:path
 *    parameter appears in the template.
 *  - Every declared in:query parameter is one the router does not refuse by
 *    itself. sort, fields and filter go through the router's own key checks
 *    (RouteQuery::_checkedKeyList(), RouteQuery::_assertFilterKeys(), the 400
 *    request.unknown_filter) with a key the class declares. Any other name
 *    has to be read by Route.php (queryParam() or INPUT_GET).
 *  - Every operationId is unique, and every operation has a 2xx or 3xx
 *    response.
 *
 * Plugin classes are not present here. The fake database loads no plugin,
 * so Route::$validClasses is the core list and Route::pluginRoutes() is
 * empty. Plugin routes are registered last at runtime and are not in the
 * document; this test makes no claim about them.
 *
 * Phase 7 of the API contract work adds its request-side assertions (request
 * examples, class tags, Bearer first) here.
 *
 * Usage: php tests/openapi-contract-routes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('openapi-contract-routes');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-contract-routes-test');
}

/**
 * Routes registered and deliberately left out of the document, and why.
 *
 * Key: "VERB route-name". The reason is the point of this list: it turns
 * "undocumented" into something somebody signed. A stale entry fails.
 */
const CONTRACT_ALLOWED = [
    'GET openapiSwaggerAlias' => [false, 0,
        'The /swagger.json alias of /system/openapi. Same handler, same '
        . 'document; the canonical path says so in its own description.'],
    'HEAD status' => [false, 0,
        'HEAD on /system/status and /system/info. The document describes the '
        . 'GET; HEAD is the same handler without a body and is not described '
        . 'per path, as it is for no other route.'],
    // Registered for every class, documented for a subset only, on purpose:
    // the document lists these per class where the handler serves it (see
    // OpenAPI::_isSearchable() and the Import/Export page coverage) and the
    // handler answers 404 for the rest. Partial: the second element is the
    // EXACT number of classes the document describes, per prefix. A class
    // that drops out of the document, or joins it, changes the count and
    // fails here, so the change is a reviewed edit of this number.
    'GET search' => [true, 41,
        'GET /{class}/search/{item}: documented for searchable classes only.'],
    'GET classexport' => [true, 11,
        'GET /{class}/export: documented for the classes the Export page covers.'],
    'POST classimport' => [true, 11,
        'POST /{class}/import: documented for the classes the Import page covers.'],
    'POST join' => [true, 1,
        'POST /{class}/join is documented for group only: Route::joining() '
        . 'answers 400 for any other class on POST.'],
];

/**
 * Routes registered for the unversioned prefix that /api/v1 refuses on
 * purpose: the Route constructor answers 404 for every /api/v1/agent/* path.
 * The v1 document leaves them out; the unversioned document lists them.
 */
const CONTRACT_V1_REFUSED = [
    'GET agentenrollments' => true,
    'GET agenttokens' => true,
    'POST agenttokenmint' => true,
    'DELETE agenttokenrevoke' => true,
    'POST agentenrollmentdecide' => true,
];

/**
 * The reverse: routes registered that the UNVERSIONED prefix refuses on
 * purpose. The Route constructor answers 404 for /fog/oauth/token, because
 * the token endpoint exists on /api/v1 only (ADR 0054 D1). The unversioned
 * document leaves it out; the v1 document lists it.
 */
const CONTRACT_UNVERSIONED_REFUSED = [
    'POST oauthtoken' => true,
];

/**
 * Routes that exist on /api/v1 only (ADR 0055 D3, ADR 0067 D1): the handler answers 404
 * on the unversioned prefix, so the unversioned document does not list them.
 * The v1 document does.
 */
const CONTRACT_V1_ONLY = [
    'GET imagetransferlist' => true,
    'POST imagetransfergrant' => true,
    'GET snapintransferlist' => true,
    'POST snapintransfergrant' => true,
    'GET printercataloglist' => true,
    'GET peerversioninformation' => true,
    'GET peerfirmwarecache' => true,
    'GET peersharedsettings' => true,
    'POST agentpeerapproval' => true,
    'GET metrics' => true,
];

/**
 * Documented query parameters the router refuses, and why. Key:
 * "<name> <path>". Empty: the router refuses none. An entry is a signed
 * exception, not a way to silence a failure.
 */
const CONTRACT_QUERY_ALLOWED = [];

/**
 * Asks the router's own key checks whether it accepts a sort, fields or
 * filter parameter on a class, with the first key the class declares. The
 * checks are RouteQuery::_checkedKeyList() (sort, fields) and
 * RouteQuery::_assertFilterKeys() (filter, 400 request.unknown_filter). Not a
 * parallel list: the same private methods the route calls, through
 * reflection, with sendResponse() turned into an exception.
 *
 * @return string '' when accepted, else the refusal
 */
function contractQueryRefusal($param, $class)
{
    $call = static function ($method, array $args) {
        $m = new \ReflectionMethod(fogRouteClassOf($method), $method);
        $m->setAccessible(true);
        return $m->invokeArgs(null, $args);
    };
    $keys = $call('_queryableKeys', [$class]);
    if ('sort' === $param) {
        $keys = array_values(array_diff($keys, $call('_hiddenValueFields', [$class])));
    }
    if ([] === $keys) {
        return "the class $class declares no key that $param could name";
    }
    FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
    try {
        if ('filter' === $param) {
            $call('_assertFilterKeys', [[$keys[0] => 'x'], $class]);
        } else {
            $call('_checkedKeyList', [$keys[0], $class, 'sort' === $param]);
        }
        return '';
    } catch (\Throwable $e) {
        return substr($e->getMessage(), 0, 120);
    } finally {
        FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
    }
}

/**
 * Documented example values the router refuses on some class, and why. Key:
 * "<parameter>:<example name>" ("example" for a single `example`). The shared
 * examples are on a component parameter that EVERY class op references, so
 * an example is an instruction for every class, not for the one that
 * happens to have the field.
 */
const CONTRACT_EXAMPLE_ALLOWED = [];

/**
 * Asks the router's own checks whether it accepts a documented example value
 * of sort, fields or filter on a class.
 *
 * @return string '' when accepted, else the refusal
 */
function contractExampleRefusal($param, $value, $class)
{
    FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
    try {
        if ('filter' === $param) {
            \FOG\Router\Route::handleWhereItems((string)$value, $class, true);
        } else {
            $m = new \ReflectionMethod(\FOG\Router\RouteQuery::class, '_checkedKeyList');
            $m->setAccessible(true);
            $m->invokeArgs(null, [(string)$value, $class, 'sort' === $param]);
        }
        return '';
    } catch (\Throwable $e) {
        return substr($e->getMessage(), 0, 120);
    } finally {
        FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
    }
}

/**
 * A FastRoute collector that remembers what was registered, and forwards
 * every registration to the collector the real dispatcher is built from.
 */
class ContractRecordingCollector extends \FastRoute\RouteCollector
{
    /** @var array [[methods, pattern, name], ...] */
    public $recorded = [];

    /** @var \FastRoute\RouteCollector */
    private $_target;

    public function __construct(\FastRoute\RouteCollector $target)
    {
        $this->_target = $target;
    }

    public function addRoute($httpMethod, $route, $handler)
    {
        $this->recorded[] = [(array)$httpMethod, $route, (string)$handler['name']];
        $this->_target->addRoute($httpMethod, $route, $handler);
    }
}

$defineRoutes = new \ReflectionMethod(\FOG\Router\Route::class, 'defineRoutes');
$defineRoutes->setAccessible(true);
$recording = null;
$dispatcher = \FOG\Router\Route::newDispatcher(
    static function (\FastRoute\RouteCollector $r) use ($defineRoutes, &$recording) {
        $recording = new ContractRecordingCollector($r);
        $defineRoutes->invoke(null, $recording);
    }
);
$registered = $recording->recorded;
$parser = new \FOG\Router\LongestFirstRouteParser();

$routeSource = fogRouteSource();
$verbs = ['get', 'put', 'post', 'delete', 'patch', 'head', 'options'];
$t = new FogChecks();
$counts = [];

/**
 * A sample value for a path parameter, from its declared schema.
 */
function contractSample(array $schema)
{
    if (isset($schema['enum'][0])) {
        return (string)$schema['enum'][0];
    }
    return 'integer' === ($schema['type'] ?? '') ? '1' : 'x';
}

/**
 * Resolves a parameter that may be a $ref into components.parameters.
 */
function contractParam(array $p, array $doc)
{
    if (isset($p['$ref'])) {
        $name = substr((string)$p['$ref'], strlen('#/components/parameters/'));
        return $doc['components']['parameters'][$name] ?? ['name' => '?unresolved ' . $name];
    }
    return $p;
}

/**
 * Concrete spellings of one registered route variant: a list of groups. Each
 * group is [class-or-'', [alternate path, ...]]; the alternates are the
 * literal-alternation spellings of one concrete route.
 */
function contractExpand(array $variant, array $classes)
{
    // Start with one partial: [class, [alternate path strings so far]].
    $partials = [['', ['']]];
    foreach ($variant as $part) {
        $next = [];
        foreach ($partials as [$class, $paths]) {
            if (is_string($part)) {
                $next[] = [$class, array_map(static function ($p) use ($part) {
                    return $p . $part;
                }, $paths)];
                continue;
            }
            [$name, $regex] = $part;
            $isAlternation = 1 === preg_match('/^[\w-]+(\|[\w-]+)+$/', $regex);
            if ('class' === $name) {
                foreach (explode('|', $regex) as $c) {
                    $next[] = [$c, array_map(static function ($p) use ($c) {
                        return $p . $c;
                    }, $paths)];
                }
            } elseif (0 === strpos($name, \FOG\Router\Route::IGNORED_PARAM_PREFIX)) {
                // A plain literal alternation: one route, several spellings.
                $alts = [];
                foreach ($paths as $p) {
                    foreach (explode('|', $regex) as $a) {
                        $alts[] = $p . $a;
                    }
                }
                $next[] = [$class, $alts];
            } else {
                $sample = '[0-9]++' === $regex ? '1' : 'x';
                if ($isAlternation) {
                    $sample = explode('|', $regex)[0];
                }
                $next[] = [$class, array_map(static function ($p) use ($sample) {
                    return $p . $sample;
                }, $paths)];
            }
        }
        $partials = $next;
    }
    return $partials;
}

/**
 * True when a concrete path matches a documented template. {p} matches one
 * segment; an integer parameter needs digits.
 */
function contractMatches($path, array $tpl)
{
    $segs = explode('/', $path);
    if (count($segs) !== count($tpl['segs'])) {
        return false;
    }
    foreach ($tpl['segs'] as $i => $s) {
        if (is_array($s)) {
            if ('' === $segs[$i]) {
                return false;
            }
            if ('integer' === $s['type'] && 1 !== preg_match('/^\d+$/', $segs[$i])) {
                return false;
            }
        } elseif ($s !== $segs[$i]) {
            return false;
        }
    }
    return true;
}

// Every registered (method, route name), expanded once: a list of
// [method, name, class, variantAlts]. variantAlts is one list of spelling
// alternatives per optional-segment variant.
$classes = (array)\FOG\Router\Route::$validClasses;
$expansions = [];
$expansionsByMethod = [];
foreach ($registered as [$methods, $pattern, $name]) {
    foreach ($methods as $method) {
        $groups = [];
        foreach ($parser->parse($pattern) as $variant) {
            foreach (contractExpand($variant, $classes) as $group) {
                $groups[$group[0]][] = $group[1];
            }
        }
        foreach ($groups as $class => $variantAlts) {
            $row = [
                'method' => $method,
                'name' => $name,
                'pattern' => $pattern,
                'class' => $class,
                'alts' => $variantAlts,
            ];
            $expansions[] = $row;
            $expansionsByMethod[$method][] = $row;
        }
    }
}

/**
 * True when any spelling of a registered group matches the template.
 */
function contractGroupMatches(array $row, array $tpl)
{
    foreach ($row['alts'] as $alts) {
        foreach ($alts as $p) {
            if (contractMatches($p, $tpl)) {
                return true;
            }
        }
    }
    return false;
}

foreach ([false, true] as $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $doc = \FOG\Router\OpenAPI::document($v1);
    $c = ['paths' => 0, 'ops' => 0, 'dispatched' => 0, 'params' => 0, 'ids' => 0, 'named' => 0, 'query' => 0, 'examples' => 0];
    $ids = [];
    $templates = []; // method => [tpl, ...]

    foreach ($doc['paths'] as $path => $item) {
        $c['paths']++;
        $itemParams = [];
        foreach ((array)($item['parameters'] ?? []) as $p) {
            $itemParams[] = contractParam($p, $doc);
        }
        preg_match_all('/\{([^}]+)\}/', $path, $m);
        $placeholders = $m[1];
        foreach ($verbs as $verb) {
            if (!isset($item[$verb])) {
                continue;
            }
            $op = $item[$verb];
            $c['ops']++;
            $where = "$label " . strtoupper($verb) . " $path";

            // Path parameters: declared, and nothing declared that the
            // template does not use. Operation-level wins over path-level.
            $declared = [];
            foreach ($itemParams as $p) {
                if ('path' === ($p['in'] ?? '')) {
                    $declared[$p['name']] = $p;
                }
            }
            foreach ((array)($op['parameters'] ?? []) as $p) {
                $p = contractParam($p, $doc);
                if ('path' === ($p['in'] ?? '')) {
                    $declared[$p['name']] = $p;
                }
            }
            $c['params'] += count($declared);
            $t->check(
                "$where: every {placeholder} is declared in:path (missing: "
                . implode(',', array_diff($placeholders, array_keys($declared))) . ')',
                [] === array_diff($placeholders, array_keys($declared))
            );
            $t->check(
                "$where: every declared in:path parameter is in the template (extra: "
                . implode(',', array_diff(array_keys($declared), $placeholders)) . ')',
                [] === array_diff(array_keys($declared), $placeholders)
            );

            // Query parameters: the router must not refuse a declared
            // parameter by itself.
            $queryDeclared = [];
            foreach ($itemParams as $p) {
                if ('query' === ($p['in'] ?? '')) {
                    $queryDeclared[$p['name']] = $p;
                }
            }
            foreach ((array)($op['parameters'] ?? []) as $p) {
                $p = contractParam($p, $doc);
                if ('query' === ($p['in'] ?? '')) {
                    $queryDeclared[$p['name']] = $p;
                }
            }
            $seg = explode('/', $path)[1] ?? '';
            $queryClass = in_array($seg, array_map('strtolower', $classes), true) ? $seg : '';
            foreach ($queryDeclared as $qname => $qp) {
                $c['query']++;
                $why = '';
                if (in_array($qname, ['sort', 'fields', 'filter'], true) && '' !== $queryClass) {
                    // The router's own key checks, with a key the class
                    // declares. A class whose own check refuses it means the
                    // document offers a parameter the router cannot honor.
                    $why = contractQueryRefusal($qname, $queryClass);
                } elseif (!in_array($qname, ['sort', 'fields', 'filter'], true)) {
                    // Not a field-name carrier. The router has to READ it,
                    // or a client sends a parameter nobody looks at.
                    $read = 1 === preg_match(
                        "/(?:queryParam\(|INPUT_GET,\s*)'" . preg_quote($qname, '/') . "'/",
                        $routeSource
                    );
                    $why = $read ? '' : "Route.php reads no query parameter '$qname'";
                } elseif ('' === $queryClass) {
                    $why = "the '$qname' parameter is declared on a path with no class: $path";
                }
                if (array_key_exists("$qname $path", CONTRACT_QUERY_ALLOWED)) {
                    continue;
                }
                $t->check("$where: query parameter '$qname' is accepted by the router ($why)", '' === $why);
            }

            // The documented example of sort, fields and filter is shared by
            // every class that declares the parameter, so the router has to
            // accept it for each of them.
            foreach ($queryDeclared as $qname => $qp) {
                if ('' === $queryClass || !in_array($qname, ['sort', 'fields', 'filter'], true)) {
                    continue;
                }
                $examples = [];
                if (isset($qp['example'])) {
                    $examples['example'] = $qp['example'];
                }
                foreach ((array)($qp['examples'] ?? []) as $exName => $ex) {
                    $examples[$exName] = $ex['value'] ?? '';
                }
                foreach ($examples as $exName => $exValue) {
                    $c['examples']++;
                    if (array_key_exists("$qname:$exName", CONTRACT_EXAMPLE_ALLOWED)) {
                        continue;
                    }
                    $why = contractExampleRefusal($qname, $exValue, $queryClass);
                    $t->check(
                        "$where: the documented $qname example '$exName' ($exValue) is accepted ($why)",
                        '' === $why
                    );
                }
            }

            // operationId unique, a success response exists.
            $id = $op['operationId'] ?? '';
            $t->check("$where: has an operationId", '' !== $id);
            $t->check("$where: operationId '$id' is unique", !isset($ids[$id]));
            $ids[$id] = true;
            $ok = false;
            foreach (array_keys((array)($op['responses'] ?? [])) as $code) {
                if (1 === preg_match('/^[23](\d\d|XX)$/', (string)$code)) {
                    $ok = true;
                }
            }
            $t->check("$where: has a 2xx or 3xx response", $ok);

            // Document -> router: fill the template, dispatch only.
            $segs = [];
            foreach (explode('/', $path) as $seg) {
                if (1 === preg_match('/^\{([^}]+)\}$/', $seg, $pm)) {
                    $schema = (array)($declared[$pm[1]]['schema'] ?? []);
                    $segs[] = ['name' => $pm[1], 'type' => $schema['type'] ?? 'string'];
                } else {
                    $segs[] = $seg;
                }
            }
            $parts = [];
            foreach ($segs as $s) {
                $parts[] = is_array($s)
                    ? contractSample((array)($declared[$s['name']]['schema'] ?? []))
                    : $s;
            }
            $filled = implode('/', $parts);
            $result = $dispatcher->dispatch(strtoupper($verb), $filled);
            $found = \FastRoute\Dispatcher::FOUND === $result[0];
            $t->check(
                "$where dispatches to a route (as $filled, got "
                . (\FastRoute\Dispatcher::NOT_FOUND === $result[0] ? 'NOT_FOUND' : (
                    \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $result[0]
                        ? 'METHOD_NOT_ALLOWED' : 'FOUND'
                ))
                . ')',
                $found
            );
            $c['dispatched'] += $found ? 1 : 0;
            // FOUND is not enough: a wildcard route ([*:whereItems], [*:item])
            // catches paths it was never written for. The route the
            // dispatcher chose has to be one whose own expansion matches this
            // documented path and verb.
            if ($found) {
                $tpl = ['path' => $path, 'segs' => $segs];
                $served = (string)$result[1]['name'];
                $owners = [];
                foreach ($expansionsByMethod[strtoupper($verb)] ?? [] as $row) {
                    if (contractGroupMatches($row, $tpl)) {
                        $owners[$row['name']] = true;
                    }
                }
                $t->check(
                    "$where is served by route '$served', which has to be one of"
                    . " the routes registered for it (" . implode(', ', array_keys($owners)) . ')',
                    isset($owners[$served])
                );
                $c['named']++;
            }
            $templates[strtoupper($verb)][] = ['path' => $path, 'segs' => $segs];
        }
    }

    // Router -> document.
    $seen = [];
    $c['groups'] = 0;
    $c['allowed'] = 0;
    $undocByKey = [];
    $docByKey = [];
    $patternOf = [];
    foreach ($expansions as $row) {
        $key = $row['method'] . ' ' . $row['name'];
        $c['groups']++;
        $patternOf[$key] = $row['pattern'];
        $hit = false;
        foreach ($templates[$row['method']] ?? [] as $tpl) {
            if (contractGroupMatches($row, $tpl)) {
                $hit = true;
                break;
            }
        }
        if ($hit) {
            $docByKey[$key] = ($docByKey[$key] ?? 0) + 1;
        } else {
            $undocByKey[$key][] = ('' === $row['class'] ? '' : '[' . $row['class'] . '] ')
                . $row['alts'][0][0];
        }
    }
    // Batch C1 and row 29: on v1 the generic create of a task or a host
    // directory row answers 405 (it could never succeed), so the v1 document
    // has no POST there. The route stays registered, and every spelling of it
    // (/task, /task/create, /task/new) is the refusal. A signed exception for
    // those two classes, v1 only, and each must still be registered.
    if ($v1) {
        $refusedCreate = [];
        foreach (['task', 'hostdirectory'] as $refusedClass) {
            $rows = array_values(array_filter(
                $undocByKey['POST create'] ?? [],
                static function ($u) use ($refusedClass) {
                    return 0 === strpos($u, '[' . $refusedClass . '] ');
                }
            ));
            $t->check(
                "v1: the registered POST create of $refusedClass is the 405 refusal, so the v1 document does not list it",
                count($rows) > 0
            );
            $refusedCreate = array_merge($refusedCreate, $rows);
        }
        $undocByKey['POST create'] = array_values(array_diff($undocByKey['POST create'] ?? [], $refusedCreate));
        if ([] === $undocByKey['POST create']) {
            unset($undocByKey['POST create']);
        }
    }
    foreach (array_unique(array_merge(array_keys($undocByKey), array_keys($docByKey))) as $key) {
        $undocumented = $undocByKey[$key] ?? [];
        if (isset(CONTRACT_ALLOWED[$key])) {
            $seen[$key] = [count($undocumented), $docByKey[$key] ?? 0];
            $c['allowed']++;
            continue;
        }
        if ($v1 && isset(CONTRACT_V1_REFUSED[$key])) {
            $t->check(
                "v1: registered $key is refused by the v1 router, so the v1 document does not list it",
                count($undocumented) > 0 && !isset($docByKey[$key])
            );
            continue;
        }
        if (!$v1 && isset(CONTRACT_UNVERSIONED_REFUSED[$key])) {
            $t->check(
                "unversioned: registered $key is refused by the unversioned router, so that document does not list it",
                isset($undocByKey[$key]) && in_array('/oauth/token', $undocumented, true) && !isset($docByKey[$key])
            );
            continue;
        }
        if (isset(CONTRACT_V1_ONLY[$key])) {
            $t->check(
                "$label: registered $key is documented on v1 only",
                $v1 ? [] === $undocumented : count($undocumented) > 0 && !isset($docByKey[$key])
            );
            continue;
        }
        $t->check(
            "$label: registered $key (" . substr(
                preg_replace('/\{class:[^}]*\}/', '{class}', $patternOf[$key]),
                0,
                90
            ) . ') is documented'
            . ' (undocumented: ' . implode(', ', array_slice($undocumented, 0, 3))
            . (count($undocumented) > 3 ? ', ... ' . count($undocumented) . ' in all' : '') . ')',
            [] === $undocumented
        );
    }
    foreach (CONTRACT_ALLOWED as $key => [$partial, $pinned, $why]) {
        $t->check(
            "$label: ALLOWED entry '$key' is still registered and still undocumented"
            . ($partial ? ' for some classes' : ''),
            isset($seen[$key]) && $seen[$key][0] > 0
        );
        $t->check(
            "$label: ALLOWED entry '$key' is documented for exactly $pinned class(es)"
            . ' (now ' . ($seen[$key][1] ?? 'none') . ')',
            isset($seen[$key]) && $pinned === $seen[$key][1]
        );
    }
    $c['ids'] = count($ids);
    $counts[$label] = $c;
}

$line = [];
foreach ($counts as $label => $c) {
    $line[] = sprintf(
        '%s: %d paths, %d operations (%d dispatched, %d distinct operationIds, '
        . '%d path parameters, %d query parameters, %d examples), %d dispatched routes name-checked, %d registered route groups (%d allowed)',
        $label,
        $c['paths'],
        $c['ops'],
        $c['dispatched'],
        $c['ids'],
        $c['params'],
        $c['query'],
        $c['examples'],
        $c['named'],
        $c['groups'],
        $c['allowed']
    );
}
$t->finish('; ' . implode('; ', $line));
