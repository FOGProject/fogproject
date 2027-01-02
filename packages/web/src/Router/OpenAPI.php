<?php
/**
 * OpenAPI description of the FOG REST API, generated from FOG's own metadata.
 *
 * PHP version 7.4+
 *
 * @category OpenAPI
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGManagerController;
use FOG\Items\BootPin;
use FOG\Items\TaskType;
use FOG\Net\LeaseImport;
use FOG\Util\CaptureFacts;
use FOG\Util\FirmwareApproval;
use FOG\Util\HardwareModelMatcher;
use FOG\Util\ImageGenerations;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageStores;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePools;
use FOG\Util\StoredSecret;
use FOG\Util\TokenIssueForm;

/**
 * OpenAPI description of the FOG REST API, generated from FOG's own metadata.
 *
 * Nothing machine-readable has ever described this API. The references are
 * hand-written prose that goes stale the moment a class or route is added,
 * so this builds the description from the same structures the router and the
 * model layer already read at runtime:
 *
 * - Route::$validClasses x Route::defineRoutes() gives every path and method.
 * - ReflectionClass::getDefaultProperties() gives $databaseFields (property
 *   name to column name), $databaseFieldsRequired and $databaseTable. This is
 *   the identical call Route::create() and Route::edit() already make through
 *   FOGBase::getClass($class, '', true) to decide what they will accept.
 * - commons/schema-expected.php gives each column its SQL type, nullability,
 *   length, enum values and default.
 * - Authorization::API_ROUTE_ACTIONS and API_CLASS_ENTITIES give the
 *   permission each operation requires.
 *
 * Built per request rather than shipped as a file, and that is the point.
 * $validClasses is mutated at runtime by the API_VALID_CLASSES hook and the
 * sensitive-field lists by API_SENSITIVE_FIELDS, so a file generated at build
 * time would silently omit every class a plugin contributes. Generating from
 * live state means the description is true for the server serving it, plugins
 * included, and a client can diff what it supports against what it is talking
 * to.
 *
 * Deliberately NOT covered here, because no metadata backs them:
 *
 * - Route::getter()'s per-class response augmentations (image gains os,
 *   imagetypename, osname, storagegroupname; host, inventory, group, snapin,
 *   storagenode, storagegroup and task likewise). Those are a hand-written
 *   switch; the ~40 other classes fall through to a plain get().
 * - Per-class create/edit extras such as host's macs, primac, snapins,
 *   printers, modules and groups, which are hand-coded isset() branches.
 *
 * Both are described in prose on the affected operations rather than being
 * guessed at, so the document does not claim more precision than it has.
 *
 * Linters warn that /{class}/search/{item} and /{class}/{id}/task are
 * ambiguous templates, and as templates they are. They cannot actually
 * collide: the router constrains the id segment to digits only, so 'search' never
 * matches it and an integer never matches the 'search' literal. The warning
 * is a property of OpenAPI's path syntax having no type constraint, not of
 * the routing, and the alternative -- inventing distinct paths the server
 * does not serve -- would be worse than the warning.
 *
 * 1.6 only. The 1.5 branch has no commons/schema-expected.php, so there is no
 * type source there to generate against.
 *
 * @category OpenAPI
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class OpenAPI extends FOGBase
{
    /**
     * The OpenAPI specification version the UNVERSIONED document conforms to.
     * The v1 document is 3.1.0 (OAS_VERSION_V1), produced by _to31() from the
     * same 3.0 spelling this generator writes. The unversioned document is
     * frozen (ADR 0050), so it stays 3.0.3.
     *
     * 3.0.3 rather than 3.1.0, and the reason is that declaring 3.1 costs a
     * second of blocking main thread every time an operation is expanded in
     * the reference UI. Swagger UI resolves a 3.1 document through its
     * JSON-Schema-2020-12 resolver, which re-resolves the WHOLE document each
     * time a subtree is requested; the 3.0 path resolves the subtree alone.
     * The difference is not subtle and it scales with the document, which
     * this one does -- measured on the 1.6 lab, opening GET /availablekernels
     * (a two-line operation with no parameters):
     *
     *   openapi: 3.1.0   1798ms, of which 1760ms is one blocking task
     *   openapi: 3.0.3    156ms, of which  119ms is one blocking task
     *
     * Nothing is given up by saying 3.0.3. An audit of the generated document
     * found exactly one 3.1-only construct in it -- the type-array spelling,
     * in 70 places -- and no const, $schema, webhooks, prefixItems,
     * unevaluatedProperties, schema-level examples or numeric
     * exclusiveMinimum. Those 70 are re-spelled below as 3.0's `nullable`
     * (for the null unions) and `oneOf` (for the genuine unions), which say
     * the same thing to a client and are understood by considerably more
     * tooling than 3.1 is.
     *
     * The one real cost: `nullable` is deprecated in 3.1, so if this document
     * ever needs actual JSON Schema features, this decision has to be
     * revisited rather than extended. The v1 document is that revisit:
     * _to31() is the only place 3.1 spelling is produced, and the Swagger UI
     * resolver cost above also motivates the v1 display document, which
     * uses the generator's native 3.0 spelling.
     */
    const OAS_VERSION = '3.0.3';
    /**
     * The OpenAPI specification version of the v1 document. See _to31().
     */
    const OAS_VERSION_V1 = '3.1.0';
    /**
     * The id a request example gives to every record it refers to. No row
     * has it (the largest signed 32-bit integer), so a Send changes nothing.
     */
    const NO_RECORD = 2147483647;
    /**
     * The Complete state of taskStates (step 4 of commons/schema.php). The
     * hook-driven TaskState::getCompleteState() needs a booted server; an
     * example that holds this state never runs.
     */
    const COMPLETE_STATE = 4;
    /**
     * The version of the REST contract this document describes (ADR 0050).
     * Not the FOG release: the minor part moves on an additive change, and
     * the major part only with a new path prefix. The release is in
     * info.x-fog-version.
     */
    const API_VERSION = '1.0.0';
    /**
     * The contract version of the v1 document. The minor moved for the
     * additions of 1.7.2: `webhooks` and request examples. It moved again
     * for the additions of #3216 (1.9): the deprecation marks, request ids
     * from the caller, wider Idempotency-Key coverage and the entity events.
     * 1.2.0 also holds the hardware model rules of #3584: the sources sysserial
     * and caseasset, and a null manufacturerID (ADR 0050, amended 2026-12-24).
     * And those of #3829: `order`, and the first match wins (amended 2026-12-25).
     * And `apiVersions` on system/info (#4020).
     * And `captureFacts` on the read of one image (#4032).
     * And `storagePoolID` on the read and the create of one image (#4098).
     * And `automaticStoragePool` on the create of an image (#3128).
     * The unversioned document is frozen and keeps API_VERSION.
     */
    const API_VERSION_V1 = '1.2.0';
    /**
     * What an unversioned (frozen) timestamp looks like on the wire: the
     * MySQL text, not RFC 3339. A zero date is a valid value of it, and so is
     * the empty string, which a list sends for a NULL column. The
     * unversioned schema says this with a pattern instead of
     * `format: date-time`, which the real value fails.
     */
    const UNVERSIONED_TIMESTAMP_PATTERN = '^([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})?$';
    /**
     * Reflected metadata per class, memoised. Tags, paths and schemas each
     * walk the class list, so without this every class is reflected three
     * times on a request that already reflects 50 of them.
     *
     * @var array
     */
    private static $_classVars = [];
    /**
     * Whether the document being built is the v1 document (ADR 0050
     * section 9). Set by document() for the length of one build, so the
     * schema builders read one flag and there is one generator.
     *
     * @var bool
     */
    private static $_v1 = false;

    /**
     * The internal key _op() sets on an operation whose route reads
     * Idempotency-Key in the dispatcher (#3216). Never in a document.
     *
     * @var string
     */
    const IDEMPOTENT_MARK = '_fogIdempotent';
    /**
     * Builds the whole document.
     *
     * The document served under /api/v1 describes the v1 data layer: its
     * server is the v1 base only, and its schemas are typed per V1Shape. The
     * unversioned document keeps its paths and schemas and names the bare
     * base only, because its schemas no longer describe v1.
     *
     * @param bool|null $v1 True for the v1 document. Null reads the request:
     *                      Problem::$strict is on for a /api/v1 request.
     * @param bool $forDisplay Use the 3.0.3 representation of v1 for Swagger UI.
     *
     * @return array
     */
    public static function document($v1 = null, bool $forDisplay = false)
    {
        $before = self::$_v1;
        self::$_v1 = null === $v1 ? (bool)Problem::$strict : (bool)$v1;
        try {
            $doc = [
                'openapi' => self::OAS_VERSION,
                'info' => self::_info($forDisplay),
                'servers' => self::_servers(),
                'security' => self::_globalSecurity(),
                'x-fog-paging' => self::pagingLimits(),
                'tags' => self::_tags(),
                'paths' => self::_problemResponses(self::_paths()),
                'components' => [
                    'securitySchemes' => self::_securitySchemes(),
                    'parameters' => self::_commonParameters(),
                    'headers' => self::_commonHeaders(),
                    'schemas' => self::_schemas($forDisplay)
                ]
            ];
            if (self::$_v1) {
                if ($forDisplay) {
                    // OpenAPI 3.0 requires a nonempty required list. Omit
                    // it where all fields of a webhook update are optional.
                    foreach (['put', 'patch'] as $method) {
                        unset($doc['paths']['/webhook/{id}'][$method]['requestBody']['content']['application/json']
                            ['schema']['required']);
                    }
                } else {
                    $doc['openapi'] = self::OAS_VERSION_V1;
                    $doc['webhooks'] = self::_webhooks();
                    $doc = self::_to31($doc);
                }
                // Sample the final schema in the document's own dialect.
                $doc = self::_addRequestExamples($doc);
                $doc['tags'] = self::_declareUsedTags($doc);
            }
            return $doc;
        } finally {
            self::$_v1 = $before;
        }
    }

    /**
     * The schema of one stored field with the versioned types, in the 3.0
     * spelling, for the v2 document. See V2OpenAPI.
     *
     * @param string $class      The lowercased class.
     * @param string $property   The model's name of the field.
     * @param string $definition The column definition.
     *
     * @return array
     */
    public static function versionedFieldSchema($class, $property, $definition)
    {
        $before = self::$_v1;
        self::$_v1 = true;
        try {
            return self::_applyModelConstraint(
                $class,
                $property,
                '' === $definition ? ['type' => 'string'] : self::_columnSchema($definition)
            );
        } finally {
            self::$_v1 = $before;
        }
    }
    /**
     * _to31() for the v2 document.
     *
     * @param array $doc The finished document, in the 3.0 spelling.
     *
     * @return array
     */
    public static function to31(array $doc)
    {
        return self::_to31($doc);
    }
    /**
     * The webhooks of the v1 document for the v2 one, which gives the bodies
     * the names of FOG\Webhook\EventBody (ADR 0051).
     *
     * @return array Wire name => [the Path Item, the schema of the body].
     */
    public static function webhookParts()
    {
        $schemas = self::_webhookEventSchemas();
        $parts = [];
        foreach (self::_webhooks() as $wire => $item) {
            $ref = $item['post']['requestBody']['content']['application/json']['schema']['$ref'];
            $parts[$wire] = [$item, $schemas[substr($ref, strlen('#/components/schemas/'))]];
        }

        return $parts;
    }

    /**
     * Respells a finished 3.0 document as 3.1, for the v1 document only.
     *
     * The generator writes 3.0 (`nullable: true`, `oneOf` of bare types)
     * everywhere. This is the one place the 3.1 spelling is produced, so the
     * unversioned document cannot drift and no schema needs two spellings.
     *
     * It is a structural walk, not a text scan. Roots are
     * components.schemas.*, components.parameters.*.schema,
     * components.headers.*.schema, and in every path and every webhook (and
     * path item) the
     * parameters[].schema, requestBody.content.*.schema,
     * responses.*.content.*.schema and responses.*.headers.*.schema. A $ref
     * is only a node: nothing is resolved. Inside a schema the walk descends
     * through properties.* (the values), items, additionalProperties,
     * allOf, anyOf, oneOf and not, and never into enum, example, examples,
     * default or x-*, where a key named `nullable` is data.
     *
     * Per node, after its children, in order:
     *  - a oneOf of bare {type: scalar} arms with disjoint types becomes one
     *    `type` array, siblings kept; one whose types overlap (integer and
     *    number) becomes an anyOf, which says "any of" as the 3.0 text meant;
     *  - `nullable: true` beside a composition or $ref moves that content
     *    (and a type, enum or const) into anyOf [inner, {type: null}] and
     *    keeps the other siblings on
     *    the outer node;
     *  - `nullable: true` with a type makes `type` an array holding 'null',
     *    and adds null to an `enum` that lacks it;
     *  - `nullable` with neither a type nor a composition throws.
     * `nullable` is always removed. Running it twice changes nothing.
     *
     * @param array $doc The finished document.
     *
     * @return array
     */
    private static function _to31(array $doc)
    {
        foreach (($doc['components']['schemas'] ?? []) as $name => $schema) {
            if (is_array($schema)) {
                self::_to31Schema($doc['components']['schemas'][$name], "/components/schemas/$name");
            }
        }
        foreach (($doc['components']['parameters'] ?? []) as $name => $p) {
            self::_to31Holder($doc['components']['parameters'][$name], "/components/parameters/$name");
        }
        foreach (($doc['components']['headers'] ?? []) as $name => $h) {
            self::_to31Holder($doc['components']['headers'][$name], "/components/headers/$name");
        }
        foreach (['paths', 'webhooks'] as $group) {
            foreach (($doc[$group] ?? []) as $path => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $base = "/$group/" . str_replace(['~', '/'], ['~0', '~1'], $path);
                self::_to31Operation($doc[$group][$path], $base);
                foreach ($item as $method => $op) {
                    if (is_array($op) && 'parameters' !== $method) {
                        self::_to31Operation($doc[$group][$path][$method], "$base/$method");
                    }
                }
            }
        }
        return $doc;
    }

    /**
     * Converts the Schema Objects held directly by one operation or path
     * item. See _to31().
     *
     * @param array  $op  The operation (or path item), by reference.
     * @param string $ptr Its JSON pointer.
     *
     * @return void
     */
    private static function _to31Operation(array &$op, $ptr)
    {
        foreach (($op['parameters'] ?? []) as $i => $_) {
            self::_to31Holder($op['parameters'][$i], "$ptr/parameters/$i");
        }
        foreach (($op['requestBody']['content'] ?? []) as $mt => $_) {
            self::_to31Holder(
                $op['requestBody']['content'][$mt],
                "$ptr/requestBody/content/" . str_replace('/', '~1', $mt)
            );
        }
        foreach (($op['responses'] ?? []) as $code => $resp) {
            if (!is_array($resp)) {
                continue;
            }
            foreach (($resp['content'] ?? []) as $mt => $_) {
                self::_to31Holder(
                    $op['responses'][$code]['content'][$mt],
                    "$ptr/responses/$code/content/" . str_replace('/', '~1', $mt)
                );
            }
            foreach (($resp['headers'] ?? []) as $hn => $_) {
                self::_to31Holder($op['responses'][$code]['headers'][$hn], "$ptr/responses/$code/headers/$hn");
            }
        }
    }

    /**
     * Converts the `schema` of a Parameter, Header or Media Type Object, if it
     * has one. A $ref object has none and is passed over. See _to31().
     *
     * @param mixed  $holder The Parameter, Header or Media Type, by reference.
     * @param string $ptr    Its JSON pointer.
     *
     * @return void
     */
    private static function _to31Holder(&$holder, $ptr)
    {
        if (is_array($holder) && isset($holder['schema']) && is_array($holder['schema'])) {
            self::_to31Schema($holder['schema'], "$ptr/schema");
        }
    }

    /**
     * Converts one Schema Object and its sub-schemas in place. See _to31().
     *
     * @param array  $s   The schema, by reference.
     * @param string $ptr Its JSON pointer, for the exception message.
     *
     * @return void
     *
     * @throws \LogicException On nullable with no type and no composition.
     */
    private static function _to31Schema(array &$s, $ptr)
    {
        // Children first, so every arm is already in its final spelling.
        if (isset($s['properties']) && is_array($s['properties'])) {
            foreach ($s['properties'] as $name => $_) {
                if (is_array($s['properties'][$name])) {
                    self::_to31Schema($s['properties'][$name], "$ptr/properties/$name");
                }
            }
        }
        foreach (['items', 'additionalProperties', 'not'] as $key) {
            if (isset($s[$key]) && is_array($s[$key])) {
                self::_to31Schema($s[$key], "$ptr/$key");
            }
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $key) {
            if (isset($s[$key]) && is_array($s[$key])) {
                foreach ($s[$key] as $i => $_) {
                    if (is_array($s[$key][$i])) {
                        self::_to31Schema($s[$key][$i], "$ptr/$key/$i");
                    }
                }
            }
        }
        // (a) A oneOf of bare, disjoint scalar types is one type array.
        if (isset($s['oneOf']) && is_array($s['oneOf']) && !isset($s['type'])) {
            $types = [];
            $bare = [] !== $s['oneOf'];
            foreach ($s['oneOf'] as $arm) {
                if (!is_array($arm) || ['type'] !== array_keys($arm)
                    || !is_string($arm['type'])
                    || !in_array($arm['type'], ['string', 'number', 'integer', 'boolean', 'null'], true)
                ) {
                    $bare = false;
                    break;
                }
                $types[] = $arm['type'];
            }
            $disjoint = count($types) === count(array_unique($types))
                && !(in_array('integer', $types, true) && in_array('number', $types, true));
            if ($bare && $disjoint) {
                unset($s['oneOf']);
                $s['type'] = $types;
            } elseif ($bare) {
                // integer and number both match 1, so a oneOf rejects it: the
                // 3.0 text meant "any of", which is anyOf.
                $s['anyOf'] = $s['oneOf'];
                unset($s['oneOf']);
            }
        }
        if (!array_key_exists('nullable', $s)) {
            return;
        }
        $nullable = true === $s['nullable'];
        unset($s['nullable']);
        if (!$nullable) {
            return;
        }
        $composition = ['$ref', 'allOf', 'anyOf', 'oneOf'];
        $hasComposition = [] !== array_intersect($composition, array_keys($s));
        if ($hasComposition) {
            // (c) null is not a member of the composition, so it joins as
            // an anyOf arm; a type, enum or const beside it would reject
            // null, so they move with it.
            $inner = [];
            foreach (array_merge($composition, ['type', 'enum', 'const']) as $key) {
                if (array_key_exists($key, $s)) {
                    $inner[$key] = $s[$key];
                    unset($s[$key]);
                }
            }
            $s['anyOf'] = [$inner, ['type' => 'null']];
            return;
        }
        if (!isset($s['type'])) {
            // (d)
            throw new \LogicException("nullable with no type and no composition at $ptr");
        }
        // (b)
        $type = (array)$s['type'];
        if (!in_array('null', $type, true)) {
            $type[] = 'null';
        }
        $s['type'] = $type;
        if (isset($s['enum']) && is_array($s['enum']) && !in_array(null, $s['enum'], true)) {
            $s['enum'][] = null;
        }
    }

    /**
     * The `webhooks` of the v1 document: the events FOG sends.
     *
     * Each is a Path Item with one POST, the request FOG makes to the
     * consumer. The wire names, the headers and the numbers come from the
     * sender: Outbox and Endpoints for the names, Transport for the 10 s
     * limit, RetrySchedule for the retries, WebhookSender for the header
     * block and Signer for the signature (ADR 0051 Decision 2).
     *
     * @return array
     */
    private static function _webhooks()
    {
        $retry = implode(', ', array_map(
            static function ($seconds) {
                if ($seconds >= 3600) {
                    return ($seconds / 3600) . ' h';
                }
                return $seconds >= 120 ? ($seconds / 60) . ' min' : $seconds . ' s';
            },
            \FOG\Webhook\RetrySchedule::DELAYS
        ));
        $timeout = \FOG\Webhook\Transport::TIMEOUT;
        $webhooks = [];
        foreach (self::_webhookEvents() as $wire => $meta) {
            list($name, $summary, $what) = $meta;
            $webhooks[$wire] = [
                'post' => [
                    'tags' => ['webhook-event'],
                    'operationId' => 'Webhook_On' . $name,
                    'summary' => $summary,
                    'description' => $what . ' ' . self::_webhookSignatureProse(),
                    // The consumer cannot send a Bearer token: the signature
                    // is the credential, and it is prose, not a scheme.
                    'security' => [],
                    'parameters' => self::_webhookHeaders($wire),
                    'requestBody' => [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    '$ref' => '#/components/schemas/WebhookEvent' . $name
                                ]
                            ]
                        ]
                    ],
                    'responses' => [
                        '2XX' => [
                            'description' => sprintf(
                                _('Accepted. Answer within %d seconds.'),
                                $timeout
                            )
                        ],
                        'default' => [
                            'description' => sprintf(
                                _('Treated as a failed attempt and retried: '
                                    . '%s (ADR 0051). Each delay varies by up '
                                    . 'to %d%% either way. Any status that is '
                                    . 'not 2xx, a redirect, a timeout and a '
                                    . 'refused connection all count. After the '
                                    . 'last retry the delivery is dead. After '
                                    . '%d dead deliveries in a row the '
                                    . 'endpoint is paused: FOG sends it nothing '
                                    . 'until a client resumes it with '
                                    . '`paused: false` on `PUT /webhook/{id}`.'),
                                $retry,
                                (int)round(\FOG\Webhook\RetrySchedule::JITTER * 100),
                                \FOG\Webhook\RetrySchedule::PAUSE_AT
                            )
                        ]
                    ]
                ]
            ];
        }
        return $webhooks;
    }

    /**
     * The header parameters of a webhook delivery, from the header block of
     * WebhookSender::_attempt().
     *
     * @param string $wire The wire name this delivery carries.
     *
     * @return array
     */
    private static function _webhookHeaders($wire)
    {
        return [
            [
                'name' => 'X-FOG-Event',
                'in' => 'header',
                'required' => true,
                'description' => _('The wire name of the event.'),
                'schema' => ['type' => 'string', 'enum' => [$wire]]
            ],
            [
                'name' => 'X-FOG-Delivery',
                'in' => 'header',
                'required' => true,
                'description' => _('The event id, the same as `id` in the body. '
                    . 'It is the same on every retry and for every endpoint '
                    . 'that gets the event, so dedupe on it.'),
                'schema' => ['type' => 'string', 'format' => 'uuid']
            ],
            [
                'name' => 'X-FOG-Timestamp',
                'in' => 'header',
                'required' => true,
                'description' => _('Unix seconds at the time of this attempt. '
                    . 'A retry carries a new value.'),
                'schema' => ['type' => 'integer']
            ],
            [
                'name' => 'X-FOG-Signature',
                'in' => 'header',
                'required' => true,
                'description' => _('`v1=` and the lowercase hex HMAC-SHA256 of '
                    . '`{X-FOG-Timestamp}.{X-FOG-Delivery}.{raw body}`. Two '
                    . 'values, comma separated, during a secret rotation.'),
                'schema' => [
                    'type' => 'string',
                    'pattern' => '^v1=[0-9a-f]{64}(,v1=[0-9a-f]{64})*$'
                ],
                // A synthetic value: 64 zeros is not a signature of anything.
                'example' => 'v1=' . str_repeat('0', 64)
            ]
        ];
    }

    /**
     * How a consumer verifies a delivery. Signer::sign() builds the value.
     *
     * @return string
     */
    private static function _webhookSignatureProse()
    {
        return _('Verify every delivery before you trust it. '
            . 'The body is JSON, with `Content-Type: application/json`. '
            . 'The signature header is `v1=` and the lowercase hex '
            . 'HMAC-SHA256 of the string '
            . '`{X-FOG-Timestamp}.{X-FOG-Delivery}.{raw body}`, keyed with the '
            . 'endpoint secret. Use the raw bytes you received, not a '
            . 're-encoded copy. In the 24 hours after a secret rotation the '
            . 'header holds two `v1=` values, comma separated, the current '
            . 'secret first. Accept the delivery if one of them matches. '
            . 'Compare in constant time. Reject a timestamp more than 300 '
            . 'seconds from your clock. FOG does not follow redirects. '
            . 'Delivery is at least once: dedupe on `X-FOG-Delivery`.');
    }

    /**
     * The thirteen events (three task events, nine host, image and snapin
     * events, and webhook.test), one table for the operations and the
     * schemas.
     *
     * `data` for a task event has the keys of Outbox::_data(); a hostless
     * task has no host, so `hostID` is null. A test reads the keys from
     * Outbox so the two cannot drift.
     *
     * @return array Wire name => [schema name suffix, summary, description,
     *               the schema of `data`].
     */
    private static function _webhookEvents()
    {
        $task = [
            'type' => 'object',
            'description' => _('The ids of the task. Nothing else is sent.'),
            'required' => ['taskID', 'hostID', 'taskTypeID', 'stateID'],
            'properties' => [
                'taskID' => ['type' => 'integer'],
                'hostID' => [
                    'type' => 'integer',
                    'nullable' => true,
                    'description' => _('Null for a task that has no host.')
                ],
                'taskTypeID' => ['type' => 'integer'],
                'stateID' => ['type' => 'integer']
            ],
            'unevaluatedProperties' => false
        ];
        $test = [
            'type' => 'object',
            'required' => ['endpoint'],
            'properties' => [
                'endpoint' => [
                    'type' => 'integer',
                    'description' => _('The id of the endpoint the test is for.')
                ]
            ],
            'unevaluatedProperties' => false
        ];
        // The host, image and snapin events (#3216). `data` holds the id of
        // the object, under <class>ID, and for an update the NAMES of the
        // properties that changed (never a value).
        // One whole msgid per string: a label is never built from translated
        // fragments.
        $idText = [
            'host' => _('The id of the host.'),
            'image' => _('The id of the image.'),
            'snapin' => _('The id of the snapin.')
        ];
        $plainText = [
            'host' => _('The id of the host. Nothing else is sent.'),
            'image' => _('The id of the image. Nothing else is sent.'),
            'snapin' => _('The id of the snapin. Nothing else is sent.')
        ];
        $fieldsText = [
            'host' => _('The id of the host and the changed property names. '
                . 'Nothing else is sent.'),
            'image' => _('The id of the image and the changed property names. '
                . 'Nothing else is sent.'),
            'snapin' => _('The id of the snapin and the changed property '
                . 'names. Nothing else is sent.')
        ];
        $createdText = [
            'host' => _('The id of the host, and `restored` when the host came '
                . 'back from Recently Deleted. Nothing else is sent.'),
            'image' => _('The id of the image, and `restored` when the image '
                . 'came back from Recently Deleted. Nothing else is sent.'),
            'snapin' => _('The id of the snapin, and `restored` when the snapin '
                . 'came back from Recently Deleted. Nothing else is sent.')
        ];
        $entity = static function ($class, $withFields, $created = false) use (
            $idText,
            $plainText,
            $fieldsText,
            $createdText
        ) {
            $properties = [
                $class . 'ID' => [
                    'type' => 'integer',
                    'description' => $idText[$class]
                ]
            ];
            if ($created) {
                // #3158, D11: a restore sends `<class>.created` again. The
                // key is absent for an object that is new.
                $data = [
                    'type' => 'object',
                    'description' => $createdText[$class],
                    'required' => [$class . 'ID'],
                    'properties' => $properties + [
                        'restored' => [
                            'type' => 'boolean',
                            'description' => _('True when the object was '
                                . 'restored from Recently Deleted with its '
                                . 'original id. Absent for a new object.')
                        ]
                    ],
                    'unevaluatedProperties' => false
                ];
                return $data;
            }
            if ($withFields) {
                $properties['fields'] = [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => _('The names of the properties that '
                        . 'changed, sorted. Never their values. The '
                        . 'properties that the server writes itself '
                        . '(for example a ping or a check-in time) are '
                        . 'not listed, and a change to only those sends '
                        . 'no event.')
                ];
            }
            return [
                'type' => 'object',
                'description' => $withFields
                    ? $fieldsText[$class]
                    : $plainText[$class],
                'required' => array_keys($properties),
                'properties' => $properties,
                'unevaluatedProperties' => false
            ];
        };
        $events = [];
        // Each row: operation name, then the summary and the description of
        // created, updated and deleted. One whole msgid per string.
        foreach (
            [
                'host' => [
                    'Host',
                    _('A host was created'),
                    _('A host was created, or restored from Recently Deleted.'),
                    _('A host was updated'),
                    _('A host was changed. `data.fields` names what changed.'),
                    _('A host was deleted'),
                    _('A host was deleted. A user who is limited to some sites '
                        . 'receives this event when the host was in one of '
                        . 'their sites at the moment of the delete.')
                ],
                'image' => [
                    'Image',
                    _('An image was created'),
                    _('An image was created, or restored from Recently Deleted.'),
                    _('An image was updated'),
                    _('An image was changed. `data.fields` names what changed.'),
                    _('An image was deleted'),
                    _('An image was deleted. A user who is limited to some sites '
                        . 'receives this event when the image was in one of '
                        . 'their sites at the moment of the delete.')
                ],
                'snapin' => [
                    'Snapin',
                    _('A snapin was created'),
                    _('A snapin was created, or restored from Recently Deleted.'),
                    _('A snapin was updated'),
                    _('A snapin was changed. `data.fields` names what changed.'),
                    _('A snapin was deleted'),
                    _('A snapin was deleted. A user who is limited to some sites '
                        . 'receives this event when the snapin was in one of '
                        . 'their sites at the moment of the delete.')
                ]
            ] as $class => $names
        ) {
            list($name, $cSum, $cDesc, $uSum, $uDesc, $dSum, $dDesc) = $names;
            $events[$class . '.created'] = [
                $name . 'Created',
                $cSum,
                $cDesc,
                $entity($class, false, true)
            ];
            $events[$class . '.updated'] = [
                $name . 'Updated',
                $uSum,
                $uDesc,
                $entity($class, true)
            ];
            $events[$class . '.deleted'] = [
                $name . 'Deleted',
                $dSum,
                $dDesc,
                $entity($class, false)
            ];
        }
        return [
            \FOG\Webhook\Outbox::TASK_COMPLETED => [
                'TaskCompleted',
                _('A task completed'),
                _('A task moved to Complete.'),
                $task
            ],
            \FOG\Webhook\Outbox::TASK_FAILED => [
                'TaskFailed',
                _('A task failed'),
                _('A task failed, or can never run, or a hostless task '
                    . 'never reported. `data.stateID` says which state it '
                    . 'moved to.'),
                $task
            ],
            \FOG\Webhook\Outbox::TASK_CANCELED => [
                'TaskCanceled',
                _('A task was canceled'),
                _('A task was canceled.'),
                $task
            ]
        ] + $events + [
            \FOG\Webhook\Endpoints::TEST_WIRE => [
                'Test',
                _('A test delivery'),
                _('Sent once when a client calls `POST /webhook/{id}/test`, '
                    . 'to that endpoint only. It carries no task: '
                    . '`data.endpoint` is the endpoint id.'),
                $test
            ]
        ];
    }

    /**
     * The four flat event schemas, in the generator's 3.0 spelling, from the
     * same table as the operations (_webhookEvents()).
     *
     * @return array
     */
    private static function _webhookEventSchemas()
    {
        $schemas = [];
        foreach (self::_webhookEvents() as $wire => $meta) {
            list($name, , , $data) = $meta;
            $schemas['WebhookEvent' . $name] = [
                'type' => 'object',
                'description' => sprintf(
                    _('The body of a `%s` delivery (ADR 0051 Decision 1). '
                        . 'A consumer must ignore a member it does not know: '
                        . 'a later release can add keys.'),
                    $wire
                ),
                'required' => ['id', 'type', 'occurredAt', 'data'],
                'properties' => [
                    'id' => [
                        'type' => 'string',
                        'format' => 'uuid',
                        'description' => _('The event id. Dedupe on it.')
                    ],
                    'type' => ['type' => 'string', 'enum' => [$wire]],
                    'occurredAt' => [
                        'type' => 'string',
                        'format' => 'date-time',
                        'description' => _('UTC, with a Z.')
                    ],
                    'data' => $data
                ],
                'unevaluatedProperties' => false
            ];
        }
        return $schemas;
    }

    /**
     * The tags of the v1 document, plus any tag an operation uses that
     * _tags() does not declare (a fixed route files itself under a name that
     * is not a class: kernel, logfile, settingscache). A generator reads the
     * list of tags, so a used tag must be in it. The unversioned document is
     * frozen and keeps its list.
     *
     * @param array $doc The v1 document.
     *
     * @return array The tags.
     */
    private static function _declareUsedTags(array $doc)
    {
        $tags = $doc['tags'];
        $declared = array_column($tags, 'name');
        foreach (['paths', 'webhooks'] as $group) {
            foreach ($doc[$group] ?? [] as $item) {
                foreach ($item as $op) {
                    foreach ((is_array($op) ? ($op['tags'] ?? []) : []) as $tag) {
                        if (!in_array($tag, $declared, true)) {
                            $declared[] = $tag;
                            $tags[] = [
                                'name' => $tag,
                                'description' => sprintf(_('Operations on %s.'), $tag)
                            ];
                        }
                    }
                }
            }
        }
        return $tags;
    }

    /**
     * Gives every request body of the v1 document an example.
     *
     * A hand-written example wins (_handExample()); every other body gets a
     * deterministic sample of its own schema. Runs on the converted
     * document, so a sample reads the 3.1 schema a client reads. A body that
     * already has `example` or `examples` is left as it is.
     *
     * @param array $doc The converted v1 document.
     *
     * @return array
     */
    private static function _addRequestExamples(array $doc)
    {
        $schemas = $doc['components']['schemas'] ?? [];
        foreach (['paths', 'webhooks'] as $group) {
            foreach (($doc[$group] ?? []) as $path => $item) {
                foreach ($item as $method => $op) {
                    if (!is_array($op) || !isset($op['requestBody']['content'])) {
                        continue;
                    }
                    $key = strtoupper($method) . ('webhooks' === $group ? ' webhook:' : ' ') . $path;
                    $note = self::_exampleNote($key);
                    if ('' !== $note) {
                        $doc[$group][$path][$method]['description'] = trim(($op['description'] ?? '') . ' ' . $note);
                    }
                    foreach ($op['requestBody']['content'] as $mt => $media) {
                        if (isset($media['example']) || isset($media['examples'])) {
                            continue;
                        }
                        $hand = self::_handExample($key, $mt);
                        $doc[$group][$path][$method]['requestBody']['content'][$mt]['example'] = null !== $hand
                            ? $hand
                            : self::_sample(
                                (array)($media['schema'] ?? []),
                                $schemas,
                                '',
                                false,
                                $key
                            );
                    }
                }
            }
        }
        return $doc;
    }

    /**
     * A sentence the v1 document adds to an operation that has an example.
     * It is v1 only, so the frozen unversioned text does not change.
     *
     * @param string $key "METHOD path", as _handExample() takes it.
     *
     * @return string The sentence, or '' for none.
     */
    private static function _exampleNote($key)
    {
        $note = '';
        if (1 === preg_match('#^PUT /[a-z]+/join$#', $key)) {
            $note = _('An id that matches no object is skipped: nothing is '
                . 'written for it and the answer is still 202.');
        } elseif ('POST /user' === $key) {
            $note = _('The example values are placeholders. Edit them before '
                . 'you send the request. Sending it creates an account that '
                . 'can sign in.');
        } elseif ('POST /storagenode' === $key) {
            $note = _('The example values are placeholders. Edit them before '
                . 'you send the request.');
        } elseif ('POST /pxemenuoptions' === $key) {
            $note = _('Creating an item adds it to the boot menu.');
        }
        // Only the generic entity create, update and join bodies carry ids
        // that name a record. The hand-built bodies and a webhook do not.
        $classes = implode('|', array_map('preg_quote', self::_classes()));
        if (1 === preg_match(
            '#^(POST /(' . $classes . ')|(PUT|PATCH) /(' . $classes . ')/\{id\}'
            . '|PUT /(' . $classes . ')/join)$#',
            $key
        )) {
            $note = trim($note . ' ' . _('The example names no existing '
                . 'record; set the ids before sending.'));
        }
        return $note;
    }

    /**
     * A hand-written request example, or null when the body is sampled.
     * Only a body whose value the schema cannot say is written by hand: a
     * webhook delivery (its state fits the event), a lease import, a seat
     * removal, a boot menu item (hidden from every menu), the two agent
     * bodies, a task create, and an import (its `type` is its own class).
     *
     * @param string $key  "METHOD path", or "POST webhook:<wire name>".
     * @param string $type The media type.
     *
     * @return mixed|null The example, or null for none.
     */
    private static function _handExample($key, $type)
    {
        static $exact = null;
        if (null === $exact) {
            $uuid = '123e4567-e89b-42d3-a456-426614174000';
            $at = '2026-01-01T00:00:00Z';
            $exact = [];
            // One delivery per task event, with the state the event is for
            // (taskStates in commons/schema.php: 4 Complete, 5 the canceled
            // state, 6 Failed) and the Hardware Inventory task type, which only
            // reads the host. A delivery names no record that can exist.
            foreach ([
                \FOG\Webhook\Outbox::TASK_COMPLETED => self::COMPLETE_STATE,
                \FOG\Webhook\Outbox::TASK_FAILED => 6,
                \FOG\Webhook\Outbox::TASK_CANCELED => 5
            ] as $wire => $state) {
                $exact['POST webhook:' . $wire] = [
                    'id' => $uuid, 'type' => $wire, 'occurredAt' => $at,
                    'data' => [
                        'taskID' => self::NO_RECORD, 'hostID' => self::NO_RECORD,
                        'taskTypeID' => TaskType::INVENTORY,
                        'stateID' => $state
                    ]
                ];
            }
            // The nine entity events (#3216): the id of a record that cannot
            // exist, and for an update the names that changed.
            foreach (\FOG\Webhook\EntityEvents::WIRE_NAMES as $wire) {
                $class = \FOG\Webhook\EntityEvents::classOf($wire);
                $data = [$class . 'ID' => self::NO_RECORD];
                if ($class . '.updated' === $wire) {
                    $data['fields'] = ['description'];
                }
                $exact['POST webhook:' . $wire] = [
                    'id' => $uuid, 'type' => $wire, 'occurredAt' => $at,
                    'data' => $data
                ];
            }
            $exact['POST webhook:' . \FOG\Webhook\Endpoints::TEST_WIRE] = [
                'id' => $uuid, 'type' => \FOG\Webhook\Endpoints::TEST_WIRE,
                'occurredAt' => $at, 'data' => ['endpoint' => self::NO_RECORD]
            ];
            // The bodies below are hand-written because the sampler's values
            // are wrong for them: "example" is not an address, an os, or an
            // identity (keys of Enrollment::IDENTITY_MAP, and `macs`). A
            // documentation MAC and address (RFC 7042, RFC 5737).
            $mac = '00:00:5e:00:53:01';
            $exact['POST /network/leases/import'] = [
                'source' => 'example-invalid',
                'leases' => [[
                    'family' => 'v4',
                    'address' => '192.0.2.50',
                    'mac' => $mac,
                    'hostname' => 'example',
                    'expires' => $at
                ]]
            ];
            $exact['POST /host/{id}/seat/remove'] = ['os' => 'windows'];
            // The sampler would make the pool the default: `default` accepts
            // only true.
            $exact['PATCH /storagenode/{id}/pools/{poolID}'] = ['minFree' => 0];
            // regMenu 7 hides the item from every menu (RegProfile::MENU_HIDDEN).
            $exact['POST /pxemenuoptions'] = [
                'name' => 'example',
                'description' => 'An example',
                'regMenu' => \FOG\Items\RegProfile::MENU_HIDDEN
            ];
            $exact['POST /agent/v1/enroll'] = [
                'protocol' => 1,
                'agent_version' => '1.0.0',
                'os' => 'windows',
                'arch' => 'amd64',
                'hostname' => 'example',
                'identity' => ['system_uuid' => $uuid, 'macs' => [$mac]],
                'csr_pem' => '<csr-pem>'
            ];
            $exact['POST /agent/v1/renew'] = ['csr_pem' => '<csr-pem>'];
            // The Complete state, so the row never runs, and Hardware
            // Inventory. The sampler would give Queued, which a host picks up.
            $exact['POST /task'] = [
                'name' => 'Example task', 'hostID' => self::NO_RECORD,
                'stateID' => self::COMPLETE_STATE, 'typeID' => TaskType::INVENTORY
            ];
        }
        if (isset($exact[$key])) {
            return $exact[$key];
        }
        if (1 === preg_match('#^POST /([a-z]+)/\{id\}/task$#', $key)) {
            return ['taskTypeID' => TaskType::INVENTORY];
        }
        if (1 === preg_match('#^POST /([a-z]+)/import$#', $key, $m)) {
            $row = ['name' => 'example', 'description' => 'An example'];
            // An imported boot menu item with no regMenu shows to every
            // unregistered host (IpxeImport::_fields()), so hide it.
            if ('pxemenuoptions' === $m[1]) {
                $row['regMenu'] = \FOG\Items\RegProfile::MENU_HIDDEN;
            }
            if ('text/csv' === $type) {
                return implode(',', array_keys($row)) . "\n"
                    . implode(',', $row) . "\n";
            }
            return [
                'format' => 'fog-export',
                'version' => 1,
                'type' => $m[1],
                'rows' => [$row]
            ];
        }
        return null;
    }

    /**
     * A deterministic sample of a Schema Object, for a request example.
     *
     * Required properties first, then up to three optional ones. A readOnly
     * property is never sampled, required or not. An x-fog-server-owned,
     * writeOnly or x-fog-sensitive property is never an optional pick. A
     * required writeOnly or sensitive one gets "<secret>", and a pattern it
     * cannot meet throws. Values come from the
     * format, then from a hint in the property name, then from a plain
     * "example". The top-level `id` of a body is never sampled: the server
     * assigns it.
     *
     * A reader who presses Send on an example must change nothing, so an
     * integer that refers to a record (see _isReference()) is NO_RECORD, a
     * boolean is false, and a flag (see _isFlag()) is 0 or "0". Task type
     * fields are Hardware Inventory, which only reads the host, and `stateID`
     * is Complete. An enum takes its first value that does not start like a
     * destructive word. tests/openapi-v1-examples.test.php is the allow-list
     * gate for all of it. Nothing here reads the clock or a random source.
     *
     * @param array  $schema  The Schema Object.
     * @param array  $schemas components.schemas, to resolve a $ref.
     * @param string $name    The property name, for the hint.
     * @param bool   $secret  Whether the property is required and sensitive.
     * @param string $where   Where it is, for an exception message.
     * @param int    $depth   The nesting depth.
     * @param bool   $ref     Whether an enclosing schema has x-fog-references.
     *
     * @return mixed
     *
     * @throws \LogicException When no value meets the schema's pattern.
     */
    private static function _sample(
        array $schema,
        array $schemas,
        $name,
        $secret,
        $where,
        $depth = 0,
        $ref = false
    ) {
        $schema = self::_resolveSchema($schema, $schemas, $depth);
        $ref = $ref || isset($schema['x-fog-references']);
        foreach (['anyOf', 'oneOf'] as $key) {
            if (isset($schema[$key]) && is_array($schema[$key])) {
                foreach ($schema[$key] as $arm) {
                    if (is_array($arm) && 'null' !== ($arm['type'] ?? '')) {
                        return self::_sample($arm, $schemas, $name, $secret, $where, $depth + 1, $ref);
                    }
                }
            }
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $values = array_values(array_filter(
                $schema['enum'],
                static function ($v) {
                    return null !== $v;
                }
            ));
            // An enum of 0 and 1 is a flag: take the off value.
            foreach ($values as $v) {
                if (self::_isFlag($schema, $name) && in_array($v, [0, '0'], true)) {
                    return $v;
                }
            }
            foreach ($values as $v) {
                if (!is_string($v)
                    || 1 !== preg_match('/^(delete|remove|destroy|erase|wipe|purge|shutdown|reboot|halt|kill)/i', $v)
                ) {
                    return $v;
                }
            }
            return $values[0];
        }
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $type = array_values(array_diff($type, ['null']))[0] ?? 'null';
        }
        if (null === $type) {
            $type = isset($schema['properties']) ? 'object' : (isset($schema['items']) ? 'array' : 'string');
        }
        switch ($type) {
            case 'object':
                return self::_sampleObject($schema, $schemas, $where, $depth);
            case 'array':
                $one = self::_sample(
                    (array)($schema['items'] ?? []),
                    $schemas,
                    $name,
                    false,
                    "$where/items",
                    $depth + 1,
                    $ref
                );
                return array_fill(0, max(1, (int)($schema['minItems'] ?? 1)), $one);
            case 'integer':
            case 'number':
                $n = 1;
                if (self::_isFlag($schema, $name)) {
                    $n = 0;
                } elseif ('taskTypeID' === $name || 'typeID' === $name) {
                    // Hardware Inventory only reads the host.
                    $n = TaskType::INVENTORY;
                } elseif ('stateID' === $name) {
                    $n = self::COMPLETE_STATE;
                } elseif (isset($schema['default']) && is_int($schema['default'])) {
                    // The schema's own default is the safe starting value.
                    $n = $schema['default'];
                } elseif ($ref || self::_isReference($name)) {
                    // No row has this id, so Send changes nothing.
                    $n = self::NO_RECORD;
                }
                if (isset($schema['minimum']) && $schema['minimum'] > $n) {
                    $n = $schema['minimum'];
                }
                if (isset($schema['maximum']) && $schema['maximum'] < $n) {
                    $n = $schema['maximum'];
                }
                return $n;
            case 'boolean':
                return false;
            case 'null':
                return null;
        }
        return self::_sampleString($schema, $name, $secret, $where);
    }

    /**
     * Whether a property name is a reference to another record: `id`, `ids`,
     * or a name that ends in ID, Id or IDs.
     *
     * @param string $name The property name.
     *
     * @return bool
     */
    private static function _isReference($name)
    {
        $name = (string)$name;
        if ('id' === $name || 'ids' === $name
            || 1 === preg_match('/(ID|Id|IDs|_id|_ids)$/', $name)
        ) {
            return true;
        }
        // A name that is a route class, singular or plural (storagegroup,
        // users): the integer is the id of a row of that class.
        $lower = strtolower($name);
        // Not cached: Route::$validClasses can change between documents.
        $classes = array_map('strtolower', self::_classes());
        return in_array($lower, $classes, true)
            || ('s' === substr($lower, -1) && in_array(substr($lower, 0, -1), $classes, true));
    }

    /**
     * Whether a property is a flag: an enum of 0 and 1 (integers or strings),
     * or a name from the list below.
     *
     * @param array  $schema The resolved Schema Object.
     * @param string $name   The property name.
     *
     * @return bool
     */
    private static function _isFlag(array $schema, $name)
    {
        if (in_array(
            $name,
            ['default', 'isDefault', 'enabled', 'state', 'isMaster', 'reboot', 'shutdown', 'api', 'isEnabled'],
            true
        )) {
            return true;
        }
        $enum = $schema['enum'] ?? null;
        return is_array($enum)
            && ([0, 1] === array_values($enum) || ['0', '1'] === array_values($enum));
    }

    /**
     * Resolves a $ref and merges an allOf into one schema.
     *
     * @param array $schema  The Schema Object.
     * @param array $schemas components.schemas.
     * @param int   $depth   The nesting depth, a guard against a cycle.
     *
     * @return array
     */
    private static function _resolveSchema(array $schema, array $schemas, $depth)
    {
        if ($depth > 12) {
            throw new \LogicException('A schema nests too deep to sample');
        }
        if (isset($schema['$ref'])) {
            $name = substr((string)$schema['$ref'], strlen('#/components/schemas/'));
            if (!isset($schemas[$name])) {
                throw new \LogicException('No schema to sample for ' . $schema['$ref']);
            }
            unset($schema['$ref']);
            $schema = self::_resolveSchema($schemas[$name], $schemas, $depth + 1) + $schema;
        }
        if (isset($schema['allOf'])) {
            $merged = [];
            foreach ($schema['allOf'] as $part) {
                $part = self::_resolveSchema((array)$part, $schemas, $depth + 1);
                $merged['properties'] = ($merged['properties'] ?? []) + ($part['properties'] ?? []);
                $merged['required'] = array_merge($merged['required'] ?? [], $part['required'] ?? []);
                $merged += $part;
            }
            unset($schema['allOf']);
            $schema = array_merge($schema, $merged);
            $schema['type'] = $schema['type'] ?? 'object';
        }
        return $schema;
    }

    /**
     * Samples an object: the required properties, then up to three others.
     *
     * @param array  $schema  The resolved Schema Object.
     * @param array  $schemas components.schemas.
     * @param string $where   Where it is.
     * @param int    $depth   The nesting depth.
     *
     * @return array
     */
    private static function _sampleObject(array $schema, array $schemas, $where, $depth)
    {
        $props = (array)($schema['properties'] ?? []);
        $required = (array)($schema['required'] ?? []);
        $out = [];
        $optional = 0;
        foreach ($props as $prop => $def) {
            $def = self::_resolveSchema((array)$def, $schemas, $depth + 1);
            $isRequired = in_array($prop, $required, true);
            $sensitive = !empty($def['writeOnly']) || isset($def['x-fog-sensitive']);
            // readOnly with required means required in a response only, so
            // a request example never sends one.
            if (!empty($def['readOnly'])) {
                continue;
            }
            if (!$isRequired) {
                if ($optional >= 3 || 'id' === $prop || $sensitive
                    || !empty($def['x-fog-server-owned'])
                ) {
                    continue;
                }
                $optional++;
            } elseif ('id' === $prop && 0 === $depth) {
                // A create body does not send the id; the server assigns it.
                continue;
            }
            $out[$prop] = self::_sample(
                $def,
                $schemas,
                (string)$prop,
                $isRequired && $sensitive,
                "$where/$prop",
                $depth + 1
            );
        }
        if ([] === $out) {
            // An object with no declared property: one free-form member, so
            // the example is a JSON object and not an empty list.
            $extra = $schema['additionalProperties'] ?? true;
            $out['example'] = is_array($extra)
                ? self::_sample($extra, $schemas, 'example', false, "$where/*", $depth + 1)
                : 'value';
        }
        return $out;
    }

    /**
     * Samples a string from its format, its name, its pattern and its length.
     *
     * @param array  $schema The resolved Schema Object.
     * @param string $name   The property name, for the hint.
     * @param bool   $secret Whether it is a required secret.
     * @param string $where  Where it is.
     *
     * @return string
     *
     * @throws \LogicException When no value meets the pattern.
     */
    private static function _sampleString(array $schema, $name, $secret, $where)
    {
        $format = (string)($schema['format'] ?? '');
        $lower = strtolower((string)$name);
        $formats = [
            'date-time' => '2026-01-01T00:00:00Z',
            'date' => '2026-01-01',
            'uuid' => '123e4567-e89b-42d3-a456-426614174000',
            'binary' => '(the bytes of the file)'
        ];
        if ($secret) {
            $candidates = ['<secret>'];
        } elseif (isset($formats[$format])) {
            $candidates = [$formats[$format]];
        } else {
            $hint = 'example';
            if ('ip' === $lower || 1 === preg_match('/[a-z](IP|Ip)$/', (string)$name)) {
                $hint = '192.0.2.10';
            } elseif ('mac' === $lower || 'mac' === substr($lower, -3)) {
                $hint = '00:00:5e:00:53:01';
            } elseif ('url' === substr($lower, -3) || 'uri' === substr($lower, -3)) {
                $hint = 'https://example.com/';
            }
            $candidates = [$hint, 'example', 'Example1', 'host1', '0', '1', 'a'];
            if (self::_isFlag($schema, $name) || 1 === (int)($schema['maxLength'] ?? 0)) {
                // A flag is off: "0" comes before anything else. A string with
                // maxLength 1 is treated as a flag and samples "0".
                array_unshift($candidates, '0');
            }
        }
        $min = (int)($schema['minLength'] ?? 0);
        $max = isset($schema['maxLength']) ? (int)$schema['maxLength'] : null;
        foreach ($candidates as $value) {
            if (null !== $max && strlen($value) > $max) {
                continue;
            }
            if (strlen($value) < $min) {
                $value = str_pad($value, $min, 'x');
            }
            if (isset($schema['pattern'])
                && 1 !== preg_match("\x01" . $schema['pattern'] . "\x01u", $value)
            ) {
                continue;
            }
            return $value;
        }
        throw new \LogicException("No sample meets the schema at $where");
    }

    /**
     * The server's own paging bounds, so a client can size its requests from
     * what this server does rather than from a number copied out of the
     * source at some point in the past.
     *
     * Both are constants rather than settings today, which is exactly why
     * they are worth publishing: nothing else exposes them, so a client had
     * no way to learn them except by reading the PHP, and a number learned
     * that way is wrong the moment either changes.
     *
     * Read through reflection rather than referenced directly so that a
     * change to either constant reaches this without anyone remembering to
     * update it here.
     *
     * Also served by system/info, which is the cheap way to read it -- this
     * document is several hundred kilobytes and a client that only wants two
     * integers should not have to fetch all of it.
     *
     * @return array
     */
    public static function pagingLimits()
    {
        $maxRows = null;
        $expandMax = null;
        try {
            $manager = new \ReflectionClass(FOGManagerController::class);
            if ($manager->hasConstant('MAX_ROWS')) {
                $maxRows = (int)$manager->getConstant('MAX_ROWS');
            }
        } catch (\Exception $e) {
            $maxRows = null;
        } catch (\Error $e) {
            $maxRows = null;
        }
        try {
            $router = new \ReflectionClass(Route::class);
            if ($router->hasConstant('EXPAND_MAX_ITEMS')) {
                $expandMax = (int)$router->getConstant('EXPAND_MAX_ITEMS');
            }
        } catch (\Exception $e) {
            $expandMax = null;
        } catch (\Error $e) {
            $expandMax = null;
        }

        return [
            'maxRows' => $maxRows,
            'expandMaxItems' => $expandMax,
            'description' => implode(' ', [
                'maxRows is the row cap applied to a list request that does',
                'not carry a start parameter, that asks for length=-1, or',
                'that sends a negative length. A request with an explicit',
                'non-negative start and a positive length is served verbatim',
                'and is not capped, so a client that always pages explicitly',
                'never meets maxRows.',
                'expandMaxItems is different: an ?expand request has its page',
                'size clamped to this value even when a larger length was',
                'asked for, so a page can come back smaller than requested.',
                'Advance by the number of rows actually returned rather than',
                'by the length you asked for, and follow '
                . (self::$_v1 ? 'links.next' : 'nextUrl') . ' until it is',
                'null.'
            ])
        ];
    }

    /**
     * The shape of what pagingLimits() returns.
     *
     * Kept next to the producer so the two are read together. Publishing the
     * bounds on system/info only helps a client that was generated from this
     * document if the document says the key is there -- a generator builds
     * its model from this property list, so an undescribed key is a key the
     * generated client cannot see, which would defeat the point of putting
     * the bounds on the cheap endpoint in the first place.
     *
     * Both integers are nullable because pagingLimits() reports null rather
     * than a guess when reflection cannot find the constant.
     *
     * @return array
     */
    private static function _pagingSchema()
    {
        return [
            'type' => 'object',
            'description' => _('Server paging bounds. Also published as '
                . 'x-fog-paging at the root of this document.'),
            'properties' => [
                'maxRows' => [
                    'type' => 'integer',
                    'nullable' => true,
                    'description' => _('Row cap applied to a list request '
                        . 'that omits start, asks for length=-1, or sends a '
                        . 'negative length. An explicit non-negative start '
                        . 'with a positive length is served verbatim.')
                ],
                'expandMaxItems' => [
                    'type' => 'integer',
                    'nullable' => true,
                    'description' => _('Page size cap applied to an expand '
                        . 'request even when a larger length was asked for, '
                        . 'so a page can be smaller than requested. Advance '
                        . 'by the rows returned, not the length requested.')
                ],
                'description' => [
                    'type' => 'string',
                    'description' => _('The same rules in prose, for a client '
                        . 'reading this at runtime.')
                ]
            ]
        ];
    }

    /**
     * Document metadata.
     *
     * @param bool $forDisplay Whether Swagger UI renders the v1 document.
     *
     * @return array
     */
    private static function _info(bool $forDisplay)
    {
        // A paragraph of its own: the blank line comes first.
        $v1Note = self::$_v1 ? "\n\n" . implode("\n", [
            'Data layer (v1 only): v1 shapes entity lists and entity',
            'bodies. A datetime is an RFC 3339 instant in UTC with a Z,',
            'or null. A tinyint(1) column is true or false. An empty',
            'date, id or nullable string is null. A list, a search, a',
            'current list and pendingmacs answer `{data, page, links}`.',
            'Follow `links.next` until it is null. A create answers 201',
            'with a `Location` header. A request or filter datetime with',
            'no zone answers 422. Names, ids, unisearch and saved filters',
            'type their stored values as a list does, and keep their keys',
            'and envelopes. Count, status and the other system routes',
            'keep the unversioned bodies.',
            '',
            $forDisplay
                ? 'Webhooks (v1 only): the full OpenAPI 3.1 document lists the events FOG sends'
                : 'Webhooks (v1 only): this document lists the events FOG sends',
            'in its top-level `webhooks`. A delivery is a POST with a JSON',
            'body and the headers `X-FOG-Event`, `X-FOG-Delivery`,',
            '`X-FOG-Timestamp` and `X-FOG-Signature`. The signature is',
            '`v1=` and the lowercase hex HMAC-SHA256, keyed with the',
            'endpoint secret, of the string',
            '`{X-FOG-Timestamp}.{X-FOG-Delivery}.{raw body}`. During the 24',
            'hours after a rotation the header holds two `v1=` values,',
            'comma separated, and one of them matches. Compare in constant',
            'time, reject a timestamp more than 300 seconds from your',
            'clock, and dedupe on `X-FOG-Delivery`. FOG does not follow',
            'redirects.'
        ]) : '';

        return [
            'title' => 'FOG Project API',
            // The contract version, not the release (ADR 0050 section 7).
            'version' => self::$_v1 ? self::API_VERSION_V1 : self::API_VERSION,
            'x-fog-version' => defined('FOG_VERSION') ? FOG_VERSION : 'unknown',
            'description' => implode("\n", [
                'Generated from this server\'s own routing and model metadata,',
                'so it describes the classes and routes THIS server exposes,',
                'including any a plugin has added.',
                '',
                'Enable under FOG Configuration > FOG Settings > API System.',
                'Preferred: issue an API token from the API tab and send it',
                'as `Authorization: Bearer <token>`, which needs nothing',
                'else. These are `fog_` prefixed, hashed at rest and shown',
                'once; a user may hold several, each revocable on its own.',
                'They are a separate credential from the per-user token that',
                '`fog-user-token` carries, which Bearer does not accept.',
                'Otherwise the `fog-api-token` (server-wide) header is',
                'required, plus one caller identity -- either the',
                '`fog-user-token` header or HTTP basic auth. Basic auth does',
                'not replace the `fog-api-token` header.',
                '',
                'HTTPS: send credentials over HTTPS. The unversioned routes',
                'still answer over plain HTTP, and every such response',
                'carries a `Deprecation` header (RFC 9745) and a `Link` to',
                'the migration page. `<base>/api/v1` refuses every API',
                'credential over plain HTTP (a Bearer token, Basic auth, the',
                '`fog-api-token` or `fog-user-token` header) or a session',
                'cookie with 403',
                '`auth.tls_required`, and its token endpoint refuses plain',
                'HTTP outright.',
                '',
                'Field names: the REST API reads and writes property names',
                'only. A request body key spelled as a database column name',
                'is ignored, and the response carries a `Deprecation` header',
                'so the script that sends it can be found. `x-fog-column` on',
                'a property names its column and is informational, for',
                'tooling.',
                '',
                'Versions: `<base>/api/v1` is version 1 of this contract. It',
                'serves its own document at `<base>/api/v1/system/openapi`.',
                'The unversioned routes under `<base>` are frozen: they keep',
                'today\'s status codes and body keys. They are also',
                'deprecated: every answer carries a `Deprecation` header and',
                'a `Link` with `rel="successor-version"` to the same path',
                'under `<base>/api/v1`. No removal date is set, so there is',
                'no `Sunset`. Version 1 differs from',
                'them in its errors and in its data layer. A validation',
                'failure is 422 where the unversioned route answers 400. An',
                'object outside the caller\'s sites is 404, the same answer',
                'as a missing object. A request is never refused with 406.',
                'Every v1 error is `application/problem+json`.',
                '`info.version` is the contract',
                'version and `info.x-fog-version` is the FOG release.',
                'A deprecated item is announced with a `Deprecation` header',
                '(RFC 9745), a `Sunset` header (RFC 8594) when a removal date',
                'is decided, and a `Link` header with `rel="deprecation"` to',
                'the migration page. The FOG server logs each use.',
                '',
                'Errors: every 4xx and 5xx body is a problem document (RFC',
                '9457) that also keeps the legacy `error` key. Branch on',
                '`code`, a stable key such as `host.not_found`, never on',
                '`title` or `detail`, which are translated. `errors[]` lists',
                'the fields of a validation failure. `instance` carries the',
                'request id, which every response also returns in the',
                '`FOG-Request-Id` header. A 5xx never carries the cause:',
                'quote the request id to the administrator, who finds the',
                'cause in the PHP error log. To join your own traces, send',
                'a W3C `traceparent` or an `X-Request-Id`: a valid one comes',
                'back in `FOG-Trace-Id` and `traceId`, and the log writes it',
                'beside the request id. It never replaces the request id.',
                'The body is',
                '`application/problem+json` when the request sends that in',
                '`Accept`, else `application/json`.',
                '',
                'Write safety: a single GET carries an `ETag`. Send it as',
                '`If-Match` on the PUT or the DELETE of that object and a',
                'change made by someone else in between answers 412',
                '`request.precondition_failed` and nothing changes; send it',
                'as `If-None-Match` on a GET to get a 304. A create or a',
                'task create with an `Idempotency-Key` header runs once: a',
                'repeat with the same access gets the stored answer with',
                '`Idempotent-Replayed: true`. Every list is ordered by the primary key as its last',
                'sort key, so paging with start and length repeats and',
                'skips no row. Rate limits answer 429 with `Retry-After` and',
                'the `RateLimit` and `RateLimit-Policy` headers; the',
                'fog-agent channel and the web interface are not limited.',
                'Only a presented credential that is refused counts as a',
                'failed sign-in. A failed sign-in of the web form counts in',
                'the same limit, for the same address and user name.',
                'FOG_API_AUTH_FAIL_LIMIT=0 disables the failed sign-in',
                'limit; the window is at least 1 second.'
            ]) . $v1Note,
            'license' => [
                'name' => 'GPL-3.0',
                'url' => 'http://opensource.org/licenses/gpl-3.0'
            ]
        ];
    }

    /**
     * The base URL clients should call.
     *
     * Anchored to FOG_WEB_ROOT rather than a literal /fog, for the same
     * reason the router's unauthenticated allowlist is (GH-529): at a custom
     * webroot anything hardcoded stops matching.
     *
     * @return array
     */
    private static function _servers()
    {
        // ADR 0050 section 9: each document names the one base its schemas
        // describe. Paths stay relative to it.
        if (self::$_v1) {
            return [
                [
                    'url' => self::_v1Base(),
                    'description' => _('API v1')
                ]
            ];
        }
        return [
            [
                'url' => self::_unversionedBase(),
                'description' => _('Unversioned (frozen, deprecated) contract')
            ]
        ];
    }
    /**
     * The scheme, host and webroot every document base starts from.
     *
     * @return string
     */
    private static function _unversionedBase()
    {
        return sprintf(
            '%s://%s%s',
            self::$httpproto,
            self::$httphost,
            rtrim((string)Route::webrootbase(), '/')
        );
    }
    /**
     * The server base of the v1 document, the one _servers() names.
     *
     * Private: only the OpenAPI class builds a URL from it.
     *
     * @return string
     */
    private static function _v1Base()
    {
        return self::_unversionedBase() . '/' . Route::API_V1_SEGMENT;
    }
    /**
     * The OAuth token endpoint's URL: the v1 server base plus /oauth/token,
     * the path the v1 document lists (ADR 0054 D1).
     *
     * @return string
     */
    public static function tokenUrl()
    {
        return self::_v1Base() . '/oauth/token';
    }
    /**
     * The response headers the API documents once, for operations to
     * reference.
     *
     * @return array
     */
    private static function _commonHeaders()
    {
        $headers = [
            'Deprecation' => [
                'description' => _('Sent when the request used a deprecated '
                    . 'item: "@" and the Unix time it was deprecated '
                    . '(RFC 9745). On a create or an update it means the '
                    . 'body carried a key spelled as a column name, which '
                    . 'the API ignores.'),
                'schema' => ['type' => 'string']
            ],
            'Sunset' => [
                'description' => _('Sent only when a removal date is decided: '
                    . 'an HTTP-date (RFC 8594).'),
                'schema' => ['type' => 'string']
            ],
            'Link' => [
                'description' => _('Pagination relations (first, prev, next, '
                    . 'last) on a list, and rel="deprecation" with the '
                    . 'migration page when the response carries a '
                    . 'Deprecation header. One header line each; read them '
                    . 'all.'),
                'schema' => ['type' => 'string']
            ],
            'FOG-Request-Id' => [
                'description' => _('The id of this request, on every '
                    . 'response. The same id is in `instance` of an error '
                    . 'and in the server log. The server makes it; a '
                    . 'caller cannot choose it.'),
                'schema' => ['type' => 'string']
            ],
            'FOG-Trace-Id' => [
                'description' => _('The caller\'s own trace id, when the '
                    . 'request sent a valid W3C traceparent (its trace-id) or '
                    . 'an X-Request-Id of 1 to 128 characters from '
                    . 'A-Z a-z 0-9 . _ : -. The server log writes it as '
                    . 'trace=<id> beside the server\'s own id. An invalid '
                    . 'value is ignored and the request runs as usual.'),
                'schema' => ['type' => 'string']
            ],
            'X-Request-Id' => [
                'description' => _('The X-Request-Id the request sent, '
                    . 'echoed when it was valid.'),
                'schema' => ['type' => 'string']
            ],
            'ETag' => [
                'description' => _('The version of the stored object: a '
                    . 'quoted 32 character hex string made from the stored '
                    . 'row, not from the response body. Send it back in '
                    . '`If-Match` on a PUT or a DELETE to change the object '
                    . 'only if nobody changed it since, or in `If-None-Match` '
                    . 'on a GET to get a 304 when it has not changed.'),
                'schema' => ['type' => 'string']
            ],
            'Retry-After' => [
                'description' => _('Seconds to wait before the same request '
                    . 'is tried again. Sent with a 429, with a 503 '
                    . '`server.busy` and with a 409 '
                    . '`idempotency.in_progress`.'),
                'schema' => ['type' => 'integer']
            ],
            'RateLimit-Policy' => [
                'description' => _('The limit this request counted against, '
                    . 'as `"<name>";q=<quota>;w=<window seconds>` '
                    . '(draft-ietf-httpapi-ratelimit-headers). Sent on every '
                    . 'limited response, a success included. A request on '
                    . '/agent/v1/ or with a session cookie is not limited and '
                    . 'carries neither header.'),
                'schema' => ['type' => 'string']
            ],
            'RateLimit' => [
                'description' => _('What is left of the limit, as '
                    . '`"<name>";r=<remaining>;t=<seconds until the window '
                    . 'resets>`.'),
                'schema' => ['type' => 'string']
            ],
            'Idempotent-Replayed' => [
                'description' => _('`true` when the answer is the stored '
                    . 'answer of an earlier request with the same '
                    . '`Idempotency-Key`, and this request ran nothing.'),
                'schema' => ['type' => 'string']
            ]
        ];
        if (self::$_v1) {
            $headers['Location'] = [
                'description' => _('The URL of the created object, under '
                    . '/api/v1. A replay of an `Idempotency-Key` sends it '
                    . 'again.'),
                'schema' => ['type' => 'string']
            ];
        }

        return $headers;
    }
    /**
     * Adds response headers to one response of an operation, keeping the
     * headers it already documents.
     *
     * @param array  $responses The responses.
     * @param string $status    The response status key, e.g. '200'.
     * @param array  $names     The header names, each a component header.
     *
     * @return array
     */
    private static function _withHeaders(array $responses, $status, array $names)
    {
        foreach ($names as $name) {
            $responses[$status]['headers'][$name] = [
                '$ref' => '#/components/headers/' . $name
            ];
        }

        return $responses;
    }
    /**
     * Adds the deprecation headers to the 200 response of a create or an
     * update, where a column-spelled body key can raise them.
     *
     * @param array $responses The responses.
     *
     * @return array
     */
    private static function _withDeprecationHeaders(array $responses)
    {
        $responses['200']['headers'] = [
            'Deprecation' => ['$ref' => '#/components/headers/Deprecation'],
            'Link' => ['$ref' => '#/components/headers/Link']
        ];

        return $responses;
    }

    /**
     * Three ways in, listed strongest first.
     *
     * A Bearer token stands alone: it is a 512-bit random per-user secret.
     * The other two carry a weaker credential -- a legacy header pair, or a
     * human-chosen password -- and both keep the server-wide fog-api-token
     * gate. See RouteAuth::_testBearer() for why that asymmetry is deliberate
     * rather than an oversight.
     *
     * Two entries in the list means OR, two keys inside one entry means AND.
     *
     * @return array
     */
    private static function _globalSecurity()
    {
        $security = [
            ['bearerAuth' => []],
            ['fogApiToken' => [], 'fogUserToken' => []],
            ['fogApiToken' => [], 'basicAuth' => []]
        ];
        if (self::$_v1) {
            // ADR 0054 D8: a token from the OAuth token endpoint is a
            // Bearer token, so bearerAuth stays first and oauth2 follows it.
            array_splice($security, 1, 0, [['oauth2' => []]]);
        }
        return $security;
    }

    /**
     * @return array
     */
    private static function _securitySchemes()
    {
        $schemes = [
            'bearerAuth' => [
                'type' => 'http',
                'scheme' => 'bearer',
                'description' => implode(' ', [
                    'An API token issued from the API tab of a user with API',
                    'access enabled, sent as `Authorization: Bearer`.',
                    'Sufficient on its own -- no fog-api-token header is',
                    'needed alongside it.',
                    'Every issued token carries a `fog_` prefix and is shown',
                    'once, at creation: it is hashed at rest, so a token that',
                    'has been lost cannot be recovered and must be reissued.',
                    'A user may hold several, each individually revocable, so',
                    'one integration can be rotated without disturbing the',
                    'others.',
                    'This is NOT the per-user token that fog-user-token',
                    'carries. That token is a separate credential, is',
                    'unchanged, and is not accepted here.'
                ])
            ],
            'fogApiToken' => [
                'type' => 'apiKey',
                'in' => 'header',
                'name' => 'fog-api-token',
                'description' => implode(' ', [
                    'Server-wide API token from FOG Configuration >',
                    'FOG Settings > API System. Sent base64 encoded --',
                    'the value shown in the UI is already encoded, so send',
                    'it exactly as displayed rather than encoding it again.',
                    self::_legacyAuthNote()
                ])
            ],
            'fogUserToken' => [
                'type' => 'apiKey',
                'in' => 'header',
                'name' => 'fog-user-token',
                'description' => implode(' ', [
                    'Per-user API token from the API tab of a user with API',
                    'access enabled. Same encoding note as fog-api-token.',
                    self::_legacyAuthNote()
                ])
            ],
            'basicAuth' => [
                'type' => 'http',
                'scheme' => 'basic',
                'description' => _('A FOG username and password.') . ' '
                    . self::_legacyAuthNote()
            ]
        ];
        if (self::$_v1) {
            // ADR 0054 D8. The scopes are the permission registry minus what
            // a machine client may never hold (D3), the same list the UI
            // offers. The unversioned document omits the scheme: its token
            // URL does not exist there.
            $scopes = [];
            foreach (TokenIssueForm::clientScopeChoices() as $scope) {
                $scopes[$scope] = sprintf(_('The %s permission.'), $scope);
            }
            $schemes['oauth2'] = [
                'type' => 'oauth2',
                'description' => _('The client credentials grant (RFC 6749 '
                    . 'section 4.4). A client is created on the API tab of an '
                    . 'API-only user. Its token acts with that user\'s roles, '
                    . 'limited to the scopes asked for. The token is an '
                    . 'ordinary Bearer token: send it as `Authorization: '
                    . 'Bearer`.'),
                'flows' => [
                    'clientCredentials' => [
                        'tokenUrl' => self::tokenUrl(),
                        'scopes' => $scopes
                    ]
                ]
            ];
        }
        return $schemes;
    }

    /**
     * One tag per class, so a renderer groups operations by resource.
     *
     * @return array
     */
    private static function _tags()
    {
        $tags = [
            [
                'name' => 'system',
                'description' => _('Server status, export and metadata.')
            ],
            [
                'name' => 'webhook',
                'description' => _('Outbound webhooks: endpoints that FOG '
                    . 'sends signed task events to, and their deliveries.')
            ],
            [
                'name' => 'imagestore',
                'description' => _('The image stores that the folders of the storage nodes lead to.')
            ]
        ];
        if (self::$_v1) {
            // The token endpoint exists on /api/v1 only (ADR 0054 D1).
            $tags[] = [
                'name' => 'oauth',
                'description' => _('The OAuth 2.0 token endpoint: the client '
                    . 'credentials grant.')
            ];
            // The webhooks operations carry their own tag: sharing `webhook`
            // makes openapi-generator write webhook_api.py twice.
            $tags[] = [
                'name' => 'webhook-event',
                'description' => _('Requests FOG sends to a registered '
                    . 'webhook endpoint.')
            ];
        }
        foreach (self::_documentedClasses() as $class) {
            $vars = self::_classVars($class);
            $table = isset($vars['databaseTable']) ? (string)$vars['databaseTable'] : '';
            $tags[] = [
                'name' => $class,
                'description' => '' === $table
                    ? sprintf(_('Operations on %s.'), $class)
                    : sprintf(
                        // translators: %1$s is a class name, %2$s a db table.
                        _('Operations on %1$s, stored in the %2$s table.'),
                        $class,
                        $table
                    )
            ];
        }
        return $tags;
    }

    /**
     * The class list as the router currently sees it, hook mutations and
     * all.
     *
     * @return array
     */
    private static function _classes()
    {
        $classes = (array)Route::$validClasses;
        sort($classes);
        return $classes;
    }

    /**
     * Reflected model metadata for one route class, or null when the class
     * does not resolve.
     *
     * A plugin can add a name to $validClasses whose model is unavailable
     * (disabled mid-request, autoload failure); that is a reason to omit the
     * class from the document, not to fail the whole request.
     *
     * @param string $class The lowercase route class name.
     *
     * @return array|null
     */
    private static function _classVars($class)
    {
        if (array_key_exists($class, self::$_classVars)) {
            return self::$_classVars[$class];
        }
        $result = null;
        try {
            $vars = self::getClass($class, '', true);
            if (is_array($vars) && isset($vars['databaseFields'])) {
                $result = $vars;
            }
        } catch (\Exception $e) {
            $result = null;
        } catch (\Error $e) {
            // A plugin class naming a parent that is not loaded raises Error,
            // not Exception, and one broken plugin must not take the whole
            // document down with it.
            $result = null;
        }
        return self::$_classVars[$class] = $result;
    }

    /**
     * The classes that will actually appear in the document.
     *
     * Tags, paths and schemas must agree on this. They did not at first --
     * tags listed every name in $validClasses while paths and schemas
     * skipped the ones whose model would not resolve, so a plugin class that
     * failed to load left an empty tag behind with no operations under it.
     *
     * @return array
     */
    private static function _documentedClasses()
    {
        return array_values(
            array_filter(
                self::_classes(),
                function ($class) {
                    return null !== self::_classVars($class);
                }
            )
        );
    }

    /**
     * Whether /{class}/search/{item} can return anything for this class.
     *
     * An entity whose model has no `name` field has nothing to match on and
     * nothing to label a result with, so RouteListing::_searchRows() returns null
     * for it and the route answers an empty set. Documenting search there
     * advertises an operation the server cannot honor.
     *
     * The test is deliberately the same isset() RouteListing::_searchRows()
     * applies, against the same reflected $databaseFields, rather than a
     * list of class names written out here. $validClasses is mutated at
     * runtime by the API_VALID_CLASSES hook, so a hand-kept list would
     * silently mis-describe every class a plugin contributes -- and it
     * would be a second copy of a rule that already has one home.
     *
     * NECESSARY AND NOW SUFFICIENT. It used to be only necessary: search()
     * ran the universal search and read a bucket out of its result, and
     * unisearch() iterates $searchPages rather than $validClasses and skips
     * `task`, so 17 classes passed this test and still answered empty
     * (GH-1290). search() queries the named class directly now, so every
     * class this returns true for genuinely answers. If that ever stops
     * being true, the document starts lying again -- which is why
     * tests/class-search-searches-its-class.test.php pins the two
     * conditions to the same isset().
     *
     * @param string $class The lowercase route class name.
     *
     * @return bool
     */
    private static function _isSearchable($class)
    {
        $vars = self::_classVars($class);
        return null !== $vars && isset($vars['databaseFields']['name']);
    }

    /**
     * Turns a schema-expected column type into an OpenAPI schema.
     *
     * Input looks like 'varchar(250) NOT NULL', 'int(11) NOT NULL',
     * "enum('0','1') NOT NULL" or 'longtext DEFAULT NULL'.
     *
     * tinyint(1) maps to integer rather than boolean on purpose. Since ADR
     * 0028 tinyint(1) IS how FOG spells a boolean, so the shortcut is no
     * longer a mistyping -- but the value on the wire is 0/1, not JSON
     * true/false, because that is what mysqlnd returns for the column.
     * Documenting it as boolean would describe a payload FOG does not send.
     * That holds for the unversioned document. The v1 document (ADR 0050
     * section 9) types tinyint(1) and enum('0','1') as boolean, and a
     * datetime as a nullable date-time, because V1Shape sends those.
     *
     * @param string $sqlType The column definition.
     *
     * @return array
     */
    private static function _columnSchema($sqlType)
    {
        $sqlType = (string)$sqlType;
        $nullable = false !== stripos($sqlType, 'DEFAULT NULL')
            || false === stripos($sqlType, 'NOT NULL');
        $schema = ['type' => 'string'];
        // ADR 0050 section 9: on v1 the column kind decides the type, as
        // V1Shape does for the value.
        $v1Kind = self::$_v1 ? V1Shape::kind($sqlType) : '';

        if (V1Shape::BOOL === $v1Kind) {
            $schema = ['type' => 'boolean'];
        } elseif (preg_match('/^enum\((.*?)\)/i', $sqlType, $m)) {
            $values = [];
            if (preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[1], $vm)) {
                $values = array_map(
                    function ($v) {
                        return stripslashes($v);
                    },
                    $vm[1]
                );
            }
            $schema = ['type' => 'string'];
            if (count($values) > 0) {
                $schema['enum'] = $values;
            }
        } elseif (!self::$_v1
            && preg_match('/^(tinyint|smallint|mediumint|int|bigint)/i', $sqlType)
            && false !== stripos($sqlType, 'zerofill')
        ) {
            // GH-1953: MySQL hands a zerofill column back as its padded
            // string ("0000000000" for task.pct), not as a number, so
            // "integer" described a payload the server does not send.
            // The driver decides, and PHP 7.4 and PHP 8 differ (the contract
            // test saw both): the frozen routes send the padded string or a
            // number, so both are described. v1 always sends a number
            // (V1Shape::value()), so it takes the integer arm below.
            $schema = [
                'oneOf' => [
                    ['type' => 'string', 'pattern' => '^[0-9]+$'],
                    ['type' => 'integer']
                ],
                'description' => _(
                    'A zero padded decimal string, or a JSON number on some '
                    . 'PHP versions.'
                )
            ];
        } elseif (preg_match('/^(tinyint|smallint|mediumint|int|bigint)/i', $sqlType)) {
            $schema = ['type' => 'integer'];
        } elseif (preg_match('/^(decimal|numeric|float|double)/i', $sqlType)) {
            $schema = ['type' => 'number'];
        } elseif (preg_match('/^(datetime|timestamp)/i', $sqlType)) {
            $schema = ['type' => 'string', 'format' => 'date-time'];
            if (!self::$_v1) {
                // The frozen routes send the MySQL text, and a client never
                // sent anything else. `format: date-time` promised RFC 3339
                // and every value failed it. The routes did not change.
                $schema = [
                    'type' => 'string',
                    'pattern' => self::UNVERSIONED_TIMESTAMP_PATTERN,
                    'description' => _(
                        'A date and time as YYYY-MM-DD HH:MM:SS, in the server '
                        . 'time zone, with no zone suffix. It is not RFC 3339. '
                        . 'A NULL column answers null or an empty string.'
                    )
                ];
            }
            if (self::$_v1) {
                // A zero date, an unusable value and the unknowable window
                // after the UTC boundary answer null (V1Shape).
                $schema['nullable'] = true;
                $schema['description'] = _(
                    'An RFC 3339 instant in UTC, written with a Z. A request '
                    . 'value must carry a zone. A value with no zone answers '
                    . '422.'
                );
            }
        } elseif (preg_match('/^date/i', $sqlType)) {
            $schema = ['type' => 'string', 'format' => 'date'];
            if (self::$_v1) {
                // A zero date answers null.
                $schema['nullable'] = true;
            }
        } elseif (preg_match('/^(varchar|char)\((\d+)\)/i', $sqlType, $m)) {
            $schema = ['type' => 'string', 'maxLength' => (int)$m[2]];
        }

        if (preg_match("/DEFAULT\s+(?!NULL)'?([^'\s]+)'?/i", $sqlType, $dm)) {
            $default = $dm[1];
            if (preg_match('/^\w+\s*\(/', $default)) {
                // A SQL function, not a value. DEFAULT current_timestamp()
                // means "whatever the server clock says at INSERT", which is
                // not something an OpenAPI default can express -- and copying
                // it through produces an invalid document, because `default`
                // must be an instance of the schema it sits on and
                // "current_timestamp()" is not a date-time.
                //
                // Not academic: openapi-generator REFUSES to generate from
                // this document over exactly nodefailure.failureTime and
                // snapintask.checkin, both DEFAULT current_timestamp() on a
                // datetime column. Recorded under an extension so the
                // information is not simply lost.
                $schema['x-fog-sql-default'] = $default;
            } elseif ('integer' === ($schema['type'] ?? '')) {
                $schema['default'] = (int)$default;
            } elseif ('number' === ($schema['type'] ?? '')) {
                $schema['default'] = (float)$default;
            } elseif ('boolean' === ($schema['type'] ?? '')) {
                $schema['default'] = '1' === $default;
            } else {
                $schema['default'] = $default;
            }
        }
        if ($nullable) {
            // 3.0 spelling: a flag beside the type, rather than 3.1's null
            // joining the type. See OAS_VERSION for why this document is 3.0.
            $schema['nullable'] = true;
        }
        return $schema;
    }

    /**
     * The Problem schema: an RFC 9457 document that keeps the legacy keys.
     *
     * Additional properties are allowed because a route may add members, such
     * as `valid`, `conflicts` or `splits`. OAS 3.0.3, so no type unions.
     *
     * @return array
     */
    private static function _problemSchema()
    {
        return [
            'type' => 'object',
            'description' => _('An API error. Branch on `code`. `error` '
                . 'repeats `detail` for clients written before the problem '
                . 'document.'),
            'required' => ['type', 'title', 'status', 'code', 'instance'],
            'additionalProperties' => true,
            'properties' => [
                'type' => [
                    'type' => 'string',
                    'description' => _('A URL for the code.')
                ],
                'title' => [
                    'type' => 'string',
                    'description' => _('A short summary, translated.')
                ],
                'status' => ['type' => 'integer'],
                'detail' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => _('What went wrong, translated. A 5xx '
                        . 'carries a generic sentence, never the cause.')
                ],
                'instance' => [
                    'type' => 'string',
                    'description' => _('urn:fog:request: and the request id, '
                        . 'which the FOG-Request-Id header also carries.')
                ],
                'traceId' => [
                    'type' => 'string',
                    'description' => _('Present only when the request sent a '
                        . 'valid traceparent or X-Request-Id: the trace id it '
                        . 'carried, as FOG-Trace-Id echoes it. instance keeps '
                        . 'the server\'s own id.')
                ],
                'code' => [
                    'type' => 'string',
                    'description' => _('The stable machine key, such as '
                        . 'host.not_found or validation.required.')
                ],
                'errors' => [
                    'type' => 'array',
                    'description' => _('The fields a validation failure '
                        . 'names.'),
                    'items' => ['$ref' => '#/components/schemas/ProblemFieldError']
                ],
                'error' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => _('The legacy key. The same text as '
                        . '`detail`.')
                ]
            ]
        ];
    }

    /**
     * Gives every error response of the REST API the Problem body (ADR 0049).
     *
     * The operations name their own 4xx and 5xx in dozens of places, some
     * with a described `error` and some with nothing. One emitter now builds
     * every one of those bodies, so one pass states it for all of them, and a
     * route added later cannot forget. An inline schema that documents more
     * than `error` and `title` is kept, composed after Problem. The fog-agent
     * channel keeps its own body shape (ADR 0049 section 3) and is left as
     * it was. Every other operation also gets the 500 the emitter can send.
     *
     * @param array $paths The paths object.
     *
     * @return array
     */
    private static function _problemResponses(array $paths)
    {
        $ref = ['$ref' => '#/components/schemas/Problem'];
        foreach ($paths as $path => $item) {
            if (0 === strpos($path, '/' . Route::AGENT_ROUTE_SEGMENT)) {
                continue;
            }
            foreach ($item as $verb => $op) {
                if (!is_array($op) || !isset($op['responses'])) {
                    continue;
                }
                $responses = $op['responses'];
                if (isset($op[self::IDEMPOTENT_MARK])) {
                    unset($paths[$path][$verb][self::IDEMPOTENT_MARK]);
                    // v1 only: the unversioned responses are frozen. The
                    // unversioned routes read the key too.
                    if (self::$_v1 && 'post' === $verb) {
                        $paths[$path][$verb]['parameters'] = array_merge(
                            $op['parameters'] ?? [],
                            [['$ref' => '#/components/parameters/IdempotencyKey']]
                        );
                        foreach (
                            [
                                '400' => ltrim(self::_idempotencyKeyInvalid()),
                                '409' => ltrim(self::_idempotencyInProgress()),
                                '422' => self::_idempotencyKeyReused(),
                                '503' => self::_idempotencyStoreUnavailable(),
                            ] as $status => $text
                        ) {
                            if (isset($responses[$status])) {
                                $responses[$status]['description'] = rtrim(
                                    (string)($responses[$status]['description'] ?? '')
                                ) . ' ' . $text;
                            } else {
                                $responses += self::_errorResponse((string)$status, $text);
                            }
                        }
                    }
                }
                if (!isset($responses['500'])) {
                    $responses['500'] = [
                        'description' => _('An internal error. The body '
                            . 'carries a request id, not the cause.')
                    ];
                }
                // v1 only (the unversioned responses are frozen): an API
                // credential over plain HTTP is refused with 403
                // `auth.tls_required` unless FOG_API_ALLOW_HTTP is on. The
                // token endpoint answers its own 400 for plain HTTP.
                if (self::$_v1 && '/oauth/token' !== $path) {
                    $tls = _('An API credential (Bearer, Basic, the '
                        . 'fog-api-token or fog-user-token header) or a session '
                        . 'cookie sent over '
                        . 'plain HTTP is refused (`auth.tls_required`), unless '
                        . 'FOG_API_ALLOW_HTTP is on.');
                    if (isset($responses['403'])) {
                        $responses['403']['description'] = rtrim(
                            (string)($responses['403']['description'] ?? ''),
                            ' '
                        ) . ' ' . $tls;
                    } else {
                        $responses['403'] = [
                            'description' => _('Forbidden.') . ' ' . $tls
                        ];
                    }
                    // #3216: with FOG_API_REFUSE_LEGACY_AUTH on, Basic auth
                    // and the legacy token pair answer 401. Only where the
                    // operation already documents a 401: a public route
                    // tests no credential, so it never refuses one.
                    if (isset($responses['401'])) {
                        $responses['401']['description'] = rtrim(
                            (string)($responses['401']['description'] ?? ''),
                            ' '
                        ) . ' ' . _('Basic auth or the fog-api-token and '
                            . 'fog-user-token headers answer '
                            . '`auth.legacy_refused` when '
                            . 'FOG_API_REFUSE_LEGACY_AUTH is on.');
                        // The agent and FOS channels take no Bearer token.
                        if (1 !== preg_match('#^/(agent|fos)/v1/#', $path)) {
                            $responses['401']['headers']['WWW-Authenticate'] = [
                                'description' => _('`Bearer`. With '
                                    . '`error="invalid_token"` when a Bearer '
                                    . 'token was sent and refused (RFC 6750 '
                                    . 'section 3).'),
                                'schema' => ['type' => 'string']
                            ];
                        }
                    }
                }
                // Every REST operation can be refused by a rate limit
                // (RateLimit): 429 `rate_limit.exceeded`, or
                // `rate_limit.auth_failures` before a credential is tested.
                if (!isset($responses['429'])) {
                    $responses = self::_withHeaders(
                        $responses + [
                            '429' => [
                                'description' => _('Too many requests: the '
                                    . 'caller is over a rate limit '
                                    . '(`rate_limit.exceeded`), or its IP '
                                    . 'address and credential had too many '
                                    . 'failed sign-ins '
                                    . '(`rate_limit.auth_failures`). Retry '
                                    . 'after the Retry-After header.')
                            ]
                        ],
                        '429',
                        ['Retry-After', 'RateLimit', 'RateLimit-Policy']
                    );
                }
                foreach ($responses as $status => $response) {
                    if ((int)$status < 400) {
                        continue;
                    }
                    // The token endpoint's 400 and 401 are the RFC 6749
                    // error object, not a Problem (ADR 0054 D1). Its other
                    // errors are Problems and fall through.
                    if ('/oauth/token' === $path
                        && in_array((string)$status, ['400', '401'], true)
                    ) {
                        continue;
                    }
                    $schema = $ref;
                    $inline = $response['content']['application/json']['schema'] ?? null;
                    if (is_array($inline)
                        && !isset($inline['$ref'])
                        && array_diff(
                            array_keys((array)($inline['properties'] ?? [])),
                            ['error', 'title']
                        )
                    ) {
                        $schema = ['allOf' => [$ref, $inline]];
                    }
                    $responses[$status]['content'] = [
                        'application/json' => ['schema' => $schema],
                        'application/problem+json' => ['schema' => $schema]
                    ];
                }
                $paths[$path][$verb]['responses'] = $responses;
            }
        }

        return $paths;
    }

    /**
     * The body of an error response: Problem, under both media types.
     *
     * @return array
     */
    private static function _problemContent()
    {
        $schema = ['schema' => ['$ref' => '#/components/schemas/Problem']];

        return [
            'application/json' => $schema,
            'application/problem+json' => $schema
        ];
    }

    /**
     * Every entity schema, plus the shared list envelope.
     *
     * @param bool $forDisplay Whether Swagger UI renders the v1 document.
     *
     * @return array
     */
    private static function _schemas(bool $forDisplay)
    {
        $schemas = [
            'ListEnvelope' => self::_listEnvelopeSchema(),
            'BulkEditIds' => self::_bulkEditIdsSchema(),
            'TaskRequest' => self::_taskRequestSchema(),
            'NamesRequest' => self::_namesRequestSchema(),
            'ValueList' => self::_valueListSchema(),
            'Problem' => self::_problemSchema(),
            'ProblemFieldError' => [
                'type' => 'object',
                'description' => _('One field a request failed on.'),
                'properties' => [
                    'field' => ['type' => 'string'],
                    'code' => ['type' => 'string'],
                    'message' => ['type' => 'string']
                ]
            ],
            // The name every client generated before the problem document
            // keeps compiling against (ADR 0049 section 8). Also said in the
            // description, because not every tool reads `deprecated` here.
            'Error' => [
                'deprecated' => true,
                'description' => _('The old name of Problem. Use Problem.'),
                'allOf' => [['$ref' => '#/components/schemas/Problem']]
            ]
        ];
        if (self::$_v1) {
            // The same body as TaskRequest. The name stays for the clients
            // that were generated from it.
            $schemas['HostTaskRequest'] = self::_taskRequestSchema();
            // The RFC 6749 section 5.2 error object of the token endpoint:
            // the one error body that is not a Problem (ADR 0054 D1).
            $schemas['OAuthError'] = [
                'type' => 'object',
                'description' => _('An OAuth 2.0 error (RFC 6749 section '
                    . '5.2). Only the token endpoint sends it.'),
                'required' => ['error'],
                'properties' => [
                    'error' => [
                        'type' => 'string',
                        'enum' => [
                            'invalid_request', 'invalid_client',
                            'invalid_grant', 'unauthorized_client',
                            'unsupported_grant_type', 'invalid_scope'
                        ]
                    ],
                    'error_description' => ['type' => 'string']
                ]
            ];
            if (!$forDisplay) {
                // These schemas are used only by the OpenAPI 3.1 webhooks.
                $schemas += self::_webhookEventSchemas();
            }
            // Scorecard row 13: names and unisearch answer typed values on
            // v1 only. The unversioned document keeps ValueList and a bare
            // object. Written 3.0 style; _to31() converts `nullable`.
            $schemas['NamedId'] = [
                'type' => 'object',
                'description' => _('An id and a name.'),
                'required' => ['id', 'name'],
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'name' => ['type' => 'string', 'nullable' => true]
                ]
            ];
            $schemas['NamedIdList'] = [
                'type' => 'object',
                'description' => _('An unpaged list of ids and names.'),
                'required' => ['data'],
                'properties' => [
                    'data' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/NamedId']
                    ]
                ]
            ];
            $schemas['UnisearchResult'] = [
                'type' => 'object',
                'description' => _('Matches grouped by class. Each other '
                    . 'key is a class name that holds its matching rows. A '
                    . 'key that a plugin adds with the API_UNISEARCH_RESULTS '
                    . 'hook is not described here.'),
                'properties' => [
                    '_query' => ['type' => 'string'],
                    '_lang' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'string']
                    ],
                    '_results' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'integer']
                    ]
                ],
                'additionalProperties' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/NamedId']
                ]
            ];
        }
        // The webhook routes are fixed, not a class in $validClasses, so
        // their schemas are not in the entity loop below.
        $schemas += self::_webhookSchemas();
        foreach (self::_documentedClasses() as $class) {
            $entity = self::_entitySchema($class);
            if (null === $entity) {
                continue;
            }
            $schemas[self::schemaName($class)] = $entity;
            // Every class with an entity also answers list, search and
            // active, and all three return the same page shape. Registered
            // beside the entity so the pair cannot drift apart.
            $ref = '#/components/schemas/' . self::schemaName($class);
            $pageRef = self::pageRef($ref);
            $page = substr($pageRef, strrpos($pageRef, '/') + 1);
            $schemas[$page] = self::_pageSchema($ref);
            // Likewise the join body: same field set as the entity, plus the
            // ids to apply it to. Registered here for the same reason.
            $joinRef = self::joinRef($ref);
            $join = substr($joinRef, strrpos($joinRef, '/') + 1);
            $schemas[$join] = self::_joinSchema($ref);
            // The update body: the entity without its `required` list, built
            // from the entity just registered so the two cannot drift.
            $updateRef = self::updateRef($ref);
            $update = substr($updateRef, strrpos($updateRef, '/') + 1);
            $schemas[$update] = $entity;
            unset($schemas[$update]['required']);
        }
        return $schemas;
    }

    /**
     * The schema component name for a route class.
     *
     * @param string $class The lowercase route class name.
     *
     * @return string
     */
    public static function schemaName($class)
    {
        return self::className($class);
    }

    /**
     * The schema and tag name of a route class.
     *
     * A core class is ucfirst() of its route name: `tasklog` is `Tasklog`,
     * `usergroupmember` is `Usergroupmember`. That is what every released
     * 1.6 and 1.7 server publishes, because the reflection meant to give the
     * declared casing (`TaskLog`) stopped resolving core names when the
     * global aliases went (ADR 0013). Generated clients are built on the
     * published names, so they stay; a rename is a contract change (#2691).
     *
     * A plugin class is the same: its bare name never resolved either,
     * since plugins are namespaced (`Oidcusergrant`, not `OIDCUserGrant`).
     *
     * No reflection at all: reflecting a bare core name reached the
     * autoloader, which logged a "no longer aliased" line per class on every
     * document request, and reflecting a qualified name would rename the
     * published schemas.
     *
     * @param string $class The lowercase route class name.
     *
     * @return string
     */
    public static function className($class)
    {
        return ucfirst((string)$class);
    }

    /**
     * One class's entity schema, built by joining $databaseFields against
     * the shipped column manifest.
     *
     * A property with no manifest entry still appears, typed as a plain
     * string: the field is real and settable, we simply have no type source
     * for it. Omitting it would understate the API; guessing a type would
     * misstate it.
     *
     * @param string $class The lowercase route class name.
     *
     * @return array|null
     */
    private static function _entitySchema($class)
    {
        $vars = self::_classVars($class);
        if (null === $vars) {
            return null;
        }
        $fields = array_diff_key((array)$vars['databaseFields'], RouteFieldPolicy::INTERNAL_FIELDS[$class] ?? []);
        if (count($fields) < 1) {
            return null;
        }
        $table = isset($vars['databaseTable']) ? (string)$vars['databaseTable'] : '';
        $ignore = isset($vars['databaseFieldsToIgnore'])
            ? (array)$vars['databaseFieldsToIgnore']
            : [];
        $required = isset($vars['databaseFieldsRequired'])
            ? array_values((array)$vars['databaseFieldsRequired'])
            : [];
        // Required on a create, with a 0 or a null that says "none". In the
        // order of the fields: the unversioned document is frozen.
        if (isset(RouteFieldPolicy::EXPLICIT_NONE[$class])) {
            $required = array_values(array_intersect(
                array_keys($fields),
                array_merge($required, RouteFieldPolicy::EXPLICIT_NONE[$class])
            ));
        }
        $sensitive = self::_sensitiveFields($class);
        // Read through Route for the same reason the sensitive tiers are:
        // a plugin declares its own via API_SERVER_OWNED_FIELDS.
        $serverOwned = array_map(
            'strtolower',
            (array)Route::serverOwnedFields($class)
        );

        $properties = [];
        foreach ($fields as $property => $column) {
            // GH-1953: columnType() answers from the core manifest and, for
            // a table the manifest does not carry (every plugin table), from
            // the server catalog. Reading the manifest here directly typed
            // every plugin column `string`.
            $type = (string)self::columnType($table, $column);
            $schema = '' !== $type
                ? self::_columnSchema($type)
                : ['type' => 'string'];
            $schema['x-fog-column'] = $column;
            // A sealed column grew to TEXT, but a client still sends the
            // plain value: keep the limit the narrow column had (#3156).
            if (!isset($schema['maxLength'])
                && StoredSecret::plainLimit($table, $column) > 0
            ) {
                $schema['maxLength'] = StoredSecret::plainLimit($table, $column);
            }
            if ('' === $type) {
                $schema['description'] = _('No type information available for this column.');
            }
            if ('id' === $property) {
                $schema['readOnly'] = true;
            }
            // GH-1953: $databaseFieldsToIgnore means "not settable", not
            // "not returned" -- createdBy and createdTime come back on about
            // 30 classes. Documented readOnly instead of dropped.
            if (in_array($property, $ignore, true)) {
                $schema['readOnly'] = true;
                $schema['description'] = _(
                    'Set by the server when the object is created. '
                    . 'Returned by the API but not settable.'
                );
            }
            if (in_array(strtolower($property), $sensitive['always'], true)) {
                $schema['x-fog-sensitive'] = 'always';
                // writeOnly, not readOnly: a client sends these on create
                // and update, and the server never returns them.
                $schema['writeOnly'] = true;
                $schema['description'] = _('Never returned by the API.');
            } elseif (in_array(strtolower($property), $sensitive['list'], true)) {
                $schema['x-fog-sensitive'] = 'list';
                $schema['description'] = _(
                    'Omitted from list responses; returned only on a single GET by id.'
                );
            }
            // Server-maintained fields answer 400 to a write that would
            // change them, so documenting them as settable would document
            // a request the router refuses. readOnly rather than omitted:
            // several are still RETURNED, and a client may legitimately
            // send one back unchanged.
            if (in_array(strtolower($property), $serverOwned, true)) {
                $schema['x-fog-server-owned'] = true;
                $schema['readOnly'] = true;
                // A field in both tiers (Host.token, User.token) is
                // readOnly only; the two flags cannot both hold.
                unset($schema['writeOnly']);
                $schema['description'] = _(
                    'Maintained by the server. It may be sent back unchanged, '
                    . 'but a request that would change it is refused.'
                );
            }
            $schema = self::_applyModelConstraint($class, $property, $schema);
            $schema = self::_applyReference($vars, $property, $schema);
            $properties[$property] = $schema;
        }
        $shape = self::_getterShape($class);
        foreach ($shape['retype'] as $property => $override) {
            if (isset($properties[$property])) {
                unset(
                    $properties[$property]['type'],
                    $properties[$property]['nullable'],
                    $properties[$property]['maxLength']
                );
                $properties[$property] = $override + $properties[$property];
            }
        }
        $properties += $shape['fields'];
        // #3535: who may set it, which the column does not say.
        if ('multicastsession' === $class && isset($properties['siteID'])) {
            $properties['siteID']['description'] = _(
                'The site of the session, null for all sites. Only a host of '
                . 'that site, or of no site, may join. A create may name it; '
                . 'an edit cannot change it. A user who is limited to sites '
                . 'may name one of their own. Without it, a create takes their '
                . 'only site, and is refused (400) when they have several or '
                . 'none. A limited user never makes a session of all sites.'
            );
        }
        // #3571: the column can hold another image.
        if ('task' === $class && isset($properties['imageID'])) {
            $properties['imageID']['description'] = _(
                'The image that was deployed, also when it uses the WIM file '
                . 'of another image.'
            );
        }
        if (in_array($class, Route::SITE_CREATE_CLASSES, true)) {
            $properties['siteID'] = self::_newObjectSiteSchema();
        }
        $properties += self::_listOnlyColumns($fields);
        // #3392: a create also requires each NOT NULL reference. v1 lists
        // it. The unversioned document is frozen and takes no new `required`
        // entry, so the field says it there.
        $references = Route::createReferenceFields($class, $vars);
        if (self::$_v1) {
            $required = array_values(
                array_unique(array_merge($required, $references))
            );
        } else {
            foreach (array_diff($references, $required) as $property) {
                $properties[$property]['description'] = trim(
                    ($properties[$property]['description'] ?? '')
                    . ' ' . _('A create must send this field.')
                );
            }
        }
        // additionalProperties is stated rather than left to the default.
        //
        // The default is already true -- an object schema that says nothing
        // permits extra properties -- so this loosens nothing and changes no
        // validator's verdict. What it changes is code generation: most
        // generators emit a catch-all bag ONLY when the keyword is explicitly
        // present, and silently drop, or refuse, unknown keys when it is
        // absent. openapi-generator's PowerShell models are the sharp case;
        // without this they throw on the first key they were not told about.
        //
        // Declaring the computed fields above fixes the 80 this document can
        // enumerate. It cannot enumerate the rest: a plugin contributes its
        // own classes and its own joined fields at runtime, and a client
        // generated from a pinned snapshot meets fields added after it was
        // generated. Both are normal here, so tolerating unknown keys is the
        // correct standing behavior for a FOG response, not a workaround.
        $out = [
            'type' => 'object',
            'x-fog-table' => $table,
            'properties' => $properties,
            'additionalProperties' => true
        ];
        $required = array_values(
            array_filter(
                $required,
                function ($r) use ($properties) {
                    return isset($properties[$r]);
                }
            )
        );
        if (count($required) > 0) {
            $out['required'] = $required;
        }
        $additional = isset($vars['additionalFields'])
            ? array_values(
                array_diff((array)$vars['additionalFields'], $shape['drop'])
            )
            : [];
        if (count($additional) > 0) {
            $out['description'] = sprintf(
                _(
                    // translators: %s is a comma separated list of field names.
                    'Responses may carry computed fields that are not columns '
                    . 'and are not settable through the generic create/edit '
                    . 'path: %s.'
                ),
                implode(', ', $additional)
            );
            $note = self::_additionalFieldsNote($class);
            if ('' !== $note) {
                $out['description'] .= ' ' . $note;
            }
            // And say it in the schema, not only in the sentence.
            //
            // The sentence above is accurate and stays -- it carries the
            // "not settable through create/edit" nuance that no keyword
            // expresses. But a generated client cannot read English. Every
            // generator builds its deserializer from `properties`, so a
            // field named only in a description is a field the generated
            // model does not have: AutoRest copies this very sentence into
            // a doc comment and then emits a model that reads none of the
            // fields it names, and openapi-generator's PowerShell models
            // THROW on the undeclared key rather than ignoring it. Either
            // way `GET /host/1` loses macs, imagename, groups and the rest
            // -- 80 fields across 24 classes.
            //
            // readOnly is the precise keyword: OpenAPI defines it as "MAY
            // be sent in a response and MUST NOT be sent in a request",
            // which is exactly what a computed field is, and it keeps these
            // out of the request bodies that $ref this same schema.
            //
            // No `type`. An empty schema means "any type", which is honest:
            // these are computed in Route::getter() rather than derived
            // from a column, so there is no type source to read. macs is an
            // array, imagename a string, inventory an object. Asserting a
            // type here would be a guess, and a wrong guess is worse for a
            // generated client than no assertion at all.
            foreach ($additional as $field) {
                if (isset($properties[$field])) {
                    // Already a real column; the column definition wins.
                    continue;
                }
                $properties[$field] = [
                    'readOnly' => true,
                    'x-fog-computed' => true,
                    'description' => _(
                        'Computed field. Returned by the API but not a '
                        . 'column, and not settable.'
                    )
                ];
            }
            $out['properties'] = $properties;
        }
        return $out;
    }
    /**
     * The schema of `conditions` of a hardware model rule (#3828), for the
     * documents of every API version.
     *
     * @param string $removes how a client keeps and removes the conditions.
     *                        The versions do not agree on a null.
     *
     * @return array
     */
    public static function ruleConditions($removes)
    {
        return [
            'type' => 'array',
            'nullable' => true,
            'maxItems' => HardwareModelMatcher::MAX_CONDITIONS - 1,
            'items' => [
                'type' => 'object',
                'properties' => [
                    'source' => [
                        'type' => 'string',
                        'description' => 'As `source` of the rule.',
                    ],
                    'mode' => [
                        'type' => 'string',
                        'description' => 'As `mode` of the rule.',
                    ],
                    'pattern' => [
                        'type' => 'string',
                        'description' => 'As `pattern` of the rule.',
                    ],
                ],
                'required' => ['source', 'mode', 'pattern'],
                'additionalProperties' => false,
            ],
            'description' => 'The conditions of the rule after the first one. `source`, `mode` and '
                . '`pattern` are the first. The rule matches when all of them match. null is a rule '
                . 'with one condition. A client that reads only `source`, `mode` and `pattern` sees '
                . 'the first condition only. FOG sorts the conditions, so the first one can be '
                . 'another than the one sent as the first. To change one of them when somebody '
                . 'else can edit the rule too, use If-Match, or send all four fields with an empty list '
                . 'for no other condition. '
                . 'The same condition twice, more than '
                . HardwareModelMatcher::MAX_CONDITIONS . ' conditions, and an entry with another '
                . 'key are refused with a 400. ' . $removes . ' The answer is null too when the '
                . 'stored conditions cannot be read. Such a rule matches no machine.',
        ];
    }
    /**
     * The schema of `captureFacts` of an image (#4032), for the documents of
     * every API version. RouteRead::_captureFacts() makes the value.
     *
     * @param bool $v2 Whether it is for v2. A list has the field there. A
     *                 request sends the value back, so an unknown property is
     *                 refused, and V2OpenAPI opens the answers.
     *
     * @return array
     */
    public static function captureFacts($v2 = false)
    {
        // Every property is always there.
        $object = static function (array $properties) use ($v2) {
            return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)]
                + ($v2 ? ['additionalProperties' => false] : []);
        };
        $words = static function (array $known) {
            return 'One of: ' . implode(', ', $known) . '. A newer server can answer another word, so a '
                . 'client must accept a word it does not know.';
        };
        $number = ['type' => 'integer', 'minimum' => 1];
        $size = $number + ['nullable' => true, 'description' => 'The size in bytes. null is not known.'];
        $partition = [
            'number' => $number + ['description' => 'The number of the partition.'],
            'size' => $size,
            'fs' => [
                'type' => 'string',
                'nullable' => true,
                'description' => 'The file system, for example ntfs. The list of words is open, so a client '
                    . 'must accept a word it does not know. null is not known.',
            ],
            'encryption' => [
                'type' => 'string',
                'description' => 'The encryption that the capture found. ' . $words(CaptureFacts::ENCRYPTION),
            ],
            'method' => [
                'type' => 'string',
                'nullable' => true,
                'description' => 'How the capture stored the partition: used blocks only, raw, mixed (LVM with '
                    . 'some volumes raw), or the UUID only (swap). ' . $words(CaptureFacts::METHODS)
                    . ' null is not known.',
            ],
            'reason' => [
                'type' => 'string',
                'description' => 'Why the capture used this method, or an empty string. The computer that was '
                    . 'captured supplied this text. It is not trusted: escape it before you show it.',
            ],
            'resize' => [
                'type' => 'boolean',
                'nullable' => true,
                'description' => 'Whether a deploy can resize the partition. null is not known.',
            ],
            'encrypted' => [
                'type' => 'boolean',
                'nullable' => true,
                'description' => 'Whether the stored data is encrypted. null is not known.',
            ],
        ];
        $disk = [
            'number' => $number + ['description' => 'The number of the disk.'],
            'size' => $size,
            'partitions' => ['type' => 'array', 'items' => $object($partition)],
        ];

        return $object([
            'known' => [
                'type' => 'boolean',
                'description' => 'Whether the server has the facts of the current files of the image. It is '
                    . 'false for a WIM image.',
            ],
            'disks' => [
                'type' => 'array',
                'items' => $object($disk),
                'description' => 'The disks that were captured. Empty when `known` is false.',
            ],
        ]) + [
            'readOnly' => true,
            'description' => ($v2 ? '' : 'Returned on a single GET only. ')
                . 'What the last capture stored for each disk and partition. The computer that was captured supplied the facts, so use them for display only.',
        ];
    }
    /**
     * What Route::getter() changes on a single GET, beyond the columns.
     *
     * GH-1953. getter() merges extras over the row for a few classes, and
     * the document described the row alone:
     *
     *   - tasktype adds nine flags derived from its id and kernel args;
     *   - multicastsession keeps `image` as an id in a list but returns the
     *     embedded Image object under that key on a single GET, adds
     *     `imageID`, and drops `imagename`, which is never sent.
     *
     * Kept beside the document rather than derived, because getter() builds
     * these inline and there is nothing to reflect. Route.php's `case`
     * arms are the source; change one and change this.
     *
     * @param string $class The lowercase route class name.
     *
     * @return array drop (additional fields never sent), retype (column
     *               overrides), fields (extra properties)
     */
    private static function _getterShape($class)
    {
        $shape = ['drop' => [], 'retype' => [], 'fields' => []];
        $single = _('Returned on a single GET only.');
        // Keys that Route::getter() and the list grid add and that no model
        // declares. The contract walk (tests/openapi-contract-v1.test.php)
        // closes every v1 object, so an undeclared key fails it. No `type`,
        // as for the model's own computed fields: they are built inline and
        // there is no type source to read.
        $extras = [
            'filedeletequeue' => ['taskstateicon', 'taskstatename'],
            'group' => ['members', 'grants', 'grants_list', 'hostcount'],
            'history' => ['summary'],
            // `sitescope`: the pinned scope's name, from the host grid (#2959).
            'host' => ['image', 'archname', 'macs', 'pingstatuscode', 'pingstatustext', 'sbstatecode', 'sbenrollfresh', 'groups_list', 'primac_vendor', 'sitescope'],
            'image' => ['imagetypename', 'imageparttypename', 'archname', 'osname', 'storagegroupname'],
            'inventory' => ['hostname', 'memory'],
            'macaddressassociation' => ['mac_vendor'],
            'plugin' => ['hash'],
            'pxemenuoptions' => ['regMenuText', 'networks'],
            'scheduledtask' => ['group', 'host', 'tasktype', 'runtime', 'starttime', 'taskTypeName'],
            'storagenode' => ['storagegroupName', 'clientload'],
            'site' => ['hostcount', 'usercount', 'groupcount', 'usergroupcount'],
            'snapin' => ['storagegroupname'],
            'snapintask' => ['hostID', 'hostname', 'hostLink', 'taskstateicon', 'taskstatename', 'snapinname', 'diff', 'host'],
            'storagegroup' => ['masternode', 'totalclients', 'totalsupportedclients'],
            'tasklog' => ['statename', 'summary'],
            'usertracking' => ['summary'],
        ];
        foreach ($extras[$class] ?? [] as $field) {
            $shape['fields'][$field] = [
                'readOnly' => true,
                'x-fog-computed' => true,
                'description' => _(
                    'Computed field. Returned by the API but not a column, '
                    . 'and not settable.'
                )
            ];
        }
        // ?expand adds <token>_total and <token>_truncated beside each to-many
        // token (see _expandNote()). Both are described, so a v1 response
        // that carries them is still inside the closed object.
        foreach (Route::relationMap($class) as $token => $rel) {
            if (empty($rel['many'])) {
                continue;
            }
            $shape['fields'][$token . '_total'] = [
                'type' => 'integer',
                'readOnly' => true,
                'x-fog-computed' => true,
                'description' => sprintf(
                    _('With ?expand=%s: how many %s the object has.'),
                    $token,
                    $token
                )
            ];
            $shape['fields'][$token . '_truncated'] = [
                'type' => 'boolean',
                'readOnly' => true,
                'x-fog-computed' => true,
                'description' => sprintf(
                    _('With ?expand=%s: true when the array holds fewer than all of them.'),
                    $token
                )
            ];
        }
        // The list grid replaces these columns with display text. The column
        // type (a varchar(20), a char(1)) does not describe it.
        if ('host' === $class) {
            $shape['retype']['pingstatus'] = [
                'type' => 'string',
                'nullable' => true,
                'description' => _(
                    'The ping state. A list row carries an HTML badge here.'
                )
            ];
        }
        if ('hardwaremodelrule' === $class) {
            $shape['retype']['conditions'] = self::ruleConditions(
                'An edit that leaves the field out or sends null keeps them. An empty list removes them.'
            );
        }
        if ('image' === $class) {
            $shape['fields']['captureFacts'] = ['x-fog-computed' => true] + self::captureFacts();
            $shape['fields']['storagePoolID'] = [
                'type' => 'integer',
                'nullable' => true,
                'x-fog-computed' => true,
                'description' => $single . ' ' . _(
                    'The storage pool of the image on the master node of its primary storage group. '
                    . 'null is the default pool. A create can name a pool of that node, or let FOG '
                    . 'choose one with automaticStoragePool. An edit can only send the value that the '
                    . 'image has. POST /image/{id}/pools/move moves an image to another pool.'
                )
            ];
            $shape['fields']['automaticStoragePool'] = [
                'type' => 'boolean',
                'writeOnly' => true,
                'description' => _(
                    'Optional. Only a create reads it, and no response has it. true lets FOG choose the '
                    . 'storage pool one time, when the image is created. FOG takes the pool with the most '
                    . 'free space above its minimum. It looks at the master node of the primary storage '
                    . 'group. Do not send it with a storagePoolID. An edit takes only false, which changes '
                    . 'nothing.'
                )
            ];
        }
        if ('scheduledtask' === $class) {
            $shape['retype']['isActive'] = [
                'type' => 'string',
                'nullable' => true,
                'description' => _(
                    'Whether the task is active. A list row carries "Yes" or '
                    . '"No".'
                )
            ];
        }
        if ('tasktype' === $class) {
            foreach ([
                'isSnapinTasking',
                'isSnapinTask',
                'isImagingTask',
                'isCapture',
                'isDeploy',
                'isInitNeeded',
                'isMulticast',
                'isDebug'
            ] as $flag) {
                $shape['fields'][$flag] = [
                    'type' => 'boolean',
                    'readOnly' => true,
                    'x-fog-computed' => true,
                    'description' => $single
                ];
            }
            $shape['fields']['initIDs'] = [
                'type' => 'array',
                'items' => ['type' => 'integer'],
                'readOnly' => true,
                'x-fog-computed' => true,
                'description' => $single . ' ' . _(
                    'The task type ids that need an init image.'
                )
            ];
        }
        if ('multicastsession' === $class) {
            $shape['drop'] = ['imagename'];
            // msImage is a longtext column, so the server sends the id as a
            // string, '' when the session has no image. One shape for both
            // keys, so they cannot drift apart.
            $idString = ['type' => 'string', 'pattern' => '^[0-9]*$'];
            $imageChoice = [
                $idString,
                ['$ref' => '#/components/schemas/' . self::schemaName('image')]
            ];
            if (!self::$_v1) {
                // The frozen single GET of a session with no image embeds an
                // Image with every field null, not the empty string. The id
                // being null is what tells it from a real Image, so exactly
                // one arm still holds.
                $imageChoice[] = [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'nullable' => true, 'enum' => [null]]
                    ],
                    'description' => _(
                        'An image with every field null: the session has no image.'
                    )
                ];
            }
            $shape['retype']['image'] = [
                'oneOf' => $imageChoice,
                'description' => _(
                    'The image id as a string in a list, an empty string when '
                    . 'the session has none. A single GET of a session that '
                    . 'has an image replaces it with the embedded image '
                    . 'object; the id is then in imageID.'
                )
            ];
            $shape['fields']['imageID'] = $idString + [
                'readOnly' => true,
                'x-fog-computed' => true,
                'description' => $single . ' ' . _(
                    'The image id as a string, an empty string when the '
                    . 'session has none.'
                )
            ];
        }
        return $shape;
    }

    /**
     * The keys a list row carries that the model does not declare.
     *
     * GH-1953. Route::_gridColumns() adds DT_RowId for the id, `mainlink`
     * (an HTML anchor) for the name, and one `<node>Link` anchor beside each
     * foreign key it knows how to link. A single GET has none of them, so
     * they are marked list-only. The set is what the grid builds today; a
     * plugin can remove columns, and additionalProperties stays true.
     *
     * @param array $fields The model's databaseFields.
     *
     * @return array
     */
    private static function _listOnlyColumns(array $fields)
    {
        $note = _('List rows only; absent from a single GET.');
        $out = [];
        $add = function ($name, $desc) use (&$out, $note) {
            $out[$name] = [
                'type' => 'string',
                'readOnly' => true,
                'x-fog-list-only' => true,
                'description' => $desc . ' ' . $note
            ];
        };
        // v1 rows carry no DT_RowId (ADR 0050 section 9).
        if (isset($fields['id']) && !self::$_v1) {
            $add('DT_RowId', _('The id as "row_<id>", for DataTables.'));
        }
        if (isset($fields['name'])) {
            $add('mainlink', _('An HTML anchor to the object: "Name - (id)".'));
        }
        $links = [];
        foreach (Route::ENTITY_LINK_COLUMNS as $field => $spec) {
            $links[$field] = $spec[0];
        }
        $links['hostID'] = 'host';
        $links['image'] = 'image';
        $links['imageID'] = 'image';
        foreach ($links as $field => $node) {
            if (isset($fields[$field])) {
                $add(
                    $node . 'Link',
                    _('An HTML anchor to the related object.')
                );
            }
        }
        return $out;
    }

    /**
     * Marks a column that holds another class's id as pointing at it.
     *
     * `Image.osID` is emitted as a plain integer with a column name. Nothing
     * in the document says it holds an `os` id, so a client generated from
     * it cannot offer completion for the parameter, cannot validate one, and
     * cannot follow the relationship. Every consumer that wants any of that
     * has to hand-maintain a list of which column points where -- which is a
     * copy of something the server already knows, kept somewhere it will go
     * stale.
     *
     * The model declares it. Each one carries
     * $databaseFieldClassRelationships, e.g. image.class.php:
     *
     *     'OS' => ['id', 'osID', 'os']
     *              ^^^^  ^^^^^^  ^^^^
     *              their  my      the joined property the route exposes
     *              key    column
     *
     * so the second element is the column to mark and the key is the class
     * it points at. Derived, like everything else here.
     *
     * Emitted as an object rather than a bare class name because the target
     * key is part of the fact: it is `id` everywhere today, and the map is
     * where that is stated, so reading it beats assuming it.
     *
     * A relationship whose class is not in this document is SKIPPED. Not
     * every model relation is an exposed route -- and a reference pointing
     * at a schema the reader cannot resolve is worse than no reference,
     * exactly as a dangling $ref is.
     *
     * @param array  $vars     The reflected class metadata.
     * @param string $property The property being described.
     * @param array  $schema   The schema built so far.
     *
     * @return array
     */
    private static function _applyReference($vars, $property, array $schema)
    {
        if (!isset($vars['databaseFieldClassRelationships'])) {
            return $schema;
        }
        $rels = (array)$vars['databaseFieldClassRelationships'];
        foreach ($rels as $target => $spec) {
            $spec = (array)$spec;
            if (count($spec) < 2) {
                continue;
            }
            $mine = strtolower((string)$spec[1]);
            if ($mine !== strtolower((string)$property)) {
                continue;
            }
            // The map holds both directions, and only one of them is a
            // foreign key on THIS row:
            //
            //   'OS' => ['id', 'osID', 'os']
            //       their id  <- my osID          outbound, a real FK
            //   'MACAddressAssociation' => ['hostID', 'id', 'primac']
            //       their hostID <- my id         inbound, one-to-many
            //
            // Without this the inbound half marks `id` -- the primary key,
            // readOnly in every schema here -- as referencing whichever
            // class happens to point back at it, which is both wrong and
            // useless: nothing completes a primary key from its children.
            if ('id' === strtolower((string)$property)) {
                continue;
            }
            $targetClass = strtolower((string)$target);
            if (!in_array($targetClass, self::_documentedClasses(), true)) {
                continue;
            }
            $schema['x-fog-references'] = [
                'class' => $targetClass,
                'field' => (string)$spec[0]
            ];
            break;
        }
        return $schema;
    }

    /**
     * What the generic additionalFields sentence above cannot know.
     *
     * "Responses MAY carry" is derived from the model and is true as far as
     * it goes, but for a class whose computed fields are opt-in it says
     * nothing about how to ask for them -- and a client generated from this
     * document would look for a field that is simply not in the payload.
     *
     * Deliberately a short hand-kept list, for the same reason
     * _applyModelConstraint() is one: the condition lives in Route::getter(),
     * not in anything schema-expected.php or the model can be read for.
     *
     * @param string $class The lowercase route class name.
     *
     * @return string A sentence to append, or '' for nothing to add.
     */
    private static function _additionalFieldsNote($class)
    {
        switch (strtolower((string)$class)) {
            case 'storagenode':
                return _(
                    'images and snapinfiles are opt-in: each is an outbound '
                    . 'request to the node itself, so they are returned only '
                    . 'for expand=images, expand=snapinfiles or expand=all. '
                    . 'logfiles is not returned by this route at all.'
                );
        }
        return '';
    }

    /**
     * Constraints the model enforces that the column type does not carry.
     *
     * Every other property here is derived, which is the point of this class.
     * These cannot be: they live in a model's own save() rather than in the
     * column definition, so commons/schema-expected.php has no idea they
     * exist and a document built from it alone overstates what the server
     * accepts.
     *
     * The gap is not academic. hostName is varchar(16), so the derived schema
     * says maxLength 16 -- but Host::save() calls isHostnameSafe() first,
     * which is /^[\w!@#$%^()\-\'{}\.~]{1,15}$/, and a 16 character name is
     * refused. The refusal surfaces as a 406 through RouteProblem::caught(), so a
     * client generated from the document sends something the document said
     * was fine and gets an error that names no field.
     *
     * Deliberately a short, hand-kept list rather than an attempt to infer
     * these. Inferring them would mean reading arbitrary PHP in save(); the
     * honest thing is to name the ones we know and let the rest be described
     * by their column, which is what the rest of this class already does.
     *
     * Keyed lowercase on class then property.
     *
     * @param string $class    The lowercase route class name.
     * @param string $property The model property name.
     * @param array  $schema   The schema derived so far.
     *
     * @return array
     */
    private static function _applyModelConstraint($class, $property, array $schema)
    {
        $constraints = [
            'host' => [
                'name' => [
                    'maxLength' => 15,
                    'pattern' => '^[A-Za-z0-9_!@#$%^()\\-\'{}.~]{1,15}$',
                    'description' => 'Enforced by Host::isHostnameSafe(), which is '
                        . 'stricter than the column: at most 15 characters, and only '
                        . 'letters, digits, underscore and ! @ # $ % ^ ( ) - \' { } . ~ '
                        . 'A name that fails this is refused by Host::save() with a 406.'
                ],
                // Hardware models (#2651, ADR 0056).
                'hardwaremodelid' => [
                    'description' => 'The id of the hardware model of the '
                        . 'host, or null. Inventory sets it for a host '
                        . 'whose hardwareModelManual is 0. A value that '
                        . 'names no model is refused with a 400. Changing '
                        . 'it without sending hardwareModelManual in the '
                        . 'same request sets hardwareModelManual to 1.'
                ],
                'hardwaremodelmanual' => [
                    'description' => 'Whether a person chose the model of '
                        . 'the host (1) or inventory chooses it (0). A host '
                        . 'with 1 keeps its model, or no model, whatever '
                        . 'inventory reports. Send hardwareModelID as an '
                        . 'empty string and hardwareModelManual 0 to return '
                        . 'a host to automatic. A JSON null is ignored, as '
                        . 'it is for every field of a PUT.'
                ],
                // The site scope pin of a host (#2959).
                'sitescopeid' => [
                    'description' => 'The id of the network scope whose '
                        . 'site nodes serve this host, or null (use the '
                        . "host's address). A value naming no scope is "
                        . "refused with 400. Send '' or 0 to clear; a JSON "
                        . 'null is ignored.'
                ]
            ],
            // The firmware policy of a hardware model (#2651, ADR 0057). The
            // column is a plain varchar, so the enum is the only place the
            // document can name the values the model accepts.
            'hardwaremodel' => [
                'firmwarepolicy' => [
                    'enum' => FirmwareApproval::POLICIES,
                    'description' => 'The firmware policy of the model. It '
                        . 'only tightens. A host gets the stricter of this '
                        . 'value and the FOG_FIRMWARE_APPROVAL setting, '
                        . 'compared as off, then required, then none. An '
                        . 'empty string uses the setting. none lets the '
                        . 'host take inventory and flashes nothing. A '
                        . 'value that is looser than the setting has no '
                        . 'effect while the setting is stricter. An '
                        . 'excluded release is never allowed. Any other '
                        . 'value is refused with a 400. Changing the value '
                        . 'needs the firmware.approve permission as well as '
                        . 'hardwaremodel.edit (or .create); without it the '
                        . 'write is refused with a 403.'
                ],
                // Shut down after deploy (#3584). The column gives the type.
                'shutdown' => [
                    'description' => 'Shut down after deploy. It applies to '
                        . 'Deploy by Hardware Model on the boot menu only, '
                        . 'not to the tasks of registered hosts. A value '
                        . 'other than on or off is refused with a 400.'
                ],
                // Use the network driver of iPXE (#4477), typed the same way.
                'ipxedriver' => [
                    'description' => 'Use the network driver of iPXE. The '
                        . 'boot menu loads ipxe.efi before it goes on, for a '
                        . 'computer whose screen stays black after init.xz at '
                        . 'a network boot. UEFI computers only. It applies to '
                        . 'registered and unregistered computers of the '
                        . 'model. A value other than on or off is refused '
                        . 'with a 400.'
                ]
            ],
            // The imaging engine of an image (#3029). The column is a plain
            // varchar, so the enum is the only place the document can name
            // the values the model accepts. Not readOnly: create takes it.
            'image' => [
                'engine' => [
                    'enum' => [ImagingEngine::PARTCLONE, ImagingEngine::WIM],
                    'default' => ImagingEngine::PARTCLONE,
                    'description' => 'The imaging engine of the image: '
                        . 'partclone or wim. It is set when the image is '
                        . 'created. A PUT that names a different engine is '
                        . 'refused with a 400. POST /image/{id}/engine '
                        . 'changes it. An image with data needs `deleteData` '
                        . 'in that request, which deletes the data first. '
                        . 'Any other value is refused with a 400. An image '
                        . 'created without it uses partclone. A wim image '
                        . 'is captured and deployed through WinPE. A task '
                        . 'for it that is made through the API is only a '
                        . 'unicast deploy or capture of a registered host, '
                        . 'with no firmware-first step; any other one is '
                        . 'refused with a 400. An unregistered computer '
                        . 'deploys it from the boot menu, with a login or a '
                        . 'boot PIN.'
                ],
                // The same plain varchar (#3384).
                'wimcompress' => [
                    'enum' => ImagingEngine::WIM_COMPRESS_LEVELS,
                    'default' => ImagingEngine::WIM_COMPRESS_DEFAULT,
                    'description' => 'The compression level of a WIM '
                        . 'capture: none, fast (XPRESS) or max (LZX). Any '
                        . 'other value is refused with a 400. An image '
                        . 'created without it uses max. The next capture '
                        . 'uses a changed value. A partclone image ignores '
                        . 'it.'
                ],
                'wimrecovery' => [
                    'description' => 'Whether a WIM deploy makes a recovery '
                        . 'partition with WinRE. Off by default. A partclone '
                        . 'image ignores it.'
                ],
                'wimfaststartupoff' => [
                    'description' => 'Whether a deploy turns Fast Startup off '
                        . 'in the deployed Windows. Off by default: the '
                        . 'deploy then does not change that setting. It '
                        . 'applies to both engines; the name keeps `wim` for '
                        . 'compatibility. The deploy of a partclone image '
                        . 'sends FOS the kernel argument `faststartupoff=1`, '
                        . 'and a FOS that does not know it ignores it. A wim '
                        . 'image sends `wimfaststartupoff` to WinPE.'
                ],
                'cleanbootentries' => [
                    'enum' => ImagingEngine::CLEAN_BOOT_ENTRIES,
                    'description' => 'UEFI boot entry cleanup after a full '
                        . 'deploy. 0 is off (the default). 1 removes entries '
                        . 'whose partition this deploy removed or whose boot '
                        . 'file is missing from the disk. 2 also removes '
                        . 'known OS entries whose partition is on no connected '
                        . 'disk, including a disk unplugged during the deploy. '
                        . 'A WIM image and a partial image deploy ignore it.'
                ],
                // Route::$serverOwnedFields marks both readOnly (#3574).
                'wimindex' => [
                    'description' => 'The index of the WIM file that a '
                        . 'deploy applies. Read-only: an import '
                        . '(`POST /image/{id}/wim`) sets it. A FOG capture '
                        . 'has index 1.'
                ],
                'wimappliedbytes' => [
                    'description' => 'The size on the disk of the imported '
                        . 'index, in bytes. Read-only: an import '
                        . '(`POST /image/{id}/wim`) sets it. 0 means that '
                        . 'the image has no imported WIM file.'
                ],
                // Read-only too, and refused as a filter and a sort (#3571).
                'wimsourceid' => [
                    'description' => 'The id of the image that holds the WIM '
                        . 'file of this image. Read-only: '
                        . '`POST /image/{id}/wim/editions` sets it. null '
                        . 'means that this image has its own files, or that '
                        . 'the other image is outside your sites.'
                ],
                // Read-only too (#3690).
                'datastate' => [
                    'description' => 'Whether the image waits for data. '
                        . 'Read-only. 0: normal. 1: the imaging engine was '
                        . 'changed, and no capture, WIM import or remote pull '
                        . 'is complete since then. A deploy is refused. 2: '
                        . 'FOG deletes the files of this image and then '
                        . 'changes its engine. No deploy and no capture can '
                        . 'run. Any other value: the image cannot be used '
                        . 'now.'
                ]
            ],
            'imageassociation' => [
                'newest' => [
                    'description' => 'Whether this storage group holds the '
                        . 'newest copy of the image. While that copy still '
                        . 'moves there, the answer is the number 2.'
                ],
            ],
            'task' => [
                'diskselect' => [
                    'description' => 'Whether the person at the client '
                        . 'chooses the disk of a deploy. On always asks. '
                        . 'The number 2 asks only when more than one disk '
                        . 'fits, and the answer is then that number.'
                ],
            ],
            // Hardware models (#2651, ADR 0056). source and mode are plain
            // strings in the column, so the enum is the only place the
            // document can name the values the model accepts.
            'hardwaremodelrule' => [
                // `conditions` is in _getterShape(): the answer is no text.
                'manufacturerid' => [
                    'description' => 'The manufacturer whose machines the '
                        . 'rule matches. null is any manufacturer: the rule '
                        . 'then applies to every machine. To ask for it, a '
                        . 'create sends 0 or null. A create that leaves the field out or '
                        . 'sends an empty string is refused with a '
                        . (self::$_v1 ? '422' : '400') . '. An edit sends 0: '
                        . 'it ignores a null and keeps the stored value.'
                ],
                'source' => [
                    'enum' => HardwareModelMatcher::SOURCES,
                    'description' => 'The inventory string that the pattern '
                        . 'of the first condition is compared with. sysserial is the serial number and '
                        . 'caseasset is the asset tag. The list is open: a '
                        . 'later release can add a value, so a client must '
                        . 'accept a value it does not know.'
                ],
                'mode' => [
                    'enum' => ['exact', 'prefix', 'suffix', 'contains'],
                    'description' => 'How the pattern of the first '
                        . 'condition is compared. The '
                        . 'comparison is literal: a %, an _ or a * in the '
                        . 'pattern is an ordinary character. No mode beats '
                        . 'another: order decides.'
                ],
                'pattern' => [
                    'description' => 'The pattern of the first condition. '
                        . 'The server stores it '
                        . 'trimmed, with each run of white space as one '
                        . 'space and the ASCII letters in upper case. The '
                        . 'comparison ignores case. A prefix, suffix or '
                        . 'contains pattern needs at least 4 characters '
                        . 'after that, and a shorter one is refused with a '
                        . '400.'
                ],
                'order' => [
                    'minimum' => 1,
                    'maximum' => 2147483647,
                    'description' => 'The place of the rule in the one list '
                        . 'of the rules of all models. FOG tries the rules '
                        . 'from 1 up and stops at the first match. A write '
                        . 'puts the rule at that place, and the rules from '
                        . 'there on move down. A number past the end is the '
                        . 'end. A create without it adds the rule at the end. '
                        . 'null is a rule without a number: it stands after '
                        . 'every rule that has one.'
                ]
            ],
            'certificate' => [
                'der' => [
                    'description' => 'The certificate: one CA certificate as '
                        . 'PEM text, or as DER in base64. The server answers '
                        . 'DER in base64. A create must send it, and an edit '
                        . 'cannot change it. Refused with a 400: a private '
                        . 'key, more than one certificate, a certificate '
                        . 'that has ended, one larger than 16 KiB, and one '
                        . 'that is no CA and that another CA signed. A '
                        . 'certificate that the server already has is a 409.'
                ]
            ],
            'hardwaremanufactureralias' => [
                'alias' => [
                    'description' => 'Another spelling of the manufacturer '
                        . 'name. The server stores it trimmed, with each run '
                        . 'of white space as one space and the ASCII letters '
                        . 'in upper case.'
                ]
            ],
            // Not readOnly: the schema is shared by create and update, and the
            // counter IS settable on create. RegProfile::save() leaves it out
            // of the write for a stored profile, so a PUT answers 200 and
            // ignores it; the description is the only place that can say so.
            'regprofile' => [
                'nextnumber' => [
                    'description' => 'Settable when the profile is created. '
                        . 'A PUT that sends it is accepted but the value is '
                        . 'ignored: the counter moves only by registration or '
                        . 'from the profile page.'
                ],
                'managemenu' => [
                    'description' => 'When 1 (the default), the profile keeps '
                        . 'one iPXE boot menu entry, named fog.reg.<slug>, '
                        . 'and each save of the profile updates it. Setting '
                        . 'it to 0 deletes that entry.'
                ],
                'menuid' => [
                    'description' => 'The id of the iPXE boot menu entry the '
                        . 'profile owns, or null. The server maintains it: a '
                        . 'PUT or a create that sends it is accepted but the '
                        . 'value is ignored.'
                ],
                'shutdown' => [
                    'description' => 'Shutdown after deployment. The computer '
                        . 'powers off when the deploy task that this profile '
                        . 'makes is complete. It has no effect when deploy is '
                        . 'off. The host and its later tasks do not change.'
                ]
            ],
            // The column is a varchar, so its type names no values (#3697).
            'scheduledtask' => [
                'isgrouptask' => [
                    'enum' => ['0', '1'],
                    'description' => 'What hostID names: a group (1) or a '
                        . 'host (0). A write also takes true, yes, y and on '
                        . 'for 1, and false, no, n, off and an empty string '
                        . 'for 0, in any letter case. A create without it '
                        . 'stores 0. Any other value answers 400 '
                        . '`validation.invalid` (422 on /api/v1).'
                ]
            ]
        ];

        $c = strtolower($class);
        $p = strtolower($property);
        if (!isset($constraints[$c][$p])) {
            return $schema;
        }
        foreach ($constraints[$c][$p] as $key => $value) {
            if ('description' === $key) {
                // Keep whatever the sensitive/server-owned passes already said
                // rather than replacing it; both are worth knowing.
                $schema[$key] = isset($schema[$key])
                    ? $schema[$key] . ' ' . _($value)
                    : _($value);
                continue;
            }
            $schema[$key] = $value;
        }
        return $schema;
    }

    /**
     * The two tiers of sensitive field for a class, lowercased.
     *
     * Read through Route so plugin contributions via API_SENSITIVE_FIELDS
     * are included, for the same reason the class list is read live.
     *
     * @param string $class The lowercase route class name.
     *
     * @return array
     */
    private static function _sensitiveFields($class)
    {
        // Both tiers are keyed by classname, and the map is built once per
        // request behind its own cache, so calling it per class is cheap.
        $map = (array)Route::sensitiveFieldMap();
        return [
            'list' => array_map(
                'strtolower',
                (array)($map['fields'][$class] ?? [])
            ),
            'always' => array_map(
                'strtolower',
                (array)($map['always'][$class] ?? [])
            )
        ];
    }

    /**
     * The paged list envelope every list and search response is wrapped in.
     *
     * Field meanings that are not obvious from the name, and that a client
     * gets wrong at its peril:
     *
     * - recordsFiltered and recordsTotal are computed over the rows the
     *   CALLER may see. A site-restricted user's counts describe their own
     *   scope, not the server's contents. Both are real totals for them --
     *   they used to be a page-sized floor, because the boundary was applied
     *   to the rows after the database had already chosen the page.
     * - truncated is set only when the server imposed its own MAX_ROWS cap,
     *   which never happens once a caller sends explicit start/length.
     *
     * Which is why nextUrl is the only reliable "is there more" signal, and
     * why it is called out here rather than left to be discovered.
     *
     * @return array
     */
    private static function _listEnvelopeSchema()
    {
        if (self::$_v1) {
            // V1Shape::envelope(): no draw, counts, DT_RowId or _lang.
            return [
                'type' => 'object',
                'description' => _(
                    'Paged list envelope. Follow links.next until it is null '
                    . 'to read every row.'
                ),
                'properties' => [
                    'data' => ['type' => 'array', 'items' => ['type' => 'object']],
                    'page' => [
                        'type' => 'object',
                        'properties' => [
                            'start' => [
                                'type' => 'integer',
                                'nullable' => true,
                                'description' => _(
                                    'The offset of the first row. Null in '
                                    . 'cursor mode.'
                                )
                            ],
                            'length' => ['type' => 'integer', 'nullable' => true],
                            'returned' => [
                                'type' => 'integer',
                                'description' => _('Rows in this page.')
                            ]
                        ]
                    ],
                    'links' => [
                        'type' => 'object',
                        'properties' => [
                            'next' => [
                                'type' => 'string',
                                'nullable' => true,
                                'description' => _(
                                    'Null when this is the last page.'
                                )
                            ],
                            'prev' => [
                                'type' => 'string',
                                'nullable' => true,
                                'description' => _(
                                    'Null when this is the first page.'
                                )
                            ]
                        ]
                    ]
                ]
            ];
        }
        return [
            'type' => 'object',
            'description' => implode(' ', [
                'Paged list envelope.',
                'Follow nextUrl until it is null to read every row --',
                'that is the only dependable end-of-data signal.'
            ]),
            'properties' => [
                'draw' => ['type' => 'integer'],
                'recordsTotal' => [
                    'type' => 'integer',
                    'description' => _(
                        'Total rows the caller may see, unfiltered. For a '
                        . 'site-restricted user this is the total within their '
                        . 'sites, not the server total.'
                    )
                ],
                'recordsFiltered' => [
                    'type' => 'integer',
                    'description' => _(
                        'Rows matching the filter, within what the caller may '
                        . 'see. A real total, including for site-restricted '
                        . 'users.'
                    )
                ],
                'recordsReturned' => [
                    'type' => 'integer',
                    'description' => _('Rows in this page.')
                ],
                'truncated' => [
                    'type' => 'boolean',
                    'description' => _(
                        'True only when the server capped an unbounded request at '
                        . 'MAX_ROWS. Never set when the caller sent start/length.'
                    )
                ],
                '_lang' => ['type' => 'string'],
                // GH-1953: sent on every list and undocumented.
                '_unadjustednote' => [
                    'type' => 'string',
                    'description' => _(
                        'A tooltip for the web UI. Always "" on an API '
                        . 'request; ignore it.'
                    )
                ],
                '_searchtypes' => [
                    'type' => 'object',
                    'description' => _(
                        'How each column may be filtered, keyed by the column '
                        . 'name: "date", "num", "string", or false where the '
                        . 'column may not be searched at all. Derived from the '
                        . 'column type on the server, so it is answerable '
                        . 'without reading any rows.'
                    ),
                    'additionalProperties' => self::_oneOfTypes(
                        ['string', 'boolean']
                    )
                ],
                'data' => ['type' => 'array', 'items' => ['type' => 'object']],
                'firstUrl' => ['type' => 'string', 'nullable' => true],
                'prevUrl' => ['type' => 'string', 'nullable' => true],
                'nextUrl' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => _('Null when this is the last page.')
                ],
                'lastUrl' => ['type' => 'string', 'nullable' => true],
                'nextCursor' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => _(
                        'Present only when the request sent cursor. The '
                        . 'cursor of the next page, or null on the last page.'
                    )
                ],
                'prevCursor' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => _(
                        'Present only when the request sent cursor. The '
                        . 'cursor of the previous page, or null on the first '
                        . 'page.'
                    )
                ]
            ]
        ];
    }

    /**
     * Every path in the document.
     *
     * @return array
     */
    private static function _paths()
    {
        $paths = self::_fixedPaths();
        // #3216: /unisearch?q= is the canonical search. /search is an alias
        // of both forms, and the path form is itself deprecated.
        foreach (['get', 'post'] as $verb) {
            if (isset($paths['/unisearch'][$verb])) {
                $paths['/unisearch'][$verb] = self::_withAliases(
                    $paths['/unisearch'][$verb],
                    ['/search']
                );
            }
            if (isset($paths['/unisearch/{item}'][$verb])) {
                $paths['/unisearch/{item}'][$verb]['deprecated'] = true;
                $paths['/unisearch/{item}'][$verb] = self::_withAliases(
                    $paths['/unisearch/{item}'][$verb],
                    ['/search/{item}', '/search/{item}/{limit}', '/unisearch/{item}/{limit}']
                );
            }
        }
        if (self::$_v1) {
            // Enrollment administration is available on both REST prefixes.
            // Agent tokens keep their unversioned format and paths.
            foreach (['/agent/tokens', '/agent/token', '/agent/token/{id}'] as $agentPath) {
                unset($paths[$agentPath]);
            }
        } else {
            // The token endpoint is /api/v1 only (ADR 0054 D1): the router
            // answers 404 for /fog/oauth/token, so this document does not
            // list it.
            unset($paths['/oauth/token']);
            // The metrics are /api/v1 only too (ADR 0067 D1).
            unset($paths['/system/metrics']);
        }
        $tasking = array_map('strtolower', (array)Route::$validTaskingClasses);
        $active = array_map('strtolower', (array)Route::$validActiveTasks);
        foreach (self::_documentedClasses() as $class) {
            foreach (self::_classPaths($class, $tasking, $active) as $path => $item) {
                $paths[$path] = isset($paths[$path])
                    ? array_merge($paths[$path], $item)
                    : $item;
            }
        }
        ksort($paths);
        return $paths;
    }

    /**
     * The per-class operations.
     *
     * Path aliases are collapsed to one documented spelling. The router
     * accepts /{class}/list and /{class}/all for a list, /create and /new
     * for a create, /update and /edit for an update, /delete and /remove for
     * a delete; documenting all of them would treble the path count and
     * teach nobody anything, so the bare form is described and the aliases
     * are noted in prose.
     *
     * Optional trailing filter segments ({whereItems}, {getField}) are
     * likewise described rather than expanded into extra paths -- OpenAPI
     * has no optional path segment, so each one would otherwise double the
     * operations it appears on.
     *
     * @param string $class   The lowercase route class name.
     * @param array  $tasking Classes accepting task/cancel.
     * @param array  $active  Classes exposing a current/active list.
     *
     * @return array
     */
    private static function _classPaths($class, array $tasking, array $active)
    {
        $ref = '#/components/schemas/' . self::schemaName($class);
        $paths = [];
        // Route::$readOnlyClasses keeps the four write verbs off some
        // classes, so the document has to drop the same four or it
        // advertises operations that answer 404. Generated from the same
        // list the router expands, not a second copy of it.
        $writable = in_array(
            $class,
            array_map('strtolower', (array)Route::writableClasses()),
            true
        );
        // A class that declared itself read-and-delete-only
        // (API_CLASS_POLICY) keeps delete but not create, update or join.
        // The router answers those 405, so they are left out here too.
        $createEdit = in_array(
            $class,
            array_map('strtolower', (array)Route::createEditClasses()),
            true
        );

        $paths['/' . $class] = [
            'get' => self::_op(
                $class,
                'list',
                sprintf(_('List %s'), $class),
                self::_expandNote($class)
                . _('Also reachable as /list and /all. Filter with ?filter= or '
                    . 'the trailing path segment; both take '
                    . 'field=value pairs joined with &. See the filter '
                    . 'parameter for the encoding.'),
                self::_listResponse($ref)
                + self::_errorResponse('400', self::_listBadRequest())
                + self::_errorResponse('422', self::_listUnprocessable()),
                self::_listParameters($class)
            ),
        ];
        // v1: the generic create of a task or a host directory row answers
        // 405 (it could never succeed), so the document offers no `post`
        // there. The note says why.
        $createRefused = self::$_v1 && in_array($class, ['task', 'hostdirectory'], true);
        if ($createRefused) {
            $paths['/' . $class]['get']['description'] .= self::_createRefusedNote($class);
        }
        if ($createEdit && !$createRefused) {
            $paths['/' . $class]['post'] = self::_op(
                $class,
                'create',
                sprintf(_('Create a %s'), $class),
                _('Also reachable as /create and /new.') . self::_writeRuleNote($class),
                self::_createdResponse($ref)
                + self::_errorResponse(
                    '400',
                    self::_createBadRequest($class) . self::_idempotencyKeyInvalid()
                    . (self::$_v1 ? '' : self::_createRefusedNote($class))
                )
                + ('image' === $class ? self::_errorResponse('404', _('`storage_pool.not_found`: no such storage '
                    . 'group, no such storage pool on the master node of the group, or the caller cannot see that node.'))
                    : self::_hiddenPlaceResponse($class))
                + self::_errorResponse(
                    '409',
                    self::_nameTaken() . self::_duplicateResource()
                    . self::_macOwned($class)
                    . self::_nodeAddressTaken($class)
                    . self::_nodeStoreShared($class)
                    . ('image' === $class ? ' ' . _('`storage_pool.conflict`: the storage pool is turned off, '
                        . 'or the storage group has no master node. With automaticStoragePool: no storage pool can '
                        . 'take the image now, or the storage node or its pools changed before the save.') : '')
                    . self::_idempotencyInProgress()
                )
                // The refused classes (task, hostdirectory) never reach here
                // on v1: they answer 405 and have no POST in the document.
                + self::_errorResponse('422', self::_idempotencyKeyReused())
                + self::_errorResponse('503', self::_idempotencyStoreUnavailable()),
                [['$ref' => '#/components/parameters/IdempotencyKey']],
                self::_entityBody($ref)
            );
        }

        $paths['/' . $class . '/{id}'] = [
            'parameters' => [self::_idParameter()],
            'get' => self::_op(
                $class,
                'indiv',
                sprintf(_('Get one %s by id'), $class),
                self::_expandNote($class)
                . _('Fields withheld from list responses are returned here. '
                    . 'The ETag header names this version of the object; '
                    . 'send it back in If-Match on a PUT or a DELETE.'),
                self::_withHeaders(
                    self::_entityResponse($ref),
                    '200',
                    ['ETag']
                ) + self::_notModifiedResponse(),
                array_merge(
                    [
                        ['$ref' => '#/components/parameters/IfNoneMatch'],
                        ['$ref' => '#/components/parameters/fields']
                    ],
                    count(Route::relationMap($class)) > 0
                        ? [['$ref' => '#/components/parameters/expand']]
                        : []
                )
            ),
        ];
        if ($writable) {
            if ($createEdit) {
                // PATCH and PUT are one route on one handler (ADR 0050
                // section 9): the same permission, schemas and responses.
                // Only the operationId differs. PUT keeps the route's own, Update.
                foreach (['put' => '', 'patch' => 'Patch'] as $verb => $action) {
                    $paths['/' . $class . '/{id}'][$verb] = self::_op(
                        $class,
                        'update',
                        sprintf(_('Update a %s'), $class),
                        _('Also reachable as /update and /edit. Send only the fields '
                            . 'being changed. On 1.x PUT is also a partial update. '
                            . 'That is a known deviation from RFC 9110, and PATCH '
                            . 'is the verb to use for it.') . self::_writeRuleNote($class)
                            . self::_lastAdminNote($class),
                        self::_withHeaders(
                            self::_withDeprecationHeaders(self::_entityResponse($ref)),
                            '200',
                            ['ETag']
                        )
                        + self::_errorResponse('400', self::_editBadRequest($class))
                        + self::_storageNodeMoveResponse($class)
                        + self::_hiddenPlaceResponse($class)
                        + self::_errorResponse(
                            '409',
                            self::_nameTaken() . self::_macOwned($class, true)
                            . self::_nodeAddressTaken($class)
                            . self::_nodeStoreShared($class)
                            . self::_stateEnded($class)
                            . self::_wimPathInUse($class)
                            // Image::save() refuses it (#3128).
                            . ('image' === $class ? ' ' . _('Another `path` answers this too while FOG moves the files of the image to another storage pool, and nothing is written.') : '')
                            . self::_adminCheckBusy($class)
                            . self::_duplicateUpdate()
                        )
                        + self::_preconditionResponses(),
                        [['$ref' => '#/components/parameters/IfMatch']],
                        self::_entityBody(self::updateRef($ref)),
                        $action
                    );
                }
            }
            $paths['/' . $class . '/{id}']['delete'] = self::_op(
                $class,
                'delete',
                sprintf(_('Delete a %s'), $class),
                _('Also reachable as /delete and /remove. A success answers '
                    . '200 with no object or message; the body is a '
                    . 'placeholder to ignore.')
                . ('site' === $class ? ' ' . _('Only a caller with full access can delete the last site '
                    . 'that is not the catch-all. Otherwise the answer is 403 and nothing is deleted.') : '')
                // assertAdminRemainsAfterDelete() refuses these (#3719).
                . (in_array($class, Authorization::ADMIN_GUARD_CLASSES, true) ? ' ' . _('A delete that would leave no administrator, or none who can sign in to the web interface, '
                    . 'answers 406, or 422 on `/api/v1`, and nothing is deleted.') : '')
                . ('user' === $class ? ' ' . _('The same answer protects the last administrator who can sign in without an identity provider.') : '')
                // Image::assertNoneChanging() refuses it (#3643).
                . ('image' === $class ? ' ' . _('While FOG changes the imaging engine of the image (`dataState` is 2), the answer is 409 and nothing is deleted.') : '')
                // Image::assertNoneMoving() refuses it (#3128).
                . ('image' === $class ? ' ' . _('While FOG moves the files of the image to another storage pool, the answer is 409 and nothing is deleted.') : '')
                . self::_takesAwayNote($class),
                self::_emptyResponse() + self::_conflictResponse(
                    _('Another record still refers to this one and the '
                        . 'database refused the delete. The message names '
                        . 'what is holding it; retry once that is reassigned '
                        . 'or removed.')
                    . (in_array($class, ['image', 'snapin'], true) ? ' ' . _('Also the answer when protected is set on the object. '
                        . 'Nothing is deleted.') : '')
                    // StoragePaths::releaseNodePools() refuses it (#3128).
                    . ('storagenode' === $class ? ' ' . _('Also the answer while an active capture writes to a storage pool of the node. '
                        . 'Nothing is deleted.') : '')
                    // StoragePools::assertGroupsDeletable() refuses it (#4165).
                    . ('storagegroup' === $class ? ' ' . _('Also the answer when an image or a snapin would go to the default storage group, '
                        . 'and the caller cannot see that group or its master node. Nothing is deleted.') : '')
                )
                // The delete of an image or a snapin moves nothing.
                + ('id' === (RouteEntityWrite::PLACED[$class][1] ?? 'id') ? [] : self::_hiddenPlaceResponse($class))
                + self::_preconditionResponses(),
                [['$ref' => '#/components/parameters/IfMatch']]
            );
        }

        // Route::search() cannot answer for every class, so the document
        // must not offer it for every class. See _isSearchable().
        if (self::_isSearchable($class)) {
            $paths['/' . $class . '/search/{item}'] = [
                'parameters' => [
                    [
                        'name' => 'item',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                        'description' => _('Text to match against the id and name. A few '
                            . 'classes match more: host also on MAC, storagenode '
                            . 'on node hostname, setting on value and category.')
                    ]
                ],
                'get' => self::_op(
                    $class,
                    'search',
                    sprintf(_('Search %s'), $class),
                    _('Matches the term against the class name field. '
                        . 'Returns the same envelope as a list. Takes no '
                        . 'filter -- the match is the whole query.'),
                    self::_listResponse($ref),
                    self::_pageParameters($class)
                )
            ];
        }

        $paths['/' . $class . '/count'] = [
            'get' => self::_op(
                $class,
                'count',
                sprintf(_('Count %s'), $class),
                _('Accepts the same optional filter as a list. Reports the '
                    . 'true filtered total and ignores paging.'),
                [
                    '200' => [
                        'description' => _('The count.'),
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'total' => ['type' => 'integer']
                                    ]
                                ]
                            ]
                        ]
                    ]
                ],
                self::_filterParameters()
            )
        ];

        $paths['/' . $class . '/names'] = [
            'get' => self::_op(
                $class,
                'names',
                sprintf(_('Id and name pairs for %s'), $class),
                _('Unpaged and uncapped -- the cheap way to enumerate a large '
                    . 'table. Accepts an optional filter.'),
                self::_namesResponse(),
                self::_filterParameters()
            )
        ];

        $paths['/' . $class . '/ids'] = [
            'get' => self::_op(
                $class,
                'ids',
                sprintf(_('Ids for %s'), $class),
                _('Unpaged and uncapped. Accepts an optional filter and an '
                    . 'optional trailing field name to return instead of the '
                    . 'id.')
                . ('setting' === $class
                    ? ' ' . _('When the value field is selected, rows whose '
                        . 'setting holds a credential are left out of the '
                        . 'answer. A value filter is refused.')
                    : '')
                . (self::$_v1
                    ? ' ' . _('Each value is typed by its column, as on a '
                        . 'list.')
                    : ''),
                self::_rawArrayResponse(),
                self::_filterParameters()
            )
        ];

        // Export and import (#2279). Not the generic CRUD shape, and only the
        // classes whose management page has Import/Export: the router answers
        // 404 for the rest, so the document must not offer them. The list is
        // Route::IMPORT_EXPORT_CLASSES, the one the router reads.
        if (in_array($class, Route::IMPORT_EXPORT_CLASSES, true)) {
            $paths['/' . $class . '/export'] = [
                'get' => self::_op(
                    $class,
                    'classexport',
                    sprintf(_('Export every %s as a fog-export document'), $class),
                    _('The document "JSON (All)" writes on the Export page, '
                        . 'with no search applied: the same columns, foreign '
                        . 'keys by name, the associations column, and the '
                        . 'same export hook. The body is the document itself, '
                        . 'not the usual envelope. It never includes a '
                        . 'password hash. Only the rows the caller\'s site '
                        . 'scope allows, as the list. Up to 10,000 rows: '
                        . '"truncated" is true, and the X-FOG-Truncated '
                        . 'header is 1, when more exist. POST it back to '
                        . '/import on this or another server.'),
                    [
                        '200' => [
                            'description' => _('The fog-export document.'),
                            'headers' => [
                                'X-FOG-Truncated' => [
                                    'description' => _('1 when the row cap '
                                        . 'cut the export short. Absent '
                                        . 'otherwise.'),
                                    'schema' => ['type' => 'string']
                                ]
                            ],
                            'content' => [
                                'application/json' => [
                                    'schema' => self::_exportDocumentSchema()
                                ]
                            ]
                        ]
                    ] + (in_array($class, ['host', 'group'], true)
                        ? ['404' => ['description' => _('No group has the name in group.')]]
                        : []),
                    in_array($class, ['host', 'group'], true)
                        ? [[
                            'name' => 'group',
                            'in' => 'query',
                            'required' => false,
                            'description' => 'host' === $class
                                ? _('A host group name. Only the hosts in that group.')
                                : _('A host group name. Only that group.'),
                            'schema' => ['type' => 'string']
                        ]]
                        : []
                )
            ];
            $paths['/' . $class . '/import'] = [
                'post' => self::_op(
                    $class,
                    'classimport',
                    sprintf(_('Import %s from a fog-export document or a CSV'), $class),
                    _('Does what the Import page does: a row that is already '
                        . 'on the server is reported and skipped, and the '
                        . 'rest are created. A JSON body is a fog-export '
                        . 'document (or a list of row objects). A CSV body '
                        . 'finds its header row by itself. The format is '
                        . 'read from the Content-Type header, and sniffed '
                        . 'for any other type. A success answers 202 with '
                        . '"msg", or "warning" when a row had a problem, and '
                        . 'a "title". The iPXE menu import is all or '
                        . 'nothing.'),
                    [
                        '202' => [
                            'description' => _('Imported. A "warning" in place '
                                . 'of "msg" lists the rows that had a '
                                . 'problem.'),
                            'content' => [
                                'application/json' => [
                                    'schema' => self::_importResultSchema()
                                ]
                            ]
                        ],
                        '400' => [
                            'description' => _('The body is empty, is not '
                                . 'readable, or is a document for another '
                                . 'class. The message says which.'),
                            'content' => [
                                'application/json' => [
                                    'schema' => self::_importErrorSchema()
                                ]
                            ]
                        ],
                        '403' => [
                            'description' => _('A host import by a caller '
                                . 'without full access, when a row names the '
                                . 'catch-all or a site the caller does not '
                                . 'belong to. Nothing is imported.'),
                            'content' => [
                                'application/json' => [
                                    'schema' => self::_importErrorSchema()
                                ]
                            ]
                        ],
                        '500' => [
                            'description' => _('The import failed on the '
                                . 'server.'),
                            'content' => [
                                'application/json' => [
                                    'schema' => self::_importErrorSchema()
                                ]
                            ]
                        ]
                    ],
                    [],
                    [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => self::_exportDocumentSchema(['maxItems' => RouteImportExport::MAX_IMPORT_ROWS])
                            ],
                            'text/csv' => [
                                'schema' => [
                                    'type' => 'string',
                                    'description' => sprintf(_('At most %d rows, without the header row.'), RouteImportExport::MAX_IMPORT_ROWS)
                                ]
                            ]
                        ]
                    ]
                )
            ];
        }

        if ($createEdit) {
            // Route::joining() does two unrelated things depending on the
            // method, and the document described neither of them correctly:
            // it called PUT an update-or-insert keyed on the name, which is
            // what POST does, and it left POST out entirely.
            //
            // The cost of getting this one wrong is higher than for most
            // operations. A caller who believes the old summary sends an
            // object without ids, gets a 202 back, and nothing happens --
            // success on the wire and no effect on the server.
            $paths['/' . $class . '/join'] = [
                'put' => self::_op(
                    $class,
                    'joinupdate',
                    sprintf(_('Bulk edit %s'), $class),
                    _('Applies one set of field values to every object named '
                        . 'in ids. Fields left out of the body keep their '
                        . 'current value on each object, so this edits rather '
                        . 'than replaces. It never creates anything, and it '
                        . 'matches on nothing but the ids given: a body with '
                        . 'no ids matches nothing and succeeds without '
                        . 'changing anything.') . self::_writeRuleNote($class)
                        . self::_lastAdminNote($class),
                    self::_acceptedResponse()
                    + self::_errorResponse(
                        '400',
                        self::_bodyNotObject() . ' ' . _('Or ids holds an id '
                            . 'that is not a whole number, such as "%". '
                            . 'Nothing is read or written.')
                        . self::_badReferenceNote($class)
                        . self::_storageNodeMoveNote($class)
                        . self::_replicationAddressNote($class)
                        . self::_imagePoolMoveNote($class)
                        . self::_protectedCaptureNote($class)
                    )
                    + self::_storageNodeMoveResponse($class)
                    + self::_errorResponse(
                        '409',
                        ('host' === $class ? self::_macOwnedJoin() . ' ' : '')
                        . ltrim(self::_nodeAddressTaken($class) . ' ')
                        . ltrim(self::_nodeStoreShared($class) . ' ')
                        . ltrim(self::_stateEnded($class) . ' ')
                        . ltrim(self::_adminCheckBusy($class) . ' ')
                        . ltrim(self::_duplicateUpdate(true))
                    ),
                    [],
                    self::_bulkEditBody($ref)
                )
            ];
            // POST is group only. Route::joining() answers 400 for every other
            // class, so advertising it on all of them would send callers at an
            // endpoint that refuses them.
            if ('group' === $class) {
                $paths['/' . $class . '/join']['post'] = self::_op(
                    $class,
                    'join',
                    sprintf(_('Get or create %s by name'), $class),
                    _('Takes a list of names and returns an id for each: the '
                        . 'existing object where the name is already taken, a '
                        . 'newly created one otherwise. That pattern is often '
                        . 'called an upsert -- update or insert -- and because '
                        . 'the object may not exist yet it matches on the name '
                        . 'rather than on an id. Safe to send repeatedly: the '
                        . 'same names give the same ids back and no duplicates '
                        . 'are made. Group only; every other class answers '
                        . '400.'),
                    self::_idsResponse()
                    + self::_errorResponse(
                        self::$_v1 ? '422' : '400',
                        self::_joinHostsInvalid() . ' '
                        . self::_joinNamesInvalid() . ' '
                        . _('Also answered when one of these names no object: '
                            . 'hosts.')
                    )
                    + self::_errorResponse(
                        '409',
                        ltrim(self::_duplicateResource())
                    ),
                    [],
                    self::_namesBody(),
                    'JoinByName'
                );
            }
        }

        if (in_array($class, $active, true)) {
            $paths['/' . $class . '/current'] = [
                'get' => self::_op(
                    $class,
                    'active',
                    sprintf(_('Active %s'), $class),
                    _('Also reachable as /active.'),
                    self::_listResponse($ref)
                )
            ];
        }

        // The router answers a task POST on a read-and-delete-only class 405.
        if (in_array($class, $tasking, true)
            && !in_array(
                $class,
                array_map('strtolower', (array)Route::readDeleteOnlyClasses()),
                true
            )
        ) {
            // One whole msgid for each document. The unversioned text is the
            // msgid it always had, so its translations stay.
            if (self::$_v1) {
                $taskDescription = _('Body accepts taskTypeID (required), taskName, shutdown, '
                    . 'debug, deploySnapins, snapinAbortOnFailure, '
                    . 'cancelSnapins (capture only), '
                    . 'passreset, sessionjoin, wol, firmwareFirst (Deploy '
                    . 'only), imageID (group only) '
                    . 'and conflicts (group only: "replace" cancels the '
                    . 'queued tasks of members that already have one; '
                    . 'exclude or omitted skips them; any other value '
                    . 'answers 400) '
                    . 'and splitByStorageGroup (group only, Multi-Cast: '
                    . 'true starts one session for each storage group '
                    . 'the hosts resolve to). Without it, hosts in two '
                    . 'or more storage groups create nothing and answer '
                    . '400 with the groups and their host counts in the '
                    . 'error. '
                    . 'A success answers 201 with `tasks`, one '
                    . '`{id, url}` entry for each task made. A '
                    . 'group deploy lists every task, and a '
                    . 'multicast lists the task of every host in '
                    . 'every session. `Location` names the task '
                    . 'only when exactly one was made. A snapin task on a '
                    . 'host that already holds a task converts it: that '
                    . 'answers 200 with the held task, and no `Location`, '
                    . 'because nothing was created. A request '
                    . 'that makes no task, such as a group '
                    . 'wake-up, answers 200 with an empty '
                    . '`tasks`. '
                    . 'Wake-on-lan is this route with wol set, not a route '
                    . 'of its own. The caller also needs '
                    . 'tasktype.{taskTypeID} (or tasktype.*); without it '
                    . 'the answer is 403. The generic create and update '
                    . 'routes for task and scheduledtask check the same '
                    . 'permission against the row\'s type.');
            } else {
                $taskDescription = _('Body accepts taskTypeID (required), taskName, shutdown, '
                    . 'debug, deploySnapins, snapinAbortOnFailure, '
                    . 'cancelSnapins (capture only), '
                    . 'passreset, sessionjoin, wol, firmwareFirst (Deploy '
                    . 'only), imageID (group only) '
                    . 'and conflicts (group only: "replace" cancels the '
                    . 'queued tasks of members that already have one; '
                    . 'exclude or omitted skips them; any other value '
                    . 'answers 400) '
                    . 'and splitByStorageGroup (group only, Multi-Cast: '
                    . 'true starts one session for each storage group '
                    . 'the hosts resolve to). Without it, hosts in two '
                    . 'or more storage groups create nothing and answer '
                    . '400 with the groups and their host counts in the '
                    . 'error. '
                    . 'A success answers '
                    . '200 with no body content, so read the queued task '
                    . 'from the task list. '
                    . 'Wake-on-lan is this route with wol set, not a route '
                    . 'of its own. The caller also needs '
                    . 'tasktype.{taskTypeID} (or tasktype.*); without it '
                    . 'the answer is 403. The generic create and update '
                    . 'routes for task and scheduledtask check the same '
                    . 'permission against the row\'s type.');
            }
            $paths['/' . $class . '/{id}/task'] = [
                'parameters' => [self::_idParameter()],
                'post' => self::_op(
                    $class,
                    'task',
                    sprintf(_('Queue a task against a %s'), $class),
                    $taskDescription,
                    self::_withHeaders(
                        self::_taskCreatedResponse(),
                        self::$_v1 ? '201' : '200',
                        ['Idempotent-Replayed']
                    )
                    + self::_errorResponse(
                        '400',
                        self::_bodyNotObject() . self::_idempotencyKeyInvalid()
                        . (in_array($class, ['host', 'group'], true)
                            ? ' ' . _('A capture of a protected image also '
                                . 'answers 400. Nothing was created.')
                            : '')
                    )
                    + self::_errorResponse(
                        '409',
                        ltrim(self::_idempotencyInProgress())
                    )
                    + self::_errorResponse('422', self::_idempotencyKeyReused())
                    + self::_errorResponse(
                        '503',
                        self::_idempotencyStoreUnavailable()
                        // MulticastSession::withPortLock() (#2892): only a
                        // host or a group can start a multicast.
                        . (in_array($class, ['host', 'group'], true)
                            ? ' ' . _('A multicast task also answers 503 '
                                . 'with Retry-After when another multicast '
                                . 'session held the port lock for 5 '
                                . 'seconds. Nothing was queued; try again.')
                            : '')
                    ),
                    [['$ref' => '#/components/parameters/IdempotencyKey']],
                    [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    '$ref' => '#/components/schemas/'
                                        . (self::$_v1 && 'host' === $class ? 'HostTaskRequest' : 'TaskRequest')
                                ]
                            ]
                        ]
                    ]
                )
            ];
            $paths['/' . $class . '/{id}/cancel'] = [
                'parameters' => [self::_idParameter()],
                'delete' => self::_op(
                    $class,
                    'cancel',
                    sprintf(_('Cancel a %s task'), $class),
                    // Hand-written, because the 409 is a router decision the
                    // generic emitter cannot see. Only cancel answers it, so
                    // it belongs on this operation and not in the shared
                    // _errorResponses() map every path picks up.
                    _(
                        'Only a task in a queued or in-progress state can be '
                        . 'canceled. Naming a resource whose task has already '
                        . 'finished -- Complete, Canceled or Failed -- answers '
                        . '409 rather than reporting a success it did not '
                        . 'perform. A success answers 200 with no object or '
                        . 'message.'
                    ),
                    self::_emptyResponse() + self::_conflictResponse(
                        _('The resource is not in a cancellable state.')
                    )
                )
            ];
        }

        return self::_markAliases($paths, $class);
    }

    /**
     * Names the deprecated alias spellings of a class's operations (#3216).
     *
     * The aliases are not paths here (see _classPaths()), so each canonical
     * operation lists its own in `x-fog-deprecated-aliases`, and its
     * description says they are deprecated. Route::_signalDuplicatePath()
     * keeps the same table for the headers.
     *
     * @param array  $paths The class's paths.
     * @param string $class The lowercase class name.
     *
     * @return array
     */
    private static function _markAliases(array $paths, $class)
    {
        $c = '/' . $class;
        $aliases = [
            $c => [
                'get' => [$c . '/list', $c . '/all', $c . '/list/{filter}', $c . '/all/{filter}'],
                'post' => [$c . '/create', $c . '/new'],
            ],
            $c . '/{id}' => [
                'put' => [$c . '/{id}/update', $c . '/{id}/edit'],
                'patch' => [$c . '/{id}/update', $c . '/{id}/edit'],
                'delete' => [$c . '/{id}/delete', $c . '/{id}/remove'],
            ],
            $c . '/count' => ['get' => [$c . '/count/{filter}']],
            $c . '/names' => ['get' => [$c . '/names/{filter}']],
            $c . '/current' => ['get' => [$c . '/active']],
        ];
        foreach ($aliases as $path => $verbs) {
            foreach ($verbs as $verb => $list) {
                if (!isset($paths[$path][$verb])) {
                    continue;
                }
                $paths[$path][$verb] = self::_withAliases($paths[$path][$verb], $list);
            }
        }
        return $paths;
    }

    /**
     * Adds the deprecated aliases of one operation and says so in prose.
     *
     * @param array    $op      The operation.
     * @param string[] $aliases The deprecated spellings.
     *
     * @return array
     */
    private static function _withAliases(array $op, array $aliases)
    {
        $op['x-fog-deprecated-aliases'] = $aliases;
        $op['description'] = rtrim((string)($op['description'] ?? '')) . ' '
            . _('The other spellings in x-fog-deprecated-aliases still answer, '
                . 'with a Deprecation header and a Link rel="successor-version" '
                . 'to this path. A {filter} segment is the same field=value '
                . 'string as ?filter=, sent in the path.');
        return $op;
    }

    /**
     * Assembles one operation, resolving its permission through the same
     * Authorization call the router makes when the request actually
     * arrives, so the documented requirement cannot drift from the enforced
     * one.
     *
     * @param string $class      The lowercase route class name.
     * @param string $routeName  The router's name for this route.
     * @param string $summary    One line summary.
     * @param string $desc       Longer description, may be empty.
     * @param array  $responses  Response map.
     * @param array  $parameters Extra parameters.
     * @param array  $body       Request body, if any.
     *
     * @return array
     */
    private static function _op(
        $class,
        $routeName,
        $summary,
        $desc,
        array $responses,
        array $parameters = [],
        array $body = [],
        $action = ''
    ) {
        // operationId is `Group_Action`, which is not decoration: it is the
        // convention every OpenAPI code generator reads names out of.
        //
        // AutoRest.PowerShell's configuration says it outright -- "the
        // operationId-method is the identifier that comes after the
        // underscore" -- and its verb map turns that half into a cmdlet verb
        // while the half before it becomes the noun. openapi-generator splits
        // on the same character to pick an api class and a method name.
        //
        // This document used to emit `indivHost`: one word, no separator. So
        // the group came out empty, the verb map never matched, and the
        // generator fell back to guessing a verb out of the middle of the
        // string. It warns when it does -- "Operation indiv/usertracking is
        // inferred without finding action" -- and what came out the other end
        // was Invoke-IndivHost from AutoRest and ConvertTo-FogdivHost from
        // openapi-generator, with no Get-Host anywhere in 567 operations.
        // `Host_Get` gets Get-Host from both, with no per-operation
        // configuration at all.
        //
        // The route name is NOT what changes. Route::$routes keys on it and
        // Authorization::resolveApiPermission() looks permissions up by it,
        // so it stays exactly as the router knows it; only the id derived
        // from it here is new.
        //
        // $action overrides the mapping for a route that serves two
        // operations: PUT|POST /{class}/join is registered once, under one
        // name, and the two methods do unrelated things. Everything else is
        // decided by route name in _operationAction() and _operationGroup(),
        // so no call site carries naming.
        $action = ('' !== $action)
            ? $action
            : self::_operationAction($routeName);
        $group = self::_operationGroup($routeName, $class);
        $operationId = $group . '_' . $action;
        $op = [
            // One decision, not two. The tag is the group lowercased, so a
            // fixed route that files itself under `plugin` is tagged plugin
            // as well -- the tag used to be patched onto the returned array
            // afterward, by each route that cared, because $class had to
            // stay empty for the permission lookup.
            'tags' => [strtolower($group)],
            'operationId' => $operationId,
            'summary' => $summary,
            'responses' => $responses + self::_errorResponses()
        ];
        if ('' !== $desc) {
            $op['description'] = $desc;
        }
        if (count($parameters) > 0) {
            $op['parameters'] = $parameters;
        }
        if (count($body) > 0) {
            $op['requestBody'] = $body;
        }
        $permission = self::_permission($routeName, $class);
        if (null !== $permission) {
            $op['x-fog-permission'] = $permission;
        }
        // The gate asks for more than the one permission here (#4216).
        if ('tasktype' === $class && '.view' !== substr((string)$permission, -5)) {
            $op['description'] = trim(
                $desc . ' ' . _('The caller also needs tasktype.*. A list of '
                    . 'single task types is not enough; without tasktype.* the '
                    . 'answer is 403.')
            );
        }
        // The explicit agent.* scope a scoped or client token also needs
        // (ADR 0052 D10). Additive: sessions and unscoped tokens ignore it.
        $tokenScope = Authorization::tokenScopeFor($routeName);
        if (null !== $tokenScope) {
            $op['x-fog-token-scope'] = $tokenScope;
        }
        // #3216: the dispatcher reads Idempotency-Key on these routes. A
        // marker only: _problemResponses() knows the method, adds the
        // header to the POST operation, and removes the marker from all.
        if (array_key_exists($routeName, Route::IDEMPOTENT_POST_ROUTES)) {
            $op[self::IDEMPOTENT_MARK] = true;
        }
        return $op;
    }

    /**
     * The action half of an operationId, for one router route name.
     *
     * The router's vocabulary and a code generator's are not the same, and
     * this is the one place they are reconciled. `indiv` is a perfectly good
     * name for the route that returns one row, and it is a useless name to
     * derive a cmdlet from: no generator knows the word, so all of them guess.
     * `Get` is in every generator's verb table.
     *
     * Thirteen entries cover 528 of the document's 567 operations. What they
     * produce, through AutoRest's built-in verb map and with no further
     * configuration:
     *
     *   Host_Get        Get-Host        Host_Create     New-Host
     *   Host_List       Get-Host        Host_Update     Update-Host
     *   Host_Delete     Remove-Host     Host_Search     Search-Host
     *   Host_Join       Join-Host       Host_CancelTask Stop-HostTask
     *
     * Get and List deliberately differ so that a generator can merge them
     * into one cmdlet with two parameter sets, which is what Az does and
     * what `Get-Host -Id 1` versus `Get-Host` should be.
     *
     * A route name with no entry keeps its own word, PascalCased. That is
     * the right default for the fixed routes -- `whoami` and `bandwidth`
     * describe themselves -- and it means a new route is never silently
     * mapped to something it is not.
     *
     * @param string $routeName The router's name for this route.
     *
     * @return string The action half, PascalCase.
     */
    private static function _operationAction($routeName)
    {
        $map = [
            // The generic per-class routes. 528 of 567 operations.
            'indiv' => 'Get',
            'list' => 'List',
            'create' => 'Create',
            'update' => 'Update',
            'delete' => 'Delete',
            'search' => 'Search',
            'join' => 'Join',
            // PUT /{class}/join keeps the operation id it had as 'join'.
            'joinupdate' => 'Join',
            'count' => 'Count',
            'ids' => 'ListId',
            'names' => 'ListName',
            'task' => 'CreateTask',
            'cancel' => 'CancelTask',
            'active' => 'ListActive',
            'classexport' => 'Export',
            'classimport' => 'Import',
            // The fixed routes. Their names describe the thing rather than
            // the doing -- `whoami`, `bandwidth`, `logfiles` -- so left
            // alone every one of them would land in the generator's
            // guess-a-verb path, which is the case this whole change exists
            // to remove. Leading each with a real verb is what makes the
            // warning count zero rather than sixteen.
            'status' => 'GetInfo',
            'openapi' => 'GetOpenapi',
            'openapiswaggeralias' => 'GetOpenapiAlias',
            'metrics' => 'GetMetrics',
            'whoami' => 'GetWhoami',
            'bandwidth' => 'GetBandwidth',
            'logfiles' => 'Get',
            'pendingmacs' => 'ListPendingMac',
            'kernelupdate' => 'List',
            'initrdupdate' => 'List',
            'unisearch' => 'SearchAll',
            'userprefs' => 'ListPref',
            'settingscacheview' => 'Get',
            'settingscacheflush' => 'Flush',
            'settingscacherefresh' => 'Refresh',
            'plugininstall' => 'Install',
            'snapincreatewithfile' => 'CreateWithFile',
            'uploadsnapinfiles' => 'UploadSnapinFile',
            'multicastsessionpin' => 'IssuePin',
            'imagepin' => 'IssuePin',
            'imageintegrity' => 'GetIntegrity',
            'imageverify' => 'Verify',
            'imagewim' => 'GetWim',
            'imagewimimport' => 'ImportWim',
            'imagewimedition' => 'CreateWimEdition',
            'imageengine' => 'GetEngineChange',
            'imageenginechange' => 'ChangeEngine',
            'imageengineretry' => 'RetryEngineChange',
            'imageenginecancel' => 'CancelEngineChange',
            'imagepools' => 'GetPools',
            'imagepoolmove' => 'MoveToPool',
            'imagepoolretry' => 'RetryPoolMove',
            'imagepoolcancel' => 'CancelPoolMove',
            'imagegenerations' => 'ListGenerations',
            'imagerestore' => 'RestoreGeneration',
            'imagegenerationdelete' => 'DeleteGeneration',
            'imagegenerationupdate' => 'UpdateGeneration',
            'storagepools' => 'ListPools',
            'storagepoolstate' => 'GetPoolStates',
            'storagepoolcreate' => 'CreatePool',
            'storagepoolupdate' => 'UpdatePool',
            'storagepooldelete' => 'DeletePool',
            'imagestores' => 'List',
            'imagestore' => 'Get',
            'imagestorerename' => 'Rename',
            'networkleaseimport' => 'Import',
            'bootpinrevoke' => 'Revoke',
            // The image transfer routes (ADR 0055).
            'imagetransferlist' => 'List',
            'imagetransfergrant' => 'Grant',
            'snapintransferlist' => 'List',
            'snapintransfergrant' => 'Grant',
            'printercataloglist' => 'List',
            'peerversioninformation' => 'GetVersions',
            'peerfirmwarecache' => 'GetFirmwareCache',
            'peersharedsettings' => 'GetSharedSettings',
            'agentpeerapproval' => 'Check agent enrollment approval',
            // The webhook routes. Verbs a generator knows, so Webhook_Get is
            // Get-Webhook and Webhook_Rotate is a rotate of the secret.
            'webhooklist' => 'List',
            'webhookget' => 'Get',
            'webhookcreate' => 'Create',
            'webhookupdate' => 'Update',
            'webhookdelete' => 'Delete',
            'webhookrotate' => 'Rotate',
            'webhooktest' => 'Test',
            'webhookdeliveries' => 'ListDelivery',
            'webhookredeliver' => 'Redeliver',
            // The OAuth token endpoint: Oauth_Token.
            'oauthtoken' => 'Token'
        ];
        $key = strtolower((string)$routeName);
        return isset($map[$key])
            ? $map[$key]
            : ucfirst((string)$routeName);
    }

    /**
     * The group half of an operationId, for one router route name.
     *
     * For a per-class route it is the class, which is what the reader and
     * every generator expect: `Host_Get` becomes `Get-Host`.
     *
     * A fixed route has no class -- and must not be given one, because
     * $class is what _permission() resolves against, so inventing one there
     * would change who may call the route. It gets its noun here instead.
     * Without this they would all be `System`, and the plugin installer
     * would generate as Install-SystemPlugin rather than Install-Plugin.
     *
     * The tag follows the group, so these also file themselves under the
     * right heading in a Swagger UI. That used to be patched onto the
     * finished operation by each route that cared.
     *
     * @param string $routeName The router's name for this route.
     * @param string $class     The lowercase route class name, may be empty.
     *
     * @return string The group half, PascalCase.
     */
    private static function _operationGroup($routeName, $class)
    {
        if ('' !== (string)$class) {
            return self::className($class);
        }
        $map = [
            'pendingmacs' => 'Host',
            'logfiles' => 'Logfile',
            'kernelupdate' => 'Kernel',
            'initrdupdate' => 'Initrd',
            'settingscacheview' => 'SettingsCache',
            'settingscacheflush' => 'SettingsCache',
            'settingscacherefresh' => 'SettingsCache',
            'plugininstall' => 'Plugin',
            'snapincreatewithfile' => 'Snapin',
            'uploadsnapinfiles' => 'Storagegroup',
            'multicastsessionpin' => 'Multicastsession',
            'imagepin' => 'Image',
            'imageintegrity' => 'Image',
            'imageverify' => 'Image',
            'imagewim' => 'Image',
            'imagewimimport' => 'Image',
            'imagewimedition' => 'Image',
            'imageengine' => 'Image',
            'imageenginechange' => 'Image',
            'imageengineretry' => 'Image',
            'imageenginecancel' => 'Image',
            'imagepools' => 'Image',
            'imagepoolmove' => 'Image',
            'imagepoolretry' => 'Image',
            'imagepoolcancel' => 'Image',
            'imagegenerations' => 'Image',
            'imagerestore' => 'Image',
            'imagegenerationdelete' => 'Image',
            'imagegenerationupdate' => 'Image',
            'storagepools' => 'Storagenode',
            'storagepoolstate' => 'Storagenode',
            'storagepoolcreate' => 'Storagenode',
            'storagepoolupdate' => 'Storagenode',
            'storagepooldelete' => 'Storagenode',
            'imagestores' => 'Imagestore',
            'imagestore' => 'Imagestore',
            'imagestorerename' => 'Imagestore',
            'networkleaseimport' => 'Network',
            'bootpinrevoke' => 'Bootpin',
            'imagetransferlist' => 'Imagetransfer',
            'imagetransfergrant' => 'Imagetransfer',
            'snapintransferlist' => 'Snapintransfer',
            'snapintransfergrant' => 'Snapintransfer',
            'printercataloglist' => 'Printercatalog',
            'peerversioninformation' => 'Imagetransfer',
            'peerfirmwarecache' => 'Imagetransfer',
            'peersharedsettings' => 'Imagetransfer',
            'agentpeerapproval' => 'Agent',
            'webhooklist' => 'Webhook',
            'webhookget' => 'Webhook',
            'webhookcreate' => 'Webhook',
            'webhookupdate' => 'Webhook',
            'webhookdelete' => 'Webhook',
            'webhookrotate' => 'Webhook',
            'webhooktest' => 'Webhook',
            'webhookdeliveries' => 'Webhook',
            'webhookredeliver' => 'Webhook',
            'oauthtoken' => 'Oauth'
        ];
        $key = strtolower((string)$routeName);
        return isset($map[$key]) ? $map[$key] : 'System';
    }

    /**
     * The permission string the router will require for this operation.
     *
     * @param string $routeName The router's name for this route.
     * @param string $class     The lowercase route class name.
     *
     * @return string|null
     */
    private static function _permission($routeName, $class)
    {
        // Called directly. This used to be guarded by
        // method_exists('Authorization', ...) -- a class name in a STRING,
        // which PHP resolves as written from the global namespace, ignoring
        // the `use` above. Core stopped answering its bare names when the
        // global aliases were retired (ADR 0013 §2), so the guard was false
        // on every call: _permission() returned null for every operation and
        // the published spec said the whole REST API needs no permission.
        // Silently, plus an autoloader line in the error log per render.
        // The guard bought nothing even when it worked -- the method is
        // declared in this repository, beside this file.
        $permission = Authorization::resolveApiPermission($routeName, $class);
        return ('' === $permission || null === $permission) ? null : $permission;
    }

    /**
     * A property that genuinely accepts more than one scalar type.
     *
     * 3.1 would spell this `type: [a, b]`. 3.0 has no type array, so it is
     * oneOf -- and oneOf rather than anyOf because a JSON scalar is exactly
     * one of these, never several at once. See OAS_VERSION for why this
     * document is 3.0.
     *
     * These unions are real, not an artifact of the spelling: the task route
     * reads its body through PHP's loose comparison, so shutdown accepts
     * true and "1" alike, and documenting only one of them would understate
     * what the server takes.
     *
     * @param array $types The accepted JSON types.
     *
     * @return array
     */
    private static function _oneOfTypes(array $types)
    {
        return [
            'oneOf' => array_map(
                function ($t) {
                    return ['type' => $t];
                },
                $types
            )
        ];
    }

    /**
     * The description of GET /image/{id}/integrity.
     *
     * @return string
     */
    private static function _integrityRowsText()
    {
        return _('The result of the FOGImageVerify service for each storage '
            . 'node. `state` is derived: a verified or failed row whose '
            . '`generation` differs from `imageGeneration` is stale, because '
            . 'the image was captured again after that check. A verified row '
            . 'whose files were last read (`readAt`) before the validity '
            . 'period of IMAGEVERIFYVALIDDAYS days is expired. A node the '
            . 'service has not seen has state notverified.');
    }
    /**
     * The response of the two integrity routes: the rows.
     *
     * @param string $description What the response means.
     *
     * @return array
     */
    private static function _integrityRowsResponse($description)
    {
        return [
            'description' => $description,
            'content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'properties' => [
                    'rows' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'nodeID' => ['type' => 'integer'],
                                'node' => ['type' => 'string'],
                                'groupID' => ['type' => 'integer'],
                                'group' => ['type' => 'string'],
                                'primary' => ['type' => 'boolean'],
                                'master' => ['type' => 'boolean'],
                                'enabled' => ['type' => 'boolean'],
                                'state' => [
                                    'type' => 'string',
                                    'enum' => array_keys(ImageIntegrity::API_STATES)
                                ],
                                'label' => ['type' => 'string'],
                                'requested' => ['type' => 'boolean'],
                                'generation' => ['type' => 'integer'],
                                'imageGeneration' => ['type' => 'integer'],
                                'lastAttempt' => [
                                    'type' => 'string',
                                    'description' => _('Empty when never.')
                                ],
                                'lastSuccess' => [
                                    'type' => 'string',
                                    'description' => _('Empty when never.')
                                ],
                                'lastSuccessGeneration' => ['type' => 'integer'],
                                'readAt' => [
                                    'type' => 'string',
                                    'format' => 'date-time',
                                    'nullable' => true,
                                    'description' => _('When the oldest file of the copy was last read in full. Null when unknown.')
                                ],
                                'duration' => [
                                    'type' => 'integer',
                                    'description' => _('Seconds.')
                                ],
                                'failureCount' => ['type' => 'integer'],
                                'failures' => [
                                    'type' => 'array',
                                    'description' => sprintf(
                                        _('At most the first %d problems.'),
                                        ImageIntegrity::MAX_FAILURES
                                    ),
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'path' => ['type' => 'string'],
                                            'problem' => [
                                                'type' => 'string',
                                                'enum' => [
                                                    'missing',
                                                    'size',
                                                    'checksum',
                                                    'extra'
                                                ]
                                            ]
                                        ]
                                    ]
                                ],
                                'message' => ['type' => 'string']
                            ]
                        ]
                    ]
                ]
            ]]]
        ];
    }
    /**
     * @return array
     */
    private static function _idParameter()
    {
        return [
            'name' => 'id',
            'in' => 'path',
            'required' => true,
            'schema' => ['type' => 'integer']
        ];
    }

    /**
     * The path parameter of an archived generation of an image.
     *
     * @return array
     */
    private static function _generationParameter()
    {
        return [
            'name' => 'gen',
            'in' => 'path',
            'required' => true,
            'description' => _('The generation number.'),
            'schema' => ['type' => 'integer']
        ];
    }

    /**
     * @param string $class The lowercase route class name.
     *
     * @return array
     */
    private static function _listParameters($class)
    {
        return array_merge(
            self::_pageParameters($class),
            self::_filterParameters(),
            [
                ['$ref' => '#/components/parameters/sort'],
                ['$ref' => '#/components/parameters/fields'],
                ['$ref' => '#/components/parameters/cursor']
            ]
        );
    }

    /**
     * Paging only, for an operation that pages but cannot be filtered.
     *
     * search() builds its own where clause from the ids it matched and
     * passes it down as an array, which Route::handleWhereItems() will not
     * let a request-supplied filter replace -- so advertising ?filter=
     * there would describe an argument the handler ignores. That is the
     * defect this whole change is fixing, so it must not be reintroduced
     * one function further along.
     *
     * ?expand is offered only for a class Route::relationMap() has entries
     * for. Everywhere else the server reads it only to lower the page size
     * (GH-1953), so advertising it would describe a relation that never
     * arrives.
     *
     * @param string $class The lowercase route class name.
     *
     * @return array
     */
    private static function _pageParameters($class)
    {
        $params = [
            ['$ref' => '#/components/parameters/start'],
            ['$ref' => '#/components/parameters/length']
        ];
        if (count(Route::relationMap($class)) > 0) {
            $params[] = ['$ref' => '#/components/parameters/expand'];
        }
        return $params;
    }

    /**
     * The sentence naming a class's ?expand tokens, or '' when it has none.
     *
     * @param string $class The lowercase route class name.
     *
     * @return string
     */
    private static function _expandNote($class)
    {
        $map = Route::relationMap($class);
        if (count($map) < 1) {
            return '';
        }
        $many = [];
        foreach ($map as $token => $rel) {
            if (!empty($rel['many'])) {
                $many[] = $token;
            }
        }
        return sprintf(
            // translators: first %s is the token list, second the to-many ones.
            _('?expand accepts: %1$s, or all. Each to-many token (%2$s) '
                . 'also adds <token>_total and <token>_truncated.'),
            implode(', ', array_keys($map)),
            implode(', ', $many)
        ) . ' ';
    }

    /**
     * Filter alone, for the operations that take no page.
     *
     * count/names/ids all route their filter through the same
     * Route::handleWhereItems(), so they accept exactly what list does --
     * but none of them pages, so start/length/expand would be advertising
     * arguments the handler never reads.
     *
     * @return array
     */
    private static function _filterParameters()
    {
        return [
            ['$ref' => '#/components/parameters/filter']
        ];
    }

    /**
     * @param string $ref Schema ref for the row type.
     *
     * @return array
     */
    private static function _listResponse($ref)
    {
        return [
            '200' => [
                'description' => _('A page of results.'),
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => self::pageRef($ref)]
                    ]
                ]
            ]
        ];
    }

    /**
     * The component ref for the page wrapper around a row type.
     *
     * `#/components/schemas/Host` -> `#/components/schemas/HostPage`.
     *
     * The wrapper used to be written inline at each of the three places a
     * page is returned, which is legal and unusable: an anonymous schema has
     * no name, so every code generator invents one. AutoRest called this one
     * `IPaths8Cd1AsHostGetResponses200ContentApplicationJsonSchema` and put
     * it in Get-Host's OutputType, where a user reads it.
     *
     * @param string $ref The row type's own ref.
     *
     * @return string
     */
    public static function pageRef($ref)
    {
        $name = substr((string)$ref, strrpos((string)$ref, '/') + 1);
        return '#/components/schemas/' . $name . 'Page';
    }

    /**
     * The page wrapper schema for one row type: the shared envelope, plus a
     * data array of that type.
     *
     * Named rather than inline so it is addressable -- by a generator
     * deciding what to call the model, and by x-ms-pageable, which names the
     * item property it has to walk.
     *
     * @param string $ref The row type's own ref.
     *
     * @return array
     */
    private static function _pageSchema($ref)
    {
        // Flat, not an allOf over ListEnvelope, and the reason is
        // mechanical rather than stylistic.
        //
        // x-ms-pageable names the property holding the rows and the property
        // holding the link, and a generator then looks both up on the
        // schema: AutoRest does
        //
        //   schema.properties.find(p => p.serializedName === itemName)
        //
        // An allOf composition has no properties of its own -- data and
        // nextUrl each live in a branch -- so that lookup finds nothing and
        // the generator fails outright. Composing was tried first and
        // reproduced exactly that.
        //
        // Inlining the envelope is also the better shape to read: a page IS
        // its counts, its link and its rows, and a named type saying so
        // beats one that says "see the other schema".
        $envelope = self::_listEnvelopeSchema();
        $properties = isset($envelope['properties'])
            ? $envelope['properties']
            : [];
        $properties['data'] = [
            'type' => 'array',
            'items' => ['$ref' => $ref]
        ];
        $out = [
            'type' => 'object',
            'properties' => $properties
        ];
        if (isset($envelope['description'])) {
            $out['description'] = $envelope['description'];
        }
        return $out;
    }

    /**
     * The success response of a create.
     *
     * The unversioned route answers 200. On v1 it answers 201 with a
     * Location header, a replay of an Idempotency-Key included.
     *
     * @param string $ref Schema ref.
     *
     * @return array
     */
    private static function _createdResponse($ref)
    {
        $responses = self::_withHeaders(
            self::_withDeprecationHeaders(
                self::_entityResponse($ref, _('The created object.'))
            ),
            '200',
            ['Idempotent-Replayed']
        );
        if (!self::$_v1) {
            return $responses;
        }
        $created = $responses['200'];
        $created['headers']['Location'] = [
            '$ref' => '#/components/headers/Location'
        ];

        return ['201' => $created];
    }

    /**
     * The success response of a task create.
     *
     * The unversioned route answers 200 and a placeholder body, as before. On
     * v1 it answers 201 with the tasks it made and a Location when it made
     * one. A request that makes no task still succeeds, with an empty list.
     *
     * @return array
     */
    private static function _taskCreatedResponse()
    {
        if (!self::$_v1) {
            return self::_emptyResponse();
        }
        $content = [
            'application/json' => [
                'schema' => [
                    'type' => 'object',
                    'required' => ['tasks'],
                    'properties' => [
                        'tasks' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'required' => ['id', 'url'],
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'url' => [
                                        'type' => 'string',
                                        'description' => _('The v1 URL of the task, for example /api/v1/task/12.')
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ];

        return [
            '201' => [
                'description' => _('The tasks made, one entry each. Location names '
                    . 'the task when exactly one was made.'),
                'content' => $content,
                'headers' => [
                    'Location' => ['$ref' => '#/components/headers/Location']
                ]
            ],
            '200' => [
                'description' => _('Success, but no task was made, so `tasks` is empty.'),
                'content' => $content,
                'headers' => [
                    'Idempotent-Replayed' => [
                        '$ref' => '#/components/headers/Idempotent-Replayed'
                    ]
                ]
            ]
        ];
    }

    /**
     * @param string $ref  Schema ref.
     * @param string $desc Optional description.
     *
     * @return array
     */
    private static function _entityResponse($ref, $desc = '')
    {
        return [
            '200' => [
                'description' => '' === $desc ? _('The object.') : $desc,
                'content' => [
                    'application/json' => ['schema' => ['$ref' => $ref]]
                ]
            ]
        ];
    }

    /**
     * The request body for a create or an update.
     *
     * Create passes the entity ref, whose `required` list is the create
     * contract. Update passes updateRef(): OAS 3.0.3 cannot drop `required`
     * from a $ref, and an update sends only the fields being changed, so it
     * needs its own schema without that list.
     *
     * @param string $ref Schema ref.
     *
     * @return array
     */
    private static function _entityBody($ref)
    {
        $body = [
            'required' => true,
            'content' => [
                'application/json' => ['schema' => ['$ref' => $ref]]
            ]
        ];
        if (self::$_v1) {
            $body['description'] = _(
                'A date-time value must carry a zone, for example '
                . '`2026-12-12T14:03:00Z`. A value with no zone answers 422. '
                . 'A boolean is true or false.'
            );
        }

        return $body;
    }

    /**
     * The fog-export document GET /{class}/export answers and
     * POST /{class}/import takes.
     *
     * @param array $limit The `maxItems` of the rows, for a request.
     *
     * @return array
     */
    private static function _exportDocumentSchema(array $limit = [])
    {
        return [
            'type' => 'object',
            'properties' => [
                'format' => ['type' => 'string', 'enum' => ['fog-export']],
                'version' => ['type' => 'integer'],
                'type' => ['type' => 'string'],
                // On v1 every date-time is nullable (the StorageEpoch window
                // answers null for a value near the boundary); the export
                // stamp is the same rule.
                'exported' => ['type' => 'string', 'format' => 'date-time']
                    + (self::$_v1 ? ['nullable' => true] : []),
                'truncated' => ['type' => 'boolean'],
                'rows' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => true
                    ]
                ] + $limit
            ],
            'required' => ['format', 'version', 'type', 'rows']
        ];
    }

    /**
     * What POST /{class}/import answers when it imports: the object the
     * Import page reads. "msg", or "warning" when a row had a problem.
     *
     * @return array
     */
    private static function _importResultSchema()
    {
        return [
            'type' => 'object',
            'properties' => [
                'msg' => ['type' => 'string'],
                'warning' => ['type' => 'string'],
                'title' => ['type' => 'string']
            ]
        ];
    }

    /**
     * What POST /{class}/import answers when it refuses or fails. Keyed on
     * "error", never "msg": the UI draws a body with "msg" as a success.
     *
     * @return array
     */
    private static function _importErrorSchema()
    {
        return [
            'type' => 'object',
            'properties' => [
                'error' => ['type' => 'string'],
                'title' => ['type' => 'string']
            ]
        ];
    }

    /**
     * The body PUT /{class}/join takes.
     *
     * The update schema (the entity without its create `required` list)
     * plus the ids to apply it to. allOf rather than a copied property list,
     * so the field set cannot drift from the class's own schema.
     *
     * @param string $ref The entity schema reference.
     *
     * @return array
     */
    private static function _bulkEditBody($ref)
    {
        return [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => ['$ref' => self::joinRef($ref)]
                ]
            ]
        ];
    }

    /**
     * The component ref for the join body of a class.
     *
     * `#/components/schemas/Host` -> `#/components/schemas/HostJoin`.
     *
     * Same defect and same fix as pageRef(): the body was written inline at
     * every join route, so it had no name and every generator invented one.
     *
     * @param string $ref The entity schema reference.
     *
     * @return string
     */
    public static function joinRef($ref)
    {
        $name = substr((string)$ref, strrpos((string)$ref, '/') + 1);
        return '#/components/schemas/' . $name . 'Join';
    }

    /**
     * The component ref for the update body of a class.
     *
     * `#/components/schemas/Host` -> `#/components/schemas/HostUpdate`.
     *
     * @param string $ref The entity schema reference.
     *
     * @return string
     */
    public static function updateRef($ref)
    {
        $name = substr((string)$ref, strrpos((string)$ref, '/') + 1);
        return '#/components/schemas/' . $name . 'Update';
    }

    /**
     * The join body for one class: the entity's own fields, plus the ids to
     * apply them to.
     *
     * The first branch is the update schema, not the entity: the join
     * applies only the fields sent, so the create `required` list must not
     * apply (see _entityBody()).
     *
     * Still an allOf, unlike the page schema, and deliberately so. A page was
     * flattened because x-ms-pageable has to find `data` in the schema's own
     * properties; nothing looks the join body up that way, and allOf is what
     * keeps this field set from drifting away from the class's own schema.
     *
     * What changed is that BOTH branches are now named refs. An allOf whose
     * second branch is written inline still leaves that branch anonymous, and
     * a generator names it -- which is how `...JoinPutRequestbodyContent
     * ApplicationJsonSchemaAllof1` came about. Pointing at BulkEditIds costs
     * one shared schema and leaves nothing unnamed.
     *
     * @param string $ref The entity schema reference.
     *
     * @return array
     */
    private static function _joinSchema($ref)
    {
        return [
            'allOf' => [
                ['$ref' => self::updateRef($ref)],
                ['$ref' => '#/components/schemas/BulkEditIds']
            ]
        ];
    }

    /**
     * The body POST /{class}/{id}/task takes.
     *
     * @return array
     */
    private static function _taskRequestSchema()
    {
        return [
            'type' => 'object',
            'description' => _('The fields a queued task accepts. '
                . 'Wake-on-lan is this body with wol set, not a route of '
                . 'its own.'),
            // taskTypeID is read unconditionally: Route::task() asks
            // Authorization about it before anything else, and a body
            // without it answers an error rather than queueing anything.
            'required' => ['taskTypeID'],
            'properties' => [
                'taskTypeID' => self::_oneOfTypes(['string', 'integer']),
                'taskName' => ['type' => 'string'],
                'shutdown' => self::_oneOfTypes(['string', 'boolean']),
                'debug' => self::_oneOfTypes(['string', 'boolean']),
                // Read at Route::task() (#3801), which refuses a snapin task
                // that would have no snapin to run.
                'deploySnapins' => self::_oneOfTypes(
                    ['string', 'integer', 'boolean']
                ) + [
                    'description' => _('The snapins to run: true or -1 for '
                        . 'every snapin of each host, or the ID of one '
                        . 'snapin. An All Snapins task (12) without it runs '
                        . 'every snapin. A Single Snapin task (13) must name '
                        . 'one snapin. For both, a value that is not usable, '
                        . 'such as false, 0 or an ID that does not exist, '
                        . 'answers 400. For any other task type, false, 0 or '
                        . 'no value means no snapins.')
                ],
                // Read at Route::task() as (bool), so any value is accepted
                // and a false-ish one means false. Default false.
                'snapinAbortOnFailure' => self::_oneOfTypes(
                    ['string', 'boolean']
                ),
                // Read at Route::task() with empty(), so a false-ish value
                // means false. Only a capture reads it: it cancels the
                // target's queued snapins first (forum 18325). Default false.
                'cancelSnapins' => self::_oneOfTypes(
                    ['string', 'boolean']
                ),
                'passreset' => ['type' => 'string'],
                'sessionjoin' => self::_oneOfTypes(['string', 'boolean']),
                'wol' => self::_oneOfTypes(['string', 'boolean']),
                // Read at Route::task() (#2457): 0 or 1, a Deploy only. A 1
                // needs tasktype.30, or the answer is 403. Any other value
                // answers 400.
                'firmwareFirst' => self::_oneOfTypes(['string', 'integer', 'boolean']) + [
                    'description' => _('Deploy only. 1 installs the approved '
                        . 'firmware before the image. Needs the Firmware '
                        . 'Update permission, tasktype.30, or the answer is '
                        . '403. Any value other than 0 or 1 answers 400, as '
                        . 'does a task type other than Deploy. With the '
                        . 'setting FOG_FIRMWARE_WITH_DEPLOY on before, a '
                        . 'Deploy of an image that is not WIM does this '
                        . 'without asking, but it does not wait for the '
                        . 'firmware window or limit. A 1 waits. The setting '
                        . 'does the same for a Deploy - No Snapins task and '
                        . 'for a Multicast task, where the host updates '
                        . 'before it joins its session.')
                ],
                // Group only: the image every host receives (#2213). Omitted
                // or 0 keeps the old choice, the lowest image id among the
                // members. A host ignores it.
                'imageID' => self::_oneOfTypes(['string', 'integer']),
                // Group only (#2213), read at Route::task(). "replace"
                // cancels the queued tasks of member hosts that already hold
                // one; it needs task.task. "exclude" or none skips those
                // hosts as before. Any other value answers 400. Never a 409.
                'conflicts' => [
                    'type' => 'string',
                    'enum' => ['exclude', 'replace'],
                    'description' => _('Group only. "replace" cancels the '
                        . 'queued tasks of member hosts that already have '
                        . 'one, so they are tasked too. A running task is '
                        . 'never canceled. Needs task.task, or the answer '
                        . 'is 403. Omitted or "exclude" skips those hosts. '
                        . 'Any other value answers 400.')
                ],
                // Group only (#2313), read at Route::task() with
                // filter_var(): a value that is not a boolean answers 400.
                'splitByStorageGroup' => self::_oneOfTypes(['string', 'boolean']) + [
                    'description' => _('Group only, for a Multi-Cast task. '
                        . 'The hosts of a group resolve to storage groups '
                        . 'the way a single host does, so a Location plugin '
                        . 'decides. When they resolve to two or more, one '
                        . 'session cannot reach them all: with this true the '
                        . 'task starts one session for each storage group, '
                        . 'named for it and streamed from its master node. '
                        . 'Omitted or false, such a task creates nothing and '
                        . 'answers 400 with each group and its host count. '
                        . 'A task whose hosts share one group ignores it. A '
                        . 'value that is not a boolean answers 400.')
                ],
                // Read at Route::task(). A value that is not an integer, or
                // one on another task type, answers 400.
                'generation' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'maximum' => 2147483647,
                    'description' => _('A host deploy, or a Multi-Cast task '
                        . 'of a host or a group. Select an archived '
                        . 'generation of the image the task deploys. A group '
                        . 'must name that image in `imageID`. A '
                        . 'multicast needs a capture manifest for it, and '
                        . 'always starts a new session. Omit for Current.')
                ]
            ]
        ];
    }

    /**
     * The ids half of every join body, shared rather than repeated.
     *
     * @return array
     */
    private static function _bulkEditIdsSchema()
    {
        return [
            'type' => 'object',
            'required' => ['ids'],
            'properties' => [
                'ids' => [
                    'type' => 'array',
                    'maxItems' => Route::EXPAND_MAX_ITEMS,
                    'items' => ['type' => 'integer'],
                    'description' => _('A list of whole numbers: the objects '
                        . 'to apply these values to. A string of digits, '
                        . 'such as "7", and a whole float, such as 7.0, are '
                        . 'also accepted, and so is a single whole id in '
                        . 'place of the list. An empty or absent list '
                        . 'matches nothing and edits nothing. An id that is '
                        . 'not a whole number, such as "%", answers 400.')
                ]
            ]
        ];
    }

    /**
     * The body POST /group/join takes.
     *
     * @return array
     */
    private static function _namesBody()
    {
        return [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => [
                        '$ref' => '#/components/schemas/NamesRequest'
                    ]
                ]
            ]
        ];
    }

    /**
     * The names half of POST /group/join, named for the same reason as the
     * rest: written inline it has no name, so a generator invents one.
     *
     * @return array
     */
    private static function _namesRequestSchema()
    {
        return [
            'type' => 'object',
            'required' => ['names'],
            'properties' => [
                'names' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => _('Names to resolve. Each is created '
                        . 'if no object already has it.')
                ] + (self::$_v1 ? ['maxItems' => Route::NAMES_MAX_ITEMS] : []),
                'siteID' => self::_newObjectSiteSchema()
            ]
        ];
    }

    /**
     * The site a create puts its new object in (#3414). It is no field of
     * the class, so no response has it.
     *
     * @return array
     */
    private static function _newObjectSiteSchema()
    {
        return [
            'type' => 'integer',
            'writeOnly' => true,
            'x-fog-references' => ['class' => 'site', 'field' => 'id'],
            'description' => _(
                'Optional. The site of the new object. Only a create reads '
                . 'it: an edit ignores it, and no response has it. A user who '
                . 'is limited to sites may name one of their own. Without it, '
                . 'the server uses the site of a limited user who has just '
                . 'one. Otherwise the object is in no site, and a limited '
                . 'user cannot see it.'
            )
        ];
    }

    /**
     * A write that is applied without echoing anything back.
     *
     * Route::joining()'s PUT branch sets HTTP_ACCEPTED and emits no body.
     * Saying 200 with an entity here would have a generated client wait for
     * an object that never arrives.
     *
     * @return array
     */
    private static function _acceptedResponse()
    {
        return [
            '202' => ['description' => _('Applied. No body is returned.')]
        ];
    }

    /**
     * What POST /{class}/join answers with, which is nothing.
     *
     * This used to be documented as an array of ids. It never was one:
     * Route::joining() ends at `self::sendResponse($code)` with no body
     * argument, so the route has always replied 201 and closed. A generated
     * client was being told to wait for a list that does not arrive.
     *
     * @return array
     */
    private static function _idsResponse()
    {
        return [
            '201' => [
                'description' => _('Created. No body is returned.')
            ]
        ];
    }

    /**
     * A success that carries nothing worth reading.
     *
     * GH-1953. DELETE /{class}/{id}, the cancel routes and POST
     * /{class}/{id}/task answer 200 and never fill the payload: the router
     * prints whatever Route::$data was left holding, which is a placeholder
     * (an empty string or array) and not a {msg}. Documenting {msg} had a
     * generated client wait for a key that never arrives.
     *
     * @return array
     */
    private static function _emptyResponse()
    {
        return [
            '200' => [
                'description' => _(
                    'Success. No object or message is returned; the body is '
                    . 'a placeholder ("" or []) to ignore.'
                )
            ]
        ];
    }

    /**
     * A 409, for a request that is well formed but cannot be applied to the
     * resource in its current state.
     *
     * Carries `{error}`, the shape every non-2xx in the router uses. It is
     * also the only one $.notifyFromAPI() colors as a failure -- a body
     * keyed on `msg` is typed as a SUCCESS -- which is why the property is
     * fixed here rather than left to the caller.
     *
     * Two routes answer it and they conflict for unrelated reasons -- cancel
     * because the task has already finished, delete because a foreign key
     * still refers to the row (ADR 0031) -- so the description IS the
     * caller's to supply. Both are retryable once the blocking condition is
     * gone, which is what makes 409 the right code for each.
     *
     * @param string $description what makes this particular request a
     *                            conflict
     *
     * @return array
     */
    private static function _conflictResponse($description)
    {
        return [
            '409' => [
                'description' => $description,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => ['error' => ['type' => 'string']]
                        ]
                    ]
                ]
            ]
        ];
    }

    /**
     * The deprecation note on Basic auth and the legacy token pair (#3216).
     * One msgid, so a translated description is translated whole.
     *
     * @return string
     */
    private static function _legacyAuthNote()
    {
        return _('Deprecated: a request that uses it gets a `Deprecation` '
            . 'header and a `Link` to the migration page. '
            . 'FOG_API_REFUSE_LEGACY_AUTH (off by default) refuses it with 401 '
            . '`auth.legacy_refused`. Use bearerAuth or an OAuth client instead.');
    }
    /**
     * One error response whose body is the Error schema.
     *
     * _errorResponses() adds a bodyless 404 and a generic 400 to every
     * operation; an operation merges one of these in ahead of it when the
     * route answers that code with a described `error` body. GH-1952.
     *
     * @param string $code        The HTTP status, as a string key.
     * @param string $description What makes the route answer it.
     *
     * @return array
     */
    private static function _errorResponse($code, $description)
    {
        return [
            $code => [
                'description' => $description,
                'content' => self::_problemContent()
            ]
        ];
    }

    /**
     * The 400 of a list: filter, sort, fields, cursor and operator errors.
     *
     * @return string
     */
    private static function _listBadRequest()
    {
        return _('A filter, sort, fields, cursor or operator the server '
            . 'refuses. An unknown filter field answers '
            . '`request.unknown_filter`. An unknown or masked sort or fields '
            . 'name answers `validation.unknown_field`. A bad operator, date, '
            . 'sort list, cursor, or start sent with cursor answers '
            . '`validation.invalid`. On /api/v1 the two validation.* codes '
            . 'answer 422 instead.');
    }

    /**
     * The 422 of a list on /api/v1.
     *
     * @return string
     */
    private static function _listUnprocessable()
    {
        return _('On /api/v1 only: the `validation.unknown_field` and '
            . '`validation.invalid` errors of sort, fields, cursor and filter '
            . 'operators. The unversioned routes answer 400 for them.');
    }

    /**
     * @return string
     */
    private static function _bodyNotObject()
    {
        return _('The request body is not a JSON object.');
    }

    /**
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _createBadRequest($class)
    {
        return _('The request body is not a JSON object, a required field '
            . 'is missing or empty, or a string is longer than its column '
            . '(see maxLength). One answer names every missing or refused '
            . 'field, each in `errors`.')
            . ('snapin' === $class ? ' ' . _('Also answered when allowRemotePull is on: share a snapin in an edit.') : '')
            . ('image' === $class ? ' ' . _('`storage_pool.invalid`: storagePoolID is not the ID of a pool, '
                . 'automaticStoragePool is not true or false, or the body asks for both.') : '')
            . self::_badReferenceNote($class, true)
            . self::_passwordRuleNote($class)
            . self::_regProfileFormatNote($class)
            . self::_replicationAddressNote($class)
            . self::_protectedCaptureNote($class);
    }

    /**
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _editBadRequest($class)
    {
        return _('The request body is not a JSON object, it sets name to '
            . 'an empty value, or a string is longer than its column '
            . '(see maxLength). The message names the field.')
            . self::_badReferenceNote($class)
            . self::_passwordRuleNote($class)
            . self::_regProfileFormatNote($class)
            . self::_storageNodeMoveNote($class)
            . self::_replicationAddressNote($class)
            . self::_imagePoolMoveNote($class)
            . self::_protectedCaptureNote($class);
    }

    /**
     * The 404 of a write that would put an image or a snapin in a storage group
     * that the caller cannot see (#4165). Empty for a class that does neither.
     *
     * @param string $class The class the operation writes.
     *
     * @return array
     */
    private static function _hiddenPlaceResponse($class)
    {
        return isset(RouteEntityWrite::PLACED[$class])
            ? self::_errorResponse('404', _('No such object. `storage_pool.not_found`: the image or the snapin would go to '
                . 'a storage group that the caller cannot see, or whose master node the caller cannot see. '
                . 'A group that the body names and that the caller cannot see is answered as a bad reference.'))
            : [];
    }

    /**
     * The 400 cause of an edit that names another storage pool (#4098).
     *
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _imagePoolMoveNote($class)
    {
        return 'image' === $class
            ? ' ' . _('`storage_pool.invalid`: storagePoolID is another value than the image has, or automaticStoragePool is not false.')
            : '';
    }

    /**
     * The 400 cause of a bad reference id (#3392). It names the fields that
     * are checked, and is empty for a class that has none.
     *
     * @param string $class  The class the operation writes.
     * @param bool   $create True for a create.
     *
     * @return string
     */
    private static function _badReferenceNote($class, $create = false)
    {
        $vars = self::_classVars($class);
        $fields = null === $vars
            ? []
            : Route::checkedReferenceFields($class, $vars);
        if (count($fields) < 1) {
            return '';
        }
        // A new group reads imageID only with hosts.
        if ($create && 'group' === $class) {
            $fields = str_replace('imageID', _('imageID (with hosts)'), $fields);
        }
        return ' ' . sprintf(
            _('Also answered when one of these names no object: %s.'),
            implode(', ', $fields)
        );
    }

    /**
     * The extra 400 cause of a write of a task or a scheduled task.
     *
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _protectedCaptureNote($class)
    {
        if ('task' === $class) {
            return ' ' . _('Also answered when the write makes the task a '
                . 'capture of a protected image, or makes a finished or '
                . 'canceled one active again. Nothing is written.')
                . ' ' . _('Also answered when the write makes the task a '
                . 'capture on a storage node where its image is on a storage '
                . 'pool, or moves an active capture to one. Start a new '
                . 'capture instead. Nothing is written.');
        }
        if ('scheduledtask' === $class) {
            return ' ' . _('Also answered when the write makes it a capture '
                . 'of a host whose image is protected. Nothing is written.');
        }
        return '';
    }

    /**
     * The extra 400 cause of a registration profile write (#3294).
     *
     * RouteEntityWrite::create() and RouteEntityWrite::edit() refuse a bad
     * slug or mask with validation.invalid, before RegProfile::save() would
     * refuse it.
     *
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _regProfileFormatNote($class)
    {
        if ('regprofile' !== $class) {
            return '';
        }
        return ' ' . _('A slug that is not lower case letters, digits and '
            . 'hyphens starting with a letter or a digit, or a mask with '
            . 'no *, is refused with `validation.invalid`.');
    }

    /**
     * The 422 of an edit of a storage node on /api/v1 (scorecard row 63).
     * The unversioned routes answer the same refusal 400, so the unversioned
     * document gets none.
     *
     * @param string $class The class the operation writes.
     *
     * @return array
     */
    private static function _storageNodeMoveResponse($class)
    {
        if ('storagenode' !== $class || !self::$_v1) {
            return [];
        }
        return self::_errorResponse(
            '422',
            ltrim(self::_storageNodeMoveNote($class))
            . ' ' . _('It answers `validation.invalid`, with `pass` in '
                . '`errors`. Nothing is written.')
        );
    }

    /**
     * The grant rule of the classes that give a user a role or a role a
     * permission, and of a setting that names a role (Authorization::assertCanAssignRoles(), assertCanGrant()).
     * Also the rule of a class whose write needs more than its own
     * permission (assertAssignable()).
     * It starts with a space, to follow the text before it.
     *
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _writeRuleNote($class)
    {
        if ('rolepermission' === $class) {
            return ' ' . _('The caller must hold the permission. '
                . 'Otherwise the answer is 403 and nothing is written. '
                . 'Only an administrator can grant `*`: for another caller '
                . 'the answer is 406, or 422 on `/api/v1`.');
        }
        if ('user' === $class) {
            return ' ' . _('To change the name, password, type, API fields or `disabled` of another account, '
                . 'the caller must hold every permission and site of that account. '
                . 'The sign-in source, and the name of an account that has one, need full access. '
                . 'A token with a scope list can change these fields of its own account only when the list covers the whole account. '
                . 'Otherwise the answer is 403 and nothing is written. '
                . 'No caller can disable their own account.');
        }
        if ('setting' === $class) {
            return ' ' . _('A plugin setting named FOG_PLUGIN_..._ROLE gives users the role it names. '
                . 'The caller must hold every permission of that role. '
                . 'Otherwise the answer is 403 and nothing is written.');
        }
        if ('storagenode' === $class) {
            return ' ' . _('Only a caller with full access can create a storage node, or change its '
                . 'path, ftppath, snapinpath, sslpath, ip, replicationIP, webroot, user, pass or key. '
                . 'Otherwise the answer is 403 and nothing is written. '
                . 'A snapinpath that is the FOG web folder or a folder that FOG uses for its own files (programs, sessions, cache, PKI and others), a folder in one, or a folder above one, is refused for every caller.');
        }
        if ('filedeletequeue' === $class) {
            return ' ' . _('The caller must also hold image.delete for the pathtype Image, or snapin.delete for Snapin. '
                . 'A path that is not exactly the path of an image or the file of a snapin needs full access. '
                . 'Otherwise the answer is 403 and nothing is written. '
                . 'The answer is 409 when the image or snapin is protected, or when a host outside the sites of the caller uses the image. '
                . 'An edit checks the stored path and pathtype too, so an edit of a row whose image or snapin is gone needs full access. '
                . 'To stop such a row, use /filedeletequeue/{id}/cancel, which does not make this check. '
                . 'The answer is also 409 for an edit of the path, pathtype, storagegroupID or stateID of a row that FOG queued with the delete of an image: use /filedeletequeue/{id}/cancel to stop it. '
                . 'The files stay when an image of any storage node has the path, a path inside it or a path around it, or when a snapin of any storage node names the file. The row is still completed, or waits while FOG moves that image to another storage pool or does not know its pool. While such an image or snapin is in Recently Deleted, the files stay too, and the row waits.');
        }
        if ('hardwaremodelimageassociation' === $class) {
            return ' ' . _('The caller must also hold image.edit and must not be limited to sites. '
                . 'Otherwise the answer is 403 and nothing is written.');
        }
        if ('hardwaremodelbundleassociation' === $class) {
            return ' ' . _('The caller must also hold bundle.edit and must not be limited to sites. '
                . 'Otherwise the answer is 403 and nothing is written.');
        }
        if (in_array(
            $class,
            ['hardwaremodelrule', 'hardwaremanufactureralias', 'hardwaremanufacturer'],
            true
        )) {
            return ' ' . _('A write that changes which machines match a model that holds images also needs hardwaremodel.edit and image.edit. '
                . 'For a model that holds bundles it needs hardwaremodel.edit and bundle.edit. '
                . 'The caller must also not be limited to sites. '
                . 'Otherwise the answer is 403 and nothing is written.')
                . ('hardwaremodelrule' === $class
                    ? ' ' . _('An edit of order makes such a change for each model with a rule that then stands before a rule of another model that it stood after. '
                        . 'A create with an order before the end needs hardwaremodel.edit too.')
                    : '');
        }
        if (!in_array(
            $class,
            ['roleuserassociation', 'roleusergroupassociation', 'usergroupmember'],
            true
        )) {
            return '';
        }
        return ' ' . _('The caller must hold every permission that the role grants. '
            . 'For a user group, that is every role of the group. '
            . 'The caller must also be in every site that the role or the user group grants. '
            . 'Otherwise the answer is 403 and nothing is written.');
    }

    /**
     * The extra 400 cause of an edit of a storage node (scorecard row 63).
     * It starts with a space, to follow the text before it.
     *
     * RouteEntityWrite::_assertStorageNodePassword() refuses an edit that changes the
     * address, user, SSH port or FTP port with no new non-empty password, as
     * the edit page does. The bulk edit applies the same rule per node.
     *
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _storageNodeMoveNote($class)
    {
        if ('storagenode' !== $class) {
            return '';
        }
        return ' ' . _('An edit that changes ip, user, sshport or ftpport '
            . 'and carries no new non-empty pass is refused, as on the edit '
            . 'page. The stored password never goes to a changed target.');
    }

    /**
     * The extra 400 cause of a create or an edit of a storage node (#4248).
     * It starts with a space, to follow the text before it.
     *
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _replicationAddressNote($class)
    {
        if ('storagenode' !== $class) {
            return '';
        }
        return ' ' . _('A new replicationIP that is not an IPv4 or IPv6 address, '
            . 'or that no storage node can use, such as a loopback or link-local address, is refused. '
            . 'So is the ip of the node, and an address that a node with another ip uses. '
            . 'An empty replicationIP is accepted.');
    }

    /**
     * The extra 400 cause for the two classes the password rules touch.
     *
     * RouteEntityWrite::_assertUserPassword() refuses a user password that breaks the
     * rules, and Setting::save() refuses a FOG_USER_VALIDPASSCHARS pattern
     * that no password matches (#2514). Other classes have neither. A setting
     * has a second rule: Setting::assertLogFileName() (#3924).
     *
     * @param string $class The class the operation writes.
     *
     * @return string
     */
    private static function _passwordRuleNote($class)
    {
        switch ($class) {
            case 'user':
                return ' ' . _('A password that is shorter than '
                    . 'FOG_USER_MINPASSLENGTH, or that does not match '
                    . 'FOG_USER_VALIDPASSCHARS, is refused.');
            case 'setting':
                return ' ' . _('A FOG_USER_VALIDPASSCHARS value that no '
                    . 'password can match, or that does not compile, is '
                    . 'refused.')
                    . ' ' . _('A value of a setting whose name ends in '
                    . 'LOGFILENAME must be a plain file name, with no slash, '
                    . 'backslash or control character. Any other value is '
                    . 'refused.');
        }
        return '';
    }

    /**
     * @return string
     */
    private static function _nameTaken()
    {
        return _('Another object already has this name. Classes whose names '
            . 'need not be unique never answer this.');
    }
    /**
     * The sentence a create adds for a unique key other than the name (#2756).
     * It starts with a space, to follow the text before it.
     *
     * @return string
     */
    private static function _duplicateResource()
    {
        return ' ' . _('A create never overwrites a row. A value that '
            . 'another row already holds under a unique key answers '
            . '`resource.duplicate`, with each clashing field in `errors` '
            . 'and nothing written. Change the value, or update the '
            . 'existing object with PUT or PATCH.');
    }
    /**
     * The sentence an update adds for a unique value another row holds. It
     * starts with a space, to follow the text before it.
     *
     * @param bool $bulk True for PUT /{class}/join, which is one transaction.
     *
     * @return string
     */
    private static function _duplicateUpdate($bulk = false)
    {
        return ' ' . _('A name that another object has answers '
            . '`request.conflict`. Any other value that another row holds '
            . 'under a unique key, or a race for the same value, answers '
            . '`resource.duplicate`, with each clashing field in `errors`. '
            . 'The body never holds the other row or the value.')
            . ' ' . ($bulk
                ? _('The bulk update runs in one transaction. A clash rolls '
                    . 'back every object, so nothing is changed.')
                : _('Nothing is written.'));
    }
    /**
     * The 400 (422 on v1) of POST /group/join for a bad `hosts`.
     *
     * @return string
     */
    private static function _joinHostsInvalid()
    {
        return _('`hosts` is sent and is not a list: a string, a number, '
            . 'true or an object answers `validation.invalid`, with `hosts` '
            . 'in `errors`. Nothing is written, and no group is created. '
            . '`null`, `false`, `""`, `0`, `"0"` and `[]` are a no-op.');
    }
    /**
     * The refusal of a `names` that is not a list of strings (scorecard row
     * 64), for the POST /group/join error response beside the `hosts` one.
     *
     * @return string
     */
    private static function _joinNamesInvalid()
    {
        return _('`names` is sent and is not a list of strings: a string, a '
            . 'number, true, an object, or a list with an element that is '
            . 'not a string answers `validation.invalid`, with `names` in '
            . '`errors`. Nothing is written, and no group is created.');
    }
    /**
     * The sentence a host write adds for a MAC another host owns (#2763).
     * It starts with a space, to follow the text before it, and is empty for
     * every other class.
     *
     * @param string $class The class the operation belongs to.
     * @param bool   $edit  True for PUT and PATCH, which take no body `mac`.
     *
     * @return string
     */
    private static function _macOwned($class, $edit = false)
    {
        if ('host' !== $class) {
            return '';
        }
        if ($edit) {
            return ' ' . _('A MAC address that another host owns answers '
                . '`resource.duplicate`, with the field that carried it '
                . '(`primac` or `macs`) in `errors`. The MAC is not '
                . 'moved and nothing is written. A MAC this host already '
                . 'owns is not refused.');
        }
        return ' ' . _('A MAC address that another host owns answers '
            . '`resource.duplicate`, with the field that carried it '
            . '(`mac`, `primac` or `macs`) in `errors`. The MAC is not '
            . 'moved and nothing is written. A MAC this host already owns '
            . 'is not refused.');
    }
    /**
     * The sentences a storage node write adds for an address another node
     * holds (#2965) and for a second master (#4582). They start with a
     * space, to follow the text before them, and are empty for every other class.
     *
     * @param string $class The class the operation belongs to.
     *
     * @return string
     */
    private static function _nodeAddressTaken($class)
    {
        if ('storagenode' !== $class) {
            return '';
        }
        return ' ' . _('An `ip` that another storage node already uses '
            . '(compared without case or surrounding spaces) answers '
            . '`resource.duplicate`, with `ip` in `errors`. A node keeps '
            . 'its own address on update.')
            . ' ' . _('A write that gives a storage group a second enabled master node answers `request.conflict`.');
    }
    /**
     * The sentence a storage node write adds for an image store that a node of
     * another storage group uses (#4177). It starts with a space, to follow the
     * text before it, and is empty for every other class. StorageNode::save()
     * refuses it.
     *
     * @param string $class The class the operation belongs to.
     *
     * @return string
     */
    private static function _nodeStoreShared($class)
    {
        if ('storagenode' !== $class) {
            return '';
        }
        return ' ' . _('An image folder that is also the image store of a node '
            . 'in another storage group answers `request.conflict`. Put both '
            . 'nodes in one storage group, or use another folder.');
    }
    /**
     * The sentence an edit adds for a task that has ended (#3448). It starts
     * with a space, to follow the text before it, and is empty for a class
     * that has no such state. Route::_saveEdited() refuses it.
     *
     * @param string $class The class the operation belongs to.
     *
     * @return string
     */
    private static function _stateEnded($class)
    {
        if (!isset(Route::ENDS_ONCE[$class])) {
            return '';
        }
        $text = ' ' . _('A `stateID` that would move an object out of an end '
            . 'state (complete, canceled, failed or no report) answers this '
            . 'too, and nothing is written. The same `stateID`, or a body '
            . 'without it, is not refused.');
        if ('task' !== $class) {
            return $text;
        }
        return $text . ' ' . _('Create a new task instead. An edit to canceled '
            . 'changes the task only: it does not end the snapin job or the '
            . 'multicast session of the task.');
    }
    /**
     * The sentence an edit adds for the path of a WIM image (#3574). It
     * starts with a space, to follow the text before it, and is empty for
     * any other class. Image::save() refuses it.
     *
     * @param string $class The class the operation belongs to.
     *
     * @return string
     */
    private static function _wimPathInUse($class)
    {
        if ('image' !== $class) {
            return '';
        }
        return ' ' . _('Another `path` for a wim image that has an active '
            . 'task answers this too, and nothing is written. The same '
            . '`path` is not refused.');
    }
    /**
     * The refusal of a delete that takes away more access than the caller
     * holds (#3767). It starts with a space, to follow the text before it.
     * Authorization::assertAdminRemainsAfterDelete() refuses it.
     *
     * @param string $class The class the operation belongs to.
     *
     * @return string
     */
    private static function _takesAwayNote($class)
    {
        if ('user' === $class) {
            return ' ' . _('Deleting an account that holds a permission or a site the caller does not hold '
                . 'answers 403, and nothing is deleted.');
        }
        if ('rolepermission' !== $class && isset(Authorization::ADMIN_GUARD_LINKS[$class])) {
            return ' ' . _('Taking away a role or a user group that gives a permission or a site the caller '
                . 'does not hold answers 403, and nothing is deleted.');
        }
        return '';
    }
    /**
     * The refusals of an edit of a permission, role or membership row: it
     * takes more access away than the caller holds (#3767), or it takes the
     * last administrator away (#3719). It starts with a space, to
     * follow the text before it. Authorization::writeAdminLink() refuses it.
     *
     * @param string $class The class the operation belongs to.
     *
     * @return string
     */
    private static function _lastAdminNote($class)
    {
        if (!isset(Authorization::ADMIN_GUARD_LINKS[$class])) {
            return '';
        }
        // The edit takes the stored link away (#3767).
        $takes = 'rolepermission' === $class ? '' : ' ' . _('An edit that changes the link also takes the stored role '
            . 'or user group away. The caller must hold what that one gives too. '
            . 'Otherwise the answer is 403 and nothing is written.');
        return $takes . ' ' . _('An edit that would leave no administrator, or none who can sign in to the web interface, '
            . 'answers 406, or 422 on `/api/v1`, and nothing is written.');
    }
    /**
     * The sentence an edit adds when it can take an administrator away while
     * another change holds the administrator check (#3719). It starts with a
     * space, to follow the text before it. User::save() and
     * Authorization::writeAdminLink() refuse it.
     *
     * @param string $class The class the operation belongs to.
     *
     * @return string
     */
    private static function _adminCheckBusy($class)
    {
        if (isset(Authorization::ADMIN_GUARD_LINKS[$class])) {
            return ' ' . _('An edit that changes the row answers this too while another '
                . 'change to administrator access is in progress. '
                . 'Nothing is written; try again.');
        }
        if ('user' !== $class) {
            return '';
        }
        return ' ' . _('An edit that sets `apionly`, `authsource`, `disabled` or a `type` that '
            . 'does not allow sign-in answers this too while another change '
            . 'to administrator access is in progress. '
            . 'Nothing is written; try again.');
    }
    /**
     * The 409 of PUT /host/join (#2763). It stands alone, so it has no
     * leading space.
     *
     * @return string
     */
    private static function _macOwnedJoin()
    {
        return _('Only `macs` is checked, for every id in the body. A MAC '
            . 'can be given to one host only, so more than one id with `macs` '
            . 'answers `resource.duplicate`, as does a MAC that another host '
            . 'owns. Nothing is written.');
    }
    /**
     * The sentence a 400 adds for a bad Idempotency-Key header. It starts
     * with a space, to follow the text before it.
     *
     * @return string
     */
    private static function _idempotencyKeyInvalid()
    {
        return ' ' . _('The Idempotency-Key header is empty, longer than 255 '
            . 'characters or not printable ASCII (`idempotency.key_invalid`).');
    }
    /**
     * The sentence a 409 adds for a key whose first request has no answer. It
     * starts with a space, to follow the text before it.
     *
     * @return string
     */
    private static function _idempotencyInProgress()
    {
        return ' ' . _('Also answered when the Idempotency-Key names a request '
            . 'that is still running, or that ended without an answer '
            . '(`idempotency.in_progress`, with Retry-After).');
    }
    /**
     * What a generic create of a class that cannot be created over REST says.
     *
     * Reported, not changed: the router refuses every such create. A missing
     * required field is 400 unversioned. On /api/v1 the create answers 405,
     * so the note sits on the collection GET description, not on a POST.
     *
     * @param string $class The lowercase route class name.
     *
     * @return string Empty for every other class.
     */
    private static function _createRefusedNote($class)
    {
        if ('hostdirectory' === $class && self::$_v1) {
            return ' ' . _('POST on this collection answers 405 '
                . '`request.method_not_allowed` with `Allow: GET, HEAD`. '
                . 'The server writes these rows from FOG Client reports '
                . 'and directory rejoins.');
        }
        if ('hostdirectory' === $class) {
            return ' ' . sprintf(
                _('The server creates these rows, so a create over REST is '
                    . 'always refused: %s `validation.invalid` when hostID is '
                    . 'sent (it is server-owned), and %s `validation.required` '
                    . 'when it is not (it is required).'),
                '400',
                '400'
            );
        }
        if ('task' === $class && self::$_v1) {
            return ' ' . _('POST on this collection answers 405 '
                . '`request.method_not_allowed` with `Allow: GET, HEAD`. '
                . 'Create a task through POST /api/v1/host/{id}/task or '
                . 'POST /api/v1/group/{id}/task.');
        }
        if ('task' === $class) {
            return ' ' . sprintf(
                _('Create a task through POST /host/{id}/task or '
                    . 'POST /group/{id}/task. This generic create always '
                    . 'answers %s `validation.required`, because Task '
                    . 'requires `id`, which a new task does not have yet.'),
                '400'
            );
        }
        return '';
    }
    /**
     * The 422 text for a key that another request already used.
     *
     * @return string
     */
    private static function _idempotencyKeyReused()
    {
        return _('The Idempotency-Key was already used by this user for a '
            . 'request with another method, path or body, or with other '
            . 'permissions, sites or token scopes '
            . '(`idempotency.key_reused`). The first request may have run.');
    }
    /**
     * The 503 text for a request whose idempotency store cannot be used.
     *
     * @return string
     */
    private static function _idempotencyStoreUnavailable()
    {
        return _('A request with an Idempotency-Key was sent and the '
            . 'idempotency store cannot be used (`server.unavailable`). The '
            . 'store fails closed: the request is not run, because a retry '
            . 'of an unprotected request could create a second object. '
            . 'Retry later, or send the request without the header.');
    }
    /**
     * The 304 of a conditional GET.
     *
     * @return array
     */
    private static function _notModifiedResponse()
    {
        return self::_withHeaders(
            [
                '304' => [
                    'description' => _('The If-None-Match header names the '
                        . 'stored object now. No body.')
                ]
            ],
            '304',
            ['ETag']
        );
    }
    /**
     * The 412 and the 503 of a request with If-Match.
     *
     * @return array
     */
    private static function _preconditionResponses()
    {
        return self::_errorResponse(
            '412',
            _('If-Match does not name the stored object: it changed since '
                . 'the ETag was read (`request.precondition_failed`). The '
                . 'ETag header carries the current tag. Nothing was changed.')
        ) + self::_withHeaders(
            self::_errorResponse(
                '503',
                _('The object lock was not free in 5 seconds '
                    . '(`server.busy`). Retry after the Retry-After header.')
            ),
            '503',
            ['Retry-After']
        );
    }

    /**
     * Routes that answer with an unpaged list rather than a full page.
     *
     * @return array
     */
    private static function _rawArrayResponse()
    {
        return [
            '200' => [
                'description' => _('An unpaged list.'),
                'content' => [
                    'application/json' => [
                        'schema' => [
                            '$ref' => '#/components/schemas/ValueList'
                        ]
                    ]
                ]
            ]
        ];
    }

    /**
     * The /names answer: ValueList unversioned, NamedIdList on v1.
     *
     * @return array
     */
    private static function _namesResponse()
    {
        $response = self::_rawArrayResponse();
        if (self::$_v1) {
            $response['200']['content']['application/json']['schema']
                = ['$ref' => '#/components/schemas/NamedIdList'];
        }

        return $response;
    }

    /**
     * What /ids, /names and the other unpaged routes answer with.
     *
     * The rows sit under `data`, which is where every list route already
     * puts them. These routes used to answer with a bare top-level array,
     * and a bare array cannot be described to a code generator.
     *
     * It is not a naming problem, and that was worth being certain of
     * before changing a wire format. Five response shapes were generated
     * and compiled: an inline array, a $ref to a NAMED top-level array
     * schema, an inline array whose items are a named object, an array of
     * integers, and an object wrapping the array. The first four fail
     * identically; only the wrapper compiles. AutoRest emits no model for a
     * top-level array in any form, falls back to the only named schema on
     * the operation -- Error -- and then writes `.Count`, `[0]` and
     * `foreach` against it. 108 operations, 333 compile errors, out of a
     * generation run that reported zero warnings.
     *
     * The generated code is otherwise identical either way: it walks
     * `result` for an array and `result.Data` for a wrapper, and only needs
     * a property to walk. A PowerShell caller sees no difference, because
     * the cmdlet unwraps `data` itself and writes the rows to the pipeline.
     *
     * The element type stays `object`. Route::ids() projects whatever
     * getField names, one column or several, so a row is a scalar or an
     * object depending on the request. Narrowing it here would be a guess
     * that is wrong half the time.
     *
     * @return array
     */
    private static function _valueListSchema()
    {
        return [
            'type' => 'object',
            'description' => _('An unpaged list of values.'),
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'description' => _('One entry per row. The element '
                        . 'shape follows the requested fields: a scalar '
                        . 'when a single column is projected, an object '
                        . 'when several are.'),
                    // The ids route sends integers, so `object` alone was
                    // wrong for it (the contract walk found it). No `type`:
                    // an integer, a string or an object, by the projection.
                    'items' => [
                        'description' => _('An integer, a string or an object.')
                    ]
                ]
            ]
        ];
    }

    /**
     * The 400 description of the two boot PIN routes.
     *
     * @param bool $unattended True for the image route, which also refuses
     *                         an `unattended` that is not a boolean.
     *
     * @return string
     */
    private static function _pinBadMinutes($unattended = false)
    {
        // The maximum is a server setting, so the document names the
        // setting and its default, two fixed constants, and never the
        // value a server has set, which would vary by server.
        if ($unattended) {
            return sprintf(
                _('The body is not valid JSON, or minutes is not an integer '
                . 'from %d to FOG_BOOT_PIN_MAX_MINUTES (default %d), or the '
                . 'PIN would end too late to store, or unattended is not '
                . 'true or false.'),
                BootPin::MIN_MINUTES,
                BootPin::DEFAULT_MAX_MINUTES
            );
        }
        return sprintf(
            _('The body is not valid JSON, or minutes is not an integer '
            . 'from %d to FOG_BOOT_PIN_MAX_MINUTES (default %d), or the '
            . 'PIN would end too late to store.'),
            BootPin::MIN_MINUTES,
            BootPin::DEFAULT_MAX_MINUTES
        );
    }
    /**
     * The schema of an imaging engine, in a body of the two engine routes.
     *
     * @return array
     */
    private static function _engineSchema()
    {
        return [
            'type' => 'string',
            'enum' => [ImagingEngine::PARTCLONE, ImagingEngine::WIM]
        ];
    }
    /**
     * The schema of the job that deletes the data of an image and then changes
     * its engine, as ImageEngineJob::view() gives it (#3643).
     *
     * @return array
     */
    private static function _engineJobSchema()
    {
        return [
            'type' => 'object',
            'properties' => [
                'from' => self::_engineSchema(),
                'to' => self::_engineSchema(),
                'state' => [
                    'type' => 'string',
                    'description' => _('queued, files, archives, settling or failed. A client must accept a state it does not know.')
                ],
                'started' => [
                    'type' => 'boolean',
                    'description' => _('True when FOG started to delete, so files can be gone.')
                ],
                'message' => [
                    'type' => 'string',
                    'description' => _('What FOG does now, or why it waits or stopped.')
                ],
                'needsHelp' => [
                    'type' => 'boolean',
                    'description' => _('True when the change stopped. Retry it or cancel it.')
                ],
                'createdBy' => [
                    'type' => 'string',
                    'description' => _('The user who started it. Empty when FOG has no record of it.')
                ],
                'created' => [
                    'type' => 'string',
                    'description' => _('Y-m-d H:i:s, server storage zone. Empty when FOG has no record of it.')
                ],
                'updated' => [
                    'type' => 'string',
                    'description' => _('Y-m-d H:i:s, server storage zone. Empty when FOG has no record of it.')
                ],
                'canRetry' => ['type' => 'boolean'],
                'canCancel' => ['type' => 'boolean']
            ]
        ];
    }
    /**
     * The 202 of a route that starts such a job, or starts it again.
     *
     * @return array
     */
    private static function _engineJobResponse()
    {
        return [
            '202' => [
                'description' => _('FOG deletes the data later, and then changes the engine. `GET /image/{id}/engine` shows the progress.'),
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['job' => self::_engineJobSchema()]
                ]]]
            ]
        ];
    }
    /**
     * The schema of a storage pool, in an answer of the pool routes (#3128).
     *
     * @param bool $canBeOwn Whether it can be the own folder of the storage
     *                       node, which can have no ID.
     *
     * @return array
     */
    private static function _imagePoolSchema(bool $canBeOwn = false): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'] + ($canBeOwn ? [
                    'nullable' => true,
                    'description' => _('null for the own folder of the storage node when it has no record as a storage pool.')
                ] : []),
                'path' => ['type' => 'string']
            ]
        ];
    }
    /**
     * The schema of the folders that a cancel of a move can leave.
     *
     * @return array
     */
    private static function _imagePoolFolders(): array
    {
        return [
            'type' => 'array',
            'description' => _('The folders where files can stay after a cancel. FOG does not delete them.'),
            'items' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string'],
                    'incomplete' => [
                        'type' => 'boolean',
                        'description' => _('True when FOG started to delete the folder, so files can be gone.')
                    ]
                ]
            ]
        ];
    }
    /**
     * The schema of a move to another storage pool, as RouteImages gives it.
     *
     * @return array
     */
    private static function _imagePoolJobSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'nodeID' => ['type' => 'integer'],
                'from' => self::_imagePoolSchema(),
                'to' => self::_imagePoolSchema(),
                'state' => [
                    'type' => 'string',
                    'description' => _('queued, copying, staged, switched, retiring or failed. A client must accept a state it does not know.')
                ],
                'message' => [
                    'type' => 'string',
                    'description' => _('What FOG does now, or why it waits or stopped.')
                ],
                'needsHelp' => [
                    'type' => 'boolean',
                    'description' => _('True when the move stopped, or when the new files are missing.')
                ],
                'folders' => self::_imagePoolFolders(),
                'createdBy' => ['type' => 'string', 'nullable' => true],
                'created' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'updated' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'canRetry' => ['type' => 'boolean'],
                'canCancel' => ['type' => 'boolean']
            ]
        ];
    }
    /**
     * The 202 of a route that starts such a move, or starts it again.
     *
     * @return array
     */
    private static function _imagePoolJobResponse(): array
    {
        return [
            '202' => [
                'description' => _('FOG moves the files later. `GET /image/{id}/pools` shows the progress.'),
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['job' => self::_imagePoolJobSchema()]
                ]]]
            ]
        ];
    }
    /**
     * The optional request body of the two boot PIN routes.
     *
     * @param bool $unattended True for the image route, which adds the
     *                         `unattended` field. A session PIN is never
     *                         unattended, so its route does not list it.
     *
     * @return array
     */
    private static function _pinRequestBody($unattended = false)
    {
        $extra = !$unattended ? [] : [
            'unattended' => [
                'type' => 'boolean',
                'default' => false,
                'description' => _('True starts the deploy as soon as the '
                    . 'PIN is entered at the iPXE menu, with no "Deploy this '
                    . 'image?" screen. The disk checks still run. Any value '
                    . 'other than true or false is refused with 400.')
            ]
        ];
        return [
            'required' => false,
            'content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'properties' => [
                    'minutes' => [
                        'type' => 'integer',
                        'minimum' => BootPin::MIN_MINUTES,
                        // No static maximum: it is the server setting
                        // FOG_BOOT_PIN_MAX_MINUTES, and the document must
                        // not vary by server.
                        'description' => sprintf(
                            _('How many minutes this PIN works, from %d to '
                            . 'FOG_BOOT_PIN_MAX_MINUTES (default %d). Left '
                            . 'out, it is FOG_BOOT_PIN_MINUTES capped by '
                            . 'that maximum.'),
                            BootPin::MIN_MINUTES,
                            BootPin::DEFAULT_MAX_MINUTES
                        )
                    ]
                ] + $extra
            ]]]
        ];
    }

    /**
     * @return array
     */
    private static function _errorResponses()
    {
        return [
            '400' => [
                'description' => _('Bad request.'),
                'content' => self::_problemContent()
            ],
            '401' => [
                'description' => _('Authentication missing or invalid. A '
                    . 'Bearer token that expired answers with the problem '
                    . 'code auth.token_expired and a WWW-Authenticate: '
                    . 'Bearer error="invalid_token" header.'),
                'content' => self::_problemContent()
            ],
            '403' => [
                'description' => _('Authenticated but not permitted. When '
                    . 'only a Bearer token\'s scope list is missing the '
                    . 'permission, the answer also carries a '
                    . 'WWW-Authenticate: Bearer error="insufficient_scope", '
                    . 'scope="<permission>" header (RFC 6750 section 3.1).'),
                'content' => self::_problemContent()
            ],
            '404' => [
                'description' => _('No such object.'),
                'content' => self::_problemContent()
            ],
            '500' => [
                'description' => _('An internal error. The body carries a '
                    . 'request id, not the cause.'),
                'content' => self::_problemContent()
            ]
        ];
    }

    /**
     * The routes that carry no {class} segment.
     *
     * @return array
     */
    /**
     * The {key} path parameter shared by the three userpref operations.
     *
     * @return array
     */
    /**
     * The {id} path parameter shared by the saved-filter item operations.
     *
     * @return array
     */
    /**
     * An id/name list, as the share-target route returns.
     *
     * @return array
     */
    private static function _namedIdList()
    {
        return [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'name' => ['type' => 'string']
                ]
            ]
        ];
    }
    private static function _filterIdParam()
    {
        return [
            [
                'name' => 'id',
                'in' => 'path',
                'required' => true,
                'description' => _('The saved filter.'),
                'schema' => ['type' => 'integer']
            ]
        ];
    }
    /**
     * One saved filter as the list operation returns it.
     *
     * @return array
     */
    private static function _savedFilterSchema()
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'mine' => [
                    'type' => 'boolean',
                    'description' => _('You own it, so you may rename, '
                        . 're-share or delete it.')
                ],
                'global' => [
                    'type' => 'boolean',
                    'description' => _('Offered to every user on this grid.')
                ],
                'source' => [
                    'type' => 'string',
                    'enum' => ['mine', 'user', 'group', 'role', 'global'],
                    'description' => _('Why the caller can see it, most '
                        . 'specific grant first. A filter reachable several '
                        . 'ways is still returned once and reports only the '
                        . 'most specific reason.')
                ],
                'sharedBy' => [
                    'type' => 'string',
                    'description' => _('Username of whoever created it, on '
                        . 'filters the caller does not own. Empty when the '
                        . 'creator\'s account has since been deleted.')
                        . (self::$_v1
                            ? ' ' . _('An empty string, never null, when '
                                . 'there is no name.')
                            : '')
                ],
                'value' => [
                    'type' => 'string',
                    'description' => _('The filter state, opaque. It is '
                        . 'DataTables SearchBuilder\'s own serialization and '
                        . 'the server does not interpret it.')
                ],
                // Typed on v1 only (scorecard row 13): RFC 3339 in UTC, or
                // null when it was never modified.
                'modified' => self::$_v1
                    ? [
                        'type' => 'string',
                        'format' => 'date-time',
                        'nullable' => true,
                        'description' => _('When the filter was last '
                            . 'modified, or null.')
                    ]
                    : ['type' => 'string']
            ]
        ];
    }
    /**
     * The share-target lists, as sent and as returned.
     *
     * @param array $limit The `maxItems` of each list, for a request.
     *
     * @return array
     */
    private static function _shareTargetsSchema(array $limit = [])
    {
        $ids = [
            'type' => 'array',
            'items' => ['type' => 'integer']
        ] + $limit;

        return [
            'type' => 'object',
            'properties' => [
                'users' => $ids,
                'groups' => $ids,
                'roles' => $ids
            ]
        ];
    }
    private static function _prefKeyParam()
    {
        return [
            [
                'name' => 'key',
                'in' => 'path',
                'required' => true,
                'description' => _('The preference key. Namespaced by its '
                    . 'consumer -- a grid\'s saved state is stored under '
                    . '"dt.<table id>" -- so that two features cannot '
                    . 'collide on one name.'),
                'schema' => ['type' => 'string', 'maxLength' => 190]
            ]
        ];
    }
    private static function _fixedPaths()
    {
        $json = function ($schema, $desc) {
            return [
                '200' => [
                    'description' => $desc,
                    'content' => ['application/json' => ['schema' => $schema]]
                ]
            ];
        };
        // All four unisearch operations answer with one schema. Typed on
        // v1 only (scorecard row 13).
        $unisearchSchema = self::$_v1
            ? ['$ref' => '#/components/schemas/UnisearchResult']
            : ['type' => 'object'];
        $status = [
            'version' => ['type' => 'string'],
            'paging' => self::_pagingSchema(),
            'msg' => ['type' => 'string']
        ];
        // The unversioned document is frozen, so only v1 describes the key.
        if (self::$_v1) {
            $status['apiVersions'] = [
                'type' => 'array',
                'description' => _('The API versions this server has, oldest first. '
                    . 'Use the version your client was written for.'),
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'version' => ['type' => 'string', 'example' => 'v1'],
                        'stability' => [
                            'type' => 'string',
                            // No enum: a new value in a closed list would be
                            // a breaking change (ADR 0050, section 5).
                            'description' => _('`stable`: the version changes only by additions. '
                                . '`preview`: it can still change. Other values can be added.'),
                            'example' => 'stable'
                        ]
                    ]
                ]
            ];
        }
        return [
            '/system/info' => [
                'get' => self::_op(
                    '',
                    'status',
                    _('Server version and paging bounds'),
                    _('Unauthenticated. Also reachable as /system/status. The '
                        . 'cheap way to read the paging bounds -- the same '
                        . 'values appear as x-fog-paging on this document, '
                        . 'which is several hundred kilobytes larger.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => $status
                        ],
                        _('Version information and paging bounds.')
                    )
                )
            ],
            '/agent/v1/enroll' => [
                'get' => self::_op(
                    '',
                    'agentfeatures',
                    _('FOG Agent protocol features'),
                    _('Public and read-only. Over the existing HTTPS server '
                        . 'connection, advertises the AD directory identity and target-operation features. '
                        . 'This does not issue a certificate or change trust.'),
                    [
                        '200' => [
                            'description' => _('The server advertises AD directory identity and target-operation features.'),
                            'headers' => [
                                'X-FOG-Agent-Features' => [
                                    'description' => _('Comma-separated protocol feature tokens advertised by GET /agent/v1/enroll: directory-join-target-v1 (identity) and directory-task-operations-v1 (target operations).'),
                                    'schema' => [
                                        'type' => 'string',
                                        'example' => 'directory-join-target-v1, directory-task-operations-v1'
                                    ],
                                ]
                            ],
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['ok']],
                                    'features' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'string',
                                            'enum' => ['directory-join-target-v1', 'directory-task-operations-v1']
                                        ]
                                    ]
                                ]
                            ]]]
                        ]
                    ]
                ),
                'post' => self::_op(
                    '',
                    'agentenroll',
                    _('FOG Agent enrollment'),
                    _('Unauthenticated, because this is how an agent obtains '
                        . 'the client certificate it will authenticate with '
                        . 'afterward. The agent posts a certificate signing '
                        . 'request and its firmware identity; the server '
                        . 'resolves the machine the way iPXE registration '
                        . 'does and answers issued, pending or denied. Pending '
                        . 'is the normal first answer for a machine nobody has '
                        . 'approved yet -- the agent polls until an admin '
                        . 'decides on /agent/enrollment/{id}/{action}, an '
                        . 'enrollment token pre-approves it, or the server '
                        . 'itself imaged the host recently '
                        . '(FOG_AGENT_ENROLL_DEPLOY_WINDOW). A pending agent '
                        . 'can do nothing else: without a certificate no other '
                        . 'agent route accepts it. Protocol 1.'),
                    [
                        '200' => [
                            'description' => _('Issued. The certificate and '
                                . 'the host it binds to.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['issued']],
                                    'host_id' => ['type' => 'integer'],
                                    'certificate_pem' => [
                                        'type' => 'string',
                                        'description' => _('The leaf followed by the agent CA, PEM.')
                                    ],
                                    'not_after' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '202' => [
                            'description' => _('Pending an admin decision. '
                                . 'Poll again after retry_after seconds.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['pending']],
                                    'reason' => [
                                        'type' => 'string',
                                        'description' => _('Why it waits: unknown-host, '
                                            . 'known-host-no-agent, rebind, '
                                            . 'new-seat (new OS on a host '
                                            . 'that already has an agent), '
                                            . 'identity-conflict, reissue, '
                                            . 'seat-removed (an admin removed '
                                            . 'this key\'s seat).')
                                    ],
                                    'retry_after' => ['type' => 'integer']
                                ]
                            ]]]
                        ],
                        '400' => ['description' => _('The CSR is not a usable P-256 request, or a required field is missing.')],
                        '403' => ['description' => _('Denied by an admin. The agent backs off to hourly.')],
                        '409' => [
                            'description' => _('The request declares directory-join-target-v1 '
                                . 'inconsistently with the stored request for this key, or its '
                                . 'identity no longer resolves to one host. The request is not '
                                . 'changed; the agent enrolls again with a new key.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['error']],
                                    'reason' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '426' => ['description' => _('The agent speaks a protocol this server does not.')],
                        '503' => ['description' => _('Approved but the signer is unavailable; the agent retries.')]
                    ],
                    [],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['protocol', 'csr_pem', 'identity'],
                            'properties' => [
                                'protocol' => ['type' => 'integer', 'enum' => [1]],
                                'features' => [
                                    'type' => 'array',
                                    'description' => _('Optional. Declares directory-join-target-v1 to bind this request to a live directory identity.'),
                                    'items' => ['type' => 'string', 'enum' => ['directory-join-target-v1']]
                                ],
                                'agent_version' => ['type' => 'string'],
                                'os' => ['type' => 'string'],
                                'arch' => ['type' => 'string'],
                                'hostname' => ['type' => 'string'],
                                'identity' => [
                                    'type' => 'object',
                                    'description' => _('SMBIOS system UUID, system serial, '
                                        . 'board serial, chassis asset tag and the MAC list, '
                                        . 'as fog-agent identity prints them.')
                                ],
                                'csr_pem' => ['type' => 'string'],
                                'token' => [
                                    'type' => 'string',
                                    'description' => _('An enrollment token, if the installer was given one.')
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/agent/v1/identity/check' => [
                'post' => self::_op(
                    '',
                    'agentidentitycheck',
                    _('Check the live agent identity'),
                    _('Requires the existing fog-agent client certificate, '
                        . 'verified by the web server and bound to its host '
                        . 'principal. Resolves the supplied live identity '
                        . 'without check-in, inventory, AD or certificate '
                        . 'writes. host_id is the resolved host only when '
                        . 'the identity matched; otherwise it is 0.'),
                    [
                        '200' => [
                            'description' => _('The live identity matches the certificate principal.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['ok']],
                                    'identity' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'status' => ['type' => 'string', 'enum' => ['matched']],
                                            'host_id' => ['type' => 'integer'],
                                            'principal_host_id' => ['type' => 'integer']
                                        ]
                                    ]
                                ]
                            ]]]
                        ],
                        '400' => [
                            'description' => _('The identity or required AD directory feature declaration is invalid.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['blocked']],
                                    'reason' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '401' => ['description' => _('No verified client certificate, or one bound to no live host.')],
                        '409' => [
                            'description' => _('Identity mismatch, conflict or unresolved live identity. host_id is 0.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['identity_blocked']],
                                    'identity' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'status' => ['type' => 'string', 'enum' => ['mismatch', 'conflict', 'unresolved']],
                                            'host_id' => ['type' => 'integer'],
                                            'principal_host_id' => ['type' => 'integer']
                                        ]
                                    ]
                                ]
                            ]]]
                        ]
                    ],
                    [],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['identity', 'features'],
                            'properties' => [
                                'identity' => [
                                    'type' => 'object',
                                    'description' => _('The live SMBIOS and MAC identity reported by fog-agent.'),
                                    'properties' => [
                                        'system_uuid' => ['type' => 'string'],
                                        'system_serial' => ['type' => 'string'],
                                        'board_serial' => ['type' => 'string'],
                                        'chassis_asset' => ['type' => 'string'],
                                        'smbios_version' => ['type' => 'string'],
                                        'memory_serials' => ['type' => 'array', 'items' => ['type' => 'string']],
                                        'macs' => ['type' => 'array', 'items' => ['type' => 'string']],
                                        'warnings' => ['type' => 'array', 'items' => ['type' => 'string']]
                                    ]
                                ],
                                'features' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'string', 'enum' => ['directory-join-target-v1']]
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/agent/v1/directory/rejoin/start' => [
                'post' => self::_op(
                    '',
                    'agentrejoinstart',
                    _('Start one directory rejoin attempt'),
                    _('Requires the existing fog-agent client certificate, '
                        . 'verified and bound to its host principal. A valid '
                        . 'ready plan is durably claimed before its existing '
                        . 'directory credential and rejoin plan are returned. '
                        . 'A repeated start does not return the credential again.'),
                    [
                        '200' => [
                            'description' => _('The one-shot start was claimed; includes the directory credential and public rejoin plan.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['ok']],
                                    'directory' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'domain' => ['type' => 'string'],
                                            'username' => ['type' => 'string'],
                                            'password' => [
                                                'type' => 'string',
                                                'description' => _('Sensitive one-shot credential; returned only after the mTLS host has claimed the ready attempt.')
                                            ],
                                            'ou' => ['type' => 'string'],
                                            'reboot' => ['type' => 'boolean'],
                                            'rejoin' => [
                                                'type' => 'object',
                                                'required' => ['task_id'],
                                                'properties' => [
                                                    'attempt_id' => ['type' => 'string'],
                                                    'host_id' => ['type' => 'integer'],
                                                    'version' => ['type' => 'integer', 'enum' => [2]],
                                                    'config_revision' => ['type' => 'string'],
                                                    'phase' => ['type' => 'string'],
                                                    'name' => ['type' => 'string'],
                                                    'domain' => ['type' => 'string'],
                                                    'operation' => ['type' => 'string', 'enum' => ['rebind', 'rename', 'join']],
                                                    'mode' => ['type' => 'string', 'enum' => ['existing', 'create', 'rename', 'join']],
                                                    'task_id' => ['type' => 'integer', 'minimum' => 0],
                                                    'expected_current' => ['type' => 'string'],
                                                    'expected_pending' => ['type' => 'string'],
                                                    'dc' => ['type' => 'string'],
                                                    'target' => [
                                                        'type' => 'object',
                                                        'nullable' => true,
                                                        'description' => _('Existing Rebind and ordinary Rename pin the existing computer object\'s GUID/SID. Target is null for Create before the computer account exists and for Workgroup Join.'),
                                                        'properties' => [
                                                            'guid' => ['type' => 'string'],
                                                            'sid' => ['type' => 'string'],
                                                            'dn' => ['type' => 'string'],
                                                            'account' => ['type' => 'string'],
                                                            'dns' => ['type' => 'string'],
                                                            'uac' => ['type' => 'integer'],
                                                            'pwd_last_set' => ['type' => 'string'],
                                                            'spns' => ['type' => 'array', 'items' => ['type' => 'string']]
                                                        ]
                                                    ],
                                                    'reason' => ['type' => 'string']
                                                ]
                                            ]
                                        ]
                                    ]
                                ]
                            ]]]
                        ],
                        '400' => [
                            'description' => _('The request body is invalid.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['blocked']],
                                    'reason' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '401' => ['description' => _('No verified client certificate, or one bound to no live host.')],
                        '409' => [
                            'description' => _('The plan is no longer ready or its host, identity, configuration or directory records changed. The reason codes include these: an OU placement request that may have run still holds the same computer object (directory_placement_target_protected).'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['blocked']],
                                    'reason' => ['type' => 'string']
                                ]
                            ]]]
                        ]
                    ],
                    [],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['attempt_id', 'config_revision', 'target_guid', 'operation', 'task_id'],
                            'properties' => [
                                'attempt_id' => ['type' => 'string'],
                                'config_revision' => ['type' => 'string'],
                                'target_guid' => ['type' => 'string', 'format' => 'uuid', 'nullable' => true],
                                'operation' => [
                                    'type' => 'string',
                                    'enum' => ['rebind', 'rename', 'join'],
                                    'description' => _('Must match the operation in the current ready plan.')
                                ],
                                'task_id' => ['type' => 'integer', 'minimum' => 0]
                            ]
                        ]]]
                    ]
                ) + ['security' => []]
            ],
            '/agent/v1/poll' => [
                'post' => self::_op(
                    '',
                    'agentpoll',
                    _('FOG Agent poll'),
                    _('Authenticated by the client certificate enrollment '
                        . 'issued, verified by the web server and bound to '
                        . 'the host by its key fingerprint before the route '
                        . 'runs; no token or session applies. Records the '
                        . 'check-in and answers with the revision of the '
                        . 'host\'s desired state, plus the state itself when '
                        . 'the applied revision the agent sent is not '
                        . 'current or it asked for it. The revision is '
                        . 'opaque: compared for equality, never parsed. A '
                        . 'certificate that no longer binds to a live host '
                        . 'gets 401, which tells the agent to enroll again. '
                        . 'The request may also carry facts about the host -- '
                        . 'hardware inventory, the installed-program list -- '
                        . 'sent only when their content hash moved or the '
                        . 'answer asked; the same conditional as the state, '
                        . 'run in the other direction.'),
                    [
                        '200' => [
                            'description' => _('The host this certificate is, '
                                . 'the revision of its desired state, and the '
                                . 'state when it is not what the agent applied.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['ok']],
                                    'protocol' => ['type' => 'integer'],
                                    'host' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'id' => ['type' => 'integer'],
                                            'name' => ['type' => 'string']
                                        ]
                                    ],
                                    'revision' => ['type' => 'string'],
                                    'poll_interval' => ['type' => 'integer'],
                                    'server_time' => ['type' => 'string'],
                                    'directory_check' => [
                                        'type' => 'object',
                                        'nullable' => true,
                                        'description' => _('Read-only context for the directory-task-operations-v1 observation. Present only when the poll declares directory-task-operations-v1 and the host is eligible for observation; null when no check is requested.'),
                                        'required' => ['name', 'domain', 'dc', 'revision'],
                                        'properties' => [
                                            'name' => ['type' => 'string'],
                                            'domain' => ['type' => 'string'],
                                            'dc' => ['type' => 'string'],
                                            'revision' => ['type' => 'string']
                                        ]
                                    ],
                                    'directory_rejoin' => [
                                        'type' => 'object',
                                        'nullable' => true,
                                        'description' => _('Directory-task-operations-v1 plan; absent or null when no operation is planned.'),
                                        'anyOf' => [
                                            [
                                                'required' => ['phase', 'reason'],
                                                'properties' => [
                                                    'phase' => ['type' => 'string', 'enum' => ['blocked']],
                                                    'reason' => ['type' => 'string']
                                                ]
                                            ],
                                            [
                                                'required' => ['version', 'attempt_id', 'operation', 'task_id'],
                                                'properties' => [
                                                    'phase' => ['type' => 'string', 'enum' => ['ready', 'started', 'awaiting_reboot', 'verified', 'failed', 'unknown']]
                                                ]
                                            ]
                                        ],
                                        'properties' => [
                                            'version' => ['type' => 'integer', 'enum' => [2]],
                                            'operation' => ['type' => 'string', 'enum' => ['rebind', 'rename', 'join']],
                                            'task_id' => ['type' => 'integer', 'minimum' => 0],
                                            'attempt_id' => ['type' => 'string'],
                                            'host_id' => ['type' => 'integer'],
                                            'config_revision' => ['type' => 'string'],
                                            'phase' => ['type' => 'string'],
                                            'name' => ['type' => 'string'],
                                            'domain' => ['type' => 'string'],
                                            'mode' => ['type' => 'string', 'enum' => ['existing', 'create', 'rename', 'join']],
                                            'expected_current' => ['type' => 'string'],
                                            'expected_pending' => ['type' => 'string'],
                                            'dc' => ['type' => 'string'],
                                            'target' => [
                                                'type' => 'object',
                                                'nullable' => true,
                                                'description' => _('The confirmed existing Target pin, or null before creation is confirmed.'),
                                                'additionalProperties' => true
                                            ],
                                            'reason' => ['type' => 'string']
                                        ]
                                    ],
                                    'directory_hold' => ['type' => 'boolean'],
                                    'state' => [
                                        'type' => 'object',
                                        'description' => _('The desired state: revision, '
                                            . 'capabilities, and one block per capability '
                                            . 'listed. Absent when the agent is current.'),
                                        'properties' => [
                                            'revision' => ['type' => 'string'],
                                            'capabilities' => [
                                                'type' => 'array',
                                                'items' => ['type' => 'string']
                                            ],
                                            'task' => [
                                                'type' => 'object',
                                                'nullable' => true,
                                                'description' => _('The imaging or other task '
                                                    . 'that needs the host to boot for it, with '
                                                    . 'the taskreboot capability. Null when none '
                                                    . 'waits.'),
                                                'properties' => [
                                                    'id' => ['type' => 'integer'],
                                                    'type' => ['type' => 'string'],
                                                    'force' => ['type' => 'boolean'],
                                                    'winpe' => [
                                                        'type' => 'object',
                                                        'description' => _('The WinPE media the '
                                                            . 'agent may stage for a WIM imaging '
                                                            . 'task on a Windows seat, when a '
                                                            . 'storage node can serve the task '
                                                            . 'over HTTPS. Absent in every other '
                                                            . 'case; the agent then uses PXE.'),
                                                        'required' => ['id', 'files', 'config'],
                                                        'properties' => [
                                                            'id' => ['type' => 'integer'],
                                                            'files' => [
                                                                'type' => 'object',
                                                                'description' => _('The wim, sdi '
                                                                    . 'and bcd files, and the FOG '
                                                                    . 'script and winpeshl.ini '
                                                                    . 'that PXE injects. Each path '
                                                                    . 'is relative to the FOG web '
                                                                    . 'root.'),
                                                                'required' => [
                                                                    'wim', 'sdi', 'bcd', 'script', 'shell'
                                                                ],
                                                                'properties' => array_fill_keys(
                                                                    ['wim', 'sdi', 'bcd', 'script', 'shell'],
                                                                    [
                                                                        'type' => 'object',
                                                                        'required' => [
                                                                            'path', 'sha256', 'size'
                                                                        ],
                                                                        'properties' => [
                                                                            'path' => ['type' => 'string'],
                                                                            'sha256' => ['type' => 'string'],
                                                                            'size' => ['type' => 'integer']
                                                                        ]
                                                                    ]
                                                                )
                                                            ],
                                                            'config' => [
                                                                'type' => 'object',
                                                                'description' => _('The fog.ini '
                                                                    . 'values service/winpe/config.php '
                                                                    . 'serves, without ip.'),
                                                                'required' => ['web', 'pin', 'protocol'],
                                                                'properties' => [
                                                                    'web' => ['type' => 'string'],
                                                                    'pin' => ['type' => 'string'],
                                                                    'protocol' => ['type' => 'string'],
                                                                    'fogmac' => [
                                                                        'type' => 'string',
                                                                        'description' => _('The MAC address by '
                                                                            . 'which WinPE asks for the task of '
                                                                            . 'this host.')
                                                                    ],
                                                                    'fogtaskid' => [
                                                                        'type' => 'string',
                                                                        'description' => _('The ID of the task '
                                                                            . 'that WinPE runs.')
                                                                    ]
                                                                ]
                                                            ]
                                                        ]
                                                    ]
                                                ]
                                            ]
                                        ],
                                        'additionalProperties' => true
                                    ],
                                    'want_inventory' => [
                                        'type' => 'boolean',
                                        'description' => _('The server holds no hardware '
                                            . 'inventory hash for this host and wants the '
                                            . 'block on the next poll.')
                                    ],
                                    'want_software' => [
                                        'type' => 'boolean',
                                        'description' => _('The server holds no installed-'
                                            . 'software hash for this host and wants the '
                                            . 'list on the next poll.')
                                    ],
                                    'collect_facts' => [
                                        'type' => 'boolean',
                                        'description' => _('Whether this install collects '
                                            . 'facts at all (FOG_AGENT_INVENTORY_ENABLED). '
                                            . 'Always present: an agent cannot tell an '
                                            . 'absent boolean from a false one, and absent '
                                            . 'has to mean a server that predates the '
                                            . 'field rather than one that turned collection '
                                            . 'off. False stops the agent gathering.')
                                    ]
                                ]
                            ]]]
                        ],
                        '401' => ['description' => _('No verified client certificate, or one bound to no live host.')],
                        '503' => ['description' => _('The database refused a write. A part of the report may be stored; the agent sends all of it again on its next poll.')]
                    ],
                    [],
                    [
                        'description' => _('May be sent with Content-Encoding: gzip; a '
                            . 'host\'s software list is a few hundred KB of JSON and about '
                            . 'a tenth of that compressed.'),
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'properties' => [
                                'agent_version' => ['type' => 'string'],
                                'applied_revision' => ['type' => 'string'],
                                'hostname' => [
                                    'type' => 'string',
                                    'description' => _('The name of the machine itself. The server renames the host to it only when FOG_AGENT_NAME_FROM_CLIENT is on, Hostname Changer and AD join are off for the host, and the request comes from the host directory seat.')
                                ],
                                'want_state' => ['type' => 'boolean'],
                                'features' => [
                                    'type' => 'array',
                                    'description' => _('Windows directory polls declare directory-join-target-v1 and directory-task-operations-v1 when supported. directory-cleared-failure-v1 says the agent reads a ready plan\'s cleared_attempt and archives the failed marker it names.'),
                                    'items' => ['type' => 'string', 'enum' => ['directory-join-target-v1', 'directory-task-operations-v1', 'directory-cleared-failure-v1']]
                                ],
                                'directory_attempt' => [
                                    'type' => 'object',
                                    'x-required-when-feature' => 'directory-task-operations-v1',
                                    'required' => ['phase', 'attempt_id', 'host_id', 'fingerprint'],
                                    'properties' => [
                                        'phase' => ['type' => 'string', 'enum' => ['none', 'unreadable', 'reserved', 'may_have_run', 'unknown', 'failed', 'awaiting_reboot', 'verified']],
                                        'attempt_id' => ['type' => 'string'],
                                        'host_id' => ['type' => 'integer'],
                                        'fingerprint' => ['type' => 'string']
                                    ]
                                ],
                                'directory_observation' => [
                                    'type' => 'object',
                                    'description' => _('Optional read-only Windows observation sent in response to directory_check. It carries no credentials.'),
                                    'required' => ['revision', 'dc', 'dc_reachable', 'current_name', 'pending_name', 'domain', 'netbios', 'role', 'secure_channel', 'boot'],
                                    'properties' => [
                                        'revision' => ['type' => 'string'],
                                        'dc' => ['type' => 'string'],
                                        'dc_reachable' => ['type' => 'boolean'],
                                        'current_name' => ['type' => 'string'],
                                        'pending_name' => ['type' => 'string'],
                                        'domain' => ['type' => 'string'],
                                        'netbios' => ['type' => 'string'],
                                        'role' => ['type' => 'string'],
                                        'secure_channel' => ['type' => 'string', 'enum' => ['true', 'false', 'unknown']],
                                        'boot' => [
                                            'type' => 'object',
                                            'required' => ['marker', 'started'],
                                            'properties' => [
                                                'marker' => ['type' => 'string'],
                                                'started' => ['type' => 'string']
                                            ]
                                        ]
                                    ]
                                ],
                                'inventory' => [
                                    'type' => 'object',
                                    'description' => _('Hardware facts, sent only when the '
                                        . 'agent\'s own content hash for them moved or the '
                                        . 'server asked. Absent means nothing new, never '
                                        . 'nothing there.'),
                                    'additionalProperties' => ['type' => 'string']
                                ],
                                'software' => [
                                    'type' => 'array',
                                    'description' => _('The host\'s complete installed-'
                                        . 'program list, sent on the same terms as '
                                        . 'inventory. Complete by contract: anything '
                                        . 'installed and absent from it is marked removed.'),
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'name' => ['type' => 'string'],
                                            'version' => ['type' => 'string'],
                                            'publisher' => ['type' => 'string'],
                                            'source' => ['type' => 'string'],
                                            'arch' => ['type' => 'string'],
                                            'install_date' => ['type' => 'string']
                                        ]
                                    ]
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/agent/v1/result' => [
                'post' => self::_op(
                    '',
                    'agentresult',
                    _('FOG Agent capability result'),
                    _('What the agent did with one capability at one '
                        . 'revision, recorded on the host as agent.result; '
                        . 'or, with item, what happened to one thing under '
                        . 'the capability (a snapin task, a software entry), '
                        . 'answered with the outcome the agent acts on. One '
                        . 'route for every kind of report. Same gate as poll.'),
                    [
                        '200' => [
                            'description' => _('Recorded; outcome present for an item report.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string'],
                                    'outcome' => ['type' => 'string', 'enum' => ['success', 'reboot', 'retry', 'reboot_rerun', 'failed']]
                                ]
                            ]]]
                        ],
                        '400' => ['description' => _('Unknown capability or status, or an item for a capability with no item reports. For a directory rejoin result (the item carries attempt_id), also an item status other than awaiting_reboot, verified, failed or unknown.')],
                        '401' => ['description' => _('No verified client certificate, or one bound to no live host.')],
                        '404' => ['description' => _('The item is not a live row of this host.')],
                        '409' => [
                            'description' => _('A directory rejoin result the server refuses. The reason codes include these: it names another attempt, revision, task or fingerprint than the stored plan (rejoin_result_mismatch), arrives out of order (rejoin_result_out_of_order), changed meanwhile (rejoin_result_changed), reports a native failure as success (rejoin_native_success_required), finds a different or unverifiable directory account (rejoin_target_changed, rename_identity_unverified, rename_target_unverified), or reports verified without a healthy secure channel, a changed boot, the planned name and the planned domain (rejoin_verification_incomplete). A directory outage or a lookup error (rejoin_directory_unavailable, rejoin_lookup_failed), a concurrent change (rejoin_plan_changed, rejoin_deadlock_retry) or an unreadable stored state (rejoin_state_invalid) is also a 409; retry later. Nothing is recorded.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['error']],
                                    'error' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '503' => ['description' => _('The database refused a write. Nothing was recorded; the agent sends the result again.')]
                    ],
                    [],
                    [
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['revision', 'capability', 'status'],
                            'properties' => [
                                'revision' => ['type' => 'string'],
                                'capability' => ['type' => 'string'],
                                'status' => ['type' => 'string', 'enum' => ['applied', 'unchanged', 'pending_reboot', 'pending', 'failed']],
                                'detail' => ['type' => 'string'],
                                'item' => [
                                    'type' => 'object',
                                    'required' => ['id', 'status'],
                                    'properties' => [
                                        'id' => [
                                            'type' => 'integer',
                                            'description' => _('The row the report is about; for a directory rejoin result, the host\'s own id.')
                                        ],
                                        'status' => [
                                            'type' => 'string',
                                            'description' => _('For a directory rejoin result: awaiting_reboot, verified, failed or unknown.')
                                        ],
                                        'exit_code' => ['type' => 'integer'],
                                        'installed_version' => ['type' => 'string'],
                                        'details' => ['type' => 'string'],
                                        'task_id' => ['type' => 'integer'],
                                        'netbios' => ['type' => 'string'],
                                        'attempt_id' => [
                                            'type' => 'string',
                                            'description' => _('Directory rejoin result: the attempt the start returned. An item that carries it is recorded against that attempt.')
                                        ],
                                        'config_revision' => ['type' => 'string', 'description' => _('Directory rejoin result: the config revision of the plan.')],
                                        'native_status' => ['type' => 'integer', 'description' => _('Directory rejoin result: the Windows API status; 0 is required for awaiting_reboot and verified.')],
                                        'secure_channel' => ['type' => 'string', 'description' => _('Directory rejoin result: healthy is required for verified.')],
                                        'boot_changed' => ['type' => 'boolean', 'description' => _('Directory rejoin result: true is required for verified.')],
                                        'current_name' => ['type' => 'string', 'description' => _('Directory rejoin result: the computer name now in effect; must equal the planned name for verified.')],
                                        'domain' => ['type' => 'string', 'description' => _('Directory rejoin result: the domain now joined; with netbios, must equal the planned domain for verified.')]
                                    ]
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/agent/v1/payload/{capability}/{id}' => [
                'get' => self::_op(
                    '',
                    'agentpayload',
                    _('FOG Agent payload'),
                    _('The bytes behind one thing under a capability. For '
                        . 'snapin, the file for one task of the host\'s own '
                        . 'job; fetching it marks the task in progress. For '
                        . 'software, the file of a snapin that one of the '
                        . 'host\'s own snapin software entries runs; the id is '
                        . 'a snapin id and nothing is marked. One '
                        . 'route for every kind of payload. Same gate as poll.'),
                    [
                        '200' => [
                            'description' => _('The payload bytes.'),
                            'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]
                        ],
                        '401' => ['description' => _('No verified client certificate, or one bound to no live host.')],
                        '404' => ['description' => _('No payloads for the capability, or not a live row of this host.')],
                        '503' => ['description' => _('No storage node can serve the file.')]
                    ],
                    [
                        [
                            'name' => 'capability',
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'string', 'enum' => ['snapin', 'software', 'update']]
                        ],
                        self::_idParameter()
                    ]
                )
            ],
            '/agent/v1/renew' => [
                'post' => self::_op(
                    '',
                    'agentrenew',
                    _('FOG Agent certificate renewal'),
                    _('Over the certificate being renewed: the same gate as '
                        . 'poll binds the caller to its host, and the body '
                        . 'carries a request for the same key. The answer is '
                        . 'the enroll "issued" shape. A request for any other '
                        . 'key is refused; a key change goes through enroll '
                        . 'and an admin.'),
                    [
                        '200' => [
                            'description' => _('The renewed certificate, leaf then chain.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['issued']],
                                    'host_id' => ['type' => 'integer'],
                                    'certificate_pem' => ['type' => 'string'],
                                    'not_after' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '400' => ['description' => _('Not a certificate request, or one for a key other than the one this certificate proved.')],
                        '401' => ['description' => _('No verified client certificate, or one bound to no live host.')],
                        '503' => ['description' => _('The signing helper is not available on this server.')]
                    ],
                    [],
                    [
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['csr_pem'],
                            'properties' => [
                                'csr_pem' => ['type' => 'string']
                            ]
                        ]]]
                    ]
                )
            ],
            '/fos/v1/task/progress' => [
                'post' => self::_op(
                    '',
                    'fostaskprogress',
                    _('FOS imaging progress'),
                    _('Posted by FOS while it images a disk. No token or '
                        . 'session applies: the body carries the MAC of a '
                        . 'registered host and the report token that '
                        . 'hostinfo.php issued for its task. The values are '
                        . 'numbers; the server formats the text the task list '
                        . 'shows. On a capture, partition_bytes is added to '
                        . 'the image size. A hostless task has no report '
                        . 'token and posts to service/progress.php instead.'),
                    [
                        '200' => [
                            'description' => _('The progress was stored.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['ok']]
                                ]
                            ]]]
                        ],
                        '401' => ['description' => _('Unknown host, no active task, or a missing or wrong report token.')],
                        '409' => ['description' => _('The task is not an imaging task, or its image is not valid.')],
                        '422' => ['description' => _('A field is missing or out of range. The reason names it.')]
                    ],
                    [],
                    [
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['mac', 'fogreporttoken', 'bytes_done', 'bytes_total', 'rate_bps', 'elapsed_s', 'remaining_s'],
                            'properties' => [
                                'mac' => ['type' => 'string'],
                                'fogreporttoken' => ['type' => 'string', 'writeOnly' => true, 'description' => _('The report token of the host\'s task: 64 lowercase hex characters.')],
                                'bytes_done' => ['type' => 'integer', 'minimum' => 0],
                                'bytes_total' => ['type' => 'integer', 'minimum' => 0],
                                'rate_bps' => ['type' => 'integer', 'minimum' => 0, 'description' => _('Bytes a second.')],
                                'elapsed_s' => ['type' => 'integer', 'minimum' => 0],
                                'remaining_s' => ['type' => 'integer', 'minimum' => 0],
                                'percent' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'description' => _('Worked out from the bytes when absent.')],
                                'link_mbps' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 400000],
                                'partition_bytes' => ['type' => 'integer', 'minimum' => 1, 'description' => _('The size of the partition a capture reads.')]
                            ]
                        ]]]
                    ]
                ) + ['security' => []]
            ],
            '/fos/v1/task/screen' => [
                'post' => self::_op(
                    '',
                    'fostaskscreen',
                    _('FOS text screen'),
                    _('Posted by FOS while a task runs, so that the task list '
                        . 'can show the screen of the computer. No token or '
                        . 'session applies: the body carries the MAC of a '
                        . 'registered host and the report token of its task. '
                        . 'The server keeps the last screen only.'),
                    [
                        '200' => [
                            'description' => _('The screen was stored.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'status' => ['type' => 'string', 'enum' => ['ok']],
                                    'next_s' => ['type' => 'integer', 'description' => _('The seconds to wait before the next post.')]
                                ]
                            ]]]
                        ],
                        '401' => ['description' => _('Unknown host, no active task, or a missing or wrong report token.')],
                        '409' => ['description' => _('The task is a debug task.')],
                        '422' => ['description' => _('A field is missing or out of range. The reason names it.')]
                    ],
                    [],
                    [
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['mac', 'fogreporttoken', 'rows', 'cols', 'screen'],
                            'properties' => [
                                'mac' => ['type' => 'string'],
                                'fogreporttoken' => ['type' => 'string', 'writeOnly' => true, 'description' => _('The report token of the host\'s task: 64 lowercase hex characters.')],
                                'rows' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300],
                                'cols' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 600],
                                'screen' => ['type' => 'string', 'maxLength' => 262144, 'description' => _('Base64 of gzip data with two bytes for each position: the character and its color.')]
                            ]
                        ]]]
                    ]
                ) + ['security' => []]
            ],
            '/agent/enrollments' => [
                'get' => self::_op(
                    '',
                    'agentenrollments',
                    self::$_v1 ? _('Pending or denied agent enrollments') : _('Pending agent enrollments'),
                    _('The enrollments of the hosts in the caller\'s sites that '
                        . 'still wait for a decision, without the CSR. One with '
                        . 'no host is listed when a host in those sites, and no '
                        . 'host outside them, has one of its MAC addresses. A '
                        . 'caller with no site limit gets all of them. An '
                        . 'identity that is much larger than an agent sends '
                        . 'is cut to the fields that name the machine. A usual '
                        . 'one is cut too when the identities before it fill '
                        . 'the size limit of the list. When many are cut, the '
                        . 'last of them have no MAC addresses. '
                        . 'Nothing in a row says '
                        . 'that its identity is cut. What the Pending Agents '
                        . 'page reads.') . (self::$_v1
                        ? ' ' . _('The denied view includes its decision version and denial time.') : ''),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'data' => ['type' => 'array', 'items' => ['type' => 'object']],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        self::$_v1 ? _('Enrollment rows for the selected state.') : _('Pending enrollment rows.')
                    ),
                    self::$_v1 ? [[
                        'name' => 'state',
                        'in' => 'query',
                        'schema' => ['type' => 'string', 'enum' => ['pending', 'denied'], 'default' => 'pending']
                    ]] : []
                )
            ],
            '/agent/tokens' => [
                'get' => self::_op(
                    '',
                    'agenttokens',
                    _('Agent enrollment tokens'),
                    _('Every enrollment token with its remaining uses and '
                        . 'expiry, never the token itself. What the Agent '
                        . 'Tokens page reads.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'data' => ['type' => 'array', 'items' => ['type' => 'object']],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('Token rows.')
                    )
                )
            ],
            '/agent/token' => [
                'post' => self::_op(
                    '',
                    'agenttokenmint',
                    _('Mint an agent enrollment token'),
                    _('Returns the token exactly once; only its hash is '
                        . 'stored. An expiry is required. uses is how many '
                        . 'enrollments it approves, or -1 for unlimited '
                        . 'until it expires. Audited as agent.token.'),
                    [
                        '200' => [
                            'description' => _('The token.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'name' => ['type' => 'string'],
                                    'token' => ['type' => 'string'],
                                    'expires' => ['type' => 'string'],
                                    'msg' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '400' => ['description' => _('A missing name, a bad use count, or an expiry that is not in the future.')]
                    ],
                    [],
                    [
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['name', 'expires'],
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'uses' => ['type' => 'integer', 'default' => 1],
                                'expires' => ['type' => 'string', 'description' => _('Y-m-d H:i:s, server time.')]
                            ]
                        ]]]
                    ]
                )
            ],
            '/agent/token/{id}' => [
                'delete' => self::_op(
                    '',
                    'agenttokenrevoke',
                    _('Revoke an agent enrollment token'),
                    _('The row goes, so the token can never match again. '
                        . 'Audited as agent.token.'),
                    [
                        '200' => ['description' => _('Revoked.')],
                        '404' => ['description' => _('No such token.')]
                    ],
                    [self::_idParameter()]
                )
            ],
            '/multicastsession/{id}/pin' => [
                'post' => self::_op(
                    '',
                    'multicastsessionpin',
                    _('Request a boot PIN for a multicast session'),
                    sprintf(
                        _('Returns the PIN exactly once; only its hash is '
                        . 'stored. At the iPXE menu a technician picks '
                        . '"Join Multicast Session by PIN" and types only '
                        . 'the PIN. The PIN expires after the optional '
                        . '`minutes` in the body (%d to '
                        . 'FOG_BOOT_PIN_MAX_MINUTES, default %d), or '
                        . 'after FOG_BOOT_PIN_MINUTES capped by that '
                        . 'maximum if none is given, and opens '
                        . 'this session only. A task made by that '
                        . 'join is owned by the user who requested the PIN. '
                        . 'Needs the Multi-Cast task type as well as '
                        . 'task.task. Audited as bootpin.issued.'),
                        BootPin::MIN_MINUTES,
                        BootPin::DEFAULT_MAX_MINUTES
                    ),
                    [
                        '201' => [
                            'description' => _('The PIN.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'pin' => ['type' => 'string'],
                                    'expires' => [
                                        'type' => 'string',
                                        'description' => _('Y-m-d H:i:s, server storage zone.')
                                    ]
                                ]
                            ]]]
                        ],
                        '400' => ['description' => self::_pinBadMinutes()],
                        '404' => [
                            'description' => _('No such multicast session, or it has hosts outside your sites.')
                        ]
                    ] + self::_conflictResponse(
                        _('The session was canceled, has finished, or '
                            . 'has started and takes no one else.')
                    ),
                    [self::_idParameter()],
                    self::_pinRequestBody()
                )
            ],
            '/image/{id}/pin' => [
                'post' => self::_op(
                    '',
                    'imagepin',
                    _('Request a boot PIN for an image'),
                    sprintf(
                        _('This response is the only time the API returns '
                        . 'the PIN. The hash is always stored. When the '
                        . 'server has a reveal key it also keeps an '
                        . 'encrypted copy, and a holder of bootpin.reveal '
                        . 'can show the PIN again in Boot PINs. At the '
                        . 'iPXE menu a technician picks '
                        . '"Deploy Image by PIN" and types only the PIN. '
                        . 'The PIN expires after the optional `minutes` in '
                        . 'the body (%d to FOG_BOOT_PIN_MAX_MINUTES, default '
                        . '%d), or after FOG_BOOT_PIN_MINUTES capped by '
                        . 'that maximum if none is given, and '
                        . 'deploys this image only, to any host that uses '
                        . 'it before then. The host\'s own assigned image '
                        . 'does not change. With `unattended` true in the '
                        . 'body the deploy starts with no confirmation '
                        . 'screen. A task made by that deploy is '
                        . 'owned by the user who requested the PIN. Needs '
                        . 'the Deploy task type as well as task.task. '
                        . 'Audited as bootpin.issued.'),
                        BootPin::MIN_MINUTES,
                        BootPin::DEFAULT_MAX_MINUTES
                    ),
                    [
                        '201' => [
                            'description' => _('The PIN.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'pin' => ['type' => 'string'],
                                    'expires' => [
                                        'type' => 'string',
                                        'description' => _('Y-m-d H:i:s, server storage zone.')
                                    ]
                                ]
                            ]]]
                        ],
                        '400' => ['description' => self::_pinBadMinutes(true)],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('The image is not enabled.')
                    ),
                    [self::_idParameter()],
                    self::_pinRequestBody(true)
                )
            ],
            '/image/{id}/integrity' => [
                'get' => self::_op(
                    '',
                    'imageintegrity',
                    _('Get the integrity result of an image'),
                    self::_integrityRowsText(),
                    [
                        '200' => self::_integrityRowsResponse(
                            _('One row for each storage node of each storage group of the image.')
                        ),
                        '404' => ['description' => _('No such image.')]
                    ],
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/verify' => [
                'post' => self::_op(
                    '',
                    'imageverify',
                    _('Verify an image on every storage node'),
                    _('Asks the FOGImageVerify service on every enabled '
                        . 'storage node of every storage group of the image '
                        . 'to hash the image again and compare it with the '
                        . 'recorded checksums. The request sets each node to '
                        . 'pending and returns at once. The service does the '
                        . 'work on its next pass, so read '
                        . '`GET /image/{id}/integrity` for the result. An '
                        . 'image that waits for data after a change of its '
                        . 'imaging engine (`dataState` is not 0) is refused '
                        . 'with 409.'),
                    [
                        '202' => self::_integrityRowsResponse(
                            _('Requested. The rows show the nodes as pending.')
                        ),
                        '404' => ['description' => _('No such image.')]
                    ] + (self::$_v1 ? self::_conflictResponse(
                        _('The image has no data: its imaging engine was changed. Nothing was requested.')
                    ) : []),
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/engine' => [
                'get' => self::_op(
                    '',
                    'imageengine',
                    _('Check if the imaging engine of an image can change'),
                    _('Asks every enabled storage node if it holds data of '
                        . 'the image, and changes nothing. A refused check is '
                        . 'a 200 too: `allowed` is false, `token` is empty '
                        . 'and `refusals` says why. Send the `token` with '
                        . '`POST /image/{id}/engine`. While FOG deletes the '
                        . 'data of the image, `job` has the progress and no '
                        . 'storage node is asked. Needs image.edit, because '
                        . 'it opens an SSH session to each storage node. '
                        . 'With image.delete too, it names what a change '
                        . 'with `deleteData` deletes.'),
                    [
                        '200' => [
                            'description' => _('The answer of the check.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'from' => self::_engineSchema(),
                                    'to' => self::_engineSchema(),
                                    'allowed' => [
                                        'type' => 'boolean',
                                        'description' => _('True when the change can run. When hasData is true, the POST also needs deleteData.')
                                    ],
                                    'token' => [
                                        'type' => 'string',
                                        'description' => _('Identifies the state that the preview saw. Send it with the change. Do not parse it.')
                                    ],
                                    'refusals' => [
                                        'type' => 'array',
                                        'description' => _('Everything that stops the change.'),
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'code' => [
                                                    'type' => 'string',
                                                    'description' => _('A client must accept a code it does not know.')
                                                ],
                                                'text' => ['type' => 'string']
                                            ]
                                        ]
                                    ],
                                    'warnings' => [
                                        'type' => 'array',
                                        'description' => _('What to check before the next capture. A warning stops nothing.'),
                                        'items' => ['type' => 'string']
                                    ],
                                    'schedules' => [
                                        'type' => 'array',
                                        'description' => _('The names of the active schedules that cannot run with the new engine.'),
                                        'items' => ['type' => 'string']
                                    ],
                                    'notChecked' => [
                                        'type' => 'array',
                                        'description' => _('The disabled storage nodes that FOG did not check. '
                                            . 'Old files can still be there. Delete them before you enable the node again.'),
                                        'items' => ['type' => 'string']
                                    ],
                                    'hasData' => [
                                        'type' => 'boolean',
                                        'description' => _('True when the image has files or archived generations.')
                                    ],
                                    'willDelete' => [
                                        'type' => 'array',
                                        'description' => _('The folders that a change with `deleteData` deletes. Empty without image.delete, and while `job` is there.'),
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'node' => ['type' => 'string'],
                                                'folder' => ['type' => 'string'],
                                                'outside' => [
                                                    'type' => 'boolean',
                                                    'description' => _('True when the storage node is in no storage group of the image.')
                                                ]
                                            ]
                                        ]
                                    ],
                                    'generations' => [
                                        'type' => 'array',
                                        'description' => _('The archived generations that a change with `deleteData` deletes. Empty without image.delete, and while `job` is there.'),
                                        'items' => ['type' => 'integer']
                                    ],
                                    'job' => [
                                        'nullable' => true,
                                        'description' => _('The change that deletes the data of the image now. null when there is none.')
                                    ] + self::_engineJobSchema()
                                ]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('This version of FOG does not know the imaging engine of the image.')
                    ),
                    [self::_idParameter()]
                ),
                'post' => self::_op(
                    '',
                    'imageenginechange',
                    _('Change the imaging engine of an image'),
                    _('Stores the new engine, resets the capture settings to '
                        . 'their defaults, revokes the boot PINs of the image, '
                        . 'ends its open transfers and raises its generation. '
                        . 'Then the image waits for data: capture it, or '
                        . 'import a WIM file, before you deploy it. Every '
                        . 'check of `GET /image/{id}/engine` runs again. '
                        . 'An image with data needs `deleteData`: FOG then '
                        . 'deletes its files on every storage node and its '
                        . 'archived generations first, and the answer is a '
                        . '202. Needs image.edit. `deleteData` also needs '
                        . 'image.delete, and every host that uses the image '
                        . 'must be in your sites.'),
                    [
                        '200' => [
                            'description' => _('The engine is changed.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'engine' => self::_engineSchema(),
                                    'from' => self::_engineSchema(),
                                    'generation' => ['type' => 'integer']
                                ]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_engineJobResponse() + self::_conflictResponse(
                        _('The image has data and `deleteData` is not true, it has no data and `deleteData` is true, it is in use, '
                            . 'it already has this engine, it changed after the preview, or a host outside your sites uses it. '
                            . '`error` holds every reason. Nothing changed.')
                    ),
                    [self::_idParameter()],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['engine', 'token'],
                            'properties' => [
                                'engine' => self::_engineSchema() + ['description' => _('The new engine.')],
                                'token' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'description' => _('The `token` of the `GET /image/{id}/engine` answer.')
                                ],
                                'deleteData' => [
                                    'type' => 'boolean',
                                    'default' => false,
                                    'description' => _('True deletes the data of the image: its files on every storage node, and its archived generations. '
                                        . 'Send it only when `hasData` is true. Any value other than true or false is refused with 400.')
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/image/{id}/engine/retry' => [
                'post' => self::_op(
                    '',
                    'imageengineretry',
                    _('Try the stopped imaging engine change of an image again'),
                    _('Deletes the files that are still in the folders that '
                        . 'were confirmed at the start, also files that came '
                        . 'back, and then changes the engine. Needs '
                        . 'image.delete and image.edit, and every host that '
                        . 'uses the image must be in your sites.'),
                    self::_engineJobResponse() + [
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('The change is not stopped or is not there, a host outside your sites uses the image, '
                            . 'or the image has data on a storage node that you cannot see.')
                    ),
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/engine/cancel' => [
                'post' => self::_op(
                    '',
                    'imageenginecancel',
                    _('Cancel the imaging engine change of an image'),
                    _('Ends the delete of the files, and the image keeps its '
                        . 'engine. When files are gone already, the image '
                        . 'waits for a new capture. Needs image.edit.'),
                    [
                        '200' => [
                            'description' => _('The change is canceled.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'state' => [
                                        'type' => 'integer',
                                        'description' => _('The new `dataState` of the image.')
                                    ],
                                    'deleted' => [
                                        'type' => 'boolean',
                                        'description' => _('True when files can be gone.')
                                    ]
                                ]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('A delete runs at this moment, or no change is there.')
                    ),
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/pools' => [
                'get' => self::_op(
                    '',
                    'imagepools',
                    _('Read where the files of an image are, and where they can go'),
                    _('Gives each storage node of the image that you can see, '
                        . 'with the storage pool that has the files now and '
                        . 'the other storage pools of that node. `job` is the '
                        . 'move that runs now. FOG asks no storage node.'),
                    [
                        '200' => [
                            'description' => _('The storage nodes and the move.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'nodes' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'id' => ['type' => 'integer'],
                                                'name' => ['type' => 'string'],
                                                'pool' => self::_imagePoolSchema(true),
                                                'targets' => [
                                                    'type' => 'array',
                                                    'description' => _('The storage pools of this storage node where a move can go. '
                                                        . 'Empty when the storage node is disabled, or when `pool.id` is null.'),
                                                    'items' => self::_imagePoolSchema()
                                                ]
                                            ]
                                        ]
                                    ],
                                    'job' => [
                                        'nullable' => true,
                                        'description' => _('The move that runs now. null when there is none that you can see.')
                                    ] + self::_imagePoolJobSchema()
                                ]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ],
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/pools/move' => [
                'post' => self::_op(
                    '',
                    'imagepoolmove',
                    _('Move the files of an image to another storage pool'),
                    _('Copies the files to another storage pool of the same '
                        . 'storage node, changes the storage pool of the '
                        . 'image, and then removes the old files. During the '
                        . 'copy, this storage node cannot deploy or capture '
                        . 'the image. The archived generations stay in the '
                        . 'old storage pool. Needs image.edit.'),
                    self::_imagePoolJobResponse() + [
                        '404' => ['description' => _('No such image or storage node.')]
                    ] + self::_conflictResponse(
                        _('The image cannot move now, or it moves already. `error` says why. Nothing changed.')
                    ),
                    [self::_idParameter()],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['nodeID', 'poolID'],
                            'properties' => [
                                'nodeID' => [
                                    'type' => 'integer',
                                    'minimum' => 1,
                                    'description' => _('The `id` of a node in the `GET /image/{id}/pools` answer.')
                                ],
                                'poolID' => [
                                    'type' => 'integer',
                                    'minimum' => 1,
                                    'description' => _('The `id` of one of the `targets` of that node.')
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/image/{id}/pools/retry' => [
                'post' => self::_op(
                    '',
                    'imagepoolretry',
                    _('Start the stopped move of an image again'),
                    _('Starts the move from the beginning. Needs image.edit.'),
                    self::_imagePoolJobResponse() + [
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('The move is not stopped or is not there, or the image cannot move now.')
                    ),
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/pools/cancel' => [
                'post' => self::_op(
                    '',
                    'imagepoolcancel',
                    _('Cancel the move of an image'),
                    _('Ends the move. The image stays in the storage pool '
                        . 'that it uses now, and FOG deletes no more files. '
                        . 'Needs image.edit.'),
                    [
                        '200' => [
                            'description' => _('The move is canceled.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['folders' => self::_imagePoolFolders()]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('No move is there, or FOG works on the files at this moment. Then try again.')
                    ),
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/wim' => [
                'get' => self::_op(
                    '',
                    'imagewim',
                    _('List the editions of an imported WIM file'),
                    _('Reads the image.wim in the folder of the image, on the '
                        . 'master storage node of the group that holds the '
                        . 'newest copy. It changes nothing. `index` is the '
                        . 'index that the image deploys, or 0 when it has no '
                        . 'imported file. An edition with a `refusal` cannot '
                        . 'be imported. Needs image.edit, because it opens an '
                        . 'SSH session to the storage node.'),
                    [
                        '200' => [
                            'description' => _('The file and its editions.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'folder' => ['type' => 'string'],
                                    'nodeName' => ['type' => 'string'],
                                    'fileBytes' => ['type' => 'integer'],
                                    'fileId' => [
                                        'type' => 'string',
                                        'description' => _('Identifies the file that was read. Send it with the import. Do not parse it.')
                                    ],
                                    'index' => ['type' => 'integer'],
                                    'editions' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'index' => ['type' => 'integer'],
                                                'name' => ['type' => 'string'],
                                                'edition' => ['type' => 'string'],
                                                'arch' => ['type' => 'string'],
                                                'appliedBytes' => ['type' => 'integer'],
                                                'refusal' => ['type' => 'string']
                                            ]
                                        ]
                                    ]
                                ]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('The image is not a WIM image, or the file cannot be used.')
                    ),
                    [self::_idParameter()]
                ),
                'post' => self::_op(
                    '',
                    'imagewimimport',
                    _('Import one index of a WIM file'),
                    _('Stores the index that a deploy applies, its applied '
                        . 'size and its architecture, and raises the '
                        . 'generation of the image. The image can be deployed '
                        . 'after the FOGImageVerify service has verified the '
                        . 'storage node, so read '
                        . '`GET /image/{id}/integrity` for the result. When '
                        . 'image.wim changes before that, the image stays not '
                        . 'verified and needs a new import. Needs '
                        . 'image.edit.'),
                    [
                        '202' => [
                            'description' => _('Imported. The storage node is due for a verification.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'index' => ['type' => 'integer'],
                                    'name' => ['type' => 'string'],
                                    'appliedBytes' => ['type' => 'integer'],
                                    'generation' => ['type' => 'integer']
                                ]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('The file cannot be used, or another image, a task or a capture uses the folder.')
                    ),
                    [self::_idParameter()],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['index'],
                            'properties' => [
                                'index' => [
                                    'type' => 'integer',
                                    'minimum' => 1,
                                    'description' => _('An index of the file, from `GET /image/{id}/wim`.')
                                ],
                                'fileId' => [
                                    'type' => 'string',
                                    'description' => _('The `fileId` of the `GET /image/{id}/wim` answer. '
                                        . 'Recommended: the import is then refused with 409 when the folder or '
                                        . 'the file changed after the read.')
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/image/{id}/wim/editions' => [
                'post' => self::_op(
                    '',
                    'imagewimedition',
                    _('Make another image from a WIM file'),
                    _('Makes a new image of one index of the imported '
                        . 'image.wim of this image. The new image has no '
                        . 'files and no storage group of its own, so only a '
                        . 'unicast deploy can use it. When the file of '
                        . 'this image changes, choose the index of the new '
                        . 'image again with `POST /image/{id}/wim`. Needs '
                        . 'image.create and image.edit.'),
                    [
                        '201' => [
                            'description' => _('The new image.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['id' => ['type' => 'integer']]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ] + self::_conflictResponse(
                        _('The name is used, or the file is not the one that was imported, or FOG has not verified it yet.')
                    ),
                    [self::_idParameter()],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['name', 'index'],
                            'properties' => [
                                'name' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'maxLength' => ImageGenerations::NAME_MAX,
                                    'description' => _('The name of the new image.')
                                ],
                                'index' => [
                                    'type' => 'integer',
                                    'minimum' => 1,
                                    'description' => _('An index of the file, from `GET /image/{id}/wim`.')
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/image/{id}/generations' => [
                'get' => self::_op(
                    '',
                    'imagegenerations',
                    _('List the archived generations of an image'),
                    _('Lists the older generations of the image that the '
                        . 'archive tier keeps as chunks, and the requests to '
                        . 'restore them. `state` is pending, archived, '
                        . 'deleting or broken. `checked` is `manifest` when '
                        . 'the generation has a recorded manifest, from Image '
                        . 'Verify or from the archive, else `ingest` (only '
                        . 'the checksums in the archive). `restoreSize` is the '
                        . 'free space a restore needs on the storage node: the manifest '
                        . 'sizes plus a margin of 1 GiB or 5%, whichever is '
                        . 'more; empty with no recorded manifest. A restore '
                        . '`state` is queued, running, placing, done or '
                        . 'failed. Needs image.view.'),
                    [
                        '200' => [
                            'description' => _('The generations and the restore requests.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'generations' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'generation' => ['type' => 'integer'],
                                                'state' => ['type' => 'string'],
                                                'bytes' => ['type' => 'integer'],
                                                'size' => ['type' => 'string'],
                                                'created' => ['type' => 'string'],
                                                'protected' => ['type' => 'boolean'],
                                                'label' => ['type' => 'string'],
                                                'checked' => [
                                                    'type' => 'string',
                                                    'enum' => ['manifest', 'ingest']
                                                ],
                                                'restoreSize' => ['type' => 'string']
                                            ]
                                        ]
                                    ],
                                    'restores' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'id' => ['type' => 'integer'],
                                                'generation' => ['type' => 'integer'],
                                                'imageID' => ['type' => 'integer'],
                                                'state' => ['type' => 'string'],
                                                'checked' => ['type' => 'string'],
                                                'message' => ['type' => 'string'],
                                                'created' => ['type' => 'string']
                                            ]
                                        ]
                                    ]
                                ]
                            ]]]
                        ],
                        '404' => ['description' => _('No such image.')]
                    ],
                    [self::_idParameter()]
                )
            ],
            '/image/{id}/generations/{gen}/restore' => [
                'post' => self::_op(
                    '',
                    'imagerestore',
                    _('Restore an archived generation as a new image'),
                    _('Makes a new, disabled image named `<name> (generation '
                        . 'N)` with the path `<path>_genN`, the same '
                        . 'settings and the same storage groups, and queues '
                        . 'a restore. The service rebuilds every file from '
                        . 'the archive, checks each one, and enables the new '
                        . 'image only when every check passes. Read '
                        . '`GET /image/{id}/generations` for the result. '
                        . 'Needs image.create.'),
                    [
                        '202' => [
                            'description' => _('Requested.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'title' => ['type' => 'string'],
                                    'msg' => ['type' => 'string'],
                                    'restoreID' => ['type' => 'integer'],
                                    'imageID' => ['type' => 'integer']
                                ]
                            ]]]
                        ],
                        '400' => [
                            'description' => _('The new image name or path is not valid.')
                        ],
                        '404' => [
                            'description' => _('No such image, or the generation is not archived.')
                        ],
                        '500' => [
                            'description' => _('The new image or the restore request could not be saved. Nothing is left behind.')
                        ]
                    ] + self::_conflictResponse(
                        _('The archive is not on the master node of the '
                            . 'primary storage group, an image with the '
                            . 'new name or path exists, or the image or the '
                            . 'generation changed while the request ran.')
                    ),
                    [self::_idParameter(), self::_generationParameter()]
                )
            ],
            '/image/{id}/generations/{gen}' => [
                'delete' => self::_op(
                    '',
                    'imagegenerationdelete',
                    _('Delete an archived generation'),
                    _('Marks the generation `deleting`. The service removes '
                        . 'it on its next pass. A request for a generation '
                        . 'that is already `deleting` answers 202 again. A '
                        . 'protected generation answers 409: remove the '
                        . 'protection first. Needs image.delete.'),
                    [
                        '202' => [
                            'description' => _('Requested.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'title' => ['type' => 'string'],
                                    'msg' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '404' => [
                            'description' => _('No such image or generation.')
                        ]
                    ] + self::_conflictResponse(
                        _('The generation is pending, it is protected, or a '
                            . 'restore of it is queued, running or placing.')
                    ),
                    [self::_idParameter(), self::_generationParameter()]
                ),
                'patch' => self::_op(
                    '',
                    'imagegenerationupdate',
                    _('Protect or label an archived generation'),
                    _('Sets `protected` and the `label` of a generation. A '
                        . 'protected generation is never removed by the trim '
                        . 'that keeps the newest generations, does not count '
                        . 'toward the keep number, and cannot be deleted '
                        . 'until the protection is removed. Give at least '
                        . 'one key. The label is trimmed, has no control '
                        . 'character and is at most 255 characters. The '
                        . 'change applies only to an `archived` or `broken` '
                        . 'generation. Needs image.edit.'),
                    [
                        '200' => [
                            'description' => _('The updated generation.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'generation' => ['type' => 'integer'],
                                    'nodeID' => ['type' => 'integer'],
                                    'state' => ['type' => 'string'],
                                    'bytes' => ['type' => 'integer'],
                                    'created' => ['type' => 'string'],
                                    'protected' => ['type' => 'boolean'],
                                    'label' => ['type' => 'string']
                                ]
                            ]]]
                        ],
                        '400' => [
                            'description' => _('The body has neither key, `protected` is not a boolean (null and an empty string are refused), or the label is not valid.')
                        ],
                        '404' => [
                            'description' => _('No such image or generation.')
                        ]
                    ] + self::_conflictResponse(
                        _('The generation is pending or deleting.')
                    ),
                    [self::_idParameter(), self::_generationParameter()],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'properties' => [
                                'protected' => ['type' => 'boolean'],
                                'label' => [
                                    'type' => 'string',
                                    'maxLength' => 255
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/network/leases/import' => [
                'post' => self::_op(
                    '',
                    'networkleaseimport',
                    _('Import the leases of an external DHCP server'),
                    _('A script on an external DHCP server (Windows Server '
                        . 'DHCP, for example) sends its leases. FOG never '
                        . 'connects to that server. The request replaces the '
                        . 'leases of the named source and no others, and an '
                        . 'empty list empties the source. The leases show on '
                        . 'the Leases page next to the leases of the DHCP '
                        . 'server of FOG. A lease with a bad address or MAC '
                        . 'is skipped and counted. The source may not be the '
                        . 'name of this FOG server, one of its storage nodes, '
                        . 'or its DHCP server. Needs the '
                        . 'network.leaseimport permission.'),
                    [
                        '200' => [
                            'description' => _('Stored.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'source' => ['type' => 'string'],
                                    'stored' => ['type' => 'integer'],
                                    'skipped' => ['type' => 'integer']
                                ]
                            ]]]
                        ],
                        '400' => ['description' => _('The body is not a JSON object with a leases list, or the source name is not allowed.')],
                        '413' => ['description' => sprintf(
                            _('The body is over %d MiB, or there are more than %s leases. Nothing is stored.'),
                            intdiv(LeaseImport::MAX_BODY, 1048576),
                            number_format(LeaseImport::MAX_LEASES)
                        )]
                    ],
                    [],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['source', 'leases'],
                            'properties' => [
                                'source' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'maxLength' => LeaseImport::MAX_SOURCE,
                                    'pattern' => '^[A-Za-z0-9._-]+$',
                                    'description' => _('The name of the external DHCP server.')
                                ],
                                'leases' => [
                                    'type' => 'array',
                                    'maxItems' => LeaseImport::MAX_LEASES,
                                    'items' => [
                                        'type' => 'object',
                                        'required' => ['family', 'address'],
                                        'properties' => [
                                            'family' => [
                                                'type' => 'string',
                                                'enum' => ['v4', 'v6']
                                            ],
                                            'address' => ['type' => 'string'],
                                            'mac' => [
                                                'type' => 'string',
                                                'description' => _('Required for v4.')
                                            ],
                                            'duid' => [
                                                'type' => 'string',
                                                'description' => _('Accepted for v6.')
                                            ],
                                            'hostname' => ['type' => 'string'],
                                            'expires' => [
                                                'type' => 'string',
                                                'description' => _('ISO 8601 with an offset or Z, for example 2026-12-06T08:00:00Z.')
                                            ]
                                        ]
                                    ]
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/bootpin/{id}' => [
                'delete' => self::_op(
                    '',
                    'bootpinrevoke',
                    _('Revoke a boot PIN'),
                    _('The PIN stops working at once. Revoking a PIN that '
                        . 'is already revoked succeeds. Audited as '
                        . 'bootpin.revoked.'),
                    [
                        '200' => ['description' => _('Revoked.')],
                        '404' => ['description' => _('No such boot PIN.')]
                    ],
                    [self::_idParameter()]
                )
            ],
            '/agent/enrollment/{id}/{action}' => [
                'post' => self::_op(
                    '',
                    'agentenrollmentdecide',
                    self::$_v1 ? _('Decide or reopen an agent enrollment') : _('Approve or deny an agent enrollment'),
                    _('approve signs the CSR, binds the certificate to the '
                        . 'host and takes the host out of pending; deny '
                        . 'records the refusal. The agent learns '
                        . 'the outcome on its next poll. An enrollment with no '
                        . 'host needs hostID to be approved. Audited as '
                        . 'agent.enroll.') . (self::$_v1
                        ? ' ' . _('allow-again returns a reviewed denial to pending for manual approval.') : ''),
                    [
                        '200' => ['description' => _('Decided.')],
                        '404' => ['description' => _('No such enrollment, or no such action.')],
                        '503' => ['description' => _('The signer is unavailable; nothing changed.')]
                    ] + (self::$_v1 ? [
                        '400' => ['description' => _('The decision version is missing or malformed.')],
                        '500' => ['description' => _('The decision could not be stored.')]
                    ] : []) + self::_conflictResponse(
                        self::$_v1 ? _('The enrollment state or decision version changed, or the host cannot be approved.')
                            : _('The enrollment is no longer pending, it has no host, or hostID cannot be selected for it.')
                    ),
                    [
                        self::_idParameter(),
                        [
                            'name' => 'action',
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'string', 'enum' => self::$_v1
                                ? ['approve', 'deny', 'allow-again'] : ['approve', 'deny']]
                        ]
                    ],
                    [
                        'required' => false,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'properties' => (self::$_v1 ? [
                                'decisionVersion' => [
                                    'type' => 'string',
                                    'description' => _('Required for allow-again. Use the version from the denied list.')
                                ]
                            ] : []) + [
                                'hostID' => [
                                    'type' => 'integer',
                                    'description' => _('For approve: the host of an enrollment that has none because '
                                        . 'its MAC addresses belong to several hosts. It must be one of these hosts, '
                                        . 'or the one host that matches now. deny ignores it.')
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            '/host/{id}/seat/remove' => [
                'post' => self::_op(
                    '',
                    'agentseatremove',
                    _('Remove an agent seat of a host'),
                    _('Deletes the seat for the OS in the body, so that '
                        . 'seat\'s agent stops authenticating at its next '
                        . 'poll. The seat\'s open software rows are closed. '
                        . 'The key\'s enrollment returns to pending with the '
                        . 'reason seat-removed, and only an admin approves '
                        . 'it again. The host\'s other seats are untouched. '
                        . 'Audited as agent.seat.remove.'),
                    [
                        '200' => ['description' => _('Removed.')],
                        '400' => ['description' => _('The os key is missing or is not a string.')],
                        '404' => ['description' => _('No such host, or the host has no seat for that OS.')],
                        '500' => ['description' => _('The host record could not be updated. Nothing was removed.')]
                    ],
                    [self::_idParameter()],
                    [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['os'],
                            'properties' => [
                                'os' => [
                                    'type' => 'string',
                                    'description' => _('The seat\'s OS, such as windows or linux. Empty for a seat that has no OS recorded.')
                                ]
                            ]
                        ]]]
                    ]
                )
            ],
            // ADR 0054 D1 and D8. /api/v1 only: _paths() drops it from the
            // unversioned document, where the router answers 404.
            '/oauth/token' => [
                'post' => self::_op(
                    '',
                    'oauthtoken',
                    _('Exchange client credentials for an access token'),
                    _('The OAuth 2.0 client credentials grant (RFC 6749 '
                        . 'section 4.4), and no other grant. Not signed in: '
                        . 'the client authenticates with its client ID and '
                        . 'secret, as an Authorization: Basic header or as '
                        . 'client_id and client_secret in the form body, '
                        . 'never both, and never in the query string. The '
                        . 'access token is an ordinary Bearer token that '
                        . 'acts as the API-only user the client is bound to. '
                        . 'The 400 and 401 bodies are the RFC 6749 section '
                        . '5.2 error object, not the Problem document, so an '
                        . 'OAuth client library can parse them; every other '
                        . 'error is a Problem. Every answer carries '
                        . 'Cache-Control: no-store. A failed sign-in counts '
                        . 'against the source address and client ID: past the '
                        . 'limit the answer is 429, even for the correct '
                        . 'secret. A client may hold 100 live tokens; the '
                        . '101st request answers 429 with Retry-After.'),
                    [
                        '200' => [
                            'description' => _('The access token.'),
                            'headers' => [
                                'Cache-Control' => [
                                    'schema' => ['type' => 'string', 'enum' => ['no-store']]
                                ],
                                'Pragma' => [
                                    'schema' => ['type' => 'string', 'enum' => ['no-cache']]
                                ]
                            ],
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'required' => ['access_token', 'token_type', 'expires_in', 'scope'],
                                'properties' => [
                                    'access_token' => ['type' => 'string'],
                                    'token_type' => ['type' => 'string', 'enum' => ['Bearer']],
                                    'expires_in' => [
                                        'type' => 'integer',
                                        'description' => _('Seconds until the token expires.')
                                    ],
                                    'scope' => [
                                        'type' => 'string',
                                        'description' => _('The scopes granted, space-separated.')
                                    ]
                                ]
                            ]]]
                        ],
                        '400' => [
                            'description' => _('An RFC 6749 error: invalid_request (a malformed request, a '
                                . 'credential in the query string, a duplicated parameter, no '
                                . 'lifetime left under the API token limit, or a request over plain '
                                . 'HTTP), invalid_client (the '
                                . 'client did not authenticate and did not use an Authorization '
                                . 'header), unsupported_grant_type or invalid_scope.'),
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/OAuthError']]]
                        ],
                        '401' => [
                            'description' => _('invalid_client, when the client used an Authorization: '
                                . 'Basic header. Carries WWW-Authenticate: Basic realm="fog". An '
                                . 'unknown client, a wrong secret, a disabled client and a client '
                                . 'refused by its user\'s allowed networks all answer the same.'),
                            'headers' => [
                                'WWW-Authenticate' => ['schema' => ['type' => 'string']]
                            ],
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/OAuthError']]]
                        ]
                    ],
                    [],
                    [
                        'required' => true,
                        'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                            'type' => 'object',
                            'required' => ['grant_type'],
                            'properties' => [
                                'grant_type' => ['type' => 'string', 'enum' => ['client_credentials']],
                                'scope' => [
                                    'type' => 'string',
                                    'description' => _('Space-separated scopes, a subset of the '
                                        . 'client\'s. Absent means all of them.')
                                ],
                                'client_id' => [
                                    'type' => 'string',
                                    'description' => _('Only when no Authorization header is sent.')
                                ],
                                'client_secret' => [
                                    'type' => 'string',
                                    'description' => _('Only when no Authorization header is sent.')
                                ]
                            ]
                        ]]]
                    ]
                ) + ['security' => []]
            ],
            '/system/openapi' => [
                'get' => self::_op(
                    '',
                    'openapi',
                    _('This document'),
                    _('Needs a login. Generated per request from this '
                        . 'server\'s live routing and model metadata. Also '
                        . 'served at /swagger.json, which is where most '
                        . 'tooling looks first.'),
                    $json(['type' => 'object'], _('An OpenAPI document.'))
                )
            ],
            '/system/userprefs' => [
                'get' => self::_op(
                    '',
                    'userprefs',
                    _('Your stored preferences'),
                    _('Every preference belonging to the CALLING user, as a '
                        . 'key/value map. There is no user in the path and no '
                        . 'way to name one: the id comes from the session, so '
                        . 'this cannot read anybody else\'s. Values are '
                        . 'opaque strings the server does not interpret.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'prefs' => self::$_v1 ? [
                                    'type' => 'object',
                                    'additionalProperties' => [
                                        'type' => 'string'
                                    ]
                                ] : [
                                    // PHP encodes an empty map as [] and the
                                    // frozen route sends it so.
                                    'oneOf' => [
                                        [
                                            'type' => 'object',
                                            'additionalProperties' => [
                                                'type' => 'string'
                                            ]
                                        ],
                                        [
                                            'type' => 'array',
                                            'maxItems' => 0,
                                            'items' => ['type' => 'string'],
                                            'description' => _('No preference is stored.')
                                        ]
                                    ]
                                ],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The calling user\'s preferences.')
                    )
                )
            ],
            '/system/userpref/{key}' => [
                'get' => self::_op(
                    '',
                    'userpref',
                    _('Read one of your preferences'),
                    _('Answers an empty value when the key has never been '
                        . 'set, rather than 404 -- "no opinion" is a normal '
                        . 'answer here, not a missing resource.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'key' => ['type' => 'string'],
                                'value' => ['type' => 'string'],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('One preference.')
                    ),
                    self::_prefKeyParam(),
                    [],
                    'GetPref'
                ),
                'post' => self::_op(
                    '',
                    'userpref',
                    _('Store one of your preferences'),
                    _('The body is {"value": "..."}; a form field of the same '
                        . 'name is accepted too. An EMPTY value deletes the '
                        . 'preference rather than storing emptiness, so a '
                        . 'reset leaves no row saying "no opinion". Values '
                        . 'are capped at 64KB and refused rather than '
                        . 'truncated -- a truncated saved state cannot be '
                        . 'told from a corrupt one when it is read back. '
                        . 'The key display.language takes a language code '
                        . 'FOG offers (for example fr or pl) and answers 400 '
                        . 'for any other; storing it also switches the '
                        . 'calling session to that language, and clearing '
                        . 'it switches back to FOG_DEFAULT_LOCALE. The key '
                        . 'display.timeformat takes auto or a preset key '
                        . '(iso, iso12, dmy, dmy-dot, mdy12) and answers 400 '
                        . 'for any other.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'key' => ['type' => 'string'],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The preference was stored.')
                    ),
                    self::_prefKeyParam(),
                    [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'value' => ['type' => 'string']
                                    ]
                                ]
                            ]
                        ]
                    ],
                    'SetPref'
                ),
                // GH-1953: the route is GET|POST|PUT|DELETE and PUT was left
                // out. Route::userpref() treats PUT exactly like POST.
                'put' => self::_op(
                    '',
                    'userpref',
                    _('Store one of your preferences (PUT)'),
                    _('The same as POST: the body is {"value": "..."}, an '
                        . 'empty value clears the preference, a request '
                        . 'with no value at all answers 400, and '
                        . 'display.language takes only a language code FOG '
                        . 'offers, and display.timeformat takes auto or a '
                        . 'preset key (iso, iso12, dmy, dmy-dot, mdy12) and '
                        . 'answers 400 for any other.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'key' => ['type' => 'string'],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The preference was stored.')
                    ),
                    self::_prefKeyParam(),
                    [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'value' => ['type' => 'string']
                                    ]
                                ]
                            ]
                        ]
                    ],
                    'ReplacePref'
                ),
                'delete' => self::_op(
                    '',
                    'userpref',
                    _('Clear one of your preferences'),
                    _('Equivalent to storing an empty value.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'key' => ['type' => 'string'],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The preference was cleared.')
                    ),
                    self::_prefKeyParam(),
                    [],
                    'ClearPref'
                )
            ],
            '/system/savedfilters' => [
                'get' => self::_op(
                    '',
                    'savedfilters',
                    _('Saved filters for one grid'),
                    _('Every filter the CALLING user may see on that grid: '
                        . 'their own, every global one, and any shared with '
                        . 'them by name, through a user group, or through a '
                        . 'role. There is no user in the path and no way to '
                        . 'name one. mayShareGlobally reports whether the '
                        . 'caller holds savedfilter.create, so a client can '
                        . 'omit the "everyone" option rather than offer it '
                        . 'and fail on save.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'table' => ['type' => 'string'],
                                'filters' => [
                                    'type' => 'array',
                                    'items' => self::_savedFilterSchema()
                                ],
                                'mayShareGlobally' => ['type' => 'boolean'],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The filters visible to the caller.')
                    ),
                    [
                        [
                            'name' => 'table',
                            'in' => 'query',
                            'required' => true,
                            'description' => _('The grid key.'),
                            'schema' => [
                                'type' => 'string',
                                'maxLength' => 128
                            ]
                        ]
                    ],
                    [],
                    'ListSavedFilters'
                ),
                'post' => self::_op(
                    '',
                    'savedfilters',
                    _('Save a filter'),
                    _('Saving over a name you already used replaces that '
                        . 'filter rather than adding a second one, which is '
                        . 'what a Save button is expected to do. A private '
                        . 'save never touches a global of the same name and '
                        . 'the other way round. global:true requires '
                        . 'savedfilter.create and answers 403 without it; '
                        . 'everything else needs only a session. Values are '
                        . 'capped at 64KB and refused rather than truncated.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'filters' => [
                                    'type' => 'array',
                                    'items' => self::_savedFilterSchema()
                                ],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The filter was saved; the full list is returned.')
                    ),
                    [],
                    [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['table', 'name', 'value'],
                                    'properties' => [
                                        'table' => ['type' => 'string'],
                                        'name' => ['type' => 'string'],
                                        'value' => ['type' => 'string'],
                                        'global' => ['type' => 'boolean']
                                    ]
                                ]
                            ]
                        ]
                    ],
                    'SaveFilter'
                )
            ],
            '/system/savedfilter/{id}' => [
                'get' => self::_op(
                    '',
                    'savedfilter',
                    _('Read one saved filter'),
                    _('shares is null unless you own the filter: being '
                        . 'shared WITH one does not entitle you to see who '
                        . 'else it went to. A filter that does not exist and '
                        . 'one belonging to somebody else both answer 404, '
                        . 'deliberately, so an id cannot be used to probe for '
                        . 'other people\'s filters.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'value' => ['type' => 'string'],
                                'global' => ['type' => 'boolean'],
                                'shares' => array_merge(
                                    self::_shareTargetsSchema(),
                                    ['nullable' => true]
                                ),
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('One saved filter.')
                    ),
                    self::_filterIdParam(),
                    [],
                    'GetSavedFilter'
                ),
                'put' => self::_op(
                    '',
                    'savedfilter',
                    _('Rename a filter, or change who it is shared with'),
                    _('Either half may be sent, or both. ABSENT IS NOT '
                        . 'EMPTY: a body with no "shares" key leaves the '
                        . 'share list alone, while one carrying empty lists '
                        . 'means "shared with nobody" and clears it. The '
                        . 'whole list is replaced rather than added to: '
                        . 'inside "shares", a missing users, groups or roles '
                        . 'clears that list, so send back the ids that the '
                        . 'GET gave to keep them. A share with a user or '
                        . 'group outside your sites always stays, and you cannot '
                        . 'add one. Sharing needs no permission -- it can '
                        . 'only add one named entry to the picker of somebody '
                        . 'you could already name -- but editing a GLOBAL '
                        . 'filter requires '
                        . 'savedfilter.edit.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The filter was updated.')
                    ),
                    self::_filterIdParam(),
                    [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'name' => ['type' => 'string'],
                                        'shares' => self::_shareTargetsSchema(['maxItems' => Route::EXPAND_MAX_ITEMS])
                                    ]
                                ]
                            ]
                        ]
                    ],
                    'UpdateSavedFilter'
                ),
                'delete' => self::_op(
                    '',
                    'savedfilter',
                    _('Delete a saved filter'),
                    _('Yours, always. A global one requires '
                        . 'savedfilter.delete. Every share of it goes with '
                        . 'it, by foreign key.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The filter was deleted.')
                    ),
                    self::_filterIdParam(),
                    [],
                    'DeleteSavedFilter'
                )
            ],
            '/system/savedfiltertargets' => [
                'get' => self::_op(
                    '',
                    'savedfiltertargets',
                    _('Who a filter can be shared with'),
                    _('Users, user groups and roles as id/name pairs. Each '
                        . 'section is gated on that entity\'s own view '
                        . 'permission -- user.view, usergroup.view, '
                        . 'role.view -- and comes back EMPTY rather than 403 '
                        . 'when the caller lacks it, so this route discloses '
                        . 'nothing they could not already list. A caller '
                        . 'holding none of the three can still save private '
                        . 'filters; there is simply nobody they may name.'),
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'users' => self::_namedIdList(),
                                'groups' => self::_namedIdList(),
                                'roles' => self::_namedIdList(),
                                'msg' => ['type' => 'string']
                            ]
                        ],
                        _('The share targets the caller may see.')
                    ),
                    [],
                    [],
                    'ListShareTargets'
                )
            ],
            '/system/export' => [
                'get' => self::_op(
                    '',
                    'export',
                    _('Export the database'),
                    _('Streams a full SQL dump as an attachment.'),
                    [
                        '200' => [
                            'description' => _('SQL dump.'),
                            'content' => [
                                // No 'format' => 'binary'. A dump is SQL
                                // text, so a plain string is the honest
                                // declaration -- and binary is the half
                                // AutoRest cannot model: it writes
                                // File.WriteAllBytes(path, result) with
                                // result typed as the error schema.
                                // Measured across five variants: the
                                // content type is irrelevant, and
                                // application/sql, application/octet-stream
                                // and text/plain all compile once the
                                // binary format is dropped.
                                //
                                // text/plain because that is what the server
                                // actually sends (Schema::exportdb()), so
                                // anything written against the live route has
                                // been built around it. application/sql is the
                                // more correct description -- it is registered,
                                // RFC 6922 -- but changing the wire contract to
                                // match the document breaks working consumers,
                                // and correcting the document breaks none
                                // (GH-1410 item 4).
                                'text/plain' => [
                                    'schema' => [
                                        'type' => 'string'
                                    ]
                                ]
                            ]
                        ]
                    ]
                )
            ],
            // ADR 0067. /api/v1 only: _paths() drops it from the unversioned
            // document, where the route answers 404.
            '/system/metrics' => [
                'get' => [
                    // Only a Bearer token, which an OAuth access token is too.
                    'security' => [
                        ['bearerAuth' => []],
                        ['oauth2' => [Metrics::SCOPE]]
                    ]
                ] + self::_op(
                    '',
                    'metrics',
                    _('Prometheus metrics'),
                    _('Counts for the whole server, in the Prometheus text '
                        . 'format 0.0.4. The answer is OpenMetrics 1.0 when '
                        . 'the Accept header gives '
                        . 'application/openmetrics-text a higher q than '
                        . 'text/plain. The counts are the totals of all sites. '
                        . 'Send a Bearer token whose own scope list names '
                        . 'system.metrics.view: `*`, `system.*` and a '
                        . 'full-access token do not name it and are refused. '
                        . 'No label holds a host name, an address, a user '
                        . 'name or a path. The request metrics are absent when '
                        . 'APCu is off, and fog_http_metrics_available is then '
                        . '0. On /api/v1 only.'),
                    [
                        '200' => [
                            'description' => _('The metrics.'),
                            'headers' => [
                                'Cache-Control' => [
                                    'schema' => ['type' => 'string', 'enum' => ['no-store']]
                                ],
                                'Vary' => [
                                    'schema' => ['type' => 'string', 'enum' => ['Accept']]
                                ]
                            ],
                            'content' => [
                                'text/plain' => ['schema' => ['type' => 'string']],
                                'application/openmetrics-text' => ['schema' => ['type' => 'string']]
                            ]
                        ]
                    ]
                    + self::_errorResponse('401', _('No valid credential, or not a '
                        . 'Bearer token: a session, basic auth or the legacy '
                        . 'token pair answers `auth.bearer_required` with a '
                        . '`WWW-Authenticate: Bearer` header.'))
                    + self::_errorResponse('403', _('The token\'s scope list does '
                        . 'not name system.metrics.view (`WWW-Authenticate` then '
                        . 'names the scope), or its owner does not hold the '
                        . 'permission.'))
                )
            ],
            '/whoami' => [
                'get' => self::_op(
                    '',
                    'whoami',
                    _('Server identity'),
                    '',
                    // Named rather than left as a bare object: the response is
                    // exactly Route::WHOAMI_KEYS, and GH-1120 renamed all five
                    // of those keys. A schema that documented nothing could not
                    // have told a consumer that the break had happened.
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'NET_fog_server_ip' => [
                                    'type' => 'string',
                                    'description' => _('This server\'s own IP '
                                        . 'address. Space-separated when the '
                                        . 'interface carries more than one.')
                                ],
                                'NET_hostname' => [
                                    'type' => 'string',
                                    'description' => _('This server\'s '
                                        . 'hostname, as its certificate names '
                                        . 'it.')
                                ],
                                'FOG_os_id' => [
                                    'type' => 'string',
                                    'description' => _('Numeric OS family id '
                                        . 'the installer recorded. A second '
                                        . 'encoding of FOG_os_name whose '
                                        . 'meaning has changed between '
                                        . 'releases; prefer FOG_os_name.')
                                ],
                                'FOG_os_name' => [
                                    'type' => 'string',
                                    'description' => _('OS family name the '
                                        . 'installer recorded. The stable '
                                        . 'identifier of the two.')
                                ],
                                'FOG_install_type' => [
                                    'type' => 'string',
                                    'description' => _('N for a full server, '
                                        . 'S for a storage node.')
                                ]
                            ]
                        ],
                        _('Server facts. Every field is a string, and is empty '
                            . 'rather than absent when the installer has not '
                            . 'published it yet.')
                    )
                )
            ],
            '/pendingmacs' => [
                'get' => self::_op(
                    '',
                    'pendingmacs',
                    _('Pending MAC addresses'),
                    _('The pending MAC addresses of the hosts in the caller\'s '
                        . 'sites, and those with no host.'),
                    // Route::pendingmacs() delegates straight to
                    // Route::listem(), so this route has always answered
                    // with a full page. The bare array documented here was
                    // simply wrong about its own server.
                    self::_listResponse(
                        '#/components/schemas/'
                        . self::schemaName('macaddressassociation')
                    )
                )
            ],
            '/availablekernels' => [
                'get' => self::_op(
                    '',
                    'kernelUpdate',
                    _('FOS kernel releases available to download'),
                    // GH-1953: said "present on disk". Route::availablekernels()
                    // never reads the disk.
                    _('Lists the releases of the FOS project on GitHub '
                        . '(api.github.com), not the kernels installed on this '
                        . 'server. The server needs outbound access to GitHub. '
                        . 'Each row carries id, date, created (the date as a '
                        . 'Unix timestamp), version, type, arch, download and '
                        . 'tag_name.'),
                    $json(
                        ['$ref' => '#/components/schemas/ValueList'],
                        _('Kernels.')
                    )
                )
            ],
            '/availableinitrds' => [
                'get' => self::_op(
                    '',
                    'initrdUpdate',
                    _('FOS init image releases available to download'),
                    _('Lists the releases of the FOS project on GitHub '
                        . '(api.github.com), not the init images installed on '
                        . 'this server. The server needs outbound access to '
                        . 'GitHub. Each row carries id, date, created (the '
                        . 'date as a Unix timestamp), version, type, arch, '
                        . 'download and tag_name.'),
                    $json(
                        ['$ref' => '#/components/schemas/ValueList'],
                        _('Init images.')
                    )
                )
            ],
            '/bandwidth/{dev}' => [
                'parameters' => [
                    [
                        'name' => 'dev',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                        'description' => _('Network interface name.')
                    ]
                ],
                'get' => self::_op(
                    '',
                    'bandwidth',
                    _('Interface throughput'),
                    _('Unauthenticated. Samples the interface for 0.2 '
                        . 'seconds. A name that is not an interface of this '
                        . 'server answers 200 with dev set to "Unknown" (in the '
                        . 'server\'s language) and '
                        . 'rx and tx set to 0.'),
                    $json(
                        [
                            'type' => 'object',
                            'required' => ['dev', 'rx', 'tx'],
                            'properties' => [
                                'dev' => [
                                    'type' => 'string',
                                    'description' => _('The interface name, or '
                                        . '"Unknown" in the server\'s language.')
                                ],
                                'rx' => [
                                    'type' => 'number',
                                    'description' => _('Received, in megabits '
                                        . 'per second, rounded to 2 places.')
                                ],
                                'tx' => [
                                    'type' => 'number',
                                    'description' => _('Sent, in megabits '
                                        . 'per second, rounded to 2 places.')
                                ]
                            ]
                        ],
                        _('Throughput sample.')
                    )
                )
            ],
            '/logfiles/{id}' => [
                'parameters' => [self::_idParameter()],
                'get' => self::_op(
                    '',
                    'logfiles',
                    _('Read a server log'),
                    _('The log files a storage node reports. A node that is '
                        . 'offline answers an empty string.'),
                    $json(
                        [
                            'oneOf' => [
                                ['type' => 'array', 'items' => ['type' => 'string']],
                                ['type' => 'string']
                            ]
                        ],
                        _('The log file paths, or an empty string for an offline node.')
                    )
                    + self::_errorResponse(
                        '404',
                        _('No storage node with that id.')
                    )
                )
            ],
            '/unisearch' => [
                'get' => self::_op(
                    '',
                    'unisearch',
                    _('Search every class at once'),
                    _('The term goes in q. limit caps results PER CLASS, not '
                        . 'overall, and this route is not paged -- there is no '
                        . 'nextUrl to follow. Within a class, names that start '
                        . 'with the term sort first. Both fields may also be '
                        . 'sent as POST body fields. Also reachable as /search.'),
                    $json($unisearchSchema, _('Grouped matches.')),
                    [
                        [
                            'name' => 'q',
                            'in' => 'query',
                            'required' => true,
                            'schema' => ['type' => 'string'],
                            'description' => _('Text to match against the name '
                                . '(and the id, when the text is a whole number). '
                                . 'Matched literally: % and _ are not wildcards.')
                        ],
                        [
                            'name' => 'limit',
                            'in' => 'query',
                            'required' => false,
                            'schema' => ['type' => 'integer', 'minimum' => 0],
                            'description' => _('Maximum rows per class; 0 or '
                                . 'absent means no cap.')
                        ]
                    ]
                ),
                // GH-1953: the route is GET|POST and only GET was described.
                // Route::unisearch() reads POST fields with filter_input(), so
                // the body is a form, not JSON.
                'post' => self::_op(
                    '',
                    'unisearch',
                    _('Search every class at once (POST)'),
                    _('The same search with q and limit sent as form fields '
                        . 'instead of in the query string. Also reachable as '
                        . '/search.'),
                    $json($unisearchSchema, _('Grouped matches.')),
                    [],
                    [
                        'required' => true,
                        'content' => [
                            'application/x-www-form-urlencoded' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['q'],
                                    'properties' => [
                                        'q' => ['type' => 'string'],
                                        'limit' => [
                                            'type' => 'integer',
                                            'minimum' => 0
                                        ]
                                    ]
                                ]
                            ]
                        ]
                    ],
                    'SearchPost'
                )
            ],
            '/unisearch/{item}' => [
                'parameters' => [
                    [
                        'name' => 'item',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                        // The "% c" in "% cannot" reads to xgettext as a
                        // printf conversion, so it flagged this php-format
                        // and msgmerge kept marking a correct translation
                        // fuzzy. The string never goes through sprintf().
                        // xgettext:no-php-format
                        'description' => _('The term. Because it is a path '
                            . 'segment, a term containing / ? # or % cannot '
                            . 'travel this way; use /unisearch?q= instead.')
                    ]
                ],
                'get' => self::_op(
                    '',
                    'unisearch',
                    _('Search every class at once (path form)'),
                    _('The older spelling of /unisearch?q=. An optional trailing '
                        . 'integer caps results PER CLASS, not overall, and this '
                        . 'route is not paged -- there is no nextUrl to follow. '
                        . 'Also reachable as /search.'),
                    $json($unisearchSchema, _('Grouped matches.')),
                    [],
                    [],
                    'SearchPath'
                ),
                // The route is GET|POST (Route::unisearch(), the same handler
                // and the same `unisearch` permission as the other three). On
                // the path form the term and the optional limit come from the
                // path, and the handler reads no body.
                'post' => self::_op(
                    '',
                    'unisearch',
                    _('Search every class at once (path form, POST)'),
                    _('The same search as the GET path form: the term is in '
                        . 'the path and an optional trailing integer caps '
                        . 'results PER CLASS, not overall. No request body is '
                        . 'read. This route is not paged. Also reachable as '
                        . '/search.'),
                    $json($unisearchSchema, _('Grouped matches.')),
                    [],
                    [],
                    'SearchPathPost'
                )
            ],
            '/settings/cache' => [
                'get' => self::_op(
                    '',
                    'settingsCacheView',
                    _('Settings cache state'),
                    '',
                    $json(['type' => 'object'], _('Cache state.'))
                )
            ],
            '/settings/cache/flush' => [
                'post' => self::_op(
                    '',
                    'settingsCacheFlush',
                    _('Flush the settings cache'),
                    '',
                    // Route::settingsCacheFlush() answers `status`, not a
                    // `msg` (the contract walk found the mismatch).
                    $json(
                        [
                            'type' => 'object',
                            'properties' => ['status' => ['type' => 'string']]
                        ],
                        _('Flushed.')
                    )
                )
            ],
            '/settings/cache/refresh' => [
                'post' => self::_op(
                    '',
                    'settingsCacheRefresh',
                    _('Refresh the settings cache'),
                    '',
                    $json(
                        [
                            'type' => 'object',
                            'properties' => [
                                'status' => ['type' => 'string'],
                                'count' => ['type' => 'integer']
                            ]
                        ],
                        _('Refreshed. `count` is the number of settings read.')
                    )
                )
            ],
            '/snapin/createwithfile' => ['post' => self::_snapinCreateWithFileOp()],
            '/storagegroup/{id}/uploadsnapinfiles' => [
                'parameters' => [self::_idParameter()],
                'post' => self::_uploadSnapinFilesOp()
            ],
            '/plugin/{id}/install' => [
                'parameters' => [self::_idParameter()],
                'post' => self::_pluginInstallOp()
            ]
        ] + self::_webhookPaths() + self::_imageTransferPaths() + self::_snapinTransferPaths()
            + self::_storagePoolPaths() + self::_imageStorePaths() + self::_printerCatalogPaths();
    }

    /**
     * The storage pools of a node (#4095).
     *
     * @return array
     */
    private static function _storagePoolPaths()
    {
        $json = static function (array $schema) {
            return ['application/json' => ['schema' => $schema]];
        };
        $pool = self::_storagePoolSchema();
        $notice = [
            'type' => 'string',
            'nullable' => true,
            'description' => _('What you must still do on the node, or null. The folder of a pool '
                . 'that you turn off or remove stays exported over NFS until the FOG installer runs again on the node.')
        ];
        $list = [
            '200' => [
                'description' => _('The pools. The first one is the folder of the node when it has no record.'),
                'content' => $json([
                    'type' => 'object',
                    'properties' => ['pools' => ['type' => 'array', 'items' => $pool]]
                ])
            ]
        ];
        $noNode = self::_errorResponse('404', _('`storage_pool.not_found`: no such storage node.'));
        $noPool = self::_errorResponse('404', _('`storage_pool.not_found`: no such storage node, or it has no such pool.'));
        $minFree = $pool['properties']['minFree'];
        $id = self::_idParameter();
        $poolID = [
            'name' => 'poolID',
            'in' => 'path',
            'required' => true,
            'description' => _('The `id` of the pool.'),
            'schema' => ['type' => 'integer']
        ];
        return [
            '/storagenode/{id}/pools' => [
                'get' => self::_op(
                    '',
                    'storagepools',
                    _('List the storage pools of a storage node'),
                    _('Gives each pool with the state that FOG read last. It does not sign in to the node, '
                        . 'so a script can poll it. `state.at` has the time of the read, and is null before the first one. '
                        . 'Needs storagenode.view.'),
                    $list + $noNode,
                    [$id]
                ),
                'post' => self::_op(
                    '',
                    'storagepoolcreate',
                    _('Add a storage pool to a storage node'),
                    _('FOG signs in to the node and checks the folder. The folder must be there, and the storage account '
                        . 'must own it. FOG reads the filesystem UUID itself. The new pool is on, and it is not the default, '
                        . 'except the folder of the node when the node has no default. Run the FOG installer on the node '
                        . 'to export the folder. When the folder is part of an image store that FOG knows, FOG attaches it to that store at once. '
                        . 'Needs full access: a user, and the scopes of a token, that hold `*`.'),
                    [
                        '201' => [
                            'description' => _('The new pool.'),
                            'content' => $json(array_replace_recursive($pool, ['properties' => ['notice' => [
                                'type' => 'string',
                                'nullable' => true,
                                'description' => _('Whether FOG attached the folder to an image store, or why not. Null when no other folder of that store is known.')
                            ]]]))
                        ]
                    ] + self::_errorResponse(
                        '400',
                        _('`storage_pool.invalid`: the body has an unknown key or a bad value, or this folder can never be a pool.')
                    ) + $noNode + self::_errorResponse(
                        '409',
                        _('`storage_pool.conflict`: the node does not answer, the folder is not ready, it overlaps another folder of FOG, '
                            . 'it is the image store of a node in another storage group, '
                            . 'or it is on a shared disk and `sharedFilesystem` is not true. Nothing changed.')
                    ),
                    [$id],
                    [
                        'required' => true,
                        'content' => $json([
                            'type' => 'object',
                            'required' => ['path'],
                            'properties' => [
                                'path' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'description' => _('The full path of the folder on the node.'),
                                    'example' => '/data/images'
                                ],
                                'minFree' => $minFree + ['default' => 0],
                                'sharedFilesystem' => [
                                    'type' => 'boolean',
                                    'default' => false,
                                    'description' => _('True confirms a folder on the disk of / or of another folder of FOG.')
                                ]
                            ]
                        ])
                    ]
                )
            ],
            '/storagenode/{id}/pools/state' => [
                'get' => self::_op(
                    '',
                    'storagepoolstate',
                    _('Read the state of the storage pools of a storage node now'),
                    _('Signs in to the node and reads its folders, at most once a minute. A node that does not answer is '
                        . 'a 200 too: `state.key` is `unknown` and `state.why` says why. Needs storagenode.edit.'),
                    $list + $noNode,
                    [$id]
                )
            ],
            '/storagenode/{id}/pools/{poolID}' => [
                'patch' => self::_op(
                    '',
                    'storagepoolupdate',
                    _('Change a storage pool'),
                    _('Changes the minimum, the switch or the default. All the changes are saved, or none. '
                        . 'Send at least one key. Needs storagenode.edit. When the folder is part of an image store, the minimum goes to each '
                        . 'pool of that store. Then a caller who cannot see each storage node of the store gets a 403 for another minimum.'),
                    [
                        '200' => [
                            'description' => _('The changed pool.'),
                            'content' => $json(array_replace_recursive($pool, ['properties' => ['notice' => $notice]]))
                        ]
                    ] + self::_errorResponse(
                        '400',
                        _('`storage_pool.invalid`: the body is empty, or has an unknown key or a bad value.')
                    ) + $noPool + self::_errorResponse(
                        '409',
                        _('`storage_pool.conflict`: the pool is the default or is in use, so it cannot be turned off, '
                            . 'or it cannot be the default. Nothing changed.')
                    ),
                    [$id, $poolID],
                    [
                        'required' => true,
                        'content' => $json([
                            'type' => 'object',
                            'minProperties' => 1,
                            'properties' => [
                                'minFree' => $minFree,
                                'enabled' => ['type' => 'boolean'],
                                'default' => [
                                    'type' => 'boolean',
                                    'enum' => [true],
                                    'description' => _('Only true is accepted. To take the default away, make another pool the default.')
                                ]
                            ]
                        ])
                    ]
                ),
                'delete' => self::_op(
                    '',
                    'storagepooldelete',
                    _('Remove a storage pool'),
                    _('Removes the pool from FOG. The files on the disk stay, except the uploads of captures that were cut off. '
                        . 'Needs full access: a user, and the scopes of a token, that hold `*`.'),
                    [
                        '200' => [
                            'description' => _('The pool is removed.'),
                            'content' => $json(['type' => 'object', 'properties' => ['notice' => $notice]])
                        ]
                    ] + $noPool + self::_errorResponse(
                        '409',
                        _('`storage_pool.conflict`: the pool is the default, or an image, an archived generation or a task uses it, or it has the upload of a failed capture. '
                            . 'Nothing changed.')
                    ),
                    [$id, $poolID]
                )
            ]
        ];
    }

    /**
     * The image stores (#4248).
     *
     * @return array
     */
    private static function _imageStorePaths()
    {
        $json = static function (array $schema) {
            return ['application/json' => ['schema' => $schema]];
        };
        $store = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => [
                    'type' => 'string',
                    'description' => _('The name that a person set. Without one it is the storage node and the path of the first folder in `folders`.')
                ],
                'named' => [
                    'type' => 'boolean',
                    'description' => _('True when a person set the name.')
                ],
                'minFree' => [
                    'type' => 'integer',
                    'format' => 'int64',
                    'minimum' => 0,
                    'description' => _('The minimum of free bytes, 0 for none. Each storage pool of the store has it.')
                ],
                'folders' => [
                    'type' => 'array',
                    'description' => _('The folders that lead to the store, of the storage nodes that the caller can see.'),
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'nodeID' => ['type' => 'integer'],
                            'nodeName' => ['type' => 'string'],
                            'nodeEnabled' => ['type' => 'boolean'],
                            'path' => ['type' => 'string']
                        ]
                    ]
                ]
            ]
        ];
        $row = ['200' => ['description' => _('The image store.'), 'content' => $json($store)]];
        $noStore = self::_errorResponse('404', _('`image_store.not_found`: no such image store.'));
        $id = self::_idParameter();
        return [
            '/imagestore' => [
                'get' => self::_op(
                    '',
                    'imagestores',
                    _('List the image stores'),
                    _('An image store is one set of image files. Folders of several storage nodes, such as a share of a NAS, can lead to one store. '
                        . 'FOG finds the stores itself. The list has the stores that a storage node of the caller leads to. Needs storagenode.view.'),
                    [
                        '200' => [
                            'description' => _('The image stores, in the order of their names.'),
                            'content' => $json([
                                'type' => 'object',
                                'properties' => ['stores' => ['type' => 'array', 'items' => $store]]
                            ])
                        ]
                    ]
                )
            ],
            '/imagestore/{id}' => [
                'get' => self::_op(
                    '',
                    'imagestore',
                    _('Read an image store'),
                    _('Needs storagenode.view.'),
                    $row + $noStore,
                    [$id]
                ),
                'patch' => self::_op(
                    '',
                    'imagestorerename',
                    _('Change an image store'),
                    _('Changes the name, the minimum of free space, or both. All the changes are saved, or none. Send at least one key. '
                        . 'The name is only a label, and every user sees it. Needs storagenode.view and storagenode.edit. '
                        . 'A caller who cannot see each storage node of the store gets a 403 for another minimum.'),
                    $row + self::_errorResponse(
                        '400',
                        _('`image_store.invalid`: the body is empty, or has an unknown key or a bad value, '
                            . 'or no folder of the store is a storage pool, so FOG cannot keep a minimum. Nothing changed.')
                    ) + $noStore,
                    [$id],
                    [
                        'required' => true,
                        'content' => $json([
                            'type' => 'object',
                            'properties' => [
                                'name' => [
                                    'type' => 'string',
                                    'maxLength' => ImageStores::NAME_LENGTH,
                                    'description' => _('One line of text, with no emoji. FOG removes the spaces around it. '
                                        . 'An empty text, or the automatic name, brings the automatic name back.'),
                                    'example' => 'Main NAS'
                                ],
                                'minFree' => $store['properties']['minFree']
                            ]
                        ])
                    ]
                )
            ]
        ];
    }

    /**
     * One storage pool, as StoragePools::listing() gives it.
     *
     * @return array
     */
    private static function _storagePoolSchema()
    {
        $bytes = ['type' => 'integer', 'format' => 'int64', 'nullable' => true];
        return [
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'integer',
                    'nullable' => true,
                    'description' => _('null for the folder of the node when it has no record.')
                ],
                'nodeID' => ['type' => 'integer'],
                'path' => ['type' => 'string'],
                'ftppath' => ['type' => 'string'],
                'own' => [
                    'type' => 'boolean',
                    'description' => _('True for the folder of the node itself.')
                ],
                'filesystemUUID' => ['type' => 'string', 'nullable' => true],
                'default' => [
                    'type' => 'boolean',
                    'description' => _('True for the pool of an image that has no pool of its own.')
                ],
                'enabled' => ['type' => 'boolean'],
                // The requests take the same definition.
                'minFree' => [
                    'type' => 'integer',
                    'format' => 'int64',
                    'minimum' => 0,
                    'description' => _('The minimum of free bytes, 0 for none.')
                ],
                'images' => [
                    'type' => 'integer',
                    'description' => _('How many images have their files in it.')
                ],
                'generations' => [
                    'type' => 'integer',
                    'description' => _('How many archived generations are in it.')
                ],
                'state' => [
                    'type' => 'object',
                    'properties' => [
                        'key' => [
                            'type' => 'string',
                            'enum' => StoragePools::STATES
                        ],
                        'why' => [
                            'type' => 'string',
                            'nullable' => true,
                            'description' => _('Why the state is `unknown`: nokey, address, hung, nouuid, nohostkey, hostkey, refused, '
                                . 'unreachable or badanswer. A client must accept a value it does not know.')
                        ],
                        'problem' => [
                            'type' => 'string',
                            'nullable' => true,
                            'description' => _('Why the state is `notready`: link, uuid, owner, writable, dev or overlap. `overlap` can also be there with another state. '
                                . 'A client must accept a value it does not know.')
                        ],
                        'detail' => [
                            'type' => 'string',
                            'nullable' => true,
                            'description' => _('What a person reads when the folder overlaps another folder of the same machine. It names the folders only when the user can see both storage nodes. Otherwise null.')
                        ],
                        'at' => [
                            'type' => 'integer',
                            'format' => 'int64',
                            'nullable' => true,
                            'description' => _('When FOG read the node, in seconds since 1970-01-01 UTC. null before the first read.')
                        ],
                        'total' => $bytes,
                        'used' => $bytes,
                        'free' => $bytes,
                        'exported' => [
                            'type' => 'boolean',
                            'nullable' => true,
                            'description' => _('True when the node exports the folder over NFS. null when FOG does not know, and for the folder of the node itself.')
                        ]
                    ]
                ]
            ]
        ];
    }

    /** @return array Paths of the read-only Remote FOG printer catalog. */
    private static function _printerCatalogPaths()
    {
        if (!self::$_v1) {
            return [];
        }
        return [
            '/printercatalog' => ['get' => self::_op(
                '',
                'printercataloglist',
                _('List printers for remote mapping'),
                _('Requires HTTPS and an API token with the explicit printercatalog.export scope. The scope * does not include it. The user of the token also needs printer.view. The answer has no driver path, no settings path and no address.'),
                ['200' => [
                    'description' => _('The source identity, visible printers and the next cursor.'),
                    'content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'required' => ['serverId', 'data', 'next'],
                        'properties' => [
                            'serverId' => ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$'],
                            'next' => ['type' => 'integer', 'nullable' => true],
                            'data' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['id', 'name', 'type', 'hasDriver', 'hasConfig'],
                                'properties' => [
                                    'id' => ['type' => 'integer', 'minimum' => 1],
                                    'name' => ['type' => 'string'],
                                    'type' => ['type' => 'string', 'enum' => \FOG\Items\Printer::TYPES],
                                    'hasDriver' => ['type' => 'boolean'],
                                    'hasConfig' => ['type' => 'boolean'],
                                ],
                            ]],
                        ],
                    ]]],
                ]] + self::_errorResponse('400', _('Invalid printer, cursor or limit.'))
                    + self::_errorResponse('401', _('`auth.bearer_required`: this route needs a Bearer API token.'))
                    + self::_errorResponse('403', _('`auth.tls_required`: the request did not use HTTPS. `auth.forbidden`: the token does not name printercatalog.export, or its user does not have printercatalog.export and printer.view.'))
                    + self::_errorResponse('503', _('`server.unavailable`: this server has no export identity yet.')),
                [
                    ['name' => 'printer', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                    ['name' => 'after', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                    ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]],
                ]
            )],
        ];
    }

    /** @return array Paths of the source-side Remote FOG snapin transfer API. */
    private static function _snapinTransferPaths()
    {
        if (!self::$_v1) {
            return [];
        }
        $item = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['id', 'name', 'size', 'sha512', 'hasArguments'],
            'properties' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
                'name' => ['type' => 'string'],
                'size' => ['type' => 'integer', 'minimum' => 0],
                'sha512' => ['type' => 'string', 'pattern' => '^[0-9a-f]{128}$'],
                'hasArguments' => ['type' => 'boolean'],
            ],
        ];
        // The catalog also says whether a grant can name a node now.
        $listed = $item;
        $listed['required'][] = 'transferable';
        $listed['properties']['transferable'] = [
            'type' => 'boolean',
            'description' => _('True when a node can serve the file over HTTPS.'),
        ];
        $transport = _('Requires HTTPS and an API token with the explicit snapintransfer.pull scope.');
        $refused = _('`auth.tls_required`: the request did not use HTTPS. `auth.forbidden`: the token or its user does not have the snapintransfer.pull permission by name.');
        $bearer = _('`auth.bearer_required`: this route needs a Bearer API token.');
        return [
            '/snapintransfer' => [
                'get' => self::_op(
                    '',
                    'snapintransferlist',
                    _('List snapins shared for remote pull'),
                    $transport,
                    ['200' => [
                        'description' => _('The shared snapins and the next cursor.'),
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['data', 'next'],
                            'properties' => [
                                'data' => ['type' => 'array', 'items' => $listed],
                                'next' => ['type' => 'integer', 'nullable' => true],
                            ],
                        ]]],
                    ]] + self::_errorResponse('400', _('Invalid cursor or limit.'))
                    + self::_errorResponse('401', $bearer)
                    + self::_errorResponse('403', $refused),
                    [
                        ['name' => 'after', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                        ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]],
                    ]
                ),
            ],
            '/snapintransfer/{id}' => [
                'parameters' => [self::_idParameter()],
                'post' => self::_op(
                    '',
                    'snapintransfergrant',
                    _('Mint a transfer grant for a shared snapin'),
                    $transport . ' ' . _('Send the grant as a Bearer token to the returned HTTPS content URL. Verify the node pin, byte count and SHA-512 before accepting the file.'),
                    ['201' => [
                        'description' => _('The short-lived snapin grant.'),
                        'headers' => ['Cache-Control' => ['schema' => ['type' => 'string'], 'description' => 'no-store']],
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['snapin', 'url', 'pin', 'token', 'expires'],
                            'properties' => [
                                'snapin' => $item,
                                'url' => ['type' => 'string', 'format' => 'uri'],
                                'pin' => ['type' => 'string'],
                                'token' => ['type' => 'string'],
                                // Nullable as every v1 date-time is. The grant always sends a value.
                                'expires' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                            ],
                        ]]],
                    ]] + self::_errorResponse('401', $bearer)
                    + self::_errorResponse('403', $refused)
                    + self::_errorResponse('404', _('No shared snapin is available to this token.'))
                    + self::_errorResponse('409', _('`snapintransfer.no_serving_node`: no server can serve this snapin over HTTPS.'))
                ),
            ],
        ];
    }


    /**
     * The two image transfer routes (ADR 0055, D3), for /api/v1 only.
     *
     * The routes answer 404 on the unversioned prefix, so the unversioned
     * document does not list them. Both need a Bearer API token that holds
     * imagetransfer.pull. The 409 carries one of three problem codes, which
     * the description names.
     *
     * @return array
     */
    private static function _imageTransferPaths()
    {
        if (!self::$_v1) {
            return [];
        }
        $bearer = _('This route needs a Bearer API token. A session, basic '
            . 'auth or the legacy token pair answers `auth.bearer_required` '
            . 'with a `WWW-Authenticate: Bearer` header.');
        $string = ['type' => 'string'];
        $engines = [
            'name' => 'engines',
            'in' => 'query',
            'required' => false,
            'schema' => $string,
            'example' => ImagingEngine::PARTCLONE . ',' . ImagingEngine::WIM,
            'description' => _('The imaging engines the caller can pull, '
                . 'joined with commas. Only the exact name `wim` has an '
                . 'effect: without it, the list leaves out every WIM image '
                . 'and the grant of one answers 409. A Partclone image needs '
                . 'no value.')
        ];
        $grant = [
            'type' => 'object',
            'required' => [
                'image', 'generation', 'manifest', 'url', 'pin', 'token',
                'expires'
            ],
            'properties' => [
                'image' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'description' => _('The image definition, in the shape '
                        . 'GET /image/export gives one row. References go by '
                        . 'name. It also has `wimIndex` and '
                        . '`wimAppliedBytes`, which the export leaves out.')
                ],
                'generation' => ['type' => 'integer'],
                'manifest' => $string + [
                    'description' => _('The SHA-256 of the manifest body the '
                        . 'node serves for this generation.')
                ],
                'url' => $string + [
                    'description' => _('The content URL of the chosen node.')
                ],
                'pin' => $string + [
                    'description' => _('The TLS pin of the chosen node, the '
                        . 'base64 of a SHA-256.')
                ],
                'token' => $string + [
                    'description' => _('The transfer token. It is shown '
                        . 'once. It reads this one generation of this one '
                        . 'image from the chosen node, until it expires or '
                        . 'the API token that minted it is revoked.')
                ],
                // Nullable as every v1 date-time is (the rule of the v1
                // document). The grant always sends a value.
                'expires' => $string + [
                    'format' => 'date-time',
                    'nullable' => true,
                    'description' => _('When the transfer token expires, '
                        . 'RFC 3339 in UTC.')
                ]
            ]
        ];
        $listItem = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => $string,
                'generation' => ['type' => 'integer'],
                'createdTime' => $string + [
                    'description' => _('The original capture time in UTC (YYYY-MM-DD HH:MM:SS), '
                        . 'when recorded and the current generation is transferable.')
                ],
                'size' => [
                    'type' => 'integer',
                    'description' => _('The sum of the file sizes of the '
                        . 'current generation, 0 when it has no manifest.')
                ],
                'transferable' => [
                    'type' => 'boolean',
                    'description' => _('True when a node holds a verified '
                        . 'copy of the current generation and can serve it '
                        . 'over HTTPS.')
                ]
            ]
        ];
        $listPage = self::_listEnvelopeSchema();
        $listPage['properties']['data']['items'] = $listItem;
        $peerFields = [
            'key' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
            'nonce' => ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$'],
            'os' => ['type' => 'string', 'enum' => ['windows', 'linux', 'darwin']]
        ];
        $peer = self::_op(
            '',
            'agentpeerapproval',
            _('Check a current agent approval for a paired server'),
            _('Requires an enabled pairing and its explicitly scoped Bearer API token. Object scope applies.'),
            [
                '200' => [
                    'description' => _('The current local approval, bound to this query.'),
                    'content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'required' => ['key', 'nonce', 'os', 'approved'],
                        'properties' => $peerFields + ['approved' => ['type' => 'boolean', 'enum' => [true]]]
                    ]]]
                ]
            ] + self::_errorResponse('401', $bearer)
                + self::_errorResponse('403', _('The token owner lacks permission to check peer approvals.'))
                + self::_errorResponse('404', _('No applicable peer approval.'))
        );
        $peer['requestBody'] = ['required' => true, 'content' => ['application/json' => [
            'schema' => [
                'type' => 'object',
                'required' => ['key', 'nonce', 'os'],
                'properties' => $peerFields
            ],
            'example' => ['key' => str_repeat('0', 64), 'nonce' => str_repeat('0', 32), 'os' => 'linux']
        ]]];
        return [
            '/agent-peer-approval' => ['post' => $peer],
            '/imagetransfer/firmware' => [
                'get' => self::_op(
                    '',
                    'peerfirmwarecache',
                    _('Read the paired server firmware cache'),
                    _('Lists the local metadata pair and CAB files or returns one named file. Requires HTTPS and the existing pairing permission.') . ' ' . $bearer,
                    [
                        '200' => [
                            'description' => _('The cache manifest, or the named file when file is supplied.'),
                            'content' => [
                                'application/json' => ['schema' => [
                                    'type' => 'object',
                                    'required' => ['files'],
                                    'properties' => ['files' => [
                                        'type' => 'object',
                                        'additionalProperties' => [
                                            'type' => 'object',
                                            'required' => ['size', 'mtime', 'sha256'],
                                            'properties' => [
                                                'size' => ['type' => 'integer'],
                                                'mtime' => ['type' => 'integer'],
                                                'sha256' => $string,
                                            ],
                                        ],
                                    ]],
                                ]],
                                'application/octet-stream' => ['schema' => $string + ['format' => 'binary']],
                            ],
                        ],
                    ] + self::_errorResponse('401', $bearer)
                        + self::_errorResponse('403', _('HTTPS or the pairing permission is required.'))
                        + self::_errorResponse('404', _('The cache or file is unavailable.')),
                    [['name' => 'file', 'in' => 'query', 'schema' => $string]]
                ),
            ],
            '/imagetransfer/settings' => [
                'get' => self::_op(
                    '',
                    'peersharedsettings',
                    _('Read shareable settings for a paired server'),
                    _('Returns installed, allowlisted display settings over HTTPS. Missing settings are omitted. An empty string is a stored value. Each key occurs at most once.') . ' ' . $bearer,
                    [
                        '200' => [
                            'description' => _('Shareable settings.'),
                            'headers' => [
                                'Cache-Control' => ['schema' => ['type' => 'string', 'enum' => ['no-store']]],
                            ],
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'required' => ['format', 'fogVersion', 'settings'],
                                'properties' => [
                                    'format' => ['type' => 'integer', 'enum' => [1]],
                                    'fogVersion' => $string,
                                    'settings' => ['type' => 'array', 'items' => [
                                        'type' => 'object',
                                        'required' => ['key', 'type', 'value'],
                                        'properties' => [
                                            'key' => $string,
                                            'type' => ['type' => 'string', 'enum' => ['string', 'bool', 'int', 'enum']],
                                            'value' => $string,
                                        ],
                                    ]],
                                ],
                            ]]],
                        ],
                    ] + self::_errorResponse('401', $bearer)
                        + self::_errorResponse('403', _('HTTPS and the pairing permission are required.'))
                        + self::_errorResponse('500', _('The shared settings could not be exported.'))
                ),
            ],
            '/imagetransfer/versions' => [
                'get' => self::_op(
                    '',
                    'peerversioninformation',
                    _('Read installed versions for a paired server'),
                    _('Reads the installed FOG version and local FOS boot file inventory. Requires the existing pairing permission on /api/v1.') . ' ' . $bearer,
                    [
                        '200' => [
                            'description' => _('Installed version information.'),
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'required' => ['version', 'channel', 'hasBuild', 'files'],
                                'properties' => [
                                    'version' => $string,
                                    'channel' => $string,
                                    'commit' => $string,
                                    'commitTime' => $string,
                                    'hasBuild' => ['type' => 'boolean'],
                                    'files' => ['type' => 'array', 'items' => [
                                        'type' => 'object',
                                        'required' => ['name', 'role', 'version', 'release'],
                                        'properties' => [
                                            'name' => $string,
                                            'role' => ['type' => 'string', 'enum' => ['kernel', 'init']],
                                            'version' => $string,
                                            'release' => $string,
                                        ],
                                    ]],
                                ],
                            ]]],
                        ],
                    ] + self::_errorResponse('401', $bearer)
                        + self::_errorResponse('403', _('The token lacks the pairing permission.'))
                ),
            ],
            '/imagetransfer' => [
                'get' => self::_op(
                    '',
                    'imagetransferlist',
                    _('List the images the caller may pull'),
                    _('The images whose Allow remote pull box is ticked and '
                        . 'that the acting user\'s object scope allows. Core '
                        . 'does not scope images; a plugin can. On /api/v1 '
                        . 'only.') . ' ' . $bearer,
                    [
                        // The v1 list envelope (V1Shape::envelope() adds
                        // page and links), with this route's rows.
                        '200' => [
                            'description' => _('The images.'),
                            'content' => ['application/json' => [
                                'schema' => $listPage
                            ]]
                        ]
                    ] + self::_errorResponse('401', $bearer),
                    [$engines]
                )
            ],
            '/imagetransfer/{id}' => [
                'parameters' => [self::_idParameter()],
                'post' => self::_op(
                    '',
                    'imagetransfergrant',
                    _('Mint a transfer grant for one image'),
                    _('Names one node, the generation, the manifest hash, the '
                        . 'node URL and pin, and a transfer token. Only the '
                        . 'token hash is stored. The answer is sent with '
                        . '`Cache-Control: no-store`. On /api/v1 only.')
                    . ' ' . $bearer,
                    [
                        '201' => [
                            'description' => _('The grant.'),
                            'headers' => [
                                'Cache-Control' => [
                                    'schema' => $string,
                                    'description' => _('Always `no-store`.')
                                ]
                            ],
                            'content' => ['application/json' => ['schema' => $grant]]
                        ]
                    ]
                    + self::_errorResponse('401', $bearer)
                    + self::_errorResponse(
                        '404',
                        _('No such image, an image without the Allow remote '
                            . 'pull box ticked, or an image outside the '
                            . 'caller\'s object scope (core does not scope '
                            . 'images; a plugin can). The three are not told '
                            . 'apart.')
                    )
                    + self::_errorResponse(
                        '409',
                        _('`imagetransfer.not_verified`: no node holds a '
                            . 'verified copy of the current generation. '
                            . '`imagetransfer.no_serving_node`: a verified '
                            . 'copy exists, but no node that holds it has '
                            . 'serveHttps and a pin. '
                            . '`imagetransfer.engine_unsupported`: the image '
                            . 'is a WIM image and `engines` does not name '
                            . '`wim`.')
                    ),
                    [$engines]
                )
            ]
        ];
    }

    /**
     * The webhook routes (ADR 0051 section 6).
     *
     * A fixed set on one class, written out here and not generated: the
     * routes are not the generic CRUD shape. Both documents carry them. The
     * differences between them are the create status (201 and Location on v1,
     * 200 unversioned), the list envelope, and the validation status (422 on
     * v1, 400 unversioned), which _problemResponses() and the shared
     * helpers already switch on self::$_v1.
     *
     * @return array
     */
    private static function _webhookPaths()
    {
        $ref = ['$ref' => '#/components/schemas/Webhook'];
        $created = ['$ref' => '#/components/schemas/WebhookCreated'];
        $page = function ($schema) {
            return [
                'description' => _('One page, in the shape of every list.'),
                'content' => ['application/json' => ['schema' => ['$ref' => $schema]]]
            ];
        };
        $one = function ($schema, $description) {
            return [
                'description' => $description,
                'content' => ['application/json' => ['schema' => $schema]]
            ];
        };
        $notOwned = _('No such webhook. An endpoint that another user owns '
            . 'answers the same, so an id does not show whether it exists. '
            . 'A holder of `*` sees every endpoint.');
        $badBody = _('The body is not a JSON object, a field is unknown or '
            . 'not valid, or the URL is refused by the URL guard. The '
            . 'refused field is in `errors`. On /api/v1 the validation.* '
            . 'codes answer 422 instead.');
        $keyGone = _('The signing key file of this server is missing or bad, '
            . 'so no secret can be stored. Nothing was saved. The problem '
            . 'code is `webhook.key_unavailable`.');
        $secretNote = _('The answer carries `secret`, the plaintext signing '
            . 'secret, once. Only its hash and its ciphertext are stored, so '
            . 'no later answer can show it again.');
        $createdResponse = self::$_v1
            ? ['201' => $one($created, _('The created endpoint, with its secret.'))
                + ['headers' => ['Location' => ['$ref' => '#/components/headers/Location']]]]
            : ['200' => $one($created, _('The created endpoint, with its secret.'))];
        $writeBody = function ($required) {
            return [
                'required' => true,
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'required' => $required,
                    'properties' => [
                        'url' => [
                            'type' => 'string',
                            'maxLength' => 2048,
                            'description' => _('An http or https URL. It must pass the URL guard.')
                        ],
                        'name' => ['type' => 'string', 'maxLength' => 255],
                        'events' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'string',
                                // The nine entity events (#3216) are v1 only:
                                // a new enum value would change the frozen
                                // unversioned document.
                                'enum' => self::$_v1
                                    ? array_merge(
                                        ['task.completed', 'task.failed', 'task.canceled'],
                                        \FOG\Webhook\EntityEvents::WIRE_NAMES,
                                        ['task.*']
                                    )
                                    : ['task.completed', 'task.failed', 'task.canceled', 'task.*']
                            ],
                            'description' => _('The events to send. An empty list is every event.')
                        ] + (self::$_v1 ? ['maxItems' => \FOG\Webhook\Endpoints::MAX_EVENTS] : []),
                        'enabled' => ['type' => 'boolean', 'default' => true]
                    ]
                ]]]
            ];
        };
        $updateBody = $writeBody([]);
        $updateBody['content']['application/json']['schema']['properties']['paused'] = [
            'type' => 'boolean',
            'enum' => [false],
            'description' => _('Only false is accepted. It resumes a paused '
                . 'endpoint and sets its dead count to 0. The sender pauses '
                . 'an endpoint, never a client.')
        ];
        $idParam = [self::_idParameter()];
        $pageParams = [
            ['$ref' => '#/components/parameters/start'],
            ['$ref' => '#/components/parameters/length']
        ];
        return [
            '/webhook' => [
                'get' => self::_op(
                    '',
                    'webhooklist',
                    _('List webhook endpoints'),
                    _('The endpoints the caller owns. A holder of `*` sees '
                        . 'every endpoint. The page size is 100 unless '
                        . '`length` says otherwise, and 500 at most.'),
                    ['200' => $page('#/components/schemas/WebhookPage')],
                    $pageParams
                ),
                'post' => self::_op(
                    '',
                    'webhookcreate',
                    _('Create a webhook endpoint'),
                    $secretNote . ' ' . _('Idempotency-Key is not read on this '
                        . 'route, because the replay store would keep the '
                        . 'secret.'),
                    $createdResponse
                    + self::_errorResponse('400', $badBody)
                    + self::_errorResponse('503', $keyGone),
                    [],
                    $writeBody(['url'])
                )
            ],
            '/webhook/{id}' => [
                'parameters' => $idParam,
                'get' => self::_op(
                    '',
                    'webhookget',
                    _('Get a webhook endpoint'),
                    _('Never the secret, its hash or its ciphertext.'),
                    ['200' => $one($ref, _('The endpoint.'))]
                    + self::_errorResponse('404', $notOwned)
                ),
                'put' => self::_op(
                    '',
                    'webhookupdate',
                    _('Edit a webhook endpoint'),
                    _('A partial update: only the fields sent change. A new '
                        . 'URL is checked again by the URL guard. On 1.x PUT '
                        . 'is also a partial update. That is a known '
                        . 'deviation from RFC 9110, and PATCH is the verb to '
                        . 'use for it.'),
                    ['200' => $one($ref, _('The saved endpoint.'))]
                    + self::_errorResponse('400', $badBody)
                    + self::_errorResponse('404', $notOwned),
                    [],
                    $updateBody,
                    'Update'
                ),
                'patch' => self::_op(
                    '',
                    'webhookupdate',
                    _('Edit a webhook endpoint'),
                    _('A partial update: only the fields sent change. A new '
                        . 'URL is checked again by the URL guard. On 1.x PUT '
                        . 'is also a partial update. That is a known '
                        . 'deviation from RFC 9110, and PATCH is the verb to '
                        . 'use for it.'),
                    ['200' => $one($ref, _('The saved endpoint.'))]
                    + self::_errorResponse('400', $badBody)
                    + self::_errorResponse('404', $notOwned),
                    [],
                    $updateBody,
                    'Patch'
                ),
                'delete' => self::_op(
                    '',
                    'webhookdelete',
                    _('Delete a webhook endpoint'),
                    _('Also deletes its deliveries and attempts.'),
                    // The answer names the deleted id as well as the msg.
                    ['200' => [
                        'description' => _('Success.'),
                        'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'msg' => ['type' => 'string']
                            ]
                        ]]]
                    ]]
                    + self::_errorResponse('404', $notOwned)
                )
            ],
            '/webhook/{id}/rotate' => [
                'parameters' => $idParam,
                'post' => self::_op(
                    '',
                    'webhookrotate',
                    _('Rotate the signing secret of a webhook endpoint'),
                    $secretNote . ' ' . _('The old secret keeps working for '
                        . '24 hours: the sender signs with both. A second '
                        . 'rotation inside the 24 hours drops the oldest '
                        . 'secret.'),
                    ['200' => $one($created, _('The endpoint, with its new secret.'))]
                    + self::_errorResponse('404', $notOwned)
                    + self::_errorResponse('503', $keyGone)
                )
            ],
            '/webhook/{id}/test' => [
                'parameters' => $idParam,
                'post' => self::_op(
                    '',
                    'webhooktest',
                    _('Send a test event to a webhook endpoint'),
                    _('Queues one `webhook.test` delivery for this endpoint '
                        . 'only and returns at once. The sender sends it on '
                        . 'its next pass. `data` of the event holds the '
                        . 'endpoint id.'),
                    ['202' => $one(
                        ['$ref' => '#/components/schemas/WebhookQueued'],
                        _('Queued. `id` is the delivery id.')
                    )]
                    + self::_errorResponse('404', $notOwned)
                )
            ],
            '/webhook/{id}/deliveries' => [
                'parameters' => $idParam,
                'get' => self::_op(
                    '',
                    'webhookdeliveries',
                    _('List the deliveries of a webhook endpoint'),
                    _('Newest first. `attempts` lists every attempt of a '
                        . 'delivery, newest first, and `attemptCount` is '
                        . 'their number. `lastResponse` and the `response` '
                        . 'of an attempt, the first 1 KiB of an answer of '
                        . 'the endpoint, and the `error` of an attempt, which '
                        . 'can name an internal address, are in a row only '
                        . 'for a caller that holds webhook.edit.'),
                    ['200' => $page('#/components/schemas/WebhookDeliveryPage')]
                    + self::_errorResponse('404', $notOwned),
                    $pageParams
                )
            ],
            '/webhook/delivery/{id}/redeliver' => [
                'parameters' => $idParam,
                'post' => self::_op(
                    '',
                    'webhookredeliver',
                    _('Send a webhook delivery again'),
                    _('A dead or delivered delivery goes back to pending with '
                        . '0 attempts, due now. The sender sends it on its '
                        . 'next pass.'),
                    ['202' => $one(
                        ['$ref' => '#/components/schemas/WebhookQueued'],
                        _('Queued. `id` is the delivery id.')
                    )]
                    + self::_errorResponse('404', $notOwned)
                    + self::_conflictResponse(_('The delivery is still pending.'))
                )
            ]
        ];
    }

    /**
     * The webhook schemas.
     *
     * Registered by _schemas(). No stored secret field is in any of them.
     *
     * @return array
     */
    private static function _webhookSchemas()
    {
        $endpoint = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'ownerID' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'url' => ['type' => 'string'],
                'events' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => _('An empty list is every event.')
                ],
                'enabled' => ['type' => self::$_v1 ? 'boolean' : 'integer'],
                'paused' => [
                    'type' => self::$_v1 ? 'boolean' : 'integer',
                    'description' => _('Set by the sender after 50 dead deliveries in a row.')
                ],
                'deadCount' => ['type' => 'integer'],
                'prevSecretExpires' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => _('While the old secret still works after a rotation. Null otherwise.')
                ],
                'createdTime' => ['type' => 'string'],
                'createdBy' => ['type' => 'string']
            ]
        ];
        $withSecret = $endpoint;
        $withSecret['properties']['secret'] = [
            'type' => 'string',
            'description' => _('The plaintext signing secret, 64 hex '
                . 'characters. It is in this answer only.')
        ];
        // v1 sends zoned RFC 3339, null in the storage boundary window; the
        // unversioned document is frozen (ADR 0050) and keeps the plain string.
        $attemptTime = ['type' => 'string'];
        $nextAttempt = ['type' => 'string', 'nullable' => true];
        if (self::$_v1) {
            $attemptTime['format'] = 'date-time';
            $attemptTime['nullable'] = true;
            $nextAttempt['format'] = 'date-time';
        }
        $delivery = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'eventId' => ['type' => 'string', 'description' => _('The event id, as in `X-FOG-Delivery`.')],
                'type' => ['type' => 'string'],
                'state' => ['type' => 'string', 'enum' => ['pending', 'delivered', 'dead']],
                'attemptCount' => ['type' => 'integer'],
                'attempts' => [
                    'type' => 'array',
                    'description' => _('Every attempt, newest first.'),
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'time' => $attemptTime,
                            'status' => ['type' => 'integer', 'description' => _('The HTTP status, or 0 when no answer came.')],
                            'durationMs' => ['type' => 'integer'],
                            'error' => [
                                'type' => 'string',
                                'description' => _('Why the attempt failed. Only for a caller that holds webhook.edit.')
                            ],
                            'response' => [
                                'type' => 'string',
                                'nullable' => true,
                                'description' => _('The first 1 KiB of the answer. Only for a caller that holds webhook.edit.')
                            ]
                        ]
                    ]
                ],
                'nextAttempt' => $nextAttempt,
                'lastStatus' => ['type' => 'integer', 'nullable' => true],
                'lastDurationMs' => ['type' => 'integer', 'nullable' => true],
                'lastResponse' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => _('The first 1 KiB of the last answer. Only for a caller that holds webhook.edit.')
                ]
            ]
        ];
        return [
            'Webhook' => $endpoint,
            'WebhookCreated' => $withSecret,
            'WebhookDelivery' => $delivery,
            'WebhookQueued' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'state' => ['type' => 'string', 'enum' => ['pending']]
                ]
            ],
            'WebhookPage' => self::_pageSchema('#/components/schemas/Webhook'),
            'WebhookDeliveryPage' => self::_pageSchema('#/components/schemas/WebhookDelivery')
        ];
    }

    /**
     * POST /plugin/{id}/install.
     *
     * Written out here rather than falling out of the generic shapes for
     * the same reason the upload routes are: it is an action, not CRUD on
     * a row. The generic edit route cannot express it, and deliberately
     * refuses to pretend it can -- plugins.installed and plugins.schema
     * are server-owned, because both record what this operation DID.
     *
     * @return array
     */
    private static function _pluginInstallOp()
    {
        $op = self::_op(
            '',
            'pluginInstall',
            _('Install a plugin'),
            _('Activates the plugin, applies its schema migrations, and '
                . 'records the result -- the same three steps, in the same '
                . 'order, as the Install action in the web UI. Idempotent: '
                . 'migration steps are append-only and are resumed from the '
                . 'count already applied, so calling this on an installed '
                . 'plugin applies only steps it has not seen, which is what '
                . 'the UI calls Upgrade. Setting `installed` through the '
                . 'generic edit route instead is refused: that column '
                . 'records that this operation succeeded, and asserting it '
                . 'without running the migrations leaves the plugin\'s '
                . 'routes in this document while its tables do not exist.'),
            [
                '204' => ['description' => _('The plugin is installed and '
                    . 'its schema is up to date.')],
                '400' => [
                    'description' => _('The server refuses to activate this '
                        . 'plugin, or the plugin declares no schema() '
                        . 'migrations and is already installed, so '
                        . 're-running its installer would drop and recreate '
                        . 'its tables. The message says which.'),
                    'content' => self::_problemContent()
                ],
                '404' => [
                    'description' => _('No plugin with that id.'),
                    'content' => self::_problemContent()
                ],
                '500' => [
                    'description' => _('A migration step failed. The plugin '
                        . 'is left activated and not marked installed.'),
                    'content' => self::_problemContent()
                ]
            ]
        );
        return $op;
    }

    /**
     * POST /snapin/createwithfile.
     *
     * The two upload routes are the only operations in the document whose
     * request is multipart rather than JSON, which is why they are written
     * out here rather than falling out of the generic create shape -- the
     * generic shape describes an application/json body built from the
     * model's columns, and these take form fields and a binary.
     *
     * Field names, requiredness and status codes come from the endpoint's
     * own published documentation on GH-823, not from reading the handler,
     * so this describes the contract that was announced to callers.
     *
     * @return array
     */
    private static function _snapinCreateWithFileOp()
    {
        // $ref only if the snapin schema is actually in the document. The
        // class list is mutable at runtime through API_VALID_CLASSES, so a
        // plugin can remove snapin, and a fixed path is emitted either way
        // -- a dangling $ref does not degrade, it stops the whole document
        // resolving in any client that reads it.
        $snapinSchema = in_array('snapin', self::_documentedClasses(), true)
            ? ['$ref' => '#/components/schemas/' . self::schemaName('snapin')]
            : ['type' => 'object'];
        $op = self::_op(
            '',
            'snapinCreateWithFile',
            _('Create a snapin and upload its file'),
            _('multipart/form-data, not JSON. The file goes to the master '
                . 'storage node of the group given, and FOGSyncReplicator '
                . 'propagates it to the rest of the group on its normal '
                . 'cycle. The file name must not be named by another snapin '
                . 'stored in the same place (409 `resource.duplicate`, field '
                . '`file`), nor needed by a snapin in Recently Deleted (409 '
                . '`request.conflict`); a file that no snapin needs is '
                . 'replaced. Names matching /ssl/i are refused -- that path '
                . 'is reserved.'),
            [
                '201' => [
                    'description' => _('Created. The body is the new snapin, '
                        . 'the same shape as GET /snapin/{id}.'),
                    'content' => [
                        'application/json' => ['schema' => $snapinSchema]
                    ]
                ] + (self::$_v1 ? [
                    'headers' => [
                        'Location' => ['$ref' => '#/components/headers/Location']
                    ]
                ] : []),
                '409' => [
                    'description' => ltrim(self::_duplicateResource())
                        . ' ' . _('The fields are `name` and `file`.')
                        . ' ' . _('`request.conflict`: a snapin in Recently '
                            . 'Deleted needs the file, FOG could not check '
                            . 'that, or the storage server is deleting an old '
                            . 'file with this name now. `detail` says what to '
                            . 'do. Nothing is written.'),
                    'content' => self::_problemContent()
                ],
                '500' => [
                    'description' => _('Transport to the master storage node '
                        . 'failed, or the row would not save after the file '
                        . 'had landed.'),
                    'content' => self::_problemContent()
                ]
            ] + self::_uploadTooLargeResponse(),
            [],
            [
                'required' => true,
                'content' => [
                    'multipart/form-data' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['snapinfile', 'snapin', 'storagegroup'],
                            'properties' => [
                                'snapinfile' => [
                                    'type' => 'string',
                                    'format' => 'binary',
                                    'description' => _('The file itself.')
                                ],
                                'snapin' => [
                                    'type' => 'string',
                                    'description' => _('Name. Must be unique.')
                                ],
                                'storagegroup' => [
                                    'type' => 'integer',
                                    'description' => _('Id of the storage '
                                        . 'group whose master receives the '
                                        . 'file.')
                                ],
                                'description' => ['type' => 'string'],
                                'packtype' => [
                                    'type' => 'integer',
                                    'default' => 0,
                                    'description' => _('0 is a normal snapin, '
                                        . '1 a snapin pack the client extracts '
                                        . 'before running.')
                                ],
                                'rw' => [
                                    'type' => 'string',
                                    'description' => _('Run With interpreter.')
                                ],
                                'rwa' => [
                                    'type' => 'string',
                                    'description' => _('Run With arguments.')
                                ],
                                'args' => ['type' => 'string'],
                                'action' => [
                                    'type' => 'string',
                                    'description' => _('reboot, shutdown, or '
                                        . 'empty.')
                                ],
                                'timeout' => [
                                    'type' => 'integer',
                                    'default' => 0,
                                    'description' => _('Seconds before the '
                                        . 'client gives up. 0 is no timeout.')
                                ],
                                'rerunLimit' => [
                                    'type' => 'integer',
                                    'minimum' => \FOG\Items\Snapin::REBOOT_RERUNS_MIN,
                                    'maximum' => \FOG\Items\Snapin::REBOOT_RERUNS_MAX,
                                    'default' => \FOG\Items\Snapin::REBOOT_RERUNS_DEFAULT,
                                    'description' => _('Max reboot re-runs: '
                                        . 'how many times a task may reboot '
                                        . 'the host and run again on a '
                                        . 'reboot_rerun answer.')
                                ],
                                'isEnabled' => [
                                    'type' => 'string',
                                    'description' => _('Present means enabled.')
                                ],
                                'toReplicate' => [
                                    'type' => 'string',
                                    'description' => _('Present means include '
                                        . 'in replication.')
                                ],
                                'isHidden' => [
                                    'type' => 'string',
                                    'description' => _('Present means hidden '
                                        . 'from the UI list.')
                                ],
                                'beforeSoftware' => [
                                    'type' => 'string',
                                    'description' => _('Present means the '
                                        . 'snapin runs before the host\'s '
                                        . 'software.')
                                ],
                                'os' => [
                                    'type' => 'string',
                                    'enum' => \FOG\Items\Snapin::OSES,
                                    'default' => '',
                                    'description' => _('The OS the snapin '
                                        . 'runs on. Empty means any OS.')
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        );
        return $op;
    }

    /**
     * The 413 of the two upload routes (#3662). v1 only: the unversioned
     * document gains no status code (ADR 0050).
     *
     * @return array
     */
    private static function _uploadTooLargeResponse()
    {
        return self::$_v1 ? [
            '413' => [
                'description' => _('The upload is larger than post_max_size in php.ini, or it has more files than max_file_uploads. Nothing is written.'),
                'content' => self::_problemContent()
            ]
        ] : [];
    }

    /**
     * POST /storagegroup/{id}/uploadsnapinfiles.
     *
     * @return array
     */
    private static function _uploadSnapinFilesOp()
    {
        $op = self::_op(
            '',
            'uploadSnapinFiles',
            _('Upload snapin files to a storage group'),
            _('multipart/form-data, not JSON. Transport only -- no snapin row '
                . 'is created or touched, so this is how a caller pre-stages '
                . 'files to attach later. The field name must be snapinfiles[] '
                . 'even for a single file. Every file is validated before any '
                . 'transfer begins, and a transfer that fails replaces no '
                . 'file. If a file cannot be moved into place at the end, the '
                . 'files moved before it stay. A file that a snapin '
                . 'names in the same place is refused before any transfer '
                . '(409 `resource.duplicate`, field `snapinfiles`), and so is '
                . 'one that a snapin in Recently Deleted needs (409 '
                . '`request.conflict`). A name that a snapin takes during the '
                . 'upload gets the same 409. Then no file is written. A file '
                . 'that no snapin needs is replaced.'),
            [
                '204' => ['description' => _('Every file was uploaded.')],
                '409' => [
                    'description' => _('`resource.duplicate`: a snapin names '
                        . 'one of the files in the same place (the same '
                        . 'storage group, or a group with a node at the same '
                        . 'address and snapin path). The field in `errors` is '
                        . '`snapinfiles`. Upload under another name, or change '
                        . 'that snapin first. `request.conflict`: a snapin in '
                        . 'Recently Deleted needs one of the files, FOG could '
                        . 'not check that, or the storage server is deleting '
                        . 'an old file with one of the names now. `detail` '
                        . 'names the file and says what to do. No file was '
                        . 'written.'),
                    'content' => self::_problemContent()
                ],
                '500' => [
                    'description' => _('Transport failed, or the group has no '
                        . 'reachable master node.'),
                    'content' => self::_problemContent()
                ]
            ] + self::_uploadTooLargeResponse(),
            [],
            [
                'required' => true,
                'content' => [
                    'multipart/form-data' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['snapinfiles'],
                            'properties' => [
                                'snapinfiles' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'string',
                                        'format' => 'binary'
                                    ],
                                    'description' => _('One or more files. The '
                                        . 'field name carries the [] suffix on '
                                        . 'the wire: snapinfiles[].')
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        );
        return $op;
    }

    /**
     * Query parameters shared across list-shaped operations.
     *
     * @return array
     */
    private static function _commonParameters()
    {
        $params = self::_baseParameters();
        if (self::$_v1) {
            // The v1 envelope has no nextCursor, prevCursor, nextUrl or
            // truncated: the page links carry the cursor and the paging.
            $params['cursor']['description'] = _(
                'Keyset paging. Send an empty value for the first page. '
                . 'Follow `links.next` until it is null for the next '
                . 'pages, and `links.prev` to go back. The cursor is in '
                . 'those links and the value is opaque. Do not send it '
                . 'with start. Every sort key must be NOT NULL, and not an '
                . 'enum, text or blob column, or the answer is 422 '
                . '`validation.invalid`. A cursor is at most 4096 bytes. '
                . 'Use the same sort and filter as the request that made '
                . 'the cursor.'
            );
            $params['length']['description'] = _(
                'Page size. Send it, together with start, on every list '
                . 'call. A request with no start is capped at MAX_ROWS, '
                . 'and `links.next` leads to the rest. Follow `links.next` '
                . 'until it is null.'
            );
            // ADR 0050 section 9: a v1 operand of a date column names a
            // zone. An empty one is 422.
            $params['filter']['description'] .= ' ' . _(
                'On /api/v1 a date-time operand must carry a zone, for '
                . 'example `2026-01-01T00:00:00Z`, with =, IN and the '
                . 'operators alike. A value with no zone answers 422 '
                . '`validation.invalid`. An empty date-time operand answers '
                . '422 too.'
            );
        }

        return $params;
    }

    /**
     * The shared parameters, before the v1 notes.
     *
     * @return array
     */
    private static function _baseParameters()
    {
        return [
            'IfMatch' => [
                'name' => 'If-Match',
                'in' => 'header',
                'required' => false,
                'schema' => ['type' => 'string'],
                'description' => _(
                    'One or more entity tags from an earlier ETag header, or '
                    . '`*`. The change is made only if one of them names the '
                    . 'stored object now; otherwise the answer is 412 '
                    . '`request.precondition_failed` and nothing changes. The '
                    . 'server holds a lock on the object while it compares '
                    . 'and saves, so two requests with the same tag cannot '
                    . 'both succeed. A lock that stays busy answers 503 '
                    . '`server.busy` with Retry-After. Without the header the '
                    . 'request is unconditional.'
                )
            ],
            'IfNoneMatch' => [
                'name' => 'If-None-Match',
                'in' => 'header',
                'required' => false,
                'schema' => ['type' => 'string'],
                'description' => _(
                    'One or more entity tags, or `*`. When one names the '
                    . 'stored object now, the answer is 304 with no body.'
                )
            ],
            'IdempotencyKey' => [
                'name' => 'Idempotency-Key',
                'in' => 'header',
                'required' => false,
                'schema' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 255
                ],
                'description' => _(
                    'A client-chosen key, 1 to 255 printable ASCII '
                    . 'characters. The first request with a key for your '
                    . 'user runs; a repeat with the same method, path and '
                    . 'body gets the stored answer with `Idempotent-Replayed: '
                    . 'true`. The same key with another request answers 422 '
                    . '`idempotency.key_reused`, and so does a repeat by a '
                    . 'caller with other permissions, sites or token scopes. '
                    . 'A repeat while the first '
                    . 'still runs, or when it ended without an answer, '
                    . 'answers 409 `idempotency.in_progress`. A 5xx is stored '
                    . 'only when the request had changed something. A 5xx '
                    . 'with `Idempotent-Replayed` is such an answer: read the '
                    . 'object, then use a new key. After any other 5xx, '
                    . 'repeat the request with the same key. A '
                    . 'stored answer is kept 24 hours. The store fails '
                    . 'closed: if it cannot be used, a request that sends '
                    . 'this header answers 503 `server.unavailable` and does '
                    . 'not run.'
                )
            ],
            'start' => [
                'name' => 'start',
                'in' => 'query',
                'required' => false,
                'schema' => ['type' => 'integer', 'minimum' => 0],
                'description' => _(
                    'Row offset. Only honored when length is also sent -- the '
                    . 'server reads start from inside the length branch.'
                )
            ],
            'length' => [
                'name' => 'length',
                'in' => 'query',
                'required' => false,
                'schema' => ['type' => 'integer'],
                'description' => _(
                    'Page size. Send it, together with start, on every list call: '
                    . 'a request with no start is capped at MAX_ROWS and returns a '
                    . 'partial result with truncated set.'
                )
            ],
            'expand' => [
                'name' => 'expand',
                'in' => 'query',
                'required' => false,
                'schema' => ['type' => 'string'],
                'description' => _(
                    'Comma separated relations to inline, or all. Offered only '
                    . 'on a class that has relations to expand (host today); the '
                    . 'operation description names the tokens. Each to-many token '
                    . 'adds <token>_total and <token>_truncated beside its array, '
                    . 'capped at EXPAND_MAX_ITEMS. Forces the page size to '
                    . 'EXPAND_MAX_ITEMS, so an expanded page can come back smaller '
                    . 'than the length asked for.'
                )
            ],
            'filter' => [
                'name' => 'filter',
                'in' => 'query',
                'required' => false,
                'schema' => ['type' => 'string'],
                'description' => _(
                    'Server-side column filter, written as a URL encoded query '
                    . 'string: field=value, joined with & for more than one, '
                    . 'ANDed together. A comma separated value matches any of '
                    . 'its parts. Only fields the class declares are accepted -- '
                    . 'anything else answers 400 and names the offending key -- '
                    . 'and credential fields are refused outright. Encode a '
                    . 'value that holds & = % or + (a&b is name=a%26b), then '
                    . 'encode the whole string as the parameter value. Also '
                    . 'accepted as a trailing path segment '
                    . '(/{class}/list/field=value), which takes the same '
                    . 'encoding and wins when both are sent. Operators: write '
                    . 'field[gt|gte|lt|lte|ne|like]=value. A date column '
                    . 'takes Y-m-d or Y-m-d H:i:s. On a class with a '
                    . 'createdTime field, such as host, a date window is '
                    . 'createdTime[gte]=2026-01-01&createdTime[lt]=2026-02-01. '
                    . 'ne leaves out rows where '
                    . 'the field is NULL. like turns each * into %. Two '
                    . 'operators on one key are ANDed together. The names and '
                    . 'ids routes refuse operators. A bad operator or date '
                    . 'answers 400 `validation.invalid` (422 on /api/v1).'
                ),
                'examples' => [
                    'range' => [
                        'summary' => _('Rows whose id is in a range'),
                        'value' => 'id[gte]=1&id[lt]=100'
                    ],
                    'equality' => [
                        'summary' => _('Rows whose id is exactly one value'),
                        'value' => 'id=1'
                    ]
                ]
            ],
            'sort' => [
                'name' => 'sort',
                'in' => 'query',
                'required' => false,
                'schema' => ['type' => 'string'],
                'example' => '-id',
                'description' => _(
                    'Order of the rows, as field names joined with commas. '
                    . 'Put - before a name for descending order: a,-b. At '
                    . 'most 5 different fields. The id is always the last key, '
                    . 'so the order is stable. A field the class does not '
                    . 'declare, or one that is masked, answers 400 '
                    . '`validation.unknown_field`. A repeated or surplus field '
                    . 'answers 400 `validation.invalid` (422 on /api/v1).'
                )
            ],
            'fields' => [
                'name' => 'fields',
                'in' => 'query',
                'required' => false,
                'schema' => ['type' => 'string'],
                'example' => 'id',
                'description' => _(
                    'Keep only these fields in each returned row, as field '
                    . 'names joined with commas. The id is always included. '
                    . 'The keys of a requested expand token are kept. A field '
                    . 'the class does not declare answers 400 '
                    . '`validation.unknown_field` (422 on /api/v1). More than '
                    . '100 names answer 400 `validation.invalid` (422 on '
                    . '/api/v1).'
                )
            ],
            'cursor' => [
                'name' => 'cursor',
                'in' => 'query',
                'required' => false,
                'schema' => ['type' => 'string'],
                'example' => '',
                'description' => _(
                    'Keyset paging. Send an empty value for the first page. '
                    . 'Send the nextCursor or prevCursor of an earlier '
                    . 'response for another page. The value is opaque. Do not '
                    . 'send it with start. Every sort key must be NOT NULL, '
                    . 'and not an enum, text or blob column, or the answer is '
                    . '400 `validation.invalid` (422 on /api/v1). A cursor is '
                    . 'at most 4096 bytes. Use the same sort and filter as the '
                    . 'request that made the cursor.'
                )
            ]
        ];
    }
}
