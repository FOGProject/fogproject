<?php
/**
 * The OpenAPI 3.1 document of /api/v2.
 *
 * PHP version 7.4+
 *
 * @category V2OpenAPI
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;

/**
 * Generates the v2 document from V2Routes and V2Entity (ADR 0050).
 *
 * A path comes from the route table and a schema from the field table the
 * handlers read. Only the parts that belong to no class are written here: the
 * page envelope, the task start, the problem body and the parameters.
 *
 * Written in the 3.0 spelling (`nullable`), as OpenAPI writes its own, and
 * turned into 3.1 by the same function.
 *
 * @category V2OpenAPI
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2OpenAPI extends FOGBase
{
    /**
     * The document.
     *
     * @return array
     */
    public static function document()
    {
        $paths = [];
        $schemas = self::_sharedSchemas();
        $tags = [];
        foreach (V2Routes::all() as $route) {
            $paths[$route['path']][strtolower($route['method'])] = self::_operation($route);
            $tags[$route['group']] = ['name' => $route['group']];
            if ('list' === $route['op']) {
                $schemas += self::_classSchemas($route['class']);
            }
        }
        ksort($schemas);

        return OpenAPI::to31(
            [
                'openapi' => OpenAPI::OAS_VERSION_V1,
                'info' => [
                    'title' => 'FOG Project API',
                    'version' => '2.0.0',
                    'x-fog-stability' => ApiVersion::V2_STABILITY,
                    'description' => 'Version 2 of the FOG API. It is a '
                        . 'preview: it can change without a deprecation '
                        . 'period. Version 1 stays supported.',
                    'license' => ['name' => 'GPL-3.0', 'identifier' => 'GPL-3.0-only'],
                ],
                'servers' => [['url' => V2Router::base()]],
                'security' => [['bearerAuth' => []], ['clientCredentials' => []]],
                'x-fog-paging' => [
                    'defaultLimit' => V2Handler::LIMIT_DEFAULT,
                    'maxLimit' => V2Handler::LIMIT_MAX,
                ],
                'tags' => array_values($tags),
                'paths' => $paths,
                'components' => [
                    'securitySchemes' => [
                        'bearerAuth' => [
                            'type' => 'http',
                            'scheme' => 'bearer',
                            'description' => 'A fog_ API token.',
                        ],
                        'clientCredentials' => [
                            'type' => 'oauth2',
                            'description' => 'The token endpoint is on version 1. Version 2 takes the tokens it issues.',
                            'flows' => [
                                'clientCredentials' => [
                                    'tokenUrl' => Route::$_webrootbase . Route::API_V1_SEGMENT . '/oauth/token',
                                    'scopes' => new \stdClass(),
                                ],
                            ],
                        ],
                    ],
                    'parameters' => self::_parameters(),
                    'headers' => self::_headers(),
                    'schemas' => $schemas,
                ],
            ]
        );
    }
    /**
     * One operation.
     *
     * @param array $route An entry of V2Routes::all().
     *
     * @return array
     */
    private static function _operation(array $route)
    {
        $class = $route['class'];
        $op = $route['op'];
        $name = '' === $class ? '' : OpenAPI::schemaName($class);
        $parameters = [];
        if (false !== strpos($route['path'], '{id}')) {
            $parameters[] = 'Id';
        }
        if ('list' === $op) {
            array_push($parameters, 'Limit', 'Cursor');
        } elseif ('get' === $op) {
            $parameters[] = 'IfNoneMatch';
        } elseif (in_array($op, ['replace', 'patch', 'delete'], true)) {
            $parameters[] = 'IfMatch';
        } elseif ('POST' === $route['method']) {
            $parameters[] = 'IdempotencyKey';
        }
        $parameters = array_map(
            static function ($parameter) {
                return ['$ref' => '#/components/parameters/' . $parameter];
            },
            $parameters
        );
        if ('list' === $op || 'get' === $op) {
            $parameters = array_merge($parameters, self::_fieldParameters($class, $op));
        }
        $permission = Authorization::resolveApiPermission($route['route'], $class);
        $operation = [
            'operationId' => self::_operationId($route, $name),
            'summary' => self::_summary($op, $route),
            'tags' => [$route['group']],
        ];
        if (null !== $permission) {
            $operation['x-fog-permission'] = $permission;
        }
        if (isset(V2Routes::ACTIONS[$route['path']])) {
            $operation['description'] = V2Routes::ACTIONS[$route['path']]['why'];
        }
        if ($parameters) {
            $operation['parameters'] = $parameters;
        }
        $bodies = [
            'create' => $name . 'Create',
            'replace' => $name . 'Replace',
            'patch' => $name . 'Patch',
            'startTask' => $name . 'TaskStart',
        ];
        if (isset($bodies[$op])) {
            $operation['requestBody'] = [
                'required' => true,
                'content' => self::_json(['$ref' => '#/components/schemas/' . $bodies[$op]]),
            ];
        }
        if ('uploadSnapinFiles' === $op) {
            $files = ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'format' => 'binary']];
            $operation['requestBody'] = [
                'required' => true,
                'content' => [
                    // PHP reads a repeated field as a list only with the [].
                    'multipart/form-data' => [
                        'schema' => self::_object([V2Service::UPLOAD_FIELD . '[]' => $files], [V2Service::UPLOAD_FIELD . '[]']),
                    ],
                ],
            ];
        }
        $operation['responses'] = self::_responses($op, $class, $name);

        return $operation;
    }
    /**
     * The id of an operation: listHost, getHost, cancelHostTask.
     *
     * @param array  $route The entry of V2Routes::all().
     * @param string $name  The schema name of its class.
     *
     * @return string
     */
    private static function _operationId(array $route, $name)
    {
        switch ($route['op']) {
            case 'openapi':
                return 'getOpenApi';
            case 'startTask':
                return 'start' . $name . 'Task';
            case 'uploadSnapinFiles':
                return 'uploadSnapinFiles';
            case 'serverInformation':
                return 'getServerInformation';
        }

        return $route['op'] . $name;
    }
    /**
     * The one-line summary of an operation.
     *
     * @param string $op    The operation.
     * @param array  $route The entry of V2Routes::all().
     *
     * @return string
     */
    private static function _summary($op, array $route)
    {
        $path = $route['path'];
        $texts = [
            'openapi' => 'Get this document.',
            'list' => 'List ' . $path . '.',
            'get' => 'Get one object of ' . $path . '.',
            'create' => 'Create an object in ' . $path . '.',
            'replace' => 'Replace an object. The body holds every writable field.',
            'patch' => 'Change the fields the body holds.',
            'delete' => 'Delete an object.',
            'startTask' => 'Start a task.',
            'cancel' => 'Cancel. The answer is a 409 when nothing is active.',
            'test' => 'Send a test event.',
            'redeliver' => 'Send a delivery again.',
            'verify' => 'Check every copy of an image.',
            'install' => 'Install a plugin.',
            'uploadSnapinFiles' => 'Put snapin files on the master node of the storage group.',
            'serverInformation' => 'Get the version and the facts of the server that answers.',
        ];

        return $texts[$op];
    }
    /**
     * The responses of an operation.
     *
     * @param string $op    The operation.
     * @param string $class The lowercased class, or ''.
     * @param string $name  The schema name of the class.
     *
     * @return array
     */
    private static function _responses($op, $class, $name)
    {
        $ref = static function ($schema) {
            return self::_json(['$ref' => '#/components/schemas/' . $schema]);
        };
        $etag = ['ETag' => ['$ref' => '#/components/headers/ETag']];
        $location = ['Location' => ['$ref' => '#/components/headers/Location']];
        $errors = ['401', '403', '422', '429', '500', '503'];
        switch ($op) {
            case 'openapi':
                $out = ['200' => ['description' => 'The document.', 'content' => self::_json(['type' => 'object'])]];
                break;
            case 'list':
                $out = ['200' => ['description' => 'One page.', 'content' => $ref($name . 'List')]];
                break;
            case 'get':
                $out = [
                    '200' => ['description' => 'The object.', 'headers' => $etag, 'content' => $ref($name)],
                    '304' => ['description' => 'The object did not change.', 'headers' => $etag],
                ];
                $errors[] = '404';
                break;
            case 'create':
                $out = ['201' => ['description' => 'The new object.', 'headers' => $location, 'content' => $ref($name)]];
                array_push($errors, '400', '409');
                break;
            case 'replace':
            case 'patch':
                $out = ['200' => ['description' => 'The saved object.', 'headers' => $etag, 'content' => $ref($name)]];
                array_push($errors, '400', '404', '409', '412');
                break;
            case 'delete':
                $out = isset(V2Routes::SERVICES[$class]['deletesLater'])
                    ? ['202' => ['description' => 'The server removes the files later. Until then the object stays, with the state `deleting`.', 'content' => $ref($name)]]
                    : ['204' => ['description' => 'Deleted.']];
                array_push($errors, '404', '409', '412');
                break;
            case 'startTask':
                $out = [
                    '200' => ['description' => 'No new task: a held one was reused, or none was needed.', 'content' => $ref('StartedTasks')],
                    '201' => ['description' => 'The tasks it made. Location is there for exactly one.', 'headers' => $location, 'content' => $ref('StartedTasks')],
                ];
                array_push($errors, '400', '404', '409');
                break;
            case 'serverInformation':
                $out = ['200' => ['description' => 'The facts. One the server does not know is null.', 'content' => $ref('ServerInformation')]];
                break;
            case 'test':
                $out = ['202' => ['description' => 'The delivery. The server sends it later.', 'content' => $ref(OpenAPI::schemaName('webhookdelivery'))]];
                array_push($errors, '400', '404', '409');
                break;
            case 'redeliver':
                $out = ['202' => ['description' => 'The delivery. The server sends it later.', 'content' => $ref($name)]];
                array_push($errors, '400', '404', '409');
                break;
            case 'verify':
                $out = ['202' => ['description' => 'The storage nodes check their copies later.']];
                array_push($errors, '400', '404', '409');
                break;
            case 'install':
                $out = ['200' => ['description' => 'The installed plugin.', 'content' => $ref($name)]];
                array_push($errors, '400', '404', '409');
                break;
            case 'uploadSnapinFiles':
                $out = ['204' => ['description' => 'The files are on the node.']];
                array_push($errors, '400', '404', '409');
                break;
            default:
                $out = ['204' => ['description' => 'Canceled.']];
                array_push($errors, '400', '404', '409');
        }
        $texts = [
            '400' => 'The body is not a JSON object, or the Idempotency-Key is not valid.',
            '401' => 'No Bearer token, or a bad one.',
            '403' => 'The role, the token scope or the network does not allow it, or the request is plain HTTP.',
            '404' => 'No such object, or it is outside the caller\'s sites.',
            '409' => 'It conflicts with the stored state.',
            '412' => 'The object changed since the If-Match tag was read.',
            '422' => 'A field or a query parameter is not valid. `errors` names each one.',
            '429' => 'Too many requests.',
            '500' => 'An internal error. The body holds the request id, not the cause.',
            '503' => 'The API is off, or the server is busy.',
        ];
        foreach ($errors as $status) {
            $out[$status] = [
                'description' => $texts[$status],
                'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
            ];
        }
        ksort($out);
        foreach (array_keys($out) as $status) {
            foreach (['FOG-Request-Id' => 'RequestId', 'FOG-API-Stability' => 'Stability'] as $header => $component) {
                $out[$status]['headers'][$header] = ['$ref' => '#/components/headers/' . $component];
            }
        }

        return $out;
    }
    /**
     * The parameters whose values are the fields of a class.
     *
     * @param string $class The lowercased class.
     * @param string $op    `list` or `get`.
     *
     * @return array
     */
    private static function _fieldParameters($class, $op)
    {
        $readable = V2Entity::readable($class);
        $out = [
            self::_listParameter(
                'fields',
                'The fields to answer, separated by commas. The id is always there.',
                array_merge($readable, array_keys(V2Entity::relations($class)))
            )
        ];
        if ('list' !== $op) {
            return $out;
        }
        $sortable = V2Entity::sortable($class);
        $out[] = self::_listParameter(
            'sort',
            sprintf(
                'The fields to sort by, separated by commas, at most %d. A leading - sorts down. The default is id.',
                Route::SORT_MAX_KEYS
            ),
            array_merge(
                $sortable,
                array_map(
                    static function ($name) {
                        return '-' . $name;
                    },
                    $sortable
                )
            )
        );
        $out[] = [
            'name' => 'filter',
            'in' => 'query',
            'style' => 'deepObject',
            'explode' => true,
            'description' => 'filter[field]=value is an equal test. '
                . 'filter[field][operator]=value uses one of: '
                . implode(', ', V2Handler::OPERATORS)
                . '. In a like, * matches any text. All tests must match.',
            'schema' => [
                'type' => 'object',
                'properties' => array_fill_keys(V2Entity::filterable($class), new \stdClass()),
                'additionalProperties' => false,
            ],
        ];

        return $out;
    }
    /**
     * A query parameter that takes a comma list of known names.
     *
     * @param string $name  The parameter.
     * @param string $text  Its description.
     * @param array  $names The names.
     *
     * @return array
     */
    private static function _listParameter($name, $text, array $names)
    {
        return [
            'name' => $name,
            'in' => 'query',
            'style' => 'form',
            'explode' => false,
            'description' => $text,
            'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $names]],
        ];
    }
    /**
     * The schemas of a class: the object, its page and its request bodies.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    private static function _classSchemas($class)
    {
        $name = OpenAPI::schemaName($class);
        $read = $create = $update = $replaced = [];
        $hidden = RouteFieldPolicy::_hiddenValueFields($class);
        foreach (V2Entity::fields($class) as $field => $def) {
            $schema = $def['schema'] ?? OpenAPI::versionedFieldSchema($class, $def['key'], $def['definition']);
            unset($schema['readOnly'], $schema['writeOnly'], $schema['nullable']);
            $answer = $schema;
            // A zero date answers null, and so does a masked setting value.
            if ($def['nullable']
                || in_array($schema['format'] ?? '', ['date', 'date-time'], true)
                || in_array($def['key'], $hidden, true)
            ) {
                $answer['nullable'] = true;
            }
            if ($def['nullable'] && !$def['required']) {
                $schema['nullable'] = true;
            }
            if (V2Entity::WRITE_ONLY === $def['mode']) {
                $schema['writeOnly'] = true;
                $create[$field] = $update[$field] = $schema;
                continue;
            }
            $read[$field] = V2Entity::READ_ONLY === $def['mode'] ? ['readOnly' => true] + $answer : $answer;
            if (V2Entity::READ_ONLY === $def['mode']) {
                // Taken back with the value the object has.
                $update[$field] = $answer;
                continue;
            }
            $create[$field] = $schema;
            $update[$field] = in_array($def['key'], $hidden, true) ? $answer : $schema;
            if (V2Entity::WRITABLE === $def['mode']) {
                $replaced[] = $field;
            }
        }
        foreach (V2Entity::relations($class) as $field => $relation) {
            $list = [
                'type' => 'array',
                'items' => 'macs' === $field
                    ? ['type' => 'string', 'pattern' => V2Entity::MAC_PATTERN]
                    : ['type' => 'integer', 'minimum' => 1],
                'description' => 'macs' === $field
                    ? 'Every MAC address of the host. The first one is the primary.'
                    : 'The whole list. A write replaces it.',
            ];
            if (V2Entity::READ_ONLY === ($relation['mode'] ?? '')) {
                $list['description'] = 'Read-only. ' . V2Entity::READ_ONLY_LISTS[$class][$field];
                $read[$field] = ['readOnly' => true] + $list;
                $update[$field] = $list;
                continue;
            }
            $read[$field] = $create[$field] = $update[$field] = $list;
            $replaced[] = $field;
        }
        $schemas = [
            $name => self::_object($read, ['id']),
            $name . 'List' => self::_object(
                [
                    'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $name]],
                    'page' => ['$ref' => '#/components/schemas/Page'],
                    'links' => ['$ref' => '#/components/schemas/PageLinks'],
                ],
                ['data', 'page', 'links']
            ),
        ];
        $ops = V2Routes::operations($class);
        if (in_array('replace', $ops, true)) {
            $schemas[$name . 'Replace'] = self::_object($update, $replaced);
            $schemas[$name . 'Patch'] = self::_object($update, []);
        }
        if (in_array('create', $ops, true)) {
            $required = array_keys(
                array_filter(
                    V2Entity::fields($class),
                    static function (array $field) {
                        return $field['required'];
                    }
                )
            );
            $schemas[$name . 'Create'] = self::_object(
                $create,
                array_values(array_intersect($required, array_keys($create)))
            );
        }
        if (in_array('startTask', $ops, true)) {
            $schemas[$name . 'TaskStart'] = self::_taskStart($class);
        }

        return $schemas;
    }
    /**
     * The body of a task start.
     *
     * @param string $class `host` or `group`.
     *
     * @return array
     */
    private static function _taskStart($class)
    {
        $texts = [
            'taskTypeID' => 'The id of the task type, from /task-types.',
            'deploySnapins' => 'true for every snapin of the host, or the id of one.',
            'cancelSnapins' => 'Capture only: cancel the queued snapins of the host first.',
            'firmwareFirst' => 'Deploy only: install the approved firmware before the image.',
            'passreset' => 'Password reset only: the local account name.',
            'sessionjoin' => 'Multicast only: join the queued session that `taskName` names, instead of starting one.',
            'generation' => 'Host unicast only. Select an archived generation of the assigned image. Omit for Current.',
            'imageID' => 'The image every host receives.',
            'conflicts' => 'For a host that has a queued task: exclude the host, or replace the task.',
            'splitByStorageGroup' => 'Multicast only: start one session for each storage group.',
        ];
        $properties = [];
        foreach (V2Handler::taskFields($class) as $key => $types) {
            $schema = 1 === count($types)
                ? ['type' => $types[0]]
                : [
                    'oneOf' => array_map(
                        static function ($type) {
                            return ['type' => $type];
                        },
                        $types
                    )
                ];
            if ('conflicts' === $key) {
                $schema['enum'] = ['exclude', 'replace'];
            }
            if ('generation' === $key) {
                $schema['minimum'] = 0;
                $schema['maximum'] = 2147483647;
            }
            if (isset($texts[$key])) {
                $schema['description'] = $texts[$key];
            }
            $properties[V2Name::field($key)] = $schema;
        }

        return self::_object($properties, ['taskTypeId']);
    }
    /**
     * A closed object schema.
     *
     * @param array $properties The properties.
     * @param array $required   The required names.
     *
     * @return array
     */
    private static function _object(array $properties, array $required)
    {
        $schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }

        return $schema;
    }
    /**
     * JSON content of one schema.
     *
     * @param array $schema The schema.
     *
     * @return array
     */
    private static function _json(array $schema)
    {
        return ['application/json' => ['schema' => $schema]];
    }
    /**
     * The schemas of no one class.
     *
     * @return array
     */
    private static function _sharedSchemas()
    {
        $text = ['type' => 'string'];
        $textOrNull = ['type' => 'string', 'nullable' => true];

        return [
            'Page' => self::_object(
                [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => V2Handler::LIMIT_MAX],
                    'returned' => ['type' => 'integer', 'minimum' => 0],
                    'total' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The rows the filter matches.'],
                    'nextCursor' => $textOrNull,
                    'prevCursor' => $textOrNull,
                ],
                ['limit', 'returned', 'total', 'nextCursor', 'prevCursor']
            ),
            'ServerInformation' => self::_object(
                array_fill_keys(
                    array_keys(V2Service::SERVER_INFORMATION),
                    ['type' => 'string', 'nullable' => true]
                ),
                array_keys(V2Service::SERVER_INFORMATION)
            ),
            'PageLinks' => self::_object(['next' => $textOrNull, 'prev' => $textOrNull], ['next', 'prev']),
            'StartedTasks' => self::_object(
                [
                    'tasks' => [
                        'type' => 'array',
                        'items' => self::_object(['id' => ['type' => 'integer'], 'url' => $text], ['id', 'url']),
                    ],
                ],
                ['tasks']
            ),
            'Problem' => [
                'type' => 'object',
                'description' => 'An RFC 9457 problem. A program branches on `code`.',
                'required' => ['type', 'title', 'status', 'detail', 'instance', 'code'],
                'properties' => [
                    'type' => $text,
                    'title' => $text,
                    'status' => ['type' => 'integer'],
                    'detail' => $text,
                    'instance' => ['type' => 'string', 'description' => 'urn:fog:request: and the request id.'],
                    'code' => $text,
                    'traceId' => ['type' => 'string', 'description' => 'The trace id the request sent.'],
                    'errors' => [
                        'type' => 'array',
                        'items' => self::_object(
                            ['field' => $text, 'code' => $text, 'message' => $text],
                            ['field', 'code', 'message']
                        ),
                    ],
                ],
            ],
        ];
    }
    /**
     * The parameters more than one operation has.
     *
     * @return array
     */
    private static function _parameters()
    {
        $header = static function ($name, $text) {
            return ['name' => $name, 'in' => 'header', 'description' => $text, 'schema' => ['type' => 'string']];
        };

        return [
            'Id' => [
                'name' => 'id',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'integer', 'minimum' => 1],
            ],
            'Limit' => [
                'name' => 'limit',
                'in' => 'query',
                'description' => 'The rows of one page.',
                'schema' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => V2Handler::LIMIT_MAX,
                    'default' => V2Handler::LIMIT_DEFAULT,
                ],
            ],
            'Cursor' => [
                'name' => 'cursor',
                'in' => 'query',
                'description' => 'nextCursor or prevCursor of an earlier page, with the same sort.',
                'schema' => ['type' => 'string'],
            ],
            'IdempotencyKey' => $header(
                'Idempotency-Key',
                'Makes a retry safe: the same key and request answers the first answer again for 24 hours.'
            ),
            'IfMatch' => $header('If-Match', 'The ETag of the version to change. Another version answers 412.'),
            'IfNoneMatch' => $header('If-None-Match', 'The ETag a client holds. The same version answers 304.'),
        ];
    }
    /**
     * The response headers.
     *
     * @return array
     */
    private static function _headers()
    {
        $header = static function ($text) {
            return ['description' => $text, 'schema' => ['type' => 'string']];
        };

        return [
            'ETag' => $header('The version of the object.'),
            'Location' => $header('The path of the new object.'),
            'RequestId' => $header('The id of this request, for support.'),
            'Stability' => $header('`preview`: version 2 can change without notice.'),
        ];
    }
}
